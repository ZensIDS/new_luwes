<!DOCTYPE html>
<html>

<head>
    <meta charset="utf-8">
</head>

<body>
    @include('exports.pdf._header')
    <div class="report-title">LAPORAN STOK OPNAME &amp; ADJUSTMENT</div>
    <div class="report-periode">Periode: {{ \Carbon\Carbon::parse($mulai)->isoFormat('DD MMMM YYYY') }} &ndash;
        {{ \Carbon\Carbon::parse($selesai)->isoFormat('DD MMMM YYYY') }}</div>
    @php
        $opname = app(\App\Services\OpnameHpp::class);
        $storeHpp = $opname->fromStore($adjustments->pluck('product_id'));
        $totalNilai = 0;
        $totalPersediaan = 0;
    @endphp
    <table>
        <thead>
            <tr>
                <th style="width:3%">No</th>
                <th style="width:8%">Kode Barang</th>
                <th style="width:16%">Nama Barang</th>
                <th style="width:10%">Batch</th>
                <th style="width:9%">Expired</th>
                <th style="width:5%">Satuan</th>
                <th style="width:6%">Stok Sistem</th>
                <th style="width:6%">Stok Fisik</th>
                <th style="width:5%">Selisih</th>
                <th style="width:6%">Qty Adjust</th>
                <th style="width:7%">HPP</th>
                <th style="width:8%">Persediaan</th>
                <th style="width:8%">Nilai Selisih</th>
                <th style="width:10%">Alasan</th>
                <th style="width:7%">Status</th>
                <th style="width:9%">Keterangan</th>
            </tr>
        </thead>
        <tbody>
            @forelse($adjustments as $i => $adj)
                @php
                    $selisih = ($adj->physical_qty ?? 0) - ($adj->system_qty ?? ($adj->stock?->qty ?? 0));
                @endphp
                <tr class="{{ $i % 2 == 1 ? 'alt' : '' }}">
                    <td class="tc">{{ $i + 1 }}</td>
                    <td>{{ $adj->product?->code ?? '-' }}</td>
                    <td>{{ $adj->product?->name ?? '-' }}</td>
                    <td>{{ $adj->stock?->sku ?? '-' }}</td>
                    <td class="tc">
                        {{ $adj->stock?->expired_date ? \Carbon\Carbon::parse($adj->stock->expired_date)->format('d/m/Y') : '-' }}
                    </td>
                    <td class="tc">{{ $adj->product?->satuan ?? 'PCS' }}</td>
                    <td class="tc">
                        @php $sysQty = $adj->system_qty ?? ($adj->stock?->qty ?? 0); $k = $adj->product?->konversiDisplay($sysQty); @endphp
                        {{ $sysQty }}@if($k && $k !== '-') <br><small>({{ $k }})</small>@endif
                    </td>
                    <td class="tc">
                        @php $physQty = $adj->physical_qty ?? 0; $k = $adj->product?->konversiDisplay($physQty); @endphp
                        {{ $physQty }}@if($k && $k !== '-') <br><small>({{ $k }})</small>@endif
                    </td>
                    <td class="tc">{{ ($selisih >= 0 ? '+' : '') . $selisih }}</td>
                    <td class="tc">
                        @php $adjQty = $adj->qty_adjustment ?? $selisih; $k = $adj->product?->konversiDisplay(abs($adjQty)); @endphp
                        {{ $adjQty }}@if($k && $k !== '-') <br><small>({{ $k }})</small>@endif
                    </td>
                    @php
                        $hppItem = $opname->resolve($storeHpp, (int) $adj->product_id, $adj->stock?->harga_beli, $adj->product?->harga_beli);
                        $nilai = (float) $adj->quantity * $hppItem;
                        $totalNilai += $nilai;
                        $persediaan = (float) $adj->physical_qty * $hppItem;
                        $totalPersediaan += $persediaan;
                    @endphp
                    <td class="tc">{{ $hppItem ? number_format($hppItem, 0, ',', '.') : '-' }}</td>
                    <td class="tc">{{ number_format($persediaan, 0, ',', '.') }}</td>
                    <td class="tc">{{ number_format($nilai, 0, ',', '.') }}</td>
                    <td>{{ $adj->reason ?? '-' }}</td>
                    <td class="tc">{{ ucfirst($adj->status ?? '-') }}</td>
                    <td>{{ $adj->notes ?? '-' }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="16" class="tc">Tidak ada data</td>
                </tr>
            @endforelse
            @if ($adjustments->isNotEmpty())
                <tr>
                    <td colspan="11"><strong>Total (Rp)</strong></td>
                    <td class="tc"><strong>{{ number_format($totalPersediaan, 0, ',', '.') }}</strong></td>
                    <td class="tc"><strong>{{ number_format($totalNilai, 0, ',', '.') }}</strong></td>
                    <td colspan="3"></td>
                </tr>
            @endif
        </tbody>
    </table>
</body>

</html>
