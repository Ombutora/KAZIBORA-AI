<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\Subscription;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Subscription plans, and turning a confirmed M-Pesa payment into a subscription.
 *
 * A payment is only marked completed after Safaricom itself confirms it (STK Push query).
 * The callback is just the signal to ask: its body could be forged, so it is never trusted on its own.
 */
class BillingService
{
    /** Subscription plans and pricing (KES). */
    public const PLANS = [
        'basic' => ['price' => 500, 'duration_days' => 30, 'label' => 'Basic (30 days)'],
        'standard' => ['price' => 1200, 'duration_days' => 90, 'label' => 'Standard (90 days)'],
        'premium' => ['price' => 4000, 'duration_days' => 365, 'label' => 'Premium (1 year)'],
    ];

    /** Daraja ResultCode for "request cancelled by user". */
    private const RESULT_CANCELLED = 1032;

    public function __construct(private MpesaService $mpesa) {}

    /**
     * Ask Safaricom for the outcome of a pending payment and record it.
     * Activates the subscription when the payment succeeded. Safe to call repeatedly and
     * concurrently (callback and status polling): only the first call that sees a final
     * result changes anything.
     *
     * @param array $callback Parsed callback data, used only for the receipt number and date.
     * @return string The payment's status afterwards.
     */
    public function settle(Payment $payment, array $callback = []): string
    {
        if ($payment->status !== 'pending' || !$payment->checkout_request_id) {
            return $payment->status;
        }
        if (!$this->mpesa->isConfigured()) {
            Log::error("M-Pesa payment {$payment->id} can't be confirmed: M-Pesa is not fully configured");
            return 'pending';
        }

        try {
            $query = $this->mpesa->querySTKStatus($payment->checkout_request_id);
        } catch (\RuntimeException $e) {
            // Daraja answers with an error while the customer is still entering their PIN,
            // and may be unreachable. Either way the payment stays pending; ask again later.
            Log::info("M-Pesa payment {$payment->id} not settled yet: {$e->getMessage()}");
            return 'pending';
        }

        if (!isset($query['ResultCode']) || !is_numeric($query['ResultCode'])) {
            return 'pending';
        }
        $code = (int) $query['ResultCode'];

        return DB::transaction(function () use ($payment, $code, $query, $callback) {
            $locked = Payment::whereKey($payment->id)->lockForUpdate()->first();
            if ($locked->status !== 'pending') {
                return $locked->status; // settled by a concurrent call
            }

            $status = match (true) {
                $code === 0 => 'completed',
                $code === self::RESULT_CANCELLED => 'cancelled',
                default => 'failed',
            };

            $locked->update([
                'status' => $status,
                'result_code' => $code,
                'result_description' => $query['ResultDesc'] ?? null,
                'mpesa_receipt_number' => $status === 'completed' ? ($callback['mpesa_receipt_number'] ?? null) : null,
                'transaction_date' => $status === 'completed' && !empty($callback['transaction_date'])
                    ? Carbon::createFromFormat('YmdHis', (string) $callback['transaction_date'])
                    : null,
            ]);

            if ($status === 'completed') {
                $this->activate($locked);
            }

            Log::info("M-Pesa payment {$locked->id} settled as {$status}", ['result_code' => $code]);
            return $status;
        });
    }

    /**
     * Create the subscription a completed payment paid for. If the user already has an active
     * subscription, the new one starts when that one ends, so renewing early loses no days.
     */
    private function activate(Payment $payment): void
    {
        $plan = self::PLANS[$payment->plan];

        $current = Subscription::where('user_id', $payment->user_id)
            ->where('status', 'active')
            ->where('expires_at', '>', now())
            ->orderByDesc('expires_at')
            ->first();
        $startsAt = $current ? $current->expires_at->copy() : now();

        Subscription::create([
            'user_id' => $payment->user_id,
            'payment_id' => $payment->id,
            'plan' => $payment->plan,
            'status' => 'active',
            'starts_at' => $startsAt,
            'expires_at' => $startsAt->copy()->addDays($plan['duration_days']),
        ]);
    }
}
