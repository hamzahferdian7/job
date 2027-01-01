<?php
declare(strict_types=1);

namespace App\PaymentReconciliation;

use PDO;
use RuntimeException;
use Throwable;

/** Pengumuman HP hanya untuk pembayaran yang sudah masuk ledger rekening pemilik. */
final class BrimoVoice
{
    /** Pisahkan izin baca suara dari izin mengirim mutasi. Rotasi token bank membatalkan keduanya. */
    public static function provision(PDO $db, int $id, string $bankToken): string
    {
        $token = $id . '.' . bin2hex(random_bytes(32));
        $state = ['voice' => hash('sha256', $token), 'bank' => hash('sha256', $bankToken)];
        $db->prepare("INSERT INTO Settings (`key`,value,createdAt,updatedAt) VALUES (?,?,NOW(),NOW())
            ON DUPLICATE KEY UPDATE value=VALUES(value),updatedAt=NOW()")
            ->execute(['brimo_voice_' . $id, json_encode($state, JSON_THROW_ON_ERROR)]);
        return $token;
    }

    /** Makro kedua tetap berjalan bila mutasi tiba sebelum foto. Jangan bacakan JSON atau kode kesalahan. */
    public static function addMacro(array $download, string $voiceToken): array
    {
        $data = json_decode($download['content'], true, 512, JSON_THROW_ON_ERROR);
        $source = &$data['macroList'][0];
        $source['m_excludeLog'] = true;
        $source['m_actionList'][0]['disableLogging'] = true;
        $source['m_actionList'][0]['requestConfig']['followRedirects'] = false;
        $voice = $source;
        $voice['m_GUID'] = random_int(1, PHP_INT_MAX);
        $voice['m_name'] = 'Suara pembayaran - ' . $download['listener']['sales_name'];
        $voice['m_description'] = 'Bacakan DP dan pelunasan yang sudah cocok di Job. Periksa setiap menit.';
        $base = static fn(string $type): array => [
            'm_classType' => $type, 'm_SIGUID' => random_int(1, PHP_INT_MAX),
            'm_constraintList' => [], 'm_isDisabled' => false, 'm_isOrCondition' => false, 'disableLogging' => true,
        ];
        $voice['m_triggerList'] = [$base('RegularIntervalTrigger') + [
            'm_seconds' => 60, 'm_ignoreReferenceStartTime' => true, 'm_useAlarm' => false,
        ]];
        $request = $source['m_actionList'][0];
        $request['m_SIGUID'] = random_int(1, PHP_INT_MAX);
        $request['requestConfig']['urlToOpen'] .= '?voice=1';
        $request['requestConfig']['headerParams'] = [['paramName' => 'X-Brimo-Voice', 'paramValue' => $voiceToken]];
        $request['requestConfig']['queryParams'] = [];
        $code = $voice['localVariables'][0];
        $ok = $base('MacroDroidVariableConstraint') + [
            'm_variable' => $code, 'dictionaryKeys' => ['keys' => []], 'dictionaryType' => 1,
            'm_intValue' => 200, 'm_intCompareVariable' => false, 'm_intGreaterThan' => false,
            'm_intLessThan' => false, 'm_intNotEqual' => false,
        ];
        $speak = $base('SpeakTextAction') + [
            'm_textToSay' => '{lv=brimo_response}', 'm_locale' => 'id', 'm_speed' => 1.0,
            'm_pitch' => 1.0, 'm_queue' => true, 'm_waitToFinish' => true,
            'm_specifyAudioStream' => true, 'm_audioStream' => 3, 'm_readNumbersIndividually' => false,
        ];
        $speak['m_constraintList'] = [$ok];
        // Hapus kode sukses sebelumnya agar timeout tidak mengulang pengumuman terakhir.
        $reset = $base('SetVariableAction') + [
            'm_variable' => $code, 'm_newIntValue' => 0, 'm_intExpression' => false,
            'm_intValueIncrement' => false, 'm_intValueDecrement' => false, 'm_intRandom' => false,
            'dictionaryKeys' => [], 'dictionaryOrArrayType' => -1, 'createVar' => false,
        ];
        $voice['m_actionList'] = [$reset, $request, $speak];
        $data['macroList'][] = $voice;
        $download['content'] = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
        return $download;
    }

    /** Snapshot saat cocok menentukan DP atau lunas meskipun ada pembayaran berikutnya. */
    public static function sentence(array $row): ?string
    {
        $clean = static fn(string $s): string => trim(preg_replace('/[^\p{L}\p{M}\p{N} .,-]+/u', ' ', $s) ?? '');
        $name = $clean((string)$row['customer_name']);
        $address = $clean((string)$row['customer_address']);
        if ($name === '' || (float)$row['amount'] <= 0) return null;
        $who = mb_substr($name, 0, 80) . ($address !== '' ? ', ' . mb_substr($address, 0, 140) : '');
        $note = (string)$row['match_note'];
        if (str_contains($note, 'Status: Lunas')) return $who . ', lunas.';
        if (!str_contains($note, 'Status: DP,')) return null;
        return 'DP masuk, ' . $who . ', sejumlah ' . number_format((float)$row['amount'], 0, '', '') . ' rupiah.';
    }

    /** Kunci status per perangkat untuk mencegah dua permintaan serentak mengambil transaksi yang sama. */
    public static function claim(PDO $db, string $token): ?string
    {
        if (!preg_match('/^([1-9][0-9]{0,9})\.[0-9a-f]{64}$/D', $token, $m)) throw new RuntimeException('Token tidak sah', 401);
        $id = (int)$m[1];
        $key = 'brimo_voice_' . $id;
        $db->beginTransaction();
        try {
            $auth = $db->prepare("SELECT s.value,l.token_hash,l.sales_identity_key FROM BrimoListeners l
                JOIN Settings s ON s.`key`=? WHERE l.id=? AND l.enabled=1 FOR UPDATE");
            $auth->execute([$key, $id]);
            $listener = $auth->fetch(PDO::FETCH_ASSOC);
            $state = json_decode($listener['value'] ?? '{}', true, 16, JSON_THROW_ON_ERROR);
            if (!$listener || !hash_equals($state['voice'] ?? '', hash('sha256', $token))
                || !hash_equals($state['bank'] ?? '', (string)$listener['token_hash'])) {
                throw new RuntimeException('Token tidak sah', 401);
            }
            // Abaikan mutasi lepas, deposit Mitra, pembayaran yang dibatalkan dan riwayat lama.
            $query = $db->prepare("SELECT b.id,b.match_note,b.amount,j.customer_name,j.customer_address
                FROM BankTransactions b
                JOIN Payments p ON p.id=b.matched_payment_id AND p.transaction_id=b.id AND p.job_id=b.matched_job_id
                JOIN PaymentProofInbox i ON i.id=p.proof_inbox_id AND i.matched_payment_id=p.id
                    AND i.matched_transaction_id=b.id AND i.status='MATCHED'
                JOIN JobDetails j ON j.id=p.job_id AND j.status<>'DELETE'
                WHERE b.listener_id=? AND b.listener_sales_key=? AND b.status='MATCHED' AND b.transaction_type='CR'
                    AND b.matched_at BETWEEN NOW() - INTERVAL 15 MINUTE AND NOW()
                ORDER BY b.matched_at,b.id");
            $query->execute([$id, $listener['sales_identity_key']]);
            $seen = $state['seen'] ?? [];
            $state['seen'] = [];
            $message = null;
            foreach ($query as $row) {
                $bank = (int)$row['id'];
                if (in_array($bank, $seen, true)) {
                    $state['seen'][] = $bank;
                } elseif ($message === null && ($message = self::sentence($row)) !== null) {
                    $state['seen'][] = $bank;
                }
            }
            if ($message !== null) {
                $db->prepare("UPDATE Settings SET value=?,updatedAt=NOW() WHERE `key`=?")
                    ->execute([json_encode($state, JSON_THROW_ON_ERROR), $key]);
            }
            $db->commit();
            return $message;
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->rollBack();
            throw $error;
        }
    }
}
