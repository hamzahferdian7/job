<?php
declare(strict_types=1);

namespace App\WhatsApp;

use PDO;
use RuntimeException;

/** Caption: worker membaca WA Utama secara inkremental, jauh dari request PHP-FPM dan hook pengiriman WA. */
final class QuoteIntakeSync
{
    private const NEW_WORK = '/\b(?:mau pesan lagi|pekerjaan baru|pesanan baru|penawaran baru|order baru)\b/iu';

    public function __construct(
        private PDO $pdo,
        private QuoteIntakeStore $store,
        private string $waMedia,
        private string $designs,
        private string $mediaKey,
    ) {}

    public function run(): int
    {
        if ((int)$this->pdo->query("SELECT GET_LOCK('bcm-wa-quote-intake', 0)")->fetchColumn() !== 1) return 0;
        try {
            $this->store->ensureSchema();
            $session = QuoteIntakeMessage::SESSION;
            $cursor = $this->store->cursor($session);
            $isFirstRun = $cursor === null;
            if ($cursor === null) {
                // Caption: aktivasi pertama mengambil maksimal satu hari dari WA Utama.
                $stmt = $this->pdo->prepare('SELECT MIN(id) FROM whatsapp.messages WHERE session_id=? AND timestamp>=NOW()-INTERVAL 1 DAY');
                $stmt->execute([$session]);
                $first = $stmt->fetchColumn();
                $cursor = $first ? (int)$first - 1 : (int)$this->pdo->query('SELECT MAX(id) FROM whatsapp.messages')->fetchColumn();
            }
            $scan = $this->pdo->prepare('SELECT id, session_id, direction, from_number, to_number, body, timestamp,
                message_id, sender_name, is_group, is_deleted, media_type, is_view_once
                FROM whatsapp.messages FORCE INDEX(PRIMARY) WHERE id>? ORDER BY id LIMIT 1200');
            // Caption: overlap sempit menangkap insert terlambat; posisi terbaru tidak mundur saat replay.
            $scan->execute([$isFirstRun ? $cursor : max(0, $cursor - 80)]);
            $changed = 0;
            foreach ($scan->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $cursor = max($cursor, (int)$row['id']);
                if ($row['session_id'] !== $session || $row['is_group'] || $row['is_deleted']
                    || $row['is_view_once'] || !in_array($row['media_type'], [null, 'chat', 'text'], true)) {
                    continue;
                }
                if ($this->consume($row)) ++$changed;
            }
            $this->store->checkpoint($session, $cursor);
            return $changed;
        } finally {
            $this->pdo->query("SELECT RELEASE_LOCK('bcm-wa-quote-intake')")->closeCursor();
        }
    }

    /** Caption: teks pemicu hanya diterima jika percakapan memiliki pesan masuk pelanggan. */
    private function consume(array $row): bool
    {
        $identity = QuoteIntakeMessage::identity($row);
        if (!$identity['key']) return false;
        $body = (string)$row['body'];
        if (QuoteIntakeMessage::isSignal($row)) {
            $summary = QuoteIntakeMessage::summary($body);
            $history = $this->recentChat($row, $identity['aliases']);
            $inbound = array_values(array_filter($history, static fn ($item) => $item['direction'] === 'in'));
            if (!$inbound || strcasecmp((string)($inbound[0]['sender_name'] ?? ''), 'Meta Business Agent') === 0) return false;
            foreach ($inbound as $source) {
                $snapshotIdentity = QuoteIntakeMessage::identity($source);
                $identity['phone'] = $identity['phone'] ?: $snapshotIdentity['phone'];
                $summary['name'] = ($summary['name'] ?? '') ?: self::displayName($source['sender_name']);
                if (!isset($summary['new_work']) && preg_match(self::NEW_WORK, (string)$source['body'])) {
                    $summary['new_work'] = (int)$source['id'];
                }
            }
            $stock = [];
            foreach ([$row, ...$history] as $source) {
                if ($source['direction'] !== 'out') continue;
                if (!preg_match('/(?:\b(?:ready\s+)?stok\b[^.!?]{2,130}|\(\s*[^)]{1,45}\bhabis\s*\))/iu', (string)$source['body'], $match)) continue;
                $note = QuoteIntakeMessage::text($match[0]);
                if (!in_array($note, $stock, true)) $stock[] = $note;
                if (count($stock) >= 3) break;
            }
            $summary['stock_notes'] = $stock;
            if ($summary['uses_photo']) $summary['photo'] = $this->referencePhoto($inbound, (int)($summary['new_work'] ?? 0));
            // Caption: lokasi dan cara penyerahan dipakai bila pelanggan sebenarnya sudah menjawabnya.
            $details = [];
            for ($i = count($history) - 2; $i >= 0; --$i) {
                if ($history[$i]['direction'] === 'in' && $history[$i + 1]['direction'] === 'out') {
                    $details = array_replace($details, self::shippingReply((string)$history[$i]['body'], (string)$history[$i + 1]['body']));
                }
            }
            // Caption: cari pernyataan bahan terakhir dari pelanggan untuk pekerjaan yang sedang diringkas.
            foreach ($inbound as $source) {
                if ((int)$source['id'] < ($summary['new_work'] ?? 0)) break;
                $material = QuoteIntakeMessage::materialSource((string)$source['body']);
                if ($material === '') continue;
                $details['bahan_dari'] = $material;
                break;
            }
            return $this->store->apply($row, $identity, $summary, $details);
        }
        if ($row['direction'] !== 'in') return false;
        $quantity = QuoteIntakeMessage::revisionQuantity($body);
        $changes = $quantity === null ? [] : ['quantity' => $quantity];
        $material = QuoteIntakeMessage::materialSource($body);
        if (($material !== '' || QuoteIntakeMessage::delivery($body) || self::isLocationReplyCandidate($body))
            && $this->store->hasRecentOpen($row['session_id'], $identity, $row['timestamp'])) {
            $history = $this->recentChat($row, $identity['aliases']);
            // Caption: pernyataan bahan pesanan baru ditahan sampai ada ringkasan untuk pesanan itu.
            if ($material !== '' && !preg_match(self::NEW_WORK, $body)) {
                $canUpdateMaterial = true;
                foreach ($history as $previous) {
                    if (QuoteIntakeMessage::isSignal($previous)) break;
                    if ($previous['direction'] === 'in' && preg_match(self::NEW_WORK, (string)$previous['body'])) {
                        $canUpdateMaterial = false;
                        break;
                    }
                }
                if ($canUpdateMaterial) $changes['bahan_dari'] = $material;
            }
            if ($material === '' && ($history[0]['direction'] ?? '') === 'out') {
                $changes += self::shippingReply($body, (string)$history[0]['body']);
            }
        }
        return $this->store->apply($row, $identity, null, $changes);
    }

    /** Caption: histori dibatasi per sesi, alias, waktu, dan pesan sumber agar pekerjaan lama tidak tercampur. */
    private function recentChat(array $message, array $aliases): array
    {
        if (!$aliases) return [];
        $params = implode(',', array_fill(0, count($aliases), '?'));
        $stmt = $this->pdo->prepare("SELECT id,direction,from_number,to_number,body,media_url,media_type,sender_name,message_id
            FROM whatsapp.messages FORCE INDEX(idx_session_timestamp)
            WHERE session_id=? AND timestamp BETWEEN DATE_SUB(?, INTERVAL 45 MINUTE) AND ? AND id<?
              AND is_group=0 AND COALESCE(is_deleted,0)=0 AND COALESCE(is_view_once,0)=0
              AND ((direction='in' AND from_number IN ({$params})) OR (direction='out' AND to_number IN ({$params})))
            ORDER BY id DESC LIMIT 48");
        $stmt->execute([$message['session_id'], $message['timestamp'], $message['timestamp'], $message['id'], ...$aliases, ...$aliases]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function isLocationReplyCandidate(string $answer): bool
    {
        return preg_match("~^[\\p{L}\\d][\\p{L}\\d ,.'()/\-]{1,119}$~uD", QuoteIntakeMessage::text($answer)) === 1;
    }

    /** Caption: jawaban pendek dianggap lokasi atau pilihan serah hanya jika pertanyaan terakhir cocok. */
    private static function shippingReply(string $answer, string $question): array
    {
        $answer = QuoteIntakeMessage::text($answer);
        $changes = [];
        if (preg_match('/\b(?:ambil|jemput|dikirim|kirim|diantar|antar)\b/iu', $question)) {
            $delivery = QuoteIntakeMessage::delivery($answer);
            if ($delivery) $changes['delivery'] = $delivery;
        }
        if (preg_match('/\b(?:lokasi|alamat)\b.{0,55}\b(?:mana|kak|pak|bu)\b/iu', $question)
            && self::isLocationReplyCandidate($answer)
            && !QuoteIntakeMessage::delivery($answer)
            && QuoteIntakeMessage::materialSource($answer) === ''
            && !preg_match('/^(?:iya|ya|ok|oke|okok|makasih|terima kasih)\b/iu', $answer)) {
            $changes['address'] = $answer;
        }
        return $changes;
    }

    private static function displayName(mixed $name): string
    {
        $value = trim((string)$name);
        return preg_match('/\p{L}/u', $value) && !str_ends_with($value, '@lid') ? mb_substr($value, 0, 150) : '';
    }

    /** Caption: simpan satu foto motif yang sah di designs agar tetap tersedia setelah menjadi SQ. */
    private function referencePhoto(array $inbound, int $fromId): string
    {
        foreach ($inbound as $row) {
            if ((int)$row['id'] < $fromId || $row['media_type'] !== 'image' || empty($row['message_id'])
                || !preg_match('/\b(?:motif|model|contoh|bentuk|desain|seperti|kayak|kaya|referensi)\b/iu', (string)$row['body'])
                || preg_match('/\b(?:transfer|bukti bayar|rekening|pelunasan)\b/iu', (string)$row['body'])) continue;
            if (!preg_match('~^/chat/media/([a-z0-9._%+-]+)$~iD', (string)$row['media_url'], $match)) continue;
            $name = rawurldecode($match[1]);
            if ($name !== basename($name) || !preg_match('/\.(?:jpeg|jpg|png|webp)$/iD', $name)) continue;
            $file = $this->waMedia . '/' . $name;
            if (!is_file($file) || is_link($file) || ($size = filesize($file)) === false || $size > 12 * 1024 * 1024) continue;
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file);
            $ext = ['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'][$mime] ?? '';
            if (!$ext) continue;
            $folder = $this->designs . '/wa-intake';
            if (!is_dir($folder) && !mkdir($folder, 0755) && !is_dir($folder)) throw new RuntimeException('Folder foto WA Intake tidak tersedia.');
            $filename = hash_hmac('sha256', (string)$row['message_id'], $this->mediaKey) . '.' . $ext;
            $target = $folder . '/' . $filename;
            if (!is_file($target)) {
                $temporary = tempnam($folder, '.wa-');
                if (!$temporary) throw new RuntimeException('Buffer foto WA Intake tidak tersedia.');
                try {
                    if (!copy($file, $temporary) || !chmod($temporary, 0644) || !rename($temporary, $target)) {
                        throw new RuntimeException('Foto WA Intake gagal disimpan.');
                    }
                } finally {
                    if (is_file($temporary)) unlink($temporary);
                }
            }
            return '/designs/wa-intake/' . $filename;
        }
        return '';
    }
}
