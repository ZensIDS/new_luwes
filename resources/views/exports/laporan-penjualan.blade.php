<table>
    <thead>
        <tr>
            <th>Code</th>
            <th>Customer</th>
            <th>Kassa (akun)</th>
            <th>Outlet</th>
            <th>Disc Toko</th>
            <th>Promo Otomatis</th>
            <th>Voucher</th>
            <th>Kresek</th>
            <th>Sebelum Charge</th>
            <th>Charge</th>
            <th>Grand Total (+ Charge)</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($penjualans as $penjualan)
            <tr>
                <td>{{ $penjualan->code }}</td>
                <td>{{ $penjualan->customer->name }}</td>
                <td>{{ $penjualan->kasir->name ?? '' }}</td>
                <td>{{ $penjualan->outlet->name ?? '' }}</td>
                <td>@currency($penjualan->discount_total ?? $penjualan->discount)</td>
                <td>@currency($penjualan->promotion_total ?? 0)</td>
                <td>@currency($penjualan->voucher_cashback_total)</td>
                <td>@currency($penjualan->kresek_total ?? 0)</td>
                <td>@currency(($penjualan->grand_total ?? $penjualan->total) - ($penjualan->payment_fee_amount ?? 0))</td>
                <td>@currency($penjualan->payment_fee_amount ?? 0)</td>
                <td>@currency($penjualan->grand_total ?? $penjualan->total)</td>
            </tr>
        @endforeach
    </tbody>
</table>