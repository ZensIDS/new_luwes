{{--
    Rincian penjualan per metode bayar + voucher untuk satu sesi kasir.
    Dipakai di History Kasir dan modal Tutup kasir.
    Variabel: $breakdown (CashierSession::breakdownFor / summary()['breakdown']).
    Opsional: $groupPayments (default false) menggabungkan metode bayar berkata pertama sama (ATM BCA + ATM BNI => ATM).
    Opsional: $showCash (default true). Bila false, total tunai, total semua metode, dan angka non-tunai disembunyikan.
    Opsional: $slipSummary (default false, dipakai modal Tutup kasir, Tahap H). Bila true, kotak "Total sebelum charge / Total charge / Total + charge"
    diganti susunan PENJUALAN seperti slip: Tunai, ATM/QRIS, Total Penjualan, lalu Voucher dan Charge sebagai keterangan (semua tanpa charge).
    Dengan $slipSummary wajib kirim $cashBeforeBon (expected_cash + BON).
--}}
@php($slipSummary = $slipSummary ?? false)
@php($cashBeforeBon = $cashBeforeBon ?? 0)
@php($showCash = $showCash ?? true)
@php($groupPayments = $groupPayments ?? false)
@php($paymentRows = $groupPayments ? \App\Models\CashierSession::groupPaymentsByFirstWord($breakdown['payments']) : $breakdown['payments'])
@php($hasCharge = (float) ($breakdown['charge_total'] ?? 0) > 0)
@php($rp = fn ($number) => 'Rp ' . number_format((float) $number, 0, ',', '.'))
<div class="row">
    <div class="col-md-7">
        <table class="table table-condensed table-bordered" style="margin-bottom:6px; background:#fff;">
            <thead>
                <tr>
                    <th>Metode bayar</th>
                    <th class="text-right">Transaksi</th>
                    @if ($hasCharge)
                        <th class="text-right">Sebelum charge</th>
                        <th class="text-right">Charge</th>
                    @endif
                    <th class="text-right">Total</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($paymentRows as $payment)
                    <tr>
                        <td>
                            {{ $payment['name'] }}
                            @if ($payment['is_cash'])
                                <span class="label label-success">tunai</span>
                            @endif
                        </td>
                        <td class="text-right">{{ number_format($payment['count'], 0, ',', '.') }}</td>
                        @if ($hasCharge)
                            @if (! $showCash && $payment['is_cash'])
                                <td class="text-right"><span class="text-muted">&mdash;</span></td>
                            @else
                                <td class="text-right">{{ $rp(($payment['total'] ?? 0) - ($payment['charge'] ?? 0)) }}</td>
                            @endif
                            <td class="text-right">{{ $rp($payment['charge'] ?? 0) }}</td>
                        @endif
                        <td class="text-right">
                            @if (! $showCash && $payment['is_cash'])
                                <span class="text-muted">&mdash;</span>
                            @else
                                {{ $rp($payment['total']) }}
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="{{ $hasCharge ? 5 : 3 }}" class="text-center text-muted">Belum ada penjualan.</td></tr>
                @endforelse
            </tbody>
            @if ($showCash && count($paymentRows) > 0)
                <tfoot>
                    <tr>
                        <th>Total semua metode</th>
                        <th class="text-right">{{ number_format($breakdown['sales_count'], 0, ',', '.') }}</th>
                        @if ($hasCharge)
                            <th class="text-right">{{ $rp($breakdown['sales_before_charge']) }}</th>
                            <th class="text-right">{{ $rp($breakdown['charge_total']) }}</th>
                        @endif
                        <th class="text-right">{{ $rp($breakdown['sales_total']) }}</th>
                    </tr>
                </tfoot>
            @endif
        </table>
    </div>
    <div class="col-md-5">
        <table class="table table-condensed table-bordered" style="margin-bottom:6px; background:#fff;">
            <thead>
                <tr><th colspan="2">Voucher yang keluar</th></tr>
            </thead>
            <tbody>
                <tr>
                    <td>Jumlah voucher</td>
                    <td class="text-right">{{ number_format($breakdown['voucher_count'], 0, ',', '.') }} lembar</td>
                </tr>
                <tr>
                    <td>Nominal potongan</td>
                    <td class="text-right">{{ $rp($breakdown['voucher_total']) }}</td>
                </tr>
            </tbody>
        </table>
        @if ($slipSummary)
            <table class="table table-condensed table-bordered" style="margin-bottom:6px; background:#fff;">
                <thead><tr><th colspan="2">Penjualan (tanpa charge)</th></tr></thead>
                @if ($showCash)
                    <tr><td>Tunai</td><td class="text-right">{{ $rp($cashBeforeBon) }}</td></tr>
                    <tr><td>ATM/QRIS</td><td class="text-right">{{ $rp($breakdown['non_cash_before_charge'] ?? 0) }}</td></tr>
                    <tr><th>Total Penjualan</th><th class="text-right">{{ $rp($cashBeforeBon + ($breakdown['non_cash_before_charge'] ?? 0)) }}</th></tr>
                @endif
                @if ((float) ($breakdown['voucher_total'] ?? 0) > 0)
                    <tr><td>Voucher</td><td class="text-right">{{ $rp($breakdown['voucher_total']) }}</td></tr>
                @endif
                @if ($hasCharge)
                    <tr><td>Charge</td><td class="text-right">{{ $rp($breakdown['charge_total']) }}</td></tr>
                @endif
            </table>
        @elseif ($hasCharge)
            <table class="table table-condensed table-bordered" style="margin-bottom:6px; background:#fff;">
                <tr><td>Total sebelum charge</td><td class="text-right">{{ $showCash ? $rp($breakdown['sales_before_charge']) : '—' }}</td></tr>
                <tr><td>Total charge</td><td class="text-right">{{ $rp($breakdown['charge_total']) }}</td></tr>
                <tr><th>Total + charge</th><th class="text-right">{{ $showCash ? $rp($breakdown['sales_total']) : '—' }}</th></tr>
            </table>
        @endif
        @if ($showCash)
            <small class="text-muted">Penjualan non-tunai (tidak masuk uang fisik laci): <strong>{{ $rp($slipSummary ? ($breakdown['non_cash_before_charge'] ?? 0) : $breakdown['non_cash_total']) }}</strong></small>
        @endif
    </div>
</div>