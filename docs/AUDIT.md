# Audit Repository: Sistem Afiliasi Produk Digital

Tanggal audit: 1 Desember 2026
Branch awal: `feature/admin-dashboard` (`46f8d17`, identik dengan `origin/develop` dan `origin/main`)
Branch kerja: `feat/fitur-data`

## 1. Stack Teknologi & Dependensi

- **Bahasa & Runtime:** PHP `^8.3` (terpasang `8.3.30`)
- **Framework Backend:** Laravel `^13.17` (terpasang `13.40.0`)
- **Frontend:** Blade + Tailwind CSS `^3.1.0` (`@tailwindcss/forms ^0.5.2`) + Alpine.js `^3.4.2` + Vite `^8.0.0` (`laravel-vite-plugin ^3.1`)
- **Tema UI:** Palet biru/slate (`primary: #2563eb`, `secondary: #059669`, `tertiary: #d97706`, `error: #dc2626`, `surface: #f8fafc`, `on-surface: #0f172a`), font `Plus Jakarta Sans`, ikon `Material Symbols Outlined`
- **Database:** MySQL (`afiliasi_db` di `.env` / `.env.example`, driver `pdo_mysql`) untuk development/production; SQLite `:memory:` (`pdo_sqlite`) untuk PHPUnit (`phpunit.xml`)
- **ORM & Migrasi:** Eloquent ORM & Laravel Migrations (`database/migrations/`)
- **Autentikasi:** Laravel Breeze (`laravel/breeze ^2.4`, stack Blade)
- **Testing & Linting:** PHPUnit `^12.5.12` (`php vendor/bin/phpunit` / `php artisan test`), Laravel Pint `^1.27` (`php vendor/bin/pint --test`)

## 2. Perintah Penting

- Jalankan server dev: `php artisan serve` dan `npm run dev`
- Build aset produksi: `npm run build`
- Jalankan seluruh test: `php vendor/bin/phpunit` (atau `php artisan test`)
- Jalankan linter/formatter check: `php vendor/bin/pint --test`
- Reset & seed database lokal: `php artisan migrate:fresh --seed`

Hasil pemeriksaan awal sebelum perubahan kode:
- `php vendor/bin/phpunit`: **166 tests, 909 assertions — LULUS**
- `php vendor/bin/pint --test`: **LULUS**
- `npm run build`: **LULUS**

## 3. Fondasi yang Sudah Ada

| Fondasi | Status | Lokasi Utama |
|---|---|---|
| Autentikasi (login, register, reset password, profil, avatar) | Ada | `routes/auth.php`, `app/Http/Controllers/Auth/`, `ProfileController` |
| Role (`admin`, `affiliate`, `customer`) & status aktif | Ada | `app/Enums/UserRole.php`, `EnsureUserHasRole`, `EnsureAccountIsActive`, `bootstrap/app.php` |
| Data produk & CRUD admin (harga, komisi %, thumbnail 16:10, file privat) | Ada | `products`, `app/Models/Product.php`, `Admin\ProductController` |
| Halaman daftar & detail produk customer | Ada | `routes/shop.php`, `Shop\ProductController`, `resources/views/shop/products/` |
| Alur checkout, upload bukti bayar, & unduh produk (signed URL) | Ada | `Shop\CheckoutController`, `Shop\OrderController`, `orders` |
| Dashboard dasar Admin & Afiliator | Ada | `Admin\DashboardController`, `Admin\OrderController`, `Admin\ReportController`, `Affiliate\DashboardController`, `Affiliate\LinkController` |
| Skema awal referral & komisi | Ada (parsial) | `referral_links`, `referral_clicks`, `orders`, `commissions`, `ReferralTracker`, `CommissionService`, `ReferralStatistics` |

## 4. Kesenjangan terhadap PRD Fitur Data (Batch 1: T1–T5)

| Area | Kondisi Awal di Repo | Kebutuhan PRD (T1–T5) |
|---|---|---|
| `referral_links` (T1, T2) | `product_id` wajib diisi (tidak bisa tautan umum); belum ada `is_active`; kode memakai prefix nama user (`Personal Data`) + 6 karakter acak | `product_id` opsional (tautan umum), ada `is_active`, kode acak kriptografis 8–10 karakter tanpa data pribadi + penanganan tabrakan |
| `referral_clicks` / `click_events` (T1, T2) | Menyimpan `ip_address` **mentah**; belum ada `affiliate_id`, `product_id`, `visitor_id`, `ip_hash`, `referrer`, `occurred_at`; anti-spam 5 menit berdasarkan IP+UA | Jangan simpan IP mentah (`ip_hash` dengan garam env); simpan `visitor_id` anonim, `referrer`, `affiliate_id`, `product_id`, `occurred_at`; anti-spam 10 menit berbasis `visitor_id` (di file konfigurasi) |
| Atribusi & `orders` / `transactions` (T1, T3) | Cookie hanya menyimpan string `code`; `orders` belum punya `affiliate_id`, `click_event_id`, `paid_at`, `cancelled_at` | Cookie atribusi menyimpan `{referral_code, click_event_id, expires_at}` (30 hari, last click wins); `orders` mengisi `affiliate_id`, `referral_link_id`, `click_event_id` |
| `commissions` & perhitungan (T1, T4) | `products.commission_rate` wajib diisi; belum ada fallback default global di konfigurasi dan belum ada `calculated_at` | Fallback rate default global (`10%` asumsi di config) bila rate produk null; simpan `calculated_at` dan index `affiliate_id` |
| Status transaksi & state machine (T5) | Hanya ada `pending`, `waiting_verification`, `paid`, `rejected`; belum ada status `cancelled`, belum ada pembatalan dari `paid` yang mem-void komisi, belum ada log riwayat perubahan status | Tambah status `cancelled`, state machine eksplisit, pembatalan dari `paid` menandai komisi `void` (`cancelled`), pencatatan log perubahan status (siapa, kapan, dari, ke), hanya admin |
| Konfigurasi terpusat (T2, T4) | Konstanta tersebar di `ReferralTracker` (`COOKIE_DAYS = 30`, `CLICK_WINDOW_MINUTES = 5`) | Konstanta terpusat di `config/affiliate.php` (atribusi 30 hari, anti-spam 10 menit, garam IP hash, default rate 10%) |
