# Usulan Metrik & Tata Letak Dashboard (T8)

Draf bahan diskusi tim, 4 Des 2026. Acuan pengerjaan T9 (rekap), T10 (dashboard admin), T11 (dashboard afiliator), dan T12–T13 (validasi). Sumber kebutuhan: PRD 6.5b, 6.6, 6.7, 6.8, dan 7 (performa).

Status: **draf, menunggu kesepakatan tim** pada bagian 6.

---

## 1. Kondisi sekarang

| Halaman | Yang sudah ada | Yang belum ada (dibanding PRD) |
|---|---|---|
| Dashboard admin (`/admin`) | Penjualan bulan ini, antrean verifikasi, komisi bulan ini, antrean pencairan, produk terlaris | Klik, pembelian beratribusi, conversion rate, filter tanggal |
| Laporan Penjualan admin (`/admin/reports`) | Filter rentang tanggal, omzet, komisi, tabel per produk & per afiliator, ekspor CSV | Klik dan conversion rate; agregasi masih dihitung di PHP, bukan di database (PRD 7) |
| Detail afiliator admin | Klik, terjual, konversi per tautan | Filter tanggal; konversi dihitung sendiri (sepanjang waktu) |
| Dashboard afiliator (`/affiliate`) | Total klik, penjualan berhasil, saldo siap cair, total komisi, riwayat penjualan | Conversion rate, filter tanggal, rincian per tautan |
| Link & Kampanye afiliator | Klik, penjualan, conversion rate per tautan | Filter tanggal; konversi dihitung sendiri (sepanjang waktu) |

Temuan: conversion rate dihitung di **3 tempat** dengan kueri masing-masing. Usulan: satu sumber hitungan (bagian 5) dipakai oleh semua halaman.

## 2. Kamus metrik (definisi resmi)

| Metrik | Definisi | Kolom tanggal untuk filter |
|---|---|---|
| **Klik** | Jumlah baris `referral_clicks` (sudah bebas duplikat 10 menit) | `occurred_at` |
| **Pembelian** | Jumlah order `paid` yang beratribusi (`affiliate_id` terisi) | `paid_at` |
| **Conversion rate** | `pembelian / klik × 100`, dibulatkan 2 desimal; **klik 0 → 0** | – |
| **Omzet beratribusi** | Jumlah `amount` order pembelian di atas | `paid_at` |
| **Komisi aktif** | Jumlah `commissions.amount` berstatus `approved` dari order pembelian di atas | `paid_at` order |
| **Komisi batal** | Jumlah komisi berstatus `cancelled` (order dibatalkan setelah dibayar), ditampilkan terpisah | `paid_at` order |
| **Saldo siap cair** (afiliator) | Komisi aktif − pencairan yang tidak ditolak, **sepanjang waktu** (tidak ikut filter) | – |

Aturan:
- Order yang dibatalkan **tidak** dihitung sebagai pembelian (statusnya sekarang `cancelled`).
- Batas rentang dihitung di aplikasi dalam WIB: tanggal awal 00:00:00 s.d. tanggal akhir 23:59:59 (temuan T6-7: jangan pakai `NOW()` database).
- Uang selalu integer rupiah; conversion rate satu-satunya angka desimal.
- Karena klik dan pembelian difilter dengan tanggalnya masing-masing, conversion dalam satu rentang **bisa melebihi 100%** (klik terjadi sebelum rentang, pembelian di dalam rentang). Lihat keputusan K3.

## 3. Usulan dashboard admin (T10)

**Filter** di atas: preset 7 / 30 / 90 hari + rentang khusus (pola sama dengan Laporan Penjualan). Default 30 hari.

**Kartu ringkasan (4):** Total Klik · Total Pembelian · Conversion Rate · Komisi Aktif. Tiap kartu menampilkan pembanding periode sebelumnya (pola sudah ada di Laporan Penjualan).

**Tabel per afiliator:** Afiliator · Klik · Pembelian · Conversion · Omzet · Komisi Aktif · Komisi Batal. Urut default: Komisi Aktif terbesar. Afiliator nonaktif tetap tampil dengan label.

**Tabel per produk/tautan:** lihat keputusan K2. Kolom: Produk · Klik · Pembelian · Conversion · Omzet · Komisi Aktif.

**Ponsel:** kartu menjadi carousel (komponen `x-stat-grid` yang sudah ada), tabel bisa digeser ke samping (`.data-table` di dalam `overflow-x-auto`).

Contoh isi dengan data `FlowSampleSeeder` (angka sudah dihitung manual):

| Afiliator | Klik | Pembelian | Conversion | Omzet | Komisi Aktif | Komisi Batal |
|---|---:|---:|---:|---:|---:|---:|
| Ayu | 6 | 2 | 33,33% | Rp250.000 | Rp25.000 | Rp10.000 |
| Bima | 3 | 1 | 33,33% | Rp99.999 | Rp12.500 | Rp0 |
| Citra (nonaktif) | 1 | 0 | 0,00% | Rp0 | Rp0 | Rp0 |
| **Total** | **10** | **3** | **30,00%** | **Rp349.999** | **Rp37.500** | **Rp10.000** |

Order organik (INV-FLOW-0006, Rp100.000) tidak masuk tabel ini karena tidak beratribusi.

## 4. Usulan dashboard afiliator (T11)

**Filter:** preset 7 / 30 / 90 hari + rentang khusus, default 30 hari.

**Kartu (4):** Klik · Pembelian · Conversion Rate · Komisi Aktif (ikut filter). **Saldo siap cair tetap tampil** dan diberi keterangan "sepanjang waktu".

**Tabel per tautan:** Kode · Produk (atau "Tautan umum") · Klik · Pembelian · Conversion · Komisi Aktif. Tombol salin tautan tetap ada.

**Keamanan (wajib diuji di T11):** semua angka diambil dari afiliator yang login (sesi), bukan dari parameter URL/ID. Test eksplisit: afiliator A mencoba membuka data afiliator B ditolak / tidak bocor.

Contoh isi untuk Ayu:

| Tautan | Produk | Klik | Pembelian | Conversion | Komisi Aktif |
|---|---|---:|---:|---:|---:|
| FLOWAYU1 | Flow Ebook Strategi Konten | 4 | 1 | 25,00% | Rp10.000 |
| FLOWAYU0 | Tautan umum (semua produk) | 2 | 1 | 50,00% | Rp15.000 |
| **Total** | | **6** | **2** | **33,33%** | **Rp25.000** |

(INV-FLOW-0002 via FLOWAYU1 dibayar lalu dibatalkan: tidak dihitung sebagai pembelian, komisinya Rp10.000 tampil sebagai komisi batal.)

## 5. Usulan teknis untuk T9

- Satu service rekap, misalnya `App\Services\Report\AffiliatePerformance`, dengan metode `byAffiliate($start, $end)`, `byLink($start, $end, ?User $affiliate)`, dan `totals(...)`. Dipakai dashboard admin, dashboard afiliator, Link & Kampanye, dan detail afiliator agar conversion rate dihitung di **satu** tempat.
- Agregasi di database: `COUNT`/`SUM` dengan `GROUP BY affiliate_id` (atau `referral_link_id`) pada `referral_clicks`, `orders`, `commissions`; conversion dihitung dari hasil agregat.
- Atribusi dihitung dari `orders.affiliate_id` (sudah konsisten sejak T3/T7), bukan relasi lewat tautan.
- Index yang dipakai sudah ada sejak T1: `referral_clicks.occurred_at`, `referral_clicks.referral_link_id`, `orders.affiliate_id`, `orders.status`, `commissions.affiliate_id`. Perlu ditambah index `orders.paid_at` (usulan, diputuskan di T9).
- Test T9 memakai angka konkret dari `FlowSampleSeeder` (tabel di bagian 3–4) dan kasus klik 0.

## 6. Keputusan yang perlu disepakati tim

| Kode | Pertanyaan | Pilihan | Usulan |
|---|---|---|---|
| K1 | Di mana dashboard admin PRD 6.6 ditempatkan? | (a) Menu baru "Performa Afiliasi" · (b) Diperluas di Laporan Penjualan · (c) Di halaman Dashboard utama | **(a)** halaman baru, dengan ringkasan singkat + tautan di Dashboard utama. Laporan Penjualan tetap fokus omzet & ekspor |
| K2 | "Per produk" dihitung dari apa, mengingat tautan umum tidak punya produk? | (a) Per produk **tautan** (klik & pembelian dari tautan yang sama; baris "Tautan umum" tersendiri) · (b) Per produk **order** (pembelian lewat tautan umum masuk ke produk yang dibeli, tetapi kliknya tidak punya produk) | **(a)**: klik dan pembelian berasal dari tautan yang sama sehingga conversion konsisten. Contoh pilihan (b): produk "Flow Kelas Iklan Digital" punya 1 klik (Citra) dan 1 pembelian (Laras lewat tautan umum Ayu) → 100%, padahal pembelian itu bukan dari klik tersebut |
| K3 | Conversion > 100% dalam satu rentang | (a) Tampilkan apa adanya + keterangan · (b) Batasi 100% · (c) Hitung pembelian berdasarkan tanggal klik asal | **(a)**: angka jujur dan bisa dicek ulang di T12; (c) lebih akurat tetapi butuh `click_event_id` di semua order (order lama/manual bisa kosong) |
| K4 | Rentang default | 7 / 30 / 90 hari / bulan berjalan | **30 hari**, sama dengan Laporan Penjualan |
| K5 | Tampilkan pengunjung unik (`visitor_id` berbeda)? | Ya / Tidak | **Tidak dulu** (tidak diminta PRD); bisa ditambah di T14 bila sempat |
| K6 | Halaman lama yang menghitung conversion sendiri | Biarkan · Pakai service baru | **Pakai service baru** agar angka sama di semua halaman (penting untuk T12) |
| K7 | Komisi batal ditampilkan? | Ya / Tidak | **Ya**, kolom terpisah, agar pembatalan terlihat dan bisa diaudit |

## 7. Kaitan dengan validasi (T12–T13)

- T12: setiap angka kartu dan tabel dibandingkan dengan kueri SQL langsung (definisi di bagian 2 menjadi acuan kuerinya).
- T13: dataset uji = `FlowSampleSeeder` + kasus tambahan (klik 0, rentang tanggal, order dibatalkan); jawaban dihitung manual di `docs/VALIDASI.md`.
- Pemeriksa konsistensi data (`tests/Concerns/ChecksAffiliateDataIntegrity.php`) dipakai lagi untuk memastikan data dasar bersih sebelum angka dibandingkan.
