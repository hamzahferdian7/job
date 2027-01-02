<?php
declare(strict_types=1);

/** Harga desain ditentukan admin. Panjang motif hanya dipakai untuk cutting. */
final class TempoDesign
{
    public static function quote(PDO $db, array $job): array
    {
        if (!MitraTempo::applies($job) || !in_array($job['status'], ['SIAP_JEMPUT','DALAM_PENGANTARAN','SELESAI'], true)
            || $job['is_paid'] || (float)$job['dp_amount'] || (float)$job['diskon']) {
            throw new DomainException('Nota sudah dibayar atau perlu diperiksa di Mitra.');
        }
        $size = json_decode($job['ukuran_items'] ?? '', true);
        $item = $size['items'][0] ?? [];
        $extras = json_decode($job['extra_charges'] ?: '[]', true);
        $charge = $extras[0] ?? null;
        $old = (int)($charge['amount'] ?? 0);
        $base = (int)$job['total_price'] - $old;
        // Nota hasil pemulihan boleh menerima desain tanpa mengisi harga cutting fiktif.
        $waiting = (float)$job['total_price'] === 0.0 && !$extras && is_array($extras)
            && empty($size['items']) && empty($size[0]);
        if (!$waiting && ($base <= 0 || ($size['source'] ?? '') !== 'helmi_titanium' || count($size['items'] ?? []) !== 1
            || (int)($item['total'] ?? 0) !== $base || !is_array($extras) || !array_is_list($extras)
            || ($extras && (count($extras) !== 1 || ($charge['name'] ?? '') !== 'Biaya Desain' || empty($charge['included']))))) {
            throw new DomainException('Periksa harga cutting dan rincian biaya lebih dulu.');
        }
        // Nota lama tetap memakai panjang dan nominal cutting yang sudah diverifikasi di Mitra.
        $q = $db->prepare("SELECT h.id,h.items_json,h.harga_total,h.panjang_cm,h.keterangan,h.is_paid,h.is_settled,h.dp_amount,h.status,
            a.cutting_id,a.design_id,a.reference_total,
            EXISTS(SELECT 1 FROM mitra.rekap_items i WHERE i.source_table='helmi' AND i.source_id=h.id) booked
            FROM (SELECT ? jid, ? num) j
            LEFT JOIN mitra.HelmiJobArchive a ON a.job_id=j.jid AND BINARY a.order_number=BINARY j.num
            JOIN mitra.helmi h ON (a.job_id IS NULL AND h.source_type='job_import' AND h.job_id=j.jid AND BINARY h.order_number=BINARY j.num)
                OR (h.user_id=a.user_id AND h.source_type='dxf' AND h.id IN (a.cutting_id,a.design_id))
            ORDER BY h.id=a.cutting_id DESC");
        $q->execute([$job['id'], $job['order_number']]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        $h = $rows[0] ?? [];
        if (count($rows) !== (isset($h['design_id']) ? 2 : 1)) throw new DomainException('Periksa tautan nota Mitra.');
        foreach ($rows as $r) {
            if ($r['booked'] || $r['is_paid'] || $r['is_settled'] || (float)$r['dp_amount'] || $r['status']==='dibatalkan') {
                throw new DomainException('Nota terkunci. Periksa rekap dan pembayaran di Mitra.');
            }
        }
        $legacy = isset($h['cutting_id']);
        if ($waiting) {
            $fee = (int)($job['pending_design_fee'] ?? 0);
            $items = json_decode($h['items_json'] ?: '[]',true);
            $remote = (int)($items[1]['total'] ?? 0);
            if ($legacy || (float)$h['harga_total'] || !is_array($items) || count($items)>2
                || (float)($items[0]['total'] ?? 0) || (isset($items[1]) &&
                    (($items[1]['type'] ?? '') !== 'pending_design' || !$fee || $remote !== $fee))) {
                throw new DomainException('Periksa rincian sementara di Mitra.');
            }
            return ['cut'=>0,'length'=>null,'measure'=>null,'legacy'=>false,'waiting'=>true,
                'fee'=>$fee ?: null,'pending'=>$remote!==$fee,'remote'=>$remote,
                'revision'=>hash('sha256',json_encode([$job['id'],$fee,$rows]))];
        }
        $cut = $legacy ? (int)$h['harga_total'] : $base;
        $length = (float)($legacy ? $h['panjang_cm'] : $item['line_length_cm']);
        $remote = (int)($rows[1]['harga_total'] ?? 0);
        $sum = $legacy ? $cut + $remote : (int)$h['harga_total'];
        if ($cut <= 0 || $length <= 0 || ($legacy && ($sum !== (int)$h['reference_total'] || $h['keterangan'] !== 'Jasa Cutting'
            || (isset($rows[1]) && $rows[1]['keterangan'] !== 'Biaya Desain')))
            || (!$legacy && $sum !== (int)$job['total_price'] && $sum !== ($charge['previous_total'] ?? null))) {
            throw new DomainException('Harga Job dan Mitra perlu diperiksa.');
        }
        return ['cut'=>$cut, 'length'=>$length, 'measure'=>$item['cutting'] ?? null, 'legacy'=>$legacy,
            'recovered'=>!empty($charge['recovered_design']), 'fee'=>$charge ? $old : ($remote ?: null), 'remote'=>$sum,
            'pending'=>isset($charge['previous_total']) && $sum !== (int)$job['total_price'],
            'revision'=>hash('sha256', json_encode([$job['total_price'],$job['extra_charges'],$job['ukuran_items'],$rows]))];
    }

    /** Kunci satu JO dan ganti satu komponen, termasuk ketika tombol simpan ditekan ulang. */
    public static function save(PDO $db, int $id, array $input, string $actor): void
    {
        $fee = $input['fee'] ?? null;
        if (!is_int($fee) || $fee < 1 || $fee > 2147483647) throw new DomainException('Isi biaya desain dalam rupiah penuh.');
        $q = $db->prepare('SELECT * FROM JobDetails WHERE id=? FOR UPDATE');
        $q->execute([$id]);
        $job = $q->fetch(PDO::FETCH_ASSOC);
        if (!$job) throw new DomainException('Nota tidak ditemukan.');
        $v = self::quote($db, $job);
        if ($v['revision'] !== ($input['revision'] ?? '') || ($v['pending'] && $fee !== $v['fee'])) {
            throw new DomainException('Buka ulang nota dan periksa sinkronisasi sebelum mengubah biaya.');
        }
        // Biaya menunggu cutting disimpan terpisah dari omzet, DP dan tagihan final.
        if (!empty($v['waiting'])) {
            if ($v['fee'] !== null && $v['fee'] !== $fee) throw new DomainException('Desain sudah tersimpan.');
            if ($v['fee'] === null) {
                $db->prepare('UPDATE JobDetails SET pending_design_fee=?,updatedAt=NOW() WHERE id=?')->execute([$fee,$id]);
                addHistory($db,$id,$job['status'],$job['status'],$actor,"Biaya desain Rp$fee tersimpan. Menunggu harga cutting.");
            }
            enqueueJobIntegrationSync($db,$id,true,false);
            return;
        }
        if (!empty(json_decode($job['extra_charges'] ?: '[]',true)[0]['recovered_design']) && $fee !== $v['fee']) {
            throw new DomainException('Biaya desain sudah termasuk dalam harga hasil pemulihan.');
        }
        $total = $v['cut'] + $fee;
        $size = json_decode($job['ukuran_items'], true);
        if ($v['legacy']) {
            $item = &$size['items'][0];
            $item['harga_pcs'] = $item['total'] = $v['cut'];
            $item['panjang'] = $item['line_length_cm'] = $v['length'];
            $item['catatan'] = preg_replace('/panjang garis [0-9.]+ cm/', 'panjang garis '.number_format($v['length'],2,'.','').' cm', $item['catatan'] ?? '');
        }
        $json = json_encode($size, JSON_THROW_ON_ERROR);
        $extra = json_encode([['name'=>'Biaya Desain','amount'=>$fee,'included'=>true,'note'=>'Helmi Titanium',
            'previous_total'=>$v['remote']]], JSON_THROW_ON_ERROR);
        if ($v['fee'] !== $fee || (int)$job['total_price'] !== $total) {
            $notes = $job['notes'];
            if ($v['legacy'] && $notes) {
                $notes = preg_replace('/panjang garis [0-9.]+ cm/', 'panjang garis '.number_format($v['length'],2,'.','').' cm', $notes);
            }
            $db->prepare('UPDATE JobDetails SET total_price=?,extra_charges=?,ukuran_items=?,notes=?,updatedAt=NOW() WHERE id=?')
                ->execute([$total,$extra,$json,$notes,$id]);
            $db->prepare("UPDATE ExternalJobRequests SET line_length_cm=?,line_price=?,design_fee=?,total_price=?,items_json=?,updated_at=NOW()
                WHERE imported_job_id=? AND source_type='helmi_folder'")
                ->execute([$v['length'],$v['cut'],$fee,$total,$json,$id]);
            addHistory($db,$id,$job['status'],$job['status'],$actor,"Biaya desain Rp$fee. Total ".$job['total_price']." menjadi Rp$total.");
        }
        enqueueJobIntegrationSync($db,$id,true,false);
    }
}
