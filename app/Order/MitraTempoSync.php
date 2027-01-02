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

    /** Alokasi satu rekap dibulatkan sekali per nota. Rincian yang belum cocok tetap terutang. */
    public static function paymentForParts(int $net, array $parts): array
    {
        if (!$parts || $net <= 0) return [0, 0];
        $expected = $parts[0]['design_id'] === null ? 1 : 2;
        if (count($parts) !== $expected || count(array_unique(array_column($parts, 'hid'))) !== $expected) {
            throw new RuntimeException('Periksa tautan rincian rekap tempo yang hilang atau ganda.');
        }
        $total = 0;
        $batches = [];
        foreach ($parts as $part) {
            $amount = (int)$part['harga_total'];
            if ($part['hstatus'] === 'dibatalkan' || $amount <= 0) return [0, 0];
            $total += $amount;
            if (!$part['rekap_id'] || (int)$part['item'] !== $amount) continue;
            $id = $part['rekap_id'];
            $batches[$id] ??= ['sum'=>0, 'batch'=>(int)$part['batch'], 'allocated'=>(int)$part['allocated']];
            $batches[$id]['sum'] += $amount;
        }
        // Caption: hanya pasangan arsip terverifikasi yang boleh memiliki dua harga historis.
        // Nominal Job tidak dijadikan penerimaan baru ketika rekap Mitra sudah tertutup.
        $legacy = $parts[0]['cutting_id'] !== null;
        if ($legacy && $total !== (int)$parts[0]['reference_total']) return [0, 0];
        if ($total !== $net && (!$legacy || $net !== (int)$parts[0]['original_net'])) return [0, 0];
        $paid = 0;
        foreach ($batches as $group) {
            $paid += self::amounts($group['sum'], $group['sum'], $group['batch'], $group['allocated'])[0];
        }
        if ($paid === $total) return [$net, 1];
        return [(int)floor(($paid * $net) / $total), 0];
    }

    /** Satu snapshot memeriksa ID, nomor nota, pemilik deposit dan harga sebelum perubahan. */
    public static function run(PDO $db): int
    {
        $db->beginTransaction();
        try {
            $sql = "SELECT j.id, j.order_number, j.total_price, j.diskon, j.dp_amount, j.is_paid,
                    arc.cutting_id, arc.design_id, arc.reference_total, arc.harga_total AS original_net, h.id AS hid, h.status AS hstatus, h.harga_total, i.harga_total AS item, i.rekap_id,
                    (SELECT SUM(x.harga_total) FROM mitra.rekap_items x WHERE x.rekap_id=i.rekap_id) AS batch,
                    (SELECT SUM(a.amount) FROM mitra.rekap_payment_allocations a
                     JOIN mitra.pembayaran p ON p.id=a.payment_id AND p.user_id=a.user_id
                     WHERE a.rekap_id=i.rekap_id AND a.user_id=h.user_id AND a.amount>0
                     AND p.jumlah >= (SELECT SUM(z.amount) FROM mitra.rekap_payment_allocations z WHERE z.payment_id=p.id)) AS allocated
                FROM JobDetails j
                LEFT JOIN mitra.HelmiJobArchive arc ON arc.job_id=j.id AND BINARY arc.order_number=BINARY j.order_number
                JOIN mitra.helmi h ON (
                    (arc.job_id IS NULL AND h.source_type='job_import' AND h.job_id=j.id AND BINARY h.order_number=BINARY j.order_number)
                    OR (arc.user_id=h.user_id AND h.source_type='dxf' AND h.id IN (arc.cutting_id,arc.design_id))
                )
                JOIN mitra.mitra_tables m ON m.user_id=h.user_id AND m.table_name='helmi'
                LEFT JOIN mitra.rekap_items i ON i.source_table='helmi' AND i.source_id=h.id AND i.user_id=h.user_id
                    AND (BINARY i.order_number <=> BINARY h.order_number)
                LEFT JOIN mitra.rekap_batches b ON b.id=i.rekap_id AND b.user_id=h.user_id
                WHERE j.status<>'DELETE' AND " . MitraTempo::sql('j') . "
                AND (i.id IS NULL OR b.id IS NOT NULL) ORDER BY j.id";
            $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
            $update = $db->prepare("UPDATE JobDetails SET dp_amount=?, is_paid=?, updatedAt=NOW()
                WHERE id=? AND status<>'DELETE' AND BINARY order_number=BINARY ?
                AND total_price <=> ? AND diskon <=> ? AND dp_amount <=> ? AND is_paid <=> ?
                AND " . MitraTempo::sql() . " AND NOT EXISTS (SELECT 1 FROM Payments WHERE job_id=JobDetails.id)");
            $changed = 0;
            // Caption: cutting dan desain lama dapat berada pada dua baris, tetapi hanya satu JO.
            $groups = [];
            foreach ($rows as $row) $groups[$row['id']][] = $row;
            foreach ($groups as $parts) {
                $r = $parts[0];
                $net = (int)round((float)$r['total_price'] - (float)$r['diskon']);
                [$paid, $settled] = self::paymentForParts($net, $parts);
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
