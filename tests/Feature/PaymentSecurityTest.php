<?php

use App\Models\Category;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\User;
use App\Services\BillingService;
use App\Services\InvoiceNumberService;
use App\Services\OrderPaymentService;
use App\Services\VatCalculationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'saas.payment_gateways.sslcommerz.enabled' => true,
        'saas.payment_gateways.sslcommerz.store_id' => 'teststore',
        'saas.payment_gateways.sslcommerz.store_password' => 'secret',
        'saas.payment_gateways.sslcommerz.sandbox' => true,
    ]);

    $this->tenant = Tenant::factory()->vatRegistered()->create(['is_active' => false]);
    $this->plan = SubscriptionPlan::factory()->create(['price' => 1000, 'duration_days' => 30]);

    // What SSLCommerz's validation API returns for a genuine payment
    $this->gatewayReplies = function (array $override = []) {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake([
            '*validationserverAPI.php*' => Http::response(array_merge([
                'status' => 'VALID',
                'tran_id' => 'SUB-1-1-abc',
                'amount' => '1000.00',
                'currency_type' => 'BDT',
            ], $override)),
        ]);
    };

    $this->pendingSubscription = function (string $tranId = 'SUB-1-1-abc', $amount = 1000) {
        cache()->put("subscription_payment:{$tranId}", [
            'tenant_id' => $this->tenant->id,
            'plan_id' => $this->plan->id,
            'amount' => $amount,
        ], now()->addMinutes(30));
    };

    $this->subscriptionCount = fn () => Subscription::withoutGlobalScopes()
        ->where('tenant_id', $this->tenant->id)->count();
});

// ─── Subscription payment callbacks ─────────────────────────────────
test('subscription callback with a forged val_id does not activate anything', function () {
    ($this->pendingSubscription)();
    ($this->gatewayReplies)(['status' => 'INVALID_TRANSACTION']);

    $this->post('/api/payment/sslcommerz/callback', ['tran_id' => 'SUB-1-1-abc', 'val_id' => 'forged', 'status' => 'VALID'])
        ->assertRedirect();

    expect(($this->subscriptionCount)())->toBe(0);
});

test('subscription callback without val_id never reaches activation', function () {
    ($this->pendingSubscription)();
    Http::fake();

    $this->post('/api/payment/sslcommerz/callback', ['tran_id' => 'SUB-1-1-abc', 'success' => true, 'status' => 'VALID']);

    expect(($this->subscriptionCount)())->toBe(0);
    Http::assertNothingSent();
});

test('a valid payment for a different transaction is rejected', function () {
    ($this->pendingSubscription)();
    ($this->gatewayReplies)(['tran_id' => 'SUB-9-9-other']);

    $this->post('/api/payment/sslcommerz/callback', ['tran_id' => 'SUB-1-1-abc', 'val_id' => 'v1']);

    expect(($this->subscriptionCount)())->toBe(0);
});

test('a payment of a smaller amount is rejected', function () {
    ($this->pendingSubscription)();
    ($this->gatewayReplies)(['amount' => '1.00']);

    $this->post('/api/payment/sslcommerz/callback', ['tran_id' => 'SUB-1-1-abc', 'val_id' => 'v1']);

    expect(($this->subscriptionCount)())->toBe(0);
});

test('a verified payment activates once even when redirect and IPN both arrive', function () {
    ($this->pendingSubscription)();
    ($this->gatewayReplies)();

    $payload = ['tran_id' => 'SUB-1-1-abc', 'val_id' => 'v1'];

    $this->post('/api/payment/sslcommerz/callback', $payload)->assertRedirect();
    $this->postJson('/api/payment/sslcommerz/ipn', $payload)->assertOk();

    expect(($this->subscriptionCount)())->toBe(1)
        ->and($this->tenant->fresh()->is_active)->toBeTrue();
});

test('bkash callback cannot activate subscriptions', function () {
    ($this->pendingSubscription)();

    $this->postJson('/api/payment/bkash/callback', ['tran_id' => 'SUB-1-1-abc', 'success' => true])
        ->assertStatus(501);

    expect(($this->subscriptionCount)())->toBe(0);
});

// ─── Tenant-initiated flows ─────────────────────────────────────────
test('manual payment verification does not activate a subscription', function () {
    $user = User::factory()->restaurantAdmin()->create(['tenant_id' => $this->tenant->id]);
    $this->tenant->update(['is_active' => true]);
    ($this->pendingSubscription)();

    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($user))
        ->postJson('/api/subscription/verify', ['tran_id' => 'SUB-1-1-abc', 'payment_ref' => 'I-PAID-TRUST-ME'])
        ->assertOk()
        ->assertJsonPath('data.status', 'pending_review');

    expect(($this->subscriptionCount)())->toBe(0);
});

test('an unconfigured gateway does not hand out free subscriptions in production', function () {
    config(['saas.payment_gateways.sslcommerz.enabled' => false]);
    app()->detectEnvironment(fn () => 'production');

    $user = User::factory()->restaurantAdmin()->create(['tenant_id' => $this->tenant->id]);
    $this->tenant->update(['is_active' => true]);

    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($user))
        ->postJson('/api/subscription/pay', ['plan_id' => $this->plan->id])
        ->assertStatus(503);

    expect(($this->subscriptionCount)())->toBe(0);
});

// ─── Order payments ─────────────────────────────────────────────────
function orderAwaitingPayment($test): Order
{
    $test->tenant->update([
        'payment_sslcommerz_enabled' => true,
        'payment_sslcommerz_store_id' => 'tenant-store',
        'payment_sslcommerz_store_password' => 'tenant-password',
    ]);

    $category = Category::factory()->create(['tenant_id' => $test->tenant->id]);
    $item = MenuItem::factory()->create([
        'tenant_id' => $test->tenant->id, 'category_id' => $category->id, 'price' => 200, 'is_active' => true,
    ]);

    $order = (new BillingService(new VatCalculationService, new InvoiceNumberService))->createOrder($test->tenant, [
        'type' => 'parcel',
        'items' => [['menu_item_id' => $item->id, 'qty' => 1]],
        'payment_method' => 'online',
    ]);

    $order->update([
        'transaction_id' => "ORDER-{$order->order_number}-1700000000",
        'payment_gateway' => 'sslcommerz',
    ]);

    return $order->fresh();
}

test('order is marked paid only when tran_id and amount match the gateway record', function () {
    $order = orderAwaitingPayment($this);
    $tranId = $order->transaction_id;

    // Cheap valid payment replayed against this order
    ($this->gatewayReplies)(['tran_id' => $tranId, 'amount' => '5.00']);
    $this->postJson('/api/payment/sslcommerz/ipn', ['tran_id' => $tranId, 'val_id' => 'cheap'])->assertStatus(400);
    expect($order->fresh()->payment_status)->toBe('pending');

    // Genuine payment
    ($this->gatewayReplies)(['tran_id' => $tranId, 'amount' => number_format((float) $order->grand_total, 2, '.', '')]);
    $this->postJson('/api/payment/sslcommerz/ipn', ['tran_id' => $tranId, 'val_id' => 'real'])->assertOk();
    expect($order->fresh()->payment_status)->toBe('paid');
});

test('order payment callback trusts the gateway, not a status field in the request', function () {
    $order = orderAwaitingPayment($this);
    $tranId = $order->transaction_id;

    ($this->gatewayReplies)(['status' => 'FAILED', 'tran_id' => $tranId]);
    $this->postJson('/api/payment/sslcommerz/ipn', ['tran_id' => $tranId, 'val_id' => 'x', 'status' => 'VALID'])
        ->assertStatus(400);

    expect($order->fresh()->payment_status)->toBe('pending');
});

test('tenant gateway credentials are encrypted and never serialized', function () {
    $this->tenant->update([
        'payment_sslcommerz_enabled' => true,
        'payment_sslcommerz_store_id' => 'tenant-store',
        'payment_sslcommerz_store_password' => 'tenant-password',
        'payment_bkash_enabled' => true,
        'payment_bkash_app_key' => 'tenant-app-key',
        'payment_bkash_app_secret' => 'tenant-app-secret',
        'payment_bkash_username' => 'tenant-user',
        'payment_bkash_password' => 'tenant-password-bkash',
    ]);

    $encryptedPassword = DB::table('tenants')->where('id', $this->tenant->id)->value('payment_bkash_app_secret');
    $freshTenant = $this->tenant->fresh();
    $serialized = $freshTenant->toArray();

    expect($encryptedPassword)->not->toBe('tenant-app-secret')
        ->and($serialized)->not->toHaveKey('payment_bkash_app_secret')
        ->and($freshTenant->available_payment_gateways)->toBe(['sslcommerz', 'bkash'])
        ->and($freshTenant->payment_gateway_credentials)->toBe(['sslcommerz' => true, 'bkash' => true]);
});

test('tenant sslcommerz credentials are used instead of the platform gateway', function () {
    $order = orderAwaitingPayment($this);
    Http::fake([
        '*gwprocess/v4/api.php' => Http::response([
            'status' => 'SUCCESS',
            'GatewayPageURL' => 'https://gateway.test/checkout',
        ]),
    ]);

    $result = app(OrderPaymentService::class)->initiate($order, 'sslcommerz');

    expect($result['success'])->toBeTrue();
    Http::assertSent(function ($request) {
        return str_ends_with($request->url(), '/gwprocess/v4/api.php')
            && ($request->data()['store_id'] ?? null) === 'tenant-store'
            && ($request->data()['store_passwd'] ?? null) === 'tenant-password';
    });
});

test('sslcommerz order callbacks validate with the owning tenant credentials', function () {
    $order = orderAwaitingPayment($this);
    $tranId = $order->transaction_id;
    ($this->gatewayReplies)(['tran_id' => $tranId, 'amount' => number_format((float) $order->grand_total, 2, '.', '')]);

    $this->postJson('/api/payment/sslcommerz/ipn', ['tran_id' => $tranId, 'val_id' => 'tenant-validation'])
        ->assertOk();

    Http::assertSent(function ($request) {
        if (!str_contains($request->url(), 'validationserverAPI.php')) {
            return false;
        }

        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return ($query['store_id'] ?? null) === 'tenant-store'
            && ($query['store_passwd'] ?? null) === 'tenant-password';
    });
});

test('bKash order callback verifies the executed payment before marking it paid', function () {
    $this->tenant->update([
        'payment_bkash_enabled' => true,
        'payment_bkash_app_key' => 'tenant-app-key',
        'payment_bkash_app_secret' => 'tenant-app-secret',
        'payment_bkash_username' => 'tenant-user',
        'payment_bkash_password' => 'tenant-password-bkash',
    ]);
    $order = orderAwaitingPayment($this);
    $tranId = "ORDER-{$order->order_number}-1700000000";
    $order->update([
        'payment_gateway' => 'bkash',
        'transaction_id' => $tranId,
        'gateway_payment_id' => 'bkash-payment-123',
    ]);

    Http::fake([
        '*token/grant' => Http::response(['statusCode' => '0000', 'id_token' => 'test-token']),
        '*execute/bkash-payment-123' => Http::response([
            'statusCode' => '0000',
            'transactionStatus' => 'Completed',
            'paymentID' => 'bkash-payment-123',
            'merchantInvoiceNumber' => $tranId,
            'currency' => 'BDT',
            'amount' => number_format((float) $order->grand_total, 2, '.', ''),
            'trxID' => 'BKASH-TRX-123',
        ]),
    ]);

    $this->get('/api/payment/bkash/callback?paymentID=bkash-payment-123&status=success')
        ->assertRedirectContains('/order/' . $order->order_number);

    expect($order->fresh()->payment_status)->toBe('paid')
        ->and($order->fresh()->gateway_transaction_reference)->toBe('BKASH-TRX-123')
        ->and($order->fresh()->transaction_id)->toBe($tranId);
});

test('bKash order callback rejects an amount mismatch', function () {
    $this->tenant->update([
        'payment_bkash_enabled' => true,
        'payment_bkash_app_key' => 'tenant-app-key',
        'payment_bkash_app_secret' => 'tenant-app-secret',
        'payment_bkash_username' => 'tenant-user',
        'payment_bkash_password' => 'tenant-password-bkash',
    ]);
    $order = orderAwaitingPayment($this);
    $tranId = "ORDER-{$order->order_number}-1700000000";
    $order->update([
        'payment_gateway' => 'bkash',
        'transaction_id' => $tranId,
        'gateway_payment_id' => 'bkash-payment-456',
    ]);

    Http::fake([
        '*token/grant' => Http::response(['statusCode' => '0000', 'id_token' => 'test-token']),
        '*execute/bkash-payment-456' => Http::response([
            'statusCode' => '0000',
            'transactionStatus' => 'Completed',
            'paymentID' => 'bkash-payment-456',
            'merchantInvoiceNumber' => $tranId,
            'currency' => 'BDT',
            'amount' => '1.00',
            'trxID' => 'BKASH-TRX-456',
        ]),
    ]);

    $this->get('/api/payment/bkash/callback?paymentID=bkash-payment-456&status=success')
        ->assertRedirectContains('payment=failed');

    expect($order->fresh()->payment_status)->toBe('pending');
});

test('tenant online checkout is unavailable in platform collection mode', function () {
    $this->tenant->update([
        'payment_mode' => 'platform',
        'payment_sslcommerz_enabled' => true,
        'payment_sslcommerz_store_id' => 'tenant-store',
        'payment_sslcommerz_store_password' => 'tenant-password',
    ]);

    expect($this->tenant->fresh()->available_payment_gateways)->toBe([]);
});

test('customer online order is rejected before creation when that tenant has no gateway', function () {
    $this->tenant->update(['is_active' => true]);
    Subscription::factory()->create(['tenant_id' => $this->tenant->id]);
    $category = Category::factory()->create(['tenant_id' => $this->tenant->id]);
    $item = MenuItem::factory()->create([
        'tenant_id' => $this->tenant->id,
        'category_id' => $category->id,
        'price' => 200,
        'is_active' => true,
    ]);

    $this->postJson("/api/customer/restaurant/{$this->tenant->slug}/order", [
        'type' => 'parcel',
        'customer_name' => 'Customer',
        'customer_phone' => '01700000000',
        'payment_method' => 'online',
        'payment_gateway' => 'sslcommerz',
        'items' => [['menu_item_id' => $item->id, 'qty' => 1]],
    ])->assertStatus(422);

    expect(Order::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->count())->toBe(0);
});

test('customer bKash order is created with a tenant-specific checkout session', function () {
    $this->tenant->update([
        'is_active' => true,
        'payment_bkash_enabled' => true,
        'payment_bkash_app_key' => 'tenant-app-key',
        'payment_bkash_app_secret' => 'tenant-app-secret',
        'payment_bkash_username' => 'tenant-user',
        'payment_bkash_password' => 'tenant-password-bkash',
    ]);
    Subscription::factory()->create(['tenant_id' => $this->tenant->id]);
    $category = Category::factory()->create(['tenant_id' => $this->tenant->id]);
    $item = MenuItem::factory()->create([
        'tenant_id' => $this->tenant->id,
        'category_id' => $category->id,
        'price' => 200,
        'is_active' => true,
    ]);
    Http::fake([
        '*token/grant' => Http::response(['statusCode' => '0000', 'id_token' => 'test-token']),
        '*tokenized/checkout/create' => Http::response([
            'statusCode' => '0000',
            'paymentID' => 'bkash-new-payment',
            'bkashURL' => 'https://sandbox.bka.sh/checkout',
        ]),
    ]);

    $response = $this->postJson("/api/customer/restaurant/{$this->tenant->slug}/order", [
        'type' => 'parcel',
        'customer_name' => 'Customer',
        'customer_phone' => '01700000000',
        'payment_method' => 'online',
        'payment_gateway' => 'bkash',
        'items' => [['menu_item_id' => $item->id, 'qty' => 1]],
    ])->assertCreated()
        ->assertJsonPath('data.payment_gateway', 'bkash')
        ->assertJsonPath('data.payment_url', 'https://sandbox.bka.sh/checkout');

    $order = Order::withoutGlobalScopes()
        ->where('order_number', $response->json('data.order_number'))
        ->firstOrFail();

    expect($order->payment_status)->toBe('pending')
        ->and($order->gateway_payment_id)->toBe('bkash-new-payment')
        ->and($order->payment_gateway)->toBe('bkash');

    Http::assertSent(function ($request) {
        return str_ends_with($request->url(), '/tokenized/checkout/create')
            && $request->hasHeader('Authorization', ['test-token'])
            && $request->hasHeader('X-APP-Key', ['tenant-app-key']);
    });
});

test('customer can retry a tenant gateway session after initiation fails', function () {
    $this->tenant->update([
        'is_active' => true,
        'payment_sslcommerz_enabled' => true,
        'payment_sslcommerz_store_id' => 'tenant-store',
        'payment_sslcommerz_store_password' => 'tenant-password',
    ]);
    Subscription::factory()->create(['tenant_id' => $this->tenant->id]);
    $category = Category::factory()->create(['tenant_id' => $this->tenant->id]);
    $item = MenuItem::factory()->create([
        'tenant_id' => $this->tenant->id,
        'category_id' => $category->id,
        'price' => 200,
        'is_active' => true,
    ]);
    Http::fake([
        '*gwprocess/v4/api.php' => Http::response([
            'status' => 'FAILED',
            'failedreason' => 'Temporary gateway error',
        ]),
    ]);

    $response = $this->postJson("/api/customer/restaurant/{$this->tenant->slug}/order", [
        'type' => 'parcel',
        'customer_name' => 'Customer',
        'customer_phone' => '01700000000',
        'payment_method' => 'online',
        'payment_gateway' => 'sslcommerz',
        'items' => [['menu_item_id' => $item->id, 'qty' => 1]],
    ])->assertCreated()
        ->assertJsonPath('data.payment_error', 'Temporary gateway error');

    $orderNumber = $response->json('data.order_number');
    $accessToken = $response->json('data.access_token');

    Http::swap(new \Illuminate\Http\Client\Factory);
    Http::fake([
        '*gwprocess/v4/api.php' => Http::response([
            'status' => 'SUCCESS',
            'GatewayPageURL' => 'https://gateway.test/retry',
        ]),
    ]);

    $this->postJson('/api/payment/order/initiate', [
        'order_number' => $orderNumber,
        'access_token' => $accessToken,
        'payment_gateway' => 'sslcommerz',
    ])->assertOk()
        ->assertJsonPath('data.payment_url', 'https://gateway.test/retry');

    $order = Order::withoutGlobalScopes()->where('order_number', $orderNumber)->firstOrFail();
    expect($order->payment_status)->toBe('pending')
        ->and($order->payment_gateway)->toBe('sslcommerz')
        ->and($order->transaction_id)->not->toBeNull();
});

test('super admin can manage tenant gateway credentials without exposing secrets', function () {
    $admin = User::factory()->superAdmin()->create();
    $headers = ['Authorization' => 'Bearer ' . auth('api')->login($admin)];

    $response = $this->withHeaders($headers)->putJson("/api/admin/tenants/{$this->tenant->id}", [
        'payment_bkash_enabled' => true,
        'payment_bkash_app_key' => 'configured-app-key',
        'payment_bkash_app_secret' => 'configured-app-secret',
        'payment_bkash_username' => 'configured-username',
        'payment_bkash_password' => 'configured-password',
    ])->assertOk();

    expect($response->json('data.payment_gateway_credentials.bkash'))->toBeTrue()
        ->and($response->json('data'))->not->toHaveKey('payment_bkash_app_secret')
        ->and($this->tenant->fresh()->available_payment_gateways)->toContain('bkash');

    $this->withHeaders($headers)->putJson("/api/admin/tenants/{$this->tenant->id}", [
        'clear_bkash_credentials' => true,
    ])->assertOk();

    expect($this->tenant->fresh()->payment_bkash_enabled)->toBeFalse()
        ->and($this->tenant->fresh()->available_payment_gateways)->not->toContain('bkash');
});
