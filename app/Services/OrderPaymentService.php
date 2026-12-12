<?php

namespace App\Services;

use App\Models\Order;

class OrderPaymentService
{
    public function __construct(
        private SslCommerzService $sslCommerz,
        private BkashService $bkash,
    ) {}

    public function initiate(Order $order, string $gateway): array
    {
        $tenant = $order->tenant;
        if (! $tenant || ! in_array($gateway, $tenant->available_payment_gateways, true)) {
            return ['success' => false, 'error' => 'Selected payment method is not available for this restaurant'];
        }

        $tranId = 'ORDER-'.$order->order_number.'-'.time().random_int(100, 999);
        $baseUrl = rtrim(config('app.url'), '/');
        $data = [
            'amount' => $order->grand_total,
            'currency' => 'BDT',
            'tran_id' => $tranId,
            'success_url' => "{$baseUrl}/api/payment/sslcommerz/success",
            'fail_url' => "{$baseUrl}/api/payment/sslcommerz/fail",
            'cancel_url' => "{$baseUrl}/api/payment/sslcommerz/cancel",
            'ipn_url' => "{$baseUrl}/api/payment/sslcommerz/ipn",
            'callback_url' => "{$baseUrl}/api/payment/bkash/callback",
            'customer_name' => $order->customer_name ?? 'Customer',
            'customer_phone' => $order->customer_phone ?? '01700000000',
            'product_name' => "Order #{$order->order_number}",
            'num_items' => $order->items()->count(),
        ];

        $result = $gateway === 'sslcommerz'
            ? $this->sslCommerz->initiatePayment($data, $tenant)
            : $this->bkash->initiatePayment($data, $tenant);

        if (! ($result['success'] ?? false)) {
            return ['success' => false, 'error' => $result['error'] ?? 'Could not initiate payment'];
        }

        $order->update([
            'transaction_id' => $tranId,
            'payment_gateway' => $gateway,
            'gateway_payment_id' => $result['payment_id'] ?? null,
        ]);

        return [
            'success' => true,
            'payment_url' => $result['gateway_url'],
            'tran_id' => $tranId,
        ];
    }
}
