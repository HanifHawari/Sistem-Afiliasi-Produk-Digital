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

<form method="GET" action="{{ route($route) }}" class="toolbar">
    <x-filter-menu :items="$items" />
    <div class="flex w-full items-center gap-2 sm:w-auto lg:ml-auto">
        <input type="date" name="start" value="{{ $period->start->toDateString() }}" aria-label="Tanggal mulai" class="input min-w-0 flex-1 lg:w-40">
        <span class="text-slate-400">–</span>
        <input type="date" name="end" value="{{ $period->end->toDateString() }}" aria-label="Tanggal akhir" class="input min-w-0 flex-1 lg:w-40">
        <button @class(['btn btn-sm py-2.5', 'bg-blue-600 text-white' => $period->preset === 'custom', 'border border-slate-200 bg-white text-slate-800 hover:bg-slate-50' => $period->preset !== 'custom'])>Terapkan</button>
    </div>
</form>
