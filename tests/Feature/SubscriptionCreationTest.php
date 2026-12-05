<?php

use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;

test('super admins can create subscriptions using a saved custom-duration plan', function () {
    $admin = User::factory()->superAdmin()->create();
    $tenant = Tenant::factory()->create();
    $plan = SubscriptionPlan::factory()->create([
        'name' => 'QA Thirty Day Plan',
        'slug' => 'qa-thirty-day-plan',
        'price' => 123.45,
        'duration_days' => 30,
    ]);

    $expectedExpiry = now()->addDays(30)->toDateString();

    $response = $this->postJson('/api/admin/subscriptions', [
        'tenant_id' => $tenant->id,
        'plan_id' => $plan->id,
        'plan_type' => 'custom',
        'amount' => 123.45,
        'payment_method' => 'manual',
        'payment_ref' => 'QA-PLAN-30',
    ], bearer($admin))
        ->assertCreated()
        ->assertJsonPath('data.plan_id', $plan->id)
        ->assertJsonPath('data.plan_type', 'custom');

    expect(Subscription::query()->where('tenant_id', $tenant->id)->count())->toBe(1);
    expect(Carbon::parse($response->json('data.expires_at'))
        ->setTimezone(config('app.timezone'))
        ->toDateString())->toBe($expectedExpiry);
});

test('custom days are still required when no saved plan is selected', function () {
    $admin = User::factory()->superAdmin()->create();
    $tenant = Tenant::factory()->create();

    $this->postJson('/api/admin/subscriptions', [
        'tenant_id' => $tenant->id,
        'plan_type' => 'custom',
        'payment_method' => 'manual',
    ], bearer($admin))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['custom_days']);
});
