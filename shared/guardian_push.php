<?php

/** Firebase credentials stay on the server. The Android app only registers its device token. */
function guardianPushCall(Database $db, int $account, string $callId, string $mode): void
{
    $config = json_decode((string) env('GUARDIAN_FIREBASE_SERVICE_ACCOUNT'), true);
    if (!is_array($config) || !preg_match('/^[a-z0-9-]+$/D', $config['project_id'] ?? '') ||
        empty($config['client_email']) || empty($config['private_key'])) return;

    $devices = $db->fetchAll("SELECT d.token FROM guardian_portal_devices d JOIN guardian_portal_sessions s ON s.token_hash=d.session_hash
        WHERE d.account_id=? AND s.expires_at>? ORDER BY d.updated_at DESC LIMIT 3", [$account, date('Y-m-d H:i:s')]);
    if (!$devices) return;
    $base64 = static fn(string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    $issued = time();
    $claims = $base64('{"alg":"RS256","typ":"JWT"}') . '.' . $base64(json_encode([
        'iss' => $config['client_email'], 'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
        'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $issued, 'exp' => $issued + 300,
    ], JSON_THROW_ON_ERROR));
    if (!openssl_sign($claims, $signature, $config['private_key'], OPENSSL_ALGO_SHA256)) return;
    [$status, $reply] = guardianPushRequest('https://oauth2.googleapis.com/token', http_build_query([
        'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $claims . '.' . $base64($signature),
    ]), ['Content-Type: application/x-www-form-urlencoded']);
    $bearer = $reply['access_token'] ?? null;
    if ($status !== 200 || !is_string($bearer)) return;
    $endpoint = 'https://fcm.googleapis.com/v1/projects/' . $config['project_id'] . '/messages:send';
    foreach ($devices as $device) {
        $remaining = $issued + 40 - time();
        if ($remaining <= 0) break;
        [$status] = guardianPushRequest($endpoint, json_encode(['message' => [
            'token' => $device['token'],
            'data' => ['type' => 'guardian_call', 'call' => $callId, 'mode' => $mode, 'expires' => (string) ($issued + 40)],
            'android' => ['priority' => 'high', 'ttl' => $remaining . 's'],
        ]], JSON_THROW_ON_ERROR), ['Content-Type: application/json', 'Authorization: Bearer ' . $bearer]);
        if ($status === 404) $db->delete('guardian_portal_devices', 'token=? AND account_id=?', [$device['token'], $account]);
    }
}

function guardianPushRequest(string $url, string $body, array $headers): array
{
    $request = curl_init($url);
    curl_setopt_array($request, [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT_MS => 1000, CURLOPT_TIMEOUT_MS => 2000,
    ]);
    $response = curl_exec($request);
    $status = curl_getinfo($request, CURLINFO_RESPONSE_CODE);
    curl_close($request);
    return [$status, is_string($response) ? json_decode($response, true) : null];
}
