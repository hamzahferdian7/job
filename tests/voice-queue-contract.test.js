'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..');
const read = relative => fs.readFileSync(path.join(root, relative), 'utf8');
const dashboard = read('index.html');
const endpoint = read('japi/voice.php');
const queue = read('app/Audio/VoiceTtsQueue.php');
const worker = read('tools/process-voice-tts.php');
const service = read('systemd/dashboard-voice-tts.service');

/** Caption kontrak upload: rekaman browser wajib multipart biner dan endpoint tetap membatasi format/ukuran. */
const sendVoice = dashboard.match(/async function sendVoice\(\)[\s\S]+?\n}\n\nasync function loadAdminRange/)?.[0] || '';
assert.match(sendVoice, /new FormData\(\)/);
assert.match(sendVoice, /formData\.append\('audio', _audioBlob/);
assert.doesNotMatch(sendVoice, /readAsDataURL/);
assert.match(endpoint, /\$_FILES\['audio'\]/);
assert.match(endpoint, /8 \* 1024 \* 1024/);
assert.match(endpoint, /move_uploaded_file/);
assert.doesNotMatch(endpoint, /data:audio|\$decoded\s*=\s*base64_decode/);

/** Caption kontrak TTS: endpoint hanya enqueue; unduhan eksternal berada di worker yang dapat restart. */
assert.match(endpoint, /\$voiceTtsQueue->enqueue/);
assert.match(endpoint, /jOk\(\['queued' => true, 'message' => \$message\], 202\)/);
assert.doesNotMatch(endpoint, /translate_tts|fetchTtsMp3|file_get_contents\(\$url/);
assert.match(queue, /processing_status='PENDING'/);
assert.match(queue, /processing_status='PROCESSING'/);
assert.match(queue, /processing_status='READY'/);
assert.match(queue, /processing_status='FAILED'/);
assert.match(worker, /\$queue->processOne\(\)/);
assert.match(service, /Restart=always/);
assert.match(service, /process-voice-tts\.php/);

console.log('voice queue contract tests: OK');
