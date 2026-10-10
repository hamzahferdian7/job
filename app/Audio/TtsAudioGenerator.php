<?php

namespace App\Audio;

use RuntimeException;

/** Caption audio: generator menyimpan MP3 TTS sekali agar alarm TV tidak bergantung internet saat waktu berbunyi. */
final class TtsAudioGenerator
{
    /** Caption hasil: nama berbasis hash membuat pesan yang sama memakai ulang file yang sudah terverifikasi. */
    public function storeAnnouncement(string $directory, string $text): array
    {
        $directory = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (!is_dir($directory) && !mkdir($directory, 02775, true) && !is_dir($directory)) {
            throw new RuntimeException('Folder audio pengumuman tidak dapat dibuat.');
        }
        $hash = substr(hash('sha256', 'id-ID|' . $text), 0, 24);
        $filename = 'announcement_' . $hash . '.mp3';
        $path = $directory . $filename;
        if (is_file($path) && filesize($path) >= 500) return ['filename' => $filename, 'path' => $path];

        $lock = fopen($path . '.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Audio pengumuman sedang diproses perangkat lain.');
        try {
            if (is_file($path) && filesize($path) >= 500) return ['filename' => $filename, 'path' => $path];
            $audio = $this->fetchMp3($text);
            $temporary = $path . '.tmp.' . getmypid();
            if (file_put_contents($temporary, $audio, LOCK_EX) === false) {
                throw new RuntimeException('Audio pengumuman gagal ditulis.');
            }
            chmod($temporary, 0644);
            if (!rename($temporary, $path)) {
                @unlink($temporary);
                throw new RuntimeException('Audio pengumuman gagal dipasang secara atomik.');
            }
            chmod($path, 0644);
            return ['filename' => $filename, 'path' => $path];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
            @unlink($path . '.lock');
        }
    }

    /** Caption unduhan: teks panjang dibagi per kata dan setiap respons wajib berisi MP3 yang masuk akal. */
    public function fetchMp3(string $text): string
    {
        $audio = '';
        foreach ($this->splitText($text) as $chunk) {
            $url = 'https://translate.google.com/translate_tts?ie=UTF-8&tl=id&client=tw-ob&q=' . rawurlencode($chunk);
            $context = stream_context_create(['http' => [
                'method' => 'GET',
                'header' => "User-Agent: Mozilla/5.0\r\nAccept: audio/mpeg,*/*\r\n",
                'timeout' => 12,
            ]]);
            $part = @file_get_contents($url, false, $context);
            if ($part === false || strlen($part) < 500) {
                throw new RuntimeException('Gagal membuat audio TTS. Periksa internet server lalu coba lagi.');
            }
            $audio .= $part;
        }
        return $audio;
    }

    /** Caption pemenggalan: batas pendek menjaga layanan TTS menerima kalimat Indonesia tanpa memotong kata. */
    private function splitText(string $text, int $maxLength = 180): array
    {
        $words = preg_split('/\s+/u', trim($text)) ?: [];
        $chunks = [];
        $current = '';
        foreach ($words as $word) {
            if ($word === '') continue;
            $next = $current === '' ? $word : $current . ' ' . $word;
            if (strlen($next) > $maxLength && $current !== '') {
                $chunks[] = $current;
                $current = $word;
            } else {
                $current = $next;
            }
        }
        if ($current !== '') $chunks[] = $current;
        return $chunks ?: [$text];
    }
}
