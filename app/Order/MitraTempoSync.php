<?php
declare(strict_types=1);

require_once __DIR__ . '/MitraTempo.php';

/** Baca alokasi aktual agar pembatalan rekap atau deposit juga membuka kembali piutang. */
final class MitraTempoSync
{
    /** Alokasi satu rekap dibagi menurut bobot harga, tanpa menganggap nota lunas sebelum rekap tertutup. */
    public static function amounts(int $net, int $item, int $batch, int $allocated): array
    {
        if ($net <= 0 || $item !== $net || $batch < $net || $allocated <= 0) return [0, 0];
        if ($allocated >= $batch) return [$net, 1];
        return [(int)floor(($net * $allocated) / $batch), 0];
    }

    /** Satu snapshot memeriksa ID, nomor nota, pemilik deposit dan harga sebelum perubahan. */
    public static function run(PDO $db): int
    {
        $db->beginTransaction();
        try {
            $sql = "SELECT j.id, j.order_number, j.total_price, j.diskon, j.dp_amount, j.is_paid,
                    h.id AS hid, h.status AS hstatus, h.harga_total, i.harga_total AS item, i.rekap_id,
                    (SELECT SUM(x.harga_total) FROM mitra.rekap_items x WHERE x.rekap_id=i.rekap_id) AS batch,
                    (SELECT SUM(a.amount) FROM mitra.rekap_payment_allocations a
                     JOIN mitra.pembayaran p ON p.id=a.payment_id AND p.user_id=a.user_id
                     WHERE a.rekap_id=i.rekap_id AND a.user_id=h.user_id AND a.amount>0
                     AND p.jumlah >= (SELECT SUM(z.amount) FROM mitra.rekap_payment_allocations z WHERE z.payment_id=p.id)) AS allocated
                FROM JobDetails j
                JOIN mitra.helmi h ON h.source_type='job_import' AND h.job_id=j.id AND BINARY h.order_number=BINARY j.order_number
                JOIN mitra.mitra_tables m ON m.user_id=h.user_id AND m.table_name='helmi'
                LEFT JOIN mitra.rekap_items i ON i.source_table='helmi' AND i.source_id=h.id AND i.user_id=h.user_id
                    AND BINARY i.order_number=BINARY j.order_number
                LEFT JOIN mitra.rekap_batches b ON b.id=i.rekap_id AND b.user_id=h.user_id
                WHERE j.status<>'DELETE' AND " . MitraTempo::sql('j') . "
                AND (i.id IS NULL OR b.id IS NOT NULL) ORDER BY j.id";
            $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
            $update = $db->prepare("UPDATE JobDetails SET dp_amount=?, is_paid=?, updatedAt=NOW()
                WHERE id=? AND status<>'DELETE' AND BINARY order_number=BINARY ?
                AND total_price <=> ? AND diskon <=> ? AND dp_amount <=> ? AND is_paid <=> ?
                AND " . MitraTempo::sql() . " AND NOT EXISTS (SELECT 1 FROM Payments WHERE job_id=JobDetails.id)");
            $changed = 0;
            $seen = [];
            foreach ($rows as $r) {
                if (isset($seen[$r['id']])) throw new RuntimeException('Nota tempo tercantum dalam beberapa rekap.');
                $seen[$r['id']] = true;
                $net = (int)round((float)$r['total_price'] - (float)$r['diskon']);
                $active = $r['hstatus'] !== 'dibatalkan' && (float)$r['harga_total'] === (float)$net;
                [$paid, $settled] = self::amounts($net, (int)$r['item'], (int)$r['batch'], $active ? (int)$r['allocated'] : 0);
                if ((float)$r['dp_amount'] === (float)$paid && (int)$r['is_paid'] === $settled) continue;
                $update->execute([$paid, $settled, $r['id'], $r['order_number'], $r['total_price'], $r['diskon'], $r['dp_amount'], $r['is_paid']]);
                if (!$update->rowCount()) throw new RuntimeException('Periksa perubahan bersamaan atau pembayaran lokal pada nota tempo.');
                $changed++;
            }
            $db->commit();
            return $changed;
        } catch (Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }
}
