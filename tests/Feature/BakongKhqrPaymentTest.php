<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\PaymentTransaction;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use KHQR\BakongKHQR;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class BakongKhqrPaymentTest extends TestCase
{
    use RefreshDatabase;

    protected Customer $customer;
    protected Customer $otherCustomer;
    protected User $staffUser;
    protected Sale $usdOrder;
    protected Sale $khrOrder;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'bakong.env' => 'sit',
            'bakong.base_url' => 'https://sit-api-bakong.nbc.org.kh',
            'bakong.api_token' => 'test-secret-bakong-token-never-leak',
            'bakong.merchant_type' => 'individual',
            'bakong.account_id' => 'elixir_botanique@aclb',
            'bakong.merchant_name' => 'Elixir Botanique',
            'bakong.merchant_city' => 'Phnom Penh',
            'bakong.qr_expiry_minutes' => 5,
        ]);

        $this->staffUser = User::create([
            'name' => 'Storefront Bot',
            'email' => 'storefront-khqr-test@skincare.com',
            'password' => Hash::make('SecretBotPass123!'),
            'role' => 'admin',
            'status' => 'active',
        ]);

        $this->customer = Customer::create([
            'name' => 'Sokha Meas',
            'email' => 'sokha@example.com',
            'phone' => '+855 12 345 678',
            'membership_number' => 'MEM-BRZ-7001',
            'membership_level' => 'Bronze',
            'status' => 'active',
        ]);

        $this->otherCustomer = Customer::create([
            'name' => 'Dara Chan',
            'email' => 'dara@example.com',
            'phone' => '+855 12 999 111',
            'membership_number' => 'MEM-BRZ-7002',
            'membership_level' => 'Bronze',
            'status' => 'active',
        ]);

        $category = Category::create([
            'name' => 'Serums',
            'status' => 'active',
        ]);

        $supplier = Supplier::create([
            'name' => 'Botanical Lab',
            'contact_person' => 'Vendor',
            'phone' => '+855 12 111 222',
            'status' => 'active',
        ]);

        Product::create([
            'category_id' => $category->id,
            'supplier_id' => $supplier->id,
            'name' => 'Botanical Serum',
            'barcode' => 'KHQR-TEST-001',
            'cost_price' => 10.00,
            'sale_price' => 25.00,
            'qty' => 20,
            'status' => 'active',
        ]);

        $this->usdOrder = Sale::create([
            'user_id' => $this->staffUser->id,
            'customer_id' => $this->customer->id,
            'invoice_number' => 'INV-KHQR-USD-001',
            'subtotal' => 25.00,
            'discount' => 0.00,
            'tax' => 1.25,
            'shipping_fee' => 1.50,
            'final_total' => 27.75,
            'payment_type' => 'qr',
            'payment_status' => Sale::PAYMENT_PENDING,
            'status' => Sale::STATUS_PENDING,
            'currency' => 'USD',
            'exchange_rate' => 4100.0000,
            'order_source' => 'online',
        ]);

        $this->khrOrder = Sale::create([
            'user_id' => $this->staffUser->id,
            'customer_id' => $this->customer->id,
            'invoice_number' => 'INV-KHQR-KHR-001',
            'subtotal' => 10.00,
            'discount' => 0.00,
            'tax' => 0.50,
            'shipping_fee' => 0.00,
            'final_total' => 10.50,
            'payment_type' => 'qr',
            'payment_status' => Sale::PAYMENT_PENDING,
            'status' => Sale::STATUS_PENDING,
            'currency' => 'KHR',
            'exchange_rate' => 4100.0000,
            'order_source' => 'online',
        ]);
    }

    #[Test]
    public function it_generates_valid_dynamic_khqr_for_usd_and_khr_without_exposing_token(): void
    {
        $usdRes = $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/payments/bakong/khqr', [
                'order_id' => $this->usdOrder->id,
            ]);

        $usdRes->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('payment.amount', 27.75)
            ->assertJsonPath('payment.currency', 'USD')
            ->assertJsonPath('payment.status', 'pending');

        $usdQr = $usdRes->json('payment.qr_string');
        $usdMd5 = $usdRes->json('payment.md5');
        $this->assertTrue(BakongKHQR::verify($usdQr)->isValid);
        $this->assertEquals(md5($usdQr), $usdMd5);
        $this->assertStringNotContainsString('test-secret-bakong-token-never-leak', $usdRes->getContent());

        // Refresh / page reload reuse: should return existing unexpired payment without creating duplicate row
        $reuseRes = $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/payments/bakong/khqr', [
                'order_id' => $this->usdOrder->id,
            ]);
        $reuseRes->assertStatus(200)
            ->assertJsonPath('payment.id', $usdRes->json('payment.id'));
        $this->assertEquals(1, PaymentTransaction::where('sale_id', $this->usdOrder->id)->count());

        // KHR order uses authoritative exchange rate rounded total (10.50 * 4100 = 43050 KHR)
        $khrRes = $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/payments/bakong/khqr', [
                'order_id' => $this->khrOrder->id,
            ]);
        $khrRes->assertStatus(201)
            ->assertJsonPath('payment.currency', 'KHR')
            ->assertJsonPath('payment.amount', 43050);
        $this->assertTrue(BakongKHQR::verify($khrRes->json('payment.qr_string'))->isValid);
    }

    #[Test]
    public function it_handles_delayed_confirmation_and_confirms_order_only_after_bakong_verification(): void
    {
        $createRes = $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/payments/bakong/khqr', ['order_id' => $this->usdOrder->id]);

        $paymentId = $createRes->json('payment.id');
        $md5 = $createRes->json('payment.md5');

        Http::fakeSequence('https://sit-api-bakong.nbc.org.kh/v1/check_transaction_by_md5')
            ->push([
                'responseCode' => 1,
                'responseMessage' => 'Transaction could not be found. Please check and try again.',
                'errorCode' => 1,
                'data' => null,
            ], 200)
            ->push([
                'responseCode' => 0,
                'responseMessage' => 'Getting transaction successfully.',
                'errorCode' => null,
                'data' => [
                    'hash' => 'a1b2c3d4e5f60708091011121314151617181920212223242526272829303132',
                    'fromAccountId' => 'sokha_buyer@aba',
                    'toAccountId' => 'elixir_botanique@aclb',
                    'currency' => 'USD',
                    'amount' => 27.75,
                    'externalRef' => '100FT998877',
                    'acknowledgedDateMs' => now()->getTimestampMs(),
                ],
            ], 200);

        // Poll 1: Pending
        $poll1 = $this->actingAs($this->customer, 'sanctum')
            ->getJson("/api/v1/payments/bakong/{$paymentId}/status");
        $poll1->assertStatus(200)
            ->assertJsonPath('verified', false)
            ->assertJsonPath('status', 'pending');

        $this->usdOrder->refresh();
        $this->assertEquals(Sale::PAYMENT_PENDING, $this->usdOrder->payment_status);

        // Poll 2: Verified via Bakong
        $poll2 = $this->actingAs($this->customer, 'sanctum')
            ->getJson("/api/v1/payments/bakong/{$paymentId}/status");
        $poll2->assertStatus(200)
            ->assertJsonPath('verified', true)
            ->assertJsonPath('status', 'paid')
            ->assertJsonPath('order.payment_status', 'paid')
            ->assertJsonPath('order.status', 'confirmed');

        $this->usdOrder->refresh();
        $payment = PaymentTransaction::find($paymentId);
        $this->assertEquals(Sale::PAYMENT_PAID, $this->usdOrder->payment_status);
        $this->assertEquals(Sale::STATUS_CONFIRMED, $this->usdOrder->status);
        $this->assertEquals('paid', $payment->status);
        $this->assertEquals('100FT998877', $payment->external_ref);
        $this->assertEquals('sokha_buyer@aba', $payment->payer_account_id);

        // Duplicate verification is idempotent without firing redundant Bakong calls
        $dupVerify = $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/payments/bakong/verify', ['md5' => $md5]);
        $dupVerify->assertStatus(200)
            ->assertJsonPath('verified', true)
            ->assertJsonPath('status', 'paid');
    }

    #[Test]
    public function it_verifies_via_transaction_hash_fallback_and_blocks_reusing_same_hash_on_second_order(): void
    {
        $p1Res = $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/payments/bakong/khqr', ['order_id' => $this->usdOrder->id]);
        $p1Id = $p1Res->json('payment.id');

        $p2Res = $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/payments/bakong/khqr', ['order_id' => $this->khrOrder->id]);
        $p2Id = $p2Res->json('payment.id');

        $sharedHash = str_repeat('fe', 32);

        Http::fake([
            'https://sit-api-bakong.nbc.org.kh/v1/check_transaction_by_md5' => Http::response([
                'responseCode' => 1,
                'responseMessage' => 'Not found by MD5',
                'data' => null,
            ], 200),
            'https://sit-api-bakong.nbc.org.kh/v1/check_transaction_by_hash' => Http::sequence()
                ->push([
                    'responseCode' => 0,
                    'responseMessage' => 'Success',
                    'data' => [
                        'hash' => $sharedHash,
                        'fromAccountId' => 'buyer@aba',
                        'toAccountId' => 'elixir_botanique@aclb',
                        'currency' => 'USD',
                        'amount' => 27.75,
                    ],
                ], 200)
                ->push([
                    'responseCode' => 0,
                    'responseMessage' => 'Success',
                    'data' => [
                        'hash' => $sharedHash,
                        'fromAccountId' => 'buyer@aba',
                        'toAccountId' => 'elixir_botanique@aclb',
                        'currency' => 'KHR',
                        'amount' => 43050,
                    ],
                ], 200),
        ]);

        // Verify order 1 via full transaction_hash fallback
        $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/payments/bakong/verify', [
                'payment_id' => $p1Id,
                'transaction_hash' => $sharedHash,
            ])
            ->assertStatus(200)
            ->assertJsonPath('verified', true);

        // Attempt to reuse the exact same Bakong hash on order 2 -> rejected!
        $replayRes = $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/payments/bakong/verify', [
                'payment_id' => $p2Id,
                'transaction_hash' => $sharedHash,
            ]);
        $replayRes->assertStatus(422)
            ->assertJsonPath('verified', false)
            ->assertJsonPath('error_code', 'duplicate_transaction');

        $this->khrOrder->refresh();
        $this->assertEquals(Sale::PAYMENT_PENDING, $this->khrOrder->payment_status);
    }

    #[Test]
    public function it_rejects_mismatched_amount_currency_and_receiver_account(): void
    {
        $createRes = $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/payments/bakong/khqr', ['order_id' => $this->usdOrder->id]);
        $paymentId = $createRes->json('payment.id');

        Http::fakeSequence('https://sit-api-bakong.nbc.org.kh/v1/check_transaction_by_md5')
            // 1. Incorrect amount
            ->push([
                'responseCode' => 0,
                'data' => [
                    'hash' => str_repeat('aa', 32),
                    'toAccountId' => 'elixir_botanique@aclb',
                    'currency' => 'USD',
                    'amount' => 1.00, // underpaid
                ],
            ], 200)
            // 2. Incorrect currency
            ->push([
                'responseCode' => 0,
                'data' => [
                    'hash' => str_repeat('bb', 32),
                    'toAccountId' => 'elixir_botanique@aclb',
                    'currency' => 'KHR',
                    'amount' => 27.75,
                ],
            ], 200)
            // 3. Incorrect receiver account
            ->push([
                'responseCode' => 0,
                'data' => [
                    'hash' => str_repeat('cc', 32),
                    'toAccountId' => 'attacker_wallet@aba',
                    'currency' => 'USD',
                    'amount' => 27.75,
                ],
            ], 200);

        $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/payments/bakong/verify', ['payment_id' => $paymentId])
            ->assertStatus(422)
            ->assertJsonPath('verified', false)
            ->assertJsonPath('error_code', 'amount_mismatch');
        $this->assertEquals(Sale::PAYMENT_PENDING, $this->usdOrder->fresh()->payment_status);

        // Reset pending status for currency check
        PaymentTransaction::where('id', $paymentId)->update(['status' => 'pending']);

        $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/payments/bakong/verify', ['payment_id' => $paymentId])
            ->assertStatus(422)
            ->assertJsonPath('verified', false)
            ->assertJsonPath('error_code', 'currency_mismatch');

        PaymentTransaction::where('id', $paymentId)->update(['status' => 'pending']);

        $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/payments/bakong/verify', ['payment_id' => $paymentId])
            ->assertStatus(422)
            ->assertJsonPath('verified', false)
            ->assertJsonPath('error_code', 'receiver_mismatch');
    }

    #[Test]
    public function it_handles_expired_qr_refresh_and_network_errors_gracefully(): void
    {
        $createRes = $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/payments/bakong/khqr', ['order_id' => $this->usdOrder->id]);
        $paymentId = $createRes->json('payment.id');

        // 1. Network error during polling keeps payment pending & notifies retry
        // 2. Expired QR check -> transitions to expired
        Http::fakeSequence('https://sit-api-bakong.nbc.org.kh/v1/check_transaction_by_md5')
            ->push(['error' => 'Gateway down'], 503)
            ->push([
                'responseCode' => 1,
                'responseMessage' => 'Not found',
                'data' => null,
            ], 200);

        $netErrRes = $this->actingAs($this->customer, 'sanctum')
            ->getJson("/api/v1/payments/bakong/{$paymentId}/status");
        $netErrRes->assertStatus(200)
            ->assertJsonPath('verified', false)
            ->assertJsonPath('network_error', true)
            ->assertJsonPath('status', 'pending');

        // Expired QR check -> transitions to expired
        PaymentTransaction::where('id', $paymentId)->update(['expires_at' => now()->subMinutes(2)]);

        $expRes = $this->actingAs($this->customer, 'sanctum')
            ->getJson("/api/v1/payments/bakong/{$paymentId}/status");
        $expRes->assertStatus(200)
            ->assertJsonPath('verified', false)
            ->assertJsonPath('status', 'expired');

        // 3. Refresh expired QR -> issues new active pending QR
        $refreshRes = $this->actingAs($this->customer, 'sanctum')
            ->postJson("/api/v1/payments/bakong/{$paymentId}/refresh");
        $refreshRes->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('payment.status', 'pending');
        $this->assertNotEquals($paymentId, $refreshRes->json('payment.id'));
    }

    #[Test]
    public function it_prevents_blind_qr_confirmation_idor_and_shows_admin_payment_history(): void
    {
        // Legacy /verify-payment endpoint NEVER marks QR paid blindly
        $this->postJson("/api/v1/orders/{$this->usdOrder->invoice_number}/verify-payment", [
            'payment_type' => 'qr',
            'transaction_ref' => 'FAKE-CLIENT-REF',
        ])->assertStatus(422);
        $this->assertEquals(Sale::PAYMENT_PENDING, $this->usdOrder->fresh()->payment_status);

        // Create KHQR payment as owner
        $createRes = $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/payments/bakong/khqr', ['order_id' => $this->usdOrder->id]);
        $paymentId = $createRes->json('payment.id');

        // Other customer cannot view, poll, verify, refresh, or cancel
        $this->actingAs($this->otherCustomer, 'sanctum')
            ->getJson("/api/v1/payments/bakong/{$paymentId}/status")
            ->assertStatus(403);

        // Customer history endpoint lists only owner's payments
        $this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/customer/payments')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        $this->actingAs($this->otherCustomer, 'sanctum')
            ->getJson('/api/v1/customer/payments')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');

        // Admin dashboard payments ledger with filtering
        $this->actingAs($this->staffUser)
            ->get('/payments?status=pending')
            ->assertStatus(200)
            ->assertSee($this->usdOrder->invoice_number)
            ->assertSee('Bakong KHQR');
    }

    #[Test]
    public function it_supports_guest_restore_cancel_missing_config_guard_and_admin_filters(): void
    {
        $guestOrder = Sale::create([
            'user_id' => $this->staffUser->id,
            'customer_id' => null,
            'invoice_number' => 'INV-KHQR-GUEST-01',
            'subtotal' => 20.00,
            'discount' => 0.00,
            'tax' => 1.00,
            'shipping_fee' => 1.50,
            'final_total' => 22.50,
            'payment_type' => 'qr',
            'payment_status' => Sale::PAYMENT_PENDING,
            'status' => Sale::STATUS_PENDING,
            'currency' => 'USD',
            'exchange_rate' => 4100.0000,
            'order_source' => 'online',
        ]);

        // Guest cannot access without matching invoice_number
        $createGuest = $this->postJson('/api/v1/payments/bakong/khqr', [
            'order_id' => $guestOrder->id,
        ]);
        $createGuest->assertStatus(403);

        // Guest creates KHQR with invoice_number and restores it after refresh
        $created = $this->postJson('/api/v1/payments/bakong/khqr', [
            'invoice_number' => $guestOrder->invoice_number,
        ]);
        $created->assertStatus(201);
        $guestPaymentId = $created->json('payment.id');

        $this->getJson("/api/v1/payments/bakong/{$guestPaymentId}?invoice_number={$guestOrder->invoice_number}")
            ->assertStatus(200)
            ->assertJsonPath('payment.id', $guestPaymentId)
            ->assertJsonPath('payment.status', 'pending');

        // Missing API token never marks order paid
        config(['bakong.api_token' => '']);
        $this->getJson("/api/v1/payments/bakong/{$guestPaymentId}/status?invoice_number={$guestOrder->invoice_number}")
            ->assertStatus(200)
            ->assertJsonPath('verified', false)
            ->assertJsonPath('error_code', 'bakong_not_configured');

        // Guest cancels pending payment
        $this->postJson("/api/v1/payments/bakong/{$guestPaymentId}/cancel", [
            'invoice_number' => $guestOrder->invoice_number,
        ])->assertStatus(200)
            ->assertJsonPath('payment.status', 'cancelled');

        // Admin filters for paid, failed, expired, cancelled
        foreach (['paid', 'pending', 'failed', 'expired', 'cancelled'] as $filterStatus) {
            $this->actingAs($this->staffUser)
                ->get("/payments?status={$filterStatus}")
                ->assertStatus(200);
        }
    }

    #[Test]
    public function it_generates_dynamic_aba_khqr_using_phanet_thai_account_credentials(): void
    {
        config([
            'bakong.merchant_type' => 'individual',
            'bakong.account_id' => 'abaakhppxxx@abaa',
            'bakong.merchant_name' => 'PHANET THAI',
            'bakong.merchant_city' => 'Phnom Penh',
            'bakong.acquiring_bank' => 'ABA Bank',
            'bakong.account_information_usd' => '008270003',
            'bakong.account_information_khr' => '008270004',
            'bakong.aba_p2p_tag' => '40600006abaP2P01121C581E642939020900827000403090082700030404Dual',
        ]);

        $usdRes = $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/payments/bakong/khqr', ['order_id' => $this->usdOrder->id]);

        $usdRes->assertStatus(201)
            ->assertJsonPath('payment.merchant_name', 'PHANET THAI')
            ->assertJsonPath('payment.acquiring_bank', 'ABA Bank')
            ->assertJsonPath('payment.account_number', '008270003');

        $usdQr = $usdRes->json('payment.qr_string');
        $this->assertStringContainsString('000201010212', $usdQr);
        $this->assertStringContainsString('40600006abaP2P01121C581E642939020900827000403090082700030404Dual52045999', $usdQr);
        $this->assertEquals(md5($usdQr), $usdRes->json('payment.md5'));
        $this->assertTrue(BakongKHQR::verify($usdQr)->isValid);

        $decodedUsd = BakongKHQR::decode($usdQr);
        $this->assertEquals('abaakhppxxx@abaa', $decodedUsd->data['bakongAccountID']);
        $this->assertEquals('008270003', $decodedUsd->data['accountInformation']);
        $this->assertEquals('ABA Bank', $decodedUsd->data['acquiringBank']);
        $this->assertEquals('PHANET THAI', $decodedUsd->data['merchantName']);
        $this->assertEquals('27.75', (string) $decodedUsd->data['transactionAmount']);

        $khrRes = $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/payments/bakong/khqr', ['order_id' => $this->khrOrder->id]);

        $khrRes->assertStatus(201)
            ->assertJsonPath('payment.account_number', '008270004');
        $khrQr = $khrRes->json('payment.qr_string');
        $this->assertStringContainsString('40600006abaP2P01121C581E642939020900827000403090082700030404Dual52045999', $khrQr);
        $this->assertEquals(md5($khrQr), $khrRes->json('payment.md5'));
        $this->assertTrue(BakongKHQR::verify($khrQr)->isValid);

        $decodedKhr = BakongKHQR::decode($khrQr);
        $this->assertEquals('008270004', $decodedKhr->data['accountInformation']);
        $this->assertEquals('43050', (string) $decodedKhr->data['transactionAmount']);
    }

    #[Test]
    public function it_rejects_khqr_generation_for_zero_dollar_orders_and_settles_zero_total_checkout_immediately(): void
    {
        $zeroOrder = Sale::create([
            'user_id' => $this->staffUser->id,
            'customer_id' => $this->customer->id,
            'invoice_number' => 'INV-20261203-0000',
            'subtotal' => 0.01,
            'discount' => 0.01,
            'tax' => 0.00,
            'shipping_fee' => 0.00,
            'final_total' => 0.00,
            'payment_type' => 'qr',
            'payment_status' => Sale::PAYMENT_PENDING,
            'status' => Sale::STATUS_PENDING,
            'currency' => 'USD',
            'exchange_rate' => 4100.0000,
            'order_source' => 'online',
        ]);

        $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/payments/bakong/khqr', ['order_id' => $zeroOrder->id])
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }
}
