<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AppReleaseService;
use Dedoc\Scramble\Attributes\ExcludeRouteFromDocs;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Webhook GitHub untuk rilis aplikasi kasir. Tanpa login, tetapi setiap kiriman wajib bertanda tangan
 * X-Hub-Signature-256 (HMAC SHA-256 body mentah dengan GITHUB_WEBHOOK_SECRET). Secret kosong = semua ditolak.
 */
class GitHubWebhookController extends Controller
{
    public const MAX_BYTES = 1_048_576;

    /** Aksi yang menyimpan rilis. `released`/`edited` ikut, supaya prerelease yang dijadikan rilis dan catatan yang diedit tercatat. */
    private const SAVE_ACTIONS = ['published', 'released', 'edited'];

    /** Aksi yang menghapus rilis. `unpublished` = rilis dijadikan draft lagi. */
    private const DELETE_ACTIONS = ['deleted', 'unpublished'];

    public function __construct(private readonly AppReleaseService $releases)
    {
    }

    #[ExcludeRouteFromDocs]
    public function __invoke(Request $request): JsonResponse
    {
        if ((int) $request->header('Content-Length') > self::MAX_BYTES || strlen($request->getContent()) > self::MAX_BYTES) {
            return response()->json(['code' => 'DATA_TERLALU_BESAR', 'message' => 'Data yang dikirim terlalu besar.'], 413);
        }

        if (! $this->validSignature($request)) {
            return response()->json(['code' => 'TANDA_TANGAN_SALAH', 'message' => 'Tanda tangan webhook tidak valid.'], 401);
        }

        $event = (string) $request->header('X-GitHub-Event');
        $payload = json_decode($request->getContent(), true);

        if ($event === 'ping') {
            return response()->json(['ok' => true]);
        }

        if ($event !== 'release' || ! is_array($payload) || ! is_array($payload['release'] ?? null)) {
            return $this->ignored('Event bukan rilis.');
        }

        if (strcasecmp((string) ($payload['repository']['full_name'] ?? ''), AppReleaseService::repo()) !== 0) {
            return $this->ignored('Repo bukan aplikasi kasir.');
        }

        $action = (string) ($payload['action'] ?? '');

        if (in_array($action, self::DELETE_ACTIONS, true)) {
            $deleted = $this->releases->deleteByTag((string) ($payload['release']['tag_name'] ?? ''), AppReleaseService::SOURCE_WEBHOOK);

            return response()->json(['ok' => true, 'deleted' => $deleted]);
        }

        if (! in_array($action, self::SAVE_ACTIONS, true)) {
            return $this->ignored("Aksi {$action} tidak diproses.");
        }

        $release = $this->releases->upsert($payload['release'], AppReleaseService::SOURCE_WEBHOOK);

        return $release
            ? response()->json(['ok' => true, 'version' => $release->version])
            : $this->ignored('Draft, prerelease, atau tag bukan vX.Y.Z.');
    }

    private function validSignature(Request $request): bool
    {
        $secret = (string) config('services.github.webhook_secret');
        $signature = (string) $request->header('X-Hub-Signature-256');

        if ($secret === '' || ! str_starts_with($signature, 'sha256=')) {
            return false;
        }

        return hash_equals('sha256=' . hash_hmac('sha256', $request->getContent(), $secret), $signature);
    }

    private function ignored(string $reason): JsonResponse
    {
        return response()->json(['ok' => true, 'ignored' => $reason], 202);
    }
}
