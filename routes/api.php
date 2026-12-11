<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\V1\AppReleaseController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BarcodeController;
use App\Http\Controllers\Api\V1\CatalogController;
use App\Http\Controllers\Api\V1\CustomerAddressController;
use App\Http\Controllers\Api\V1\CustomerAuthController;
use App\Http\Controllers\Api\V1\CustomerCartController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\CustomerOrderController;
use App\Http\Controllers\Api\V1\CustomerProfileController;
use App\Http\Controllers\Api\V1\GitHubWebhookController;
use App\Http\Controllers\Api\V1\PosTransactionController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\ProductImageController;
use App\Http\Controllers\Api\V1\ProductUnitBarcodeController;
use App\Http\Controllers\Api\V1\StoreController;
use App\Http\Controllers\Api\V1\WarehouseProductController;
use App\Http\Controllers\Api\V1\WarehouseStockController;
use App\Http\Controllers\Api\V1\SyncController;
use App\Http\Middleware\PublicCacheHeaders;

Route::prefix('v1')->group(function () {
    // Katalog publik untuk toko online: tanpa login, di-cache 60 detik.
    Route::middleware(['throttle:public-api', PublicCacheHeaders::class])->group(function () {
        Route::get('/products', [ProductController::class, 'index']);
        Route::get('/products/{key}', [ProductController::class, 'show']);
        Route::get('/categories', [CatalogController::class, 'categories']);
        Route::get('/brands', [CatalogController::class, 'brands']);
        Route::get('/store/public', [CatalogController::class, 'store']);
    });

    Route::post('/auth/login', [AuthController::class, 'login'])
        ->middleware('throttle:5,1');

    // Webhook GitHub (rilis aplikasi kasir): tanpa login, wajib tanda tangan X-Hub-Signature-256.
    Route::post('/webhooks/github', GitHubWebhookController::class)
        ->middleware('throttle:30,1');

    // Akun pelanggan toko online (token CustomerAccount; route staf menolak token ini, dan sebaliknya).
    Route::prefix('customer')->group(function () {
        Route::middleware('throttle:customer-auth')->group(function () {
            Route::post('/register', [CustomerAuthController::class, 'register']);
            Route::post('/login', [CustomerAuthController::class, 'login']);
            Route::post('/auth/google', [CustomerAuthController::class, 'google']);
            Route::post('/otp/request', [CustomerAuthController::class, 'otpRequest']);
            Route::post('/otp/verify', [CustomerAuthController::class, 'otpVerify']);
            Route::post('/email/verify', [CustomerAuthController::class, 'verifyEmail']);
            Route::post('/password/reset', [CustomerAuthController::class, 'resetPassword']);
        });

        Route::post('/password/forgot', [CustomerAuthController::class, 'forgotPassword'])
            ->middleware('throttle:customer-forgot');

        Route::middleware(['auth:sanctum', 'customer', 'throttle:customer-api'])->group(function () {
            Route::post('/logout', [CustomerAuthController::class, 'logout']);
            Route::post('/email/resend', [CustomerAuthController::class, 'resendVerification']);

            Route::get('/me', [CustomerProfileController::class, 'show']);
            Route::patch('/me', [CustomerProfileController::class, 'update']);
            Route::delete('/me', [CustomerProfileController::class, 'destroy'])->middleware('throttle:customer-auth');
            Route::post('/me/delete-otp', [CustomerProfileController::class, 'requestDeleteOtp']);
            Route::post('/me/google', [CustomerProfileController::class, 'linkGoogle'])->middleware('throttle:customer-auth');
            Route::delete('/me/google', [CustomerProfileController::class, 'unlinkGoogle']);
            Route::post('/me/phone/request', [CustomerProfileController::class, 'requestPhone']);
            Route::post('/me/phone/verify', [CustomerProfileController::class, 'verifyPhone'])->middleware('throttle:customer-auth');
            Route::put('/me/email', [CustomerProfileController::class, 'updateEmail'])->middleware('throttle:customer-auth');
            Route::put('/me/password', [CustomerProfileController::class, 'updatePassword'])->middleware('throttle:customer-auth');

            Route::get('/addresses', [CustomerAddressController::class, 'index']);
            Route::post('/addresses', [CustomerAddressController::class, 'store']);
            Route::patch('/addresses/{address}', [CustomerAddressController::class, 'update'])->whereNumber('address');
            Route::delete('/addresses/{address}', [CustomerAddressController::class, 'destroy'])->whereNumber('address');
            Route::post('/addresses/{address}/default', [CustomerAddressController::class, 'setDefault'])->whereNumber('address');

            Route::get('/cart', [CustomerCartController::class, 'show']);
            Route::put('/cart', [CustomerCartController::class, 'replace']);
            Route::post('/cart/merge', [CustomerCartController::class, 'merge']);

            Route::get('/checkout/options', [CustomerOrderController::class, 'options']);
            Route::post('/checkout/preview', [CustomerOrderController::class, 'preview']);
            Route::get('/orders', [CustomerOrderController::class, 'index']);
            Route::post('/orders', [CustomerOrderController::class, 'store'])->middleware('throttle:customer-order');
            Route::get('/orders/{order}', [CustomerOrderController::class, 'show'])->whereNumber('order');
            Route::post('/orders/{order}/payment-proof', [CustomerOrderController::class, 'uploadProof'])->whereNumber('order')->middleware('throttle:customer-order');
            Route::get('/orders/{order}/payment-proof', [CustomerOrderController::class, 'proof'])->whereNumber('order');
            Route::post('/orders/{order}/cancel', [CustomerOrderController::class, 'cancel'])->whereNumber('order');
        });
    });

    Route::middleware(['auth:sanctum', 'active'])->group(function () {
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);

        Route::get('/barcode/{barcode}', BarcodeController::class)
            ->middleware('role:owner,admin,kasir,gudang');

        Route::get('/store', [StoreController::class, 'show'])
            ->middleware('role:owner,admin,kasir,gudang');

        // Versi terbaru aplikasi HP ("Versi baru tersedia"). Tidak perlu kode perangkat.
        Route::get('/app/kasir/latest', [AppReleaseController::class, 'kasirLatest'])
            ->middleware(['role:owner,admin,kasir,gudang', 'throttle:30,1']);

        // Pelanggan (Mode Kasir).
        Route::middleware('role:owner,admin,kasir')->group(function () {
            Route::get('/customers', [CustomerController::class, 'index']);
            Route::post('/customers', [CustomerController::class, 'store'])->middleware('throttle:30,1');
            Route::get('/customers/{customer}', [CustomerController::class, 'show']);
        });

        // Mode Kasir aplikasi HP.
        Route::prefix('pos')->middleware('role:owner,admin,kasir')->group(function () {
            Route::get('/summary', [PosTransactionController::class, 'summary']);
            Route::get('/transactions', [PosTransactionController::class, 'index']);
            Route::post('/transactions', [PosTransactionController::class, 'store'])
                ->middleware('throttle:60,1');
            Route::get('/transactions/{transaction}', [PosTransactionController::class, 'show']);
            Route::post('/transactions/{transaction}/cancel', [PosTransactionController::class, 'cancel'])
                ->middleware('role:owner');
        });

        // Kelola barang (aplikasi HP, online): barcode, stok, foto.
        Route::middleware('role:owner,admin,gudang')->group(function () {
            Route::put('/product-units/{productUnit}/barcode', [ProductUnitBarcodeController::class, 'update']);
            Route::get('/products/{product}/edit', [WarehouseProductController::class, 'show']);
            Route::patch('/products/{product}', [WarehouseProductController::class, 'update'])->middleware('throttle:60,1');
            Route::put('/product-units/{productUnit}/prices', [WarehouseProductController::class, 'prices'])->middleware('throttle:60,1');
            Route::post('/stock/opname', [WarehouseStockController::class, 'opname'])->middleware('throttle:60,1');
            Route::post('/stock/adjust', [WarehouseStockController::class, 'adjust'])->middleware('throttle:60,1');
            Route::post('/products/{product}/images', [ProductImageController::class, 'store'])->middleware('throttle:20,1');
        });

        // Aplikasi HP offline-first: wajib header X-Device-Code dari perangkat terdaftar.
        Route::prefix('sync')->middleware('device')->group(function () {
            Route::get('/catalog', [SyncController::class, 'catalog'])
                ->middleware('role:owner,admin,kasir,gudang');
            Route::post('/transactions', [SyncController::class, 'transactions'])
                ->middleware(['role:owner,admin,kasir', 'throttle:30,1']);
        });
    });
});
