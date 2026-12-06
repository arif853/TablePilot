<?php

use App\Models\Module;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantApplication;
use App\Models\User;
use App\Services\SubscriptionService;
use Database\Seeders\ModuleSeeder;
use Illuminate\Support\Facades\Mail;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

function tenantManagementAdminHeaders(): array
{
    $admin = User::factory()->superAdmin()->create();

    return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($admin)];
}

function onboardPayload(SubscriptionPlan $plan, array $overrides = []): array
{
    return array_merge([
        'name' => 'Trial Bistro',
        'email' => 'bistro@example.test',
        'payment_mode' => 'seller',
        'admin_name' => 'Bistro Owner',
        'admin_email' => 'owner@bistro.example.test',
        'admin_password' => 'secret-pass-123',
        'plan_id' => $plan->id,
        'plan_type' => 'monthly',
        'subscription_amount' => 0,
    ], $overrides);
}

test('static tenant and subscription routes are not swallowed by the resource show routes', function () {
    $headers = tenantManagementAdminHeaders();
    Tenant::factory()->create();

    getJson('/api/admin/tenants/export', $headers)->assertOk();
    getJson('/api/admin/subscriptions/expiring-soon', $headers)
        ->assertOk()
        ->assertJsonStructure(['data' => ['critical', 'warning', 'upcoming', 'counts']]);
});

test('subscription plan features persist when created, reloaded and edited', function () {
    $headers = tenantManagementAdminHeaders();
    $features = ['QA reporting'];

    $created = postJson('/api/admin/plans', [
        'name' => 'Plan Feature Persistence',
        'slug' => 'plan-feature-persistence',
        'price' => 123.45,
        'annual_price' => 1234.56,
        'duration_days' => 30,
        'features' => $features,
    ], $headers)->assertCreated()
        ->assertJsonPath('data.features', $features);

    $planId = $created->json('data.id');

    getJson('/api/admin/plans', $headers)
        ->assertOk()
        ->assertJsonFragment(['id' => $planId, 'features' => $features]);

    $updatedFeatures = ['QA reporting', 'Custom reports'];

    putJson("/api/admin/plans/{$planId}", ['features' => $updatedFeatures], $headers)
        ->assertOk()
        ->assertJsonPath('data.features', $updatedFeatures);

    getJson('/api/admin/plans', $headers)
        ->assertOk()
        ->assertJsonFragment(['id' => $planId, 'features' => $updatedFeatures]);
});

test('subscription plan list returns the saved module count', function () {
    (new ModuleSeeder())->run();
    $plan = SubscriptionPlan::factory()->create();
    $plan->modules()->sync(Module::query()->limit(4)->pluck('id'));

    getJson('/api/admin/plans', tenantManagementAdminHeaders())
        ->assertOk()
        ->assertJsonPath('data.0.modules_count', 4);
});

test('tenant index filters by status and search and can return every tenant for dropdowns', function () {
    $headers = tenantManagementAdminHeaders();
    Tenant::factory()->create(['name' => 'Alpha Kitchen', 'is_active' => true]);
    Tenant::factory()->create(['name' => 'Beta Grill', 'is_active' => false]);
    Tenant::factory()->count(20)->create(['is_active' => true]);

    getJson('/api/admin/tenants?status=inactive', $headers)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Beta Grill');

    getJson('/api/admin/tenants?search=Alpha', $headers)
        ->assertOk()
        ->assertJsonCount(1, 'data');

    getJson('/api/admin/tenants?all=1', $headers)
        ->assertOk()
        ->assertJsonCount(22, 'data');
});

test('onboarding with start_trial creates a trial subscription that grants access', function () {
    $headers = tenantManagementAdminHeaders();
    $plan = SubscriptionPlan::factory()->create(['trial_days' => 10, 'max_users' => 7]);

    postJson('/api/admin/tenants', onboardPayload($plan, ['start_trial' => true]), $headers)
        ->assertCreated();

    $tenant = Tenant::where('email', 'bistro@example.test')->firstOrFail();
    $subscription = Subscription::withoutGlobalScopes()->where('tenant_id', $tenant->id)->sole();

    expect($subscription->is_trial)->toBeTrue()
        ->and((float) $subscription->amount)->toBe(0.0)
        ->and($subscription->expires_at->isSameDay(now()->addDays(10)))->toBeTrue()
        ->and($tenant->max_users)->toBe(7)
        ->and($tenant->trial_ends_at)->not->toBeNull()
        ->and(app(SubscriptionService::class)->getAccessStatus($tenant))->toBe('trial');
});

test('onboarding a trial requires a plan', function () {
    $headers = tenantManagementAdminHeaders();
    $plan = SubscriptionPlan::factory()->create();

    postJson('/api/admin/tenants', onboardPayload($plan, ['plan_id' => null, 'start_trial' => true]), $headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('plan_id');
});

test('approving an application on a trial plan creates a trial subscription', function () {
    Mail::fake();
    $headers = tenantManagementAdminHeaders();
    $plan = SubscriptionPlan::factory()->create(['trial_days' => 14]);
    $applicant = User::factory()->restaurantAdmin()->pending()->create(['tenant_id' => null]);

    $application = TenantApplication::create([
        'user_id' => $applicant->id,
        'plan_id' => $plan->id,
        'restaurant_name' => 'Applicant Cafe',
        'phone' => '01700000000',
        'status' => 'pending',
        'email_verified_at' => now(),
    ]);

    postJson("/api/admin/tenant-applications/{$application->id}/approve", [], $headers)->assertOk();

    $tenant = Tenant::where('email', $applicant->email)->firstOrFail();

    expect(app(SubscriptionService::class)->getAccessStatus($tenant))->toBe('trial');
});

test('approving an application whose email already belongs to a tenant returns a validation error', function () {
    Mail::fake();
    $headers = tenantManagementAdminHeaders();
    $plan = SubscriptionPlan::factory()->create();
    $applicant = User::factory()->restaurantAdmin()->pending()->create(['tenant_id' => null]);
    Tenant::factory()->create(['email' => $applicant->email]);

    $application = TenantApplication::create([
        'user_id' => $applicant->id,
        'plan_id' => $plan->id,
        'restaurant_name' => 'Duplicate Cafe',
        'phone' => '01700000000',
        'status' => 'pending',
        'email_verified_at' => now(),
    ]);

    postJson("/api/admin/tenant-applications/{$application->id}/approve", [], $headers)
        ->assertUnprocessable();

    expect($application->fresh()->status)->toBe('pending');
});

test('a rejected applicant sees a rejection notice instead of the pending approval notice at login', function () {
    Mail::fake();
    $headers = tenantManagementAdminHeaders();
    $plan = SubscriptionPlan::factory()->create();
    $applicant = User::factory()->restaurantAdmin()->pending()->create(['tenant_id' => null]);

    $application = TenantApplication::create([
        'user_id' => $applicant->id,
        'plan_id' => $plan->id,
        'restaurant_name' => 'Rejected Cafe',
        'phone' => '01700000000',
        'status' => 'verified',
        'email_verified_at' => now(),
    ]);

    postJson("/api/admin/tenant-applications/{$application->id}/reject", [], $headers)
        ->assertOk();

    postJson('/api/auth/login', [
        'email' => $applicant->email,
        'password' => 'password',
    ])->assertForbidden()
        ->assertJsonPath('errors.next_step', 'application_rejected')
        ->assertJsonPath('message', 'Your restaurant application was not approved. Please contact support for next steps.')
        ->assertJsonMissing(['message' => 'Your application is awaiting admin approval.']);
});

test('super admin can list users with their tenant and filter by status', function () {
    $headers = tenantManagementAdminHeaders();
    $tenant = Tenant::factory()->create();
    User::factory()->staff()->create(['tenant_id' => $tenant->id]);
    User::factory()->staff()->inactive()->create(['tenant_id' => $tenant->id]);

    getJson("/api/admin/users?tenant_id={$tenant->id}&status=inactive", $headers)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.tenant.id', $tenant->id);
});

test('reactivating a user respects the tenant user limit', function () {
    $headers = tenantManagementAdminHeaders();
    $tenant = Tenant::factory()->create(['max_users' => 1]);
    User::factory()->staff()->create(['tenant_id' => $tenant->id]);
    $inactive = User::factory()->staff()->inactive()->create(['tenant_id' => $tenant->id]);

    putJson("/api/admin/users/{$inactive->id}", ['status' => 'active'], $headers)
        ->assertUnprocessable();

    $tenant->update(['max_users' => 2]);

    putJson("/api/admin/users/{$inactive->id}", ['status' => 'active'], $headers)
        ->assertOk()
        ->assertJsonPath('data.status', 'active');
});

test('super admin role and status cannot be changed through the user endpoint', function () {
    $headers = tenantManagementAdminHeaders();
    $otherAdmin = User::factory()->superAdmin()->create();

    putJson("/api/admin/users/{$otherAdmin->id}", ['role' => 'staff'], $headers)
        ->assertUnprocessable();

    putJson("/api/admin/users/{$otherAdmin->id}", ['name' => 'Renamed Admin'], $headers)
        ->assertOk();
});

test('saved announcement drafts remain draft in list and details', function () {
    $headers = tenantManagementAdminHeaders();

    $created = postJson('/api/admin/announcements', [
        'title' => 'QA Schedule Dec 5',
        'body' => 'QA only: draft scheduling verification.',
        'type' => 'in_app',
        'recipients_type' => 'all',
    ], $headers)->assertCreated()
        ->assertJsonPath('data.status', 'draft');

    $id = $created->json('data.id');

    getJson('/api/admin/announcements', $headers)
        ->assertOk()
        ->assertJsonFragment(['id' => $id, 'status' => 'draft']);

    getJson("/api/admin/announcements/{$id}", $headers)
        ->assertOk()
        ->assertJsonPath('data.announcement.status', 'draft');
});

test('tenant authorized WiFi IP rejects a non-IP value', function () {
    $headers = tenantManagementAdminHeaders();
    $tenant = Tenant::factory()->create(['authorized_wifi_ip' => null]);

    putJson("/api/admin/tenants/{$tenant->id}", [
        'authorized_wifi_ip' => 'not-an-ip',
    ], $headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('authorized_wifi_ip');

    expect($tenant->fresh()->authorized_wifi_ip)->toBeNull();

    putJson("/api/admin/tenants/{$tenant->id}", [
        'authorized_wifi_ip' => '192.168.1.10, 2001:db8::1',
    ], $headers)->assertOk();

    expect($tenant->fresh()->authorized_wifi_ip)->toBe('192.168.1.10, 2001:db8::1');
});
