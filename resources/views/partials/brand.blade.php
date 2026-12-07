{{-- Logo + nama aplikasi + area (mis. PANEL ADMIN). Dipakai di blok biru header & menu samping. --}}
{{-- Ukuran di lg dibuat lebih kecil agar nama muat penuh di blok selebar sidebar (w-72). --}}
<x-application-logo inverse class="h-10 w-10 text-base lg:h-11 lg:w-11 2xl:h-12 2xl:w-12 2xl:text-lg" />
<span class="flex min-w-0 flex-col leading-tight">
    <span class="truncate text-base font-bold tracking-tight text-white lg:text-[17px] 2xl:text-xl">{{ config('app.name') }}</span>
    <span class="text-[11px] font-semibold uppercase tracking-wide text-blue-200 lg:text-xs 2xl:text-sm">{{ $area }}</span>
</span>
