<?php
// /scripts/cctv_retention.php
declare(strict_types=1);

/**
 * CCTV retention & cleanup worker
 *
 * - Run from cron (e.g. hourly) as CLI only.
 * - Sends reminder emails to the requester at day 20 and day 27 of a 30-day
 *   retention window (or more generally, retention_days, if different).
 * - Once expires_at has passed, deletes the SharePoint folder/file and
 *   marks the request as expired.
 */

if (php_sapi_name() === 'cli') {
    // Force TCP for CLI so both PDOs use 127.0.0.1 instead of the Unix socket
    foreach (['DB', 'EXTRACTION_DB'] as $p) {
        putenv($p . '_HOST=127.0.0.1');
        $_ENV[$p . '_HOST'] = '127.0.0.1';

        if (empty($_ENV[$p . '_PORT'])) {
            putenv($p . '_PORT=3306');
            $_ENV[$p . '_PORT'] = '3306';
        }

        // Ensure no socket is preferred
        putenv($p . '_SOCKET');
        unset($_ENV[$p . '_SOCKET']);
    }
}

require_once __DIR__ . '/../config/bootstrap_MIS.php'; // $pdo, env, graphSendMail etc.

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit;
}

$tz  = new DateTimeZone('Europe/London');
$now = new DateTimeImmutable('now', $tz);

echo "[INFO] CCTV retention worker started at " . $now->format('Y-m-d H:i:s') . " Europe/London\n";

try {
    send_retention_reminders($pdo, $now, $tz);
    delete_expired_footage($pdo, $now, $tz);
    echo "[INFO] CCTV retention worker finished.\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, "[FATAL] CCTV retention worker error: " . $e->getMessage() . "\n");
    exit(1);
}

/**
 * Send day-20 and day-27 retention reminders to requesters.
 *
 * For each delivered request with a share_link + expires_at:
 *   - Compute period_start = expires_at - retention_days
 *   - daysSinceStart = floor((now - period_start) / 86400)
 *   - If daysSinceStart == 20 → send 20-day reminder (if not already sent for this expiry_at)
 *   - If daysSinceStart == 27 → send 27-day reminder (if not already sent for this expiry_at)
 *
 * NOTE: This assumes that when you extend a request, you set:
 *   - retention_days = 30
 *   - expires_at     = NOW() + INTERVAL 30 DAY
 * so that each extension is a new 30-day cycle.
 */
function send_retention_reminders(PDO $pdo, DateTimeImmutable $now, DateTimeZone $tz): void
{
    if (!function_exists('graphSendMail')) {
        echo "[WARN] graphSendMail() not available; skipping retention reminder emails.\n";
        return;
    }

    // Fetch active delivered requests that have an expiry date and a link
    $sql = "
        SELECT *
        FROM cctv_requests
        WHERE status = 'delivered'
          AND share_link IS NOT NULL
          AND share_link <> ''
          AND expires_at IS NOT NULL
    ";
    $stmt = $pdo->query($sql);

    $count = 0;
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $reqId = (int)$row['id'];

        try {
            $expiresRaw = $row['expires_at'];
            $expiresAt  = new DateTimeImmutable($expiresRaw, $tz);
        } catch (Throwable $e) {
            // Bad expires_at -> skip
            continue;
        }

        // If already expired, let the delete phase handle it.
        if ($expiresAt <= $now) {
            continue;
        }

        $retentionDays = (int)($row['retention_days'] ?? 30);
        if ($retentionDays <= 0) {
            $retentionDays = 30;
        }

        // period_start = expires_at - retention_days
        $periodStart = $expiresAt->modify('-' . $retentionDays . ' days');

        $secondsSinceStart = $now->getTimestamp() - $periodStart->getTimestamp();
        if ($secondsSinceStart < 0) {
            // We're not in the retention window yet (shouldn't really happen, but be safe)
            continue;
        }

        $daysSinceStart = (int)floor($secondsSinceStart / 86400);

        // Only interested in day 20 and day 27
        if (!in_array($daysSinceStart, [20, 27], true)) {
            continue;
        }

        $which = $daysSinceStart; // 20 or 27
        $expiryKey = $expiresAt->format('Y-m-d');

        if (retention_reminder_already_sent($pdo, $reqId, $which, $expiryKey)) {
            continue;
        }

        $ok = send_single_retention_reminder($pdo, $row, $which, $expiresAt, $periodStart, $tz);
        if ($ok) {
            $count++;
        }
    }

    echo "[INFO] Sent $count retention reminder email(s).\n";
}

/**
 * Check whether we've already logged a reminder for this request + day + expiry date.
 *
 * We log reminders into cctv_access_log with actions:
 *   - retention_warn_20
 *   - retention_warn_27
 * and details like:
 *   "Retention reminder (20 days) for expiry=2025-12-10"
 *
 * To support multiple extensions, we include the expiry date in the details,
 * and look for that specific expiry date here.
 */
function retention_reminder_already_sent(PDO $pdo, int $reqId, int $whichDay, string $expiryKey): bool
{
    $action = $whichDay === 20 ? 'retention_warn_20' : 'retention_warn_27';

    $stmt = $pdo->prepare("
        SELECT COUNT(*) AS c
        FROM cctv_access_log
        WHERE request_id = :r
          AND action      = :a
          AND details LIKE :d
    ");
    $like = '%expiry=' . $expiryKey . '%';
    $stmt->execute([
        ':r' => $reqId,
        ':a' => $action,
        ':d' => $like,
    ]);

    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return (int)($row['c'] ?? 0) > 0;
}

/**
 * Actually send a single retention reminder email to the requester.
 */
function send_single_retention_reminder(
    PDO $pdo,
    array $req,
    int $whichDay,
    DateTimeImmutable $expiresAt,
    DateTimeImmutable $periodStart,
    DateTimeZone $tz
): bool {
    $reqId = (int)$req['id'];

    $requesterEmail = trim((string)($req['requester_email'] ?? ''));
    $requesterName  = trim((string)($req['requester_name'] ?? ''));

    if ($requesterEmail === '') {
        // Nothing to send to
        return false;
    }

    $requestedAt = null;
    $createdRaw  = $req['created_at'] ?? null;
    if ($createdRaw) {
        try {
            $requestedAt = new DateTimeImmutable($createdRaw, $tz);
        } catch (Throwable $e) {
            $requestedAt = null;
        }
    }

    // If created_at is missing/invalid, just fall back to period start.
    if (!$requestedAt) {
        $requestedAt = $periodStart;
    }

    $reqDateStr   = $requestedAt->format('d/m/Y');
    $expiryDateStr = $expiresAt->format('d/m/Y');

    // Time window and camera summary for context
    $start = new DateTimeImmutable($req['start_ts'], $tz);
    $end   = new DateTimeImmutable($req['end_ts'],   $tz);

    $reason      = (string)($req['reason'] ?? '');
    $reasonHtml  = htmlspecialchars($reason, ENT_QUOTES);

    // Build a simple camera label summary (CAM codes where possible)
    $cameraNames = [];

    if (!empty($req['camera_multi_json'])) {
        $decoded = json_decode($req['camera_multi_json'], true);
        if (is_array($decoded)) {
            foreach ($decoded as $c) {
                $nm = trim((string)($c['name'] ?? $c['camera_name'] ?? ''));
                if ($nm !== '') {
                    $cameraNames[] = $nm;
                }
            }
        }
    }

    if (!$cameraNames) {
        $nm = trim((string)($req['camera_name'] ?? ''));
        if ($nm !== '') {
            $cameraNames[] = $nm;
        }
    }

    $cameraNames = array_values(array_unique($cameraNames));

    $labelCodes = [];
    foreach ($cameraNames as $nm) {
        $nmTrim = trim($nm);
        if ($nmTrim === '') {
            continue;
        }
        if (preg_match('/^(CAM\d+)/i', $nmTrim, $m)) {
            $labelCodes[] = strtoupper($m[1]);
        } else {
            $labelCodes[] = $nmTrim;
        }
    }
    $labelCodes = array_values(array_unique($labelCodes));

    $camSummary = $labelCodes ? implode(', ', $labelCodes) : 'CCTV footage';

    $clipWord = count($cameraNames) > 1 ? 'clips' : 'clip';

    // Subject
    $subject = sprintf(
        'CCTV retention reminder (day %d): %s %s–%s',
        $whichDay,
        $camSummary,
        $start->format('d/m/Y H:i'),
        $end->format('H:i')
    );

    // My Requests URL (from env if available)
    $base = rtrim(
        $_ENV['CCTV_PUBLIC_BASE_URL']
            ?? 'https://schooladmin.sjfchs.org.uk/tools/CCTV_Requester',
        '/'
    );
    // Assuming base points at /tools/CCTV_Requester
    $myRequestsUrl = $base . '/my_requests.php';

    $reqNameLabel = $requesterName !== '' ? $requesterName : $requesterEmail;
    $reqNameEsc   = htmlspecialchars($reqNameLabel, ENT_QUOTES);
    $myReqEsc     = htmlspecialchars($myRequestsUrl, ENT_QUOTES);

    $greeting = "<p>Dear {$reqNameEsc},</p>";

    $intro = sprintf(
        '<p>This is an automated reminder that the CCTV %s you requested on <b>%s</b> ' .
        'will be automatically removed on <b>%s</b> in line with the Trust CCTV retention policy ' .
        '(maximum 30 days per retention period).</p>',
        $clipWord,
        htmlspecialchars($reqDateStr, ENT_QUOTES),
        htmlspecialchars($expiryDateStr, ENT_QUOTES)
    );

    $body = '<p>If you still need this footage for an ongoing investigation or as supporting evidence, ' .
            'you can extend the retention period by an additional 30 days.</p>';

    $cameraBlock = '';
    if (count($cameraNames) > 1) {
        $cameraBlock .= '<p><b>Cameras:</b><br>';
        foreach ($cameraNames as $nm) {
            $cameraBlock .= '&bull; ' . htmlspecialchars($nm, ENT_QUOTES) . '<br>';
        }
        $cameraBlock .= '</p>';
    } elseif ($cameraNames) {
        $cameraBlock .= '<p><b>Camera:</b> ' .
            htmlspecialchars($cameraNames[0], ENT_QUOTES) .
            '</p>';
    }

    $windowBlock = sprintf(
        '<p><b>Time window:</b> %s to %s<br><b>Reason:</b> %s</p>',
        $start->format('d/m/Y H:i'),
        $end->format('H:i'),
        $reasonHtml
    );

    $instructions = sprintf(
        '<p>To extend the retention period by a further 30 days, please:</p>
         <ul>
             <li>Use the following link to open the CCTV Requester portal: <a href="%1$s">%1$s</a>, then go to <b>My Requests</b> and extend this request.</li>
         </ul>',
        $myReqEsc
    );

    $footer = '<p>If no extension is requested, the footage will be permanently deleted on the date shown above.</p>';

    $html = $greeting . $intro . $cameraBlock . $windowBlock . $body . $instructions . $footer;

    $sendAs = $_ENV['MSGRAPH_SEND_AS_CCTV']
        ?? ($_ENV['MS_GRAPH_SEND_AS_CCTV'] ?? null);

    try {
        graphSendMail($requesterEmail, $subject, $html, $sendAs);

        $action  = $whichDay === 20 ? 'retention_warn_20' : 'retention_warn_27';
        $details = sprintf(
            'Retention reminder (%d days) for expiry=%s',
            $whichDay,
            $expiresAt->format('Y-m-d')
        );

        add_retention_log($pdo, $reqId, $req['lead_email'] ?? null, $action, $details);
        echo "[INFO] Sent day-$whichDay retention reminder for request #$reqId\n";
        return true;
    } catch (Throwable $e) {
        error_log('CCTV retention reminder email error for request '.$reqId.': '.$e->getMessage());
        return false;
    }
}

/**
 * Delete expired footage from SharePoint and mark requests as expired.
 *
 * For each request where:
 *   - expires_at <= now
 *   - sharepoint_item_id or sharepoint_path is set
 * it will:
 *   - Try to delete the folder/file in SharePoint (treat 404 as "already gone").
 *   - On success:
 *       UPDATE cctv_requests
 *          SET status='expired',
 *              share_link=NULL,
 *              sharepoint_item_id=NULL,
 *              sharepoint_path=NULL,
 *              updated_at=NOW()
 *   - Log 'retention_purged' in cctv_access_log.
 */
function delete_expired_footage(PDO $pdo, DateTimeImmutable $now, DateTimeZone $tz): void
{
    $sql = "
        SELECT *
        FROM cctv_requests
        WHERE expires_at IS NOT NULL
          AND expires_at <= :now
          AND (sharepoint_item_id IS NOT NULL OR sharepoint_path IS NOT NULL)
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':now' => $now->format('Y-m-d H:i:s'),
    ]);

    $deletedCount = 0;
    $failedCount  = 0;

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $reqId = (int)$row['id'];

        $ok = delete_sharepoint_content_for_request($row);
        if ($ok) {
            // Mark as expired + clear link/path
            $upd = $pdo->prepare("
                UPDATE cctv_requests
                SET status = 'expired',
                    share_link = NULL,
                    sharepoint_item_id = NULL,
                    sharepoint_path = NULL,
                    updated_at = NOW()
                WHERE id = :id
            ");
            $upd->execute([':id' => $reqId]);

            $details = sprintf(
                'Retention purge: SharePoint content removed (item_id=%s, path=%s)',
                (string)($row['sharepoint_item_id'] ?? ''),
                (string)($row['sharepoint_path'] ?? '')
            );
            add_retention_log(
                $pdo,
                $reqId,
                $row['lead_email'] ?? null,
                'retention_purged',
                $details
            );

            echo "[INFO] Purged expired footage for request #$reqId\n";
            $deletedCount++;
        } else {
            $details = sprintf(
                'Retention purge FAILED for item_id=%s, path=%s',
                (string)($row['sharepoint_item_id'] ?? ''),
                (string)($row['sharepoint_path'] ?? '')
            );
            add_retention_log(
                $pdo,
                $reqId,
                $row['lead_email'] ?? null,
                'retention_delete_failed',
                $details
            );
            $failedCount++;
        }
    }

    echo "[INFO] Retention purge complete: deleted=$deletedCount, failed=$failedCount\n";
}

/**
 * Delete the SharePoint folder/file for a given request.
 *
 * Prefers sharepoint_item_id (driveItem id). If not present, falls back to
 * sharepoint_path using the /root:/path: syntax.
 *
 * Returns true on success. Treats 404 as success (already gone).
 */
function delete_sharepoint_content_for_request(array $req): bool
{
    $siteId  = $_ENV['CCTV_SP_SITE_ID']  ?? '';
    $driveId = $_ENV['CCTV_SP_DRIVE_ID'] ?? '';

    if ($siteId === '' || $driveId === '') {
        error_log('CCTV retention: SharePoint site/drive not configured for delete');
        return false;
    }

    $token = get_graph_token();
    if (!$token) {
        error_log('CCTV retention: Unable to obtain Graph token for delete');
        return false;
    }

    $itemId = trim((string)($req['sharepoint_item_id'] ?? ''));
    $path   = trim((string)($req['sharepoint_path'] ?? ''));

    if ($itemId !== '') {
        // DELETE by driveItem id
        $url = "https://graph.microsoft.com/v1.0/sites/$siteId/drives/$driveId/items/$itemId";
    } elseif ($path !== '') {
        // DELETE by path under root
        $encodedPath = implode('/', array_map('rawurlencode', explode('/', trim($path, '/'))));
        $url = "https://graph.microsoft.com/v1.0/sites/$siteId/drives/$driveId/root:/$encodedPath:";
    } else {
        // Nothing to delete; treat as success
        return true;
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => 'DELETE',
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $token,
        ],
        CURLOPT_TIMEOUT        => 60,
    ]);

    $resp = curl_exec($ch);
    $err  = curl_error($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    // 204 No Content is standard success; 200 is also OK; 404 = already gone.
    if ($resp === false || !in_array($code, [200, 202, 204, 404], true)) {
        error_log(
            "CCTV retention: Graph delete HTTP $code for itemId=$itemId path=$path: " .
            $err . ' / ' . substr((string)$resp, 0, 200) . '...'
        );
        return false;
    }

    return true;
}

/**
 * Minimal wrapper to log retention-related events into cctv_access_log.
 */
function add_retention_log(
    PDO $pdo,
    int $reqId,
    ?string $actorEmail,
    string $action,
    string $details
): void {
    $stmt = $pdo->prepare("
        INSERT INTO cctv_access_log (request_id, actor_email, actor_name, action, details)
        VALUES (:r, :e, NULL, :a, :d)
    ");
    $stmt->execute([
        ':r' => $reqId,
        ':e' => $actorEmail ?? '',
        ':a' => $action,
        ':d' => $details,
    ]);
}
