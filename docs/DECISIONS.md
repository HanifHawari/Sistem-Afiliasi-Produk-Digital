# Catatan Keputusan Teknis (`docs/DECISIONS.md`)

## 1. Pemetaan Skema Fisik terhadap PRD 6.1 (Kompatibilitas Fondasi)
- **Keputusan:** Memperluas tabel yang sudah ada (`referral_links`, `referral_clicks`, `orders`, `commissions`) alih-alih mengganti nama tabel menjadi `click_events` atau `transactions` serta menjaga nilai enum existing (`OrderStatus::Paid`, `OrderStatus::WaitingVerification`, `OrderStatus::Rejected`, `CommissionStatus::Approved`, `CommissionStatus::Cancelled`) dengan menambahkan `OrderStatus::Cancelled` (`cancelled`) dan tabel `order_status_logs`.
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
