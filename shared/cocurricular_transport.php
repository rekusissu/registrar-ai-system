<?php

function cocurricularReply(int $status, ?array $data = null): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode(['data' => $data], JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function cocurricularRequest(?string $key): array
{
    if (!$key || !preg_match('/^[a-f0-9]{64}$/D', $key)) {
        cocurricularReply(503);
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        cocurricularReply(405);
    }
    if (!hash_equals($key, $_SERVER['HTTP_X_INTEGRATION_KEY'] ?? '')) {
        cocurricularReply(403);
    }
    $body = json_decode(file_get_contents('php://input', false, null, 0, 4097), true);
    if (!is_array($body)) {
        cocurricularReply(400);
    }
    return $body;
}

function cocurricularLookup(?string $base, string $path, ?string $key, array $body): ?array
{
    $parts = parse_url((string) $base);
    $host = $parts['host'] ?? '';
    $scheme = $parts['scheme'] ?? '';
    $local = in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
    if (!$host || ($scheme !== 'https' && !($local && $scheme === 'http'))
        || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts))
        || !$key || !preg_match('/^[a-f0-9]{64}$/D', $key)) {
        throw new RuntimeException('Co-curricular connection is unavailable.');
    }

    $context = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => "Content-Type: application/json\r\nAccept: application/json\r\nConnection: close\r\nX-Integration-Key: " . $key,
        'content' => json_encode($body, JSON_THROW_ON_ERROR),
        'follow_location' => 0,
        'ignore_errors' => true,
        'timeout' => 3,
    ]]);
    $response = @file_get_contents(rtrim($base, '/') . $path, false, $context, 0, 65537);
    $result = $response === false || strlen($response) > 65536 ? null : json_decode($response, true);
    if (!preg_match('~^HTTP/\S+ 200(?: |$)~', $http_response_header[0] ?? '')
        || !is_array($result) || !array_key_exists('data', $result)
        || ($result['data'] !== null && !is_array($result['data']))) {
        throw new RuntimeException('Co-curricular lookup failed.');
    }
    return $result['data'];
}
