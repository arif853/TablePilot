<?php

namespace App\Services;

use App\Models\Tenant;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class BkashService
{
    public function isEnabled(Tenant $tenant): bool
    {
        return in_array('bkash', $tenant->available_payment_gateways, true);
    }

    public function initiatePayment(array $data, Tenant $tenant): array
    {
        if (! $this->isEnabled($tenant)) {
            return ['success' => false, 'error' => 'bKash is not configured for this restaurant'];
        }

        try {
            $token = $this->grantToken($tenant);

            if (! $token) {
                return ['success' => false, 'error' => 'Could not authenticate with bKash'];
            }

            $response = Http::acceptJson()
                ->withHeaders([
                    'Authorization' => $token,
                    'X-APP-Key' => $tenant->payment_bkash_app_key,
                ])
                ->post($this->baseUrl($tenant).'/tokenized/checkout/create', [
                    'mode' => '0011',
                    'payerReference' => $data['customer_phone'] ?? 'Customer',
                    'callbackURL' => $data['callback_url'],
                    'amount' => number_format((float) $data['amount'], 2, '.', ''),
                    'currency' => 'BDT',
                    'intent' => 'sale',
                    'merchantInvoiceNumber' => $data['tran_id'],
                ]);

            $result = $response->json() ?? [];
            if (! $response->successful()
                || ($result['statusCode'] ?? null) !== '0000'
                || empty($result['paymentID'])
                || empty($result['bkashURL'])) {
                Log::warning('bKash payment initiation failed', [
                    'tenant_id' => $tenant->id,
                    'status_code' => $result['statusCode'] ?? null,
                ]);

                return ['success' => false, 'error' => 'Could not initiate bKash payment'];
            }

            return [
                'success' => true,
                'gateway_url' => $result['bkashURL'],
                'payment_id' => $result['paymentID'],
            ];
        } catch (\Exception $e) {
            Log::error('bKash payment initiation exception', [
                'tenant_id' => $tenant->id,
                'error' => $e->getMessage(),
            ]);

            return ['success' => false, 'error' => 'Payment service unavailable'];
        }
    }

    public function executePayment(string $paymentId, Tenant $tenant): ?array
    {
        if (! $this->isEnabled($tenant) || $paymentId === '') {
            return null;
        }

        try {
            $token = $this->grantToken($tenant);
            if (! $token) {
                return null;
            }

            $response = Http::acceptJson()
                ->withHeaders([
                    'Authorization' => $token,
                    'X-APP-Key' => $tenant->payment_bkash_app_key,
                ])
                ->post($this->baseUrl($tenant).'/tokenized/checkout/execute/'.rawurlencode($paymentId));

            $result = $response->json() ?? [];
            if (! $response->successful() || ($result['statusCode'] ?? null) !== '0000') {
                Log::warning('bKash payment execution failed', [
                    'tenant_id' => $tenant->id,
                    'status_code' => $result['statusCode'] ?? null,
                ]);

                return null;
            }

            return $result;
        } catch (\Exception $e) {
            Log::error('bKash payment execution exception', [
                'tenant_id' => $tenant->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function grantToken(Tenant $tenant): ?string
    {
        $response = Http::acceptJson()
            ->withHeaders([
                'username' => $tenant->payment_bkash_username,
                'password' => $tenant->payment_bkash_password,
                'X-APP-Key' => $tenant->payment_bkash_app_key,
            ])
            ->post($this->baseUrl($tenant).'/tokenized/checkout/token/grant', [
                'app_key' => $tenant->payment_bkash_app_key,
                'app_secret' => $tenant->payment_bkash_app_secret,
            ]);

        $result = $response->json() ?? [];

        return $response->successful() && ($result['statusCode'] ?? null) === '0000'
            ? ($result['id_token'] ?? null)
            : null;
    }

    private function baseUrl(Tenant $tenant): string
    {
        return $tenant->payment_bkash_sandbox
            ? 'https://tokenized.sandbox.bka.sh/v1.2.0-beta'
            : 'https://tokenized.pay.bka.sh/v1.2.0-beta';
    }
}
