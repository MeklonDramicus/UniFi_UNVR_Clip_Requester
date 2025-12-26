<?php
// /scripts/cctv_approval_reminder.php
declare(strict_types=1);

/**
 * CCTV approval reminder worker
 *
 * Intended to be run from cron once per weekday, e.g.:
 *   45 15 * * 1-5 /usr/bin/php \
 *     /var/www/html/AttendanceParsing/scripts/cctv_approval_reminder.php \
 *     >> /var/log/cctv_approval_reminder.log 2>&1
 *
 * Behaviour:
 *   - CLI-only.
 *   - Finds all CCTV requests with status='pending' that have an approval token.
 *   - Groups them by lead_email.
 *   - Sends each approver a single email summarising all of their pending requests.
 *   - Each entry includes requester, cameras, time window, reason, and
 *     Approve / Deny links reconstructed from the approval token.
 *   - Logs a single 'approval_reminder' entry per request per run in cctv_access_log.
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

echo "[INFO] CCTV approval reminder worker started at " . $now->format('Y-m-d H:i:s') . " Europe/London\n";

try {
    send_approval_reminders($pdo, $now, $tz);
    echo "[INFO] CCTV approval reminder worker finished.\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, "[FATAL] CCTV approval reminder worker error: " . $e->getMessage() . "\n");
    exit(1);
}

/**
 * Main driver: find pending requests with approval tokens and notify approvers.
 */
function send_approval_reminders(PDO $pdo, DateTimeImmutable $now, DateTimeZone $tz): void
{
    if (!function_exists('graphSendMail')) {
        echo "[WARN] graphSendMail() not available; skipping approval reminder emails.\n";
        return;
    }

    // Fetch all primary request rows that:
    //   - are still pending
    //   - have a lead_email
    //   - have an approval token in cctv_approvals (one per incident)
    $sql = "
        SELECT
            r.id,
            r.incident_uid,
            r.requester_email,
            r.requester_name,
            r.lead_email,
            r.camera_name,
            r.camera_multi_json,
            r.start_ts,
            r.end_ts,
            r.reason,
            r.created_at,
            a.token
        FROM cctv_requests r
        INNER JOIN cctv_approvals a
            ON a.request_id = r.id
        WHERE r.status = 'pending'
          AND r.lead_email IS NOT NULL
          AND r.lead_email <> ''
    ";

    $stmt = $pdo->query($sql);

    // Group by approver email
    $byLead = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $leadEmail = strtolower(trim((string)$row['lead_email']));
        if ($leadEmail === '') {
            continue;
        }

        // Optional: skip if we already logged an approval_reminder today for this request
        if (approval_reminder_already_logged_today($pdo, (int)$row['id'])) {
            continue;
        }

        if (!isset($byLead[$leadEmail])) {
            $byLead[$leadEmail] = [];
        }
        $byLead[$leadEmail][] = $row;
    }

    if (!$byLead) {
        echo "[INFO] No pending approvals found; nothing to do.\n";
        return;
    }

    $sendAs = $_ENV['MSGRAPH_SEND_AS_CCTV']
        ?? ($_ENV['MS_GRAPH_SEND_AS_CCTV'] ?? null);

    // Base URL for approval links, following submit_request.php logic:
    // If CCTV_PUBLIC_BASE_URL is set, treat it as the bare host
    // and append /tools/CCTV_Requester.
    // Otherwise, fall back to current host + /tools/CCTV_Requester.
    $base = rtrim(
        $_ENV['CCTV_PUBLIC_BASE_URL']
            ?? ('https://' . ($_SERVER['HTTP_HOST'] ?? 'schooladmin.sjfchs.org.uk') . '/tools/CCTV_Requester'),
        '/'
    );

    if (!empty($_ENV['CCTV_PUBLIC_BASE_URL'])) {
        $base .= '/tools/CCTV_Requester';
    }

    $totalEmails = 0;
    $totalRows   = 0;

    foreach ($byLead as $leadEmail => $rows) {
        $ok = send_single_approver_email($pdo, $leadEmail, $rows, $base, $sendAs, $tz);
        if ($ok) {
            $totalEmails++;
            $totalRows += count($rows);
        }
    }

    echo "[INFO] Sent $totalEmails approval reminder email(s) covering $totalRows pending request(s).\n";
}

/**
 * Check if an approval reminder has already been logged today for this request.
 */
function approval_reminder_already_logged_today(PDO $pdo, int $reqId): bool
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*) AS c
        FROM cctv_access_log
        WHERE request_id = :r
          AND action = 'approval_reminder'
          AND DATE(created_at) = CURDATE()
    ");
    $stmt->execute([':r' => $reqId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return (int)($row['c'] ?? 0) > 0;
}

/**
 * Build and send the email for a single approver.
 *
 * $rows is an array of cctv_requests fields plus the approval token.
 */
function send_single_approver_email(
    PDO $pdo,
    string $leadEmail,
    array $rows,
    string $base,
    ?string $sendAs,
    DateTimeZone $tz
): bool {
    $leadLabel = $leadEmail; // can be upgraded later if you add a nice-name lookup
    $leadEsc   = htmlspecialchars($leadLabel, ENT_QUOTES);

    // Simple subject – count pending requests and include today's date
    $subject = sprintf(
        'Pending CCTV approvals (%d request%s)',
        count($rows),
        count($rows) === 1 ? '' : 's'
    );

    $intro  = "<p>Dear {$leadEsc},</p>";
    $intro .= "<p>This is an automated reminder that you have CCTV request"
        . (count($rows) === 1 ? '' : 's')
        . " awaiting your approval in the CCTV Requester portal.</p>";

    $body   = '';
    $body  .= '<p>Please review and either approve or deny each of the requests listed below:</p>';

    $body  .= '<ul>';

    foreach ($rows as $row) {
        $reqId   = (int)$row['id'];
        $token   = trim((string)$row['token']);
        $tokEsc  = rawurlencode($token);

        $approveUrl = $base . "/scripts/approve.php?token={$tokEsc}&decision=approve";
        $denyUrl    = $base . "/scripts/approve.php?token={$tokEsc}&decision=deny";

        $requesterEmail = trim((string)($row['requester_email'] ?? ''));
        $requesterName  = trim((string)($row['requester_name'] ?? ''));
        $reqLabel       = $requesterName !== '' ? $requesterName : $requesterEmail;

        $start = new DateTimeImmutable($row['start_ts'], $tz);
        $end   = new DateTimeImmutable($row['end_ts'],   $tz);

        $reason = (string)($row['reason'] ?? '');
        $reasonEsc = htmlspecialchars($reason, ENT_QUOTES);

        // Camera summary
        [$camSummary, $cameraNames] = build_camera_summary($row);

        $camSummaryEsc = htmlspecialchars($camSummary, ENT_QUOTES);

        $reqLabelEsc   = htmlspecialchars($reqLabel, ENT_QUOTES);
        $approveEsc    = htmlspecialchars($approveUrl, ENT_QUOTES);
        $denyEsc       = htmlspecialchars($denyUrl, ENT_QUOTES);

        $windowStr = sprintf(
            '%s to %s',
            $start->format('d/m/Y H:i'),
            $end->format('H:i')
        );

        $windowEsc = htmlspecialchars($windowStr, ENT_QUOTES);

        $body .= '<li>';
        $body .= '<p>';
        $body .= '<b>Requester:</b> ' . $reqLabelEsc . '<br>';
        $body .= '<b>Cameras:</b> ' . $camSummaryEsc . '<br>';
        $body .= '<b>Time window:</b> ' . $windowEsc . '<br>';
        if ($reasonEsc !== '') {
            $body .= '<b>Reason:</b> ' . $reasonEsc . '<br>';
        }
        $body .= '<b>Action:</b> '
            . '<a href="' . $approveEsc . '">Approve</a>'
            . ' &nbsp;|&nbsp; '
            . '<a href="' . $denyEsc . '">Deny</a>';
        $body .= '</p>';
        $body .= '</li>';

        // Log that we sent a reminder for this request
        log_approval_reminder($pdo, $reqId, $leadEmail, $token);
    }

    $body .= '</ul>';

    // Optional footer with link to portal home
    $portalBase = rtrim($base, '/');
    $portalLinkEsc = htmlspecialchars($portalBase, ENT_QUOTES);
    $body .= '<p>You can also manage these requests directly in the CCTV Requester portal: '
        . '<a href="' . $portalLinkEsc . '">' . $portalLinkEsc . '</a>.</p>';

    $html = $intro . $body;

    try {
        graphSendMail($leadEmail, $subject, $html, $sendAs);
        echo "[INFO] Sent approval reminder to {$leadEmail} for " . count($rows) . " request(s)\n";
        return true;
    } catch (Throwable $e) {
        error_log('CCTV approval reminder email error for ' . $leadEmail . ': ' . $e->getMessage());
        return false;
    }
}

/**
 * Build a human-friendly camera summary from camera_multi_json / camera_name.
 *
 * Returns [summary_string, camera_name_array].
 */
function build_camera_summary(array $row): array
{
    $cameraNames = [];

    if (!empty($row['camera_multi_json'])) {
        $decoded = json_decode($row['camera_multi_json'], true);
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
        $nm = trim((string)($row['camera_name'] ?? ''));
        if ($nm !== '') {
            $cameraNames[] = $nm;
        }
    }

    $cameraNames = array_values(array_unique($cameraNames));

    // Try to collapse to CAMxx codes for brevity, like other scripts
    $labelCodes = [];
    foreach ($cameraNames as $nm) {
        $nmTrim = trim($nm);
        if ($nmTrim === '') {
            continue;
        }
        if (preg_match('/^(CAM\\d+)/i', $nmTrim, $m)) {
            $labelCodes[] = strtoupper($m[1]);
        } else {
            $labelCodes[] = $nmTrim;
        }
    }
    $labelCodes = array_values(array_unique($labelCodes));

    $summary = $labelCodes ? implode(', ', $labelCodes) : 'CCTV footage';

    return [$summary, $cameraNames];
}

/**
 * Log that an approval reminder was sent for this request.
 */
function log_approval_reminder(PDO $pdo, int $reqId, string $leadEmail, string $token): void
{
    $details = sprintf(
        'Approval reminder sent to %s for token=%s',
        $leadEmail,
        $token
    );

    $stmt = $pdo->prepare("
        INSERT INTO cctv_access_log (request_id, actor_email, actor_name, action, details)
        VALUES (:r, :e, NULL, 'approval_reminder', :d)
    ");
    $stmt->execute([
        ':r' => $reqId,
        ':e' => $leadEmail,
        ':d' => $details,
    ]);
}
