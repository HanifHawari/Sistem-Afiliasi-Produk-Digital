<x-layouts.affiliate title="Ringkasan Afiliasi">

    {{-- ================================================================
         PAGE HEADER — sapaan + aksi navigasi cepat
         ================================================================ --}}
    <x-page-header
        :title="'Halo, '.str(Auth::user()->name)->before(' ')"
        description="Pantau performa link, penjualan, dan komisi Anda.">
        <x-slot name="actions">
            <a href="{{ route('affiliate.links.index') }}" class="btn-outline">
                Link & Kampanye
            </a>
            <a href="{{ route('affiliate.withdrawals.index') }}" class="btn-primary">
                Tarik Komisi
            </a>
        </x-slot>
    </x-page-header>

    @php
        $percent = fn (float $value) => number_format($value, 2, ',', '.').'%';
        $count = fn (int $value) => number_format($value, 0, ',', '.');
    @endphp

    @include('partials.period-filter', ['period' => $period, 'route' => 'affiliate.dashboard'])

    {{-- KARTU STATISTIK — ikut filter periode --}}
    <x-stat-grid>
        <x-stat-card label="Klik" :value="$count($totals['clicks'])" :caption="'Dari '.$links->count().' tautan referral Anda.'" />
        <x-stat-card label="Pembelian" :value="$count($totals['purchases']).' order'" caption="Order terverifikasi lewat tautan Anda." />
        <x-stat-card label="Conversion Rate" :value="$percent($totals['conversion'])" :caption="$count($totals['purchases']).' pembelian ÷ '.$count($totals['clicks']).' klik'" />
        <x-stat-card label="Komisi Aktif" :value="rupiah($totals['commission'])" :caption="'Komisi batal '.rupiah($totals['commission_void'])" />
    </x-stat-grid>

    {{-- SALDO — sepanjang waktu, tidak ikut filter --}}
    <section class="card mb-6">
        <div class="card-body flex flex-wrap items-center justify-between gap-4 pt-5 sm:pt-7">
            <div>
                <p class="text-sm font-semibold text-slate-600">Saldo siap cair · sepanjang waktu, tidak ikut filter</p>
                <p class="tabular mt-1 text-2xl font-bold text-emerald-700">{{ rupiah($balance) }}</p>
            </div>
            <a href="{{ route('affiliate.withdrawals.index') }}" class="btn-primary">Tarik Komisi</a>
        </div>
    </section>

    {{-- PER TAUTAN — hanya tautan milik akun yang login --}}
    <section class="card mb-6 overflow-hidden">
        <div class="card-header">
            <div>
                <h2 class="card-title">Per Tautan</h2>
                <p class="card-subtitle">Performa tiap tautan referral Anda pada periode {{ $period->label() }}.</p>
            </div>
            <a href="{{ route('affiliate.links.index') }}" class="card-link">Kelola tautan</a>
        </div>
        <div class="relative overflow-x-auto">
            <table class="data-table ledger">
                <thead>
                    <tr>
                        <th>Kode</th>
                        <th>Produk</th>
                        <th class="text-right">Klik</th>
                        <th class="text-right">Pembelian</th>
                        <th class="text-right">Conversion</th>
                        <th class="text-right">Komisi Aktif</th>
                    </tr>
                </thead>
                <tbody class="tabular">
                    @forelse ($links as $row)
                        <tr>
                            <td class="whitespace-nowrap font-mono text-[13px] font-semibold text-slate-800">{{ $row['link']->code }}</td>
                            <td @class(['min-w-[12rem]', 'font-semibold text-blue-700' => $row['link']->product === null])>{{ $row['label'] }}</td>
                            <td class="text-right">{{ $count($row['clicks']) }}</td>
                            <td class="text-right">{{ $count($row['purchases']) }}</td>
                            <td class="text-right">{{ $percent($row['conversion']) }}</td>
                            <td class="whitespace-nowrap text-right font-bold text-emerald-700">{{ rupiah($row['commission']) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="py-10 text-center text-slate-500">Belum ada tautan referral. Buat dari menu Katalog Produk.</td>
                        </tr>
                    @endforelse
                    @if ($links->isNotEmpty())
                        <tr class="bg-slate-50 font-bold text-slate-900">
                            <td>Total</td>
                            <td></td>
                            <td class="text-right">{{ $count($totals['clicks']) }}</td>
                            <td class="text-right">{{ $count($totals['purchases']) }}</td>
                            <td class="text-right">{{ $percent($totals['conversion']) }}</td>
                            <td class="whitespace-nowrap text-right">{{ rupiah($totals['commission']) }}</td>
                        </tr>
                    @endif
                </tbody>
            </table>
        </div>
    </section>

    {{-- ================================================================
         RIWAYAT PENJUALAN & KOMISI
         ================================================================ --}}
    <section class="card overflow-hidden">

        {{-- Header tabel --}}
        <div class="card-header">
            <div>
                <h2 class="card-title">Riwayat Penjualan & Komisi Masuk</h2>
                <p class="card-subtitle">5 transaksi referral terbaru yang sudah berhasil.</p>
            </div>
            <a href="{{ route('affiliate.links.index') }}" class="card-link">
                Lihat Link & Kampanye
            </a>
        </div>

        @if ($recentSales->isEmpty())
            {{-- ============================================================
                 EMPTY STATE — ditampilkan jika belum ada penjualan
                 ============================================================ --}}
            <div class="flex flex-col items-center gap-4 px-6 py-16 text-center">
                <div class="flex h-16 w-16 items-center justify-center rounded-2xl bg-slate-100 text-slate-400">
                    <span class="material-symbols-outlined text-[36px]">receipt_long</span>
                </div>
                <div>
                    <p class="text-base font-semibold text-slate-700">Belum Ada Transaksi</p>
                    <p class="mt-1 max-w-sm text-sm text-slate-400">
                        Bagikan link afiliasi Anda dan mulai promosikan produk digital agar komisi pertama Anda segera masuk.
                    </p>
                </div>
                <div class="flex gap-3">
                    <a href="{{ route('affiliate.links.index') }}" class="btn-primary text-sm">
                        <span class="material-symbols-outlined text-[16px]">add_link</span>
                        Buat Link Afiliasi
                    </a>
                    <a href="{{ route('affiliate.products.index') }}" class="btn-outline text-sm">
                        Lihat Produk
                    </a>
                </div>
            </div>

        @else
            {{-- ============================================================
                 TABEL TRANSAKSI — responsive, overflow-x-auto
                 ============================================================ --}}
            <div class="relative overflow-x-auto">
                <table class="data-table ledger">
                    <thead>
                        <tr>
                            <th>No. Invoice</th>
                            <th>Pembeli</th>
                            <th>Produk</th>
                            <th>Tanggal</th>
                            <th>Nominal Transaksi</th>
                            <th>Komisi</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($recentSales as $order)
                            <tr>
                                {{-- Nomor Invoice --}}
                                <td class="whitespace-nowrap font-mono font-semibold text-blue-600">
                                    #{{ $order->invoice_number ?? $order->id }}
                                </td>

                                {{-- Nama Pembeli --}}
                                <td>
                                    <span class="block font-medium text-slate-800">{{ $order->customer?->name ?? '—' }}</span>
                                </td>

                                {{-- Nama Produk --}}
                                <td>
                                    <div class="flex items-center gap-2">
                                        <span class="h-2 w-2 shrink-0 rounded-full bg-blue-500"></span>
                                        <span class="line-clamp-1 max-w-[200px]">{{ $order->product?->name ?? '—' }}</span>
                                    </div>
                                </td>

                                {{-- Tanggal Transaksi --}}
                                <td class="whitespace-nowrap text-slate-400">
                                    {{ ($order->paid_at ?? $order->created_at)->translatedFormat('d M Y, H:i') }} WIB
                                </td>

                                {{-- Nominal Transaksi --}}
                                <td class="tabular whitespace-nowrap text-right font-semibold text-slate-800">
                                    Rp {{ number_format($order->amount, 0, ',', '.') }}
                                </td>

                                {{-- Nominal Komisi --}}
                                <td class="tabular whitespace-nowrap text-right font-bold text-emerald-600">
                                    @if ($order->commission)
                                        +Rp {{ number_format($order->commission->amount, 0, ',', '.') }}
                                    @else
                                        <span class="font-normal text-slate-400">—</span>
                                    @endif
                                </td>

                                {{-- Status Transaksi --}}
                                <td class="text-center">
                                    <x-badge :tone="$order->status->tone()">
                                        {{ $order->status->label() }}
                                    </x-badge>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{-- Footer tabel --}}
            <div class="border-t border-slate-100 px-5 py-3 text-xs text-slate-400">
                Menampilkan {{ $recentSales->count() }} transaksi terakhir yang sudah Paid.
            </div>
        @endif

    </section>

</x-layouts.affiliate>
