<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\AppReleaseNotFoundException;
use App\Http\Controllers\Controller;
use App\Models\AppRelease;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;

#[Group('Aplikasi HP', 'Versi terbaru aplikasi kasir', weight: 10)]
class AppReleaseController extends Controller
{
    /**
     * Versi terbaru MIR Kasir.
     *
     * Dipanggil aplikasi setiap dibuka untuk menampilkan "Versi baru tersedia". Rilis yang disembunyikan owner
     * tidak ikut. "Terbaru" = versi tertinggi per angka (1.10.0 > 1.9.0). `downloads.legacy` null bila rilis tidak
     * punya APK untuk HP lama. Belum ada rilis → 404 `RILIS_TIDAK_ADA` (aplikasi diam saja).
     *
     * @response array{data: array{version: string, notes: string, published_at: string|null, release_url: string|null, downloads: array{arm64: array{url: string, size: int|null}|null, legacy: array{url: string, size: int|null}|null}}}
     */
    public function kasirLatest(): JsonResponse
    {
        $release = AppRelease::latestVisible(AppRelease::APP_KASIR) ?? throw new AppReleaseNotFoundException();

        return response()->json(['data' => $release->toApi()]);
    }
}
