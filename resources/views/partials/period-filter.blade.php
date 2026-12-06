{{--
    Filter periode rekap (ReportPeriod): preset 7/30/90 hari atau tanggal bebas.
    Variabel: $period (App\Services\Report\ReportPeriod), $route (nama route tujuan).
--}}
@php
    $items = collect(\App\Services\Report\ReportPeriod::PRESETS)->map(fn ($label, $key) => [
        'label' => $label,
        'href' => route($route, ['preset' => $key]),
        'active' => $period->preset === $key,
    ])->values()->all();
    if ($period->preset === 'custom') {
        array_unshift($items, ['label' => 'Tanggal bebas', 'href' => route($route, $period->query()), 'active' => true]);
    }
@endphp

{{-- Boleh pindah baris di semua lebar: tab preset + tanggal sering tidak muat sebaris saat ada sidebar. Bila muat, .toolbar (justify-between) menaruh tanggal di kanan. --}}
<form method="GET" action="{{ route($route) }}" class="toolbar lg:flex-wrap">
    <x-filter-menu :items="$items" />
    {{-- Di HP tombol turun ke baris sendiri agar input tanggal cukup lebar dan tidak terpotong. --}}
    <div class="flex w-full flex-wrap items-center gap-2 sm:w-auto sm:flex-nowrap">
        <div class="flex w-full items-center gap-2 sm:w-auto">
            <input type="date" name="start" value="{{ $period->start->toDateString() }}" aria-label="Tanggal mulai" class="input min-w-0 flex-1 sm:w-40 sm:flex-none">
            <span class="text-slate-400">–</span>
            <input type="date" name="end" value="{{ $period->end->toDateString() }}" aria-label="Tanggal akhir" class="input min-w-0 flex-1 sm:w-40 sm:flex-none">
        </div>
        <button @class(['btn btn-sm w-full py-2.5 sm:w-auto', 'bg-blue-600 text-white' => $period->preset === 'custom', 'border border-slate-200 bg-white text-slate-800 hover:bg-slate-50' => $period->preset !== 'custom'])>Terapkan</button>
    </div>
</form>
