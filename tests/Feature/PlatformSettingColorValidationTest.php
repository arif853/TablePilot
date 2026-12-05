<?php

use App\Models\PlatformSetting;
use App\Models\User;

test('invalid platform colors are rejected without overwriting saved colors', function () {
    PlatformSetting::setValue('primary_color', '#ED802A', 'text', 'branding');
    PlatformSetting::setValue('secondary_color', '#B8560E', 'text', 'branding');

    $this->postJson('/api/admin/settings', [
        'primary_color' => '#ED802Anot-a-color',
        'secondary_color' => 'not-a-color',
    ], bearer(User::factory()->superAdmin()->create()))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['primary_color', 'secondary_color']);

    expect(PlatformSetting::query()->where('key', 'primary_color')->value('value'))
        ->toBe('#ED802A')
        ->and(PlatformSetting::query()->where('key', 'secondary_color')->value('value'))
        ->toBe('#B8560E');
});

test('platform colors accept six-digit hexadecimal values', function () {
    $this->postJson('/api/admin/settings', [
        'primary_color' => '#204060',
        'secondary_color' => '#abcdef',
    ], bearer(User::factory()->superAdmin()->create()))
        ->assertOk()
        ->assertJsonPath('data.primary_color', '#204060')
        ->assertJsonPath('data.secondary_color', '#abcdef');
});
