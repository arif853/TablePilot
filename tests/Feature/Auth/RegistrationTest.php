<?php

use App\Models\SubscriptionPlan;
use App\Models\TenantApplication;
use App\Models\User;

/**
 * Registration tests
 *
 * Tests the public registration page and API endpoint.
 */

test('new users can register via api', function () {
    $plan = SubscriptionPlan::factory()->create();

    $response = $this->postJson('/api/auth/register', [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
        'restaurant_name' => 'Test Restaurant',
        'phone' => '01700000000',
        'plan_id' => $plan->id,
    ]);

    $response->assertStatus(201)
        ->assertJsonPath('data.next_step', 'verify_email');
});

test('registration requires valid email', function () {
    $response = $this->postJson('/api/auth/register', [
        'name' => 'Test',
        'email' => 'not-an-email',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ]);

    $response->assertStatus(422);
});

test('registration requires password confirmation', function () {
    $response = $this->postJson('/api/auth/register', [
        'name' => 'Test',
        'email' => 'test@example.com',
        'password' => 'password123',
    ]);

    $response->assertStatus(422);
});

test('rejected applicants can reapply with the same email', function () {
    $plan = SubscriptionPlan::factory()->create();
    $user = User::factory()->restaurantAdmin()->pending()->create([
        'email' => 'rejected@example.com',
        'email_verified_at' => now(),
    ]);
    $application = TenantApplication::create([
        'user_id' => $user->id,
        'plan_id' => $plan->id,
        'restaurant_name' => 'Old Restaurant',
        'phone' => '01700000000',
        'address' => 'Old address',
        'status' => 'rejected',
        'email_verified_at' => now(),
        'rejected_at' => now(),
    ]);

    $response = $this->postJson('/api/auth/register', [
        'name' => 'Updated Applicant',
        'email' => 'rejected@example.com',
        'password' => 'newpassword123',
        'password_confirmation' => 'newpassword123',
        'restaurant_name' => 'Updated Restaurant',
        'phone' => '01800000000',
        'address' => 'Updated address',
        'plan_id' => $plan->id,
    ]);

    $response->assertStatus(201)
        ->assertJsonPath('data.next_step', 'verify_email');

    $application->refresh();
    $user->refresh();

    expect($application->status)->toBe('submitted')
        ->and($application->restaurant_name)->toBe('Updated Restaurant')
        ->and($application->address)->toBe('Updated address')
        ->and($application->rejected_at)->toBeNull()
        ->and($user->name)->toBe('Updated Applicant')
        ->and($user->status)->toBe('pending')
        ->and($user->email_verified_at)->toBeNull();
});

test('public registration URL serves the SPA registration page', function () {
    $this->get('/register')
        ->assertOk()
        ->assertHeader('content-type', 'text/html; charset=UTF-8');
});
