<?php

use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\User;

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
