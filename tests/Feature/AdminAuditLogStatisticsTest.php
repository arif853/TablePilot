<?php

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Carbon;

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-03-24 12:00:00'));
});

afterEach(function () {
    Carbon::setTestNow();
});

test('audit log statistics expose counts for the admin summary cards', function () {
    $superAdmin = User::factory()->superAdmin()->create();
    $recentUser = User::factory()->create();
    $anotherRecentUser = User::factory()->create();

    $createLog = function (?User $user, Carbon $createdAt) {
        $log = new AuditLog([
            'user_id' => $user?->id,
            'action' => 'updated',
        ]);
        $log->created_at = $createdAt;
        $log->updated_at = $createdAt;
        $log->save();
    };

    $now = now();
    $createLog($recentUser, $now->copy()->subHour());
    $createLog($anotherRecentUser, $now->copy()->subDay());
    $createLog(null, $now->copy()->subMinutes(20));
    $createLog($recentUser, $now->copy()->subDays(45));

    $token = auth('api')->login($superAdmin);

    $this->withHeader('Authorization', "Bearer {$token}")
        ->getJson('/api/admin/audit-logs/stats')
        ->assertOk()
        ->assertJsonPath('data.total_logs', 4)
        ->assertJsonPath('data.today', 2)
        ->assertJsonPath('data.this_week', 3)
        ->assertJsonPath('data.unique_users', 2)
        ->assertJsonPath('data.total', 3);
});
