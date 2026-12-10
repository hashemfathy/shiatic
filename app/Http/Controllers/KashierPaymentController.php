<?php

namespace App\Http\Controllers;

use App\Models\Request as BookingRequest;
use App\Services\KashierService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class KashierPaymentController extends Controller
{
    protected KashierService $kashierService;

    public function __construct(KashierService $kashierService)
    {
        $this->kashierService = $kashierService;
    }

    /**
     * Initiate payment for a booking
     */
    public function pay($id)
    {
        $booking = BookingRequest::findOrFail($id);

        if ($booking->isKashierPaidVerified()) {
            return redirect()->route('payment.kashier.success', ['id' => $booking->id]);
        }

        // Before creating a new session, check if a previous session was already paid on Kashier
        $existingVerification = $this->kashierService->verifyBookingPayment($booking);
        if (!empty($existingVerification['is_paid'])) {
            $this->markBookingAsPaid(
                $booking,
                $existingVerification['transaction_id'],
                (float) ($existingVerification['amount'] ?: $booking->deposit),
                ['verified_via' => 'pre_pay_session_check', 'verification' => $existingVerification]
            );

            return redirect()->route('payment.kashier.success', ['id' => $booking->id]);
        }

        // Calculate total deposit
        $totalDeposit = (float) $booking->deposit;
        if ($booking->children()->exists()) {
            $totalDeposit += (float) $booking->children()->sum('deposit');
        }

        // If deposit is 0 for some reason, fallback to total_price or minimum
        if ($totalDeposit <= 0) {
            $totalDeposit = (float) ($booking->total_price ?: 100);
        }

        // The booking deposit is already grossed up with Kashier commission during booking creation,
        // so the charged amount directly equals $totalDeposit.
        $amountToCharge = $totalDeposit;

        $orderId = 'SHIATIC-' . $booking->id . '-' . time();

        $sessionResult = $this->kashierService->createPaymentSession([
            'order_id' => $orderId,
            'amount' => $amountToCharge,
            'currency' => 'EGP',
            'redirect_url' => route('payment.kashier.callback'),
            'webhook_url' => route('payment.kashier.webhook'),
            'customer' => [
                'reference' => (string) $booking->id,
                'name' => $booking->name,
                'phone' => $booking->phone,
                'email' => 'booking@shiatic.com',
            ],
        ]);

        if ($sessionResult['success'] && !empty($sessionResult['session_url'])) {
            $existingMeta = $this->decodePaymentMeta($booking->payment_meta);
            $history = $existingMeta['history'] ?? [];

            // Preserve previous session in history if it wasn't pushed yet
            if (!empty($existingMeta['session_id']) && empty($existingMeta['history'])) {
                $history[] = [
                    'order_id' => $existingMeta['order_id'] ?? null,
                    'session_id' => $existingMeta['session_id'],
                    'created_at' => now()->toDateTimeString(),
                ];
            }

            $history[] = [
                'order_id' => $orderId,
                'session_id' => $sessionResult['session_id'] ?? null,
                'amount' => $amountToCharge,
                'created_at' => now()->toDateTimeString(),
            ];

            $existingMeta['order_id'] = $orderId;
            $existingMeta['session_id'] = $sessionResult['session_id'] ?? null;
            $existingMeta['history'] = $history;

            $booking->update([
                'payment_method' => 'kashier',
                'payment_meta' => json_encode($existingMeta),
            ]);

            return redirect()->away($sessionResult['session_url']);
        }

        Log::error('Kashier initiation error for booking #' . $booking->id, ['result' => $sessionResult]);

        return view('payment.failed', [
            'booking' => $booking,
            'errorMessage' => $sessionResult['message'] ?? 'حدث خطأ أثناء الاتصال ببوابة كاشير، يرجى المحاولة مرة أخرى.',
        ]);
    }

    /**
     * Handle Kashier return redirect
     */
    public function callback(Request $request)
    {
        $all = $request->all();
        Log::info('Kashier callback received: ', $all);

        $extracted = $this->extractKashierPayload($all);
        $order = $extracted['order'];
        $paymentStatus = $extracted['status'];
        $booking = $this->resolveBookingFromPayload($extracted, $all);

        if (!$booking) {
            Log::error('Kashier callback: booking not found for order ' . ($order ?: 'unknown'), $all);
            return view('payment.failed', [
                'booking' => null,
                'errorMessage' => 'لم نتمكن من العثور على الحجز المقترن برقم العملية.',
            ]);
        }

        // If already marked paid (e.g. by webhook), show success immediately
        if ($booking->isKashierPaidVerified()) {
            return view('payment.success', [
                'booking' => $booking,
                'transactionId' => $booking->transaction_id,
                'amountPaid' => $booking->paid_amount ?: $booking->deposit,
                'data' => $all,
            ]);
        }

        $signatureValid = $this->kashierService->verifySignature($all);
        $isStatusPaid = $this->kashierService->isPaidStatus($paymentStatus);

        $transactionId = $extracted['transaction_id'] ?: $order;
        $amountPaid = (float) ($extracted['amount'] ?: $booking->deposit);

        // If signature failed OR status is ambiguous, verify directly via Kashier Session API
        // or match the known order_id from booking's payment_meta history.
        if (!$signatureValid || !$isStatusPaid) {
            $apiVerification = $this->kashierService->verifyBookingPayment($booking);
            if (!empty($apiVerification['is_paid'])) {
                $isStatusPaid = true;
                $signatureValid = true;
                $transactionId = $apiVerification['transaction_id'] ?: $transactionId;
                $amountPaid = (float) ($apiVerification['amount'] ?: $amountPaid);
            } elseif ($isStatusPaid && $this->doesOrderMatchBookingMeta($booking, $order)) {
                // Status is SUCCESS/APPROVED and order_id matches what we generated and stored for this booking
                Log::info('Kashier callback accepted via matching stored order_id for booking #' . $booking->id, [
                    'order' => $order,
                    'transaction_id' => $transactionId,
                ]);
                $signatureValid = true;
            }
        }

        if (!$signatureValid && !config('app.debug')) {
            Log::warning('Kashier callback signature failed for booking #' . $booking->id, $all);
            return view('payment.failed', [
                'booking' => $booking,
                'errorMessage' => 'فشل التحقق من التوقيع الرقمي للعملية (Invalid Signature).',
            ]);
        }

        if ($isStatusPaid) {
            $this->markBookingAsPaid($booking, $transactionId, $amountPaid, $all);

            return view('payment.success', [
                'booking' => $booking,
                'transactionId' => $transactionId,
                'amountPaid' => $amountPaid,
                'data' => $all,
            ]);
        }

        // Payment not successful - only mark failed if not already paid
        if (!$booking->isKashierPaidVerified()) {
            $meta = $this->decodePaymentMeta($booking->payment_meta);
            $meta['last_failed_callback'] = $all;
            $booking->update([
                'payment_status' => 'failed',
                'payment_meta' => json_encode($meta),
            ]);
        }

        return view('payment.failed', [
            'booking' => $booking,
            'errorMessage' => 'لم تكتمل عملية الدفع أو تم إلغاؤها من قبل المستخدم.',
        ]);
    }

    /**
     * Handle Kashier Webhook (Server-to-Server, supports v2 & v3 nested data payloads)
     */
    public function webhook(Request $request)
    {
        $all = $request->all();
        Log::info('Kashier webhook received: ', $all);

        $extracted = $this->extractKashierPayload($all);
        $booking = $this->resolveBookingFromPayload($extracted, $all);

        if (!$booking) {
            Log::warning('Kashier webhook: could not resolve booking from payload', $all);
            return response()->json(['status' => 'ignored', 'reason' => 'booking_not_found']);
        }

        $isPaid = $this->kashierService->isPaidStatus($extracted['status']);

        // If webhook status isn't clear, also double-check via session API
        if (!$isPaid) {
            $apiCheck = $this->kashierService->verifyBookingPayment($booking);
            if (!empty($apiCheck['is_paid'])) {
                $isPaid = true;
                $extracted['transaction_id'] = $apiCheck['transaction_id'] ?: $extracted['transaction_id'];
                $extracted['amount'] = $apiCheck['amount'] ?: $extracted['amount'];
            }
        }

        if ($isPaid) {
            $transactionId = $extracted['transaction_id'] ?: $extracted['order'] ?: ('TXN-' . $booking->id);
            $amountPaid = (float) ($extracted['amount'] ?: $booking->deposit);

            $this->markBookingAsPaid($booking, $transactionId, $amountPaid, $all);
        }

        return response()->json(['status' => 'ok']);
    }

    /**
     * Success receipt view
     */
    public function successReceipt($id)
    {
        $booking = BookingRequest::findOrFail($id);
        return view('payment.success', [
            'booking' => $booking,
            'transactionId' => $booking->transaction_id ?: ('TXN-' . $booking->id),
            'amountPaid' => $booking->paid_amount ?: $booking->deposit,
            'data' => [],
        ]);
    }

    /**
     * Mark booking (and any group children) as paid and send clinic notification email once
     */
    public function markBookingAsPaid(BookingRequest $booking, string $transactionId, float $amountPaid, array $payloadData = []): void
    {
        $alreadyPaid = $booking->isKashierPaidVerified();

        $meta = $this->decodePaymentMeta($booking->payment_meta);
        $meta['paid_payload'] = $payloadData;

        $booking->update([
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'payment_method' => 'kashier',
            'transaction_id' => $transactionId,
            'paid_amount' => $amountPaid,
            'paid_at' => $booking->paid_at ?: now(),
            'payment_meta' => json_encode($meta),
        ]);

        // Update group members if any
        if ($booking->children()->exists()) {
            $booking->children()->update([
                'status' => 'confirmed',
                'payment_status' => 'paid',
                'payment_method' => 'kashier',
                'transaction_id' => $transactionId,
                'paid_at' => now(),
            ]);
        }

        // Send Email notification to clinic only if it wasn't already paid
        if (!$alreadyPaid) {
            try {
                $recipient = config('mail.to_address') ?? config('mail.from.address') ?? 'ninjahunted26@gmail.com';
                if ($recipient) {
                    $booking->load('children');
                    $isGroup = $booking->children && $booking->children->count() > 0;
                    $subject = ($isGroup ? '✅ تم سداد حجز جماعي أونلاين - ' : '✅ تم سداد حجز أونلاين - ') . $booking->name . " (كاشير: {$transactionId})";
                    Mail::to($recipient)->send(new \App\Mail\NewRequestMail($booking, $subject));
                }
            } catch (\Exception $e) {
                Log::error('Failed to send payment email notification: ' . $e->getMessage());
            }
        }
    }

    /**
     * Extract normalized fields from either flat query params or nested Kashier v3 webhook JSON
     */
    protected function extractKashierPayload(array $all): array
    {
        $data = (isset($all['data']) && is_array($all['data'])) ? $all['data'] : $all;

        $order = (string) (
            $all['order']
            ?? $all['merchantOrderId']
            ?? $all['orderId']
            ?? $data['merchantOrderId']
            ?? $data['orderId']
            ?? $data['order']
            ?? data_get($data, 'order.orderId')
            ?? data_get($data, 'paymentParams.order')
            ?? ''
        );

        $status = strtoupper((string) (
            $all['paymentStatus']
            ?? $all['status']
            ?? $data['paymentStatus']
            ?? $data['status']
            ?? data_get($data, 'transaction.status')
            ?? ''
        ));

        $transactionId = (string) (
            $all['transactionId']
            ?? $all['kashierTxnId']
            ?? $data['transactionId']
            ?? $data['kashierTxnId']
            ?? data_get($data, 'transaction.transactionId')
            ?? data_get($data, 'transaction.id')
            ?? $all['cardToken']
            ?? ''
        );

        $amount = (float) (
            $all['amount']
            ?? $data['amount']
            ?? data_get($data, 'transaction.amount')
            ?? data_get($data, 'paymentParams.amount')
            ?? 0
        );

        $reference = (string) (
            $all['reference']
            ?? $data['reference']
            ?? data_get($data, 'customer.reference')
            ?? ''
        );

        $sessionId = (string) (
            $all['sessionId']
            ?? $all['_id']
            ?? $data['sessionId']
            ?? $data['_id']
            ?? ''
        );

        return [
            'order' => $order,
            'status' => $status,
            'transaction_id' => $transactionId,
            'amount' => $amount,
            'reference' => $reference,
            'session_id' => $sessionId,
        ];
    }

    /**
     * Find the BookingRequest model using order ID, customer reference, or session ID
     */
    protected function resolveBookingFromPayload(array $extracted, array $rawPayload): ?BookingRequest
    {
        $bookingId = null;

        if (!empty($extracted['order']) && preg_match('/SHIATIC-(\d+)/i', $extracted['order'], $matches)) {
            $bookingId = (int) $matches[1];
        }

        if (!$bookingId && !empty($extracted['reference']) && ctype_digit((string) $extracted['reference'])) {
            $bookingId = (int) $extracted['reference'];
        }

        if ($bookingId) {
            $booking = BookingRequest::find($bookingId);
            if ($booking) {
                return $booking;
            }
        }

        // Fallback: search by order_id or session_id inside payment_meta
        if (!empty($extracted['order'])) {
            $byOrder = BookingRequest::where('payment_meta', 'like', '%' . $extracted['order'] . '%')->first();
            if ($byOrder) {
                return $byOrder;
            }
        }

        if (!empty($extracted['session_id'])) {
            $bySession = BookingRequest::where('payment_meta', 'like', '%' . $extracted['session_id'] . '%')->first();
            if ($bySession) {
                return $bySession;
            }
        }

        return null;
    }

    /**
     * Check if the incoming order ID matches any order_id generated for this booking
     */
    protected function doesOrderMatchBookingMeta(BookingRequest $booking, ?string $orderId): bool
    {
        if (!$orderId) {
            return false;
        }

        $meta = $this->decodePaymentMeta($booking->payment_meta);
        if (!empty($meta['order_id']) && $meta['order_id'] === $orderId) {
            return true;
        }

        if (!empty($meta['history']) && is_array($meta['history'])) {
            foreach ($meta['history'] as $item) {
                if (!empty($item['order_id']) && $item['order_id'] === $orderId) {
                    return true;
                }
            }
        }

        return false;
    }

    protected function decodePaymentMeta($paymentMeta): array
    {
        if (empty($paymentMeta)) {
            return [];
        }
        if (is_array($paymentMeta)) {
            return $paymentMeta;
        }
        $decoded = json_decode((string) $paymentMeta, true);
        return is_array($decoded) ? $decoded : [];
    }
}
