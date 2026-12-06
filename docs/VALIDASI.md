# Validasi Angka Dashboard dan Komisi

Dokumen ini mencatat pengecekan bahwa angka yang ditampilkan sistem sama dengan data sebenarnya (PRD 6.8).

- Bagian 1: angka dashboard vs query langsung ke database (T12, 10 Des 2026).
- Bagian 2: akurasi komisi dan rekap terhadap dataset uji yang dihitung manual (T13, 11 Des 2026).

Definisi metrik mengikuti kamus di `docs/USULAN-DASHBOARD.md` bagian 3 (ringkas: klik difilter `occurred_at`; pembelian = order `paid` beratribusi, difilter `paid_at`; conversion = pembelian / klik x 100, 2 desimal, klik 0 menjadi 0; komisi aktif/batal dari order yang `paid_at`-nya di rentang; rentang inklusif 00:00:00 sampai 23:59:59 WIB).

## 1. Angka dashboard vs query langsung (T12)

### 1.1 Cara mengecek

Query pembanding ditulis **terpisah** dari kode rekap (`App\Services\Report\AffiliatePerformance`) dan sengaja memakai jalur data yang berbeda:

| Hal | Kode rekap sistem | Query pembanding |
|---|---|---|
| Pemilik klik | kolom `referral_clicks.affiliate_id` | pemilik tautan (`referral_links.affiliate_id`) lewat JOIN |
| Pengelompokan | satu `GROUP BY` per tabel (per afiliator, per tautan, per produk) | satu `GROUP BY (afiliator, tautan, produk)`, lalu dijumlah per kelompok |
| Batas tanggal | `ReportPeriod` | ditulis manual (test) / dihitung sendiri oleh skrip (cek langsung) |
| Conversion | `AffiliatePerformance::conversionRate()` | dihitung ulang: `round(pembelian * 100 / klik, 2)` |

Query pembanding (parameter `?` = batas awal dan akhir rentang):

```sql
-- Klik per (afiliator, tautan, produk tautan)
SELECT rl.affiliate_id, rl.id, rl.product_id, COUNT(*)
FROM referral_clicks rc JOIN referral_links rl ON rl.id = rc.referral_link_id
WHERE rc.occurred_at BETWEEN ? AND ?
GROUP BY rl.affiliate_id, rl.id, rl.product_id;

-- Pembelian dan omzet
SELECT o.affiliate_id, o.referral_link_id, rl.product_id, COUNT(*), SUM(o.amount)
FROM orders o LEFT JOIN referral_links rl ON rl.id = o.referral_link_id
WHERE o.status = 'paid' AND o.affiliate_id IS NOT NULL AND o.paid_at BETWEEN ? AND ?
GROUP BY o.affiliate_id, o.referral_link_id, rl.product_id;

-- Komisi aktif dan batal
SELECT c.affiliate_id, o.referral_link_id, rl.product_id,
       SUM(CASE WHEN c.status = 'approved' AND o.status = 'paid' THEN c.amount ELSE 0 END),
       SUM(CASE WHEN c.status = 'cancelled' THEN c.amount ELSE 0 END)
FROM commissions c JOIN orders o ON o.id = c.order_id LEFT JOIN referral_links rl ON rl.id = o.referral_link_id
WHERE o.paid_at BETWEEN ? AND ?
GROUP BY c.affiliate_id, o.referral_link_id, rl.product_id;
```

Dua cara pengecekan:

1. **Test otomatis** `tests/Feature/DashboardConsistencyTest.php` (ikut dijalankan setiap `phpunit`). Data: `DatabaseSeeder` + `FlowSampleSeeder` dengan `mt_rand` dan tanggal dikunci (hari ini = 10 Des 2026), ditambah klik dan pembayaran **tepat** di batas rentang 30 hari serta 1 detik di luarnya. Angka yang dikirim ke tampilan `/admin/performance` (kartu, per afiliator, per produk) dan `/affiliate` untuk tiap afiliator aktif (kartu, per tautan) dibandingkan dengan query di atas untuk 4 periode: 7, 30, 90 hari, dan tanggal bebas. Test juga memeriksa jumlah baris per afiliator/produk/tautan sama dengan total (tidak ada data yang hilang dari tabel) dan tautan yang tampil hanya milik afiliator yang login.
2. **Cek langsung di database pengembangan** `afiliasi_db` (MySQL 8.4.3, data hasil uji alur T6/T7): halaman diambil lewat HTTP dari server yang berjalan dengan login tiap peran, angka **yang tampil di HTML** diurai, lalu dibandingkan dengan query di atas langsung ke MySQL. Selain dua dashboard baru, ikut dicek halaman lain yang menampilkan angka: Dashboard admin (bulan berjalan), daftar Afiliator admin, dan Link & Kampanye afiliator (sepanjang waktu).

### 1.2 Hasil test otomatis

| Database | Hasil |
|---|---|
| SQLite (bawaan test) | 3/3 test lulus, 332 assertion |
| MySQL 8.4.3, `ONLY_FULL_GROUP_BY` (database sementara) | 3/3 test lulus, 332 assertion |

Bukti bahwa test benar-benar menangkap kesalahan (uji mutasi: kode rekap sengaja dirusak sementara, lalu dikembalikan):

| Kerusakan yang disisipkan | Hasil test |
|---|---|
| Pembelian difilter `created_at`, bukan `paid_at` | gagal (1/3 lulus) |
| Klik tanpa filter tanggal | gagal (0/3 lulus) |
| Komisi order batal ikut dihitung sebagai komisi aktif | gagal (1/3 lulus) |
| Conversion dibulatkan 1 desimal | gagal (1/3 lulus) |

Test yang tetap lulus pada mutasi adalah pemeriksaan data batas, yang memang tidak menguji hal-hal tersebut.

### 1.3 Hasil cek langsung di `afiliasi_db`

Periode (batas dihitung sendiri oleh skrip, WIB, inklusif; hari ini = 2026-12-06):

| Periode | Dari | Sampai |
|---|---|---|
| 7 hari | 2026-11-30 00:00:00 | 2026-12-06 23:59:59 |
| 30 hari | 2026-11-07 00:00:00 | 2026-12-06 23:59:59 |
| 90 hari | 2026-09-08 00:00:00 | 2026-12-06 23:59:59 |
| November 2026 (tanggal bebas) | 2026-11-01 00:00:00 | 2026-11-30 23:59:59 |

**Ringkasan per halaman** (semua periode):

| Halaman | Angka dibandingkan | Cocok | Selisih |
|---|---:|---:|---:|
| Admin · Performa (kartu) | 20 | 20 | 0 |
| Admin · Performa (per afiliator) | 148 | 148 | 0 |
| Admin · Performa (per produk) | 260 | 260 | 0 |
| Afiliator · Dashboard (kartu) | 80 | 80 | 0 |
| Afiliator · Dashboard (per tautan) | 320 | 320 | 0 |
| Admin · Afiliator (daftar, sepanjang waktu) | 35 | 35 | 0 |
| Admin · Afiliator (kartu) | 1 | 1 | 0 |
| Afiliator · Link & Kampanye (sepanjang waktu) | 39 | 39 | 0 |
| Admin · Dashboard (bulan ini) | 5 | 5 | 0 |
| **Jumlah** | **908** | **908** | **0** |

**Rincian: Admin · Performa Afiliasi, 30 hari, per afiliator** (nilai yang tampil di halaman; semua sama dengan hasil SQL):

| Afiliator | Klik | Pembelian | Conversion | Omzet | Komisi aktif | Komisi batal |
|---|---:|---:|---:|---:|---:|---:|
| Gibran | 169 | 4 | 2,37% | Rp453.000 | Rp194.550 | Rp180.000 |
| Fadhil | 30 | 1 | 3,33% | Rp99.000 | Rp49.500 | Rp0 |
| Ayu | 6 | 2 | 33,33% | Rp250.000 | Rp25.000 | Rp10.000 |
| Bima | 3 | 1 | 33,33% | Rp99.999 | Rp12.500 | Rp0 |
| Citra | 1 | 0 | 0,00% | Rp0 | Rp0 | Rp0 |
| Total | 209 | 8 | 3,83% | Rp901.999 | Rp281.550 | Rp190.000 |

**Rincian: dashboard afiliator, kartu ringkasan, 30 hari**:

| Afiliator | Klik | Pembelian | Conversion | Komisi aktif | Komisi batal |
|---|---:|---:|---:|---:|---:|
| Gibran | 169 | 4 | 2,37% | Rp194.550 | Rp180.000 |
| Fadhil | 30 | 1 | 3,33% | Rp49.500 | Rp0 |
| Ayu | 6 | 2 | 33,33% | Rp25.000 | Rp10.000 |
| Bima | 3 | 1 | 33,33% | Rp12.500 | Rp0 |

**Rincian: Dashboard admin (bulan berjalan)**:

| Kartu | Metrik | Tampil | SQL langsung |
|---|---|---:|---:|
| Penjualan Bulan Ini | omzet | Rp773.999 | Rp773.999 |
| Penjualan Bulan Ini | pesanan | 7 | 7 |
| Menunggu Verifikasi | pesanan | 0 | 0 |
| Komisi Terkredit Bulan Ini | komisi (acuan tanggal bayar order) | Rp147.000 | Rp147.000 |
| Antrean Pencairan | nominal | Rp0 | Rp0 |

### 1.4 Pemeriksaan integritas data `afiliasi_db`

Jalur data yang berbeda hanya bisa memberi angka sama bila datanya konsisten. Hasil (jumlah baris yang melanggar):

| Pemeriksaan | Hasil |
|---|---:|
| Klik dengan `occurred_at` kosong | 0 dari 209 |
| Klik yang `affiliate_id`-nya berbeda dengan pemilik tautan | 0 |
| Klik yang `product_id`-nya berbeda dengan produk tautan | 0 |
| Order `paid` tanpa `paid_at` | 0 |
| Order beratribusi tanpa `referral_link_id` | 0 |
| Order yang `affiliate_id`-nya berbeda dengan pemilik tautan | 0 |
| Order lewat tautan produk yang produknya berbeda | 0 |
| Komisi yang `affiliate_id`-nya berbeda dengan order | 0 |
| Komisi `approved` pada order yang tidak `paid` | 0 |
| Komisi dari order tanpa `paid_at` | 0 |
| Order dengan lebih dari satu komisi | 0 |

### 1.5 Ketidaksesuaian yang ditemukan

Tidak ada selisih angka (908 dari 908 cocok). Ditemukan tiga ketidaksesuaian **definisi/tampilan** yang belum menimbulkan selisih pada data sekarang, tetapi bisa membingungkan atau berbeda di kondisi tertentu. Diperbaiki di T14.

| Kode | Temuan | Dampak | Rencana |
|---|---|---|---|
| T12-1 | Kartu "Komisi Terkredit Bulan Ini" di Dashboard admin memakai `commissions.created_at`, sedangkan semua rekap lain memakai tanggal bayar order (`orders.paid_at`). Di `afiliasi_db` 1 dari 19 komisi tercatat 1 detik setelah `paid_at`; belum ada yang berbeda bulan. | Order yang dibayar 23:59:59 di akhir bulan bisa tercatat komisinya di bulan berikutnya, sehingga kartu ini berbeda dengan halaman Performa untuk bulan yang sama. | Samakan acuan ke `orders.paid_at`. |
| T12-2 | Conversion di daftar dan detail Afiliator admin ditampilkan 1 desimal ("33,3%"), sedangkan di Performa, dashboard afiliator, dan Link & Kampanye 2 desimal ("33,33%"). Rumusnya sudah sama (K6). | Angka untuk afiliator yang sama terlihat berbeda di dua halaman. | Tampilkan 2 desimal di semua halaman. |
| T12-3 | Kartu "Total Link" di Link & Kampanye berketerangan "Referral link aktif" tetapi menghitung semua tautan, termasuk yang nonaktif; daftar Afiliator admin menulis "N link produk" padahal tautan umum (tanpa produk) ikut dihitung. Saat ini semua tautan aktif sehingga angkanya sama. | Label tidak sesuai isi bila ada tautan nonaktif atau tautan umum. | Sesuaikan label dengan yang dihitung. |

## 2. Validasi akurasi komisi dan rekap dengan dataset uji (T13)

Belum dikerjakan (jadwal 11 Des 2026).
