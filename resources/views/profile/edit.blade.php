{{-- Halaman profil memakai layout sesuai role (admin / afiliator / toko) --}}
<x-dynamic-component :component="'layouts.'.Auth::user()->layoutArea()" title="Profil">
    <x-page-header title="Profil Saya" description="Kelola foto, nama, email, dan password akun Anda." />

    @php($user = Auth::user())
    {{-- Banner identitas berlatar biru; form di bawahnya tetap putih agar mudah diisi. --}}
    <section data-enter="up" class="relative mb-6 max-w-3xl overflow-hidden rounded-2xl bg-gradient-to-br from-blue-600 via-blue-700 to-blue-800 p-6 text-white shadow-lg shadow-blue-900/20 sm:p-8">
        <span aria-hidden="true" class="pointer-events-none absolute -right-12 -top-16 h-48 w-48 rounded-full bg-white/10"></span>
        <span aria-hidden="true" class="pointer-events-none absolute -bottom-20 right-24 h-40 w-40 rounded-full bg-white/5"></span>

        <div class="relative flex items-center gap-4 sm:gap-6">
            <x-avatar :user="$user" class="h-16 w-16 text-2xl ring-4 ring-white/30 sm:h-20 sm:w-20 sm:text-3xl" />
            <div class="min-w-0">
                <p class="truncate text-xl font-bold tracking-tight sm:text-2xl">{{ $user->name }}</p>
                <p class="truncate text-sm text-blue-100 sm:text-base">{{ $user->email }}</p>
                <div class="mt-3 flex flex-wrap gap-2 text-xs font-semibold">
                    <span class="rounded-full bg-white/15 px-2.5 py-1">{{ $user->role->label() }}</span>
                    <span class="rounded-full bg-white/15 px-2.5 py-1">Bergabung {{ $user->created_at->translatedFormat('d M Y') }}</span>
                </div>
            </div>
        </div>
    </section>

    <div class="flex max-w-3xl flex-col gap-6">
        <div class="card p-6 sm:p-8">
            @include('profile.partials.update-avatar-form')
        </div>

        <div class="card p-6 sm:p-8">
            <div class="max-w-xl">
                @include('profile.partials.update-profile-information-form')
            </div>
        </div>

        <div class="card p-6 sm:p-8">
            <div class="max-w-xl">
                @include('profile.partials.update-password-form')
            </div>
        </div>

        @if (Auth::user()->canDeleteAccount())
            <div class="card p-6 sm:p-8">
                <div class="max-w-xl">
                    @include('profile.partials.delete-user-form')
                </div>
            </div>
        @endif
    </div>
</x-dynamic-component>
