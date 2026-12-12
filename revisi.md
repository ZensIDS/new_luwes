# Todolist: Kresek (Kantong Plastik) Masuk Laporan Penjualan

## Latar belakang

Keluhan kasir (Dwi, bagian laporan kasir): kantong plastik di struk tidak muncul pada rekap penjualan per nomor INV (contoh: INV-O2-K17-...), sehingga ada selisih antara nota fisik (struk) dan tarikan sistem.

Permintaan:
1. Kresek masuk penjualan, dan item serta nominalnya per INV sama dengan struk.
2. Kresek punya "kategori/departemen" sendiri, supaya tarikan per departemen tetap bisa (termasuk khusus kresek).
3. Jika sebuah INV dipanggil, item dan nominal di sistem sama dengan yang tercetak di struk.

## Keputusan

- Kresek TIDAK dijadikan kategori baru di master (`categories`). Data kresek sudah terpisah di `penjualan_kreseks` (snapshot nama, harga, qty, subtotal) dan `penjualans.kresek_total`, jadi dimanfaatkan apa adanya.
- "Kantong Plastik" menjadi kategori VIRTUAL, hanya ada di laporan dan filter (tanpa migrasi, tanpa perubahan kasir).
- Nama opsi di filter: **Kantong Plastik**.
- Kresek tidak ikut voucher, promo, rafaksi (sesuai `CashierSaleService`), supaya angkanya sama dengan struk.
- Kresek disembunyikan pada Sell Out per Brand dan filter brand (bukan barang brand), konsisten dengan `penjualan/_detail.blade.php`.
- Nota lama otomatis terkoreksi di laporan karena datanya sudah ada di `penjualan_kreseks`.

## Temuan analisis (acuan kode)

- `OutletLaporanService::sales()` hanya membaca `$sale->items`; `kreseks` tidak pernah dibaca, jadi total per INV kurang sebesar kresek.
- `saleRow()` membutuhkan `Product`; kresek bukan produk, sehingga perlu baris khusus.
- Filter kategori: `categoryIdsFromRequest()` hanya menerima ID integer > 0, jadi opsi virtual TIDAK bisa lewat `category_ids[]`; perlu parameter terpisah.
- Query filter kategori memakai `whereHas('items.product', ...)`; nota yang hanya berisi kresek akan terbuang.
- `categorySalesBySession()` (dipakai `KassaHarianExport`) juga hanya membaca barang.
- `ReportMeta::categoryLabel()` dan view export (`exports/outlet/penjualan`, `exports/pdf/outlet/penjualan`) menampilkan label kategori dari ID saja.
- Export lama (`laporan-penjualan`, `-kasir`, `-supplier`) sudah punya kolom Kresek; hanya perlu dicek konsistensinya.

---

## Tahap A: Fondasi (konstanta + helper)

- [x] A1. Tambah konstanta bersama, mis. `OutletLaporanService::KRESEK_KEY = 'kresek'` dan label `Kantong Plastik`.
- [x] A2. Tambah helper `includeKresekFromRequest(Request): bool` untuk membaca parameter baru `include_kresek=1`.
- [x] A3. Tambah helper `kresekRows(Penjualan $sale): array` yang mengubah `$sale->kreseks` menjadi baris laporan (barcode `-`, produk = nama kresek, qty, unit_price, rafaksi 0, subtotal).
- [x] A4. Tentukan aturan filter dalam satu tempat:
  - Tanpa filter kategori: kresek ikut.
  - Hanya kategori barang dipilih: kresek tidak ikut.
  - "Kantong Plastik" dipilih bersama kategori barang: dua-duanya ikut.
  - "Kantong Plastik" dipilih sendirian: hanya kresek.
  - Filter brand aktif: kresek tidak ikut.

## Tahap B: Rekap penjualan per INV (`sales()`)

- [x] B1. Eager load `kreseks` pada query `sales()`.
- [x] B2. Ubah kondisi query kategori: `whereHas('items.product', ...)` dipadukan `orWhereHas('kreseks')` bila opsi Kantong Plastik dipilih, supaya nota yang hanya berisi kresek tidak terbuang.
- [x] B3. Di loop per nota, tambahkan baris kresek (sesuai aturan A4) dan tambahkan subtotalnya ke `$saleTotal`.
- [x] B4. Pastikan pengecekan "semua barang diretur, nota tidak dihitung" (`$rows->count() === $rowsBefore`) tidak salah memperlakukan nota yang berisi kresek.
- [x] B5. Pastikan `payment_fee_amount` (charge) dan total transaksi per metode bayar tetap sinkron setelah kresek masuk, dan tidak ada hitungan ganda.
- [x] B6. Cek apakah cashback/voucher nota memengaruhi `total` per INV; selisih dengan `grand_total` struk harus 0 (verifikasi di Tahap F).
- [x] B7. Pastikan `type` baris kresek jelas (mis. "Penjualan") dan baris retur tidak mencoba mencocokkan kresek.

## Tahap C: Filter kategori di UI laporan

- [x] C1. Tambah opsi "Kantong Plastik" di dropdown kategori (`laporan/partials/_modal.blade.php`), dengan nilai khusus yang dikirim sebagai `include_kresek=1`, bukan sebagai `category_ids[]`.
- [x] C2. Sesuaikan `_script.blade.php` (`collectParams`, `categoryMissing`, "Pilih semua", penghitung "n dipilih") agar opsi ini dihitung sebagai pilihan sah.
- [x] C3. Pastikan modal tetap valid bila hanya "Kantong Plastik" yang dipilih.

## Tahap D: Kassa Harian

- [x] D1. `categorySalesBySession()`: bila filter Kantong Plastik aktif, tambahkan `kresek_total` per nota ke total sesi dan metode bayar yang benar.
- [x] D2. Pada nota yang hanya berisi kresek, pastikan tetap terhitung saat filter kategori aktif.
- [x] D3. Kassa Harian tanpa filter: verifikasi total uang tetap benar (memakai `grand_total` yang sudah memuat kresek) dan tidak berubah.
- [x] D4. Perbarui kalimat keterangan "Belum dikurangi voucher/cashback dan charge" bila perlu.

## Tahap E: Export Excel/PDF dan label

- [x] E1. `ReportMeta::categoryLabel()`: tampilkan "Kantong Plastik" pada info filter bila dipilih (digabung dengan nama kategori lain).
- [x] E2. `exports/outlet/penjualan.blade.php` dan `exports/pdf/outlet/penjualan.blade.php`: judul/periode ikut menampilkan "Kantong Plastik".
- [x] E3. `OutletPenjualanSheet`, `OutletPenjualanRekapSheet`: pastikan baris kresek tampil, total rekap dan total per metode bayar ikut benar.
- [x] E4. Sell Out per Brand (Harian/Invoice/Produk): pastikan kresek TIDAK muncul.
- [x] E5. Cek tiga export lama (`laporan-penjualan`, `-kasir`, `-supplier`): kolom Kresek sudah konsisten dengan rekap baru.

## Tahap F: Verifikasi dengan data nyata

- [ ] F1. Ambil acak 5 INV dari outlet O2/K17 yang ada kreseknya, bandingkan: item dan nominal di struk (`print.blade.php`), halaman detail `/penjualan`, dan rekap Laporan Toko. Ketiganya harus sama.
- [ ] F2. Tarik laporan per tanggal tanpa filter: total sama dengan Kassa Harian.
- [ ] F3. Tarik laporan filter "Kantong Plastik" saja: hasilnya hanya kresek, jumlahnya sama dengan jumlah `penjualan_kreseks` pada periode itu.
- [ ] F4. Tarik laporan filter satu kategori barang: kresek tidak ikut, angka tidak berubah dari sebelumnya.
- [ ] F5. Uji nota dibatalkan (kresek soft-delete) dan nota dengan retur: kresek tidak terhitung dua kali atau tertinggal.
- [ ] F6. Uji nota yang memakai voucher/cashback dan charge: total INV tetap cocok dengan struk.
- [ ] F7. Konfirmasi hasil ke Dwi (bagian laporan kasir) memakai INV contoh yang sama dengan keluhannya.

---

## Tambahan: total Kantong Plastik di laporan

- [x] G1. Rekap Penjualan Outlet (Excel baru, view Excel lama, PDF): baris "Total Kantong Plastik (sudah termasuk di total)" dari `summary['total_kresek']` di `sales()`.
- [x] G2. Kassa Harian: kolom "Kantong Plastik" per sesi (setelah Total + Charge), total di baris TOTAL, plus keterangan di info laporan. Nilainya sudah termasuk di Penjualan Tunai/Non Tunai (bukan tambahan); diisi "-" bila difilter kategori barang tanpa Kantong Plastik.
- [ ] G3. Uji: kolom Kantong Plastik Kassa Harian = jumlah kresek sesi itu; Rekap Penjualan Outlet = jumlah baris kresek pada detail.

---

## Catatan pengerjaan

- Dikerjakan bertahap: A dulu, lalu B, dan seterusnya. Setiap tahap selesai, centang dan laporkan sebelum lanjut.
- Tidak ada migrasi database pada todolist ini.
- Risiko utama: kategori virtual harus ditambal di tiap tempat yang memakai `category_ids`; daftar tempatnya ada di bagian Temuan analisis. Laporan baru di masa depan wajib memakai helper A1 sampai A3.