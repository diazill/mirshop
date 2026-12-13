<?php

namespace Tests\Feature;

use App\Filament\Resources\CustomerAccountResource\Pages\ManageCustomerAccounts;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\CustomerAddress;
use App\Models\CustomerOtp;
use App\Models\Product;
use App\Models\User;
use App\Notifications\CustomerResetPassword;
use App\Notifications\CustomerVerifyEmail;
use App\Services\CustomerAuth\CustomerAccountService;
use App\Services\CustomerAuth\GoogleTokenVerifier;
use App\Services\CustomerAuth\WhatsAppSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

/** Akun pelanggan toko online (tahap 3): daftar, masuk, profil, alamat, keranjang. */
class CustomerAccountApiTest extends TestCase
{
    use RefreshDatabase;

    private const GOOGLE_CLIENT = 'test-client.apps.googleusercontent.com';

    private FakeWhatsAppSender $whatsapp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(WhatsAppSender::class, $this->whatsapp = new FakeWhatsAppSender());

        config(['services.google.client_id' => self::GOOGLE_CLIENT]);
        Http::preventStrayRequests();
        Http::fake([
            GoogleTokenVerifier::CERTS_URL => Http::response(
                ['kid-1' => file_get_contents(base_path('tests/Fixtures/google/test-cert.pem'))],
                200,
                ['Cache-Control' => 'public, max-age=3600'],
            ),
        ]);
    }

    // --- Email + kata sandi --------------------------------------------------------------------

    public function test_register_login_profile_and_logout(): void
    {
        Notification::fake();

        $register = $this->postJson('/api/v1/customer/register', [
            'name' => '  Budi   Santoso ',
            'email' => 'Budi@Example.com',
            'password' => 'rahasia123',
            'password_confirmation' => 'rahasia123',
        ])->assertCreated()
            ->assertJsonPath('data.is_new', true)
            ->assertJsonPath('data.account.name', 'Budi Santoso')
            ->assertJsonPath('data.account.email', 'budi@example.com')
            ->assertJsonPath('data.account.email_verified', false)
            ->assertJsonPath('data.account.has_password', true)
            ->assertJsonPath('data.account.google_linked', false)
            ->assertJsonPath('data.account.is_member', false)
            ->assertJsonMissingPath('data.account.password');

        $account = CustomerAccount::query()->firstOrFail();
        Notification::assertSentTo($account, CustomerVerifyEmail::class);

        // Token berlaku 30 hari.
        $expires = \Illuminate\Support\Carbon::parse($register->json('data.expires_at'));
        $this->assertEqualsWithDelta(now()->addDays(30)->getTimestamp(), $expires->getTimestamp(), 5);

        // Email tidak membedakan huruf besar/kecil; akun belum terverifikasi tetap boleh masuk.
        $token = $this->postJson('/api/v1/customer/login', ['email' => 'BUDI@example.com', 'password' => 'rahasia123'])
            ->assertOk()
            ->assertJsonPath('data.is_new', false)
            ->json('data.token');

        $this->withToken($token)->getJson('/api/v1/customer/me')
            ->assertOk()
            ->assertJsonPath('data.id', $account->id);

        $this->withToken($token)->patchJson('/api/v1/customer/me', ['name' => 'Budi S.'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Budi S.');

        $this->withToken($token)->postJson('/api/v1/customer/logout')->assertOk();
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/v1/customer/me')
            ->assertUnauthorized()
            ->assertJsonPath('code', 'TIDAK_TERAUTENTIKASI');

        // Logout pelanggan tidak memenuhi audit log staf.
        $this->assertSame(0, AuditLog::query()->where('subject_type', 'api_token')->count());
    }

    public function test_wrong_password_and_unknown_email_get_the_same_answer(): void
    {
        $this->account(['email' => 'budi@example.com', 'password' => 'rahasia123']);
        $this->account(['email' => 'google-saja@example.com', 'google_id' => 'g-1']);

        foreach ([
            ['budi@example.com', 'salah-sandi'],
            ['tidak-ada@example.com', 'rahasia123'],
            ['google-saja@example.com', 'apa-saja-123'],
        ] as [$email, $password]) {
            $this->postJson('/api/v1/customer/login', ['email' => $email, 'password' => $password])
                ->assertUnauthorized()
                ->assertJsonPath('code', 'KREDENSIAL_SALAH')
                ->assertJsonPath('message', 'Email atau kata sandi salah.');
        }
    }

    public function test_register_rejects_taken_email_and_validates_input(): void
    {
        $this->account(['email' => 'budi@example.com']);

        $this->postJson('/api/v1/customer/register', [
            'name' => 'Budi', 'email' => 'BUDI@example.com', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertUnprocessable()->assertJsonPath('code', 'EMAIL_SUDAH_TERDAFTAR');

        $this->postJson('/api/v1/customer/register', [
            'name' => 'Ani', 'email' => 'bukan-email', 'password' => 'pendek', 'password_confirmation' => 'beda',
        ])->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDASI_GAGAL')
            ->assertJsonValidationErrors(['email', 'password']);
    }

    public function test_email_verification_link_points_to_storefront_and_verifies_once(): void
    {
        Notification::fake();
        config(['services.storefront.url' => 'https://www.mirpakanternak.store']);

        $token = $this->register('budi@example.com');
        $account = CustomerAccount::query()->firstOrFail();
        $url = $this->sentUrl($account, CustomerVerifyEmail::class);

        $this->assertStringStartsWith('https://www.mirpakanternak.store/akun/verifikasi-email?', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $params);

        // Tanda tangan dipalsukan.
        $this->postJson('/api/v1/customer/email/verify', ['signature' => str_repeat('0', 64)] + $params)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'TAUTAN_TIDAK_VALID');

        $this->postJson('/api/v1/customer/email/verify', $params)
            ->assertOk()
            ->assertJsonPath('data.email_verified', true);
        $this->assertNotNull($account->refresh()->email_verified_at);

        // Lewat 24 jam: kedaluwarsa.
        $this->travel(25)->hours();
        $this->postJson('/api/v1/customer/email/verify', $params)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'TAUTAN_KEDALUWARSA');
        $this->travelBack();

        // Setelah ganti email, tautan lama tidak memverifikasi email baru.
        $this->withToken($token)->putJson('/api/v1/customer/me/email', ['email' => 'baru@example.com', 'current_password' => 'rahasia123'])
            ->assertOk()
            ->assertJsonPath('data.email', 'baru@example.com')
            ->assertJsonPath('data.email_verified', false);

        $this->postJson('/api/v1/customer/email/verify', $params)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'TAUTAN_TIDAK_VALID');
        $this->assertNull($account->refresh()->email_verified_at);
    }

    public function test_resend_verification_is_limited_to_three_per_hour(): void
    {
        Notification::fake();
        $token = $this->register('budi@example.com');

        foreach (range(1, 3) as $i) {
            $this->withToken($token)->postJson('/api/v1/customer/email/resend')->assertOk();
        }

        $this->withToken($token)->postJson('/api/v1/customer/email/resend')
            ->assertStatus(429)
            ->assertJsonPath('code', 'TERLALU_BANYAK_PERMINTAAN');

        // 1 saat daftar + 3 kirim ulang.
        Notification::assertSentToTimes(CustomerAccount::query()->firstOrFail(), CustomerVerifyEmail::class, 4);
    }

    public function test_forgot_and_reset_password(): void
    {
        Notification::fake();
        $account = $this->account(['email' => 'budi@example.com', 'password' => 'sandi-lama-1']);
        $oldToken = $account->createToken('lama')->plainTextToken;

        $message = $this->postJson('/api/v1/customer/password/forgot', ['email' => 'tidak-ada@example.com'])
            ->assertOk()
            ->json('message');

        $this->postJson('/api/v1/customer/password/forgot', ['email' => 'BUDI@example.com'])
            ->assertOk()
            ->assertJsonPath('message', $message);

        $url = $this->sentUrl($account, CustomerResetPassword::class);
        $this->assertStringContainsString('/akun/reset-sandi?token=', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $params);

        $this->postJson('/api/v1/customer/password/reset', [
            'email' => 'budi@example.com', 'token' => 'salah', 'password' => 'sandi-baru-1', 'password_confirmation' => 'sandi-baru-1',
        ])->assertUnprocessable()->assertJsonPath('code', 'TOKEN_RESET_TIDAK_VALID');

        $this->postJson('/api/v1/customer/password/reset', [
            'email' => $params['email'], 'token' => $params['token'], 'password' => 'sandi-baru-1', 'password_confirmation' => 'sandi-baru-1',
        ])->assertOk();

        // Semua token lama dicabut; kata sandi baru berlaku; email terbukti milik pelanggan.
        $this->assertSame(0, $account->tokens()->count());
        $this->withToken($oldToken)->getJson('/api/v1/customer/me')->assertUnauthorized();
        $this->postJson('/api/v1/customer/login', ['email' => 'budi@example.com', 'password' => 'sandi-baru-1'])->assertOk();
        $this->assertNotNull($account->refresh()->email_verified_at);
    }

    // --- Pemisahan token staf dan pelanggan ----------------------------------------------------

    public function test_customer_tokens_are_rejected_on_staff_routes_and_vice_versa(): void
    {
        $token = $this->account()->createToken('toko-online')->plainTextToken;
        $product = $this->product();

        foreach ([
            ['GET', '/api/v1/me'],
            ['POST', '/api/v1/auth/logout'],
            ['GET', '/api/v1/pos/summary'],
            ['GET', '/api/v1/customers'],
            ['GET', '/api/v1/store'],
            ['GET', '/api/v1/barcode/123'],
            ['GET', '/api/v1/sync/catalog'],
            ['GET', "/api/v1/products/{$product->id}/edit"],
            ['PATCH', "/api/v1/products/{$product->id}"],
        ] as [$method, $uri]) {
            $this->app['auth']->forgetGuards();
            $this->withToken($token)->json($method, $uri)
                ->assertForbidden()
                ->assertJsonPath('code', 'AKSES_DITOLAK');
        }

        $staff = User::query()->create(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'password', 'role' => 'owner']);
        $staffToken = $staff->createToken('hp')->plainTextToken;

        foreach (['/api/v1/customer/me', '/api/v1/customer/cart', '/api/v1/customer/addresses'] as $uri) {
            $this->app['auth']->forgetGuards();
            $this->withToken($staffToken)->getJson($uri)
                ->assertForbidden()
                ->assertJsonPath('code', 'AKSES_DITOLAK');
        }
    }

    public function test_inactive_account_is_rejected_everywhere_and_its_tokens_revoked(): void
    {
        $account = $this->account(['email' => 'budi@example.com', 'password' => 'rahasia123']);
        $token = $account->createToken('toko-online')->plainTextToken;
        $account->update(['is_active' => false]);

        $this->withToken($token)->getJson('/api/v1/customer/me')
            ->assertForbidden()
            ->assertJsonPath('code', 'AKUN_NONAKTIF');
        $this->assertSame(0, $account->tokens()->count());

        $this->postJson('/api/v1/customer/login', ['email' => 'budi@example.com', 'password' => 'rahasia123'])
            ->assertForbidden()
            ->assertJsonPath('code', 'AKUN_NONAKTIF');
    }

    // --- Google --------------------------------------------------------------------------------

    public function test_google_creates_account_then_logs_in_with_same_sub(): void
    {
        $first = $this->postJson('/api/v1/customer/auth/google', ['id_token' => $this->googleToken()])
            ->assertCreated()
            ->assertJsonPath('data.is_new', true)
            ->assertJsonPath('data.account.email', 'budi@gmail.com')
            ->assertJsonPath('data.account.email_verified', true)
            ->assertJsonPath('data.account.google_linked', true)
            ->assertJsonPath('data.account.has_password', false)
            ->assertJsonPath('data.account.name', 'Budi Google');

        // Email di Google berubah: tetap akun yang sama (dicocokkan dari sub).
        $this->postJson('/api/v1/customer/auth/google', ['id_token' => $this->googleToken(['email' => 'budi.baru@gmail.com'])])
            ->assertOk()
            ->assertJsonPath('data.is_new', false)
            ->assertJsonPath('data.account.id', $first->json('data.account.id'));

        $this->assertSame(1, CustomerAccount::query()->count());
    }

    public function test_google_links_to_verified_email_but_refuses_unverified_email(): void
    {
        $verified = $this->account(['email' => 'budi@gmail.com', 'email_verified_at' => now(), 'password' => 'rahasia123']);

        $this->postJson('/api/v1/customer/auth/google', ['id_token' => $this->googleToken()])
            ->assertOk()
            ->assertJsonPath('data.is_new', false)
            ->assertJsonPath('data.account.id', $verified->id)
            ->assertJsonPath('data.account.google_linked', true);
        $this->assertSame('g-123', $verified->refresh()->google_id);

        // Orang lain mendaftarkan email korban tanpa verifikasi: Google tidak boleh masuk ke akun itu.
        $this->account(['email' => 'korban@gmail.com', 'password' => 'punya-penyerang']);

        $this->postJson('/api/v1/customer/auth/google', ['id_token' => $this->googleToken(['sub' => 'g-999', 'email' => 'korban@gmail.com'])])
            ->assertStatus(409)
            ->assertJsonPath('code', 'EMAIL_PERLU_MASUK_DULU');
        $this->assertNull(CustomerAccount::query()->where('email', 'korban@gmail.com')->value('google_id'));
    }

    public function test_invalid_google_tokens_are_rejected(): void
    {
        $tampered = explode('.', $this->googleToken());
        $tampered[1] = rtrim(strtr(base64_encode(json_encode(['sub' => 'penyusup', 'email' => 'x@gmail.com', 'email_verified' => true, 'aud' => self::GOOGLE_CLIENT, 'iss' => 'accounts.google.com', 'exp' => time() + 60])), '+/', '-_'), '=');

        foreach ([
            'tanda tangan tidak cocok' => implode('.', $tampered),
            'aud lain' => $this->googleToken(['aud' => 'aplikasi-lain']),
            'iss lain' => $this->googleToken(['iss' => 'https://evil.example']),
            'kedaluwarsa' => $this->googleToken(['exp' => time() - 3600]),
            'email belum diverifikasi Google' => $this->googleToken(['email_verified' => false]),
            'kid tidak dikenal' => $this->googleToken([], 'kid-lain'),
            'bukan JWT' => 'bukan-token',
        ] as $token) {
            $this->postJson('/api/v1/customer/auth/google', ['id_token' => $token])
                ->assertUnauthorized()
                ->assertJsonPath('code', 'GOOGLE_TOKEN_TIDAK_VALID');
        }

        $this->assertSame(0, CustomerAccount::query()->count());

        config(['services.google.client_id' => null]);
        $this->postJson('/api/v1/customer/auth/google', ['id_token' => $this->googleToken()])
            ->assertStatus(503)
            ->assertJsonPath('code', 'GOOGLE_BELUM_TERSEDIA');
    }

    // --- OTP WhatsApp --------------------------------------------------------------------------

    public function test_otp_login_creates_account_after_asking_for_name(): void
    {
        $this->postJson('/api/v1/customer/otp/request', ['phone' => '0812-3456-7890', 'purpose' => 'login'])
            ->assertOk()
            ->assertJsonPath('data.phone', '6281234567890')
            ->assertJsonPath('data.expires_in', 300);

        [$phone, $message] = $this->whatsapp->sent[0];
        $this->assertSame('6281234567890', $phone);
        $this->assertMatchesRegularExpression('/^Kode masuk MIR Pakan Ternak: \d{6}\. Berlaku 5 menit\. Jangan berikan kode ini ke siapa pun\.$/', $message);
        $code = $this->whatsapp->lastCode();

        // Kode tidak disimpan polos.
        $stored = CustomerOtp::query()->firstOrFail();
        $this->assertNotSame($code, $stored->code_hash);
        $this->assertStringNotContainsString($code, $stored->code_hash);

        // Nomor baru tanpa nama: kode belum terpakai.
        $this->postJson('/api/v1/customer/otp/verify', ['phone' => '+62 812 3456 7890', 'code' => $code])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'NAMA_DIPERLUKAN');

        $this->postJson('/api/v1/customer/otp/verify', ['phone' => '081234567890', 'code' => $code, 'name' => 'Pak Darto'])
            ->assertCreated()
            ->assertJsonPath('data.is_new', true)
            ->assertJsonPath('data.account.phone', '6281234567890')
            ->assertJsonPath('data.account.phone_verified', true)
            ->assertJsonPath('data.account.email', null);

        // Sekali pakai.
        $this->postJson('/api/v1/customer/otp/verify', ['phone' => '081234567890', 'code' => $code])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'OTP_KEDALUWARSA');

        // Nomor sudah terdaftar: masuk ke akun yang sama.
        $this->travel(2)->minutes();
        $this->postJson('/api/v1/customer/otp/request', ['phone' => '081234567890', 'purpose' => 'login'])->assertOk();
        $this->postJson('/api/v1/customer/otp/verify', ['phone' => '081234567890', 'code' => $this->whatsapp->lastCode()])
            ->assertOk()
            ->assertJsonPath('data.is_new', false);

        $this->assertSame(1, CustomerAccount::query()->count());
    }

    public function test_verified_phone_links_account_to_store_customer_with_same_number(): void
    {
        $customer = Customer::query()->create(['name' => 'Pak Darto', 'phone' => '0812-3456-7890']);

        // Login OTP dengan nomor Pelanggan toko: akun baru langsung tertaut.
        $this->postJson('/api/v1/customer/otp/request', ['phone' => '081234567890', 'purpose' => 'login'])->assertOk();
        $this->postJson('/api/v1/customer/otp/verify', ['phone' => '081234567890', 'code' => $this->whatsapp->lastCode(), 'name' => 'Darto'])
            ->assertCreated()
            ->assertJsonPath('data.account.is_member', true);
        $this->assertSame($customer->id, CustomerAccount::query()->where('phone', '6281234567890')->value('customer_id'));

        // Pelanggan yang sudah ditautkan admin ke akun lain tidak ditautkan lagi.
        $budi = Customer::query()->create(['name' => 'Pak Budi', 'phone' => '081377778888']);
        $this->account(['email' => 'budi@example.com'])->forceFill(['customer_id' => $budi->id])->save();
        $budiPhone = $this->account(['phone' => '6281377778888', 'phone_verified_at' => now()]);
        $this->assertFalse(app(CustomerAccountService::class)->linkCustomerByVerifiedPhone($budiPhone));
        $this->assertNull($budiPhone->fresh()->customer_id);

        // Pelanggan nonaktif tidak ditautkan.
        $inactive = Customer::query()->create(['name' => 'Bu Sri', 'phone' => '081311112222', 'is_active' => false]);
        $sri = $this->account(['phone' => '6281311112222', 'phone_verified_at' => now()]);
        $this->assertFalse(app(CustomerAccountService::class)->linkCustomerByVerifiedPhone($sri));
        $this->assertNull($sri->fresh()->customer_id);

        // Nomor belum terverifikasi tidak ditautkan; setelah diverifikasi lewat profil, tertaut.
        $inactive->update(['is_active' => true]);
        $sri->update(['phone_verified_at' => null]);
        $this->assertFalse(app(CustomerAccountService::class)->linkCustomerByVerifiedPhone($sri));

        $token = $sri->createToken(CustomerAccount::TOKEN_NAME)->plainTextToken;
        $this->travel(2)->minutes();
        $this->withToken($token)->postJson('/api/v1/customer/me/phone/request', ['phone' => '081311112222'])->assertOk();
        $this->withToken($token)->postJson('/api/v1/customer/me/phone/verify', ['phone' => '081311112222', 'code' => $this->whatsapp->lastCode()])
            ->assertOk()
            ->assertJsonPath('data.is_member', true);
        $this->assertSame($inactive->id, $sri->fresh()->customer_id);
    }

    public function test_otp_wrong_code_attempts_expiry_and_replacement(): void
    {
        $this->postJson('/api/v1/customer/otp/request', ['phone' => '081234567890', 'purpose' => 'login'])->assertOk();
        $code = $this->whatsapp->lastCode();
        $wrong = $code === '000000' ? '111111' : '000000';

        foreach ([4, 3, 2, 1, 0] as $remaining) {
            $this->postJson('/api/v1/customer/otp/verify', ['phone' => '081234567890', 'code' => $wrong, 'name' => 'Ani'])
                ->assertUnprocessable()
                ->assertJsonPath('code', 'OTP_SALAH')
                ->assertJsonPath('details.remaining_attempts', $remaining);
        }

        // Percobaan habis: kode benar pun ditolak.
        $this->postJson('/api/v1/customer/otp/verify', ['phone' => '081234567890', 'code' => $code, 'name' => 'Ani'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'OTP_KEDALUWARSA');

        // Kode baru membatalkan kode lama.
        $this->travel(61)->seconds();
        $this->postJson('/api/v1/customer/otp/request', ['phone' => '081234567890', 'purpose' => 'login'])->assertOk();
        $first = $this->whatsapp->lastCode();
        $this->travel(61)->seconds();
        $this->postJson('/api/v1/customer/otp/request', ['phone' => '081234567890', 'purpose' => 'login'])->assertOk();
        $second = $this->whatsapp->lastCode();

        if ($first !== $second) {
            $this->postJson('/api/v1/customer/otp/verify', ['phone' => '081234567890', 'code' => $first, 'name' => 'Ani'])
                ->assertUnprocessable()
                ->assertJsonPath('code', 'OTP_SALAH');
        }

        // Lewat 5 menit: kedaluwarsa.
        $this->travel(6)->minutes();
        $this->postJson('/api/v1/customer/otp/verify', ['phone' => '081234567890', 'code' => $second, 'name' => 'Ani'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'OTP_KEDALUWARSA');

        $this->assertSame(0, CustomerAccount::query()->count());
    }

    public function test_otp_requests_are_rate_limited_per_phone(): void
    {
        $this->postJson('/api/v1/customer/otp/request', ['phone' => '081234567890', 'purpose' => 'login'])->assertOk();

        $this->postJson('/api/v1/customer/otp/request', ['phone' => '081234567890', 'purpose' => 'login'])
            ->assertStatus(429)
            ->assertJsonPath('code', 'OTP_TERLALU_SERING')
            ->assertHeader('Retry-After')
            ->assertJson(fn ($json) => $json->where('details.retry_after', fn ($s) => $s > 0 && $s <= 60)->etc());

        // Nomor lain tidak ikut terkena.
        $this->postJson('/api/v1/customer/otp/request', ['phone' => '081299998888', 'purpose' => 'login'])->assertOk();

        // 5 per jam per nomor.
        foreach (range(2, 5) as $i) {
            $this->travel(61)->seconds();
            $this->postJson('/api/v1/customer/otp/request', ['phone' => '081234567890', 'purpose' => 'login'])->assertOk();
        }

        $this->travel(61)->seconds();
        $this->postJson('/api/v1/customer/otp/request', ['phone' => '081234567890', 'purpose' => 'login'])
            ->assertStatus(429)
            ->assertJsonPath('code', 'OTP_TERLALU_SERING');

        $this->postJson('/api/v1/customer/otp/request', ['phone' => '12345', 'purpose' => 'login'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone']);
    }

    public function test_otp_is_unavailable_without_a_whatsapp_provider(): void
    {
        // Kembali ke binding asli (bukan pengirim palsu).
        $this->app->forgetInstance(WhatsAppSender::class);

        // Driver `log` hanya untuk lokal: di produksi kode OTP tidak boleh tertulis polos di log.
        config(['services.whatsapp.driver' => 'log']);
        $this->assertTrue(app(WhatsAppSender::class)->available());
        $this->app['env'] = 'production';
        $this->assertFalse(app(WhatsAppSender::class)->available());
        $this->app['env'] = 'testing';

        config(['services.whatsapp.driver' => null]);

        $this->postJson('/api/v1/customer/otp/request', ['phone' => '081234567890', 'purpose' => 'login'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'OTP_BELUM_TERSEDIA');
    }

    // --- IP pengunjung lewat server toko online ------------------------------------------------

    public function test_login_limit_uses_visitor_ip_only_with_a_valid_storefront_key(): void
    {
        config(['services.storefront.key' => 'kunci-rahasia']);
        $this->account(['email' => 'budi@example.com', 'password' => 'rahasia123']);
        $attempt = fn (array $headers) => $this->withHeaders($headers)
            ->postJson('/api/v1/customer/login', ['email' => 'budi@example.com', 'password' => 'salah-terus']);

        $visitorA = ['X-Storefront-Key' => 'kunci-rahasia', 'X-Client-IP' => '203.0.113.10'];
        $visitorB = ['X-Storefront-Key' => 'kunci-rahasia', 'X-Client-IP' => '203.0.113.20'];

        foreach (range(1, 10) as $i) {
            $attempt($visitorA)->assertUnauthorized();
        }

        $attempt($visitorA)->assertStatus(429);
        // Pengunjung lain dari server toko online yang sama tidak ikut terkunci.
        $attempt($visitorB)->assertUnauthorized();

        // Tanpa kunci yang benar, X-Client-IP diabaikan: berganti header tidak membuka kunci.
        foreach (range(1, 10) as $i) {
            $attempt(['X-Storefront-Key' => 'tebakan', 'X-Client-IP' => "198.51.100.{$i}"])->assertUnauthorized();
        }

        $attempt(['X-Client-IP' => '198.51.100.99'])->assertStatus(429);
    }

    // --- Cara masuk di profil ------------------------------------------------------------------

    public function test_login_methods_can_be_added_but_the_last_one_cannot_be_removed(): void
    {
        $google = $this->postJson('/api/v1/customer/auth/google', ['id_token' => $this->googleToken()])->assertCreated();
        $token = $google->json('data.token');

        $this->withToken($token)->deleteJson('/api/v1/customer/me/google')
            ->assertUnprocessable()
            ->assertJsonPath('code', 'CARA_MASUK_TERAKHIR');

        // Nomor yang sudah dipakai akun lain ditolak sebelum kode dikirim.
        $this->account(['phone' => '6281299998888', 'phone_verified_at' => now()]);
        $this->withToken($token)->postJson('/api/v1/customer/me/phone/request', ['phone' => '081299998888'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'HP_SUDAH_TERDAFTAR');

        $this->withToken($token)->postJson('/api/v1/customer/me/phone/request', ['phone' => '081234567890'])->assertOk();
        $this->assertStringStartsWith('Kode verifikasi nomor HP', $this->whatsapp->sent[0][1]);

        // Kode untuk ganti nomor tidak bisa dipakai untuk masuk.
        $this->postJson('/api/v1/customer/otp/verify', ['phone' => '081234567890', 'code' => $this->whatsapp->lastCode(), 'name' => 'Penyusup'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'OTP_KEDALUWARSA');

        $this->withToken($token)->postJson('/api/v1/customer/me/phone/verify', ['phone' => '081234567890', 'code' => $this->whatsapp->lastCode()])
            ->assertOk()
            ->assertJsonPath('data.phone', '6281234567890')
            ->assertJsonPath('data.phone_verified', true);

        $this->withToken($token)->deleteJson('/api/v1/customer/me/google')
            ->assertOk()
            ->assertJsonPath('data.google_linked', false);

        // Akun Google yang sudah tertaut ke akun lain tidak bisa ditautkan.
        $this->account(['email' => 'lain@example.com', 'google_id' => 'g-lain']);
        $this->withToken($token)->postJson('/api/v1/customer/me/google', ['id_token' => $this->googleToken(['sub' => 'g-lain'])])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'GOOGLE_SUDAH_TERTAUT');

        $this->withToken($token)->postJson('/api/v1/customer/me/google', ['id_token' => $this->googleToken()])
            ->assertOk()
            ->assertJsonPath('data.google_linked', true);
    }

    public function test_password_can_be_created_then_changed_and_other_sessions_are_revoked(): void
    {
        $account = $this->account(['email' => 'budi@example.com', 'email_verified_at' => now(), 'google_id' => 'g-1']);
        $current = $account->createToken('toko-online')->plainTextToken;
        $other = $account->createToken('toko-online')->plainTextToken;

        // Belum punya kata sandi: current_password tidak diminta.
        $this->withToken($current)->putJson('/api/v1/customer/me/password', ['password' => 'sandi-baru-1', 'password_confirmation' => 'sandi-baru-1'])
            ->assertOk()
            ->assertJsonPath('data.has_password', true);

        $this->assertSame(1, $account->tokens()->count());
        $this->app['auth']->forgetGuards();
        $this->withToken($other)->getJson('/api/v1/customer/me')->assertUnauthorized();
        $this->app['auth']->forgetGuards();

        $this->withToken($current)->putJson('/api/v1/customer/me/password', ['password' => 'sandi-baru-2', 'password_confirmation' => 'sandi-baru-2'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['current_password']);

        $this->withToken($current)->putJson('/api/v1/customer/me/password', [
            'current_password' => 'sandi-baru-1', 'password' => 'sandi-baru-2', 'password_confirmation' => 'sandi-baru-2',
        ])->assertOk();

        $this->postJson('/api/v1/customer/login', ['email' => 'budi@example.com', 'password' => 'sandi-baru-2'])->assertOk();
    }

    public function test_email_change_requires_password_and_rejects_taken_email(): void
    {
        Notification::fake();
        $token = $this->register('budi@example.com');
        $this->account(['email' => 'dipakai@example.com']);

        $this->withToken($token)->putJson('/api/v1/customer/me/email', ['email' => 'baru@example.com', 'current_password' => 'salah'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['current_password']);

        $this->withToken($token)->putJson('/api/v1/customer/me/email', ['email' => 'Dipakai@example.com', 'current_password' => 'rahasia123'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'EMAIL_SUDAH_TERDAFTAR');

        $this->withToken($token)->putJson('/api/v1/customer/me/email', ['email' => 'baru@example.com', 'current_password' => 'rahasia123'])
            ->assertOk();

        $account = CustomerAccount::query()->where('email', 'baru@example.com')->firstOrFail();
        Notification::assertSentToTimes($account, CustomerVerifyEmail::class, 2);

        $log = AuditLog::query()->where('subject_type', 'customer_account')->where('action', 'updated')->latest('id')->firstOrFail();
        $this->assertSame(['budi@example.com', 'baru@example.com'], $log->changes['email']);
        $this->assertSame($account->id, $log->context['customer_account_id']);
        $this->assertNull($log->user_id);
    }

    public function test_account_deletion_removes_personal_data_and_frees_the_email(): void
    {
        Notification::fake();
        $token = $this->register('budi@example.com');
        $account = CustomerAccount::findByEmail('budi@example.com');
        $customer = Customer::query()->create(['name' => 'Budi Toko', 'phone' => '081234567890', 'is_active' => true]);
        $account->forceFill([
            'phone' => '6281234567890', 'phone_verified_at' => now(), 'google_id' => 'google-budi', 'customer_id' => $customer->id,
        ])->saveQuietly();
        DB::table('customer_password_reset_tokens')->insert(['email' => 'budi@example.com', 'token' => 'x', 'created_at' => now()]);
        // OTP login tidak terikat akun, hanya nomor HP.
        CustomerOtp::query()->create(['phone' => '6281234567890', 'code_hash' => 'x', 'purpose' => 'login', 'expires_at' => now()]);

        $this->withToken($token)->postJson('/api/v1/customer/addresses', $this->addressData())->assertCreated();
        $this->withToken($token)->putJson('/api/v1/customer/cart', ['items' => [['product_id' => $this->product()->id, 'quantity' => 1]]])->assertOk();

        $this->withToken($token)->deleteJson('/api/v1/customer/me', ['current_password' => 'salah'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['current_password']);

        $lastAuditId = (int) AuditLog::query()->max('id');
        $this->withToken($token)->deleteJson('/api/v1/customer/me', ['current_password' => 'rahasia123'])
            ->assertOk()
            ->assertExactJson(['message' => 'Akun sudah dihapus.']);

        $this->assertSoftDeleted('customer_accounts', ['id' => $account->id]);
        $this->assertScrubbed($account->id);
        $this->assertDatabaseCount('customer_password_reset_tokens', 0);
        $this->assertDatabaseCount('customer_otps', 0);
        $this->assertNotNull($customer->fresh());

        // Penghapusan tercatat, tanpa nama, email, atau HP.
        $logs = AuditLog::query()->where('id', '>', $lastAuditId)->get();
        $this->assertSame(['deleted'], $logs->pluck('action')->all());
        $this->assertSame("Akun dihapus (#{$account->id})", $logs[0]->subject_label);
        $this->assertDoesNotMatchRegularExpression('/budi|81234567890/i', $logs->toJson());

        $this->assertSame(0, CustomerAddress::query()->count());
        $this->assertDatabaseCount('customer_cart_items', 0);
        $this->assertDatabaseCount('personal_access_tokens', 0);

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/customer/me')->assertUnauthorized();

        // Email dan nomor HP bisa dipakai mendaftar lagi.
        $this->register('budi@example.com');
        CustomerAccount::findByEmail('budi@example.com')->update(['phone' => '6281234567890']);
    }

    public function test_failed_account_deletion_changes_nothing(): void
    {
        $account = $this->account(['email' => 'gagal@example.com', 'phone' => '6281234567890']);
        $account->addresses()->create($this->addressData());
        $account->createToken('toko-online');
        $before = DB::table('customer_accounts')->find($account->id);

        CustomerAccount::deleted(fn () => throw new \RuntimeException('gagal di tengah jalan'));

        try {
            app(CustomerAccountService::class)->delete($account);
            $this->fail('Penghapusan seharusnya gagal.');
        } catch (\RuntimeException $e) {
            $this->assertSame('gagal di tengah jalan', $e->getMessage());
        }

        $this->assertEquals($before, DB::table('customer_accounts')->find($account->id));
        $this->assertDatabaseCount('customer_addresses', 1);
        $this->assertDatabaseCount('personal_access_tokens', 1);
        $this->assertSame(0, AuditLog::query()->where('action', 'deleted')->count());
    }

    public function test_scrub_command_empties_previously_deleted_accounts_only(): void
    {
        $old = $this->account(['email' => 'lama@example.com', 'phone' => '6281234567890', 'google_id' => 'g-lama']);
        DB::table('customer_accounts')->where('id', $old->id)->update(['deleted_at' => now()]);

        // Pemilik email dan nomor yang sama sudah mendaftar lagi: akun aktifnya tidak boleh terganggu.
        $active = $this->account(['email' => 'lama@example.com', 'phone' => '6281234567890', 'phone_verified_at' => now()]);
        DB::table('customer_password_reset_tokens')->insert(['email' => 'lama@example.com', 'token' => 'x', 'created_at' => now()]);
        CustomerOtp::query()->create(['phone' => '6281234567890', 'code_hash' => 'x', 'purpose' => 'login', 'expires_at' => now()]);
        $activeBefore = DB::table('customer_accounts')->find($active->id);
        $audits = AuditLog::query()->count();

        $this->artisan('customer-accounts:scrub-deleted', ['--dry-run' => true])
            ->expectsOutputToContain('1 akun terhapus')
            ->doesntExpectOutputToContain('lama@example.com')
            ->assertSuccessful();
        $this->assertSame('lama@example.com', DB::table('customer_accounts')->find($old->id)->email);

        $this->artisan('customer-accounts:scrub-deleted')
            ->expectsOutputToContain('1 akun terhapus')
            ->doesntExpectOutputToContain('lama@example.com')
            ->doesntExpectOutputToContain('81234567890')
            ->assertSuccessful();

        $this->assertScrubbed($old->id);
        $this->assertEquals($activeBefore, DB::table('customer_accounts')->find($active->id));
        $this->assertDatabaseCount('customer_password_reset_tokens', 1);
        $this->assertDatabaseCount('customer_otps', 1);
        $this->assertSame($audits, AuditLog::query()->count());

        $this->artisan('customer-accounts:scrub-deleted')->expectsOutputToContain('Tidak ada akun terhapus')->assertSuccessful();
    }

    public function test_register_records_consent_with_server_time_when_sent(): void
    {
        Notification::fake();
        $this->freezeSecond();
        $body = ['name' => 'Budi', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123'];

        $this->postJson('/api/v1/customer/register', $body + [
            'email' => 'setuju@example.com', 'terms_version' => '2026-12-11', 'age_confirmed' => true,
            'terms_accepted_at' => '2000-01-01', 'age_confirmed_at' => '2000-01-01',
        ])->assertCreated();

        $account = CustomerAccount::findByEmail('setuju@example.com');
        $this->assertSame('2026-12-11', $account->terms_version);
        $this->assertTrue($account->terms_accepted_at->equalTo(now()));
        $this->assertTrue($account->age_confirmed_at->equalTo(now()));

        // Toko online versi lama belum mengirim keduanya; false juga tidak dianggap konfirmasi.
        foreach (['lama@example.com' => [], 'tidak@example.com' => ['age_confirmed' => false]] as $email => $extra) {
            $this->postJson('/api/v1/customer/register', $body + ['email' => $email] + $extra)->assertCreated();
            $account = CustomerAccount::findByEmail($email);
            $this->assertNull($account->terms_version);
            $this->assertNull($account->terms_accepted_at);
            $this->assertNull($account->age_confirmed_at);
        }
    }

    private function assertScrubbed(int $accountId): void
    {
        $row = (array) DB::table('customer_accounts')->find($accountId);

        $this->assertSame('Akun dihapus', $row['name']);
        $this->assertFalse((bool) $row['is_active']);
        $this->assertNotNull($row['deleted_at']);

        foreach (['email', 'email_verified_at', 'phone', 'phone_verified_at', 'password', 'remember_token', 'google_id', 'customer_id', 'last_login_at'] as $column) {
            $this->assertNull($row[$column], "Kolom {$column} belum kosong.");
        }
    }

    public function test_otp_only_account_is_deleted_with_an_otp_code(): void
    {
        $account = $this->account(['phone' => '6281234567890', 'phone_verified_at' => now()]);
        $token = $account->createToken('toko-online')->plainTextToken;

        $this->withToken($token)->deleteJson('/api/v1/customer/me')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['otp_code']);

        $this->withToken($token)->postJson('/api/v1/customer/me/delete-otp')->assertOk();
        $this->assertStringContainsString('MENGHAPUS', $this->whatsapp->sent[0][1]);

        $this->withToken($token)->deleteJson('/api/v1/customer/me', ['otp_code' => $this->whatsapp->lastCode()])->assertOk();
        $this->assertSoftDeleted($account);
    }

    // --- Buku alamat ---------------------------------------------------------------------------

    public function test_address_book(): void
    {
        $account = $this->account();
        $token = $account->createToken('toko-online')->plainTextToken;

        $home = $this->withToken($token)->postJson('/api/v1/customer/addresses', $this->addressData(['phone' => '0812-3456-7890']))
            ->assertCreated()
            ->assertJsonPath('data.is_default', true)
            ->assertJsonPath('data.phone', '6281234567890')
            ->json('data.id');

        $office = $this->withToken($token)->postJson('/api/v1/customer/addresses', $this->addressData(['label' => 'Kantor']))
            ->assertCreated()
            ->assertJsonPath('data.is_default', false)
            ->json('data.id');

        $this->withToken($token)->postJson("/api/v1/customer/addresses/{$office}/default")
            ->assertOk()
            ->assertJsonPath('data.0.id', $office)
            ->assertJsonPath('data.0.is_default', true)
            ->assertJsonPath('data.1.is_default', false);

        $this->withToken($token)->patchJson("/api/v1/customer/addresses/{$home}", ['notes' => 'Pagar hijau', 'latitude' => -7.33, 'longitude' => 110.5])
            ->assertOk()
            ->assertJsonPath('data.notes', 'Pagar hijau')
            ->assertJsonPath('data.latitude', -7.33)
            ->assertJsonPath('data.label', 'Rumah');

        $this->withToken($token)->postJson('/api/v1/customer/addresses', ['label' => 'Kurang'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['recipient_name', 'phone', 'address_line', 'city']);

        // Alamat utama dihapus: alamat terbaru yang tersisa menjadi utama.
        $kandang = $this->withToken($token)->postJson('/api/v1/customer/addresses', $this->addressData(['label' => 'Kandang']))->json('data.id');
        $this->withToken($token)->deleteJson("/api/v1/customer/addresses/{$office}")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $kandang)
            ->assertJsonPath('data.0.is_default', true);

        // Alamat milik akun lain: 404, bukan 403.
        $otherToken = $this->account(['email' => 'lain@example.com'])->createToken('toko-online')->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($otherToken)->patchJson("/api/v1/customer/addresses/{$home}", ['label' => 'Curian'])
            ->assertNotFound()
            ->assertJsonPath('code', 'TIDAK_DITEMUKAN');
        $this->withToken($otherToken)->deleteJson("/api/v1/customer/addresses/{$home}")->assertNotFound();
        $this->withToken($otherToken)->getJson('/api/v1/customer/addresses')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_address_book_is_limited_to_ten(): void
    {
        $token = $this->account()->createToken('toko-online')->plainTextToken;

        foreach (range(1, 10) as $i) {
            $this->withToken($token)->postJson('/api/v1/customer/addresses', $this->addressData(['label' => "Alamat {$i}"]))->assertCreated();
        }

        $this->withToken($token)->postJson('/api/v1/customer/addresses', $this->addressData())
            ->assertUnprocessable()
            ->assertJsonPath('code', 'ALAMAT_PENUH');

        $this->assertSame(1, CustomerAddress::query()->where('is_default', true)->count());
    }

    // --- Keranjang -----------------------------------------------------------------------------

    public function test_cart_replace_merge_and_unavailable_products(): void
    {
        $token = $this->account()->createToken('toko-online')->plainTextToken;
        $pakan = $this->product('Pakan Ayam');
        $vitamin = $this->product('Vitamin');
        $inactive = $this->product('Nonaktif', ['is_active' => false]);
        $deleted = $this->product('Terhapus');
        $deleted->delete();

        $this->withToken($token)->putJson('/api/v1/customer/cart', ['items' => [
            ['product_id' => $pakan->id, 'quantity' => 2],
            ['product_id' => $inactive->id, 'quantity' => 1],
            ['product_id' => $deleted->id, 'quantity' => 1],
            ['product_id' => 999999, 'quantity' => 1],
        ]])->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.product.id', $pakan->id)
            ->assertJsonPath('data.items.0.product.price', 10000)
            ->assertJsonPath('data.items.0.quantity', 2)
            ->assertJsonMissingPath('data.items.0.product.cost_price')
            ->assertJsonPath('data.removed', [
                ['product_id' => $inactive->id, 'reason' => 'nonaktif'],
                ['product_id' => $deleted->id, 'reason' => 'dihapus'],
                ['product_id' => 999999, 'reason' => 'tidak_ditemukan'],
            ]);

        // Keranjang tamu digabung: jumlah dijumlahkan, maksimal 99.
        $this->withToken($token)->postJson('/api/v1/customer/cart/merge', ['items' => [
            ['product_id' => $pakan->id, 'quantity' => 98],
            ['product_id' => $vitamin->id, 'quantity' => 3],
        ]])->assertOk()
            ->assertJsonPath('data.items.0.quantity', 99)
            ->assertJsonPath('data.items.1.product.id', $vitamin->id)
            ->assertJsonPath('data.items.1.quantity', 3)
            ->assertJsonPath('data.removed', []);

        // Harga terbaru dari server; produk yang dinonaktifkan dikeluarkan saat keranjang dibuka.
        $pakan->update(['price' => 12500]);
        $vitamin->update(['is_active' => false]);

        $this->withToken($token)->getJson('/api/v1/customer/cart')
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.product.price', 12500)
            ->assertJsonPath('data.removed', [['product_id' => $vitamin->id, 'reason' => 'nonaktif']]);
        $this->assertDatabaseCount('customer_cart_items', 1);

        $this->withToken($token)->putJson('/api/v1/customer/cart', ['items' => [
            ['product_id' => $pakan->id, 'quantity' => 100],
            ['product_id' => $pakan->id, 'quantity' => 1],
        ]])->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.quantity', 'items.0.product_id']);

        $this->withToken($token)->putJson('/api/v1/customer/cart', ['items' => []])
            ->assertOk()
            ->assertJsonCount(0, 'data.items');
    }

    // --- Dashboard admin -----------------------------------------------------------------------

    public function test_admin_links_account_to_store_customer_and_deactivates_it(): void
    {
        $admin = User::query()->create(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'admin']);
        $customer = Customer::query()->create(['name' => 'Pak Darto', 'phone' => '081234567890']);
        $account = $this->account(['email' => 'darto@example.com']);
        $account->createToken('toko-online');

        $this->actingAs($admin);

        Livewire::test(ManageCustomerAccounts::class)
            ->assertCanSeeTableRecords([$account])
            ->callTableAction('link', $account, data: ['customer_id' => $customer->id])
            ->assertHasNoTableActionErrors();

        $this->assertSame($customer->id, $account->refresh()->customer_id);
        $this->assertTrue($account->toApi()['is_member']);

        $log = AuditLog::query()->where('subject_type', 'customer_account')->where('subject_id', $account->id)->latest('id')->firstOrFail();
        $this->assertSame($admin->id, $log->user_id);
        $this->assertSame([null, $customer->id], $log->changes['customer_id']);

        Livewire::test(ManageCustomerAccounts::class)->callTableAction('toggleActive', $account);

        $this->assertFalse($account->refresh()->is_active);
        $this->assertSame(0, $account->tokens()->count());
    }

    // --- Helpers -------------------------------------------------------------------------------

    private function account(array $attributes = []): CustomerAccount
    {
        return CustomerAccount::query()->create($attributes + ['name' => 'Pelanggan', 'email' => 'pelanggan' . uniqid() . '@example.com']);
    }

    private function register(string $email): string
    {
        return $this->postJson('/api/v1/customer/register', [
            'name' => 'Budi', 'email' => $email, 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertCreated()->json('data.token');
    }

    private function product(string $title = 'Pakan', array $attributes = []): Product
    {
        return Product::query()->create($attributes + [
            'title' => $title, 'price' => 10000, 'cost_price' => 8000, 'weight_gram' => 1000, 'is_active' => true,
        ]);
    }

    private function addressData(array $overrides = []): array
    {
        return $overrides + [
            'label' => 'Rumah',
            'recipient_name' => 'Budi',
            'phone' => '081234567890',
            'address_line' => 'Jl. Contoh No. 5, RT 02/RW 03',
            'district' => 'Tingkir',
            'city' => 'Salatiga',
            'province' => 'Jawa Tengah',
            'postal_code' => '50745',
        ];
    }

    /** URL di email yang terkirim (Notification::fake). */
    private function sentUrl(CustomerAccount $account, string $notification): string
    {
        $url = null;

        Notification::assertSentTo($account, $notification, function ($sent) use ($account, &$url): bool {
            $url = $sent->toMail($account)->viewData['url'];

            return true;
        });

        return $url;
    }

    public function test_test_account_command_creates_usable_account_and_updates_on_rerun(): void
    {
        $this->artisan('customer-accounts:test', ['email' => 'Tes@Example.com', '--password' => 'rahasia123', '--phone' => '081234567890'])
            ->assertSuccessful();

        $account = CustomerAccount::findByEmail('tes@example.com');
        $this->assertNotNull($account->email_verified_at);
        $this->assertSame('6281234567890', $account->phone);
        $this->assertNotNull($account->phone_verified_at);
        $this->assertSame(1, $account->tokens()->count());

        $this->postJson('/api/v1/customer/login', ['email' => 'tes@example.com', 'password' => 'rahasia123'])->assertOk();

        $this->artisan('customer-accounts:test', ['email' => 'tes@example.com', '--password' => 'gantibaru1', '--no-token' => true])
            ->assertSuccessful();

        $this->assertSame(1, CustomerAccount::count());
        $this->postJson('/api/v1/customer/login', ['email' => 'tes@example.com', 'password' => 'gantibaru1'])->assertOk();

        CustomerAccount::create(['name' => 'Lain', 'email' => 'lain@example.com', 'phone' => '6281111111111']);
        $this->artisan('customer-accounts:test', ['email' => 'tes@example.com', '--phone' => '081111111111'])
            ->assertFailed();
    }

    /** id_token bertanda tangan kunci uji (tests/Fixtures/google), sertifikatnya dilayani Http::fake. */
    private function googleToken(array $claims = [], string $kid = 'kid-1'): string
    {
        $encode = fn (array $data): string => rtrim(strtr(base64_encode(json_encode($data)), '+/', '-_'), '=');

        $input = $encode(['alg' => 'RS256', 'kid' => $kid, 'typ' => 'JWT']) . '.' . $encode($claims + [
            'iss' => 'https://accounts.google.com',
            'aud' => self::GOOGLE_CLIENT,
            'sub' => 'g-123',
            'email' => 'budi@gmail.com',
            'email_verified' => true,
            'name' => 'Budi Google',
            'iat' => time(),
            'exp' => time() + 3600,
        ]);

        openssl_sign($input, $signature, file_get_contents(base_path('tests/Fixtures/google/test-key.pem')), OPENSSL_ALGO_SHA256);

        return $input . '.' . rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
    }
}

/** Pengirim WhatsApp palsu untuk tes: pesan disimpan, tidak dikirim. */
class FakeWhatsAppSender implements WhatsAppSender
{
    /** @var array<int, array{0: string, 1: string}> */
    public array $sent = [];

    public function available(): bool
    {
        return true;
    }

    public function send(string $phone, string $message): void
    {
        $this->sent[] = [$phone, $message];
    }

    public function lastCode(): string
    {
        preg_match('/\b(\d{6})\b/', end($this->sent)[1], $match);

        return $match[1];
    }
}
