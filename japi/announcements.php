<?php

/**
 * Caption endpoint: admin mengatur alarm, sedangkan akun produksi hanya membaca
 * jadwal dan URL MP3 yang sudah dirender untuk pemutaran TV.
 */
ob_start();
require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/app/Announcement/AnnouncementScheduleService.php';
require_once dirname(__DIR__) . '/app/Audio/TtsAudioGenerator.php';

use App\Announcement\AnnouncementScheduleService;
use App\Audio\TtsAudioGenerator;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

/** Caption respons error: buffer dibersihkan agar warning PHP tidak merusak JSON dashboard. */
function announcementError(string $message, int $status = 400): never
{
    ob_clean();
    http_response_code($status);
    echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

/** Caption autentikasi: endpoint memakai kontrak JWT dashboard yang sama tanpa membawa token ke URL audio. */
function announcementJwt(string $token): array|false
{
    $parts = explode('.', $token);
    if (count($parts) !== 3) return false;
    $signature = base64_decode(strtr($parts[2], '-_', '+/'));
    $expected = hash_hmac('sha256', $parts[0] . '.' . $parts[1], JWT_SECRET, true);
    if (!hash_equals($expected, $signature)) return false;
    $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    if (!$payload || (isset($payload['exp']) && $payload['exp'] < time())) return false;
    return $payload;
}

/** Caption media: URL statis tidak mengandung JWT dan hanya menunjuk file hasil TTS pada backup voice-messages. */
function announcementAudioUrl(TtsAudioGenerator $generator, array $schedule, bool $generate): string
{
    $directory = dirname(__DIR__) . '/voice-messages/';
    if ($generate) {
        $stored = $generator->storeAnnouncement($directory, (string)$schedule['message']);
        return '/voice-messages/' . rawurlencode($stored['filename']);
    }
    $hash = substr(hash('sha256', 'id-ID|' . (string)$schedule['message']), 0, 24);
    $filename = 'announcement_' . $hash . '.mp3';
    return is_file($directory . $filename) && filesize($directory . $filename) >= 500
        ? '/voice-messages/' . rawurlencode($filename)
        : '';
}

/** Caption payload: revision dan kesiapan audio membuat TV dapat mendiagnosis jadwal tanpa menebak. */
function announcementPayload(array $schedules, TtsAudioGenerator $generator, bool $generate): array
{
    return array_map(static function (array $schedule) use ($generator, $generate): array {
        $schedule['audio_url'] = $schedule['enabled']
            ? announcementAudioUrl($generator, $schedule, $generate)
            : '';
        $schedule['audio_ready'] = !$schedule['enabled'] || $schedule['audio_url'] !== '';
        return $schedule;
    }, $schedules);
}

$authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $authorization, $matches)) announcementError('Token tidak ada', 401);
$user = announcementJwt($matches[1]);
if (!$user) announcementError('Token tidak valid', 401);

$pdo = getDB(false);
enforceInternetAccess($pdo, $user);
$service = new AnnouncementScheduleService();
$generator = new TtsAudioGenerator();
$method = $_SERVER['REQUEST_METHOD'];
$isAdmin = ($user['role'] ?? '') === 'ADMIN' || in_array('job_admin', (array)($user['permissions'] ?? []), true);

if ($method === 'GET') {
    $schedules = announcementPayload($service->load($pdo), $generator, false);
    ob_clean();
    echo json_encode([
        'success' => true,
        'timezone' => date_default_timezone_get(),
        'server_epoch_ms' => (int)round(microtime(true) * 1000),
        'schedules' => $schedules,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($method === 'POST') {
    if (!$isAdmin) announcementError('Hanya admin yang bisa mengubah pengumuman', 403);
    $body = json_decode(file_get_contents('php://input'), true);
    if (!is_array($body)) announcementError('Body JSON tidak valid');
    try {
        if (isset($_GET['preview'])) {
            $preview = AnnouncementScheduleService::normalizeList([[
                'id' => 'preview',
                'title' => 'Pratinjau',
                'time' => date('H:i'),
                'message' => (string)($body['message'] ?? ''),
                'weekdays' => [1],
                'repeat_count' => 1,
            ]])[0];
            $preview['audio_url'] = announcementAudioUrl($generator, $preview, true);
            ob_clean();
            echo json_encode(['success' => true, 'announcement' => $preview], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }

        $candidate = AnnouncementScheduleService::normalizeList(is_array($body['schedules'] ?? null) ? $body['schedules'] : []);
        // Caption fail-closed: semua MP3 aktif disiapkan sebelum konfigurasi baru menggantikan jadwal lama.
        $withAudio = announcementPayload($candidate, $generator, true);
        $saved = $service->save($pdo, $candidate);
        notifySSE('announcement_schedule_changed', ['count' => count($saved)]);
        ob_clean();
        echo json_encode([
            'success' => true,
            'timezone' => date_default_timezone_get(),
            'server_epoch_ms' => (int)round(microtime(true) * 1000),
            'schedules' => $withAudio,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    } catch (InvalidArgumentException $error) {
        announcementError($error->getMessage(), 422);
    } catch (Throwable $error) {
        error_log('[announcements] ' . $error->getMessage());
        announcementError($error->getMessage(), 502);
    }
}

announcementError('Method not allowed', 405);
