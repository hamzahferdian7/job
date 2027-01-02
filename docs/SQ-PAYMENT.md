# Tautan pembayaran SQ

Pasang tabel sekali sebelum mengaktifkan rute /p/. Kode pensiun tetap dicadangkan agar chat lama tidak membuka transaksi lain. Batasi permintaan di Nginx dan jangan mencatat URL pembayaran.

```sql
CREATE TABLE SqPaymentLinks (
 code CHAR(6) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 sq_id BIGINT UNSIGNED NULL UNIQUE,
 binding CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL
) ENGINE=InnoDB;
```
