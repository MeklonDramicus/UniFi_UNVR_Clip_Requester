<?php
// File: %ROOT%/src/graph.php
declare(strict_types=1);

/**
 * Microsoft Graph helper functions (standalone-safe)
 * Assumes /config/bootstrap.php has provided env() / env_bool().
 */

function graph_enabled(): bool
{
    return (string)env('MS_GRAPH_TENANT_ID', '') !== ''
        && (string)env('MS_GRAPH_CLIENT_ID', '') !== ''
        && (string)env('MS_GRAPH_CLIENT_SECRET', '') !== '';
}

function graph_endpoint(): string
{
    return rtrim((string)env('MS_GRAPH_ENDPOINT', 'https://graph.microsoft.com/v1.0'), '/');
}

function graph_token_endpoint(): string
{
    $tenantId = (string)env('MS_GRAPH_TENANT_ID', '');
    return "https://login.microsoftonline.com/{$tenantId}/oauth2/v2.0/token";
}

/**
 * Get access token (client credentials).
 * Uses in-request static cache. Optional Redis cache if getRedisClient() exists.
 */
function getGraphAccessToken(): string
{
    if (!graph_enabled()) {
        throw new Exception('Graph is not configured (missing MS_GRAPH_TENANT_ID/CLIENT_ID/CLIENT_SECRET).');
    }

    static $memoToken = null;
    static $memoExpTs = 0;

    $now = time();
    if (is_string($memoToken) && $memoToken !== '' && $memoExpTs > ($now + 30)) {
        return $memoToken;
    }

    // Optional Redis cache
    if (function_exists('getRedisClient')) {
        try {
            $redis = getRedisClient();
            $cached = $redis->get('graph_access_token');
            $cachedExp = (int)($redis->get('graph_access_token_expires') ?: 0);
            if (is_string($cached) && $cached !== '' && $cachedExp > ($now + 30)) {
                $memoToken = $cached;
                $memoExpTs = $cachedExp;
                return $memoToken;
            }
        } catch (Throwable $e) {
            // ignore redis issues; fall back to live token
        }
    }

    $clientId     = (string)env('MS_GRAPH_CLIENT_ID', '');
    $clientSecret = (string)env('MS_GRAPH_CLIENT_SECRET', '');
    $scope        = (string)env('MS_GRAPH_SCOPE', 'https://graph.microsoft.com/.default');

    $postFields = [
        'client_id'     => $clientId,
        'client_secret' => $clientSecret,
        'scope'         => $scope,
        'grant_type'    => 'client_credentials',
    ];

    $ch = curl_init(graph_token_endpoint());
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query($postFields),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 20,
    ]);

    $response = curl_exec($ch);
    $err      = curl_error($ch);
    $http     = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($err) {
        throw new Exception("CURL Error while fetching Graph token: {$err}");
    }
    if ($response === false || $response === '') {
        throw new Exception("Empty response while fetching Graph token (HTTP {$http}).");
    }

    $data = json_decode($response, true);
    if (!is_array($data)) {
        throw new Exception("Invalid JSON while fetching Graph token (HTTP {$http}): {$response}");
    }
    if ($http >= 300) {
        $msg = $data['error_description'] ?? ($data['error'] ?? 'Unknown error');
        throw new Exception("Graph token HTTP {$http}: {$msg}");
    }

    $token = (string)($data['access_token'] ?? '');
    if ($token === '') {
        throw new Exception("Failed to obtain access token from Microsoft: {$response}");
    }

    $expiresIn = (int)($data['expires_in'] ?? 3600);
    $expTs = $now + max(60, $expiresIn);

    $memoToken = $token;
    $memoExpTs = $expTs;

    if (function_exists('getRedisClient')) {
        try {
            $redis = getRedisClient();
            $redis->setEx('graph_access_token', max(60, $expiresIn - 30), $token);
            $redis->setEx('graph_access_token_expires', max(60, $expiresIn - 30), (string)$expTs);
        } catch (Throwable $e) {
            // ignore redis issues
        }
    }

    return $token;
}

function graph_request(string $method, string $url, ?array $jsonBody = null, array $headers = []): array
{
    $accessToken = getGraphAccessToken();

    $hdrs = array_merge([
        "Authorization: Bearer {$accessToken}",
        "Content-Type: application/json",
    ], $headers);

    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_HTTPHEADER     => $hdrs,
    ];

    $method = strtoupper($method);
    if ($method === 'GET') {
        // nothing
    } elseif ($method === 'POST') {
        $opts[CURLOPT_POST] = true;
    } else {
        $opts[CURLOPT_CUSTOMREQUEST] = $method;
    }

    if ($jsonBody !== null) {
        $opts[CURLOPT_POSTFIELDS] = json_encode($jsonBody);
    }

    curl_setopt_array($ch, $opts);

    $resp = curl_exec($ch);
    $err  = curl_error($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($err) {
        throw new Exception("Graph request transport error: {$err}");
    }

    $data = json_decode((string)$resp, true);
    if ($http >= 300) {
        $msg = is_array($data) && isset($data['error']['message']) ? $data['error']['message'] : (string)$resp;
        throw new Exception("Graph API HTTP {$http}: {$msg}");
    }

    return is_array($data) ? $data : [];
}

function getUserDetailsFromGraph(string $objectId): array
{
    $endpoint = graph_endpoint();
    $url = "{$endpoint}/users/{$objectId}?\$select=givenName,surname,mail,displayName,userPrincipalName,id";

    $data = graph_request('GET', $url);

    return [
        'objectId'          => $data['id'] ?? null,
        'givenName'         => $data['givenName'] ?? null,
        'surname'           => $data['surname'] ?? null,
        'mail'              => $data['mail'] ?? null,
        'displayName'       => $data['displayName'] ?? null,
        'userPrincipalName' => $data['userPrincipalName'] ?? null,
    ];
}

function getUserGroupsFromGraph(string $objectId): array
{
    $endpoint = graph_endpoint();
    $url = "{$endpoint}/users/{$objectId}/memberOf?\$select=id,displayName";

    $data = graph_request('GET', $url);

    $groups = [];
    if (isset($data['value']) && is_array($data['value'])) {
        foreach ($data['value'] as $g) {
            if (!isset($g['id'])) continue;
            $groups[] = [
                'id'          => $g['id'],
                'displayName' => $g['displayName'] ?? '',
            ];
        }
    }
    return $groups;
}

/* Redis-cached wrappers */
function getUserDetailsFromGraphCached(string $objectId): array
{
    if (function_exists('getRedisClient')) {
        $redis = getRedisClient();
        $cacheKey = "graph_user_details:{$objectId}";
        $cached = $redis->get($cacheKey);
        if ($cached) return json_decode($cached, true);
        $result = getUserDetailsFromGraph($objectId);
        $redis->setEx($cacheKey, 3600, json_encode($result));
        return $result;
    }
    return getUserDetailsFromGraph($objectId);
}

function getUserGroupsFromGraphCached(string $objectId): array
{
    if (function_exists('getRedisClient')) {
        $redis = getRedisClient();
        $cacheKey = "graph_user_groups:{$objectId}";
        $cached = $redis->get($cacheKey);
        if ($cached) return json_decode($cached, true);
        $result = getUserGroupsFromGraph($objectId);
        $redis->setEx($cacheKey, 3600, json_encode($result));
        return $result;
    }
    return getUserGroupsFromGraph($objectId);
}

function graphSendMail(string $to, string $subject, string $htmlBody, ?string $sendAs = null): void
{
    $sender = $sendAs ?? (string)env('MS_GRAPH_SEND_AS', '');
    if ($sender === '') {
        throw new Exception('No sender configured: set MS_GRAPH_SEND_AS in .env (or pass $sendAs).');
    }

    $msg = [
        'message' => [
            'subject' => $subject,
            'body'    => ['contentType' => 'HTML', 'content' => $htmlBody],
            'toRecipients' => [['emailAddress' => ['address' => $to]]],
        ],
        'saveToSentItems' => 'false',
    ];

    $url = graph_endpoint() . '/users/' . urlencode($sender) . '/sendMail';
    // Graph returns 202 on success; graph_request() treats <300 as OK.
    graph_request('POST', $url, $msg);
}

function graphCreateEvent(string $userUPN, array $event): ?string
{
    $url = graph_endpoint() . '/users/' . urlencode($userUPN) . '/events';
    $data = graph_request('POST', $url, $event);
    return $data['id'] ?? null;
}

function graphDeleteEvent(string $userUPN, string $eventId): void
{
    $url = graph_endpoint() . '/users/' . urlencode($userUPN) . '/events/' . urlencode($eventId);
    graph_request('DELETE', $url);
}