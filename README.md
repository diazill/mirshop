# MirShop Dashboard

Dashboard admin dan API untuk toko pakan ternak, unggas, dan makanan hewan peliharaan. Proyek ini adalah **sumber data tunggal** untuk tiga aplikasi:

| Aplikasi | Pengguna | Memakai |
|---|---|---|
| **Dashboard admin** (proyek ini, Filament) | Owner, admin | Panel web di `/admin` |
| **Aplikasi HP staf** (Flutter, offline-first) | Kasir, staf gudang | API `/api/v1` dengan token login |
| **Toko online** (Next.js) | Pembeli | API publik `/api/v1/products`, akun pelanggan `/api/v1/customer/*` |

Aplikasi lain tidak boleh terhubung langsung ke database. Semua akses data lewat API ini.

## Fitur

**Produk dan stok**
- Satuan dinamis per produk (Pcs, Kg, Karung, Bungkus, Dus, …) dengan konversi ke satuan dasar. Stok disimpan satu angka dalam satuan dasar dan boleh desimal (mis. jual 2,5 kg dari karung).
- Harga eceran/grosir per satuan dengan minimal jumlah, barcode per satuan, foto produk.
- Riwayat mutasi stok yang tidak bisa diubah, koreksi stok dengan alasan, stok opname, dan perintah cek kecocokan stok.

**Pembelian**
- Pembelian ke pemasok, penerimaan barang, HPP rata-rata bergerak, pembatalan yang mengembalikan stok.

**Penjualan kasir**
- Nota online dengan harga dihitung server, idempotensi (`Idempotency-Key`) agar kiriman ulang tidak tercatat dua kali.
- Pembayaran tunai (dengan kembalian), transfer, QRIS. Pembatalan hanya oleh owner, dan stok dikembalikan.
- Pelanggan (opsional di nota), info toko untuk kepala struk, ringkasan penjualan harian per metode dan per jam.

**Aplikasi HP offline-first**
- Perangkat terdaftar; token login terikat ke perangkat dan bisa dicabut.
- Sinkron katalog (lengkap atau perubahan sejak sinkron terakhir, termasuk data terhapus).
- Kirim banyak nota offline sekaligus. Nota yang harganya beda, di bawah HPP, membuat stok minus, terlambat dikirim, atau pelanggannya sudah nonaktif tetap diterima tetapi ditandai untuk ditinjau owner.

**Gudang (aplikasi HP)**
- Daftarkan barcode, opname, koreksi stok, upload foto produk.

**Akun pelanggan toko online**
- Daftar dan masuk dengan email + kata sandi, akun Google, atau nomor HP + OTP WhatsApp; satu akun bisa memakai beberapa cara masuk sekaligus.
- Profil, buku alamat (maks. 10), keranjang tersimpan di akun.
- Hapus akun mengosongkan nama, email, HP, kata sandi, dan tautan Google, serta menghapus alamat dan keranjang. Pesanan lama tetap disimpan untuk pembukuan. Ditolak selama masih ada pesanan berjalan. Pelanggan toko yang dibuat otomatis dari pesanan online ikut dikosongkan, kecuali sudah punya nota kasir.
- Bukti persetujuan saat daftar dengan email: versi dan waktu persetujuan Syarat & Ketentuan/Kebijakan Privasi, serta waktu konfirmasi usia.
- Terpisah dari staf (`users`) dan Pelanggan toko (`customers`). Akun yang nomor HP-nya sudah diverifikasi OTP otomatis tertaut ke Pelanggan toko dengan nomor yang sama (bila Pelanggan itu aktif dan belum tertaut ke akun lain). Selebihnya admin menautkan manual, menonaktifkan, atau mengirim tautan reset kata sandi dari menu **Penjualan → Akun toko online**.

**Pesanan online**
- Checkout dari akun toko online: diantar (area dan ongkir diatur owner) atau ambil di toko; bayar transfer, QRIS, atau bayar di tempat. Harga dan ongkir dihitung server lalu disalin ke pesanan.
- Alur status: menunggu pembayaran → (bukti bayar diunggah) menunggu verifikasi → diproses → dikirim / siap diambil → selesai, atau dibatalkan. Bayar di tempat: menunggu konfirmasi → diproses. Riwayat status lengkap.
- Stok dicek saat checkout dan baru dikurangi saat pesanan diproses; pesanan yang dibatalkan setelah diproses mengembalikan stoknya. Pesanan transfer/QRIS tanpa bukti dibatalkan otomatis setelah batas waktu bayar.
- Pesanan pertama yang diproses menautkan akun ke Pelanggan toko (atau membuat Pelanggan baru). Nomor HP yang belum diverifikasi tidak dipakai untuk menautkan ke Pelanggan yang sudah ada.
- Dashboard: menu **Penjualan → Pesanan online** (verifikasi bukti bayar, proses, kirim, batal, catatan internal, cetak faktur), notifikasi lonceng untuk pesanan baru dan bukti bayar masuk. Pengaturan di **Pengaturan → Pengaturan Toko** (terima pesanan, cara bayar, rekening, QRIS, batas bayar, minimal belanja) dan **Pengaturan → Area antar**.
- Email ke pembeli (bila emailnya terverifikasi) saat status pesanan berubah.

**Rilis aplikasi HP (MIR Kasir)**
- Setiap rilis GitHub (`vX.Y.Z`) tercatat otomatis lewat webhook. Owner/admin mengunduh APK di **Pengaturan → Aplikasi Kasir**; owner bisa menyembunyikan rilis bermasalah. APK tidak disimpan di dashboard: unduhan memakai link aset GitHub.
- Aplikasi menampilkan "Versi baru tersedia" dari `GET /app/kasir/latest`.

**Keamanan**
- Audit log (khusus owner): login dashboard dan aplikasi HP (berhasil/gagal beserta alasannya), perubahan harga, HPP, satuan, pengguna, perangkat, token, dan pengaturan toko. Password dan token tidak pernah dicatat. Disimpan 2 tahun.
- Peran: `owner`, `admin`, `kasir`, `gudang`. Hanya owner/admin yang bisa masuk panel.
- Login dengan username atau email, user/perangkat nonaktif langsung ditolak, rate limit per endpoint.
- Format error API seragam berbahasa Indonesia.

## Teknologi

- PHP 8.3, Laravel 12, Filament 3, Livewire
- Laravel Sanctum (token API), Scramble (dokumentasi OpenAPI)
- PostgreSQL (produksi), SQLite in-memory (tes)
- Penyimpanan file S3-compatible untuk foto produk
- `brick/math` untuk perhitungan jumlah desimal

## Menjalankan di lokal

Kebutuhan: PHP 8.3 dengan ekstensi `pdo_pgsql` (atau `pdo_sqlite`), Composer, Node.js.

```bash
composer install
npm install && npm run build

cp .env.example .env
php artisan key:generate
# isi koneksi database dan penyimpanan di .env (lihat bagian Konfigurasi)

php artisan migrate
php artisan serve
```

Buat akun pertama lalu jadikan owner:

```bash
php artisan make:filament-user
php artisan users:assign-role <email> owner
```

Panel admin: `http://localhost:8000/admin`.

## Konfigurasi

Variabel penting di `.env` (isi sesuai lingkungan masing-masing; **jangan pernah commit `.env`**):

| Variabel | Keterangan |
|---|---|
| `APP_URL` | URL dashboard/API |
| `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | Database (PostgreSQL di produksi) |
| `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_DEFAULT_REGION`, `AWS_BUCKET` | Penyimpanan foto (disk `s3`) |
| `AWS_ENDPOINT`, `AWS_URL`, `AWS_USE_PATH_STYLE_ENDPOINT` | Wajib untuk penyimpanan S3-compatible selain AWS. `AWS_URL` = URL publik bucket untuk menampilkan foto |
| `CACHE_STORE` | Disarankan `file` atau `redis` bila database jauh dari server (rate limiter memakai cache) |
| `STOREFRONT_API_KEY`, `STOREFRONT_API_PER_MINUTE` | Kunci rahasia server toko online (header `X-Storefront-Key`) untuk batas request katalog publik yang lebih tinggi. Dengan kunci ini, header `X-Client-IP` dipercaya sebagai IP pengunjung (rate limit login pelanggan, audit log). Kosong = fitur mati, dan semua pelanggan dihitung satu IP |
| `STOREFRONT_URL` | Alamat toko online untuk tautan di email pelanggan (verifikasi email, reset kata sandi) |
| `GOOGLE_CLIENT_ID` | OAuth Client ID Google untuk login Google pelanggan. Kosong = login Google mati (503 `GOOGLE_BELUM_TERSEDIA`) |
| `WHATSAPP_DRIVER` | Pengirim OTP WhatsApp. `log` hanya untuk lokal (kode ditulis ke log, ditolak di produksi). Layanan produksi belum dipilih: OTP menjawab 503 `OTP_BELUM_TERSEDIA` |
| `MAIL_*` | SMTP untuk email verifikasi dan reset kata sandi pelanggan |
| `GITHUB_WEBHOOK_SECRET` | Secret webhook GitHub untuk rilis aplikasi kasir (teks acak panjang, sama dengan di GitHub). Kosong = semua kiriman webhook ditolak |
| `GITHUB_KASIR_REPO` | Repo GitHub aplikasi kasir, default `diazill/mir-kasir` |
| `ORDER_PROOF_DISK` | Disk penyimpanan bukti bayar pesanan online, default `local` (privat, `storage/app/private`). Jangan pakai disk publik |

Zona waktu aplikasi tetap UTC. Zona waktu toko (WIB/WITA/WIT) diatur owner di **Pengaturan → Pengaturan Toko**.

## Tes

```bash
php artisan test
```

Tes memakai SQLite in-memory (`RefreshDatabase`), jadi tidak menyentuh database asli.

## API

Semua endpoint di bawah prefix `/api/v1`. Dokumentasi lengkap (Scramble) tersedia di `/docs/api` untuk owner/admin yang sudah login di panel.

| Grup | Endpoint | Akses |
|---|---|---|
| Katalog publik | `GET /products`, `GET /products/{slug}`, `GET /categories`, `GET /brands`, `GET /store/public` | Publik (di-cache 60 detik) |
| Login | `POST /auth/login`, `POST /auth/logout`, `GET /me` | Staf |
| Kasir | `GET /barcode/{barcode}`, `GET/POST /pos/transactions`, `GET /pos/transactions/{id}`, `POST /pos/transactions/{id}/cancel`, `GET /pos/summary`, `GET /store` | Owner, admin, kasir (batal: owner) |
| Pelanggan | `GET/POST /customers`, `GET /customers/{id}` | Owner, admin, kasir |
| Sinkron HP | `GET /sync/catalog`, `POST /sync/transactions` | Token dari perangkat terdaftar |
| Gudang | `GET /products/{id}/edit`, `PATCH /products/{id}`, `PUT /product-units/{id}/prices`, `PUT /product-units/{id}/barcode`, `POST /stock/opname`, `POST /stock/adjust`, `POST /products/{id}/images` | Owner, admin, gudang (aktif/nonaktif barang: owner, admin) |
| Aplikasi HP | `GET /app/kasir/latest` | Owner, admin, kasir, gudang |
| Akun pelanggan: pesanan | `GET /customer/checkout/options`, `POST /customer/checkout/preview`, `GET/POST /customer/orders`, `GET /customer/orders/{id}`, `POST/GET /customer/orders/{id}/payment-proof`, `POST /customer/orders/{id}/cancel` | Token akun pelanggan. Buat pesanan wajib `Idempotency-Key` |
| Webhook | `POST /webhooks/github` | GitHub (wajib tanda tangan `X-Hub-Signature-256`) |
| Akun pelanggan: masuk | `POST /customer/register`, `/customer/login`, `/customer/auth/google`, `/customer/otp/request`, `/customer/otp/verify`, `/customer/email/verify`, `/customer/password/forgot`, `/customer/password/reset` | Publik (dibatasi per pengunjung) |
| Akun pelanggan | `GET/PATCH/DELETE /customer/me`, `POST /customer/logout`, `POST /customer/email/resend`, `POST/DELETE /customer/me/google`, `POST /customer/me/phone/request`, `POST /customer/me/phone/verify`, `PUT /customer/me/email`, `PUT /customer/me/password`, `POST /customer/me/delete-otp`, `/customer/addresses…`, `GET/PUT /customer/cart`, `POST /customer/cart/merge` | Token akun pelanggan (token staf ditolak, begitu juga sebaliknya) |

Format error:

```json
{ "code": "STOK_TIDAK_CUKUP", "message": "…", "details": { } }
```

Endpoint yang membuat data (nota, pelanggan, opname, koreksi stok, pesanan online) wajib membawa header `Idempotency-Key` (UUID unik per kiriman).

## Perintah artisan

| Perintah | Fungsi |
|---|---|
| `php artisan stock:verify [--product=ID]` | Cek apakah stok produk cocok dengan riwayat mutasinya |
| `php artisan users:assign-role <email> <role>` | Ubah peran user (`owner`, `admin`, `kasir`, `gudang`) |
| `php artisan customer-accounts:scrub-deleted [--dry-run]` | Kosongkan data pribadi akun toko online yang dihapus sebelum 13 Desember 2026 (aman diulang, tidak bisa dibatalkan: backup dulu) |
| `php artisan orders:cancel-overdue` | Batalkan pesanan online transfer/QRIS yang lewat batas bayar tanpa bukti (terjadwal tiap 15 menit) |
| `php artisan app-releases:sync` | Ambil 30 rilis terakhir aplikasi kasir dari GitHub (cadangan bila webhook terlewat) |
| `php artisan customer-accounts:test [email] [--password=] [--phone=] [--name=] [--no-token]` | Buat atau perbarui akun toko online untuk dites sendiri (email dan HP langsung terverifikasi), lalu cetak token Bearer. Kata sandi acak bila tidak diisi |

## Struktur kode

```
app/
  Enums/               Peran, jenis mutasi, metode bayar, status
  Exceptions/          Aturan bisnis → error API {code, message, details}
  Filament/            Panel admin (resource, halaman, aksi, widget)
  Http/Controllers/Api/V1/   Endpoint API
  Http/Middleware/     User aktif, peran, perangkat terdaftar
  Models/
  Services/            Logika bisnis: StockService, PurchaseService,
                       TransactionService, OrderService, PricingService, CustomerService, …
  Support/             Helper (format rupiah, URL foto, profil toko)
database/migrations/
tests/Feature/         Tes alur bisnis dan API
```

Aturan utama: stok hanya berubah lewat `StockService` (selalu tercatat di riwayat mutasi), dan penjualan/pembelian hanya lewat service-nya masing-masing, dalam satu transaksi database.

## Deploy

1. `git pull`
2. `composer install --no-dev --optimize-autoloader`
3. `php artisan migrate --force`
4. `php artisan optimize:clear && php artisan optimize` (bersihkan dulu, supaya route dan menu baru terbaca)
5. `npm ci && npm run build` bila ada perubahan aset

Pastikan `APP_ENV=production` dan `APP_DEBUG=false` di server.

Tugas terjadwal (pembersihan audit log lama, pembatalan otomatis pesanan online yang tidak dibayar) butuh satu baris cron di server:

```
* * * * * cd /path/ke/proyek && php artisan schedule:run >> /dev/null 2>&1
```

## Lisensi

Proyek privat. Tidak untuk didistribusikan.
