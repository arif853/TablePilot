<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateTenantRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Only super admin can update tenants
        return $this->user() && $this->user()->isSuperAdmin();
    }

    public function rules(): array
    {
        $tenantId = $this->route('tenant');

        return [
            'name' => 'sometimes|string|max:255',
            'email' => "sometimes|email|unique:tenants,email,{$tenantId}",
            'phone' => 'nullable|string|max:20',
            'address' => 'nullable|string|max:500',
            'logo' => 'nullable|image|max:2048',
            'authorized_wifi_ip' => [
                'nullable',
                'string',
                'max:255',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if ($value === null || trim((string) $value) === '') {
                        return;
                    }

                    foreach (explode(',', (string) $value) as $ip) {
                        $ip = trim($ip);
                        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
                            $fail('Authorized WiFi IP must contain only valid IPv4 or IPv6 addresses separated by commas.');
                            return;
                        }
                    }
                },
            ],
            'payment_mode' => 'nullable|in:platform,seller',
            'commission_rate' => 'nullable|numeric|min:0|max:100',
            'tax_rate' => 'nullable|numeric|min:0|max:100',
            'max_users' => 'nullable|integer|min:1|max:999',
            'is_active' => 'sometimes|boolean',
        ];
    }
}
