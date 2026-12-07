# Fitur Data Sistem Afiliasi

Dokumentasi akhir fitur data (T1 sampai T14, 25 Nov sampai 14 Des 2026): apa yang dibangun, cara memakainya, definisi angka, dan rangkuman kendala beserta solusinya. Rincian keputusan teknis ada di `docs/DECISIONS.md`, hasil pengecekan angka di `docs/VALIDASI.md`.

## 1. Ringkasan

Alur data dari klik sampai komisi:

```
Pengunjung buka /r/{kode}  ->  klik tercatat (referral_clicks) + cookie atribusi 30 hari
        |
Checkout produk            ->  order pending, terhubung ke afiliator, tautan, dan klik asal
        |
Admin setujui pembayaran   ->  order paid (paid_at) -> komisi dihitung otomatis (sekali saja)
        |
Admin batalkan (bila perlu) ->  order cancelled -> komisi ditandai batal, tidak dihapus
        |
Rekap dan dashboard        ->  klik, pembelian, conversion rate, komisi per periode
```

| Bagian | Tugas | Isi |
|---|---|---|
| Skema data | T1 | Kolom tambahan di `referral_links`, `referral_clicks`, `orders`, `commissions`; index; hash IP |
| Tautan & klik | T2 | Kode acak 10 karakter, pencatatan klik, cookie atribusi, anti-duplikat 10 menit |
| Atribusi transaksi | T3 | Order terhubung ke afiliator, tautan, dan klik asal; self-referral ditolak |
| Komisi otomatis | T4 | Rumus integer rupiah, rate per produk atau default, idempoten |
| Status transaksi | T5 | State machine, riwayat status, komisi batal saat order dibatalkan |
| Data contoh & uji alur | T6, T7 | Seeder lewat alur nyata, test alur penuh, perbaikan temuan |
| Rekap | T9 | Klik, pembelian, conversion, omzet, komisi per afiliator, tautan, produk |
| Dashboard admin | T10 | Menu "Performa Afiliasi" |
| Dashboard afiliator | T11 | Ringkasan data milik sendiri |
| Validasi | T12, T13 | Angka tampilan = query langsung = hitungan manual |
| Perbaikan & dokumentasi | T14 | Temuan T12 diperbaiki, dokumen ini |

## 2. Data yang disimpan

Nama tabel lama dipertahankan agar fitur yang sudah ada tidak rusak (pemetaan ke istilah PRD di `docs/DECISIONS.md` bagian 1).

| Istilah PRD | Tabel | Kolom penting |
|---|---|---|
| referral_links | `referral_links` | `affiliate_id`, `product_id` (kosong = tautan umum), `code` (unik), `is_active` |
| click_events | `referral_clicks` | `referral_link_id`, `affiliate_id`, `product_id`, `visitor_id` (anonim), `ip_hash`, `user_agent`, `referrer`, `occurred_at` |
| transactions | `orders` | `affiliate_id`, `referral_link_id`, `click_event_id`, `amount` (integer rupiah), `status`, `paid_at`, `cancelled_at` |
| commissions | `commissions` | `order_id` (unik), `affiliate_id`, `rate`, `amount` (integer rupiah), `status`, `calculated_at` |
| riwayat status | `order_status_logs` | `order_id`, `from_status`, `to_status`, `changed_by`, `note`, `created_at` |

Pemetaan status:

| PRD | Sistem |
|---|---|
| transaksi `pending` | `pending`, `waiting_verification` (bukti bayar sudah diunggah) |
| transaksi `success` | `paid` |
| transaksi `cancelled` | `cancelled` (dan `rejected` untuk bukti bayar yang ditolak) |
| komisi `active` | `approved` |
| komisi `void` | `cancelled` |

Privasi: IP pengunjung tidak pernah disimpan mentah, hanya `ip_hash` (HMAC SHA-256 dengan garam `AFFILIATE_IP_SALT`, atau `APP_KEY` bila kosong).

## 3. Cara memakai

### 3.1 Afiliator

1. Login sebagai afiliator, lalu buat tautan produk dari **Katalog Produk** atau formulir "Buat Link Referral Cepat" di **Link & Kampanye**. Satu afiliator punya satu tautan per produk; membuat ulang mengembalikan tautan yang sama.
2. Bagikan tautan berbentuk `https://<domain>/r/<KODE>`. Parameter kanal opsional, misalnya `?ch=wa`.
3. Pantau hasil di **Ringkasan Afiliasi** (`/affiliate`):
   - Filter periode: 7, 30, 90 hari, atau tanggal bebas. Default 30 hari.
   - Kartu Klik, Pembelian, Conversion Rate, Komisi Aktif (beserta komisi batal).
   - Saldo siap cair: sepanjang waktu, tidak ikut filter.
   - Tabel **Per Tautan** dan riwayat 5 penjualan berhasil terakhir.
4. Afiliator hanya bisa melihat datanya sendiri. Parameter seperti `?affiliate_id=` diabaikan, dan halaman admin menolak dengan 403.

### 3.2 Admin

1. **Pembayaran Masuk** (`/admin/orders`): setujui pembayaran (order menjadi `paid`, komisi otomatis dibuat), tolak bukti bayar, atau batalkan order paid dengan alasan (komisi menjadi batal). Setiap perubahan tercatat di riwayat status.
2. **Performa Afiliasi** (`/admin/performance`): filter periode, kartu ringkasan dengan pembanding periode sebelumnya, tabel **Per Afiliator** (termasuk afiliator nonaktif) dan **Per Produk** (ditambah baris "Tautan umum").
3. **Afiliator** (`/admin/affiliates`): daftar dan detail tiap afiliator (klik, penjualan, conversion, komisi, saldo, tautan).
4. **Laporan Penjualan** (`/admin/reports`): omzet per periode dan ekspor CSV.

### 3.3 Pengunjung dan customer

- Membuka `/r/<KODE>` mencatat satu klik, menyimpan atribusi, lalu mengarahkan ke halaman produk (tautan produk) atau beranda (tautan umum).
- Kode yang salah atau nonaktif menampilkan halaman 404, dan tidak ada klik yang dicatat.
- Saat checkout, atribusi dibaca dari cookie atau dari kode referral yang diketik. Membeli lewat tautan sendiri (self-referral) tidak diatribusikan.

## 4. Aturan dan definisi angka

| Hal | Aturan |
|---|---|
| Atribusi | Last click wins, berlaku 30 hari (`AFFILIATE_ATTRIBUTION_DAYS`) |
| Anti-duplikat klik | Pengunjung sama pada tautan sama dalam 10 menit dihitung sekali (`AFFILIATE_CLICK_WINDOW_MINUTES`) |
| Pembatasan laju | `/r/{code}` maksimal 60 permintaan per menit |
| Rate komisi | Rate produk; bila kosong memakai `AFFILIATE_DEFAULT_COMMISSION_RATE` (10%, asumsi) |
| Rumus komisi | `round(nominal x rate / 100)`, setengah ke atas, integer rupiah tanpa float |
| Idempotensi | Satu order paling banyak satu komisi (`commissions.order_id` unik + kunci baris) |
| Rate tersimpan | Rate dicatat di komisi; perubahan rate produk tidak mengubah komisi lama |
| Klik (rekap) | Jumlah `referral_clicks`, difilter `occurred_at` |
| Pembelian (rekap) | Order `paid` yang beratribusi, difilter `paid_at` |
| Conversion | pembelian / klik x 100, 2 desimal; klik 0 menghasilkan 0. Bisa > 100% karena pembelian dalam rentang bisa berasal dari klik sebelum rentang |
| Komisi aktif / batal | Komisi `approved` / `cancelled` dari order yang `paid_at`-nya di rentang |
| Rentang tanggal | Inklusif 00:00:00 sampai 23:59:59 WIB, dihitung di aplikasi; tanggal bebas maksimal 2 tahun |
| Saldo siap cair | Komisi aktif sepanjang waktu dikurangi pencairan |

Rekap dihitung dengan `COUNT`/`SUM ... GROUP BY` di database (`App\Services\Report\AffiliatePerformance`), dengan jumlah kueri tetap berapa pun banyaknya data.

## 5. Konfigurasi

Di `.env` (contoh di `.env.example`):

```
AFFILIATE_ATTRIBUTION_DAYS=30
AFFILIATE_CLICK_WINDOW_MINUTES=10
AFFILIATE_IP_SALT=
AFFILIATE_DEFAULT_COMMISSION_RATE=10
```

## 6. Data contoh dan pengujian

| Perintah | Isi |
|---|---|
| `php artisan migrate --seed` | Data demo (`atmind@afiliasi.test` admin, `gibran@afiliasi.test` afiliator, password `password`) |
| `php artisan db:seed --class=FlowSampleSeeder` | Data alur T6 (`admin@flow.test`, `ayu@flow.test`, `kirana@flow.test`) |
| `php artisan db:seed --class=ValidationDatasetSeeder` | Dataset validasi T13; sebaiknya di database terpisah (langkah di `docs/VALIDASI.md` 2.7) |
| `php vendor/bin/phpunit` | Seluruh test |

Test utama fitur data:

| Test | Yang diuji |
|---|---|
| `ReferralTrackingTest`, `Shop/StorefrontCheckoutTest` | Kode tautan, klik, anti-duplikat, atribusi saat checkout, self-referral |
| `CommissionCalculationTest`, `OrderStatusTransitionTest` | Rumus dan pembulatan, idempotensi, transisi status, komisi batal |
| `AffiliateFlowTest` | Alur HTTP penuh: klik, checkout, bukti bayar, disetujui, diunduh, dibatalkan |
| `FlowFindingsRegressionTest` | Regresi temuan T6 |
| `AffiliatePerformanceTest`, `PerformanceDashboardTest`, `AffiliateDashboardTest` | Rekap, dashboard admin, dashboard afiliator dan hak aksesnya |
| `DashboardConsistencyTest` | Angka dashboard = query SQL pembanding (T12) |
| `ValidationDatasetTest` | Keluaran sistem = hitungan manual dataset uji (T13) |
| `DashboardFindingsRegressionTest` | Regresi temuan T12 dan T14-1 (test tidak boleh menyentuh file unggahan asli) |

## 7. Rangkuman kendala dan solusi

| # | Kendala | Ditemukan | Solusi |
|---|---|---|---|
| 1 | Istilah PRD (`click_events`, `transactions`, `success`, `void`) berbeda dengan tabel dan status yang sudah dipakai banyak fitur | T1 (audit) | Tabel dan enum lama dipertahankan, kolom yang kurang ditambah lewat migrasi, pemetaan istilah dicatat |
| 2 | Klik lama menyimpan IP mentah, kode tautan memakai potongan nama afiliator, dan anti-duplikat 5 menit berbasis IP | T1, T2 | Kolom IP diganti `ip_hash`, kode acak kriptografis 10 karakter, anti-duplikat 10 menit berbasis pengunjung anonim |
| 3 | Rollback migrasi gagal di MySQL karena index baru dipakai foreign key | Uji MySQL 1 Des | `down()` melepas foreign key, menghapus index, lalu memasang ulang foreign key; diuji di MySQL 8.4.3 |
| 4 | `DatabaseSeeder` memakai `WithoutModelEvents`, sehingga `affiliate_id` klik/order tidak terisi otomatis | T4 | Seeder mengisi kolom secara eksplisit, lalu (T7) membuat data lewat service alur nyata |
| 5 | Data contoh tidak mencerminkan alur: order paid tanpa `paid_at`, tanpa riwayat status, tanpa klik asal, order sebelum klik | T6 | Seeder ditulis ulang lewat `OrderStatusService` pada waktu contoh; pemeriksa konsistensi data dipakai di test |
| 6 | Halaman lama belum mengenal tautan umum dan produk tanpa rate: error 500 detail afiliator, label "Produk Dihapus", "Komisi 0%" | T6 | Tampilan memakai rate efektif dan label "Tautan umum (semua produk)"; test regresi per temuan |
| 7 | Dua acuan tanggal bayar (`verified_at` dan `paid_at`) | T6 | `paid_at` menjadi satu-satunya acuan; migrasi mengisi `paid_at` order lama (31 order sempat hilang dari laporan) |
| 8 | Keputusan tim tentang metrik dashboard (K1 sampai K7) belum ada saat T9 dimulai | T8, T9 | Dipakai pilihan "usulan" di `docs/USULAN-DASHBOARD.md`, dicatat agar bisa diubah |
| 9 | Query rekap harus lolos `ONLY_FULL_GROUP_BY` MySQL dan tetap ringan | T9 | Agregasi per tabel di database dengan jumlah kueri tetap; test dijalankan juga di MySQL |
| 10 | Tampilan di layar sempit: tanggal filter terpotong di HP, tab preset terlipat di 1024 px, angka rupiah patah di kartu statistik | T11 | Tata letak filter diperbaiki, ukuran angka kartu mengikuti lebar kartu (container query); dicek 12 halaman x 9 lebar layar |
| 11 | Perlu bukti bahwa angka dashboard benar, bukan sekadar "terlihat wajar" | T12, T13 | Query pembanding independen (908/908 angka cocok), dataset uji dengan hitungan manual (654 angka dan 448 angka HTML, 0 selisih), uji mutasi membuktikan test menangkap kesalahan |
| 12 | Ketidaksesuaian definisi di halaman lama: kartu komisi bulan ini memakai tanggal komisi dibuat, conversion 1 desimal, label "Referral link aktif" / "link produk" | T12 | Diperbaiki di T14 (bagian 8) |
| 13 | Celah keamanan pada dependensi (Symfony, Laravel, `ws`) muncul selama pengerjaan | Review 1 dan 4 Des | Diperbarui ke versi patch tanpa paket baru; `composer audit` dan `npm audit` bersih |
| 14 | Menjalankan seluruh test menghapus foto profil dan sampul produk asli di lingkungan pengembangan (seeder membersihkan file yang tidak ada di database test) | T14 | Semua test kini memakai disk palsu lewat `tests/TestCase.php`, ditambah test regresi; sampul dipulihkan dari sumbernya |

## 8. Perbaikan T14

| Kode | Sebelum | Sesudah |
|---|---|---|
| T14-1 | Seluruh test menghapus unggahan asli di `storage/app/public` yang tidak ada di database test | Semua test memakai disk palsu (`tests/TestCase.php`); daftar file `storage/app` dibandingkan sebelum dan sesudah seluruh test: tidak ada file yang bertambah, berubah, atau hilang (test T14-1 hanya menaruh lalu menghapus file penandanya sendiri) |
| T12-1 | "Komisi Terkredit Bulan Ini" (Dashboard dan Pembayaran Masuk) menjumlah komisi berdasarkan `commissions.created_at` | Memakai `AffiliatePerformance::activeCommission()` dengan `ReportPeriod::monthToDate()`: acuan tanggal bayar order, sama dengan kolom Komisi Aktif di Performa Afiliasi |
| T12-2 | Conversion di daftar dan detail Afiliator admin 1 desimal ("33,3%") | 2 desimal ("33,33%") seperti halaman lain |
| T12-3 | Kartu "Total Link" berketerangan "Referral link aktif"; admin menulis "N link produk" | "Semua link Anda, termasuk tautan umum"; "N link referral" dan "N link referral dibuat" |

## 9. Batasan dan pertanyaan terbuka

- Rate default 10% masih asumsi PRD dan belum dikonfirmasi pemilik bisnis.
- Saldo afiliator bisa negatif bila komisi yang sudah dicairkan kemudian dibatalkan. Pencairan di luar lingkup PRD dan perlu keputusan bisnis.
- Tautan umum (tanpa produk) sudah didukung di data, atribusi, komisi, rekap, dan tampilan, tetapi belum ada tombol pembuatnya di antarmuka afiliator. Saat ini hanya dibuat dari kode, misalnya seeder data contoh, atau `ReferralLinkService::createOrGetForAffiliate($afiliator, null)` yang sudah mendukung produk kosong.
- Kode referral yang diketik manual tetap diatribusikan walaupun cookie atribusinya sudah kedaluwarsa (`docs/DECISIONS.md` bagian 5).
- Keputusan K1 sampai K7 memakai pilihan usulan. Bila tim memutuskan lain, ubah `AffiliatePerformance` dan tampilan Performa/Ringkasan.
- Waktu disimpan dalam WIB (keputusan lama proyek), bukan UTC seperti PRD 6.1. Semua batas tanggal dihitung di aplikasi sehingga hasilnya konsisten.
