# Catatan Keputusan Teknis (`docs/DECISIONS.md`)

## 1. Pemetaan Skema Fisik terhadap PRD 6.1 (Kompatibilitas Fondasi)
- **Keputusan:** Memperluas tabel yang sudah ada (`referral_links`, `referral_clicks`, `orders`, `commissions`) alih-alih mengganti nama tabel menjadi `click_events` atau `transactions` serta menjaga nilai enum existing (`OrderStatus::Paid`, `OrderStatus::WaitingVerification`, `OrderStatus::Rejected`, `CommissionStatus::Approved`, `CommissionStatus::Cancelled`). Status `OrderStatus::Cancelled` (`cancelled`) dan tabel log perubahan status **belum ada**; keduanya direncanakan di T5 dan pemetaan status final menunggu keputusan user.
- **Alasan:** Fondasi aplikasi (Admin Dashboard, Affiliate Dashboard, Storefront Checkout, Laporan Penjualan, Pencairan, dan 166 automated test) sudah terhubung erat ke tabel `orders`, `referral_clicks`, serta enum `OrderStatus` dan `CommissionStatus`. Mempertahankan nama tabel dan status existing menjaga 100% kompatibilitas fitur yang sudah berjalan (PRD §7), sementara field yang kurang (`is_active`, `visitor_id`, `ip_hash`, `affiliate_id`, `click_event_id`, `paid_at`, `cancelled_at`, `calculated_at`) ditambahkan via migrasi baru.

## 2. Privasi IP (`ip_hash` menggantikan `ip_address`)
- **Keputusan:** Menghapus kolom `ip_address` dari `referral_clicks` via migrasi baru dan menggantinya dengan `ip_hash` (`SHA-256 HMAC` menggunakan `config('affiliate.ip_hash_salt')` yang jatuh ke `APP_KEY` bila belum disetel di `.env`).
- **Alasan:** PRD §6.1, §6.2, §7 melarang penyimpanan IP mentah. Menghapus kolom `ip_address` memastikan IP mentah tidak mungkin tersimpan secara tidak sengaja.

## 3. Penyimpanan Atribusi (Cookie `ref` + `ref_attribution`)
- **Keputusan:** Di rute `/r/{code}`, selain cookie terenkripsi `ref` (berisi kode referral string agar kompatibel dengan alur/test yang ada), sistem juga menyimpan cookie terenkripsi `ref_attribution` (httpOnly, 30 hari) berisi JSON `{referral_code, click_event_id, expires_at}` dan cookie `visitor_id` anonim (httpOnly).
- **Alasan:** Laravel memakai server-rendered Blade dengan cookie terenkripsi httpOnly (`EncryptCookies`). Menyimpan payload terstruktur di `ref_attribution` memungkinkan validasi `expires_at` dan penautan `click_event_id` saat checkout tanpa merusak kompatibilitas pembacaan cookie `ref`.

## 4. Generator Kode Referral & Jendela Anti-Spam (T2)
- **Keputusan:** Memindahkan konstanta ke `config/affiliate.php` (atribusi 30 hari, anti-spam 10 menit, garam `ip_hash`, rate default 10%). Mengubah generator kode referral di `ReferralLinkService` menjadi 10 karakter alfanumerik acak kriptografis (`random_int`) tanpa data pribadi/ID berurutan.
- **Alasan:** Sebelumnya `Affiliate\ProductController` memakai prefix nama user (data pribadi) dan `ReferralTracker` memakai jendela 5 menit berbasis IP mentah. Pembaruan ini memenuhi PRD §6.2; dua asersi pada `ReferralTrackingTest` (yang sebelumnya menguji IP mentah dan batas 5 menit) diperbarui mengikuti spesifikasi PRD.

## 5. Atribusi Transaksi saat Checkout (T3)
- **Keputusan:**
  - `ReferralTracker::resolveAttribution()` mengembalikan `{link, click_event_id}`. Urutan sumber: kode yang diketik customer, lalu cookie `ref_attribution`, lalu cookie `ref` lama (pengunjung sebelum T2, tanpa `click_event_id`).
  - Atribusi dengan `expires_at` lewat ditolak di server (order tetap dibuat sebagai pembelian organik), dan kodenya tidak diisikan otomatis ke form checkout. Ini penting karena form mengirim ulang isian kode sebagai kode manual.
  - `click_event_id` hanya ditautkan bila klik itu milik tautan yang dipakai, dan untuk kode manual hanya bila kodenya sama dengan atribusi yang masih berlaku.
  - `orders.affiliate_id` diturunkan dari `referral_link_id` lewat event `saving` di model `Order`, sehingga order dari jalur mana pun yang memakai model event tetap terhubung ke afiliator. `DatabaseSeeder` memakai `WithoutModelEvents`, jadi seeder mengisi `affiliate_id` secara eksplisit (diperbaiki di T4).
  - Tautan umum (`product_id` kosong) boleh mengatribusikan order untuk produk mana pun.
  - Self-referral, tautan nonaktif, afiliator nonaktif/bukan role affiliate, dan produk yang tidak cocok ditolak oleh query `eligibleLinks()`/`findCheckoutLink()`.
- **Alasan:** PRD §6.3 (atribusi valid, belum kedaluwarsa, afiliator aktif, tanpa self-referral, transaksi bisa ditelusuri ke afiliator dan klik asalnya). Kode manual tetap didukung karena sudah menjadi fitur checkout yang ada (kontrak kerangka bagian 6).
- **Catatan:** Kode yang diketik manual tetap diatribusikan walau cookie atribusinya sudah kedaluwarsa, karena customer memasukkannya secara sadar. Perlu dikonfirmasi user bila aturan ini tidak diinginkan.

## 6. Perhitungan Komisi (T4)
- **Keputusan:**
  - Status order `paid` diperlakukan sebagai `success` di PRD; status komisi `approved` = `active` dan `cancelled` = `void`. Enum lama dipertahankan agar dashboard, laporan, dan pencairan yang sudah ada tetap jalan.
  - Rumus `round(amount x rate / 100)` dihitung di `Commission::calculateAmount()` dengan integer: rate diubah ke basis poin lalu `intdiv(amount x bp + 5000, 10000)` (setengah ke atas). Tidak ada float untuk nilai uang.
  - Rate: `products.commission_rate` bila terisi, jika kosong `config('affiliate.default_commission_rate')` (10%, **asumsi, belum final**), lewat `Product::effectiveCommissionRate()`. Form admin masih mewajibkan rate per produk; fallback berlaku untuk produk tanpa rate (data lama/impor).
  - Rate yang dipakai disimpan di `commissions.rate` beserta `calculated_at`, sehingga perubahan rate kemudian tidak mengubah komisi lama.
  - Afiliator komisi diambil dari tautan referral; bila `orders.affiliate_id` terisi tetapi berbeda, komisi tidak dibuat. Tautan umum (`product_id` kosong) tetap menghasilkan komisi.
  - Idempotensi dua lapis: cek komisi yang ada di dalam row lock order, dan `firstOrCreate` (memakai `createOrFirst`, menangkap pelanggaran unique `commissions.order_id`).
- **Alasan:** PRD §6.4 dan §7 (konsistensi uang integer).
