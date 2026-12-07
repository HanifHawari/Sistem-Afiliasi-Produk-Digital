@props(['href', 'icon', 'active' => false, 'count' => 0])

{{-- Menu di sidebar berlatar biru: menu aktif dibalik menjadi pil putih agar tetap paling menonjol. --}}
<a href="{{ $href }}" @if ($active) aria-current="page" @endif
    {{ $attributes->class([
        'flex items-center gap-3.5 whitespace-nowrap rounded-xl px-4 py-3 text-[15px] transition-all 2xl:text-base',
        'bg-white font-semibold text-blue-700 shadow-md shadow-blue-950/20' => $active,
        'text-blue-50/90 hover:bg-white/10 hover:text-white' => ! $active,
    ]) }}>
    <span @class(['material-symbols-outlined icon-light text-[22px]', 'text-blue-600' => $active, 'text-blue-200' => ! $active])>{{ $icon }}</span>
    <span class="min-w-0 flex-1 truncate">{{ $slot }}</span>
    @if ($count > 0)
        <span @class([
            'flex h-6 min-w-[1.5rem] items-center justify-center rounded-full px-1.5 text-xs font-semibold',
            'bg-blue-100 text-blue-700' => $active,
            'bg-white/15 text-white' => ! $active,
        ])>{{ $count }}</span>
    @endif
</a>
