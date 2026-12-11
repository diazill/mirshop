# PRD 01: Admin dan Backend (Laravel + Filament) — Checklist Implementasi

Dokumen ini adalah penyesuaian PRD pada kondisi proyek yang ada saat ini di repositori ini. Tujuannya adalah memetakan fitur yang sudah ada, yang masih parsial, dan yang belum dibuat berdasarkan PRD.

Status umum proyek (diperbarui 2026-12-11):
- Backend inti sudah berjalan: API v1 (kasir, gudang, sinkron offline, katalog publik, akun pelanggan, pesanan online), stok atomik, peran, audit log.
- Yang belum: dashboard laporan, retur, harga langganan/bon (ditunda owner), izin per fitur, dan kebutuhan produksi (WhatsApp OTP, SMTP, backup).

## 1. Ringkasan status

| Area | Status | Catatan |
|---|---|---|
| Laravel + Filament foundation | ✅ Sudah ada | Panel admin, API v1, dokumentasi API (Scramble) |
| Master data dasar | ✅ Sudah ada | Brand, kategori, produk (satuan + harga per satuan), pemasok, pengguna |
| Stok | ✅ Sudah ada | `StockService` atomik, mutasi tidak bisa diubah, koreksi, opname |
| API Laravel | ✅ Sudah ada | Kasir, gudang, sinkron offline, katalog publik, akun pelanggan, pesanan online |
| Peran/izin role-based access | 🟡 Sebagian | Peran owner/admin/kasir/gudang; izin per fitur belum |
| Pesanan online / pembayaran | ✅ Sudah ada | Checkout, bukti bayar, verifikasi, status, faktur, batal otomatis. Payment gateway belum |
| POS & kasir workflow | ✅ Sudah ada | Nota online + offline, pembatalan owner. Retur belum |
| Pelanggan | 🟡 Sebagian | Pelanggan toko + akun toko online. Harga langganan dan bon ditunda owner |
| Dashboard laporan & analytics | ❌ Belum ada | Penjualan per kanal, terlaris, stok rendah, pesanan menunggu |

## 2. Bukti implementasi yang sudah ada

### 2.1 Aplikasi admin panel
- `app/Providers/Filament/AdminPanelProvider.php`
- `app/Filament/Pages/Auth/Login.php`

Catatan:
- Panel admin aktif di path `/admin`.
- Login Filament sudah disiapkan.
- Dashboard default Filament ada.

### 2.2 Master data
- `app/Filament/Resources/BrandResource.php`
- `app/Filament/Resources/CategoryResource.php`
- `app/Filament/Resources/ProductResource.php`
- `app/Filament/Resources/SupplierResource.php`
- `app/Filament/Resources/UserResource.php`

Catatan:
- CRUD dasar untuk brand, category, product, supplier, user sudah ada.
- Produk memiliki field seperti sku, title, category, brand, price, cost_price, stock, is_active, is_best_product.

### 2.3 Model dan migrasi dasar
- `app/Models/Product.php`
- `app/Models/Brand.php`
- `app/Models/Category.php`
- `app/Models/Supplier.php`
- `app/Models/Transaction.php`
- `app/Models/TransactionItem.php`
- `app/Models/Purchase.php`
- `app/Models/PurchaseItem.php`
- `app/Models/InventoryMovement.php`
- `app/Models/StoreSchedule.php`

Database migration yang tersedia:
- `database/migrations/2026_05_31_151742_create_categories_table.php`
- `database/migrations/2026_05_31_151744_create_brands_table.php`
- `database/migrations/2026_05_31_151744_create_suppliers_table.php`
- `database/migrations/2026_05_31_151745_create_products_table.php`
- `database/migrations/2026_05_31_151746_create_purchases_table.php`
- `database/migrations/2026_05_31_151747_create_purchase_items_table.php`
- `database/migrations/2026_05_31_151747_create_transactions_table.php`
- `database/migrations/2026_05_31_151748_create_transaction_items_table.php`
- `database/migrations/2026_05_31_151749_create_inventory_movements_table.php`
- `database/migrations/2026_05_31_151750_create_store_schedules_table.php`

Catatan:
- Struktur dasar untuk produk, pembelian, transaksi, mutasi stok, dan jadwal toko sudah dibuat.
- Namun belum terlihat implementasi untuk fitur lanjutan yang disebut dalam PRD seperti `channel`, `status`, `payments`, `customers`, `shipments`, dan `idempotency_key`.

### 2.4 Audit skema database aktual

Audit dilakukan pada database yang dikonfigurasi untuk proyek ini; `php artisan migrate:status` menunjukkan semua migrasi proyek yang ada sudah berjalan. Tabel berikut diperiksa langsung:

| Tabel | Kolom/kemampuan yang terkonfirmasi | Gap utama terhadap PRD |
|---|---|---|
| `public.users` | `id`, `name`, `email`, `email_verified_at`, `password`, `remember_token`, timestamps, `username` | Belum ada `role` dan status aktif sebelum migrasi fondasi baru |
| `products` | SKU, judul, deskripsi, harga jual, harga beli, berat, stok saat ini, aktif, brand, kategori, soft delete | Belum ada satuan/harga bertingkat, barcode, stok minimum, atau slug |
| `transactions` | Nomor invoice, nama kasir, total, metode pembayaran | Belum ada kanal, status, pelanggan, kunci idempotensi |
| `transaction_items` | Jumlah, harga/HPP saat transaksi, subtotal, produk dan transaksi | Belum ada satuan/konversi |
| `inventory_movements` | Jenis mutasi, reference ID, jumlah perubahan, stok setelah, produk | Belum ada alasan wajib, pelaku, dan referensi yang kuat ke dokumen sumber |
| `purchases` / `purchase_items` | Supplier, nomor/tanggal pembelian, total, item, jumlah diterima, harga beli | Belum ada status penerimaan; belum ada alur otomatis mutasi stok saat diterima |
| `store_schedules` | Hari, jam buka/tutup, status tutup | Info toko, pembayaran, area/biaya pengiriman belum tersedia |

Database juga memiliki tabel `auth.users` pada schema autentikasi terpisah. Aplikasi Laravel tetap menggunakan `public.users`; jangan menghubungkan model Laravel ke `auth.users` atau bergantung pada autentikasi eksternal.

Fondasi yang dibuat setelah audit:
- Migrasi additive untuk `users.role` dan `users.is_active`; role lama/default diisi `admin`, akun tetap aktif.
- Sanctum untuk token API; API v1 menyediakan login, profil, dan logout.
- Akses Filament dibatasi untuk owner/admin aktif; tersedia middleware role dan status aktif untuk API.
- Owner awal harus ditetapkan operator setelah migrasi dengan `php artisan users:assign-role {email} owner`.
- Migrasi role dan token sudah diterapkan ke database yang dikonfigurasi.

## 3. Checklist berdasarkan PRD

### 3.1 Fase 0: Fondasi
- [x] Laravel app base
- [x] Filament admin panel
- [x] Basic database schema foundation
- [x] Users table + basic user resource
- [x] Audit skema aktual untuk tabel inti
- [ ] Tambah seluruh kolom/table bisnis yang belum sesuai PRD
- [x] Fondasi peran owner/admin/kasir/gudang dan status aktif (migrasi perlu dijalankan)
- [x] Laravel Sanctum dan API auth dasar (login, profil, logout)
- [ ] Service layer (PricingService, StockService, OrderService, PaymentService). Sudah ada: StockService, PurchaseService, PricingService, TransactionService
- [x] Struktur API v1 untuk autentikasi dasar
- [ ] Endpoint produk, pesanan, kasir, stok, dan pelanggan. Sudah ada: produk publik, kasir (`/pos/transactions`), scan barcode

### 3.2 ADM-01: Produk
- [x] CRUD brand
- [x] CRUD category
- [x] CRUD supplier
- [x] CRUD product
- [x] Product images
- [x] Product price field
- [x] Product cost_price
- [x] Product current_stock
- [x] Satuan produk dinamis dan harga bertingkat (`units`, `product_units`, `product_prices`): skema dan form admin selesai, logika harga menunggu PricingService
- [x] Barcode per satuan produk (unik)
- [x] Stok minimum (`min_stock`)
- [ ] Akses publik vs internal sesuai harga beli rahasia
- [ ] Fitur aktif/nonaktif untuk toko online yang konsisten dengan API publik

### 3.3 ADM-02: Stok
- [x] Tabel inventory movements ada
- [x] Produk punya stok dasar
- [x] Riwayat mutasi stok lengkap dan auditable (menu Stok → Riwayat Stok; mutasi tidak bisa diubah/dihapus)
- [x] Koreksi manual harus ada alasan wajib (aksi Koreksi stok & Opname di tabel produk)
- [ ] Peringatan stok menipis (sementara: kolom stok di tabel produk berwarna merah bila stok <= `min_stock`)
- [x] Penguncian baris / transaksi stok atomik (`StockService`, `lockForUpdate`)
- [x] Log pengguna dan waktu tiap perubahan stok
- [x] Batas stok negatif sesuai izin owner (default ditolak; owner bisa mengizinkan saat koreksi)

### 3.4 ADM-03: Pembelian
- [x] Tabel purchases dan purchase_items ada
- [x] Form pembelian lengkap sesuai alur masuk stok (menu Stok → Pembelian; item per satuan, harga beli per satuan, subtotal/total otomatis)
- [x] Status pembelian dan penerimaan barang (draft → diterima / dibatalkan; tidak ada hapus permanen)
- [x] Pencatatan stock-in saat status diterima (`PurchaseService::receive`, semua item atomik + HPP rata-rata tertimbang)
- [x] Audit supplier history (dibuat/diterima/dibatalkan oleh siapa & kapan, alasan batal)

### 3.4 ADM-04: Pemasok
- [x] CRUD supplier
- [x] Riwayat pembelian per supplier lengkap (tab Riwayat pembelian + kolom jumlah & total dibeli)
- [ ] Integrasi ke modul pembelian dan laporan. Modul pembelian selesai, laporan belum

### 3.5 ADM-05: Pesanan online
- [x] Daftar pesanan online (menu Penjualan → Pesanan online, tab "Perlu tindakan", badge jumlah di menu)
- [x] Filter status pesanan (tab per status, filter cara bayar/terima/tanggal)
- [x] Ubah status pesanan (menunggu pembayaran → menunggu verifikasi → diproses → dikirim/siap diambil → selesai; bayar di tempat: menunggu konfirmasi → diproses; batal)
- [x] Verifikasi bukti transfer (terima/tolak dengan alasan; bukti disimpan privat)
- [x] Catatan internal
- [x] Cetak/unduh faktur (halaman cetak, simpan PDF dari browser)
- [x] Riwayat status penuh (`order_status_histories`: siapa, kapan, catatan)
- [x] Notifikasi ke customer/admin (lonceng dashboard untuk owner/admin; email ke pembeli bila email terverifikasi. WhatsApp belum)

### 3.6 ADM-06: Transaksi kasir
- [x] Daftar transaksi POS (admin: Penjualan; API: `GET /pos/transactions`)
- [x] Pembatalan transaksi sesuai izin owner
- [ ] Retur barang/retur transaksi
- [ ] Stok balik otomatis saat pembatalan/retur. Pembatalan selesai, retur belum
- [x] Validasi hak akses owner/admin (kasir hanya melihat penjualannya sendiri, batal hanya owner)

### 3.7 ADM-07: Pelanggan
- [x] Modul pelanggan (menu Penjualan > Pelanggan: cari, ubah, nonaktifkan; hapus hanya owner; nomor HP unik dan disimpan 08xxx)
- [x] Riwayat belanja pelanggan (tab Riwayat nota di panel; 10 nota terakhir di `GET /customers/{id}`)
- [ ] Harga langganan / customer pricing (ditunda owner; kolom `customers.price_type` sudah disiapkan, belum dipakai)
- [ ] Saldo piutang / bon (ditunda owner; kolom `customers.credit_limit` sudah disiapkan, belum dipakai)

### 3.8 ADM-08: Pengaturan toko
- [x] Store schedules flow lengkap (Pengaturan Toko: jam buka per hari, libur khusus)
- [x] Informasi toko (menu Pengaturan > Pengaturan Toko, owner: nama, alamat, telepon, catatan kaki struk, logo, zona waktu; `GET /store`)
- [x] Metode pembayaran pesanan online (rekening bank, gambar QRIS, bayar di tempat, catatan pembayaran)
- [x] Area dan biaya antar (menu Pengaturan → Area antar; juga ambil di toko, minimal belanja, batas waktu bayar)
- [x] Nomor WhatsApp toko (Pengaturan Toko, dipakai toko online)
- [x] Pengaruh langsung ke toko online melalui API (`GET /store/public`, cache maks. 60 detik)

### 3.9 ADM-09: Pengguna dan peran
- [x] User resource dasar
- [x] Fondasi role-based access control
- [x] Owner/Admin distinction untuk akses Filament
- [x] Mencegah login API bagi user nonaktif
- [ ] Granular permissions per fitur dan endpoint bisnis

### 3.10 ADM-10: Dashboard
- [ ] Dashboard penjualan per kanal
- [ ] Dashboard pesanan menunggu tindakan
- [ ] Dashboard stok rendah
- [ ] Dashboard produk terlaris
- [ ] Dashboard sesuai data transaksi yang sebenarnya

### 3.11 Keputusan desain satuan (toko pakan)
- Stok disimpan `decimal(12,3)` dalam satuan dasar produk; pakan curah memakai satuan dasar Kg, kemasan pabrik memakai Bungkus/Pcs sebagai produk tersendiri.
- `product_units.conversion_qty`: 1 satuan = N satuan dasar (mis. Karung = 50 Kg); `allow_decimal_qty` menentukan boleh tidaknya jumlah pecahan.
- `products.price`/`cost_price` = harga per 1 satuan dasar. Satuan tanpa harga khusus memakai harga dasar × isi (aturan untuk PricingService).
- Satu stok per produk (tidak membedakan karung tersegel vs curah); fitur "pecah karung" bisa ditambah nanti.
- Mutasi stok dan item pembelian sudah menyimpan snapshot satuan (`unit_name`, `conversion_qty`, `base_qty`). Item transaksi kasir belum.
- Migrasi memberi produk lama satuan dasar Pcs; admin perlu meninjau dan mengganti produk curah ke Kg sebelum ada mutasi stok.

## 4. Fitur backend / API PRD

### 4.1 Layanan inti
- [x] API auth dasar dengan Sanctum
- [x] Pendaftaran akun toko online (API `/customer/*`: email + kata sandi, Google, OTP WhatsApp; profil, alamat, keranjang). Cookie disimpan di sisi Next.js
  - [ ] Pengirim WhatsApp produksi (layanan belum dipilih owner; OTP menjawab 503 sampai driver dibuat)
  - [ ] `GOOGLE_CLIENT_ID` dan SMTP di server produksi
- [x] PricingService (harga khusus per satuan dan jenis harga, lalu harga dasar × isi)
- [x] StockService (`increase`, `decrease`, `adjust`, `opname`)
- [x] OrderService
- [ ] PaymentService (pembayaran pesanan online ditangani OrderService; payment gateway belum)
- [ ] Queue/notification jobs
- [x] Scheduled tasks untuk pembatalan otomatis (`orders:cancel-overdue` tiap 15 menit, butuh cron `schedule:run`)

### 4.2 Endpoint API publik
- [x] `GET /products` (aktif saja; cari, filter kategori/merek, urut; `stock_status` tanpa jumlah; throttle 120/menit)
- [x] `GET /products/{slug}` (juga id angka dan slug lama; slug tidak ikut berubah saat nama diganti, riwayat di `product_slugs`)
- [x] `GET /categories` (+ `GET /brands`; slug, jumlah produk aktif, urutan kategori bisa diseret di dashboard)
- [x] `GET /store/schedule`, dibuat sebagai `GET /store/public`: alamat, kontak, WhatsApp, jadwal mingguan, libur khusus, status buka saat ini
- [x] Katalog publik di-cache 60 detik + header `Cache-Control: public` (respons ±3,8 dtk → dari cache)
- [x] `POST /register`, `POST /login`, `GET /me`, `GET/POST /addresses` (dibuat di bawah `/customer/*`)
- [x] `POST /orders`, `GET /orders`, `GET /orders/{id}`, `POST /orders/{id}/payment-proof` (dibuat sebagai `/customer/orders…`, plus `GET /customer/checkout/options`, `POST /customer/checkout/preview`, `POST /customer/orders/{id}/cancel`)

### 4.3 Endpoint kasir
- [x] `POST /pos/transactions` (wajib header `Idempotency-Key`)
- [x] `GET /pos/transactions` (+ `GET /pos/transactions/{id}`, `POST /pos/transactions/{id}/cancel`)
- [ ] `GET /pos/orders`
- [ ] `PATCH /pos/orders/{id}/status`
- [x] `GET /stock/{barcode}`, dibuat sebagai `GET /barcode/{barcode}` untuk kasir dan gudang
- [ ] `POST /stock/receive`
- [x] `POST /stock/adjust` (owner/admin/gudang, wajib `Idempotency-Key`, stok tidak boleh minus)
- [x] `POST /stock/opname` (owner/admin/gudang, wajib `Idempotency-Key`, alasan wajib, memakai `expected_base_qty`; hasil langsung berlaku)
- [x] GDG-05: daftarkan barcode ke satuan produk (`PUT /product-units/{id}/barcode`, unik, tercatat siapa dan kapan)
- [x] Upload foto produk dari HP (`POST /products/{id}/images`, disimpan seperti upload admin)
- [x] Katalog sinkron membawa `image_url` dan `image_count` (produk tanpa foto bisa ditandai di HP)
- [x] `GET /customers` (cari nama/HP, pelanggan aktif; + `GET /customers/{id}` dengan 10 nota terakhir)
- [x] `POST /customers` (tambah cepat, wajib `Idempotency-Key`; HP sudah dipakai → 409 `PELANGGAN_SUDAH_ADA`)
- [x] POS-05: nota boleh berpelanggan (`customer_id` opsional di `POST /pos/transactions` dan sinkron offline)
- [x] POS-07: kepala struk dari `GET /store` (juga ikut `store` di katalog sinkron)
- [x] `GET /pos/summary`: ringkasan hari ini (total, jumlah nota, per metode, per jam) menurut jam toko

### 4.4 Sinkron aplikasi HP offline-first (tambahan di luar PRD)
- [x] Perangkat terdaftar (menu Pengaturan > Perangkat). Token login diikat ke perangkat lewat `device_code` saat login; menonaktifkan perangkat langsung mematikan semua tokennya
- [x] Cabut login aplikasi HP per user (menu Users) dan per token (menu Pengaturan > Token API); token berlaku 30 hari
- [x] `GET /sync/catalog`: lengkap (pagi) atau perubahan sejak `since`, termasuk stok, satuan, barcode, harga, dan data terhapus; HPP tidak dikirim
- [x] `POST /sync/transactions`: kirim banyak nota offline, hasil per nota (created / duplicate / rejected)
- [x] Katalog sinkron membawa `customers` (aktif; dihapus/dinonaktifkan masuk `deletions`, tidak dikirim ke gudang). Nota offline dengan pelanggan yang sudah nonaktif/terhapus tetap diterima tanpa pelanggan dan ditandai "Pelanggan tidak aktif"
- [x] Nota offline memakai waktu kejadian (`occurred_at`) dan nomor nota dari HP (`K01-YYYYMMDD-####`)
- [x] Harga kasir offline diterima; beda dari harga resmi ditandai "Harga beda", di bawah HPP ditandai "Di bawah HPP" dan muncul di dashboard
- [x] Stok boleh minus untuk nota offline; ditandai "Stok minus"
- [x] Penjualan > filter "Perlu ditinjau" dan aksi "Sudah ditinjau"
- [x] Nota offline > 24 jam ditandai "Sinkron terlambat", > 3 hari ditolak
- [x] `cashier_id` hanya untuk user yang pernah login di perangkat yang sama
- [x] Batas ukuran: 100 nota dan 2.000 baris per sinkron, nominal maksimal Rp1 miliar per nota
- [x] Opname offline mengirim stok yang dilihat saat mulai hitung (`expectedBaseQty`) agar penjualan di antaranya tidak terhapus
- [ ] Endpoint gudang offline (terima barang, koreksi, opname) lewat jalur sinkron
- [ ] Riwayat harga, agar "harga beda" dibandingkan dengan harga resmi pada waktu nota, bukan saat sinkron

## 5. Aturan bisnis kunci PRD

- [x] Stok atomik dengan transaction + row locking
- [x] Satuan dasar dan konversi satuan (stok desimal dalam satuan dasar, satuan dasar terkunci setelah ada mutasi)
- [x] Harga tercatat saat transaksi (harga, HPP, satuan dan isi per item)
- [ ] Harga beli rahasia untuk owner/admin tertentu
- [ ] Pembatalan & retur mencatat stok kebalikan. Pembatalan pembelian (PURCHASE_CANCEL), penjualan kasir dan pesanan online (SALE_CANCEL) selesai; retur belum
- [x] Status pesanan flow lengkap
- [ ] Tidak ada penghapusan permanen untuk transaksi/pembelian/stok
- [x] `Idempotency-Key` diterapkan pada endpoint pembuatan transaksi (kirim ulang mengembalikan nota yang sama, kunci sama dengan isi berbeda ditolak 409)
- [x] Error handling dengan format seragam (`{code, message, details|errors}`)
- [x] Kode `STOK_TIDAK_CUKUP` tersedia (JSON 422 `{code, message, details}`)

## 6. Kebutuhan non-fungsional PRD

- [ ] Security / authorization strict. Audit API 17 Nov 2026: 6 celah orang dalam di API kasir/sinkron sudah ditutup; error API seragam termasuk 404/405/429
- [ ] HTTPS
- [ ] Server-side validation
- [x] Rate limit login / checkout (login 5/menit, buat penjualan 60/menit)
- [ ] Secrets hanya di `.env`
- [ ] Backup DB schedule
- [ ] Queue jobs for async tasks
- [ ] Error logging (log harian 14 hari via `LOG_STACK=daily`; notifikasi error ke owner belum)
- [ ] Database portability (non-Supabase specific)
- [x] Audit log for changes (menu Pengaturan > Audit log, owner: login panel/HP berhasil & gagal, harga/HPP/satuan, pengguna, perangkat, token, pengaturan toko, jam buka; password/token tidak dicatat; dihapus otomatis setelah 2 tahun)
- [ ] UI Filament in Indonesian

## 7. Prioritas implementasi berikutnya

### Prioritas 1: Fondasi backend yang benar
1. Audit skema database rutin dan sinkronkan dengan PRD.
2. Tambah tabel/kolom yang belum ada.
3. Buat role/permission owner/admin/staf.
4. Siapkan Laravel Sanctum dan auth API.
5. Implementasikan service layer dasar.

### Prioritas 2: Master data dan stok
1. Add `product_units`, `product_prices`, `min_stock`, `barcode`.
2. Implementasikan stok atomik dan `inventory_movements` secara terstruktur.
3. Lengkapi pembelian dan penerimaan stok.

### Prioritas 3: Order + payment + kasir
1. Order flow online.
2. Payment proof.
3. POS transaksi, retur, dan pembatalan.
4. Customer + receivable.

### Prioritas 4: Dashboard & reporting
1. Dashboard admin.
2. Laporan penjualan dan stok.
3. Laporan piutang dan laba rugi.
4. Log aktivitas, notifikasi, dan tugas terjadwal.

## 8. Kesimpulan

Repositori saat ini sudah masuk tahap `fondasi awal` sesuai PRD:
- admin panel dan CRUD master data dasar sudah ada,
- struktur database utama untuk produk, pembelian, transaksi, stok, dan jadwal toko juga sudah ada,
- tetapi banyak komponen inti PRD masih belum dibuat atau belum lengkap.

Dengan kata lain, proyek ini sudah punya pondasi teknis, namun masih perlu pengembangan besar untuk mencapai MVP yang diuraikan di PRD 01.
