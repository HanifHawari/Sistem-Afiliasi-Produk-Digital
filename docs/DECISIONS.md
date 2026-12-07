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

## 7. Status Transaksi & State Machine (T5)
- **Keputusan:**
  - Status order: `pending`, `waiting_verification`, `paid` (= `success` PRD), `rejected`, dan status baru `cancelled`. `waiting_verification` dan `rejected` dipertahankan karena alur bukti bayar yang sudah ada bergantung padanya.
  - Transisi sah (di `OrderStatus::allowedTransitions()`): `pending` -> `waiting_verification` | `paid` | `rejected` | `cancelled`; `waiting_verification` -> `paid` | `rejected` | `cancelled`; `rejected` -> `waiting_verification` | `cancelled`; `paid` -> `cancelled`; `cancelled` -> (tidak ada). Lainnya ditolak dengan `InvalidOrderTransition` berisi pesan yang menyebut status asal dan tujuan.
  - Semua perubahan status lewat `App\Services\Order\OrderStatusService::transition()`: kunci baris order, validasi transisi, cek hak akses, simpan kolom terkait (`paid_at`, `verified_by/at`, `cancelled_at`), tulis `order_status_logs`, lalu efek ke komisi, semuanya dalam satu transaksi database.
  - Hak akses di server: hanya admin untuk `paid`, `rejected`, `cancelled` (route `role:admin` + cek di service). Customer hanya boleh `-> waiting_verification` untuk order miliknya (unggah bukti bayar, alur yang sudah ada).
  - `paid`: memanggil `CommissionService::createForOrder()` (idempoten). `-> cancelled`: komisi terkait diubah ke `cancelled` (void), tidak dihapus; akses unduh tertutup karena unduhan hanya untuk `paid`.
  - Log `order_status_logs`: `order_id`, `from_status`, `to_status`, `changed_by`, `note` (alasan penolakan/pembatalan), `created_at`. Pembuatan order (`null -> pending`) belum dicatat sebagai log; perubahan status setelahnya selalu dicatat.
  - Pembatalan oleh admin wajib menyertakan alasan, ditampilkan di panel inspeksi bersama riwayat status.
- **Alasan:** PRD §6.5 (state machine, void bukan hapus, catat siapa/kapan/dari/ke).
- **Catatan terbuka:** bila komisi sudah dicairkan lalu order dibatalkan, saldo afiliator (`balanceFor`) bisa menjadi negatif. Pencairan di luar lingkup PRD; perlu keputusan bisnis.

## 8. Hasil Review Batch 1 (T1–T5)
- **Diperbaiki:**
  - Seeder membuat klik contoh tanpa `affiliate_id`/`product_id` (event model dimatikan oleh `WithoutModelEvents`); kini diisi eksplisit dan diuji di `AuditFixesTest`. Tanpa ini rekap per afiliator/produk (T9) pada data contoh akan bernilai 0.
  - `down()` migrasi T1: di MySQL, index baru pada kolom ber-foreign key (`orders.affiliate_id`, `commissions.affiliate_id`, `referral_clicks.referral_link_id`) menggantikan index bawaan foreign key. Rollback kini melepas foreign key, menghapus index, lalu memasang ulang foreign key lama (aturan hapus tetap sama). Teruji di MySQL 8.4.3.
  - Panel admin tidak lagi menghitung komisi sebagai potongan untuk order `rejected`/`cancelled`.
  - Perbandingan ID di `CommissionService` dibuat eksplisit `int`.
- **Batasan yang diketahui:** rollback migrasi T1 ditolak di awal (sebelum skema diubah) bila sudah ada tautan umum (`product_id` kosong), karena kolom itu dikembalikan menjadi wajib diisi.
- **Uji MySQL (database terpisah, lalu dihapus):** `migrate:fresh`, `migrate:reset`, rollback 3 langkah + migrate ulang, jalur upgrade dari data lama (IP mentah ter-hash lalu kolomnya dihapus, `affiliate_id`/`paid_at`/`calculated_at` ter-backfill), dan 219 test dijalankan di MySQL: semua lulus.

## 9. Review Seluruh Proyek (1 Des 2026)
- **Pembaruan keamanan dependensi:** `composer audit` menemukan 5 CVE (dilaporkan 25 Nov 2026) pada `symfony/http-kernel`, `symfony/mailer`, dan `symfony/routing`. Diperbarui lewat `composer update "symfony/*"`: 16 paket naik versi patch di seri 7.4 / contracts 3.8, tanpa paket baru. Setelahnya `composer audit` bersih; 219 test lulus di SQLite dan MySQL.
- **Tampilan:** status `cancelled` di sisi customer kini memakai badge merah (sebelumnya jatuh ke gaya default abu-abu); riwayat komisi di detail afiliator mencoret nominal komisi yang batal; detail pesanan customer menampilkan waktu pembatalan.
- **Kebersihan kode:** tidak ditemukan kode debug, TODO, kode terkomentari, output Blade tanpa escape, maupun SQL mentah berisi input. `ReferralLink::scopeActive()` yang tidak terpakai kini dipakai `ReferralTracker::eligibleLinks()`.
- **Dokumentasi tim:** `docs/REFERRAL-INTEGRATION.md` dan `docs/RENCANA-KERANGKA.md` diselaraskan dengan perilaku terbaru (anti-spam 10 menit berbasis visitor, `ip_hash`, `resolveAttribution()`, `OrderStatusService`, rumus komisi integer).

## 10. Tema Bingkai Biru (permintaan user, 1 Des 2026)
- **Keputusan:** header dan sidebar dashboard (admin & afiliator, satu layout `dashboard`) serta navbar toko diberi latar biru; area konten tetap terang. Menu aktif dibalik menjadi pil putih. Halaman profil mendapat banner identitas biru (foto, nama, email, peran, tanggal bergabung); form tetap di kartu putih. `autofocus` pada input nama profil dihapus.
- **Alasan:** mengurangi dominasi putih dan menyamakan identitas dengan halaman login yang biru. Bingkai memakai biru lebih gelap (`blue-700/800`) dari kartu statistik (`blue-600`) agar kartu tetap menonjol; konten tidak dibuat biru karena tabel, angka, dan form paling mudah dibaca di latar terang. `autofocus` di HP memunculkan keyboard dan membuat halaman melompat melewati banner.
- **Dampak ke tim:** komponen bersama berubah (`layouts/dashboard`, `layouts/shop`, `layouts/admin`, `sidebar-link`, `sidebar-heading`, `partials/brand`, `profile/edit`). Panduan pemakaian warna ada di `docs/RENCANA-KERANGKA.md` bagian 8.
- **Revisi (permintaan user):** header di luar kolom sidebar dikembalikan putih karena terlalu dominan. Biru hanya di kolom kiri: blok logo + nama di header (selebar sidebar) menyatu dengan sidebar. Navbar toko dikembalikan putih seperti semula (logo & nama biru), karena toko tidak punya sidebar. Ukuran logo/nama di `lg` dikecilkan agar nama tidak terpotong di blok `w-72` (diukur pada lebar 1024–1920px).

## 11. Pengujian Alur Klik sampai Komisi (T6, 2 Des 2026)
- **Data contoh:** `database/seeders/FlowSampleSeeder.php` (jalankan `php artisan db:seed --class=FlowSampleSeeder`, aman diulang). Seluruh data dibuat lewat service aplikasi (`ReferralTracker`, `OrderStatusService`, `CommissionService`) sehingga klik, atribusi, riwayat status, dan komisi terbentuk seperti pemakaian nyata. Skenario: 3 afiliator (1 dinonaktifkan), 3 produk (1 tanpa rate → default), 4 tautan (1 tautan umum), 11 kunjungan (1 duplikat), 8 order mencakup paid, rejected, cancelled setelah paid, organik, afiliator nonaktif, dan atribusi kedaluwarsa. Angka harapan dihitung manual dan ditulis di docblock seeder.
- **Test:** `tests/Feature/AffiliateFlowTest.php` — (1) angka hasil seeder = hitungan manual (klik per tautan, atribusi per order, nominal/rate/status komisi, saldo, omzet, jumlah riwayat status); (2) seeder aman dijalankan dua kali; (3) alur HTTP penuh: buka `/r/{code}` → checkout → unggah bukti → admin setujui (komisi 42.000) → unduh → admin batalkan (komisi void, saldo kembali, unduh ditolak); (4) pemeriksa konsistensi terbukti mendeteksi data rusak.
- **Pemeriksa konsistensi:** `tests/Concerns/ChecksAffiliateDataIntegrity.php` (dipakai lagi di T7/T12): klik vs tautan, hash IP, atribusi vs pemilik tautan, klik asal, self-referral, `paid_at`/`cancelled_at`, komisi (penerima, rumus, status vs status order), dan kesinambungan riwayat status.
- **Hasil:** logika alur (klik, atribusi, transaksi, status, komisi) **tidak menunjukkan bug** — data dari `FlowSampleSeeder` dan alur HTTP lolos semua aturan, dan di MySQL `afiliasi_db` 19/19 angka cocok dengan hitungan manual. Namun saat data contoh dibuka di aplikasi, **tampilan lama milik tim belum mengakomodasi tautan umum dan produk tanpa rate** (T6-9 s.d. T6-11), termasuk satu error 500.

### Temuan untuk T7 (data contoh `DatabaseSeeder`, diukur dengan pemeriksa di atas)
| Kode | Temuan | Jumlah | Dampak |
|---|---|---|---|
| T6-1 | Order `paid` tanpa `paid_at` (seeder hanya mengisi `verified_at`) | 31 dari 31 | Rekap berbasis `paid_at` (T9) melewatkan semua penjualan contoh |
| T6-2 | Order non-pending tanpa `order_status_logs` | 33 | Riwayat status contoh kosong; data contoh tidak mencerminkan alur T5 |
| T6-3 | Order beratribusi tanpa `click_event_id` | 13 | Transaksi contoh tidak bisa ditelusuri ke klik asal (PRD 6.3) |
| T6-4 | Order beratribusi terjadi **sebelum** klik pertama tautannya (klik contoh hanya ±5 hari terakhir, order tersebar 45 hari) | 10 dari 11 | Rekap per rentang tanggal (T9) akan menampilkan pembelian tanpa klik / conversion > 100% |
| T6-5 | Tidak ada contoh order `cancelled` | 0 | Status baru T5 dan komisi void tidak terlihat di data contoh |
| T6-6 | Dua sumber "tanggal bayar": dashboard/laporan memakai `verified_at`, alur baru juga mengisi `paid_at` | — | Perlu satu acuan untuk rekap T9 (usul: `paid_at`) |
| T6-7 | Waktu disimpan Asia/Jakarta, bukan UTC (PRD 6.1, keputusan sebelumnya) | — | Batas tanggal rekap harus dihitung di aplikasi (`now()`), bukan `NOW()` database, agar tidak bergeser 7 jam |
| T6-8 | Daftar order admin diurutkan `created_at` saja; order dengan detik yang sama tampil acak (bukan terbaru dulu) | rendah | Tambah urutan kedua `id` |
| T6-9 | **Halaman admin Detail Afiliator error 500** bila afiliator punya tautan umum (`admin/affiliates/show.blade.php` baris 62 membaca `$link->product->name`) | Ayu → HTTP 500 | Admin tidak bisa membuka detail afiliator yang memakai tautan umum. **Sudah diperbaiki 2 Des (awal T7, atas permintaan user)**: tautan umum tampil "Tautan umum (semua produk)", test regresi `test_detail_page_handles_general_link_without_product` |
| T6-10 | Produk tanpa rate (memakai default 10%) tampil **"Komisi 0%"** (katalog afiliator), **"Komisi %"** (dropdown link), **"Afiliasi 0%"** (admin produk); nominal sudah benar | 3 halaman | Afiliator/admin mendapat informasi rate yang salah |
| T6-11 | Tautan umum diberi label **"Produk Dihapus"** di halaman Link & Kampanye afiliator | 1 halaman | Menyesatkan: tautan umum bukan produk yang dihapus |

Catatan terbuka lama tetap berlaku: saldo afiliator bisa negatif bila komisi yang sudah dicairkan dibatalkan; rate default 10% masih asumsi.

## 12. Perbaikan Hasil Pengujian (T7, 3 Des 2026)
Semua temuan T6 ditangani; test regresi di `tests/Feature/FlowFindingsRegressionTest.php` (satu test per temuan, terbukti 0/6 lulus tanpa perbaikan dan 6/6 dengan perbaikan) ditambah `AffiliateManagementTest::test_detail_page_handles_general_link_without_product` untuk T6-9.

| Kode | Perbaikan |
|---|---|
| T6-1..T6-5 | `DatabaseSeeder` membuat order contoh lewat `OrderStatusService` pada waktu contoh (helper `at()` + `Carbon::setTestNow`, dipulihkan setelahnya): `paid_at`, riwayat status, dan komisi terbentuk seperti alur nyata. Tiap order beratribusi mendapat klik asal 20 menit sebelum checkout (`click_event_id`). Klik contoh tersebar merata 45 hari (sama dengan rentang riwayat penjualan). Ditambah contoh order dibayar lalu dibatalkan (komisi void). Urutan acak riwayat penjualan (`mt_srand(45)`) tidak berubah, sehingga nominal dan saldo contoh tetap sama. |
| T6-6 | `paid_at` menjadi satu-satunya acuan tanggal bayar: dashboard admin (omzet bulan ini, pembanding bulan lalu, produk terlaris), kartu "Terverifikasi Hari Ini", omzet per rekening, dan laporan penjualan (filter, urutan, grafik, isi kolom CSV) memakai `paid_at`. Judul kolom CSV tetap "Tanggal Verifikasi" agar format laporan tim tidak berubah (nilainya sama untuk order paid). Model `Order` kini mengisi `paid_at` (dari `verified_at` atau waktu sekarang) dan `cancelled_at` otomatis bila status di-set langsung tanpa `OrderStatusService`. `verified_at` tetap berarti waktu keputusan admin (setuju/tolak). |
| T6-7 | Diperiksa: tidak ada query yang memakai `NOW()`/`CURDATE()` database; semua batas tanggal dihitung di aplikasi. Tidak perlu perubahan; aturan ini wajib diikuti rekap T9. |
| T6-8 | Daftar order admin dan "Pesanan Saya" customer memakai `id` sebagai urutan kedua. |
| T6-9 | Diperbaiki 2 Des (`7742ffb`). |
| T6-10 | Tampilan rate memakai `Product::effectiveCommissionRate()` di katalog afiliator, dropdown link, dan daftar produk admin (ditandai "(default)" lewat `usesDefaultCommissionRate()`). Form edit admin kini terisi rate efektif; sebelumnya terisi 0 sehingga menyimpan ulang produk tanpa rate akan **mengubah komisinya menjadi 0%** (bug laten). |
| T6-11 | Halaman Link & Kampanye: tautan umum berlabel "Tautan umum (semua produk)" dan "Berlaku untuk semua produk" (sebelumnya "Produk Dihapus" dan "Rp 0"). Produk yang dihapus ikut menghapus tautannya (cascade), jadi produk kosong di sana selalu berarti tautan umum. |

Catatan terbuka yang tetap berlaku: saldo afiliator bisa negatif bila komisi yang sudah dicairkan dibatalkan; rate default 10% masih asumsi.

## 13. Usulan Dashboard (T8, 4 Des 2026)
- Draf usulan ada di `docs/USULAN-DASHBOARD.md`: kamus metrik resmi (klik per `occurred_at`, pembelian = order `paid` beratribusi per `paid_at`, conversion = pembelian/klik × 100 dibulatkan 2 desimal dengan klik 0 → 0, komisi aktif = `approved`), usulan dashboard admin (T10) dan afiliator (T11), serta usulan satu service rekap untuk T9 dengan agregasi di database.
- **Belum menjadi keputusan final.** Tujuh pertanyaan (K1–K7: letak dashboard admin, cara mengelompokkan per produk untuk tautan umum, conversion > 100% dalam satu rentang, rentang default, pengunjung unik, penyatuan hitungan conversion di halaman lama, kolom komisi batal) menunggu kesepakatan tim sebelum T9 dikerjakan. Bila tim tidak memutuskan, T9 memakai pilihan "usulan" di dokumen tersebut.

## 14. Review Menyeluruh (4 Des 2026)
Diuji ulang: 234 test di SQLite (urutan normal dan acak) dan MySQL 8.4.3, siklus migrasi MySQL, Pint, build, kompilasi view, `php -l`, audit dependensi, serta audit tampilan 51 halaman × desktop & HP (102 tampilan; 0 error JS, aset gagal, gambar rusak, atau scroll menyamping) pada aplikasi yang berjalan.

| Temuan | Bukti | Perbaikan |
|---|---|---|
| 16 CVE baru `laravel/framework` (dilaporkan 3–4 Des), antara lain bypass kedaluwarsa signed URL (dipakai tautan unduh), bypass `Rule::exists` di MySQL (dipakai checkout), bypass mass-assignment, XSS di komponen Blade | `composer audit` | `composer update laravel/framework --with-dependencies`: 13.40.0 → 13.45.0 plus 14 dependensi naik minor/patch, tanpa paket baru; `composer audit` bersih |
| 1 celah high pada `ws` (dependensi tidak langsung) | `npm audit` | `npm audit fix` (tanpa `--force`): 8.22.1 → 8.23.1; 0 celah |
| **Laporan & dashboard kehilangan omzet**: sejak T7 memakai `paid_at`, order paid lama tanpa `paid_at` (seeder lama / disetujui sebelum T5) tidak terhitung. Di `afiliasi_db`: 31 dari 37 order paid, Rp3.623.000 | Kueri MySQL langsung | Migrasi `2026_12_04_000001_backfill_missing_paid_at_on_orders`: isi `paid_at` dari `COALESCE(verified_at, updated_at, created_at)` dan `cancelled_at` yang kosong (aman diulang, menunggu kolom T1 ada). Setelahnya laporan 30 hari = MySQL langsung (Rp2.804.999, 24 order) |
| Produk data contoh alur tanpa file: order paid contoh tidak bisa diunduh (aplikasi menampilkan pesan "file belum tersedia", tidak error) | Uji unduhan HTTP | `FlowSampleSeeder` memberi PDF contoh (memakai `DatabaseSeeder::fakeProductFile`, kini publik) dan melengkapi file yang hilang saat dijalankan ulang; test memakai storage palsu |
| Tampilan status "menunggu verifikasi" tidak bisa diaudit di aplikasi (tidak ada datanya) | — | Test baru merender halaman detail/bayar/daftar customer dan panel admin untuk kelima status |

## 15. Rekap Klik, Pembelian, Conversion Rate (T9, 7 Des 2026)
- **Keputusan K1–K7:** sampai T9 dikerjakan tim belum memberi keputusan, jadi dipakai pilihan "usulan" di `docs/USULAN-DASHBOARD.md` bagian 6 (K1 menu baru "Performa Afiliasi", K2 per produk tautan + baris "Tautan umum", K3 conversion > 100% ditampilkan apa adanya, K4 default 30 hari, K5 tanpa pengunjung unik, K6 satu rumus conversion, K7 kolom komisi batal). Bisa diubah bila tim memutuskan lain.
- `App\Services\Report\ReportPeriod`: preset 7/30/90 hari + tanggal bebas (maks. 2 tahun, ditukar bila terbalik, tanggal tidak valid diabaikan); batas dihitung di aplikasi 00:00:00–23:59:59 WIB; `previous()` untuk pembanding.
- `App\Services\Report\AffiliatePerformance`: `totals()`, `byAffiliate()`, `byLink()`, `byProduct()` dengan `COUNT`/`SUM ... GROUP BY` di database (jumlah kueri tetap, diuji). Definisi metrik sesuai kamus T8; komisi aktif/batal dihitung dari order yang `paid_at`-nya di rentang. Lolos di MySQL dengan `ONLY_FULL_GROUP_BY`.
- K6: rumus conversion `AffiliatePerformance::conversionRate()` kini dipakai juga oleh `ReferralStatistics`, halaman Link & Kampanye, serta daftar dan detail afiliator admin (sebelumnya dihitung sendiri-sendiri di 5 tempat).
- Index baru `orders.paid_at` (migrasi `2026_12_07_000001`, aman bila kolom T1 belum ada).

## 16. Dashboard Admin "Performa Afiliasi" (T10, 8 Des 2026)
- Halaman baru `/admin/performance` (`Admin\PerformanceController`, menu samping "Performa Afiliasi" di bawah Dashboard; K1). Akses lewat grup route `role:admin` (diuji: tamu diarahkan ke login, afiliator & customer 403).
- Isi: filter periode bersama (`partials/period-filter`, dipakai juga dashboard afiliator), 4 kartu (Total Klik, Total Pembelian, Conversion Rate, Komisi Aktif + komisi batal) dengan pembanding periode sebelumnya, tabel Per Afiliator (termasuk nonaktif, baris Total) dan Per Produk (K2, baris "Tautan umum"), keterangan conversion > 100% (K3).
- Ditemukan & diperbaiki saat uji tampilan: baris Total semula di `<tfoot>` sehingga tidak mendapat padding `.data-table` (tidak sejajar di desktop & HP); dipindah ke `<tbody>`.
- Belum dibuat: ringkasan di halaman Dashboard utama (K1 menyebut tautan dari Dashboard); akses lewat menu samping.

## 17. Dashboard Afiliator (T11, 9 Des 2026)
- `/affiliate` kini memakai `AffiliatePerformance` (T9) dengan `affiliateId` diambil dari `$request->user()`, bukan dari parameter. Parameter seperti `affiliate_id`, `user_id`, `id` tidak dibaca sama sekali, jadi tidak bisa dipakai melihat data afiliator lain (diuji eksplisit). Grup route `role:affiliate` tetap menolak tamu, admin, dan customer.
- Isi: filter periode yang sama dengan admin (default 30 hari, K4), kartu Klik, Pembelian, Conversion Rate, Komisi Aktif (+ komisi batal, K7), tabel Per Tautan (termasuk "Tautan umum", baris Total), dan riwayat 5 penjualan berhasil terakhir. Saldo siap cair sengaja **tidak** ikut filter (sepanjang waktu) dan diberi label begitu, karena yang bisa ditarik adalah saldo keseluruhan.
- Riwayat penjualan kini memakai tanggal bayar (`paid_at`), sama dengan acuan rekap; sebelumnya tanggal order dibuat.
- Perbaikan tampilan yang ditemukan saat uji lintas lebar layar (berlaku juga untuk halaman lain yang memakai komponen sama):
  - Filter periode (`partials/period-filter` dan Laporan Penjualan): di HP teks tanggal terpotong ("07/11/20") karena dua input + tombol dijejalkan satu baris; kini tombol Terapkan turun ke baris sendiri. Di 1024–1365px (ada sidebar) tab preset terlipat dua baris di dalam kotaknya; kini toolbar boleh pindah baris dan tanggal tetap di kanan bila muat.
  - Kartu statistik (`x-stat-card`): `rupiah()` memakai spasi tak terputus sehingga di grid 3/4 kolom yang sempit angka dipotong di tengah ("Rp 3.052.99 / 9" di Laporan 1280px, "Rp 181.150" di Penarikan 640px). Ukuran angka di layar >= sm kini mengikuti lebar kartu (`clamp(1.25rem, 13cqi, 1.75rem)`, container query bawaan browser, tanpa plugin baru). Dicek 12 halaman x 9 lebar (390–1920px): tidak ada angka terlipat.
  - Kartu saldo tanpa header kehilangan padding atas (`.card-body` dirancang di bawah `.card-header`); ditambah `pt-5 sm:pt-7`.

## 18. Pengecekan Angka Dashboard vs Data (T12, 10 Des 2026)
- Pembanding dibuat **independen** dari `AffiliatePerformance`: klik dihubungkan lewat pemilik tautan (bukan kolom `referral_clicks.affiliate_id`), dikelompokkan sekaligus per (afiliator, tautan, produk), batas tanggal ditulis manual. Dengan begitu kesalahan di salah satu jalur (kode atau data) akan terlihat sebagai selisih. Uji mutasi membuktikan test gagal bila filter tanggal, status komisi, atau pembulatan diubah.
- Test memakai `DatabaseSeeder` + `FlowSampleSeeder` dengan `mt_srand` dan `travelTo` tetap agar hasil bisa diulang, plus data tepat di batas rentang.
- Cek langsung di `afiliasi_db` memakai angka **yang tampil di HTML** (bukan data view) agar format dan pembulatan ikut teruji. Skrip cek berada di luar repo (butuh server berjalan dan akun MySQL lokal); query-nya dicatat di `docs/VALIDASI.md` 1.1 agar bisa diulang.
- Temuan T12-1 sampai T12-3 tidak menimbulkan selisih angka saat ini, jadi tidak langsung diubah di T12 (lingkup T12 adalah pengecekan); perbaikannya dijadwalkan di T14 sesuai TASKS.

## 19. Validasi Akurasi Komisi dan Rekap (T13, 11 Des 2026)
- Dataset uji ditulis sebagai **data** (`database/seeders/data/validation-dataset.json`), bukan kode, dan hasil hitung manual disimpan terpisah di `tests/Fixtures/validation-expected.json`. Angka manual dihitung dari aturan bisnis (PRD, kamus metrik T8), tidak memakai keluaran sistem, agar test benar-benar membandingkan dua jalur.
- `ValidationDatasetSeeder` memutar ulang kejadian lewat layanan yang sama dengan aplikasi (`ReferralTracker::recordClick`, `Order::create`, `OrderStatusService::transition`) dengan `Carbon::setTestNow` per kejadian, jadi anti-duplikat klik, atribusi, `paid_at`, dan komisi dihasilkan oleh kode asli. Seeder tidak dipasang di `DatabaseSeeder` dan dilewati bila akun validasi sudah ada, supaya tidak mencampur data demo.
- Kasus yang sengaja dimasukkan: harga ganjil yang menguji pembulatan setengah ke atas (Rp99.999 × 12,5%, Rp15.005 × 10%, Rp10.001 × 15%), produk tanpa rate (pakai default), tautan umum, klik duplikat < 10 menit, order dibatalkan setelah bayar, order ditolak, order tanpa tautan, dan kejadian tepat 00:00:00/23:59:59 di batas rentang.
- Test memaksa `affiliate.default_commission_rate = 10` agar hasil tidak bergantung pada `.env` mesin.
- Laporan baris per baris dibuat oleh test yang sama bila `VALIDATION_REPORT` diisi (tanpa variabel itu test tidak menulis file apa pun), sehingga tabel di `docs/VALIDASI.md` berasal dari keluaran nyata, bukan disalin tangan.
- Tidak ada selisih yang ditemukan, jadi T13 tidak mengubah kode aplikasi.

## 20. Perbaikan Temuan T12 dan Dokumentasi Akhir (T14, 14 Des 2026)
- **T12-1:** kartu "Komisi Terkredit Bulan Ini" (Dashboard admin dan Pembayaran Masuk) tidak lagi menjumlah `commissions.created_at`, tetapi memanggil `AffiliatePerformance::activeCommission(ReportPeriod::monthToDate())`. Dengan begitu definisi komisi aktif hanya ada di satu tempat (kode yang sama dengan kolom Komisi Aktif di Performa Afiliasi), sejalan dengan K6 untuk conversion. `ReportPeriod::monthToDate()` = tanggal 1 bulan berjalan 00:00:00 s.d. hari ini 23:59:59 WIB. Dampak nyata: komisi dari order yang dibayar 23:59:59 di akhir bulan tetapi tercatat beberapa detik kemudian kini masuk bulan yang benar; komisi order yang sudah batal tetap tidak dihitung.
- **T12-2:** conversion di daftar dan detail Afiliator admin ditampilkan 2 desimal. Satu ekspektasi test lama (`AffiliateManagementTest`, "konversi 25,0%") diubah ke "25,00%" karena format itulah yang memang diganti; kekuatan assertion tidak berubah.
- **T12-3:** label disesuaikan dengan yang dihitung (semua tautan, produk dan umum, aktif maupun tidak), bukan mengubah hitungannya, karena daftar di halaman yang sama juga menampilkan semua tautan.
- Test regresi `tests/Feature/DashboardFindingsRegressionTest.php` ditulis lebih dulu dan terbukti gagal 3/3 pada kode lama.
- **T14-1 (ditemukan saat mengambil bukti T14): test menghapus file unggahan asli.** Foto profil admin dan 9 sampul produk di `afiliasi_db` tampil rusak. Penyebab: `DashboardConsistencyTest` (T12) hanya memalsukan disk `local`, lalu menjalankan `DatabaseSeeder`, yang di akhir menghapus file di `storage/app/public/{avatars,qris,products/thumbnails,promo-materials}` yang tidak dirujuk database. Karena yang dibaca adalah database test, unggahan asli di lingkungan pengembangan ikut terhapus setiap kali seluruh test dijalankan (sejak 6 Des). Disk `local` (bukti bayar, file produk) tidak terdampak.
  - Perbaikan: `tests/TestCase.php` kini memalsukan disk `local` dan `public` di `setUp()` untuk semua test, jadi tidak ada test yang bisa menyentuh `storage/app` lagi, termasuk test baru yang lupa memanggil `Storage::fake`. Dipilih di kelas dasar, bukan hanya di test penyebab, karena kesalahan yang sama mudah terulang.
  - Test regresi `test_t14_1_seeding_inside_tests_never_deletes_real_uploads` menaruh file penanda langsung di folder storage, menjalankan seeder, lalu memastikan penanda masih ada. Terbukti gagal tanpa pengaman; pembuktiannya dijalankan dengan `LARAVEL_STORAGE_PATH` ke folder sementara agar storage asli tidak tersentuh lagi.
  - Pemulihan data dev: 9 sampul dibuat ulang dari `database/seeders/sampul` dengan proses yang sama seperti seeder, disimpan di path yang dirujuk database; 9 file sisa test yang tidak dirujuk dihapus. Foto profil admin tidak bisa dipulihkan (unggahan pengguna, tidak ada salinan) dan perlu diunggah ulang lewat Profil.
- `docs/FITUR-DATA.md` merangkum fitur, cara memakai, definisi angka, konfigurasi, test, kendala dan solusi, serta batasan. Saat menulisnya ditemukan bahwa tautan umum belum bisa dibuat dari antarmuka afiliator (hanya dari kode/seeder); dicatat sebagai batasan, tidak dikerjakan karena di luar lingkup T14.
