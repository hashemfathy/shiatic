<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class KashierService
{
    public function getMid(): string
    {
        return Setting::get('kashier_mid') ?: config('kashier.mid', 'MID-48236-645');
    }

    public function getApiKey(): string
    {
        return Setting::get('kashier_api_key') ?: config('kashier.api_key', '');
    }

    public function getSecretKey(): string
    {
        return Setting::get('kashier_secret_key') ?: config('kashier.secret_key', '');
    }

    public function getMode(): string
    {
        return Setting::get('kashier_mode') ?: config('kashier.mode', 'test');
    }

    public function getBaseUrl(): string
    {
        $mode = $this->getMode();
        $endpoints = config('kashier.endpoints', []);
        return $endpoints[$mode] ?? ($mode === 'live' ? 'https://api.kashier.io' : 'https://test-api.kashier.io');
    }

    public function getCommissionPercent(): float
    {
        $val = Setting::get('kashier_commission_percent');
        return $val !== null ? (float) $val : (float) config('kashier.commission_percent', 2.75);
    }

    public function getCommissionFixed(): float
    {
        $val = Setting::get('kashier_commission_fixed');
        return $val !== null ? (float) $val : (float) config('kashier.commission_fixed', 3.00);
    }

    /**
     * Calculate the gross amount to charge on Kashier
     * Formula: Gross = (Net + FixedFee) / (1 - (Percent / 100))
     * Example: for 720 EGP net, with 2.75% + 3 EGP:
     * (720 + 3) / (1 - 0.0275) = 743.44 EGP
     * When Kashier deducts 2.75% + 3 EGP (23.44 EGP), the clinic receives exactly 720.00 EGP net!
     */
    public function calculateGrossAmount(float $netAmount): float
    {
        if ($netAmount <= 0) {
            return 0.0;
        }

        $percent = $this->getCommissionPercent();
        $fixed = $this->getCommissionFixed();

        if ($percent <= 0 && $fixed <= 0) {
            return (float) ceil($netAmount);
        }

        $rate = $percent / 100.0;
        if ($rate >= 1.0) {
            return (float) ceil($netAmount + $fixed);
        }

        $gross = ($netAmount + $fixed) / (1.0 - $rate);
        return (float) ceil($gross);
    }

    /**
     * Create a payment session in Kashier v3
     */
    public function createPaymentSession(array $orderData): array
    {
        $endpoint = rtrim($this->getBaseUrl(), '/') . '/v3/payment/sessions';
        $mid = $this->getMid();
        $apiKey = $this->getApiKey();
        $secretKey = $this->getSecretKey();

        $payload = [
            'amount' => (string) number_format((float) $orderData['amount'], 2, '.', ''),
            'currency' => $orderData['currency'] ?? config('kashier.currency', 'EGP'),
            'order' => (string) $orderData['order_id'],
            'merchantId' => $mid,
            'merchantRedirect' => $orderData['redirect_url'] ?? route('payment.kashier.callback'),
            'serverWebhook' => $orderData['webhook_url'] ?? route('payment.kashier.webhook'),
            'type' => 'one-time',
            'allowedMethods' => 'card,wallet',
            'customer' => [
                'reference' => (string) ($orderData['customer']['reference'] ?? 'cust-' . time()),
                'name' => (string) ($orderData['customer']['name'] ?? 'Client'),
                'email' => (string) ($orderData['customer']['email'] ?? 'booking@shiatic.com'),
                'phone' => (string) ($orderData['customer']['phone'] ?? '01000000000'),
            ],
        ];

        Log::info('Kashier creating payment session: ', ['endpoint' => $endpoint, 'order' => $orderData['order_id'], 'amount' => $payload['amount']]);

        $response = Http::withHeaders([
            'Authorization' => $secretKey,
            'api-key' => $apiKey,
            'Content-Type' => 'application/json',
        ])->timeout(30)->post($endpoint, $payload);

        if ($response->successful()) {
            $data = $response->json();
            Log::info('Kashier session created successfully: ', ['sessionId' => $data['_id'] ?? null, 'sessionUrl' => $data['sessionUrl'] ?? null]);
            return [
                'success' => true,
                'session_url' => $data['sessionUrl'] ?? null,
                'session_id' => $data['_id'] ?? null,
                'data' => $data,
            ];
        }

        $errorBody = $response->body();
        Log::error('Kashier session creation failed: ' . $errorBody);

        return [
            'success' => false,
            'message' => 'تعذر الاتصال ببوابة الدفع كاشير: ' . ($response->json('message') ?? $errorBody),
            'raw' => $errorBody,
        ];
    }

    /**
     * Verify incoming HMAC-SHA256 signature from Kashier
     */
    public function verifySignature(array $params): bool
    {
        if (empty($params['signature'])) {
            return false;
        }

        $receivedSignature = (string) $params['signature'];
        unset($params['signature']);

        // Remove parameters that might be added by browser/laravel routing
        unset($params['mode']);

        uksort($params, 'strcmp');

        // Build standard query string
        $queryString = [];
        foreach ($params as $key => $value) {
            if (is_array($value)) continue;
            $queryString[] = $key . '=' . $value;
        }
        $payloadRaw = implode('&', $queryString);

        $apiKey = $this->getApiKey();
        $secretKey = $this->getSecretKey();

        // Check with API key
        $calcWithApiKey = hash_hmac('sha256', $payloadRaw, $apiKey);
        if (hash_equals($calcWithApiKey, $receivedSignature)) {
            return true;
        }

        // Check with urlencoded values
        $queryStringEncoded = [];
        foreach ($params as $key => $value) {
            if (is_array($value)) continue;
            $queryStringEncoded[] = $key . '=' . urlencode((string)$value);
        }
        $payloadEncoded = implode('&', $queryStringEncoded);
        $calcEncodedWithApiKey = hash_hmac('sha256', $payloadEncoded, $apiKey);
        if (hash_equals($calcEncodedWithApiKey, $receivedSignature)) {
            return true;
        }

        // Also check with secret key if different
        if ($secretKey) {
            $calcWithSecret = hash_hmac('sha256', $payloadRaw, $secretKey);
            if (hash_equals($calcWithSecret, $receivedSignature)) {
                return true;
            }
            $calcEncodedWithSecret = hash_hmac('sha256', $payloadEncoded, $secretKey);
            if (hash_equals($calcEncodedWithSecret, $receivedSignature)) {
                return true;
            }
        }

        Log::warning('Kashier signature mismatch', [
            'received' => $receivedSignature,
            'calc_api_key' => $calcWithApiKey,
            'payload_sample' => $payloadRaw,
        ]);

        return false;
    }

    /**
     * Check if a status string from Kashier indicates a successful/approved payment
     */
    public function isPaidStatus(?string $status): bool
    {
        if (!$status) {
            return false;
        }

        return in_array(strtoupper(trim($status)), [
            'SUCCESS',
            'APPROVED',
            'CAPTURED',
            'PAID',
            'COMPLETED',
        ], true);
    }

    /**
     * Query Kashier v3 API for the payment status of a specific session ID
     */
    public function getSessionPaymentStatus(string $sessionId): array
    {
        $sessionId = trim($sessionId);
        if ($sessionId === '') {
            return ['success' => false, 'is_paid' => false, 'message' => 'Session ID فارغ'];
        }

        $baseUrl = rtrim($this->getBaseUrl(), '/');
        $apiKey = $this->getApiKey();
        $secretKey = $this->getSecretKey();

        $headers = [
            'Authorization' => $secretKey,
            'api-key' => $apiKey,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ];

        // Try v3 payment session endpoints (/v3/payment/sessions/{id}/payment and /v3/payment/sessions/{id})
        $endpointsToTry = [
            "{$baseUrl}/v3/payment/sessions/{$sessionId}/payment",
            "{$baseUrl}/v3/payment/sessions/{$sessionId}",
        ];

        $lastError = null;

        foreach ($endpointsToTry as $endpoint) {
            try {
                $response = Http::withHeaders($headers)->timeout(20)->get($endpoint);

                if ($response->successful()) {
                    $json = $response->json() ?? [];
                    $data = $json['data'] ?? $json['response'] ?? $json;

                    $status = (string) (
                        $data['status']
                        ?? $data['paymentStatus']
                        ?? $json['status']
                        ?? $json['paymentStatus']
                        ?? data_get($data, 'payment.status')
                        ?? data_get($data, 'transaction.status')
                        ?? ''
                    );

                    // Also inspect history/transactions array if present in session response
                    $transactions = $data['transactions'] ?? $data['history'] ?? data_get($data, 'payment.transactions') ?? [];
                    $approvedTx = null;
                    if (is_array($transactions)) {
                        foreach ($transactions as $tx) {
                            if (!is_array($tx)) {
                                continue;
                            }
                            $txStatus = (string) ($tx['status'] ?? $tx['paymentStatus'] ?? '');
                            if ($this->isPaidStatus($txStatus)) {
                                $approvedTx = $tx;
                                $status = $txStatus;
                            }
                        }
                    }

                    $isPaid = $this->isPaidStatus($status);

                    $transactionId = (string) (
                        ($approvedTx['transactionId'] ?? $approvedTx['kashierTxnId'] ?? $approvedTx['id'] ?? null)
                        ?? $data['transactionId']
                        ?? $data['kashierTxnId']
                        ?? data_get($data, 'payment.transactionId')
                        ?? data_get($data, 'transaction.transactionId')
                        ?? data_get($data, 'transaction.id')
                        ?? $data['orderId']
                        ?? $data['order']
                        ?? ''
                    );

                    $orderId = (string) (
                        $data['merchantOrderId']
                        ?? $data['orderId']
                        ?? $data['order']
                        ?? data_get($data, 'paymentParams.order')
                        ?? ''
                    );

                    $amount = (float) (
                        ($approvedTx['amount'] ?? null)
                        ?? $data['amount']
                        ?? data_get($data, 'paymentParams.amount')
                        ?? 0
                    );

                    if ($isPaid) {
                        return [
                            'success' => true,
                            'is_paid' => true,
                            'status' => strtoupper($status),
                            'transaction_id' => $transactionId ?: $orderId ?: $sessionId,
                            'order_id' => $orderId,
                            'amount' => $amount,
                            'raw' => $json,
                        ];
                    }

                    $lastError = 'حالة الجلسة في كاشير: ' . ($status ?: 'غير مدفوعة');
                } else {
                    $lastError = 'HTTP ' . $response->status() . ': ' . $response->body();
                }
            } catch (\Throwable $e) {
                $lastError = $e->getMessage();
                Log::warning("Kashier session status check error ({$endpoint}): " . $e->getMessage());
            }
        }

        return [
            'success' => false,
            'is_paid' => false,
            'message' => $lastError ?? 'لم يتم العثور على معاملة مدفوعة لهذه الجلسة',
        ];
    }

    /**
     * Verify all stored Kashier sessions for a booking Request model
     */
    public function verifyBookingPayment(\App\Models\Request $booking): array
    {
        if (empty($booking->payment_meta) && $booking->exists) {
            $booking = $booking->fresh() ?? $booking;
        }

        if ($booking->isKashierPaidVerified()) {
            return [
                'is_paid' => true,
                'transaction_id' => $booking->transaction_id,
                'amount' => (float) ($booking->paid_amount ?: $booking->deposit),
                'message' => 'الطلب مسجل كمدفوع بالفعل برقم عملية: ' . $booking->transaction_id,
            ];
        }

        $meta = [];
        if (!empty($booking->payment_meta)) {
            $decoded = is_string($booking->payment_meta)
                ? json_decode($booking->payment_meta, true)
                : (array) $booking->payment_meta;
            if (is_array($decoded)) {
                $meta = $decoded;
            }
        }

        $sessionsToCheck = [];

        if (!empty($meta['session_id'])) {
            $sessionsToCheck[] = [
                'session_id' => (string) $meta['session_id'],
                'order_id' => (string) ($meta['order_id'] ?? ''),
            ];
        }

        if (!empty($meta['history']) && is_array($meta['history'])) {
            // Check newest sessions first
            foreach (array_reverse($meta['history']) as $item) {
                if (!empty($item['session_id'])) {
                    $sessionsToCheck[] = [
                        'session_id' => (string) $item['session_id'],
                        'order_id' => (string) ($item['order_id'] ?? ''),
                    ];
                }
            }
        }

        // Deduplicate by session_id
        $uniqueSessions = [];
        foreach ($sessionsToCheck as $s) {
            $uniqueSessions[$s['session_id']] = $s;
        }

        if (empty($uniqueSessions)) {
            return [
                'is_paid' => false,
                'message' => 'لا يوجد معرّف جلسة دفع (session_id) مسجل لهذا الطلب في النظام للتحقق منه تلقائياً.',
            ];
        }

        $lastMessage = 'لم يتم العثور على معاملة ناجحة.';
        foreach ($uniqueSessions as $sessionId => $sessionInfo) {
            $result = $this->getSessionPaymentStatus($sessionId);
            if (!empty($result['is_paid'])) {
                $txId = !empty($result['transaction_id'])
                    ? $result['transaction_id']
                    : ($sessionInfo['order_id'] ?: ('KASHIER-' . $booking->id));
                $amount = !empty($result['amount']) && $result['amount'] > 0
                    ? (float) $result['amount']
                    : (float) $booking->deposit;

                return [
                    'is_paid' => true,
                    'transaction_id' => $txId,
                    'order_id' => $result['order_id'] ?: $sessionInfo['order_id'],
                    'session_id' => $sessionId,
                    'amount' => $amount,
                    'raw' => $result['raw'] ?? [],
                    'message' => "تم التأكد من الدفع بنجاح في كاشير (رقم العملية: {$txId})",
                ];
            }
            if (!empty($result['message'])) {
                $lastMessage = $result['message'];
            }
        }

        return [
            'is_paid' => false,
            'message' => $lastMessage,
        ];
    }
}
