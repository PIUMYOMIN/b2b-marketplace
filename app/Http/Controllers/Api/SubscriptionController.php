<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PaymentSetting;
use App\Models\Product;
use App\Models\SellerSubscription;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Notifications\SubscriptionApproved;
use App\Notifications\SubscriptionAutoActivated;
use App\Notifications\SubscriptionRejected;
use App\Services\Payment\PaymentService;
use App\Services\SellerProductLimit;
use App\Services\SellerProductLimitService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SubscriptionController extends Controller
{
    private const ONLINE_SUBSCRIPTION_PAYMENT_METHODS = ['mmqr', 'kbz_pay', 'wave_pay'];

    public function __construct(private SellerProductLimitService $limits) {}

    // ══════════════════════════════════════════════════════════════════════
    //  SELLER ROUTES
    // ══════════════════════════════════════════════════════════════════════

    /**
     * GET /seller/subscription/plans
     * List all active plans with the seller's current usage.
     */
    public function plans(Request $request): JsonResponse
    {
        $seller = $request->user();
        $current = $this->activeSubscription($seller->id);
        $pending = $this->pendingSubscriptionRequest($seller->id);
        $productCount = $this->limits->productCount((int) $seller->id);
        $quota = $this->limits->forSeller((int) $seller->id);

        $plans = SubscriptionPlan::active()->get()->map(function (SubscriptionPlan $plan) use ($current, $pending, $productCount) {
            return [
                'id'                   => $plan->id,
                'slug'                 => $plan->slug,
                'name'                 => $plan->name,
                'description'          => $plan->description,
                'price_mmk'            => $plan->price_mmk,
                'billing_cycle'        => $plan->billing_cycle,
                'product_limit'        => $plan->product_limit,
                'product_limit_label'  => $plan->product_limit_label,
                'commission_rate'      => $plan->commission_rate,
                'commission_percent'   => $plan->commission_percent,
                'analytics_enabled'    => $plan->analytics_enabled,
                'bulk_import_enabled'  => $plan->bulk_import_enabled,
                'priority_support'     => $plan->priority_support,
                'custom_storefront'    => $plan->custom_storefront,
                'is_current'           => $current && $current->plan_id === $plan->id,
                'is_pending'           => $pending && $pending->plan_id === $plan->id,
                'products_used'        => $plan->id === ($current?->plan_id) ? $productCount : null,
            ];
        });

        return response()->json([
            'success'              => true,
            'data'                 => $plans,
            'current_subscription' => $current ? $this->formatSubscription($current, $productCount, $quota) : null,
            'pending_request'      => $pending ? $this->formatSubscription($pending, $productCount, $quota) : null,
        ]);
    }

    /**
     * GET /seller/subscription
     * Return the seller's current subscription details.
     */
    public function current(Request $request): JsonResponse
    {
        $subscription = $this->activeSubscription($request->user()->id);
        $pending = $this->pendingSubscriptionRequest($request->user()->id);

        if (! $subscription) {
            // Auto-assign Basic plan on first access
            $subscription = $this->assignBasicPlan($request->user()->id);
        }

        $productCount = $this->limits->productCount((int) $request->user()->id);
        $quota = $this->limits->forSeller((int) $request->user()->id);

        return response()->json([
            'success' => true,
            'data'    => array_merge(
                $this->formatSubscription($subscription, $productCount, $quota),
                [
                    'products_used' => $productCount,
                    'subscription_usage' => $quota->toUsageArray($productCount),
                    'pending_request' => $pending ? $this->formatSubscription($pending, $productCount, $quota) : null,
                ]
            ),
        ]);
    }

    /**
     * POST /seller/subscription/payment-session
     * Body: { plan_slug: 'professional' | 'enterprise', payment_method: 'mmqr' | 'kbz_pay' | 'wave_pay' }
     *
     * Creates a gateway payment session for the selected paid subscription plan.
     * The seller submits the returned reference after completing payment in the wallet app.
     */
    public function initiatePayment(Request $request): JsonResponse
    {
        $request->validate([
            'plan_slug'      => 'required|string|exists:subscription_plans,slug',
            'payment_method' => 'required|string|in:mmqr,kbz_pay,wave_pay',
        ]);

        $plan = SubscriptionPlan::where('slug', $request->plan_slug)
            ->where('is_active', true)
            ->firstOrFail();

        if ($plan->price_mmk <= 0) {
            return response()->json([
                'success' => false,
                'message' => 'No payment is required for the selected plan.',
                'error'   => 'payment_not_required',
            ], 422);
        }

        $seller = $request->user();
        $current = $this->activeSubscription($seller->id);
        if ($current && $current->plan_id === $plan->id && ! $this->limits->isProfessionalRenewal($current, $plan)) {
            return response()->json([
                'success' => false,
                'message' => "You are already on the {$plan->name} plan.",
                'error'   => 'already_on_plan',
            ], 422);
        }

        $enabledSubscriptionMethods = array_values(array_intersect(
            PaymentSetting::enabledMethods(),
            self::ONLINE_SUBSCRIPTION_PAYMENT_METHODS
        ));

        if (! in_array($request->payment_method, $enabledSubscriptionMethods, true)) {
            return response()->json([
                'success' => false,
                'message' => 'The selected payment method is not currently available for subscription payments.',
                'error'   => 'payment_method_unavailable',
            ], 422);
        }

        if ($plan->product_limit !== -1) {
            $productCount = $this->limits->productCount((int) $seller->id);
            $projected = $this->limits->projectedForPlan((int) $seller->id, $plan);
            if ($projected->exceeds($productCount)) {
                return response()->json([
                    'success' => false,
                    'message' => "You have {$productCount} products, which exceeds the {$plan->name} plan limit of {$projected->total}. "
                        . 'Please remove products before changing plans.',
                    'error'   => 'product_count_exceeds_plan_limit',
                    'data'    => [
                        'current_count' => $productCount,
                        'plan_limit'    => $projected->total,
                    ],
                ], 422);
            }
        }

        try {
            $gateway = PaymentService::gateway($request->payment_method);

            // Keep subscription references short like product order numbers and
            // avoid collisions when a seller retries within the same second.
            do {
                $orderNumber = 'SUB-' . now()->format('Ymd') . '-' . random_int(10000000, 99999999);
            } while (SubscriptionPayment::where('order_id', $orderNumber)->exists());

            $subscriptionPayment = SubscriptionPayment::create([
                'user_id'        => $seller->id,
                'plan_id'        => $plan->id,
                'order_id'       => $orderNumber,
                'amount_mmk'     => $plan->price_mmk,
                'payment_method' => $request->payment_method,
                'status'         => 'pending',
            ]);

            $result = $gateway->initiatePayment(
                amount: (float) $plan->price_mmk,
                currency: 'MMK',
                orderNumber: $orderNumber,
                metadata: [
                    'description' => "Pyonea {$plan->name} subscription",
                    'seller_id' => $seller->id,
                    'plan_slug' => $plan->slug,
                ]
            );

            if (! ($result['success'] ?? false)) {
                $subscriptionPayment->update([
                    'status'      => 'failed',
                    'raw_payload' => $result,
                ]);

                return response()->json($result, 502);
            }

            $subscriptionPayment->update([
                'gateway_reference' => $result['gateway_ref'] ?? null,
                'raw_payload'       => $result['raw'] ?? $result,
            ]);

            return response()->json(array_merge($result, [
                'amount' => (int) $plan->price_mmk,
                'currency' => 'MMK',
                'plan' => [
                    'slug' => $plan->slug,
                    'name' => $plan->name,
                ],
                'payment_method' => $request->payment_method,
            ]));
        } catch (\Throwable $e) {
            Log::error('Subscription payment session failed: ' . $e->getMessage(), [
                'user_id' => $seller->id,
                'plan_slug' => $request->plan_slug,
                'payment_method' => $request->payment_method,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Could not generate the payment session. Please try again.',
            ], 500);
        }
    }

    /**
     * POST /seller/subscription/payment-session/verify
     * Body: { payment_method: 'mmqr' | 'kbz_pay' | 'wave_pay', payment_reference: string }
     */
    public function verifyPayment(Request $request): JsonResponse
    {
        $request->validate([
            'payment_method'    => 'required|string|in:mmqr,kbz_pay,wave_pay',
            'payment_reference' => 'required|string|max:255',
        ]);

        $enabledSubscriptionMethods = array_values(array_intersect(
            PaymentSetting::enabledMethods(),
            self::ONLINE_SUBSCRIPTION_PAYMENT_METHODS
        ));

        if (! in_array($request->payment_method, $enabledSubscriptionMethods, true)) {
            return response()->json([
                'success' => false,
                'paid' => false,
                'message' => 'The selected payment method is not currently available for subscription payments.',
            ]);
        }

        try {
            $payment = SubscriptionPayment::where('user_id', $request->user()->id)
                ->where('payment_method', $request->payment_method)
                ->where(function ($query) use ($request) {
                    $query->where('order_id', $request->payment_reference)
                        ->orWhere('gateway_reference', $request->payment_reference);
                })
                ->latest('id')
                ->first();

            if (! $payment) {
                return response()->json([
                    'success' => false,
                    'paid' => false,
                    'reference' => $request->payment_reference,
                    'message' => 'Payment session not found for this account.',
                ], 404);
            }

            return response()->json([
                'success' => true,
                'paid' => $payment->status === 'paid',
                'reference' => $request->payment_reference,
                'gateway_ref' => $payment->gateway_reference,
                'status' => $payment->status,
                'message' => $payment->status === 'paid'
                    ? 'Payment confirmed.'
                    : 'Payment is not confirmed yet.',
            ]);
        } catch (\Throwable $e) {
            Log::warning('Subscription payment verification failed: ' . $e->getMessage(), [
                'user_id' => $request->user()->id,
                'payment_method' => $request->payment_method,
                'payment_reference' => $request->payment_reference,
            ]);

            return response()->json([
                'success' => false,
                'paid' => false,
                'message' => 'Payment is not confirmed yet.',
            ]);
        }
    }

    /**
     * POST /seller/subscription/upgrade
     * Body: { plan_slug: 'professional' | 'enterprise', payment_reference?: string }
     *
     * Paid plans activate immediately after the payment reference is verified.
     * Basic (free) downgrades reset immediately.
     */
    public function upgrade(Request $request): JsonResponse
    {
        $request->validate([
            'plan_slug'         => 'required|string|exists:subscription_plans,slug',
            'payment_reference' => 'nullable|string|max:255',
            'payment_method'    => 'nullable|string|in:mmqr,kbz_pay,wave_pay,cb_pay,aya_pay,bank_transfer',
        ]);

        $plan = SubscriptionPlan::where('slug', $request->plan_slug)
            ->where('is_active', true)
            ->firstOrFail();

        $seller = $request->user();

        // Paid plan but no payment reference supplied
        if ($plan->price_mmk > 0 && empty($request->payment_reference)) {
            return response()->json([
                'success' => false,
                'message' => 'A payment reference is required for paid plans.',
                'error'   => 'payment_reference_missing',
            ], 422);
        }

        if ($plan->price_mmk > 0 && empty($request->payment_method)) {
            return response()->json([
                'success' => false,
                'message' => 'A payment method is required for paid plans.',
                'error'   => 'payment_method_missing',
            ], 422);
        }

        if ($plan->price_mmk > 0) {
            $enabledSubscriptionMethods = array_values(array_diff(
                PaymentSetting::enabledMethods(),
                ['cash_on_delivery']
            ));

            if (! in_array($request->payment_method, $enabledSubscriptionMethods, true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'The selected payment method is not currently available for subscription payments.',
                    'error'   => 'payment_method_unavailable',
                ], 422);
            }

            $payment = SubscriptionPayment::where('user_id', $seller->id)
                ->where('plan_id', $plan->id)
                ->where('payment_method', $request->payment_method)
                ->where('status', 'paid')
                ->where(function ($query) use ($request) {
                    $query->where('order_id', $request->payment_reference)
                        ->orWhere('gateway_reference', $request->payment_reference);
                })
                ->latest('id')
                ->first();

            if (! $payment || abs((float) $payment->amount_mmk - (float) $plan->price_mmk) > 1) {
                return response()->json([
                    'success' => false,
                    'message' => 'The payment could not be verified for this plan and account.',
                    'error'   => 'payment_not_confirmed',
                ], 422);
            }

            $paymentReferences = array_values(array_unique(array_filter([
                (string) $request->payment_reference,
                (string) $payment->order_id,
                (string) $payment->gateway_reference,
            ], static fn (string $reference): bool => $reference !== '')));
        }

        if ($plan->price_mmk > 0) {
            $existingPaymentActivation = SellerSubscription::with('plan')
                ->where('user_id', $seller->id)
                ->where('payment_method', $request->payment_method)
                ->whereIn('payment_reference', $paymentReferences)
                ->where('status', '!=', 'pending_payment')
                ->latest('id')
                ->first();

            if ($existingPaymentActivation?->status === 'active' && $existingPaymentActivation->plan_id === $plan->id) {
                return response()->json([
                    'success' => true,
                    'message' => "Your {$plan->name} plan is active.",
                    'data' => $this->formatSubscription($existingPaymentActivation),
                ]);
            }

            if ($existingPaymentActivation) {
                return response()->json([
                    'success' => false,
                    'message' => 'This payment has already been applied and cannot be reused.',
                    'error' => 'payment_already_used',
                ], 409);
            }

            $existingPaymentRequest = SellerSubscription::where('user_id', $seller->id)
                ->where('payment_method', $request->payment_method)
                ->whereIn('payment_reference', $paymentReferences)
                ->where('status', 'pending_payment')
                ->latest('id')
                ->first();

            if ($existingPaymentRequest && $existingPaymentRequest->plan_id !== $plan->id) {
                return response()->json([
                    'success' => false,
                    'message' => 'This payment reference is linked to a different plan.',
                    'error' => 'payment_reference_mismatch',
                ], 409);
            }
        }

        $current = $this->activeSubscription($seller->id);
        $isProfessionalRenewal = $this->limits->isProfessionalRenewal($current, $plan);

        if ($current && $current->plan_id === $plan->id && ! $isProfessionalRenewal) {
            return response()->json([
                'success' => false,
                'message' => "You are already on the {$plan->name} plan.",
                'error'   => 'already_on_plan',
            ], 422);
        }

        if ($current && (float) $current->plan?->price_mmk > 0 && ! $isProfessionalRenewal) {
            return response()->json([
                'success' => false,
                'message' => 'Your current paid plan remains active until it expires. You can select another plan after expiry.',
                'error'   => 'active_plan_change_unavailable',
            ], 422);
        }

        if ($plan->product_limit !== -1) {
            $productCount = $this->limits->productCount((int) $seller->id);
            $projected = strtolower((string) $plan->slug) === 'professional'
                ? $this->limits->projectedForPlan((int) $seller->id, $plan)
                : $this->limits->forSeller((int) $seller->id);
            if ($projected->exceeds($productCount)) {
                return response()->json([
                    'success' => false,
                    'message' => "You have {$productCount} products, which exceeds the {$plan->name} plan limit of {$projected->total}. "
                        . 'Please remove products before changing plans.',
                    'error'   => 'product_count_exceeds_plan_limit',
                    'data'    => [
                        'current_count' => $productCount,
                        'plan_limit'    => $projected->total,
                    ],
                ], 422);
            }
        }

        DB::beginTransaction();
        try {
            if ($plan->price_mmk > 0) {
                User::whereKey($seller->id)->lockForUpdate()->firstOrFail();

                $payment = SubscriptionPayment::whereKey($payment->id)
                    ->where('user_id', $seller->id)
                    ->where('plan_id', $plan->id)
                    ->where('payment_method', $request->payment_method)
                    ->where('status', 'paid')
                    ->lockForUpdate()
                    ->first();

                if (! $payment || abs((float) $payment->amount_mmk - (float) $plan->price_mmk) > 1) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => 'The payment could not be verified for this plan and account.',
                        'error' => 'payment_not_confirmed',
                    ], 422);
                }

                $existingPaymentActivation = SellerSubscription::with('plan')
                    ->where('user_id', $seller->id)
                    ->where('payment_method', $request->payment_method)
                    ->whereIn('payment_reference', $paymentReferences)
                    ->where('status', '!=', 'pending_payment')
                    ->lockForUpdate()
                    ->latest('id')
                    ->first();

                if ($existingPaymentActivation?->status === 'active' && $existingPaymentActivation->plan_id === $plan->id) {
                    DB::commit();

                    return response()->json([
                        'success' => true,
                        'message' => "Your {$plan->name} plan is active.",
                        'data' => $this->formatSubscription($existingPaymentActivation),
                    ]);
                }

                if ($existingPaymentActivation) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => 'This payment has already been applied and cannot be reused.',
                        'error' => 'payment_already_used',
                    ], 409);
                }

                $current = $this->activeSubscription($seller->id);
                $isProfessionalRenewal = $this->limits->isProfessionalRenewal($current, $plan);

                if ($current && $current->plan_id === $plan->id && ! $isProfessionalRenewal) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => "You are already on the {$plan->name} plan.",
                        'error' => 'already_on_plan',
                    ], 422);
                }

                if ($current && (float) $current->plan?->price_mmk > 0 && ! $isProfessionalRenewal) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => 'Your current paid plan remains active until it expires. You can select another plan after expiry.',
                        'error' => 'active_plan_change_unavailable',
                    ], 422);
                }

                $existingRequest = SellerSubscription::where('user_id', $seller->id)
                    ->where('payment_method', $request->payment_method)
                    ->whereIn('payment_reference', $paymentReferences)
                    ->where('status', 'pending_payment')
                    ->lockForUpdate()
                    ->latest('id')
                    ->first();

                if ($existingRequest && $existingRequest->plan_id !== $plan->id) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => 'This payment reference is linked to a different plan.',
                        'error' => 'payment_reference_mismatch',
                    ], 409);
                }

                $otherPendingRequests = SellerSubscription::where('user_id', $seller->id)
                    ->where('status', 'pending_payment');
                if ($existingRequest) {
                    $otherPendingRequests->where('id', '!=', $existingRequest->id);
                }
                $otherPendingRequests->update(['status' => 'cancelled']);

                SellerSubscription::where('user_id', $seller->id)
                    ->where('status', 'active')
                    ->update(['status' => 'cancelled']);

                $startsAt = Carbon::today();
                $endsAt = $startsAt->copy()->addMonth();
                $subscriptionData = [
                    'status' => 'active',
                    'starts_at' => $startsAt,
                    'ends_at' => $endsAt,
                    'next_billing_at' => $endsAt->copy(),
                    'amount_paid_mmk' => $plan->price_mmk,
                    'payment_reference' => $request->payment_reference,
                    'payment_method' => $request->payment_method,
                    'changed_by' => $seller->id,
                    'notes' => 'Automatically activated after payment confirmation.',
                ];

                if ($existingRequest) {
                    $existingRequest->update($subscriptionData);
                    $subscription = $existingRequest;
                } else {
                    $subscription = SellerSubscription::create(array_merge(
                        $subscriptionData,
                        [
                            'user_id' => $seller->id,
                            'plan_id' => $plan->id,
                        ],
                    ));
                }

                $subscription->load(['plan', 'user.sellerProfile']);
                DB::commit();

                $this->notifyAdmins(new SubscriptionAutoActivated($subscription));
                try {
                    $subscription->user?->notify(new SubscriptionApproved($subscription));
                } catch (\Throwable $e) {
                    Log::warning('Automatic subscription activation notification failed: ' . $e->getMessage(), [
                        'subscription_id' => $subscription->id,
                        'user_id' => $subscription->user_id,
                    ]);
                }

                return response()->json([
                    'success' => true,
                    'message' => "Your {$plan->name} plan is active.",
                    'data'    => $this->formatSubscription($subscription),
                ]);
            }

            // Cancel any existing active subscription
            SellerSubscription::where('user_id', $seller->id)
                ->where('status', 'active')
                ->update(['status' => 'cancelled']);

            $startsAt    = Carbon::today();
            $endsAt      = $plan->price_mmk > 0 ? $startsAt->copy()->addMonth() : null;
            $nextBilling = $endsAt?->copy();

            $subscription = SellerSubscription::create([
                'user_id'           => $seller->id,
                'plan_id'           => $plan->id,
                'status'            => 'active',
                'starts_at'         => $startsAt,
                'ends_at'           => $endsAt,
                'next_billing_at'   => $nextBilling,
                'amount_paid_mmk'   => $plan->price_mmk,
                'changed_by'        => $seller->id,
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => "Successfully upgraded to the {$plan->name} plan.",
                'data'    => $this->formatSubscription($subscription->load('plan')),
            ]);

        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Subscription upgrade failed: ' . $e->getMessage(), [
                'user_id' => $seller->id,
                'plan_slug' => $request->plan_slug,
            ]);
            return response()->json(['success' => false, 'message' => 'Upgrade failed. Please try again.'], 500);
        }
    }

    /**
     * GET /public/subscription-plans
     *
     * Returns all active plans without any seller-specific context
     * (no is_current flag, no products_used count).
     * Accessible by guests, buyers, and anyone visiting the Pricing page.
     */
    public function publicPlans(): JsonResponse
    {
        $plans = SubscriptionPlan::active()->get()->map(function (SubscriptionPlan $plan) {
            return [
                'id'                  => $plan->id,
                'slug'                => $plan->slug,
                'name'                => $plan->name,
                'description'         => $plan->description,
                'price_mmk'           => $plan->price_mmk,
                'billing_cycle'       => $plan->billing_cycle,
                'product_limit'       => $plan->product_limit,
                'product_limit_label' => $plan->product_limit_label,
                'commission_rate'     => $plan->commission_rate,
                'commission_percent'  => $plan->commission_percent,
                'analytics_enabled'   => $plan->analytics_enabled,
                'bulk_import_enabled' => $plan->bulk_import_enabled,
                'priority_support'    => $plan->priority_support,
                'custom_storefront'   => $plan->custom_storefront,
            ];
        });
 
        return response()->json([
            'success' => true,
            'data'    => $plans,
        ]);
    }

    // ══════════════════════════════════════════════════════════════════════
    //  ADMIN ROUTES
    // ══════════════════════════════════════════════════════════════════════

    /**
     * GET /admin/subscriptions
     * Paginated list of all seller subscriptions.
     */
    public function adminIndex(Request $request): JsonResponse
    {
        $query = SellerSubscription::with(['plan', 'user.sellerProfile'])
            ->when($request->status,    fn ($q) => $q->where('status', $request->status))
            ->when($request->plan_slug, fn ($q) => $q->whereHas('plan', fn ($p) => $p->where('slug', $request->plan_slug)))
            ->when($request->search,    fn ($q) => $q->whereHas('user', fn ($u) =>
                $u->where('name', 'like', "%{$request->search}%")
                  ->orWhere('email', 'like', "%{$request->search}%")))
            ->latest();

        $subscriptions = $query->paginate($request->get('per_page', 25));

        return response()->json([
            'success' => true,
            'data'    => $subscriptions->getCollection()->map(fn ($s) => $this->formatSubscription($s)),
            'meta'    => [
                'current_page' => $subscriptions->currentPage(),
                'last_page'    => $subscriptions->lastPage(),
                'total'        => $subscriptions->total(),
                'per_page'     => $subscriptions->perPage(),
            ],
        ]);
    }

    /**
     * POST /admin/subscriptions/requests/{subscriptionId}/approve
     * Approve a seller's pending paid-plan request and activate it.
     */
    public function adminApproveRequest(Request $request, int $subscriptionId): JsonResponse
    {
        $request->validate([
            'notes' => 'nullable|string|max:500',
        ]);

        $pending = SellerSubscription::with(['plan', 'user.sellerProfile'])
            ->where('status', 'pending_payment')
            ->findOrFail($subscriptionId);

        DB::beginTransaction();
        try {
            SellerSubscription::where('user_id', $pending->user_id)
                ->where('status', 'active')
                ->update(['status' => 'cancelled']);

            $startsAt = Carbon::today();
            $endsAt = $pending->plan?->price_mmk > 0 ? $startsAt->copy()->addMonth() : null;

            $pending->update([
                'status' => 'active',
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'next_billing_at' => $endsAt?->copy(),
                'changed_by' => $request->user()->id,
                'notes' => $request->notes ?: 'Payment approved by admin.',
            ]);

            DB::commit();

            $approved = $pending->fresh(['plan', 'user.sellerProfile']);
            try {
                $approved->user?->notify(new SubscriptionApproved($approved));
            } catch (\Throwable $e) {
                Log::warning('Subscription approval notification failed: ' . $e->getMessage(), [
                    'subscription_id' => $subscriptionId,
                    'user_id' => $approved->user_id,
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => "Subscription request approved. {$pending->plan?->name} is now active.",
                'data' => $this->formatSubscription($approved),
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Subscription request approval failed: ' . $e->getMessage(), ['subscription_id' => $subscriptionId]);
            return response()->json(['success' => false, 'message' => 'Failed to approve subscription request.'], 500);
        }
    }

    /**
     * POST /admin/subscriptions/requests/{subscriptionId}/reject
     */
    public function adminRejectRequest(Request $request, int $subscriptionId): JsonResponse
    {
        $request->validate([
            'reason' => 'required|string|max:500',
        ]);

        $pending = SellerSubscription::with(['plan', 'user.sellerProfile'])
            ->where('status', 'pending_payment')
            ->findOrFail($subscriptionId);

        $pending->update([
            'status' => 'cancelled',
            'changed_by' => $request->user()->id,
            'notes' => 'Payment rejected: ' . $request->reason,
        ]);

        $rejected = $pending->fresh(['plan', 'user.sellerProfile']);
        try {
            $rejected->user?->notify(new SubscriptionRejected($rejected, $request->reason));
        } catch (\Throwable $e) {
            Log::warning('Subscription rejection notification failed: ' . $e->getMessage(), [
                'subscription_id' => $subscriptionId,
                'user_id' => $rejected->user_id,
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Subscription request rejected.',
            'data' => $this->formatSubscription($rejected),
        ]);
    }

    /**
     * PUT /admin/subscriptions/{userId}
     * Admin manually sets/overrides a seller's plan.
     * Body: { plan_slug, ends_at?, notes? }
     */
    public function adminAssign(Request $request, int $userId): JsonResponse
    {
        $request->validate([
            'plan_slug' => 'required|string|exists:subscription_plans,slug',
            'ends_at'   => 'nullable|date|after:today',
            'notes'     => 'nullable|string|max:500',
        ]);

        // Verify the target user exists and is a seller
        $targetUser = User::find($userId);
        if (! $targetUser) {
            return response()->json([
                'success' => false,
                'message' => "User #{$userId} not found.",
            ], 404);
        }

        $isSeller = $targetUser->roles()->where('name', 'seller')->exists()
            || $targetUser->role === 'seller'
            || $targetUser->type === 'seller';

        if (! $isSeller) {
            return response()->json([
                'success' => false,
                'message' => "User #{$userId} is not a seller account. Subscriptions can only be assigned to sellers.",
                'error'   => 'user_not_seller',
            ], 422);
        }

        $plan = SubscriptionPlan::where('slug', $request->plan_slug)->firstOrFail();

        DB::beginTransaction();
        try {
            SellerSubscription::where('user_id', $userId)
                ->where('status', 'active')
                ->update(['status' => 'cancelled']);

            $subscription = SellerSubscription::create([
                'user_id'         => $userId,
                'plan_id'         => $plan->id,
                'status'          => 'active',
                'starts_at'       => Carbon::today(),
                'ends_at'         => $request->ends_at ? Carbon::parse($request->ends_at) : null,
                'next_billing_at' => $request->ends_at ? Carbon::parse($request->ends_at) : null,
                'amount_paid_mmk' => 0,
                'changed_by'      => $request->user()->id,
                'notes'           => $request->notes,
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => "Plan set to {$plan->name} for seller #{$userId}.",
                'data'    => $this->formatSubscription($subscription->load('plan')),
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Admin subscription assign failed: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to assign plan.'], 500);
        }
    }

    /**
     * GET /admin/subscription-plans
     * List all plans (for admin management UI).
     */
    public function adminPlans(): JsonResponse
    {
        $plans = SubscriptionPlan::orderBy('sort_order')->get();
        return response()->json(['success' => true, 'data' => $plans]);
    }

    /**
     * PUT /admin/subscription-plans/{id}
     * Update a plan's limits or pricing.
     */
    public function adminUpdatePlan(Request $request, int $id): JsonResponse
    {
        $plan = SubscriptionPlan::findOrFail($id);

        $request->validate([
            'price_mmk'           => 'sometimes|numeric|min:0',
            'product_limit'       => 'sometimes|integer|min:-1',
            'commission_rate'     => 'sometimes|numeric|min:0|max:1',
            'analytics_enabled'   => 'sometimes|boolean',
            'bulk_import_enabled' => 'sometimes|boolean',
            'priority_support'    => 'sometimes|boolean',
            'custom_storefront'   => 'sometimes|boolean',
            'is_active'           => 'sometimes|boolean',
            'description'         => 'sometimes|nullable|string',
        ]);

        $plan->update($request->only([
            'price_mmk', 'product_limit', 'commission_rate',
            'analytics_enabled', 'bulk_import_enabled', 'priority_support',
            'custom_storefront', 'is_active', 'description',
        ]));

        return response()->json([
            'success' => true,
            'message' => "Plan '{$plan->name}' updated.",
            'data'    => $plan->fresh(),
        ]);
    }

    // ── Private helpers ───────────────────────────────────────────────────

    private function activeSubscription(int $userId): ?SellerSubscription
    {
        return SellerSubscription::with('plan')
            ->where('user_id', $userId)
            ->active()
            ->whereHas('plan', fn ($query) => $query->where('is_active', true))
            ->orderByDesc('starts_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * GET /seller/subscription/history
     * Paid and expired subscription rows so the app can stack Professional periods.
     */
    public function history(Request $request): JsonResponse
    {
        $rows = SellerSubscription::with('plan')
            ->where('user_id', $request->user()->id)
            ->latest('id')
            ->get();

        $productCount = $this->limits->productCount((int) $request->user()->id);
        $quota = $this->limits->forSeller((int) $request->user()->id);

        return response()->json([
            'success' => true,
            'data' => $rows->map(fn (SellerSubscription $subscription) => $this->formatSubscription($subscription, $productCount, $quota)),
            'paid_period_count' => $quota->paidPeriods,
            'product_limit_total' => $quota->unlimited ? -1 : $quota->total,
        ]);
    }

    private function pendingSubscriptionRequest(int $userId): ?SellerSubscription
    {
        return SellerSubscription::with('plan')
            ->where('user_id', $userId)
            ->where('status', 'pending_payment')
            ->latest()
            ->first();
    }

    private function notifyAdmins($notification): void
    {
        $admins = User::where('type', 'admin')
            ->orWhereHas('roles', fn ($query) => $query->where('name', 'admin'))
            ->get()
            ->unique('id');

        foreach ($admins as $admin) {
            try {
                $admin->notify($notification);
            } catch (\Throwable $e) {
                Log::warning('Admin notification failed: ' . $e->getMessage(), ['admin_id' => $admin->id]);
            }
        }
    }

    /** Auto-assign the Basic (free) plan when no subscription record exists. */
    private function assignBasicPlan(int $userId): SellerSubscription
    {
        $basic = SubscriptionPlan::where('slug', 'basic')->firstOrFail();

        // Wrap in a transaction with a row-level lock to prevent duplicate
        // Basic plan rows when concurrent requests hit current() simultaneously.
        return DB::transaction(function () use ($userId, $basic) {
            // Re-check inside the transaction — another request may have
            // already created the Basic plan between the outer check and now.
            $existing = SellerSubscription::where('user_id', $userId)
                ->active()
                ->whereHas('plan', fn ($query) => $query->where('is_active', true))
                ->orderByDesc('starts_at')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($existing) {
                return $existing->load('plan');
            }

            return SellerSubscription::create([
                'user_id'         => $userId,
                'plan_id'         => $basic->id,
                'status'          => 'active',
                'starts_at'       => Carbon::today(),
                'ends_at'         => null,
                'amount_paid_mmk' => 0,
            ])->load('plan');
        });
    }

    private function formatSubscription(
        SellerSubscription $s,
        ?int $productCount = null,
        ?SellerProductLimit $quota = null,
    ): array {
        $quota ??= $this->limits->forSeller((int) $s->user_id);
        $used = $productCount ?? $this->limits->productCount((int) $s->user_id);
        $usage = $quota->toUsageArray($used);

        return [
            'id'                => $s->id,
            'user_id'           => $s->user_id,
            'status'            => $s->status,
            'status_label'      => $s->status_label,
            'starts_at'         => $s->starts_at?->toDateString(),
            'ends_at'           => $s->ends_at?->toDateString(),
            'next_billing_at'   => $s->next_billing_at?->toDateString(),
            'days_remaining'    => $s->days_remaining,
            'amount_paid_mmk'   => $s->amount_paid_mmk,
            'payment_reference' => $s->payment_reference,
            'payment_method'    => $s->payment_method,
            'notes'             => $s->notes,
            'products_used'     => $used,
            'product_limit_total' => $usage['product_limit_total'],
            'stacked_product_limit' => $usage['stacked_product_limit'],
            'base_product_limit' => $usage['base_product_limit'],
            'period_product_limit' => $usage['period_product_limit'],
            'paid_period_count' => $usage['paid_period_count'],
            'professional_period_count' => $usage['professional_period_count'],
            'subscription_usage' => $usage,
            'plan'              => $s->plan ? [
                'id'                 => $s->plan->id,
                'slug'               => $s->plan->slug,
                'name'               => $s->plan->name,
                'price_mmk'          => $s->plan->price_mmk,
                'product_limit'      => $s->plan->product_limit,
                'product_limit_label'=> $s->plan->product_limit_label,
                'commission_rate'    => $s->plan->commission_rate,
                'commission_percent' => $s->plan->commission_percent,
                'analytics_enabled'  => $s->plan->analytics_enabled,
                'bulk_import_enabled'=> $s->plan->bulk_import_enabled,
                'priority_support'   => $s->plan->priority_support,
                'custom_storefront'  => $s->plan->custom_storefront,
            ] : null,
            'seller'            => isset($s->user) ? [
                'id'    => $s->user->id,
                'name'  => $s->user->name,
                'email' => $s->user->email,
                'store' => $s->user->sellerProfile?->store_name,
            ] : null,
        ];
    }
}
