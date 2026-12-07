# Integrasi referral dan komisi

Backend ini bisa dipakai sebelum tampilan checkout dan dashboard afiliator selesai.

## Link referral

`GET /r/{code}?ch=tiktok` mengarahkan pengunjung ke produk (atau ke halaman utama untuk tautan umum tanpa produk) dan menyimpan tiga cookie terenkripsi httpOnly: `ref` (kode), `ref_attribution` (`{referral_code, click_event_id, expires_at}`), dan `visitor_id` (ID anonim). Masa berlaku atribusi `config('affiliate.attribution_days')`, default 30 hari; link terakhir yang valid menggantikan sebelumnya (last click wins). `utm_source` dipakai jika `ch` kosong. Channel dibatasi 30 karakter.

Kode tidak ditemukan, tautan nonaktif, afiliator nonaktif/bukan role affiliate, atau produk nonaktif menghasilkan 404 tanpa mencatat klik atau mengganti cookie. Klik dari `visitor_id` yang sama ke link yang sama dalam `config('affiliate.click_window_minutes')` (default 10 menit) dihitung satu kali; tanpa cookie visitor, dipakai hash IP + user agent. IP **tidak** disimpan mentah: kolom `ip_hash` berisi HMAC-SHA256 dengan garam `AFFILIATE_IP_SALT` (fallback `APP_KEY`). Ini pengurangan refresh berulang, bukan perlindungan penuh terhadap bot.

## Checkout (Arif)

Panggil setelah customer login dan produk ditentukan:

```php
['link' => $link, 'click_event_id' => $clickId] = $tracker->resolveAttribution($request, $product);
// Saat membuat order (affiliate_id ikut terisi otomatis dari referral_link_id):
// 'referral_link_id' => $link?->id,
// 'click_event_id' => $clickId,
```

`resolveForCheckout()` masih tersedia dan hanya mengembalikan link-nya. Untuk mengisi form checkout, pakai `$tracker->activeCode($request)` (kosong bila atribusi sudah kedaluwarsa).

Urutan sumber: kode manual yang tidak kosong, lalu cookie `ref_attribution`, lalu cookie `ref` lama. Kode manual tidak valid menghasilkan null, tanpa memakai cookie sebagai pengganti. Atribusi yang `expires_at`-nya lewat ditolak di server (order tetap dibuat sebagai pembelian organik). `click_event_id` hanya diisi bila klik itu milik link yang dipakai. Link harus cocok dengan produk (atau tautan umum), aktif, dimiliki afiliator aktif dengan role affiliate, dan bukan milik pembeli sendiri. Nilai array/kode lebih dari 32 karakter ditolak dengan null.

Checkout wajib memakai user yang sudah terautentikasi agar pemeriksaan pembelian lewat link sendiri bisa dilakukan. Verifikasi komisi memeriksa ulang aturan ini dari customer_id order.

## Verifikasi admin (Hanif)

**Jangan ubah `orders.status` langsung.** Semua perubahan status lewat `App\Services\Order\OrderStatusService::transition($order, $statusBaru, $user, $kolomTambahan, $catatan)`. Service mengunci order, menolak transisi tidak sah (`InvalidOrderTransition`), memeriksa hak akses, mencatat `order_status_logs`, lalu:
- ke `paid`: memanggil `CommissionService::createForOrder()`;
- ke `cancelled`: menandai komisi terkait `cancelled` (void, tidak dihapus).

Transisi sah ada di `OrderStatus::allowedTransitions()`. Hanya customer pemilik order yang boleh `-> waiting_verification` (unggah bukti); keputusan lain hanya admin.

`CommissionService::createForOrder(Order $order): ?Commission` membaca ulang order dengan row lock, memeriksa afiliator aktif dari tautan referral, mencegah self-referral dan produk yang berbeda (tautan umum boleh untuk produk apa pun). Satu order maksimal satu komisi (juga dijaga unique `commissions.order_id`). Pemanggilan ulang mengembalikan komisi yang sudah ada.

Nominal dihitung `Commission::calculateAmount()` = `round(order.amount × rate / 100)` dengan aritmetika integer (tanpa float). Rate = `products.commission_rate`, atau `config('affiliate.default_commission_rate')` (10%, asumsi) bila kosong; rate yang dipakai disimpan di `commissions.rate` beserta `calculated_at`. Rate diambil saat order disetujui (`paid`).

## Dashboard afiliator (Gibran)

Inject `App\Services\Referral\ReferralStatistics` ke controller:

```php
$stats = $statistics->summaryFor($request->user());
$links = $statistics->linksFor($request->user());
```

`summaryFor()` mengembalikan total sepanjang waktu untuk pemilik akun: clicks, orders (semua status), paid_orders, conversion_rate (persen), revenue (nilai order paid), commission (approved), dan balance (saldo siap cair dari CommissionService).

`linksFor()` mengembalikan collection link milik akun, relasi product, clicks_count, orders_count, paid_orders_count, dan conversion_rate. Rasio konversi adalah paid_orders / clicks × 100, dibulatkan dua desimal; nol jika belum ada klik. Ini rasio order per klik tercatat sehingga bisa melebihi 100% jika data diimpor/order berulang. Controller wajib memakai user login, bukan ID afiliator dari input bebas.

## Pemeriksaan

```bash
php artisan test --filter=ReferralTrackingTest
php artisan test
```

Test memakai SQLite in-memory sesuai phpunit.xml, tanpa menghapus database lokal.
