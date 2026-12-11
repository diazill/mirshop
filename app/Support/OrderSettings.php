<?php

namespace App\Support;

use App\Enums\OrderPaymentMethod;
use App\Models\DeliveryArea;
use App\Models\Order;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;

/**
 * Pengaturan pesanan online (Pengaturan Toko → Pesanan online & Pembayaran), disimpan di tabel settings.
 * Area antar dan ongkirnya ada di tabel delivery_areas (menu Area antar).
 */
final class OrderSettings
{
    public const DEFAULTS = [
        'orders_enabled' => '0',
        'order_delivery_enabled' => '1',
        'order_pickup_enabled' => '1',
        'order_pay_on_delivery_enabled' => '0',
        'order_payment_hours' => '24',
        'order_min_amount' => null,
        'payment_bank_accounts' => null, // JSON: [{bank, account_number, account_name}]
        'payment_qris_image' => null,    // path di disk s3, seperti logo toko
        'payment_note' => null,
    ];

    public const MIN_PAYMENT_HOURS = 1;

    public const MAX_PAYMENT_HOURS = 168;

    /** @return array<string, mixed> */
    public static function all(): array
    {
        $stored = Setting::query()->whereIn('key', array_keys(self::DEFAULTS))->pluck('value', 'key')->all();

        return array_merge(self::DEFAULTS, array_filter($stored, fn ($v) => $v !== null && $v !== ''));
    }

    /** Isi awal form Pengaturan Toko. */
    public static function formState(): array
    {
        $v = self::all();

        return [
            'orders_enabled' => $v['orders_enabled'] === '1',
            'order_delivery_enabled' => $v['order_delivery_enabled'] === '1',
            'order_pickup_enabled' => $v['order_pickup_enabled'] === '1',
            'order_pay_on_delivery_enabled' => $v['order_pay_on_delivery_enabled'] === '1',
            'order_payment_hours' => (int) $v['order_payment_hours'],
            'order_min_amount' => $v['order_min_amount'] === null ? null : (int) $v['order_min_amount'],
            'payment_bank_accounts' => self::bankAccounts(),
            'payment_qris_image' => $v['payment_qris_image'],
            'payment_note' => $v['payment_note'],
        ];
    }

    /** @param  array<string, mixed>  $state  isi form */
    public static function save(array $state): void
    {
        $values = [];

        foreach (['orders_enabled', 'order_delivery_enabled', 'order_pickup_enabled', 'order_pay_on_delivery_enabled'] as $flag) {
            if (array_key_exists($flag, $state)) {
                $values[$flag] = $state[$flag] ? '1' : '0';
            }
        }

        if (array_key_exists('order_payment_hours', $state)) {
            $values['order_payment_hours'] = (string) max(self::MIN_PAYMENT_HOURS, min(self::MAX_PAYMENT_HOURS, (int) $state['order_payment_hours']));
        }

        if (array_key_exists('order_min_amount', $state)) {
            $values['order_min_amount'] = blank($state['order_min_amount']) ? null : (string) max(0, (int) $state['order_min_amount']);
        }

        if (array_key_exists('payment_bank_accounts', $state)) {
            $accounts = collect($state['payment_bank_accounts'] ?? [])
                ->map(fn ($a): array => [
                    'bank' => trim((string) ($a['bank'] ?? '')),
                    'account_number' => trim((string) ($a['account_number'] ?? '')),
                    'account_name' => trim((string) ($a['account_name'] ?? '')),
                ])
                ->filter(fn (array $a): bool => $a['bank'] !== '' && $a['account_number'] !== '')
                ->values()
                ->all();
            $values['payment_bank_accounts'] = $accounts === [] ? null : json_encode($accounts, JSON_UNESCAPED_UNICODE);
        }

        foreach (['payment_qris_image', 'payment_note'] as $key) {
            if (array_key_exists($key, $state)) {
                $values[$key] = blank($state[$key]) ? null : trim((string) $state[$key]);
            }
        }

        DB::transaction(function () use ($values): void {
            foreach ($values as $key => $value) {
                Setting::query()->updateOrCreate(['key' => $key], ['value' => $value]);
            }
        });
    }

    public static function enabled(): bool
    {
        return self::all()['orders_enabled'] === '1';
    }

    public static function paymentHours(): int
    {
        return max(self::MIN_PAYMENT_HOURS, min(self::MAX_PAYMENT_HOURS, (int) self::all()['order_payment_hours']));
    }

    public static function minAmount(): ?int
    {
        $value = self::all()['order_min_amount'];

        return $value === null ? null : (int) $value;
    }

    /** @return array<int, array{bank: string, account_number: string, account_name: string}> */
    public static function bankAccounts(): array
    {
        $decoded = json_decode((string) self::all()['payment_bank_accounts'], true);

        return is_array($decoded) ? array_values($decoded) : [];
    }

    /** Cara bayar yang benar-benar bisa dipakai: transfer butuh rekening, QRIS butuh gambar. @return array<int, OrderPaymentMethod> */
    public static function paymentMethods(): array
    {
        $v = self::all();

        return array_values(array_filter([
            self::bankAccounts() !== [] ? OrderPaymentMethod::Transfer : null,
            $v['payment_qris_image'] !== null ? OrderPaymentMethod::Qris : null,
            $v['order_pay_on_delivery_enabled'] === '1' ? OrderPaymentMethod::PayOnDelivery : null,
        ]));
    }

    /** Cara terima barang yang bisa dipakai: antar butuh minimal satu area aktif. @return array<int, string> */
    public static function deliveryMethods(): array
    {
        $v = self::all();

        return array_values(array_filter([
            $v['order_delivery_enabled'] === '1' && DeliveryArea::query()->where('is_active', true)->exists() ? Order::DELIVERY : null,
            $v['order_pickup_enabled'] === '1' ? Order::PICKUP : null,
        ]));
    }

    /** Tujuan pembayaran untuk cara bayar itu (null untuk bayar di tempat). */
    public static function paymentInstructions(OrderPaymentMethod $method): ?array
    {
        $note = self::all()['payment_note'];

        return match ($method) {
            OrderPaymentMethod::Transfer => ['bank_accounts' => self::bankAccounts(), 'note' => $note],
            OrderPaymentMethod::Qris => ['qris_image' => ProductImageUrl::for(self::all()['payment_qris_image']), 'note' => $note],
            OrderPaymentMethod::PayOnDelivery => null,
        };
    }

    /** Bentuk GET /customer/checkout/options. */
    public static function checkoutOptions(): array
    {
        $deliveryMethods = self::deliveryMethods();
        $paymentMethods = self::paymentMethods();

        return [
            'enabled' => self::enabled() && $deliveryMethods !== [] && $paymentMethods !== [],
            'min_order_amount' => self::minAmount(),
            'payment_hours' => self::paymentHours(),
            'delivery_methods' => array_map(fn (string $m): array => ['value' => $m, 'label' => Order::DELIVERY_METHODS[$m]], $deliveryMethods),
            'delivery_areas' => in_array(Order::DELIVERY, $deliveryMethods, true)
                ? DeliveryArea::query()->activeOrdered()->get()->map(fn (DeliveryArea $a): array => $a->toApi())->all()
                : [],
            'payment_methods' => array_map(fn (OrderPaymentMethod $m): array => [
                'value' => $m->value,
                'label' => $m->label(),
                'instructions' => self::paymentInstructions($m),
            ], $paymentMethods),
        ];
    }
}
