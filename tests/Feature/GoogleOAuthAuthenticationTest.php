<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Socialite\Contracts\Provider as SocialiteProvider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class GoogleOAuthAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.google.client_id' => 'test-google-client-id.apps.googleusercontent.com',
            'services.google.client_secret' => 'test-google-client-secret',
            'services.google.redirect' => 'http://localhost:8000/api/auth/google/callback',
            'services.google.frontend_url' => 'http://localhost:5173/Frontend_SkinCare_Ecommerce',
            'services.google.allowed_frontend_origins' => ['http://localhost:5173', 'http://127.0.0.1:5173'],
        ]);
    }

    private function makeGoogleUser(array $overrides = []): SocialiteUser
    {
        $user = new SocialiteUser();
        $user->id = $overrides['id'] ?? 'google-uid-123456';
        $user->name = $overrides['name'] ?? 'Clairvoyant Botanist';
        $user->email = $overrides['email'] ?? 'clair.botanist@gmail.com';
        $user->avatar = $overrides['avatar'] ?? 'https://lh3.googleusercontent.com/a/test-avatar';
        $user->user = array_merge([
            'sub' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'email_verified' => true,
            'picture' => $user->avatar,
        ], $overrides['raw'] ?? []);

        return $user;
    }

    private function mockSocialiteGoogleUser(SocialiteUser $socialiteUser): void
    {
        $provider = Mockery::mock(SocialiteProvider::class);
        $provider->shouldReceive('redirectUrl')->zeroOrMoreTimes()->andReturnSelf();
        $provider->shouldReceive('user')->once()->andReturn($socialiteUser);
        Socialite::shouldReceive('driver')->with('google')->once()->andReturn($provider);
    }

    #[Test]
    public function google_redirect_builds_oauth_url_with_account_selection_and_sanitized_targets(): void
    {
        $response = $this->get('/api/auth/google/redirect?redirect_to=/checkout&frontend_origin=http://localhost:5173');

        $response->assertStatus(302);
        $location = $response->headers->get('Location');

        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/auth', $location);
        $this->assertStringContainsString('prompt=select_account', $location);
        $this->assertStringContainsString('client_id=test-google-client-id.apps.googleusercontent.com', $location);
        $this->assertStringContainsString(urlencode('http://localhost:8000/api/auth/google/callback'), $location);
        $this->assertStringContainsString('state=', $location);
        $this->assertEquals('/checkout', session('google_oauth_redirect_to'));
        $this->assertEquals('http://localhost:5173/Frontend_SkinCare_Ecommerce', session('google_oauth_frontend_url'));
    }

    #[Test]
    public function google_redirect_handles_unconfigured_credentials_gracefully(): void
    {
        config(['services.google.client_id' => 'your_google_client_id']);

        $response = $this->get('/api/auth/google/redirect');

        $response->assertStatus(302);
        $this->assertEquals(
            'http://localhost:5173/Frontend_SkinCare_Ecommerce/login?oauth_error=google_not_configured',
            $response->headers->get('Location')
        );
    }

    #[Test]
    public function google_redirect_blocks_open_redirect_origins_and_paths(): void
    {
        $response = $this->get('/api/auth/google/redirect?redirect_to=//evil.com/phish&frontend_origin=https://evil.com');

        $response->assertStatus(302);
        $this->assertEquals('/account/profile', session('google_oauth_redirect_to'));
        $this->assertEquals('http://localhost:5173/Frontend_SkinCare_Ecommerce', session('google_oauth_frontend_url'));
    }

    #[Test]
    public function first_time_google_user_auto_registers_customer_and_exchanges_code_for_sanctum_token(): void
    {
        $googleUser = $this->makeGoogleUser([
            'id' => 'google-new-001',
            'name' => 'Elena Vance',
            'email' => 'Elena.Vance@gmail.com',
            'avatar' => 'https://lh3.googleusercontent.com/a/elena',
        ]);
        $this->mockSocialiteGoogleUser($googleUser);

        $callbackResponse = $this->withSession([
            'google_oauth_frontend_url' => 'http://localhost:5173/Frontend_SkinCare_Ecommerce',
            'google_oauth_redirect_to' => '/account/profile',
        ])->get('/api/auth/google/callback?code=google-auth-code&state=valid-state');

        $callbackResponse->assertStatus(302);
        $location = $callbackResponse->headers->get('Location');

        $this->assertStringStartsWith('http://localhost:5173/Frontend_SkinCare_Ecommerce/auth/google/callback?code=', $location);
        // Never expose raw Sanctum bearer tokens or user emails in redirect URL
        $this->assertStringNotContainsString('elena', strtolower($location));
        $this->assertStringNotContainsString('|', $location);

        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $exchangeCode = $query['code'] ?? '';
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $exchangeCode);

        // Verify customer record created with default customer tier & no admin user created
        $customer = Customer::where('email', 'elena.vance@gmail.com')->first();
        $this->assertNotNull($customer);
        $this->assertEquals('Elena Vance', $customer->name);
        $this->assertEquals('google-new-001', $customer->google_id);
        $this->assertEquals('google', $customer->auth_provider);
        $this->assertEquals('https://lh3.googleusercontent.com/a/elena', $customer->avatar);
        $this->assertEquals('Bronze', $customer->membership_level);
        $this->assertEquals('active', $customer->status);
        $this->assertNotNull($customer->email_verified_at);
        $this->assertNull($customer->password);
        $this->assertNull(User::where('email', 'elena.vance@gmail.com')->first());

        // Exchange one-time code for Sanctum session token
        $exchangeResponse = $this->postJson('/api/auth/google/exchange', [
            'code' => $exchangeCode,
        ]);

        $exchangeResponse->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('customer.email', 'elena.vance@gmail.com')
            ->assertJsonPath('customer.auth_provider', 'google')
            ->assertJsonPath('customer.has_password', false)
            ->assertJsonPath('redirect_to', '/account/profile');

        $token = $exchangeResponse->json('token');
        $this->assertNotEmpty($token);

        // Code is single-use: replaying it must fail
        $replayResponse = $this->postJson('/api/auth/google/exchange', [
            'code' => $exchangeCode,
        ]);
        $replayResponse->assertStatus(401);

        // Authenticated customer can access /api/auth/user and customer dashboard endpoints
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/auth/user')
            ->assertStatus(200)
            ->assertJsonPath('customer.id', $customer->id);

        // Google-only user can optionally set a local password without current_password
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->putJson('/api/v1/customer/password', [
                'password' => 'MyNewPass2026!',
                'password_confirmation' => 'MyNewPass2026!',
            ])
            ->assertStatus(200);

        // Logout revokes token cleanly
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/auth/logout')
            ->assertStatus(200);

        $this->app['auth']->forgetGuards();

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/auth/user')
            ->assertStatus(401);
    }

    #[Test]
    public function google_login_after_normal_registration_safely_links_account_and_preserves_orders_and_password(): void
    {
        $customer = Customer::create([
            'name' => 'Sophia Laurent',
            'email' => 'sophia.laurent@gmail.com',
            'phone' => '+855 12 888 999',
            'address' => 'St 240, Phnom Penh',
            'avatar' => 'avatars/custom-sophia.jpg',
            'password' => Hash::make('OriginalPass123!'),
            'auth_provider' => 'email',
            'membership_number' => 'MEM-GLD-7777',
            'membership_level' => 'Gold',
            'loyalty_points' => 450,
            'lifetime_points' => 1200,
            'status' => 'active',
        ]);

        // Create existing order history for this customer
        $staff = User::factory()->create(['role' => 'cashier', 'status' => 'active']);
        $sale = Sale::create([
            'invoice_number' => 'INV-HIST-001',
            'customer_id' => $customer->id,
            'user_id' => $staff->id,
            'subtotal' => 50.00,
            'tax' => 2.50,
            'discount' => 0.00,
            'final_total' => 52.50,
            'payment_type' => 'card',
            'payment_status' => 'paid',
            'order_status' => 'completed',
            'order_source' => 'online',
        ]);

        // Sign in with Google using same email (different casing)
        $googleUser = $this->makeGoogleUser([
            'id' => 'google-sophia-999',
            'name' => 'Sophia G.',
            'email' => 'SOPHIA.LAURENT@gmail.com',
            'avatar' => 'https://lh3.googleusercontent.com/a/overwrite-attempt',
        ]);
        $this->mockSocialiteGoogleUser($googleUser);

        $callbackRes = $this->get('/api/auth/google/callback?code=auth-code&state=s');
        $callbackRes->assertStatus(302);
        parse_str((string) parse_url($callbackRes->headers->get('Location'), PHP_URL_QUERY), $query);

        $exchangeRes = $this->postJson('/api/auth/google/exchange', ['code' => $query['code']]);
        $exchangeRes->assertStatus(200)
            ->assertJsonPath('customer.id', $customer->id)
            ->assertJsonPath('customer.has_password', true);

        // Ensure no duplicate customer was created
        $this->assertEquals(1, Customer::where('email', 'sophia.laurent@gmail.com')->count());

        $customer->refresh();
        $this->assertEquals('google-sophia-999', $customer->google_id);
        $this->assertEquals('Sophia Laurent', $customer->name);
        $this->assertEquals('+855 12 888 999', $customer->phone);
        $this->assertEquals('avatars/custom-sophia.jpg', $customer->avatar);
        $this->assertEquals('Gold', $customer->membership_level);
        $this->assertEquals(450, $customer->loyalty_points);

        // Verify order history is preserved and accessible with Google-issued Sanctum token
        $token = $exchangeRes->json('token');
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/customer/orders')
            ->assertStatus(200)
            ->assertJsonPath('data.0.invoice_number', $sale->invoice_number);

        // Verify original email/password login STILL works
        $this->postJson('/api/v1/customer/login', [
            'email' => 'sophia.laurent@gmail.com',
            'password' => 'OriginalPass123!',
        ])->assertStatus(200)
            ->assertJsonPath('success', true);
    }

    #[Test]
    public function google_callback_prevents_account_takeover_with_mismatched_google_id_or_unverified_email(): void
    {
        Customer::create([
            'name' => 'Linked Customer',
            'email' => 'linked@gmail.com',
            'google_id' => 'google-original-111',
            'auth_provider' => 'google',
            'membership_number' => 'MEM-BRZ-1111',
            'membership_level' => 'Bronze',
            'status' => 'active',
        ]);

        // Mismatched google_id for existing linked email
        $this->mockSocialiteGoogleUser($this->makeGoogleUser([
            'id' => 'google-attacker-222',
            'email' => 'linked@gmail.com',
        ]));

        $conflictRes = $this->get('/api/auth/google/callback?code=c1&state=s1');
        $conflictRes->assertStatus(302);
        $this->assertEquals(
            'http://localhost:5173/Frontend_SkinCare_Ecommerce/auth/google/callback?error=account_conflict',
            $conflictRes->headers->get('Location')
        );

        // Unverified email rejected
        $this->mockSocialiteGoogleUser($this->makeGoogleUser([
            'id' => 'google-unverified-333',
            'email' => 'unverified@gmail.com',
            'raw' => ['email_verified' => false],
        ]));

        $unverifiedRes = $this->get('/api/auth/google/callback?code=c2&state=s2');
        $unverifiedRes->assertStatus(302);
        $this->assertEquals(
            'http://localhost:5173/Frontend_SkinCare_Ecommerce/auth/google/callback?error=unverified_email',
            $unverifiedRes->headers->get('Location')
        );
        $this->assertNull(Customer::where('email', 'unverified@gmail.com')->first());
    }

    #[Test]
    public function google_callback_handles_cancellation_invalid_callback_invalid_state_and_expired_exchange(): void
    {
        // 1. User clicked Cancel on Google consent screen
        $cancelRes = $this->get('/api/auth/google/callback?error=access_denied');
        $cancelRes->assertStatus(302);
        $this->assertEquals(
            'http://localhost:5173/Frontend_SkinCare_Ecommerce/auth/google/callback?error=cancelled',
            $cancelRes->headers->get('Location')
        );

        // 2. Missing code parameter
        $missingCodeRes = $this->get('/api/auth/google/callback');
        $missingCodeRes->assertStatus(302);
        $this->assertEquals(
            'http://localhost:5173/Frontend_SkinCare_Ecommerce/auth/google/callback?error=invalid_callback',
            $missingCodeRes->headers->get('Location')
        );

        // 3. Invalid OAuth CSRF state
        $provider = Mockery::mock(SocialiteProvider::class);
        $provider->shouldReceive('redirectUrl')->zeroOrMoreTimes()->andReturnSelf();
        $provider->shouldReceive('user')->once()->andThrow(new InvalidStateException('State mismatch'));
        Socialite::shouldReceive('driver')->with('google')->once()->andReturn($provider);

        $invalidStateRes = $this->get('/api/auth/google/callback?code=abc&state=tampered');
        $invalidStateRes->assertStatus(302);
        $this->assertEquals(
            'http://localhost:5173/Frontend_SkinCare_Ecommerce/auth/google/callback?error=invalid_state',
            $invalidStateRes->headers->get('Location')
        );

        // 4. Expired or forged exchange code
        $expiredCode = bin2hex(random_bytes(32));
        Cache::forget('google_auth_exchange:' . $expiredCode);

        $this->postJson('/api/auth/google/exchange', ['code' => $expiredCode])
            ->assertStatus(401)
            ->assertJsonPath('success', false);
    }

    #[Test]
    public function google_callback_blocks_deactivated_customer_account(): void
    {
        Customer::create([
            'name' => 'Suspended Client',
            'email' => 'suspended@gmail.com',
            'google_id' => 'google-suspended-01',
            'auth_provider' => 'google',
            'membership_number' => 'MEM-BRZ-9900',
            'membership_level' => 'Bronze',
            'status' => 'inactive',
        ]);

        $this->mockSocialiteGoogleUser($this->makeGoogleUser([
            'id' => 'google-suspended-01',
            'email' => 'suspended@gmail.com',
        ]));

        $res = $this->get('/api/auth/google/callback?code=c&state=s');
        $res->assertStatus(302);
        $this->assertEquals(
            'http://localhost:5173/Frontend_SkinCare_Ecommerce/auth/google/callback?error=account_inactive',
            $res->headers->get('Location')
        );
    }

    #[Test]
    public function google_redirect_overrides_loopback_uri_for_non_loopback_host(): void
    {
        config(['services.google.redirect' => 'http://localhost:8000/api/auth/google/callback']);

        $response = $this->get('https://backend-skincare-ng5o.onrender.com/api/auth/google/redirect');
        $response->assertStatus(302);

        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/auth', $location);
        $this->assertStringContainsString(
            'redirect_uri=' . urlencode('https://backend-skincare-ng5o.onrender.com/api/auth/google/callback'),
            $location
        );
    }

    #[Test]
    public function google_config_returns_public_client_id_without_exposing_secret(): void
    {
        $res = $this->getJson('/api/auth/google/config');
        $res->assertStatus(200)
            ->assertJson([
                'configured' => true,
                'client_id' => 'test-google-client-id.apps.googleusercontent.com',
            ])
            ->assertJsonMissingPath('client_secret');
    }

    #[Test]
    public function google_one_tap_registers_new_customer_and_validates_token_claims(): void
    {
        Http::fake([
            'https://oauth2.googleapis.com/tokeninfo*' => Http::sequence()
                ->push([
                    'iss' => 'https://accounts.google.com',
                    'aud' => 'test-google-client-id.apps.googleusercontent.com',
                    'sub' => 'google-onetap-user-101',
                    'email' => 'channeloctan@gmail.com',
                    'email_verified' => 'true',
                    'name' => 'Channel Octan',
                    'picture' => 'https://lh3.googleusercontent.com/a/channel-octan',
                    'exp' => (string) (time() + 3600),
                ], 200)
                ->push([
                    'iss' => 'https://accounts.google.com',
                    'aud' => 'wrong-client-id.apps.googleusercontent.com',
                    'sub' => 'google-attacker-999',
                    'email' => 'attacker@gmail.com',
                    'email_verified' => 'true',
                    'exp' => (string) (time() + 3600),
                ], 200)
                ->push([
                    'iss' => 'https://accounts.google.com',
                    'aud' => 'test-google-client-id.apps.googleusercontent.com',
                    'sub' => 'google-unverified-777',
                    'email' => 'unverified.onetap@gmail.com',
                    'email_verified' => 'false',
                    'exp' => (string) (time() + 3600),
                ], 200)
                ->push([
                    'iss' => 'https://accounts.google.com',
                    'aud' => 'test-google-client-id.apps.googleusercontent.com',
                    'sub' => 'google-expired-888',
                    'email' => 'expired.onetap@gmail.com',
                    'email_verified' => 'true',
                    'exp' => (string) (time() - 60),
                ], 200),
        ]);

        // 1. Valid One Tap credential registers new customer and returns Sanctum token
        $okRes = $this->postJson('/api/auth/google/one-tap', [
            'credential' => 'valid.google.jwt.token',
        ]);
        $okRes->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('is_new', true)
            ->assertJsonPath('customer.email', 'channeloctan@gmail.com')
            ->assertJsonPath('customer.name', 'Channel Octan')
            ->assertJsonPath('customer.auth_provider', 'google')
            ->assertJsonPath('customer.membership_level', 'Bronze');

        $token = $okRes->json('token');
        $this->assertNotEmpty($token);
        $this->assertDatabaseHas('customers', [
            'email' => 'channeloctan@gmail.com',
            'google_id' => 'google-onetap-user-101',
        ]);

        // 2. Reject wrong audience
        $this->postJson('/api/auth/google/one-tap', [
            'credential' => 'wrong.audience.jwt',
        ])->assertStatus(401);

        // 3. Reject unverified email
        $this->postJson('/api/auth/google/one-tap', [
            'credential' => 'unverified.email.jwt',
        ])->assertStatus(403);

        // 4. Reject expired token
        $this->postJson('/api/auth/google/one-tap', [
            'credential' => 'expired.token.jwt',
        ])->assertStatus(401);
    }
}
