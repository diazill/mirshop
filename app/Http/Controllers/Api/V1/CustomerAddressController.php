<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\CustomerAccountException;
use App\Http\Controllers\Controller;
use App\Models\CustomerAccount;
use App\Models\CustomerAddress;
use App\Support\PhoneNumber;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Buku alamat akun toko online, maksimal 10 alamat. Alamat milik akun lain dijawab 404 (bukan 403) supaya
 * ID alamat orang lain tidak bisa ditebak.
 */
#[Group('Akun pelanggan: alamat', 'Buku alamat akun toko online', weight: 8)]
class CustomerAddressController extends Controller
{
    /**
     * Daftar alamat.
     *
     * Alamat utama di urutan pertama, lalu yang terbaru.
     */
    public function index(Request $request): JsonResponse
    {
        return $this->list($request->user());
    }

    /**
     * Tambah alamat.
     *
     * Alamat pertama otomatis menjadi alamat utama. Lebih dari 10 alamat → 422 `ALAMAT_PENUH`.
     */
    public function store(Request $request): JsonResponse
    {
        /** @var CustomerAccount $account */
        $account = $request->user();
        $data = $this->validated($request, partial: false);

        $address = DB::transaction(function () use ($account, $data): CustomerAddress {
            // Kunci baris akun supaya dua request bersamaan tidak melewati batas 10 alamat.
            CustomerAccount::query()->whereKey($account->id)->lockForUpdate()->first();

            if ($account->addresses()->count() >= CustomerAddress::MAX_PER_ACCOUNT) {
                throw new CustomerAccountException('ALAMAT_PENUH', 'Maksimal ' . CustomerAddress::MAX_PER_ACCOUNT . ' alamat. Hapus alamat lama terlebih dahulu.');
            }

            $makeDefault = ($data['is_default'] ?? false) || ! $account->addresses()->where('is_default', true)->exists();
            $address = $account->addresses()->create(['is_default' => false] + $data);

            if ($makeDefault) {
                $this->makeDefault($account, $address);
            }

            return $address;
        });

        return response()->json(['data' => $address->refresh()->toApi()], 201);
    }

    /**
     * Ubah alamat.
     *
     * Kirim hanya field yang diubah. `is_default: true` menjadikannya alamat utama.
     */
    public function update(Request $request, int $address): JsonResponse
    {
        /** @var CustomerAccount $account */
        $account = $request->user();
        $model = $this->find($account, $address);
        $data = $this->validated($request, partial: true);

        DB::transaction(function () use ($account, $model, $data): void {
            $makeDefault = (bool) ($data['is_default'] ?? false);
            unset($data['is_default']);

            $model->update($data);

            if ($makeDefault) {
                $this->makeDefault($account, $model);
            }
        });

        return response()->json(['data' => $model->refresh()->toApi()]);
    }

    /**
     * Hapus alamat.
     *
     * Bila yang dihapus alamat utama, alamat terbaru yang tersisa menjadi utama. Jawaban berisi daftar alamat terbaru.
     */
    public function destroy(Request $request, int $address): JsonResponse
    {
        /** @var CustomerAccount $account */
        $account = $request->user();
        $model = $this->find($account, $address);

        DB::transaction(function () use ($account, $model): void {
            $model->delete();

            if ($model->is_default && ($next = $account->addresses()->latest('id')->first())) {
                $this->makeDefault($account, $next);
            }
        });

        return $this->list($account);
    }

    /**
     * Jadikan alamat utama.
     *
     * Jawaban berisi daftar alamat terbaru.
     */
    public function setDefault(Request $request, int $address): JsonResponse
    {
        /** @var CustomerAccount $account */
        $account = $request->user();
        $model = $this->find($account, $address);

        DB::transaction(fn () => $this->makeDefault($account, $model));

        return $this->list($account);
    }

    private function list(CustomerAccount $account): JsonResponse
    {
        $addresses = $account->addresses()->orderByDesc('is_default')->orderByDesc('id')->get();

        return response()->json(['data' => $addresses->map->toApi()->values()]);
    }

    private function find(CustomerAccount $account, int $id): CustomerAddress
    {
        return $account->addresses()->whereKey($id)->firstOrFail();
    }

    private function makeDefault(CustomerAccount $account, CustomerAddress $address): void
    {
        $account->addresses()->whereKeyNot($address->id)->where('is_default', true)->update(['is_default' => false]);
        $address->forceFill(['is_default' => true])->save();
    }

    private function validated(Request $request, bool $partial): array
    {
        $required = $partial ? 'sometimes' : 'required';

        $data = $request->validate([
            /** Mis. Rumah, Kantor, Kandang. */
            'label' => [$required, 'string', 'max:50'],
            'recipient_name' => [$required, 'string', 'min:2', 'max:100'],
            /** Nomor HP penerima, disimpan sebagai 628xxx. */
            'phone' => [$required, 'string', 'max:25', PhoneNumber::rule()],
            'address_line' => [$required, 'string', 'min:5', 'max:500'],
            'district' => ['sometimes', 'nullable', 'string', 'max:100'],
            'city' => [$required, 'string', 'max:100'],
            'province' => ['sometimes', 'nullable', 'string', 'max:100'],
            'postal_code' => ['sometimes', 'nullable', 'string', 'regex:/^\d{5}$/'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
            'latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'is_default' => ['sometimes', 'boolean'],
        ]);

        if ($partial && $data === []) {
            throw \Illuminate\Validation\ValidationException::withMessages(['label' => 'Tidak ada data yang diubah.']);
        }

        if (isset($data['phone'])) {
            $data['phone'] = PhoneNumber::normalize($data['phone']);
        }

        foreach (['label', 'recipient_name', 'address_line', 'district', 'city', 'province', 'notes'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = trim(preg_replace('/[ \t]+/', ' ', $data[$field]));
            }
        }

        return $data;
    }
}
