<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Services\BillingService;
use App\Services\MpesaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class PaymentController extends Controller
{
    public function __construct(
        private MpesaService $mpesa,
        private BillingService $billing,
    ) {}

    /**
     * GET /api/payments/plans — List available subscription plans.
     */
    public function plans(): JsonResponse
    {
        return response()->json([
            'plans' => collect(BillingService::PLANS)->map(fn($plan, $key) => [
                'id' => $key,
                'label' => $plan['label'],
                'price_kes' => $plan['price'],
                'duration_days' => $plan['duration_days'],
            ])->values(),
        ]);
    }

    /**
     * POST /api/payments/initiate — Initiate an M-Pesa STK Push payment.
     */
    public function initiate(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'phone_number' => ['required', 'string', 'regex:/^254[17]\d{8}$/'],
            'plan' => 'required|string|in:' . implode(',', array_keys(BillingService::PLANS)),
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        if (!$this->mpesa->isConfigured()) {
            Log::error('M-Pesa payment requested but M-Pesa is not fully configured (see MPESA_* in .env.example)');
            return response()->json(['error' => 'Payments are not available right now.'], 503);
        }

        $user = $request->user();
        $plan = BillingService::PLANS[$request->plan];

        try {
            $result = $this->mpesa->stkPush(
                $request->phone_number,
                $plan['price'],
                "KaziBora-{$user->id}",
                "KaziBora {$plan['label']} Subscription"
            );
        } catch (\Exception $e) {
            Log::error("M-Pesa STK Push failed for user {$user->id}: {$e->getMessage()}");
            return response()->json(['error' => 'Failed to initiate payment. Please try again.'], 503);
        }

        // The plan is stored with the payment, so the callback knows what was bought.
        $payment = Payment::create([
            'user_id' => $user->id,
            'plan' => $request->plan,
            'phone_number' => $request->phone_number,
            'amount' => $plan['price'],
            'merchant_request_id' => $result['MerchantRequestID'] ?? null,
            'checkout_request_id' => $result['CheckoutRequestID'] ?? null,
            'status' => 'pending',
        ]);

        return response()->json([
            'message' => 'STK Push sent. Please complete the payment on your phone.',
            'payment_id' => $payment->id,
            'checkout_request_id' => $payment->checkout_request_id,
        ]);
    }

    /**
     * POST /api/payments/mpesa/callback/{token} — Daraja calls this after an STK Push (no login).
     *
     * The token must match MPESA_CALLBACK_TOKEN. Even then the body is not trusted: the payment
     * is confirmed by asking Safaricom (BillingService::settle) before a subscription starts.
     * Safaricom always gets "Accepted" so it doesn't retry; failures are logged.
     */
    public function mpesaCallback(Request $request, string $token): JsonResponse
    {
        if (!$this->mpesa->isValidCallbackToken($token)) {
            Log::warning('M-Pesa callback rejected: wrong token', ['ip' => $request->ip()]);
            return response()->json(['error' => 'Forbidden.'], 403);
        }

        try {
            $data = $this->mpesa->parseCallback($request->all());
            Log::info('M-Pesa callback received', [
                'checkout_request_id' => $data['checkout_request_id'],
                'result_code' => $data['result_code'],
            ]);

            $payment = Payment::where('checkout_request_id', $data['checkout_request_id'])->first();
            if (!$payment) {
                Log::warning('M-Pesa callback: payment not found', ['checkout_request_id' => $data['checkout_request_id']]);
            } else {
                $this->billing->settle($payment, $data);
            }
        } catch (\Exception $e) {
            Log::error('M-Pesa callback processing failed: ' . $e->getMessage());
        }

        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }

    /**
     * GET /api/payments/status/{checkoutRequestId} — Check payment status.
     * A pending payment is checked with Safaricom, so a payment still completes when the
     * callback never arrives (callback URL unreachable, Safaricom outage).
     */
    public function status(Request $request, string $checkoutRequestId): JsonResponse
    {
        $payment = Payment::where('checkout_request_id', $checkoutRequestId)
            ->where('user_id', $request->user()->id)
            ->first();

        if (!$payment) {
            return response()->json(['error' => 'Payment not found.'], 404);
        }

        if ($payment->status === 'pending') {
            $this->billing->settle($payment);
            $payment->refresh();
        }

        return response()->json([
            'payment_id' => $payment->id,
            'plan' => $payment->plan,
            'status' => $payment->status,
            'amount' => $payment->amount,
            'mpesa_receipt' => $payment->mpesa_receipt_number,
            'created_at' => $payment->created_at,
        ]);
    }

    /**
     * GET /api/payments/history — Get payment history for the authenticated user.
     */
    public function history(Request $request): JsonResponse
    {
        $payments = Payment::where('user_id', $request->user()->id)
            ->orderByDesc('created_at')
            ->paginate(20);

        return response()->json($payments);
    }

    /**
     * GET /api/payments/subscription — Get current subscription status.
     */
    public function subscription(Request $request): JsonResponse
    {
        $sub = $request->user()->subscription;

        if (!$sub) {
            return response()->json([
                'has_subscription' => false,
                'message' => 'No active subscription. Purchase a plan to get started.',
            ]);
        }

        return response()->json([
            'has_subscription' => true,
            'plan' => $sub->plan,
            'status' => $sub->status,
            'is_active' => $sub->isActive(),
            'starts_at' => $sub->starts_at,
            'expires_at' => $sub->expires_at,
            'days_remaining' => $sub->expires_at->isFuture()
                ? (int) now()->diffInDays($sub->expires_at)
                : 0,
        ]);
    }
}
