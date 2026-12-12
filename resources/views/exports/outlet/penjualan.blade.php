<table>
    <thead>
        <tr><th colspan="12">LAPORAN PENJUALAN OUTLET@if (!empty($category_ids) || !empty($include_kresek)) - Kategori: {{ \App\Services\OutletLaporanService::categoryLabelFor($category_ids ?? [], (bool) ($include_kresek ?? false)) }}@endif</th></tr>
        <tr>
            <th>Tanggal</th><th>Invoice</th><th>Outlet</th><th>Kasir</th><th>Jenis</th>
            <th>Barcode</th><th>Produk</th><th>Qty</th><th>Harga Satuan</th>
            <th>Rafaksi</th><th>Subtotal</th><th>Payment Method</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($rows as $row)
            <tr>
                <td>{{ \Carbon\Carbon::parse($row['tanggal'])->format('d/m/Y H:i') }}</td>
                @if ($row['invoice_span'] > 0)<td rowspan="{{ $row['invoice_span'] }}">{{ $row['invoice'] }}</td>@endif
                @if ($row['outlet_span'] > 0)<td rowspan="{{ $row['outlet_span'] }}">{{ $row['outlet'] }}</td>@endif
                @if ($row['kasir_span'] > 0)<td rowspan="{{ $row['kasir_span'] }}">{{ $row['kasir'] }}</td>@endif
                @if ($row['type_span'] > 0)<td rowspan="{{ $row['type_span'] }}">{{ $row['type'] }}</td>@endif
                <td>{{ $row['barcode'] }}</td><td>{{ $row['product'] }}</td><td>{{ $row['qty'] }}</td>
                <td>{{ $row['unit_price'] }}</td><td>{{ $row['rafaksi'] }}</td>
                <td>{{ $row['subtotal'] }}</td><td>{{ $row['payment_method'] }}</td>
            </tr>
        @endforeach
    </tbody>
</table>
<table>
    <thead><tr><th colspan="2">REKAP PENJUALAN</th></tr></thead>
    <tbody>
        @if (($summary['total_charge'] ?? null) !== null)
            <tr><td>Total Sebelum Charge</td><td>{{ $summary['total_penjualan'] }}</td></tr>
            <tr><td>Total Charge</td><td>{{ $summary['total_charge'] }}</td></tr>
            <tr><td>Total + Charge</td><td>{{ $summary['total_plus_charge'] }}</td></tr>
        @else
            <tr><td>Total Penjualan</td><td>{{ $summary['total_penjualan'] }}</td></tr>
        @endif
        @foreach ($paymentMethods as $method => $amount)
            <tr><td>{{ $method }}</td><td>{{ $amount }}</td></tr>
        @endforeach
        @if (($summary['total_kresek'] ?? null) !== null)
            <tr><td>Total Kantong Plastik (sudah termasuk di total)</td><td>{{ $summary['total_kresek'] }}</td></tr>
        @endif
        @if (empty($summary['category_filtered']))
            <tr><td>Bon</td><td>{{ $summary['bon'] }}</td></tr>
        @endif
        @if (($summary['total_voucher'] ?? null) !== null)
            <tr><td>Total Voucher</td><td>{{ $summary['total_voucher'] }}</td></tr>
        @else
            <tr><td colspan="2">Belum dikurangi voucher/cashback dan charge</td></tr>
        @endif
        @if (empty($summary['category_filtered']))
            <tr><td>Setoran Akhir</td><td>{{ $summary['setoran_akhir'] }}</td></tr>
        @endif
        <tr><td>Jumlah Transaksi</td><td>{{ $summary['jumlah_transaksi'] }}</td></tr>
    </tbody>
</table>