@php
    $tz = \App\Support\StoreProfile::timezone();
    $date = fn (?\Illuminate\Support\Carbon $at): string => $at ? $at->timezone($tz)->format('d M Y') : '-';
@endphp

<x-filament-panels::page>
    {{-- Panel tanpa tema Tailwind sendiri: ukuran yang tidak ada di CSS Filament ditulis di sini. --}}
    <style>
        .mir-release { display: flex; flex-direction: column; gap: 1.5rem; }
        .mir-release-download { width: 100%; max-width: 15rem; margin-inline: auto; }
        .mir-qr svg { display: block; width: 100%; height: auto; }
        .mir-release-download [x-cloak] { display: none !important; }
        @media (min-width: 768px) {
            .mir-release { flex-direction: row; align-items: flex-start; }
            .mir-release-download { flex-shrink: 0; margin-inline: 0; position: sticky; top: 5rem; }
        }
    </style>

    @if ($latest)
        <x-filament::section>
            <x-slot name="heading">Versi terbaru: {{ $latest->version }}</x-slot>
            <x-slot name="description">Terbit {{ $date($latest->published_at) }}</x-slot>

            <div class="mir-release">
                <div class="min-w-0 flex-1">
                    <div class="prose prose-sm max-w-none dark:prose-invert">
                        {!! $latest->notesHtml() !!}
                    </div>

                    <div class="mt-6 flex flex-wrap items-center gap-x-6 gap-y-3">
                        @if ($latest->release_url)
                            <x-filament::link :href="$latest->release_url" target="_blank" rel="noopener" size="sm" color="gray" icon="heroicon-m-arrow-top-right-on-square">
                                Halaman rilis di GitHub
                            </x-filament::link>
                        @endif

                        {{ ($this->toggleHiddenAction)(['release' => $latest->id]) }}
                    </div>
                </div>

                @if ($latest->arm64_url)
                    {{--
                        Panel unduh. QR berisi link APK langsung: pindai dengan kamera HP, unduhan mulai tanpa login dashboard.
                        Versi HP lama ditukar di tempat (bukan QR kedua di bawahnya), supaya tidak salah pindai.
                    --}}
                    <div class="mir-release-download rounded-xl bg-gray-50 p-4 ring-1 ring-gray-950/5 dark:bg-white/5 dark:ring-white/10"
                         x-data="{ legacy: false }">
                        <p class="text-center text-sm font-semibold" x-text="legacy ? 'Versi HP lama' : 'Pindai untuk mengunduh'">Pindai untuk mengunduh</p>

                        <div class="mir-qr mt-3 rounded-lg bg-white p-2" data-qr="arm64" x-show="! legacy">
                            {!! \App\Support\QrCode::svg($latest->arm64_url, 200) !!}
                        </div>
                        @if ($latest->legacy_url)
                            <div class="mir-qr mt-3 rounded-lg bg-white p-2" data-qr="legacy" x-show="legacy" x-cloak>
                                {!! \App\Support\QrCode::svg($latest->legacy_url, 200) !!}
                            </div>
                        @endif

                        <p class="mt-2 text-center text-xs text-gray-500 dark:text-gray-400">Arahkan kamera HP ke kode ini</p>

                        <div class="mt-4" x-show="! legacy">
                            <x-filament::button tag="a" :href="$latest->arm64_url" icon="heroicon-o-arrow-down-tray" class="w-full">
                                Unduh{{ $latest->arm64_size ? ' · ' . \App\Models\AppRelease::formatSize($latest->arm64_size) : '' }}
                            </x-filament::button>
                        </div>

                        @if ($latest->legacy_url)
                            <div class="mt-4" x-show="legacy" x-cloak>
                                <x-filament::button tag="a" :href="$latest->legacy_url" icon="heroicon-o-arrow-down-tray" color="gray" class="w-full">
                                    Unduh HP lama{{ $latest->legacy_size ? ' · ' . \App\Models\AppRelease::formatSize($latest->legacy_size) : '' }}
                                </x-filament::button>
                            </div>

                            <div class="mt-4 border-t border-gray-200 pt-3 text-center text-xs dark:border-white/10">
                                <button type="button" class="text-primary-600 underline dark:text-primary-400" x-on:click="legacy = ! legacy"
                                        x-text="legacy ? 'Kembali ke versi utama' : 'HP menolak memasang? Pakai versi HP lama'">
                                    HP menolak memasang? Pakai versi HP lama
                                </button>
                            </div>
                        @endif
                    </div>
                @endif
            </div>
        </x-filament::section>
    @else
        <x-filament::section>
            <p class="text-sm text-gray-600 dark:text-gray-400">
                Belum ada rilis. Pastikan webhook GitHub sudah dipasang, atau tekan <strong>Ambil dari GitHub</strong>.
            </p>
        </x-filament::section>
    @endif

    @if ($others->isNotEmpty())
        <x-filament::section heading="Versi sebelumnya">
            <ul class="divide-y divide-gray-200 dark:divide-white/10">
                @foreach ($others as $release)
                    <li class="py-3" wire:key="release-{{ $release->id }}">
                        <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
                            <span class="font-medium">{{ $release->version }}</span>
                            <span class="text-sm text-gray-500 dark:text-gray-400">{{ $date($release->published_at) }}</span>
                            @if ($release->is_hidden)
                                <x-filament::badge color="danger" size="sm">Disembunyikan</x-filament::badge>
                            @endif

                            <span class="ms-auto flex flex-wrap items-center gap-x-4 gap-y-2">
                                @if ($release->arm64_url)
                                    <x-filament::link :href="$release->arm64_url" size="sm" icon="heroicon-m-arrow-down-tray">
                                        Unduh{{ $release->arm64_size ? ' (' . \App\Models\AppRelease::formatSize($release->arm64_size) . ')' : '' }}
                                    </x-filament::link>
                                @endif
                                @if ($release->legacy_url)
                                    <x-filament::link :href="$release->legacy_url" size="sm" color="gray">HP lama</x-filament::link>
                                @endif
                                {{ ($this->toggleHiddenAction)(['release' => $release->id]) }}
                            </span>
                        </div>

                        @if (filled($release->notes))
                            <details class="mt-2">
                                <summary class="cursor-pointer text-sm text-gray-600 dark:text-gray-400">Catatan perubahan</summary>
                                <div class="prose prose-sm mt-2 max-w-none dark:prose-invert">
                                    {!! $release->notesHtml() !!}
                                </div>
                            </details>
                        @endif
                    </li>
                @endforeach
            </ul>
        </x-filament::section>
    @endif

    <x-filament::section heading="Memasang di HP baru" collapsible collapsed>
        <ol class="space-y-1 ps-6 text-sm text-gray-700 dark:text-gray-300" style="list-style: decimal;">
            <li>Pindai <strong>QR</strong> di atas dengan kamera HP (atau buka halaman ini di HP dan tekan <strong>Unduh</strong>). Bila HP menolak memasang, pakai <strong>versi HP lama</strong>.</li>
            <li>Buka file APK yang sudah terunduh (dari notifikasi atau folder Download).</li>
            <li>Bila diminta, izinkan pemasangan dari sumber ini (Chrome / File), lalu tekan <strong>Instal</strong>.</li>
            <li>Buka MIR Kasir dan masuk dengan akun staf dan <strong>kode perangkat</strong> (menu Perangkat).</li>
        </ol>
        <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">
            Update: pasang versi baru langsung di atas versi lama, tanpa uninstall, supaya data di HP tetap ada.
        </p>
    </x-filament::section>
</x-filament-panels::page>
