<?php
declare(strict_types=1);

/** Caption: operator menyiapkan tabel secara eksplisit sebelum mengaktifkan passkey di HTTPS. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/db.php';

$pdo = getDB(false);
$pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS DashboardPasskeys (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    credential_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    credential_id VARBINARY(1023) NOT NULL,
    public_key TEXT CHARACTER SET ascii NOT NULL,
    sign_count INT UNSIGNED NOT NULL DEFAULT 0,
    password_binding CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    label VARCHAR(60) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_used_at DATETIME DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_dashboard_passkey_credential (credential_hash),
    KEY ix_dashboard_passkey_account (user_id, password_binding, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL);
echo "Tabel DashboardPasskeys siap.\n";
