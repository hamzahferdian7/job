# Mitra Image Endpoint

Endpoint read-only:

`GET /api/mitra-image.php?order_number=JO-20260504-002&type=qc&w=800&q=78`

Auth wajib pakai header `X-Mitra-Api-Key`. Key dibaca dari env `MITRA_IMAGE_API_KEY`, atau dari backend-only config `mitra-image-config.php` kalau env belum tersedia.

Contoh test:

```bash
export MITRA_IMAGE_API_KEY='isi-key-di-server'

curl -D headers.txt \
  -H "X-Mitra-Api-Key: $MITRA_IMAGE_API_KEY" \
  -H "Accept: image/webp" \
  "http://127.0.0.1:3003/api/mitra-image.php?order_number=JO-20260504-002&type=qc&w=800&q=78" \
  -o qc.webp
```

Test fallback approved:

```bash
curl -D headers.txt \
  -H "X-Mitra-Api-Key: $MITRA_IMAGE_API_KEY" \
  "http://127.0.0.1:3003/api/mitra-image.php?order_number=JO-20260504-002&type=approved" \
  -o approved.jpg
```

Test 401:

```bash
curl -i "http://127.0.0.1:3003/api/mitra-image.php?order_number=JO-20260504-002&type=qc"
```
