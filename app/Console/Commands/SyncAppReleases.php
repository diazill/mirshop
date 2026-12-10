<?php

namespace App\Console\Commands;

use App\Exceptions\AppReleaseSyncException;
use App\Services\AppReleaseService;
use Illuminate\Console\Command;

/** Cadangan bila webhook GitHub terlewat: tarik 30 rilis terakhir aplikasi kasir dari GitHub. */
class SyncAppReleases extends Command
{
    protected $signature = 'app-releases:sync';

    protected $description = 'Ambil rilis aplikasi kasir dari GitHub Releases';

    public function handle(AppReleaseService $releases): int
    {
        try {
            $result = $releases->syncFromGitHub();
        } catch (AppReleaseSyncException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Selesai: {$result['saved']} rilis dicatat, {$result['ignored']} diabaikan (draft, prerelease, atau tag bukan vX.Y.Z).");

        return self::SUCCESS;
    }
}
