# Tugas dashboard: privasi akun pelanggan

Dari: proyek Next.js `mirshop_app` (toko online)
Untuk: proyek dashboard Laravel `mirshop-dashboard`
Tanggal: 13 Desember 2026

Kebijakan privasi toko online (`https://www.mirpakanternak.store/kebijakan-privasi`)
sudah live dan berjanji bahwa data akun dihapus saat pelanggan memintanya.
Di Laravel, janji itu belum terpenuhi. Dokumen ini meminta perbaikannya, dengan
acuan UU No. 27/2022 tentang Pelindungan Data Pribadi (UU PDP).

| # | Tugas | Prioritas |
|---|---|---|
| 1 | Hapus akun benar-benar menghilangkan data pribadi | **Tinggi** |
| 2 | Bersihkan akun yang sudah telanjur dihapus | **Tinggi** |
| 3 | Simpan bukti persetujuan saat daftar | Sedang |

---

## 1. Hapus akun menghilangkan data pribadi

### Kondisi sekarang

`CustomerAccountService::delete()` menghapus token, alamat, keranjang, dan OTP,
lalu melakukan soft delete pada akun. Baris di `customer_accounts` masih berisi
nama, email, nomor HP, hash kata sandi, dan `google_id`, tanpa batas waktu.

### Yang diminta

Dalam transaksi yang sama, kosongkan data pribadi **sebelum** soft delete:

| Kolom | Nilai baru |
|---|---|
| `name` | `Akun dihapus` (kolom ini tidak boleh null) |
| `email`, `email_verified_at` | `null` |
| `phone`, `phone_verified_at` | `null` |
| `password`, `remember_token`, `google_id` | `null` |
| `customer_id` | `null` |
| `last_login_at` | `null` |
| `is_active` | `false` |

Hapus juga baris `customer_password_reset_tokens` untuk email lama. Ambil nilai
emailnya sebelum kolom dikosongkan.

Baris akunnya tetap ada, jadi `orders.customer_account_id` tetap valid.

### Awas: audit log

`CustomerAccount` memakai trait `Auditable`. Dua hal bisa membuat data yang baru
dihapus tersalin ke `audit_logs`:

- **Event `updated`** mencatat nilai lama `email` dan `phone`. Kosongkan kolom
  tanpa memicu event, misalnya dengan `saveQuietly()`.
- **Event `deleted`** memakai `auditLabel()`, yang berisi nama dan email.
  Karena itu pengosongan harus terjadi lebih dulu, dan `delete()` dipanggil pada
  model yang nilainya sudah kosong. Labelnya menjadi `Akun dihapus (#12)`.

Penghapusan itu sendiri tetap harus tercatat di audit log.

### Yang tidak dihapus

- **Pesanan** (`orders`, `order_items`, riwayat status) tetap disimpan utuh,
  termasuk nama dan alamat yang disalin saat checkout, untuk pembukuan.
- **Audit log lama** tetap mengikuti masa simpan 730 hari yang sudah ada.
  Pastikan cron `schedule:run` aktif di server, karena `model:prune` bergantung
  padanya.

### Kriteria selesai

- [x] Setelah `DELETE /api/v1/customer/me`, baris akun tidak lagi berisi nama, email, HP, kata sandi, atau `google_id`.
- [x] Catatan audit yang dibuat oleh penghapusan tidak berisi nama, email, atau HP.
- [x] Email dan nomor HP lama bisa dipakai mendaftar lagi.
- [x] Pesanan lama tetap ada dan halaman detailnya di dashboard tidak error.
- [x] Kalau penghapusan gagal di tengah jalan, tidak ada data yang berubah.
- [x] Bentuk request dan respons endpoint tidak berubah.
- [x] `test_account_deletion_removes_personal_data_and_frees_the_email` diperbarui. Tes ini sekarang mencari baris terhapus lewat `email => budi@example.com`, jadi akan gagal setelah perbaikan. Cari lewat `id`, lalu periksa kolomnya kosong.

## 2. Bersihkan akun yang sudah telanjur dihapus

Akun yang dihapus sebelum perbaikan ini masih menyimpan data pribadinya.
Buat perintah Artisan yang menerapkan pengosongan yang sama ke semua akun dengan
`deleted_at` terisi.

- [x] Aman dijalankan berulang kali.
- [x] Punya opsi `--dry-run` yang hanya menampilkan jumlah akun.
- [x] Tidak menampilkan email atau HP di output maupun log.
- [x] Tidak menyentuh akun yang masih aktif.

Data yang dikosongkan tidak bisa dikembalikan. Backup database sebelum
menjalankannya di production.

## 3. Simpan bukti persetujuan saat daftar

Form daftar toko online akan mendapat centang wajib: "Saya berusia 18 tahun ke
atas, atau mendaftar dengan izin orang tua/wali". Form itu juga sudah menyatakan
persetujuan atas Syarat & Ketentuan dan Kebijakan Privasi. Saat ini tidak ada
catatan kapan dan versi mana yang disetujui.

Kolom baru di `customer_accounts`, semuanya nullable:

| Kolom | Tipe | Isi |
|---|---|---|
| `terms_accepted_at` | timestamp | Waktu server saat mendaftar |
| `terms_version` | string(20) | Tanggal berlaku dokumen, misalnya `2026-12-11` |
| `age_confirmed_at` | timestamp | Waktu server saat mendaftar |

Field baru di `POST /customer/register`:

```json
{
  "terms_version": "2026-12-11",
  "age_confirmed": true
}
```

- Kalau `terms_version` dikirim, isi `terms_accepted_at` dan `terms_version`.
- Kalau `age_confirmed` bernilai `true`, isi `age_confirmed_at`.
- **Kedua field harus opsional dulu.** Storefront yang sekarang live belum mengirimnya, dan pendaftaran tidak boleh rusak saat dashboard di-deploy lebih dulu.
- Jangan minta atau simpan tanggal lahir.

Kriteria selesai:

- [x] Daftar dengan kedua field menyimpan ketiga kolom.
- [x] Daftar tanpa kedua field tetap berhasil, dan kolomnya `null`.
- [x] Waktu diambil dari server, bukan dari request.

Pendaftaran lewat Google dan OTP menyusul saat fitur itu diaktifkan di storefront.

---

## Keputusan yang perlu dijawab owner

Tugas 1 bisa dikerjakan tanpa menunggu jawaban ini.

1. **Bolehkah akun dihapus saat masih ada pesanan berjalan?** Sekarang boleh, dan
   setelah itu pelanggan tidak bisa lagi membuka pesanannya. Usulan: tolak dengan
   409 `PESANAN_MASIH_BERJALAN` sampai pesanan selesai atau dibatalkan.
2. **Berapa lama data pribadi di pesanan lama dan foto bukti bayar disimpan?**
   Sebaiknya dicek ke konsultan pajak atau hukum.
3. **Batas usia 17 atau 18 tahun?** Kebijakan privasi menulis 17, sedangkan UU
   Perlindungan Anak memakai 18.

### Jawaban owner (13 Desember 2026)

1. **Ditolak.** `DELETE /customer/me` dan `POST /customer/me/delete-otp` menjawab 409
   `PESANAN_MASIH_BERJALAN` selama ada pesanan yang belum selesai atau batal. Nomor
   pesanannya ada di `details.orders` (array string). `message` boleh ditampilkan apa adanya.
2. **Belum diputuskan.** Data di pesanan lama dan foto bukti bayar tetap disimpan.
3. **18 tahun.** Yang berusia di bawah 18 tahun boleh mendaftar dengan izin orang tua/wali.
   Teks centang di form daftar dan kebijakan privasi memakai angka 18. Dashboard tidak berubah.

Tambahan yang disetujui owner: data Pelanggan toko yang dibuat otomatis dari pesanan
online ikut dikosongkan saat akun dihapus. Pelanggan yang dibuat staf atau sudah punya
nota kasir tidak disentuh.

## Setelah selesai

Kabari proyek `mirshop_app` kalau sudah di-deploy, beserta jawaban owner dan kode
error baru kalau ada. Yang dikerjakan di sisi storefront:

- tombol hapus akun di halaman akun;
- centang usia di form daftar dan pengiriman kedua field baru;
- pembaruan teks kebijakan privasi, termasuk batas usia dari 17 menjadi 18 tahun.

## Urutan deploy

1. Backup database.
2. Deploy dashboard dan jalankan `php artisan migrate`.
3. Jalankan perintah pembersihan dengan `--dry-run`, periksa jumlahnya, lalu jalankan sungguhan.
4. Deploy storefront.
