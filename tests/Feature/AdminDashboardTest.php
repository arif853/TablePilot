<?php

use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    if (DB::connection()->getDriverName() === 'sqlite') {
        DB::connection()->getPdo()->sqliteCreateFunction(
            'DATE_FORMAT',
            fn (string $date, string $format): string => Carbon::parse($date)->format('Y-m'),
            2,
        );
    }
});

test('super admin dashboard includes the assigned plan on recent subscriptions', function () {
    $plan = SubscriptionPlan::factory()->create(['name' => 'Professional']);
    $tenant = Tenant::factory()->create(['name' => 'Pizzame']);

    Subscription::factory()->create([
        'tenant_id' => $tenant->id,
        'plan_id' => $plan->id,
        'plan_type' => 'custom',
    ]);

    $admin = User::factory()->superAdmin()->create();

    $this->getJson('/api/dashboard', bearer($admin))
        ->assertOk()
        ->assertJsonPath('data.recent_subscriptions.0.tenant.name', 'Pizzame')
        ->assertJsonPath('data.recent_subscriptions.0.plan.name', 'Professional');
});

test('super admin dashboard groups active subscriptions by assigned plan name', function () {
    $starter = SubscriptionPlan::factory()->create(['name' => 'Starter']);
    $professional = SubscriptionPlan::factory()->create(['name' => 'Professional']);

    Subscription::factory()->create([
        'tenant_id' => Tenant::factory()->create()->id,
        'plan_id' => $starter->id,
        'plan_type' => 'custom',
    ]);
    Subscription::factory()->create([
        'tenant_id' => Tenant::factory()->create()->id,
        'plan_id' => $professional->id,
        'plan_type' => 'custom',
    ]);

    $admin = User::factory()->superAdmin()->create();

    $this->getJson('/api/dashboard', bearer($admin))
        ->assertOk()
        ->assertJsonCount(2, 'data.charts.plan_distribution')
        ->assertJsonFragment(['plan_name' => 'Starter', 'count' => 1])
        ->assertJsonFragment(['plan_name' => 'Professional', 'count' => 1]);
});
