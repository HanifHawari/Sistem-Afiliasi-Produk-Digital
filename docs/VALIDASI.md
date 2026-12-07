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

Tidak ada selisih angka (908 dari 908 cocok). Ditemukan tiga ketidaksesuaian **definisi/tampilan** yang belum menimbulkan selisih pada data sekarang, tetapi bisa membingungkan atau berbeda di kondisi tertentu. Ketiganya **sudah diperbaiki di T14** (status di kolom terakhir; test regresi `tests/Feature/DashboardFindingsRegressionTest.php`, terbukti gagal 3/3 sebelum perbaikan dan lulus 3/3 sesudahnya).

| Kode | Temuan | Dampak | Rencana | Status (T14) |
|---|---|---|---|---|
| T12-1 | Kartu "Komisi Terkredit Bulan Ini" di Dashboard admin memakai `commissions.created_at`, sedangkan semua rekap lain memakai tanggal bayar order (`orders.paid_at`). Di `afiliasi_db` 1 dari 19 komisi tercatat 1 detik setelah `paid_at`; belum ada yang berbeda bulan. | Order yang dibayar 23:59:59 di akhir bulan bisa tercatat komisinya di bulan berikutnya, sehingga kartu ini berbeda dengan halaman Performa untuk bulan yang sama. | Samakan acuan ke `orders.paid_at`. | Diperbaiki: kartu di Dashboard dan Pembayaran Masuk memakai `AffiliatePerformance::activeCommission(ReportPeriod::monthToDate())`, angkanya sama dengan Komisi Aktif di Performa Afiliasi untuk tanggal 1 s.d. hari ini |
| T12-2 | Conversion di daftar dan detail Afiliator admin ditampilkan 1 desimal ("33,3%"), sedangkan di Performa, dashboard afiliator, dan Link & Kampanye 2 desimal ("33,33%"). Rumusnya sudah sama (K6). | Angka untuk afiliator yang sama terlihat berbeda di dua halaman. | Tampilkan 2 desimal di semua halaman. | Diperbaiki: daftar dan detail Afiliator (termasuk tabel tautan) 2 desimal |
| T12-3 | Kartu "Total Link" di Link & Kampanye berketerangan "Referral link aktif" tetapi menghitung semua tautan, termasuk yang nonaktif; daftar Afiliator admin menulis "N link produk" padahal tautan umum (tanpa produk) ikut dihitung. Saat ini semua tautan aktif sehingga angkanya sama. | Label tidak sesuai isi bila ada tautan nonaktif atau tautan umum. | Sesuaikan label dengan yang dihitung. | Diperbaiki: "Semua link Anda, termasuk tautan umum", "N link referral", "N link referral dibuat" |

## 2. Validasi akurasi komisi dan rekap dengan dataset uji (T13)

### 2.1 Tujuan dan aturan yang diuji

Dataset kecil dengan tanggal tetap disusun lebih dulu, jawabannya dihitung **manual** (di luar kode sistem), lalu keluaran sistem dibandingkan dengan jawaban itu. Aturan yang sengaja dimasukkan ke dataset:

| Aturan | Contoh di dataset |
|---|---|
| Pembulatan komisi ke rupiah terdekat | O3 14.999,9 → 15.000 (naik); O4 1.500,15 → 1.500 (turun); O5 12.499,875 → 12.500; O6 1.500,5 → 1.501 (tepat setengah, naik) |
| Rate default bila produk tidak menetapkan rate | P3 tanpa rate → 10% (O3) |
| Pembatalan setelah dibayar | O2 dibayar 3 Des lalu dibatalkan 5 Des → bukan pembelian, komisinya masuk kolom batal |
| Order yang tidak dihitung | O7 ditolak, O10 belum dibayar, O9 tanpa afiliator (organik) |
| Klik 0 | Dewi 1–11 Des (0 klik, 1 pembelian) dan Bela 1 Des → conversion 0,00% tanpa error; Candra November (0 klik, 0 pembelian) |
| Conversion lebih dari 100% (K3) | Bela 1–11 Des: 2 pembelian dari 1 klik → 200,00% |
| Rentang tanggal dan batasnya | Klik 30 Nov 23:59:59 (K7) dan 1 Nov 00:00:00 (K14); pembayaran 1 Des 00:00:00 (O6) dan 10 Des 23:59:59 (O5); periode 1 hari (R4) dan periode tanpa data (R5) |
| Anti-duplikat klik 10 menit | K2 (5 menit setelah K1, pengunjung sama) tidak dihitung; K15 (20 menit setelah K10) dihitung |
| Tautan umum dan tautan produk (K2) | VALAND0 dipakai untuk P3 dan P5; P3 tidak punya tautan sendiri sehingga tidak punya baris per produk |

### 2.2 Dataset uji

File: `database/seeders/data/validation-dataset.json` (dibangun oleh `ValidationDatasetSeeder` lewat service aplikasi yang sebenarnya: `ReferralTracker`, `OrderStatusService`, `CommissionService`, dengan waktu sistem diatur ke waktu tiap peristiwa). Jawaban manual: `tests/Fixtures/validation-expected.json`. Test: `tests/Feature/ValidationDatasetTest.php` memakai kedua file yang sama. "Hari ini" = 11 Des 2026 12:00 WIB, rate default 10%.

**Produk** (rate kosong = rate default 10%):

| Kode | Produk | Harga | Rate komisi |
|---|---|---:|---:|
| P1 | Validasi Ebook A | Rp100.000 | 10% |
| P2 | Validasi Template B | Rp99.999 | 12,5% |
| P3 | Validasi Kelas C | Rp149.999 | kosong (default 10%) |
| P4 | Validasi Preset D | Rp15.005 | 10% |
| P5 | Validasi Audio E | Rp10.001 | 15% |

**Afiliator dan tautan**:

| Tautan | Afiliator | Produk tautan |
|---|---|---|
| VALAND1 | Andi Validasi | P1 (Validasi Ebook A) |
| VALAND0 | Andi Validasi | Tautan umum (semua produk) |
| VALBEL2 | Bela Validasi | P2 (Validasi Template B) |
| VALBEL4 | Bela Validasi | P4 (Validasi Preset D) |
| VALCAN5 | Candra Validasi | P5 (Validasi Audio E) |
| VALDEW1 | Dewi Validasi | P1 (Validasi Ebook A) |

**Kronologi peristiwa** (43 peristiwa, WIB). Pengunjung ditulis sebagai nomor; klik dengan nomor pengunjung sama dalam 10 menit tidak dihitung ulang (aturan anti-duplikat):

| Waktu | Peristiwa | Keterangan |
|---|---|---|
| 2026-11-01 00:00:00 | Klik K14 pada VALAND1 (pengunjung 13) |  |
| 2026-11-01 00:30:00 | Checkout O10: Eka Validasi beli P1 lewat klik K14 |  |
| 2026-11-15 09:00:00 | Klik K1 pada VALAND1 (pengunjung 01) |  |
| 2026-11-15 09:05:00 | Klik K2 pada VALAND1 (pengunjung 01) | kunjungan ulang < 10 menit: tidak dihitung |
| 2026-11-19 20:00:00 | Klik K5 pada VALAND0 (pengunjung 04) |  |
| 2026-11-19 20:10:00 | Checkout O3: Gita Validasi beli P3 lewat klik K5 |  |
| 2026-11-19 20:20:00 | O3 kirim bukti bayar |  |
| 2026-11-20 08:00:00 | O3 disetujui admin (paid) |  |
| 2026-11-28 16:00:00 | Klik K13 pada VALDEW1 (pengunjung 12) |  |
| 2026-11-30 22:00:00 | Klik K9 pada VALBEL4 (pengunjung 08) |  |
| 2026-11-30 22:10:00 | Checkout O6: Gita Validasi beli P4 lewat klik K9 |  |
| 2026-11-30 22:20:00 | O6 kirim bukti bayar |  |
| 2026-11-30 23:59:59 | Klik K7 pada VALBEL2 (pengunjung 06) |  |
| 2026-12-01 00:00:00 | O6 disetujui admin (paid) |  |
| 2026-12-01 00:05:00 | Checkout O7: Eka Validasi beli P2 lewat klik K7 |  |
| 2026-12-01 00:10:00 | O7 kirim bukti bayar |  |
| 2026-12-01 09:00:00 | O7 ditolak admin | Nominal transfer tidak sesuai. |
| 2026-12-01 09:30:00 | Klik K3 pada VALAND1 (pengunjung 02) |  |
| 2026-12-01 09:40:00 | Checkout O1: Eka Validasi beli P1 lewat klik K3 |  |
| 2026-12-01 09:50:00 | O1 kirim bukti bayar |  |
| 2026-12-01 10:00:00 | O1 disetujui admin (paid) |  |
| 2026-12-02 09:00:00 | Checkout O8: Fajar Validasi beli P1 lewat klik K13 |  |
| 2026-12-02 09:30:00 | O8 kirim bukti bayar |  |
| 2026-12-02 10:00:00 | O8 disetujui admin (paid) |  |
| 2026-12-02 11:00:00 | Klik K10 pada VALCAN5 (pengunjung 09) |  |
| 2026-12-02 11:20:00 | Klik K15 pada VALCAN5 (pengunjung 09) | pengunjung sama, 20 menit kemudian: dihitung |
| 2026-12-03 08:00:00 | Klik K4 pada VALAND1 (pengunjung 03) |  |
| 2026-12-03 08:10:00 | Checkout O2: Fajar Validasi beli P1 lewat klik K4 |  |
| 2026-12-03 08:20:00 | O2 kirim bukti bayar |  |
| 2026-12-03 09:00:00 | O2 disetujui admin (paid) |  |
| 2026-12-04 10:00:00 | Klik K6 pada VALAND0 (pengunjung 05) |  |
| 2026-12-04 10:05:00 | Checkout O4: Eka Validasi beli P5 lewat klik K6 |  |
| 2026-12-04 10:30:00 | O4 disetujui admin (paid) |  |
| 2026-12-05 11:00:00 | Klik K11 pada VALCAN5 (pengunjung 10) |  |
| 2026-12-05 15:00:00 | O2 dibatalkan admin | Customer meminta pengembalian dana. |
| 2026-12-06 10:00:00 | Checkout O9: Gita Validasi beli P1 tanpa tautan (organik) |  |
| 2026-12-06 10:30:00 | O9 kirim bukti bayar |  |
| 2026-12-06 11:00:00 | O9 disetujui admin (paid) |  |
| 2026-12-08 11:00:00 | Klik K12 pada VALCAN5 (pengunjung 11) |  |
| 2026-12-09 14:00:00 | Klik K8 pada VALBEL2 (pengunjung 07) |  |
| 2026-12-09 14:10:00 | Checkout O5: Fajar Validasi beli P2 lewat klik K8 |  |
| 2026-12-09 14:20:00 | O5 kirim bukti bayar |  |
| 2026-12-10 23:59:59 | O5 disetujui admin (paid) |  |

### 2.3 Hitungan manual komisi per order

Rumus: komisi = nominal order x rate, dibulatkan ke rupiah terdekat (0,5 ke atas). Komisi hanya untuk order yang disetujui (paid) dan beratribusi; bila order dibatalkan setelah paid, komisinya berstatus batal.

| Order | Tautan | Status akhir | Hitungan manual | Komisi manual | Komisi sistem | Selisih |
|---|---|---|---|---:|---:|---:|
| O1 | VALAND1 | paid | 100.000 x 10% = 10.000 | Rp10.000 | Rp10.000 | 0 |
| O2 | VALAND1 | cancelled | 100.000 x 10% = 10.000, lalu batal | Rp10.000 (batal) | Rp10.000 (batal) | 0 |
| O3 | VALAND0 | paid | 149.999 x 10% (default) = 14.999,9 -> 15.000 | Rp15.000 | Rp15.000 | 0 |
| O4 | VALAND0 | paid | 10.001 x 15% = 1.500,15 -> 1.500 | Rp1.500 | Rp1.500 | 0 |
| O5 | VALBEL2 | paid | 99.999 x 12,5% = 12.499,875 -> 12.500 | Rp12.500 | Rp12.500 | 0 |
| O6 | VALBEL4 | paid | 15.005 x 10% = 1.500,5 -> 1.501 | Rp1.501 | Rp1.501 | 0 |
| O7 | VALBEL2 | rejected | ditolak: tidak ada komisi | tidak ada | tidak ada | 0 |
| O8 | VALDEW1 | paid | 100.000 x 10% = 10.000 | Rp10.000 | Rp10.000 | 0 |
| O9 | – | paid | tanpa afiliator: tidak ada komisi | tidak ada | tidak ada | 0 |
| O10 | VALAND1 | pending | belum dibayar: tidak ada komisi | tidak ada | tidak ada | 0 |

Saldo siap cair (komisi aktif sepanjang waktu, belum ada pencairan): Andi Validasi Rp26.500, Bela Validasi Rp14.001, Candra Validasi Rp0, Dewi Validasi Rp10.000. Sistem: sama (0 selisih).

### 2.4 Hitungan manual rekap per periode vs keluaran sistem

Keluaran sistem diambil dari halaman Performa Afiliasi (admin) dan dashboard tiap afiliator (lewat HTTP pada test). Isi sel: nilai manual; tanda ✔ berarti nilai sistem sama persis. Conversion = pembelian / klik x 100 dibulatkan 2 desimal; klik 0 ditulis 0,00% walau ada pembelian.

**R1 · 1-11 Des 2026 (tanggal bebas)** (2026-12-01 s.d. 2026-12-11)

| Baris | Klik | Pembelian | Conversion | Omzet | Komisi aktif | Komisi batal | Sistem |
|---|---:|---:|---:|---:|---:|---:|---|
| Total | 8 | 5 | 62,50% | Rp325.005 | Rp35.501 | Rp10.000 | ✔ sama |
| Andi Validasi | 3 | 2 | 66,67% | Rp110.001 | Rp11.500 | Rp10.000 | ✔ sama |
| Bela Validasi | 1 | 2 | 200,00% | Rp115.004 | Rp14.001 | Rp0 | ✔ sama |
| Candra Validasi | 4 | 0 | 0,00% | Rp0 | Rp0 | Rp0 | ✔ sama |
| Dewi Validasi | 0 | 1 | 0,00% | Rp100.000 | Rp10.000 | Rp0 | ✔ sama |

**R2 · 30 hari terakhir (preset, hari ini 11 Des 2026 = 12 Nov - 11 Des)** (preset 30 hari)

| Baris | Klik | Pembelian | Conversion | Omzet | Komisi aktif | Komisi batal | Sistem |
|---|---:|---:|---:|---:|---:|---:|---|
| Total | 13 | 6 | 46,15% | Rp475.004 | Rp50.501 | Rp10.000 | ✔ sama |
| Andi Validasi | 5 | 3 | 60,00% | Rp260.000 | Rp26.500 | Rp10.000 | ✔ sama |
| Bela Validasi | 3 | 2 | 66,67% | Rp115.004 | Rp14.001 | Rp0 | ✔ sama |
| Candra Validasi | 4 | 0 | 0,00% | Rp0 | Rp0 | Rp0 | ✔ sama |
| Dewi Validasi | 1 | 1 | 100,00% | Rp100.000 | Rp10.000 | Rp0 | ✔ sama |

**R3 · November 2026 (tanggal bebas)** (2026-11-01 s.d. 2026-11-30)

| Baris | Klik | Pembelian | Conversion | Omzet | Komisi aktif | Komisi batal | Sistem |
|---|---:|---:|---:|---:|---:|---:|---|
| Total | 6 | 1 | 16,67% | Rp149.999 | Rp15.000 | Rp0 | ✔ sama |
| Andi Validasi | 3 | 1 | 33,33% | Rp149.999 | Rp15.000 | Rp0 | ✔ sama |
| Bela Validasi | 2 | 0 | 0,00% | Rp0 | Rp0 | Rp0 | ✔ sama |
| Candra Validasi | 0 | 0 | 0,00% | Rp0 | Rp0 | Rp0 | ✔ sama |
| Dewi Validasi | 1 | 0 | 0,00% | Rp0 | Rp0 | Rp0 | ✔ sama |

**R4 · 1 Des 2026 saja (batas tepat 00:00:00)** (2026-12-01 s.d. 2026-12-01)

| Baris | Klik | Pembelian | Conversion | Omzet | Komisi aktif | Komisi batal | Sistem |
|---|---:|---:|---:|---:|---:|---:|---|
| Total | 1 | 2 | 200,00% | Rp115.005 | Rp11.501 | Rp0 | ✔ sama |
| Andi Validasi | 1 | 1 | 100,00% | Rp100.000 | Rp10.000 | Rp0 | ✔ sama |
| Bela Validasi | 0 | 1 | 0,00% | Rp15.005 | Rp1.501 | Rp0 | ✔ sama |
| Candra Validasi | 0 | 0 | 0,00% | Rp0 | Rp0 | Rp0 | ✔ sama |
| Dewi Validasi | 0 | 0 | 0,00% | Rp0 | Rp0 | Rp0 | ✔ sama |

**R5 · Januari 2020 (tanpa data)** (2020-01-01 s.d. 2020-01-31)

| Baris | Klik | Pembelian | Conversion | Omzet | Komisi aktif | Komisi batal | Sistem |
|---|---:|---:|---:|---:|---:|---:|---|
| Total | 0 | 0 | 0,00% | Rp0 | Rp0 | Rp0 | ✔ sama |
| Andi Validasi | 0 | 0 | 0,00% | Rp0 | Rp0 | Rp0 | ✔ sama |
| Bela Validasi | 0 | 0 | 0,00% | Rp0 | Rp0 | Rp0 | ✔ sama |
| Candra Validasi | 0 | 0 | 0,00% | Rp0 | Rp0 | Rp0 | ✔ sama |
| Dewi Validasi | 0 | 0 | 0,00% | Rp0 | Rp0 | Rp0 | ✔ sama |

### 2.5 Laporan selisih

| Bagian | Baris dibandingkan | Angka dibandingkan | Baris berselisih |
|---|---:|---:|---:|
| Komisi per order (status, tautan, nominal, rate, status komisi) | 10 | 50 | 0 |
| Admin · total per periode | 5 | 30 | 0 |
| Admin · per afiliator | 20 | 120 | 0 |
| Admin · per produk | 25 | 150 | 0 |
| Dashboard afiliator · kartu | 20 | 120 | 0 |
| Dashboard afiliator · per tautan | 30 | 180 | 0 |
| Saldo siap cair | 4 | 4 | 0 |
| **Jumlah** | **114** | **654** | **0** |

Tidak ada selisih: 654 angka dari 114 baris perbandingan sama persis antara hitungan manual dan keluaran sistem, baik di SQLite maupun MySQL 8.4.3 (laporan kedua database identik). Karena tidak ada selisih, T13 tidak memerlukan perbaikan kode; temuan definisi/tampilan dari T12 (bagian 1.5) tetap dikerjakan di T14.

Pengecekan tambahan lewat tampilan: dataset dimuat ke database MySQL terpisah (`afiliasi_validasi`), aplikasi dijalankan dengan `php artisan serve`, lalu HTML halaman Performa Afiliasi (admin) dan dashboard keempat afiliator untuk R1–R5 diambil dan angkanya dibaca ulang dari tabel serta kartu. Hasil: **448 angka di HTML sama dengan hitungan manual, 0 selisih** (termasuk format `200,00%` dan `Rp 14.001`). Database tersebut dihapus setelah pengecekan.

### 2.6 Bukti test menangkap kesalahan (uji mutasi)

| Kerusakan yang disisipkan sementara | Hasil test |
|---|---|
| Komisi dibulatkan ke bawah (tanpa pembulatan ke rupiah terdekat) | gagal (1/5 lulus), contoh O3 |
| Batas akhir rentang tanggal bebas menjadi awal hari (23:59:59 hilang) | gagal (4/5 lulus), contoh R3 |
| Anti-duplikat klik dimatikan | gagal (3/5 lulus): 15 klik, seharusnya 14 |
| Nominal order dibulatkan ke ribuan sebelum dihitung komisinya | gagal (1/5 lulus), contoh O6 |

### 2.7 Cara mengulang

```bash
# Test otomatis (ikut dalam seluruh test)
php vendor/bin/phpunit --filter ValidationDatasetTest

# Laporan perbandingan baris per baris (JSON Lines) untuk memperbarui tabel di atas
VALIDATION_REPORT=storage/logs/validasi.jsonl php vendor/bin/phpunit --filter ValidationDatasetTest

# Memuat dataset ke database MySQL terpisah agar tidak tercampur data demo
mysql -uroot -e "CREATE DATABASE afiliasi_validasi"
DB_DATABASE=afiliasi_validasi php artisan migrate
DB_DATABASE=afiliasi_validasi php artisan db:seed --class=ValidationDatasetSeeder
DB_DATABASE=afiliasi_validasi php artisan serve --port=8001
# Login admin@validasi.test / password, buka Performa Afiliasi dengan rentang 01–11 Des 2026
```
