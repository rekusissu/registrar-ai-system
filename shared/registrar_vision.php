<?php

function registrarVisionFlag(string $key): bool
{
    if (function_exists('env')) return env($key, '0') === '1';
    $value = $_SERVER[$key] ?? $_ENV[$key] ?? getenv($key);
    if ($value === false && function_exists('apache_getenv')) $value = apache_getenv($key);
    return trim((string) $value, " \"'") === '1';
}

function registrarVisionImage(string $encoded, int $maxSide = 1600): ?array
{
    if (strlen($encoded) > 2000000) return null;
    $bytes = base64_decode($encoded, true);
    if ($bytes === false || $bytes === '') return null;
    $info = @getimagesizefromstring($bytes);
    $mime = $info['mime'] ?? '';
    if (!in_array($mime, ['image/jpeg', 'image/png'], true)
        || max($info[0], $info[1]) > $maxSide) return null;
    return ['bytes' => $bytes, 'mime' => $mime];
}

function registrarVision(string $action, array $payload): array
{
    $token = env('REGISTRAR_VISION_TOKEN', '');
    if ($token === '') {
        $secret = json_decode((string) @file_get_contents(__DIR__ . '/../storage/registrar-vision-secret.json'), true);
        $token = (string) ($secret['token'] ?? '');
    }
    if (!function_exists('curl_init') || strlen($token) < 32) {
        return ['ok' => false, 'unavailable' => true, 'message' => 'The photo checker is unavailable. Contact your administrator.'];
    }
    $request = curl_init('http://127.0.0.1:8769/' . $action);
    curl_setopt_array($request, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $token],
        CURLOPT_CONNECTTIMEOUT_MS => 500,
        CURLOPT_TIMEOUT_MS => 4000,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_NOPROXY => '127.0.0.1',
    ]);
    $raw = curl_exec($request);
    $status = curl_getinfo($request, CURLINFO_RESPONSE_CODE);
    curl_close($request);
    $result = is_string($raw) && $status === 200 ? json_decode($raw, true) : null;
    return is_array($result) ? $result
        : ['ok' => false, 'unavailable' => true, 'message' => 'The photo checker is unavailable. Contact your administrator.'];
}

function registrarVisionPhotoCheck(string $encoded): array
{
    $image = registrarVisionImage($encoded);
    if ($image === null) {
        return ['ok' => false, 'message' => 'Choose a JPEG or PNG under 1.5 MB and no larger than 1600 pixels per side.'];
    }
    return registrarVision('quality', ['image' => $encoded]);
}

function registrarVisionStudentDocument(array $row): ?string
{
    require_once __DIR__ . '/stored_file.php';
    $path = storedFileDiskPath($row['file_path'] ?? null);
    if (!$path || !is_file($path) || filesize($path) > 1500000) return null;
    $bytes = file_get_contents($path);
    if ($bytes === false) return null;
    $encoded = base64_encode($bytes);
    return registrarVisionImage($encoded) ? $encoded : null;
}

function registrarVisionPossibleStaff($db, array $feature): ?int
{
    $best = 0.0;
    $runnerUp = 0.0;
    $candidate = null;
    foreach ($db->fetchAll("SELECT p.user_id, p.face_feature FROM user_identity_photos p
        JOIN users u ON u.id=p.user_id WHERE u.is_active=1 AND u.role <> 'student'") as $row) {
        $reference = json_decode($row['face_feature'], true);
        if (!is_array($reference) || count($reference) !== count($feature)) continue;
        $score = 0.0;
        foreach ($feature as $index => $value) $score += $value * ($reference[$index] ?? 0);
        if ($score > $best) {
            $runnerUp = $best;
            $best = $score;
            $candidate = (int) $row['user_id'];
        } elseif ($score > $runnerUp) {
            $runnerUp = $score;
        }
    }
    // Pilot thresholds. Candidate only, never a confirmed identity.
    return $best >= .60 && $best - $runnerUp >= .08 ? $candidate : null;
}


function saveUserIdentityPhoto($db, int $userId, array $checked): void
{
    $photo = registrarVisionImage($checked['normalized'] ?? '');
    if (!$photo || !is_array($checked['feature'] ?? null)) throw new RuntimeException('Missing checked portrait.');
    $db->query("INSERT INTO user_identity_photos (user_id,mime,photo,face_feature) VALUES (?,?,?,?)
        ON DUPLICATE KEY UPDATE mime=VALUES(mime),photo=VALUES(photo),
        face_feature=VALUES(face_feature),checked_at=NOW()",
        [$userId, $photo['mime'], $photo['bytes'], json_encode($checked['feature'], JSON_THROW_ON_ERROR)]);
}
