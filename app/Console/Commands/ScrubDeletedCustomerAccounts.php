<?php

namespace App\Console\Commands;

use App\Models\CustomerAccount;
use App\Services\CustomerAuth\CustomerAccountService;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Throwable;

/**
 * Kosongkan data pribadi akun toko online yang dihapus sebelum penghapusan otomatis mengosongkannya.
 * Aman diulang: akun yang sudah kosong dilewati, akun aktif tidak disentuh. Output hanya jumlah dan ID.
 */
class ScrubDeletedCustomerAccounts extends Command
{
    use ConfirmableTrait;

    protected $signature = 'customer-accounts:scrub-deleted
        {--dry-run : Hanya tampilkan jumlah akun, tanpa mengubah data}
        {--force : Jalankan di produksi tanpa konfirmasi}';

    protected $description = 'Kosongkan data pribadi akun pelanggan yang sudah dihapus';

    public function handle(CustomerAccountService $accounts): int
    {
        $count = CustomerAccount::query()->deletedWithPersonalData()->count();

        if ($this->option('dry-run')) {
            $this->info("{$count} akun terhapus masih menyimpan data pribadi. Tidak ada yang diubah.");

            return self::SUCCESS;
        }

        if ($count === 0) {
            $this->info('Tidak ada akun terhapus yang masih menyimpan data pribadi.');

            return self::SUCCESS;
        }

        if (! $this->confirmToProceed("Data pribadi {$count} akun terhapus akan dikosongkan dan tidak bisa dikembalikan. Pastikan database sudah di-backup.")) {
            return self::FAILURE;
        }

        $done = 0;
        $failed = 0;

        CustomerAccount::query()->deletedWithPersonalData()->select('id')->chunkById(100, function ($chunk) use ($accounts, &$done, &$failed): void {
            foreach ($chunk as $row) {
                try {
                    $done += (int) $accounts->scrubDeleted($row->id);
                } catch (Throwable $e) {
                    // Pesan error database bisa memuat email/HP, jadi hanya ID dan jenis error yang ditampilkan.
                    $failed++;
                    $this->error("Akun #{$row->id} gagal: " . $e::class);
                }
            }
        });

        $this->info("Data pribadi {$done} akun terhapus sudah dikosongkan.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
