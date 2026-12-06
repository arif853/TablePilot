<?php

use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\User;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Illuminate\Support\Carbon;
use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\postJson;

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-03-24 00:00:00'));
});

afterEach(function () {
    Carbon::setTestNow();
});

function superAdminAuthHeaders(): array
{
    $admin = User::factory()->superAdmin()->create();
    $token = JWTAuth::fromUser($admin);

    return [$admin, ['Authorization' => "Bearer {$token}"]];
}

test('renewing a subscription extends from the current expiry and stores an audit log', function () {
    [$admin, $headers] = superAdminAuthHeaders();

    $tenant = Tenant::factory()->create([
        'is_active' => false,
    ]);

    Subscription::factory()->create([
        'tenant_id' => $tenant->id,
        'starts_at' => now()->subDays(27)->toDateString(),
        'expires_at' => now()->addDays(3)->toDateString(),
        'status' => 'active',
    ]);

    $plan = SubscriptionPlan::factory()->create([
        'name' => 'Renewal Custom Plan',
        'slug' => 'renewal-custom-plan',
        'price' => 1500.00,
        'duration_days' => 30,
    ]);

    $response = postJson("/api/admin/subscriptions/{$tenant->id}/renew", [
        'plan_id' => $plan->id,
        'plan_type' => 'custom',
        'payment_method' => 'manual',
        'payment_ref' => 'TRX-1001',
        'notes' => 'Renewed by admin',
    ], $headers);

    $renewalBase = now()->addDays(3)->startOfDay();
    $paidExpiry = $renewalBase->copy()->addDays(30);

    $response->assertCreated()
        ->assertJsonPath('data.expires_at', $paidExpiry->toDateString())
        ->assertJsonPath('data.renewal_base_date', $renewalBase->toDateString());

    assertDatabaseHas('subscriptions', [
        'tenant_id' => $tenant->id,
        'status' => 'pending',
        'plan_id' => $plan->id,
    ]);

    $pendingSubscription = Subscription::withoutGlobalScopes()
        ->where('tenant_id', $tenant->id)
        ->where('status', 'pending')
        ->firstOrFail();

    assertDatabaseHas('audit_logs', [
        'action' => 'subscription_renewed',
        'subject_type' => Subscription::class,
        'subject_id' => $pendingSubscription->id,
        'user_id' => $admin->id,
    ]);

    expect($tenant->fresh()->is_active)->toBeTrue();
    expect($pendingSubscription->expires_at->toDateString())->toBe($paidExpiry->toDateString());
});

test('adding a paid term during a future trial preserves the trial and creates a pending term', function () {
    [$admin, $headers] = superAdminAuthHeaders();
    $tenant = Tenant::factory()->create(['is_active' => true]);
    $trial = Subscription::factory()->create([
        'tenant_id' => $tenant->id,
        'is_trial' => true,
        'status' => 'active',
        'starts_at' => now()->subDay()->startOfDay(),
        'expires_at' => now()->addDays(2)->startOfDay(),
    ]);
    $tenant->update(['trial_ends_at' => $trial->expires_at]);
    $plan = SubscriptionPlan::factory()->create([
        'name' => 'Paid 30',
        'slug' => 'paid-30',
        'price' => 1999,
        'duration_days' => 30,
    ]);

    postJson("/api/admin/subscriptions/{$tenant->id}/renew", [
        'plan_id' => $plan->id,
        'payment_method' => 'manual',
        'payment_ref' => 'TRX-SCHEDULED',
    ], $headers)->assertCreated();

    expect($trial->fresh()->status)->toBe('active');

    $paid = Subscription::withoutGlobalScopes()
        ->where('tenant_id', $tenant->id)
        ->where('is_trial', false)
        ->firstOrFail();

    expect($paid->status)->toBe('pending')
        ->and($paid->starts_at->toDateString())->toBe($trial->expires_at->toDateString())
        ->and($paid->expires_at->toDateString())->toBe($trial->expires_at->copy()->addDays(30)->toDateString());
});

test('a paid term activates automatically when its scheduled start date arrives', function () {
    $tenant = Tenant::factory()->create(['is_active' => true]);
    $trial = Subscription::factory()->create([
        'tenant_id' => $tenant->id,
        'is_trial' => true,
        'status' => 'active',
        'starts_at' => now()->subDays(3),
        'expires_at' => now()->subDay(),
    ]);
    $paid = Subscription::factory()->create([
        'tenant_id' => $tenant->id,
        'is_trial' => false,
        'status' => 'pending',
        'starts_at' => now()->startOfDay(),
        'expires_at' => now()->addDays(30),
    ]);

    $status = app(\App\Services\SubscriptionService::class)->getAccessStatus($tenant);

    expect($status)->toBe('active')
        ->and($trial->fresh()->status)->toBe('expired')
        ->and($paid->fresh()->status)->toBe('active');
});
