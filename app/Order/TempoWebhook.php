<?php
declare(strict_types=1);

/** Saat pekerjaan berubah, kirim ID setelah commit. Outbox tetap menyimpan revisi yang gagal. */
final class TempoWebhook
{
    public static function schedule(PDO $db, int $id): void
    {
        $q = $db->prepare("SELECT 1 FROM JobDetails WHERE id=? AND status IN ('SIAP_JEMPUT','DALAM_PENGANTARAN','SELESAI','DELETE') AND " . MitraTempo::sql());
        $q->execute([$id]);
        if (!$q->fetchColumn()) return;
        register_shutdown_function(static function () use ($db, $id): void {
            if ($db->inTransaction()) return;
            if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
            try {
                self::send($db, $id);
            } catch (Throwable $error) {
                error_log("Webhook nota tempo #$id tertunda: " . $error->getMessage());
            }
        });
    }

    /** Akui hanya revisi yang sudah ada ketika permintaan dimulai. */
    public static function send(PDO $db, int $id): void
    {
        $q = $db->prepare("SELECT enqueued_revision FROM JobIntegrationOutbox WHERE job_id=? AND destination='mitra'
            AND enqueued_revision>processed_revision AND locked_at IS NULL");
        $q->execute([$id]);
        $revision = $q->fetchColumn();
        if (!$revision) return;
        $key = trim((string)file_get_contents('/etc/bcm-tempo.key'));
        if (strlen($key)<32) throw new RuntimeException('Kunci sinkronisasi belum siap');
        $body = json_encode(['id'=>$id, 'time'=>time()], JSON_THROW_ON_ERROR);
        $ch = curl_init('http://127.0.0.1:8315/api/tempo-job.php');
        curl_setopt_array($ch, [
            CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>$body, CURLOPT_RETURNTRANSFER=>true,
            CURLOPT_TIMEOUT=>3, CURLOPT_CONNECTTIMEOUT=>1,
            CURLOPT_HTTPHEADER=>['Content-Type: application/json', 'X-Tempo: '.hash_hmac('sha256', 'job:'.$body, $key)],
        ]);
        $result = json_decode((string)curl_exec($ch), true);
        if (curl_getinfo($ch, CURLINFO_HTTP_CODE) !== 200 || ($result['id'] ?? null) !== $id) {
            throw new RuntimeException('Mitra belum mengakui perubahan nota.');
        }
        $db->prepare("UPDATE JobIntegrationOutbox SET processed_revision=GREATEST(processed_revision,?), last_success_at=NOW(),
            last_error=NULL, consecutive_failures=0 WHERE job_id=? AND destination='mitra' AND locked_at IS NULL")
            ->execute([$revision, $id]);
    }
}
