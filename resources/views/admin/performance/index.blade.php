@php
    $percent = fn (float $value) => number_format($value, 2, ',', '.').'%';
    $count = fn (int $value) => number_format($value, 0, ',', '.');
    $change = fn (int|float $now, int|float $before) => $before > 0 ? ($now - $before) / $before * 100 : null;

    $cards = [
        ['Total Klik', $count($totals['clicks']), 'Klik tautan referral (tanpa duplikat 10 menit)', $change($totals['clicks'], $previous['clicks'])],
        ['Total Pembelian', $count($totals['purchases']).' order', 'Order paid yang beratribusi afiliator', $change($totals['purchases'], $previous['purchases'])],
        ['Conversion Rate', $percent($totals['conversion']), $count($totals['purchases']).' pembelian ÷ '.$count($totals['clicks']).' klik', $change($totals['conversion'], $previous['conversion'])],
        ['Komisi Aktif', rupiah($totals['commission']), 'Komisi batal '.rupiah($totals['commission_void']), $change($totals['commission'], $previous['commission'])],
    ];
@endphp

<x-layouts.admin title="Performa Afiliasi">
    <x-page-header title="Performa Afiliasi" :description="'Klik, pembelian, conversion rate, dan komisi periode '.$period->label().'.'" />

    @include('partials.period-filter', ['period' => $period, 'route' => 'admin.performance.index'])

    <x-stat-grid>
        @foreach ($cards as [$label, $value, $caption, $delta])
            <x-stat-card :label="$label" :value="$value" :caption="$caption">
                @if ($delta === null)
                    <span class="text-white/80">Belum ada data pembanding</span>
                @else
                    <span class="text-white/80">vs periode sebelumnya</span>
                    <span @class(['pill-on-blue', 'text-emerald-600' => $delta >= 0, 'text-red-600' => $delta < 0])>
                        {{ ($delta >= 0 ? '+' : '').number_format($delta, 1, ',', '.') }}%
                    </span>
                @endif
            </x-stat-card>
        @endforeach
    </x-stat-grid>

    {{-- Per afiliator --}}
    <section class="card mb-6 overflow-hidden">
        <div class="card-header">
            <div>
                <h2 class="card-title">Per Afiliator</h2>
                <p class="card-subtitle">Urut dari komisi aktif terbesar. Pembelian dihitung dari tanggal bayar, klik dari tanggal klik.</p>
            </div>
        </div>
        <div class="relative overflow-x-auto">
            <table class="data-table ledger">
                <thead>
                    <tr>
                        <th>Afiliator</th>
                        <th class="text-right">Klik</th>
                        <th class="text-right">Pembelian</th>
                        <th class="text-right">Conversion</th>
                        <th class="text-right">Omzet</th>
                        <th class="text-right">Komisi Aktif</th>
                        <th class="text-right">Komisi Batal</th>
                    </tr>
                </thead>
                <tbody class="tabular">
                    @forelse ($byAffiliate as $row)
                        <tr>
                            <td class="whitespace-nowrap">
                                <a href="{{ route('admin.affiliates.show', $row['affiliate']) }}" class="font-semibold text-slate-800 hover:text-blue-600">{{ $row['label'] }}</a>
                                @unless ($row['affiliate']->is_active)
                                    <x-badge tone="neutral" class="ml-1">Nonaktif</x-badge>
                                @endunless
                            </td>
                            <td class="text-right">{{ $count($row['clicks']) }}</td>
                            <td class="text-right">{{ $count($row['purchases']) }}</td>
                            <td class="text-right">{{ $percent($row['conversion']) }}</td>
                            <td class="whitespace-nowrap text-right">{{ rupiah($row['revenue']) }}</td>
                            <td class="whitespace-nowrap text-right font-bold text-emerald-700">{{ rupiah($row['commission']) }}</td>
                            <td @class(['whitespace-nowrap text-right', 'text-red-700' => $row['commission_void'] > 0])>{{ rupiah($row['commission_void']) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="py-10 text-center text-slate-500">Belum ada afiliator.</td>
                        </tr>
                    @endforelse
                    @if ($byAffiliate->isNotEmpty())
                        {{-- Baris total di tbody agar ikut padding & perataan kolom .data-table --}}
                        <tr class="bg-slate-50 font-bold text-slate-900">
                            <td>Total</td>
                            <td class="text-right">{{ $count($totals['clicks']) }}</td>
                            <td class="text-right">{{ $count($totals['purchases']) }}</td>
                            <td class="text-right">{{ $percent($totals['conversion']) }}</td>
                            <td class="whitespace-nowrap text-right">{{ rupiah($totals['revenue']) }}</td>
                            <td class="whitespace-nowrap text-right">{{ rupiah($totals['commission']) }}</td>
                            <td class="whitespace-nowrap text-right">{{ rupiah($totals['commission_void']) }}</td>
                        </tr>
                    @endif
                </tbody>
            </table>
        </div>
    </section>

    {{-- Per produk --}}
    <section class="card mb-6 overflow-hidden">
        <div class="card-header">
            <div>
                <h2 class="card-title">Per Produk</h2>
                <p class="card-subtitle">Dihitung dari produk tautan referral; klik dan pembelian lewat tautan umum dipisah.</p>
            </div>
        </div>
        <div class="relative overflow-x-auto">
            <table class="data-table ledger">
                <thead>
                    <tr>
                        <th>Produk</th>
                        <th class="text-right">Klik</th>
                        <th class="text-right">Pembelian</th>
                        <th class="text-right">Conversion</th>
                        <th class="text-right">Omzet</th>
                        <th class="text-right">Komisi Aktif</th>
                    </tr>
                </thead>
                <tbody class="tabular">
                    @forelse ($byProduct as $row)
                        <tr>
                            <td @class(['min-w-[12rem] font-semibold', 'text-blue-700' => $row['product'] === null, 'text-slate-800' => $row['product'] !== null])>{{ $row['label'] }}</td>
                            <td class="text-right">{{ $count($row['clicks']) }}</td>
                            <td class="text-right">{{ $count($row['purchases']) }}</td>
                            <td class="text-right">{{ $percent($row['conversion']) }}</td>
                            <td class="whitespace-nowrap text-right">{{ rupiah($row['revenue']) }}</td>
                            <td class="whitespace-nowrap text-right font-bold text-emerald-700">{{ rupiah($row['commission']) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="py-10 text-center text-slate-500">Belum ada produk yang dipromosikan lewat tautan referral.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <p class="text-[13px] text-slate-500">
        Conversion = pembelian ÷ klik × 100 pada rentang yang sama. Karena pembelian bisa berasal dari klik sebelum rentang,
        angkanya dapat melebihi 100%. Order yang dibatalkan tidak dihitung sebagai pembelian; komisinya tampil sebagai komisi batal.
    </p>
</x-layouts.admin>
