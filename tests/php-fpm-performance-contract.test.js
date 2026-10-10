'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..');
const pool = fs.readFileSync(path.join(root, 'config/php-fpm-dashboard.conf'), 'utf8');
const installer = fs.readFileSync(path.join(root, 'scripts/install-dashboard-php-fpm.sh'), 'utf8');
const jobsApi = fs.readFileSync(path.join(root, 'japi/jobs.php'), 'utf8');
const statsApi = fs.readFileSync(path.join(root, 'japi/stats.php'), 'utf8');

/** Caption kapasitas: nilai konservatif dan slowlog harus tetap menjadi kontrak deployment. */
assert.match(pool, /^pm\.max_children = 8$/m);
assert.match(pool, /^pm\.max_requests = 400$/m);
assert.match(pool, /^request_slowlog_timeout = 2s$/m);
assert.match(pool, /^slowlog = \/var\/log\/php8\.3-fpm-dashboard-slow\.log$/m);
assert.match(pool, /^php_admin_value\[upload_max_filesize\] = 10M$/m);
assert.match(installer, /php-fpm8\.3 -t/);
assert.match(installer, /systemctl reload php8\.3-fpm\.service/);

/** Caption jalur baca: request dashboard tidak boleh menjalankan pemeriksaan migrasi berulang. */
assert.match(jobsApi, /\$pdo\s*=\s*getDB\(\$method !== 'GET'\)/);
assert.match(statsApi, /\$pdo\s*=\s*getDB\(false\)/);

console.log('PHP-FPM performance contract tests: OK');
