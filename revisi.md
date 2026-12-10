# Todolist Revisi: Charge, Voucher, Kartu Stok, Penerimaan, Opname, Min Stok

Status: Tahap A, B, C, D (D1-D6) sudah dikirim (menunggu tes, D7 cocokkan angka). Tahap E (E1-E6) dikirim, menunggu tes. Tahap F (F1-F6) dikirim, menunggu tes F7. Tahap G (G1-G6) dikirim tanpa perlu mengubah config/min_stock.php; menunggu G7 (perbandingan). Tahap H (slip tutup kasir) dikirim (H1-H5, H7, H8 modal tutup kasir, H9 header outlet, H10 diganti H11 penataan dua blok), menunggu tes H6.

## Urutan pengerjaan
A (bug) → B (opname) → C (voucher + charge) → D (laporan charge) → E (voucher per kategori) → F (kartu stok) → G (min stok) → H (slip tutup kasir)

---

## A. Bug penerimaan: expired hilang saat satu barang dibatalkan
**Penyebab:** `penerimaan.blade.php` memanggil `window.location.reload()` setelah Batalkan. Expired yang sudah diketik tetapi barisnya belum disimpan (belum dicentang) ikut hilang. Qty, SKU, dan data header yang belum disimpan juga berisiko sama.

- [x] A1. Batalkan tidak me-reload halaman; hanya baris itu yang dikembalikan ke status belum diterima
- [x] A2. Cadangan: simpan isian yang belum tersimpan di browser (localStorage), dipulihkan bila halaman ter-refresh, dihapus setelah berhasil disimpan
- [x] A3. Perbaiki `(int) $stock->qty` pada proses batal (qty 1,25 kg bisa terpotong jadi 1)
- [ ] A4. Tes: isi expired 10 baris, centang 2, batalkan 1; baris lain harus tetap utuh

## B. Print template stock opname gudang
File: `StockOpnameTemplateExport.php`
- [x] B1. Stok 0: Expired diisi "-"
- [x] B2. Stok 0: Stok Sistem diisi "-" (tanpa "0" dan tanpa "0 Karton")
- [ ] B3. Konversi qty desimal: ditunda, masuk pekerjaan qty desimal

## C. Voucher dan cashback dipotong setelah charge
Sekarang: `(belanja - voucher - cashback + kresek) + charge dari sisa`
Baru: `(belanja + kresek) + charge - voucher - cashback`

Charge dihitung dari belanja (setelah promo) ditambah kresek, sebelum voucher dan cashback.

Contoh belanja 100.000, charge 2%, voucher 20.000:
- Sekarang: 80.000 + 1.600 = 81.600
- Baru: 100.000 + 2.000 - 20.000 = **82.000**

- [x] C1. `CashierSaleService.php`: charge dihitung dari total sebelum voucher dan cashback, kresek tetap kena charge
- [x] C2. `PaymentModal.jsx` (dan komponen kasir pengirim total): rumus yang sama persis
- [x] C3. Nota 58/80/faktur/A4 dan detail penjualan: urutan Belanja, Charge, Voucher/Cashback, Total Bayar
- [x] C4. Transaksi lama tidak dihitung ulang
- [ ] C5. Tes: tanpa voucher, voucher sebagian, voucher menutup seluruh belanja, cashback, kresek, non-charge

## D. Pisahkan pendapatan dan charge
Tampilan: **Total sebelum charge → Total charge → Total + charge**
Charge diambil dari `penjualans.payment_fee_amount` (sudah tersimpan, tidak perlu migration).

- [x] D1. Rincian sesi kasir (`CashierSession::breakdownFor`): tambah total charge, juga per metode bayar
- [x] D2. Modal tutup kasir dan History Kasir
- [x] D3. Slip tutup kasir
- [x] D4. Laporan Penjualan Outlet (layar, Excel, PDF)
- [x] D5. Laporan Kassa Harian
- [x] D6. Export di menu Penjualan (termasuk per kasir dan per supplier, sesuai kebutuhan)
- [ ] D7. Cocokkan angka antar laporan untuk tanggal yang sama
  Catatan D: charge hanya dihitung tanpa filter kategori/brand. Bila nota diretur sebagian, charge tetap penuh (milik nota). Total + Charge di Kassa Harian = Total + Charge di Tutup Kasir (sebelum retur).

## E. Filter per kategori dan Sell Out per Brand tanpa voucher/cashback
**Temuan:** di Penjualan Outlet, voucher/cashback dibagi proporsional ke tiap barang dan masuk ke kolom Rafaksi. Saat difilter kategori, muncul potongan pecahan yang janggal.

- [x] E1. Penjualan Outlet saat difilter: voucher tidak dipotong, tidak masuk Rafaksi, "Total Voucher" disembunyikan
- [x] E2. Kassa Harian saat difilter: sama
- [x] E3. Charge juga disembunyikan saat difilter (charge milik satu nota, bukan per barang)
- [x] E4. Sell Out per Brand: voucher dan cashback tidak dipotong, tidak ditampilkan
- [x] E5. Beri keterangan "Belum dikurangi voucher" pada laporan yang difilter
- [x] E6. Tanpa filter: voucher tetap tampil seperti biasa
  Catatan E: keterangan berbunyi "Belum dikurangi voucher/cashback dan charge" (info header Excel, PDF, Kassa Harian). Rafaksi saat difilter hanya berisi promo otomatis.

## F. Kartu stok total (tanpa SKU)
Sekarang saldo berjalan dihitung per SKU/batch, sehingga angkanya melompat-lompat.

- [x] F1. `KartuStokBuilder.php`: satu saldo berjalan per produk, urut waktu
- [x] F2. Gabungkan baris dari satu transaksi yang terpecah ke beberapa batch
- [x] F3. Hapus kolom SKU dan tabel rincian per SKU di layar, Excel, dan PDF
- [x] F4. Kartu stok toko (`OwnerKartuStokBuilder.php`): saldo total per produk per outlet, tanpa kolom Batch dan tabel rincian batch (saat "semua outlet", outlet tetap ditampilkan)
- [x] F5. Hapus kolom Harga Satuan/HPP per baris; total nilai persediaan (jumlah qty x harga beli tiap batch) ditampilkan di bawah
- [x] F6. Hapus juga Nilai Persediaan per baris, karena tidak bisa dihitung tanpa harga per batch
- [ ] F7. Cek total saldo = stok fisik; selisih tetap ditampilkan sebagai satu angka
  Catatan F: baris digabung bila referensi transaksi sama dan di menit yang sama; penanda "SKU: ..." dibuang dari keterangan. Kartu stok toko tidak punya export Excel/PDF, jadi hanya layar yang diubah; ringkasan per outlet (stok fisik, saldo kartu, selisih) menggantikan rincian batch.

## G. Min stok = rata-rata pengiriman 3 bulan
Baru: `min stok = bulatkan ke atas (total masuk toko 3 bulan / 3)`

- [x] G1. `MinimumStockCalculator.php`: hapus faktor dan frekuensi dari rumus
- [x] G2. Hapus kolom PO/bulan dan Faktor di layar, Excel, dan PDF Minimal Stock
- [x] G3. Sesuaikan command `SelfTestMinStock` dan `CompareMinStockBasis`
- [x] G4. Sumber tetap DO + belanja langsung (POUT)
- [x] G5. Pemotong lonjakan dimatikan
- [x] G6. Penyesuaian persen manual dan syarat data 3 bulan tetap dipakai
- [ ] G7. Bandingkan hasil lama dan baru sebelum dipakai: `php artisan min-stock:compare-basis` + `--csv`
  Catatan G: rumus diatur key opsional `min_stock.formula` (default average). Untuk rollback cukup tambah `'formula' => env('MIN_STOCK_FORMULA', 'average')` di config/min_stock.php lalu set MIN_STOCK_FORMULA=factor. Pemotong lonjakan otomatis mati pada rumus average walau spike_cap di config masih 2. Basis sales (rollback lama) tetap memakai faktor. Excel Minimal Stock memang sudah tanpa kolom faktor; PDF yang lama (masih ada kolom PO/Bln dan Faktor) diganti memakai tampilan yang sama.

**Dampak:** produk di outlet dengan frekuensi kirim 1x/bulan (faktor 2,5) min stoknya turun 60%. Yang 4x/bulan (faktor 0,625) naik 60%.

---

## H. Print slip tutup kasir: charge dipisah dari pendapatan
File: `CashierSlipController.php` (method `close`), data dari `CashierSession::breakdownFor()` (sudah ada `charge` per metode bayar sejak D1).

Tambahan di slip:
- Total Charge: jumlah `payment_fee_amount` semua nota paid di sesi itu
- Total Komputer: total pendapatan SEBELUM charge, gabungan semua metode bayar (= sales_before_charge)
- Tiap metode bayar ditampilkan TANPA charge (total metode - charge metode)
- Tunai Komputer: tetap ada (expected_cash, rumus tidak berubah)

- [x] H1. Rincian per metode bayar di slip memakai nilai tanpa charge
- [x] H2. Tambah baris Total Komputer (jumlah semua metode tanpa charge)
- [x] H3. Tambah baris Total Charge
- [x] H4. Tunai Komputer tampil dua kali: sebelum BON dan sesudah BON (rumus sesudah BON = expected_cash, tidak berubah)
- [x] H5. Bagian PENJUALAN dari D3 (Sebelum charge, Charge, Total + charge) diganti susunan baru ini agar tidak dobel
- [x] H8. Modal Tutup kasir (`outlets/show.blade.php` + `cashier/_breakdown.blade.php`) disesuaikan dengan slip: baris akhir jadi "Tunai Komputer (stlh BON)"; kotak Total sebelum charge/Total charge/Total + charge diganti kotak Penjualan (tanpa charge): Tunai Komputer (sblm BON), ATM/QRIS, Total Penjualan, Total Charge. History Kasir tidak berubah.
- [x] H9. Header ringkasan halaman outlet (`outlets/show.blade.php`): "Non-tunai" memakai `non_cash_before_charge` (tanpa charge), sama dengan slip dan modal.
- [x] H10. Total Penjualan di slip dan modal = Tunai Komputer (sblm BON, sudah memuat kas masuk dan dikurangi uang kembali retur) + ATM/QRIS + Voucher (baris sendiri). Rumus: TOTAL KOMPUTER - Total Penjualan = Selisih. Total Penjualan tidak lagi sama dengan total History Kasir bila ada retur/kas masuk/voucher.
- [x] H11. Penataan ulang (pilihan user, dua blok): slip = PENJUALAN (Tunai, ATM/QRIS, Total Penjualan = Tunai + ATM/QRIS, lalu Voucher dan Charge tanpa tulisan "info" dan tidak ikut total) + CEK UANG TUNAI (Tunai Komputer, BON, Seharusnya ada, Uang fisik, SELISIH). Blok atas lama dan TOTAL KOMPUTER dihapus. Modal Tutup kasir disamakan (kotak Penjualan + baris "Seharusnya ada"). Menggantikan H10 (voucher tidak lagi ikut Total Penjualan).
- [ ] H6. Tes: sesi tanpa charge, sesi dengan charge non-tunai saja, sesi dengan charge di beberapa metode; angka Total Komputer + Total Charge = total semua metode di History Kasir

Keputusan H (dari user):
- H-K1. Nama baris metode bayar tetap seperti sekarang ("ATM/QRIS (n)"), hanya nominalnya dihitung tanpa charge.
- H-K2. ATM/QRIS di bagian atas (ikut TOTAL pencocokan) TANPA charge.
- H-K3. Tampilan tetap seperti sekarang, ditambah: Tunai Komputer sebelum BON, Tunai Komputer sesudah BON, Total Komputer (semua penjualan sebelum charge), Total Charge.
- H-K4. Tunai tidak pernah kena charge.

- H-K6. Judul "TUNAI" dihapus.
- H-K7. Baris "TOTAL" diganti "TOTAL KOMPUTER" (nama bentrok dengan Total Komputer di bagian PENJUALAN, lihat H-K8).
- H-K9. Semua angka di slip bersih tanpa charge; charge hanya muncul di satu baris "Total Charge".

Rancangan slip (contoh angka slip 22/11/2026 kassa1):
```
BON                            12.000.000
ATM/QRIS (20)                   3.415.429   <- tanpa charge
Voucher 1 lbr                       2.000
Uang fisik                 Rp   1.910.000
---------------------------------------
PENJUALAN
Tunai Komputer (sblm BON)      14.020.285
ATM/QRIS                        3.415.429
Total Komputer             Rp  17.486.014   <- tunggu H-K5
Total Charge                       12.636   <- satu-satunya angka charge
---------------------------------------
TOTAL KOMPUTER             Rp  17.327.429   <- BON + ATM/QRIS + Voucher + Uang fisik (tunggu H-K8)
Tunai Komputer (stlh BON)  Rp   2.020.285
---------------------------------------
Selisih                          -110.285   <- Uang fisik - Tunai Komputer, sudah tanpa charge
```

Pengecekan selisih: Selisih = Uang fisik - Tunai Komputer (expected_cash). Tunai Komputer hanya berisi penjualan tunai + kas masuk - BON - uang kembali retur. Tunai tidak pernah kena charge, jadi selisih sudah bersih. Pengaman tambahan saat dikerjakan:
- [x] H7. cashSales() dijumlah dari (grand_total - payment_fee_amount) agar tetap bersih walau suatu saat ada metode "tunai" yang diberi charge (untuk data sekarang hasilnya sama persis)

Masih perlu jawaban:
- [x] H-K5 (diputuskan user: Total Penjualan sudah dikurangi retur, voucher satu baris sendiri, selisih TOTAL KOMPUTER vs Total Penjualan hanya dari uang fisik; lihat H10). Total Komputer di PENJUALAN: A = total penjualan tanpa charge (17.486.014, sama dengan History Kasir) atau B = Tunai sblm BON + ATM/QRIS (17.435.714, pas bila dijumlah di slip). Selisih 50.300 = uang kembali retur / kas masuk.
- [x] H-K8 (selesai lewat H11: tidak ada lagi dua baris Total Komputer). Dua baris bernama Total Komputer (di PENJUALAN dan pengganti TOTAL). Baris PENJUALAN diganti nama apa? Usulan: "Total Penjualan".

Catatan H (dikerjakan): `CashierSlipController::close` ATM/QRIS dijumlah dari `before_charge`; bagian PENJUALAN diganti: Tunai Komputer (sblm BON = expected_cash + BON), ATM/QRIS, Total Penjualan (= sales_before_charge, opsi A), Total Charge (hanya tampil bila > 0). Judul TUNAI dihapus, TOTAL jadi TOTAL KOMPUTER, Tunai Komputer (stlh BON) = expected_cash. H7: `CashierSession::summary()` cashSales dikurangi payment_fee_amount (hasil sama untuk data sekarang). Bila memilih opsi B di H-K5 atau nama lain di H-K8, cukup ubah satu baris di $salesRows.

## Keputusan
1. Cashback sama dengan voucher: dipotong setelah charge.
2. Kresek tetap kena charge.
3. Filter kategori menampilkan nilai sebelum voucher, diberi keterangan.
4. Sell Out per Brand juga tanpa voucher.
5. Kartu stok toko ikut diubah.
6. Kolom harga per baris dihapus, total nilai persediaan di bawah.
7. Pengiriman ke toko = DO + POUT.
8. Penyesuaian manual dan syarat 3 bulan tetap; pemotong lonjakan dimatikan.
9. Stock opname: template Excel dulu (PDF tidak diubah).

## Catatan
Tahap G tidak memerlukan perubahan `config/min_stock.php` (key `formula` opsional).