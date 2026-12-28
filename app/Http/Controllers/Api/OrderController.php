<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AdminNotificationDispatcher;
use App\Services\CommissionRateResolver;
use App\Services\Payment\PaymentService;
use App\Notifications\OrderPlaced;
use App\Notifications\OrderDeliveredThankYou;
use App\Notifications\OrderStatusChanged;
use App\Notifications\DeliveryStatusUpdated;
use App\Notifications\NewOrderForAdmin;
use App\Notifications\NewOrderForSeller;
use App\Models\User as UserModel;
use App\Models\CodCommissionInvoice;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\Cart;
use App\Models\Order;
use App\Models\SellerOrder;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PaymentSetting;
use App\Models\OrderItem;
use App\Models\Delivery;
use App\Models\DeliveryUpdate;
use App\Models\Commission;
use App\Models\CommissionRule;
use App\Models\SellerProfile;
use App\Models\SellerWallet;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use App\Mail\OrderOtpMail;

class OrderController extends Controller
{
    const STATUS_PENDING = 'pending';
    const STATUS_CONFIRMED = 'confirmed';
    const STATUS_PROCESSING = 'processing';
    const STATUS_SHIPPED = 'shipped';
    const STATUS_DELIVERED = 'delivered';
    const STATUS_CANCELLED = 'cancelled';

    const PAYMENT_STATUS_PENDING = 'pending';
    const PAYMENT_STATUS_PAID = 'paid';
    const PAYMENT_STATUS_FAILED = 'failed';
    const PAYMENT_STATUS_REFUNDED = 'refunded';

    private function isAdmin(?UserModel $user): bool
    {
        return (bool) ($user?->hasRole('admin') || $user?->type === 'admin');
    }

    private function canViewOrder(?UserModel $user, Order $order): bool
    {
        if (! $user) {
            return false;
        }

        if ($this->isAdmin($user)) {
            return true;
        }

        if ($user->hasRole('seller') || $user->type === 'seller') {
            return (int) $order->seller_id === (int) $user->id;
        }

        if ($user->hasRole('buyer') || $user->type === 'buyer') {
            return (int) $order->buyer_id === (int) $user->id;
        }

        return false;
    }

    /**
     * Buyer (own order), seller (own store order), or admin may cancel.
     */
    private function canManageOrder(?UserModel $user, Order $order): bool
    {
        return $this->canViewOrder($user, $order);
    }

    /**
     * Seller (own store order) or admin may run seller fulfillment actions.
     */
    private function canSellerManageOrder(?UserModel $user, Order $order): bool
    {
        if (! $user) {
            return false;
        }

        if ($this->isAdmin($user)) {
            return true;
        }

        if ($user->hasRole('seller') || $user->type === 'seller') {
            return (int) $order->seller_id === (int) $user->id;
        }

        return false;
    }

    /**
     * Buyer cancel rules:
     * - COD (unpaid until delivery): may cancel while pending/confirmed
     * - Mobile wallet unpaid: may cancel while pending/confirmed
     * - Mobile wallet already paid: buyer cannot cancel (refund via support/admin)
     */
    private function buyerCanCancelOrder(Order $order): bool
    {
        if ($order->payment_status === self::PAYMENT_STATUS_PAID) {
            return false;
        }

        return in_array($order->status, [self::STATUS_PENDING, self::STATUS_CONFIRMED], true);
    }

    public function index()
    {
        $user = Auth::user();
        $baseUrl = config('app.url') . '/storage/';

        // Check user role to determine which orders to show
        if ($user->hasRole('seller')) {
            // For sellers, show orders where they are the seller
            $orders = Order::with([
                    'items.variant.optionValues.option',
                    'delivery.deliveryUpdates',
                    'buyer:id,name,email,phone',
                    'seller:id,name,email,phone',
                    'seller.sellerProfile:id,user_id,store_name,store_slug,store_logo',
                ])
                ->where('seller_id', $user->id)
                ->visibleToSeller()
                ->orderBy('created_at', 'desc')
                ->get();
        } else if ($user->hasRole('buyer')) {
            // For buyers, show their own orders with seller store name
            $orders = Order::with([
                    'items.variant.optionValues.option',
                    'delivery.deliveryUpdates',
                    'buyer:id,name,email,phone',
                    'seller:id,name,email,phone',
                    'seller.sellerProfile:id,user_id,store_name,store_slug,store_logo',
                ])
                ->where('buyer_id', $user->id)
                ->orderBy('created_at', 'desc')
                ->get();
        } else if ($this->isAdmin($user)) {
            // For admins, show all orders
            $orders = Order::with([
                    'items.variant.optionValues.option',
                    'delivery.deliveryUpdates',
                    'buyer:id,name,email,phone',
                    'seller:id,name,email,phone',
                    'seller.sellerProfile:id,user_id,store_name,store_slug,store_logo',
                    'commission.rule',
                ])
                ->orderBy('created_at', 'desc')
                ->get();
        } else {
            return response()->json([
                'success' => false,
                'message' => __('messages.orders.view_unauthorized'),
            ], 403);
        }

        $isAdmin = $this->isAdmin($user);
        $orders = $orders->map(
            fn (Order $order) => $this->formatOrderForList($order, $baseUrl, $isAdmin)
        );

        return response()->json([
            'success' => true,
            'data' => $orders
        ], 200, [], JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function formatOrderForList(Order $order, string $baseUrl, bool $includeCommissionRule = false): array
    {
        $storeName = $order->seller?->sellerProfile?->store_name ?? $order->seller?->name;

        $data = [
            'id' => $order->id,
            'order_number' => $this->jsonSafeString($order->order_number),
            'buyer_id' => $order->buyer_id,
            'seller_id' => $order->seller_id,
            'total_amount' => $order->total_amount,
            'subtotal_amount' => $order->subtotal_amount,
            'shipping_fee' => $order->shipping_fee,
            'tax_amount' => $order->tax_amount,
            'tax_rate' => $order->tax_rate,
            'status' => $order->status,
            'payment_method' => $order->payment_method,
            'payment_status' => $order->payment_status,
            'payment_gateway' => $this->jsonSafeString($order->payment_gateway),
            'payment_reference' => $this->jsonSafeString($order->payment_reference),
            'transaction_id' => $this->jsonSafeString($order->transaction_id),
            'payment_confirmed_at' => $order->payment_confirmed_at?->toIso8601String(),
            'escrow_status' => $this->jsonSafeString($order->escrow_status),
            'shipping_address' => $this->jsonSafeValue($order->shipping_address),
            'billing_address' => $this->jsonSafeValue($order->billing_address),
            'order_notes' => $this->jsonSafeString($order->order_notes),
            'tracking_number' => $this->jsonSafeString($order->tracking_number),
            'shipping_carrier' => $this->jsonSafeString($order->shipping_carrier),
            'estimated_delivery' => $order->estimated_delivery?->toIso8601String(),
            'commission_rate' => $order->commission_rate,
            'commission_amount' => $order->commission_amount,
            'coupon_id' => $order->coupon_id,
            'coupon_code' => $this->jsonSafeString($order->coupon_code),
            'coupon_discount_amount' => $order->coupon_discount_amount,
            'delivered_at' => $order->delivered_at?->toIso8601String(),
            'cancelled_at' => $order->cancelled_at?->toIso8601String(),
            'created_at' => $order->created_at?->toIso8601String(),
            'updated_at' => $order->updated_at?->toIso8601String(),
            'store_name' => $this->jsonSafeString($storeName),
            'can_be_cancelled' => $this->buyerCanCancelOrder($order),
            'buyer' => $this->formatOrderUser($order->buyer),
            'seller' => $this->formatOrderUser($order->seller, true),
            'items' => $order->items->map(fn (OrderItem $item) => $this->formatOrderItemForList($item, $baseUrl))->values(),
            'delivery' => $this->formatDeliveryForList($order->delivery),
        ];

        if ($includeCommissionRule) {
            $commission = $order->commission;
            $rule = $commission?->rule;

            if ($rule) {
                $data['commission_rule'] = [
                    'type' => $rule->type,
                    'reference_id' => $rule->reference_id,
                    'reference_label' => $this->jsonSafeString($rule->reference_label),
                ];
            } elseif (preg_match('/\(rule:\s*fallback\)/i', $commission?->notes ?? '')) {
                $data['commission_rule'] = ['type' => 'fallback'];
            } else {
                $data['commission_rule'] = null;
            }
        }

        return $data;
    }

    /**
     * Compact delivery row for order list (seller / buyer / admin dashboards).
     */
    private function formatDeliveryForList(?Delivery $delivery): ?array
    {
        if (! $delivery) {
            return null;
        }

        return [
            'id' => $delivery->id,
            'order_id' => $delivery->order_id,
            'delivery_method' => $this->jsonSafeString($delivery->delivery_method),
            'status' => $this->jsonSafeString($delivery->status),
            'tracking_number' => $this->jsonSafeString($delivery->tracking_number),
            'carrier_name' => $this->jsonSafeString($delivery->carrier_name),
            'platform_delivery_fee' => $delivery->platform_delivery_fee,
            'delivery_fee_status' => $this->jsonSafeString($delivery->delivery_fee_status),
            'pickup_address' => $this->jsonSafeString($delivery->pickup_address),
            'delivery_address' => $this->jsonSafeString($delivery->delivery_address),
            'assigned_driver_name' => $this->jsonSafeString($delivery->assigned_driver_name),
            'assigned_driver_phone' => $this->jsonSafeString($delivery->assigned_driver_phone),
            'package_weight' => $delivery->package_weight,
            'estimated_delivery_date' => $delivery->estimated_delivery_date?->toIso8601String(),
            'delivered_at' => $delivery->delivered_at?->toIso8601String(),
            'delivery_updates' => $delivery->relationLoaded('deliveryUpdates')
                ? $delivery->deliveryUpdates->map(fn (DeliveryUpdate $update) => [
                    'id' => $update->id,
                    'status' => $this->jsonSafeString($update->status),
                    'notes' => $this->jsonSafeString($update->notes),
                    'location' => $this->jsonSafeString($update->location),
                    'created_at' => $update->created_at?->toIso8601String(),
                ])->values()
                : [],
        ];
    }

    private function formatOrderUser(?UserModel $user, bool $includeStore = false): ?array
    {
        if (!$user) {
            return null;
        }

        $data = [
            'id' => $user->id,
            'name' => $this->jsonSafeString($user->name),
            'email' => $this->jsonSafeString($user->email),
            'phone' => $this->jsonSafeString($user->phone),
        ];

        if ($includeStore) {
            $data['seller_profile'] = $user->sellerProfile ? [
                'id' => $user->sellerProfile->id,
                'store_name' => $this->jsonSafeString($user->sellerProfile->store_name),
                'store_slug' => $this->jsonSafeString($user->sellerProfile->store_slug),
                'store_logo' => $this->jsonSafeString($user->sellerProfile->store_logo),
            ] : null;
        }

        return $data;
    }

    private function formatOrderItemForList(OrderItem $item, string $baseUrl): array
    {
        $productData = is_array($item->product_data) ? $item->product_data : [];
        $productData = $this->normalizeProductDataImageUrls($productData, $baseUrl);
        $selectedOptions = $item->resolvedSelectedOptions();
        $productSku = $item->variant_sku ?: $item->product_sku;

        return [
            'id' => $item->id,
            'order_id' => $item->order_id,
            'product_id' => $item->product_id,
            'variant_id' => $item->variant_id,
            'product_name' => $this->jsonSafeString($item->product_name),
            'product_sku' => $this->jsonSafeString($productSku),
            'variant_sku' => $this->jsonSafeString($item->variant_sku),
            'selected_options' => $this->jsonSafeValue($selectedOptions ?: $item->selected_options),
            'variant_options' => $this->jsonSafeValue($selectedOptions ?: null),
            'quantity_unit' => $this->jsonSafeString($item->quantity_unit),
            'price' => $item->price,
            'original_price' => $productData['original_price'] ?? null,
            'quantity' => $item->quantity,
            'subtotal' => $item->subtotal,
            'product_data' => $this->jsonSafeValue($productData),
            'created_at' => $item->created_at?->toIso8601String(),
            'updated_at' => $item->updated_at?->toIso8601String(),
        ];
    }

    private function normalizeProductDataImageUrls(array $productData, string $baseUrl): array
    {
        if (isset($productData['images']) && is_array($productData['images'])) {
            foreach ($productData['images'] as &$image) {
                if (is_array($image) && !empty($image['url']) && !str_starts_with($image['url'], 'http')) {
                    $image['url'] = $baseUrl . ltrim($image['url'], '/');
                } elseif (is_string($image) && !str_starts_with($image, 'http')) {
                    $image = $baseUrl . ltrim($image, '/');
                }
            }
            unset($image);
        }

        if (!empty($productData['image']) && is_string($productData['image']) && !str_starts_with($productData['image'], 'http')) {
            $productData['image'] = $baseUrl . ltrim($productData['image'], '/');
        }

        return $productData;
    }

    private function jsonSafeValue(mixed $value): mixed
    {
        if (is_string($value)) {
            return $this->jsonSafeString($value);
        }

        if (is_array($value)) {
            return array_map(fn ($item) => $this->jsonSafeValue($item), $value);
        }

        return $value;
    }

    private function jsonSafeString(?string $value): ?string
    {
        if ($value === null || mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        $converted = @iconv('UTF-8', 'UTF-8//IGNORE', $value);

        return $converted === false ? null : $converted;
    }

    // ── OTP ────────────────────────────────────────────────────────────────────

    /**
     * POST /orders/request-otp
     *
     * Validates the cart + shipping fields, calculates the total,
     * then emails a 6-digit OTP to the authenticated buyer.
     * The OTP is stored temporarily on a draft order (status=pending, otp_verified=false).
     * The actual order creation is completed in store() after OTP verification.
     */
    public function requestOtp(Request $request)
    {
        $user = Auth::user();

        $request->validate([
            'items'                        => 'required|array|min:1',
            'items.*.product_id'           => 'required|exists:products,id',
            'items.*.variant_id'           => 'nullable|exists:product_variants,id',
            'items.*.quantity'             => 'required|integer|min:1',
            'shipping_address'             => 'required|array',
            'shipping_address.full_name'   => 'required|string',
            'shipping_address.phone'       => 'required|string',
            'shipping_address.address'     => 'required|string',
            'payment_method'               => 'required|in:kbz_pay,wave_pay,cb_pay,aya_pay,mmqr,cash_on_delivery',
        ]);

        if (!in_array($request->payment_method, PaymentSetting::enabledMethods(), true)) {
            return response()->json([
                'success' => false,
                'message' => 'The selected payment method is not currently available.',
            ], 422);
        }

        // Quick stock check before bothering to send an email
        foreach ($request->items as $item) {
            $product = Product::findOrFail($item['product_id']);
            if (!$product->is_active) {
                return response()->json(['success' => false, 'message' => "Product \"{$product->name_en}\" is no longer available."], 422);
            }
            if (!empty($item['variant_id'])) {
                $variant = $product->variants()->where('id', $item['variant_id'])->where('is_active', true)->first();
                if (!$variant || ($product->product_type === 'physical' && $variant->quantity < $item['quantity'])) {
                    return response()->json(['success' => false, 'message' => "Insufficient stock for \"{$product->name_en}\"."], 422);
                }
                // MOQ + step validation (variant-level)
                if ($error = $variant->validateMoqStep($item['quantity'])) {
                    return response()->json(['success' => false, 'message' => $error], 422);
                }
            } elseif ($product->product_type === 'physical') {
                if ((float) ($product->quantity ?? 0) < (float) $item['quantity']) {
                    return response()->json(['success' => false, 'message' => "Insufficient stock for \"{$product->name_en}\"."], 422);
                }

                // MOQ + step validation (product-level, no variant)
                if ($error = $product->validateMoqStep($item['quantity'])) {
                    return response()->json(['success' => false, 'message' => $error], 422);
                }
            } else {
                // MOQ + step validation (product-level, no variant)
                if ($error = $product->validateMoqStep($item['quantity'])) {
                    return response()->json(['success' => false, 'message' => $error], 422);
                }
            }
        }

        // Calculate estimated total to show in the email.
        // Use the seller's delivery zone fee where available, falling back to 8,000 MMK.
        $otpQuoteItems = collect($request->items)->map(function ($item) {
            $product = Product::find($item['product_id']);
            return [
                'product' => $product,
                'quantity' => $item['quantity'] ?? 0,
            ];
        })->all();
        $subtotal = collect($otpQuoteItems)->sum(function ($item) {
            $product = $item['product'];
            return $product ? $product->price * $item['quantity'] : 0;
        });

        // Resolve shipping fee from the seller's delivery zones (best-effort — items may
        // span multiple sellers, so we use the first seller found as an estimate).
        $addr            = $request->shipping_address;
        $firstSellerId   = Product::find($request->items[0]['product_id'])?->seller_id;
        $sellerProfile   = $firstSellerId ? SellerProfile::where('user_id', $firstSellerId)->first() : null;
        $matchedZone     = $sellerProfile?->activeDeliveryAreas()
            ->byLocation(
                $addr['country'] ?? 'Myanmar',
                $addr['state'] ?? null,
                $addr['city'] ?? null,
                $addr['township'] ?? null
            )
            ->orderByDesc('sort_order')
            ->first();
        $estimatedWeight = $this->calculateOrderWeight($otpQuoteItems);
        $estimatedShipping = $matchedZone
            ? $matchedZone->getShippingFeeForOrder($subtotal, $estimatedWeight)
            : 0;

        $total = $subtotal + $estimatedShipping + ($subtotal * 0.00); // shipping + 5% tax
        $formattedTotal = number_format($total, 0) . ' MMK';

        // Generate a 6-digit OTP
        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $ttl = now()->addMinutes(10);

        // Store OTP in the Laravel Cache (database driver, table: cache).
        //
        // WHY NOT session(): This API runs under Laravel 12's `api` middleware
        // group defined in bootstrap/app.php. That group does NOT include
        // StartSession, so session() always returns a fresh empty store on
        // every request — the OTP written in requestOtp() is invisible to
        // verifyOtp(), producing "No OTP found" every time. Cache persists
        // across stateless Bearer-token requests because it's backed by the
        // database, not the HTTP session.
        Cache::put("order_otp_{$user->id}",          $otp,                 $ttl);
        Cache::put("order_otp_expires_{$user->id}",  $ttl->toISOString(),  $ttl);

        if (empty($user->email)) {
            return response()->json([
                'success' => false,
                'message' => 'An email address is required to verify online payments. Please add an email to your account profile.',
            ], 422);
        }

        // Send synchronously — OTP is time-sensitive, the user is waiting.
        Mail::to($user->email)
            ->send(new OrderOtpMail($otp, $user->name, $formattedTotal, $user->email));

        return response()->json([
            'success'    => true,
            'message'    => "A 6-digit verification code has been sent to {$user->email}.",
            'email_hint' => $this->maskEmail($user->email),
            'expires_in' => 600, // seconds
        ]);
    }

    /**
     * POST /orders/verify-otp
     *
     * Verifies the OTP submitted by the buyer.
     * Returns success so the frontend knows it can proceed to call POST /orders.
     */
    public function verifyOtp(Request $request)
    {
        $user = Auth::user();

        $request->validate([
            'otp' => 'required|string|size:6',
        ]);

        $storedOtp     = Cache::get("order_otp_{$user->id}");
        $storedExpires = Cache::get("order_otp_expires_{$user->id}");

        if (!$storedOtp || !$storedExpires) {
            return response()->json(['success' => false, 'message' => __('messages.orders.otp_not_found')], 422);
        }

        if (now()->gt(\Carbon\Carbon::parse($storedExpires))) {
            Cache::forget("order_otp_{$user->id}");
            Cache::forget("order_otp_expires_{$user->id}");
            return response()->json(['success' => false, 'message' => __('messages.orders.otp_expired')], 422);
        }

        if ($request->otp !== $storedOtp) {
            return response()->json(['success' => false, 'message' => __('messages.orders.otp_incorrect')], 422);
        }

        // Mark verified in Cache with a 5-minute window for the order POST to arrive.
        Cache::put("order_otp_verified_{$user->id}", true, now()->addMinutes(5));
        Cache::forget("order_otp_{$user->id}");
        Cache::forget("order_otp_expires_{$user->id}");

        return response()->json([
            'success' => true,
            'message' => __('messages.orders.otp_verified'),
        ]);
    }

    /** Mask an email address for display: hello@example.com → h***o@e***.com */
    private function maskEmail(string $email): string
    {
        [$local, $domain] = explode('@', $email, 2);
        $maskedLocal  = substr($local, 0, 1) . str_repeat('*', max(strlen($local) - 2, 1)) . substr($local, -1);
        [$domainName, $tld] = array_pad(explode('.', $domain, 2), 2, '');
        $maskedDomain = substr($domainName, 0, 1) . str_repeat('*', max(strlen($domainName) - 1, 1));
        return "{$maskedLocal}@{$maskedDomain}.{$tld}";
    }

    public function store(Request $request)
    {
        DB::beginTransaction();

        try {
            $user = Auth::user();

            // ── OTP gate ────────────────────────────────────────────────────
            $otpVerified = Cache::get("order_otp_verified_{$user->id}");
            if (!$otpVerified) {
                return response()->json([
                    'success' => false,
                    'message' => __('messages.orders.otp_required'),
                    'code'    => 'OTP_REQUIRED',
                ], 403);
            }
            // Consume the verification flag — one OTP = one order
            Cache::forget("order_otp_verified_{$user->id}");

            // ── Idempotency — prevent double-submit ───────────────────────
            // Frontend sends X-Idempotency-Key (UUID) with every order POST.
            // We lock on it for 30 minutes — a repeat request with the same key
            // returns the already-created order rather than creating a second one.
            $idempKey = $request->header('X-Idempotency-Key');
            if ($idempKey) {
                $cacheKey = "order_idem_{$user->id}_{$idempKey}";
                if ($existingOrderId = Cache::get($cacheKey)) {
                    $existingOrder = Order::find($existingOrderId);
                    if ($existingOrder) {
                        DB::rollBack();
                        return response()->json([
                            'success' => true,
                            'message' => 'Order already placed.',
                            'data'    => ['orders' => [$existingOrder]],
                        ]);
                    }
                }
            }

            // Validate request - UPDATED PAYMENT METHODS
            $request->validate([
                'items' => 'required|array|min:1',
                'items.*.product_id' => 'required|exists:products,id',
                'items.*.variant_id' => 'nullable|exists:product_variants,id',
                'items.*.selected_options' => 'nullable|array',
                'items.*.quantity' => 'required|integer|min:1',
                'shipping_address' => 'required|array',
                'shipping_address.full_name' => 'required|string',
                'shipping_address.phone' => 'required|string',
                'shipping_address.address' => 'required|string',
                'payment_method' => 'required|in:kbz_pay,wave_pay,cb_pay,aya_pay,mmqr,cash_on_delivery',
                // Coupon fields (all optional — coupon is not required at checkout)
                'coupon_code' => 'nullable|string|max:50',
                'coupon_id' => 'nullable|integer|exists:coupons,id',
                'coupon_discount_amount' => 'nullable|numeric|min:0',
            ]);

            if (!in_array($request->payment_method, PaymentSetting::enabledMethods(), true)) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'The selected payment method is not currently available.',
                ], 422);
            }

            // Get cart items or use provided items
            $cartItems = $request->items;
            $userCart = Cart::where('user_id', $user->id)->get();

            // Resolve and re-validate coupon server-side so the discount
            // cannot be spoofed by sending an inflated coupon_discount_amount.
            $coupon = null;
            $totalCouponDiscount = 0;

            if ($request->filled('coupon_code')) {
                $coupon = Coupon::where('code', strtoupper($request->coupon_code))->first();

                if (!$coupon) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Coupon code not found',
                    ], 422);
                }

                $validationError = $coupon->getValidationError();
                if ($validationError) {
                    return response()->json([
                        'success' => false,
                        'message' => $validationError,
                    ], 422);
                }

                if ($coupon->hasUserExhausted($user->id)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'You have already used this coupon',
                    ], 422);
                }
            }

            // Group items by seller to create separate orders
            $itemsBySeller = [];
            $subtotal = 0;

            foreach ($cartItems as $item) {
                $product = Product::with('seller.sellerProfile')
                    ->whereKey($item['product_id'])
                    ->lockForUpdate()
                    ->first();

                if (!$product) {
                    throw new \Exception("Product not found: " . $item['product_id']);
                }

                if (!$product->is_active) {
                    throw new \Exception("Product is not available: " . $product->name_en);
                }

                if (! $product->canCheckout()) {
                    throw new \Exception($product->checkoutBlockedMessage());
                }

                // Variant-aware stock check
                $variant = null;
                if (!empty($item['variant_id'])) {
                    $variant = ProductVariant::with(['optionValues.option'])
                        ->whereKey($item['variant_id'])
                        ->where('product_id', $product->id)
                        ->where('is_active', true)
                        ->lockForUpdate()
                        ->first();

                    if (!$variant) {
                        throw new \Exception("Selected variant is not available for: " . $product->name_en);
                    }
                    if ($product->product_type === 'physical' && $variant->quantity < $item['quantity']) {
                        throw new \Exception("Insufficient stock for: " . $product->name_en);
                    }
                    // MOQ + step validation (variant-level)
                    if ($error = $variant->validateMoqStep($item['quantity'])) {
                        throw new \Exception($error);
                    }
                } elseif ($product->product_type === 'physical') {
                    if ((float) ($product->quantity ?? 0) < (float) $item['quantity']) {
                        throw new \Exception("Insufficient stock for: " . $product->name_en);
                    }

                    // MOQ + step validation (product-level, no variant)
                    if ($error = $product->validateMoqStep($item['quantity'])) {
                        throw new \Exception($error);
                    }
                } else {
                    // MOQ + step validation (product-level, no variant)
                    if ($error = $product->validateMoqStep($item['quantity'])) {
                        throw new \Exception($error);
                    }
                }

                // Resolve effective price: wholesale tier > sale price > base price.
                // Tier pricing takes precedence — consistent with CartController and
                // ProductDetail.jsx display logic so the buyer is never charged more
                // than what they saw in the cart.
                $baseItemPrice = $variant ? (float) $variant->price : (float) $product->price;
                $resolved  = $variant
                    ? $variant->resolveWholesalePrice((float) $item['quantity'])
                    : $product->resolveWholesalePrice((float) $item['quantity']);
                $tierPrice = $resolved['price'] !== $baseItemPrice ? $resolved['price'] : null;
                $itemPrice = $product->resolveBuyerUnitPrice($baseItemPrice, $tierPrice)['selling_price'];
                $sellerId = $product->seller_id;
                $itemTotal = $itemPrice * $item['quantity'];
                $subtotal += $itemTotal;

                if (!isset($itemsBySeller[$sellerId])) {
                    $itemsBySeller[$sellerId] = [];
                }

                $cartMatch = $userCart->first(function ($row) use ($product, $variant) {
                    return (int) $row->product_id === (int) $product->id
                        && (int) ($row->variant_id ?? 0) === (int) ($variant?->id ?? 0);
                });

                $itemsBySeller[$sellerId][] = [
                    'product'           => $product,
                    'variant'           => $variant,
                    'quantity'          => $item['quantity'],
                    'price'             => $itemPrice,
                    'subtotal'          => $itemTotal,
                    'selected_options'  => $item['selected_options'] ?? $cartMatch?->selected_options,
                ];
            }

            // Compute the coupon against the same resolved line subtotals used
            // for checkout, including sale and wholesale pricing.
            if ($coupon) {
                $couponSellerItems = $itemsBySeller[$coupon->seller_id] ?? [];
                $applicableSubtotal = collect($couponSellerItems)
                    ->filter(fn ($item) => $coupon->appliesToProduct($item['product']))
                    ->sum('subtotal');

                if ($applicableSubtotal <= 0) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => 'This coupon does not apply to any of your selected products',
                    ], 422);
                }

                $totalCouponDiscount = $coupon->calculateDiscount((float) $applicableSubtotal);
            }

            // Create orders for each seller
            $orders = [];
            $couponOrder = null;

            foreach ($itemsBySeller as $sellerId => $sellerItems) {
                // Calculate seller-specific totals
                $sellerSubtotal = collect($sellerItems)->sum('subtotal');

                // ── Resolve shipping fee from seller's delivery zones ──────────────
                // Matches the buyer's destination. If no zone matches, the order is rejected
                // instead of applying a dummy shipping fee.
                $addr          = $request->shipping_address;
                $sellerProfile = SellerProfile::where('user_id', $sellerId)->first();
                $matchedZone   = $sellerProfile?->activeDeliveryAreas()
                    ->byLocation(
                        $addr['country'] ?? 'Myanmar',
                        $addr['state']   ?? null,
                        $addr['city']    ?? null,
                        $addr['township'] ?? null
                    )
                    ->orderByDesc('sort_order')
                    ->first();
                $sellerShippingFee = $matchedZone
                    ? $matchedZone->getShippingFeeForOrder(
                        $sellerSubtotal,
                        $this->calculateOrderWeight($sellerItems)
                    )
                    : null;
                if ($sellerShippingFee === null) {
                    throw new \Exception(
                        'This seller does not deliver to the selected address. Please choose another delivery location.'
                    );
                }

                $physicalItems = array_filter(
                    $sellerItems,
                    fn ($item) => ($item['product']->product_type ?? null) === 'physical'
                );
                $estimatedDeliveryDate = null;
                if ($matchedZone && $physicalItems) {
                    $handlingDays = max(array_map(
                        fn ($item) => $this->parseHandlingDays($item['product']->shipping_time ?? null),
                        $physicalItems
                    ));
                    [, $etaMax] = $matchedZone->getBuyerEtaDays($handlingDays);
                    if ($etaMax > 0) {
                        $estimatedDeliveryDate = now()->addDays($etaMax)->startOfDay();
                    }
                }

                $sellerTax = $sellerSubtotal * 0.00;

                $isCouponSellerOrder = $coupon && (int) $sellerId === (int) $coupon->seller_id;
                $sellerCouponDiscount = $isCouponSellerOrder ? $totalCouponDiscount : 0;

                $sellerTotal = max(0, $sellerSubtotal + $sellerShippingFee + $sellerTax - $sellerCouponDiscount);

                // Generate a concurrency-safe public order reference.
                $orderNumber = Order::generateOrderNumber();

                // Resolve commission rate via priority chain:
                // account_level (tier) → business_type → category → default (5%)
                $resolved = app(CommissionRateResolver::class)->resolveForSeller($sellerId, $sellerItems);
                $commissionRate = $resolved['rate'];
                $taxRate = 0.00;
                $commissionAmount = round($sellerSubtotal * $commissionRate, 2);
                $platformRevenue = $commissionAmount + $sellerTax;
                $sellerPayout = $sellerSubtotal - $commissionAmount;

                // Create order
                $order = Order::create([
                    'order_number' => $orderNumber,
                    'buyer_id' => $user->id,
                    'seller_id' => $sellerId,
                    'total_amount' => $sellerTotal,
                    'subtotal_amount' => $sellerSubtotal,
                    'shipping_fee' => $sellerShippingFee,
                    'tax_amount' => $sellerTax,
                    'tax_rate' => $taxRate,
                    'status' => self::STATUS_PENDING,
                    'payment_method' => $request->payment_method,
                    'payment_status' => self::PAYMENT_STATUS_PENDING,
                    'estimated_delivery' => $estimatedDeliveryDate,
                    'shipping_address' => $request->shipping_address,
                    'order_notes' => $request->notes,
                    'commission_rate' => $commissionRate,
                    'commission_amount' => $commissionAmount,
                    // Coupon columns (populated when a coupon was applied)
                    'coupon_id' => $isCouponSellerOrder ? $coupon->id : null,
                    'coupon_code' => $isCouponSellerOrder ? $coupon->code : null,
                    'coupon_discount_amount' => $sellerCouponDiscount,
                ]);
                if ($isCouponSellerOrder) {
                    $couponOrder = $order;
                }

                // Record commission in commissions table for admin revenue tracking
                Commission::create([
                    'order_id' => $order->id,
                    'seller_id' => $sellerId,
                    'amount' => $commissionAmount,
                    'commission_rate' => $commissionRate,
                    'tax_amount' => $sellerTax,
                    'tax_rate' => $taxRate,
                    'platform_revenue' => $platformRevenue,
                    'seller_payout' => $sellerPayout,
                    'status' => 'pending',
                    'due_date' => now()->addDays(30),
                    'notes' => "Order {$orderNumber}: {$commissionRate}% commission + 5% tax (rule: {$resolved['rule_type']})",
                    'commission_rule_id' => $resolved['rule_id'],
                ]);

                // Create order items
                foreach ($sellerItems as $item) {
                    $selectedOptions = OrderItem::mergeSelectedOptions(
                        $item['variant'],
                        $item['selected_options'] ?? null,
                    );
                    $snapshot = OrderItem::buildSnapshot($item['product'], $item['variant']);

                    OrderItem::create([
                        'order_id'         => $order->id,
                        'product_id'       => $item['product']->id,
                        'variant_id'       => $item['variant']?->id,
                        'product_name'     => $item['product']->name_en,
                        'product_sku'      => $item['product']->sku,
                        'variant_sku'      => $item['variant']?->sku,
                        'selected_options' => $selectedOptions ?: null,
                        'quantity_unit'    => $item['variant']
                            ? $item['variant']->effectiveUnit()
                            : $item['product']->effectiveUnit(),
                        'price'            => $item['price'],
                        'quantity'         => $item['quantity'],
                        'subtotal'         => $item['subtotal'],
                        'product_data'     => array_merge($snapshot, [
                            'name'           => $item['product']->name_en,
                            'description'    => $item['product']->description_en,
                            'specifications' => $item['product']->specifications,
                            'category'       => $item['product']->category?->name_en ?? 'Uncategorized',
                            'seller_name'    => $item['product']->seller?->name ?? 'Unknown Seller',
                            'charged_price'  => (float) $item['price'],
                            'selected_options' => $selectedOptions ?: null,
                        ]),
                    ]);

                    // Deduct stock from the selected variant or from product-level stock
                    // for simple physical products with no variant rows.
                    if ($item['variant'] && $item['product']->product_type === 'physical') {
                        $item['variant']->deductStock($item['quantity']);
                    } elseif ($item['product']->product_type === 'physical') {
                        if ((float) ($item['product']->quantity ?? 0) < (float) $item['quantity']) {
                            throw new \Exception("Insufficient stock for: " . $item['product']->name_en);
                        }

                        $item['product']->decrement('quantity', $item['quantity']);
                    }
                }

                // Create delivery record for each order
                Delivery::create([
                    'order_id' => $order->id,
                    'supplier_id' => $sellerId,
                    'delivery_method' => 'supplier', // Unchosen until seller picks a method (status stays pending)
                    'pickup_address' => $this->getSupplierAddress($sellerId),
                    'delivery_address' => $this->formatShippingAddress($request->shipping_address),
                    'status' => 'pending',
                    'package_weight' => $this->calculateOrderWeight($sellerItems),
                    'estimated_delivery_date' => $estimatedDeliveryDate,
                ]);

                $orders[] = $order;

                // ── Fire notifications ──────────────────────────────────────
                // COD: send buyer + seller confirmation immediately.
                // Non-COD order notifications are deferred until the gateway
                // confirms payment in PaymentService::markPaid().
                try {
                    if ($order->payment_method === Order::PAYMENT_CASH_ON_DELIVERY) {
                        $order->buyer->notify(new OrderPlaced($order));

                        $sellerUser = UserModel::find($sellerId);
                        if ($sellerUser) {
                            $sellerUser->notify(new NewOrderForSeller($order));
                        }
                    }
                } catch (\Exception $notifEx) {
                    \Log::warning('Order notification failed: ' . $notifEx->getMessage());
                }
            }

            // Record usage against the order that actually received the coupon.
            if ($coupon && $couponOrder) {
                $coupon->recordUsage($user->id, $couponOrder->id, $totalCouponDiscount);
            }

            // Clear cart immediately only for COD. Online payments keep the cart
            // until the gateway callback confirms payment, so buyers can retry.
            // Online order admin email/push is sent by markPaid() only after
            // gateway confirmation; COD is confirmed on placement.
            if ($request->payment_method === Order::PAYMENT_CASH_ON_DELIVERY) {
                Cart::where('user_id', $user->id)->delete();
            }

            // ── Create seller_orders rows (one per seller) ──────────────
            // This gives each seller an independent sub-order with their own
            // status, shipping, and order number — without splitting the buyer's receipt.
            foreach ($orders as $idx => $order) {
                SellerOrder::firstOrCreate(
                    ['order_id' => $order->id, 'seller_id' => $order->seller_id],
                    [
                        'order_number'      => SellerOrder::generateNumber($order->order_number, $idx),
                        'subtotal_amount'   => $order->subtotal_amount,
                        'shipping_fee'      => $order->shipping_fee,
                        'tax_amount'        => $order->tax_amount,
                        'commission_amount' => $order->commission_amount,
                        'total_amount'      => $order->total_amount,
                        'delivery_method'   => 'seller',
                        'status'            => 'pending',
                        'payment_method'    => $request->input('payment_method'),
                    ]
                );
            }

            DB::commit();

            // Store idempotency mapping so repeat POSTs return this order
            if (!empty($idempKey)) {
                $firstOrder = $orders[0] ?? null;
                if ($firstOrder) {
                    Cache::put(
                        "order_idem_{$user->id}_{$idempKey}",
                        $firstOrder->id,
                        now()->addMinutes(30)
                    );
                }
            }

            if ($request->payment_method === Order::PAYMENT_CASH_ON_DELIVERY) {
                $adminNotifications = app(AdminNotificationDispatcher::class);
                foreach ($orders as $order) {
                    $adminNotifications->notifyAdmins(
                        new NewOrderForAdmin($order),
                        "Admin new-order notification failed for order {$order->id}."
                    );
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Order created successfully',
                'data' => [
                    'orders' => $orders,
                    'total_orders' => count($orders)
                ]
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Order creation failed: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            $noDelivery = str_contains($e->getMessage(), 'does not deliver');

            return response()->json([
                'success' => false,
                'message' => $noDelivery
                    ? $e->getMessage()
                    : 'Failed to create order: ' . $e->getMessage(),
            ], $noDelivery ? 422 : 500);
        }
    }

    public function show(Order $order)
    {
        $user = Auth::user();

        if (! $this->canViewOrder($user, $order)) {
            return response()->json([
                'success' => false,
                'message' => __('messages.orders.view_unauthorized')
            ], 403);
        }

        // Load relations with delivery
        $order->load([
            'items.product',
            'items.variant.optionValues.option',
            'buyer',
            'seller',
            'delivery.deliveryUpdates',
        ]);

        // ✅ Transform images in order items
        foreach ($order->items as $item) {
            $resolvedOptions = $item->resolvedSelectedOptions();
            if ($resolvedOptions) {
                $item->selected_options = $resolvedOptions;
                $item->setAttribute('variant_options', $resolvedOptions);
            }

            // Update product_data images
            $productData = $item->product_data;
            if (!empty($productData['images']) && is_array($productData['images'])) {
                $productData['images'] = $this->formatImages($productData['images']);
                $item->product_data = $productData;
            }

            // Update product images
            if ($item->product && !empty($item->product->images)) {
                $item->product->images = $this->formatImages($item->product->images);
            }
        }

        // ✅ Transform delivery proof image if exists
        if ($order->delivery && $order->delivery->delivery_proof_image) {
            if (!str_starts_with($order->delivery->delivery_proof_image, 'http')) {
                $order->delivery->delivery_proof_image = url('storage/' . ltrim($order->delivery->delivery_proof_image, '/'));
            }
        }

        return response()->json([
            'success' => true,
            'data' => $order
        ]);
    }

    /**
     * Format images to full URLs (add this helper method to OrderController)
     */
    protected function formatImages($images)
    {
        if (empty($images)) {
            return [];
        }

        $formattedImages = [];

        foreach ($images as $index => $image) {
            if (is_string($image)) {
                // If it's a string URL
                if (!str_starts_with($image, 'http')) {
                    $image = url('storage/' . ltrim($image, '/'));
                }
                $formattedImages[] = [
                    'url' => $image,
                    'angle' => 'default',
                    'is_primary' => $index === 0
                ];
            } else {
                // If it's an object with url/path property
                $url = $image['url'] ?? $image['path'] ?? '';
                if (!str_starts_with($url, 'http')) {
                    $url = url('storage/' . ltrim($url, '/'));
                }
                $formattedImages[] = [
                    'url' => $url,
                    'angle' => $image['angle'] ?? 'default',
                    'is_primary' => $image['is_primary'] ?? ($index === 0)
                ];
            }
        }

        return $formattedImages;
    }

    // Add payment update method
    public function updatePayment(Request $request, Order $order)
    {
        $user = Auth::user();
        if (! $this->isAdmin($user)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        $request->validate([
            'payment_status' => 'required|in:paid,failed,refunded',
            'payment_data' => 'nullable|array'
        ]);

        DB::beginTransaction();
        try {
            $order->update([
                'payment_status' => $request->payment_status,
                'payment_data' => $request->payment_data
            ]);

            // If payment is successful, update order status
            if ($request->payment_status === 'paid') {
                $updates = ['status' => 'confirmed'];

                if ($order->payment_method !== 'cash_on_delivery' && $order->escrow_status !== 'held') {
                    $wallet = SellerWallet::forSeller($order->seller_id);
                    $wallet->holdEscrow((float) $order->total_amount, $order->id, Auth::id());
                    $updates['escrow_status'] = 'held';
                }

                $order->update($updates);
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Payment status updated successfully',
                'data' => $order
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Failed to update payment status: ' . $e->getMessage()
            ], 500);
        }
    }


    public function cancel(Order $order, Request $request)
    {
        $user = Auth::user();

        if (! $this->canManageOrder($user, $order)) {
            return response()->json(['success' => false, 'message' => __('messages.orders.cancel_unauthorized')], 403);
        }

        $isBuyerCancelling = $user
            && (int) $order->buyer_id === (int) $user->id
            && ! $this->isAdmin($user);

        // Buyers: COD or unpaid wallet only (pending/confirmed). Paid wallet → support/admin.
        // Admin/seller may cancel early-stage orders (escrow reverse below if held).
        if ($isBuyerCancelling && ! $this->buyerCanCancelOrder($order)) {
            if ($order->payment_status === self::PAYMENT_STATUS_PAID) {
                return response()->json([
                    'success' => false,
                    'message' => 'Paid orders cannot be cancelled by the buyer. Please contact support for refund assistance.',
                ], 400);
            }

            return response()->json([
                'success' => false,
                'message' => 'Order cannot be cancelled at this stage',
            ], 400);
        }

        if (! $isBuyerCancelling && ! in_array($order->status, [self::STATUS_PENDING, self::STATUS_CONFIRMED], true)) {
            return response()->json(['success' => false, 'message' => 'Order cannot be cancelled at this stage'], 400);
        }

        DB::beginTransaction();
        try {
            $order->update([
                'status' => self::STATUS_CANCELLED,
                'cancelled_at' => now(),
            ]);

            $order->load('items.product', 'items.variant');

            foreach ($order->items as $item) {
                // Restore stock to the specific variant, or to product-level stock
                // for simple physical products with no variant rows.
                if ($item->variant && $item->product?->product_type === 'physical') {
                    $item->variant->increment('quantity', $item->quantity);
                } elseif ($item->product?->product_type === 'physical') {
                    $item->product->increment('quantity', $item->quantity);
                }
            }

            if ($order->coupon_id) {
                $usage = CouponUsage::where('coupon_id', $order->coupon_id)
                    ->where('user_id', $order->buyer_id)
                    ->where('order_id', $order->id)
                    ->first();

                if ($usage) {
                    $usage->delete();
                    Coupon::where('id', $order->coupon_id)
                        ->where('used_count', '>', 0)
                        ->decrement('used_count');
                }
            }

            // FIX: cancel the associated delivery record so it doesn't remain
            // in-progress while the order itself is cancelled.
            $delivery = Delivery::where('order_id', $order->id)->first();
            if ($delivery && !in_array($delivery->status, ['delivered', 'failed'])) {
                $delivery->update(['status' => 'cancelled']);
            }

            if ($order->escrow_status === 'held') {
                $wallet = SellerWallet::lockForSeller($order->seller_id);
                $wallet->reverseEscrow((float) $order->total_amount, $order->id, Auth::id());
                $order->update(['escrow_status' => 'released']);
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Order cancelled successfully',
                'data' => $order->fresh(),
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Order cancellation failed: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to cancel order: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Confirm order (for sellers)
     */
    public function confirm(Order $order)
    {

        $user = Auth::user();
        if (! $this->canSellerManageOrder($user, $order)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        if ($order->status !== self::STATUS_PENDING) {
            return response()->json(['success' => false, 'message' => 'Only pending orders can be confirmed'], 400);
        }

        if (! $order->sellerMayFulfill()) {
            return response()->json([
                'success' => false,
                'message' => 'This order is waiting for payment and cannot be fulfilled yet.',
            ], 422);
        }

        $previousStatus = $order->status;
        $order->status = 'confirmed';
        $order->save();

        // store() already creates a Delivery record when the order is placed.
        // Keep it in "pending" so the seller must explicitly choose self delivery
        // or platform logistics before dispatch.
        $delivery = Delivery::where('order_id', $order->id)->first();
        if ($delivery) {
            DeliveryUpdate::create([
                'delivery_id' => $delivery->id,
                'user_id' => Auth::id(),
                'status' => 'pending',
                'notes' => 'Order confirmed by seller. Delivery method selection is pending.',
            ]);
        }

        $this->notifyBuyerOrderStatusChanged($order, $previousStatus);

        return response()->json([
            'success' => true,
            'message' => 'Order confirmed successfully',
            'data' => $order->load(['items', 'delivery']),
        ]);
    }

    /**
     * Mark order as processing (for sellers)
     */
    public function process(Order $order)
    {
        $user = Auth::user();

        if (! $this->canSellerManageOrder($user, $order)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized to process this order'
            ], 403);
        }

        if ($order->status !== self::STATUS_CONFIRMED) {
            return response()->json([
                'success' => false,
                'message' => 'Order must be confirmed before processing'
            ], 400);
        }

        if (! $order->sellerMayFulfill()) {
            return response()->json([
                'success' => false,
                'message' => 'This order is waiting for payment and cannot be fulfilled yet.',
            ], 422);
        }

        $previousStatus = $order->status;

        $order->update([
            'status' => self::STATUS_PROCESSING
        ]);

        $this->notifyBuyerOrderStatusChanged($order, $previousStatus);

        return response()->json([
            'success' => true,
            'message' => 'Order marked as processing'
        ]);
    }

    /**
     * Mark order as shipped (for sellers)
     */
    public function ship(Request $request, Order $order)
    {
        $user = Auth::user();

        if (! $this->canSellerManageOrder($user, $order)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized to ship this order'
            ], 403);
        }

        if (!in_array($order->status, [self::STATUS_CONFIRMED, self::STATUS_PROCESSING])) {
            return response()->json([
                'success' => false,
                'message' => 'Order cannot be shipped in current status'
            ], 400);
        }

        if (! $order->sellerMayFulfill()) {
            return response()->json([
                'success' => false,
                'message' => 'This order is waiting for payment and cannot be fulfilled yet.',
            ], 422);
        }

        $request->validate([
            'tracking_number' => 'nullable|string',
            'shipping_carrier' => 'nullable|string'
        ]);

        DB::beginTransaction();

        try {
            $previousStatus = $order->status;

            $order->update([
            'status' => self::STATUS_SHIPPED,
            'tracking_number' => $request->tracking_number,
            'shipping_carrier' => $request->shipping_carrier
            ]);

            $delivery = Delivery::where('order_id', $order->id)->first();
            if ($delivery) {
                $trackingNumber = $request->tracking_number ?: $delivery->tracking_number ?: $delivery->generateTrackingNumber();
                $previousDeliveryStatus = $delivery->status;

                $delivery->update([
                    'status' => 'in_transit',
                    'tracking_number' => $trackingNumber,
                    'carrier_name' => $request->shipping_carrier ?: $delivery->carrier_name ?: 'Self Delivery',
                    'in_transit_at' => now(),
                ]);

                $delivery->deliveryUpdates()->create([
                    'user_id' => $user->id,
                    'status' => 'in_transit',
                    'notes' => 'Order dispatched by seller.',
                ]);
            }

            DB::commit();

            $this->notifyBuyerOrderStatusChanged($order, $previousStatus);
            if ($delivery ?? null) {
                $this->notifyDeliveryStatusChanged(
                    $delivery->fresh(['order.buyer', 'order.seller']),
                    $previousDeliveryStatus ?? null,
                    (int) $user->id
                );
            }
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Order shipment failed: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to mark order as shipped: ' . $e->getMessage(),
            ], 500);
        }

        return response()->json([
            'success' => true,
            'message' => 'Order marked as shipped'
        ]);
    }

    /**
     * Mark order as delivered (for buyers)
     */
    public function confirmDelivery(Order $order)
    {
        $user = Auth::user();

        if (! $this->canBuyerConfirmDelivery($user, $order)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized to confirm delivery for this order'
            ], 403);
        }

        $order->loadMissing('delivery');

        if ($order->status === self::STATUS_DELIVERED) {
            return response()->json([
                'success' => true,
                'message' => __('messages.orders.delivery_confirmed')
            ]);
        }

        $deliveryStatus = $order->delivery?->status;
        $canConfirmDelivery = $order->status === self::STATUS_SHIPPED
            || in_array($deliveryStatus, ['out_for_delivery', 'delivered'], true);

        if (! $canConfirmDelivery) {
            return response()->json([
                'success' => false,
                'message' => 'Order must be shipped or out for delivery before confirming delivery'
            ], 400);
        }

        DB::beginTransaction();
        try {
            $this->finalizeDeliveredOrder($order, $user, 'Delivery confirmed by buyer.');
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Delivery confirmation failed: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to confirm delivery: ' . $e->getMessage(),
            ], 500);
        }

        try {
            $order->load('items', 'buyer', 'seller.sellerProfile');
            $order->buyer->notify(new OrderDeliveredThankYou($order));
        } catch (\Exception $notifEx) {
            \Log::warning('OrderDeliveredThankYou notification failed: ' . $notifEx->getMessage());
        }

        return response()->json([
            'success' => true,
            'message' => __('messages.orders.delivery_confirmed')
        ]);
    }

    private function finalizeDeliveredOrder(Order $order, UserModel $actor, string $deliveryNote): void
    {
        $order->refresh();
        $delivery = Delivery::where('order_id', $order->id)->first();

        if ($delivery && $delivery->status !== 'delivered') {
            $delivery->update([
                'status' => 'delivered',
                'delivered_at' => now(),
            ]);

            $delivery->deliveryUpdates()->create([
                'user_id' => $actor->id,
                'status' => 'delivered',
                'notes' => $deliveryNote,
            ]);
        }

        if ($order->status !== self::STATUS_DELIVERED) {
            $order->update([
                'status' => self::STATUS_DELIVERED,
                'delivered_at' => now(),
            ]);
        }

        Commission::where('order_id', $order->id)
            ->where('status', 'pending')
            ->update([
                'status' => 'collected',
                'collected_at' => now(),
            ]);

        $commission = Commission::where('order_id', $order->id)->first();

        if ($order->payment_method !== 'cash_on_delivery') {
            if ($order->escrow_status === 'held') {
                $wallet = SellerWallet::lockForSeller($order->seller_id);
                $wallet->releaseEscrow(
                    escrowAmount: (float) $order->total_amount,
                    sellerPayout: (float) ($commission?->seller_payout ?? ($order->subtotal_amount - $order->commission_amount)),
                    commissionAmount: (float) $order->commission_amount,
                    orderId: $order->id,
                    actorId: $actor->id
                );
            }

            $order->update(['escrow_status' => 'released']);
            return;
        }

        if (!CodCommissionInvoice::where('order_id', $order->id)->exists()) {
            CodCommissionInvoice::create([
                'invoice_number' => 'COD-' . now()->format('YmdHis') . '-' . mt_rand(1000, 9999),
                'order_id' => $order->id,
                'seller_id' => $order->seller_id,
                'order_subtotal' => $order->subtotal_amount,
                'commission_rate' => $order->commission_rate,
                'commission_amount' => $order->commission_amount,
                'status' => 'outstanding',
                'due_date' => now()->addDays(7)->toDateString(),
                'seller_notes' => "Commission owed for COD order #{$order->order_number}. Please settle within 7 days via bank transfer.",
            ]);

            $wallet = SellerWallet::forSeller($order->seller_id);
            $wallet->increment('cod_commission_outstanding', $order->commission_amount);
            $wallet->transactions()->create([
                'order_id' => $order->id,
                'type' => 'cod_invoice',
                'amount' => -(float) $order->commission_amount,
                'escrow_balance_after' => $wallet->escrow_balance,
                'available_balance_after' => $wallet->available_balance,
                'notes' => "COD commission invoice raised for order #{$order->order_number}. Amount: {$order->commission_amount} MMK.",
                'created_by' => $actor->id,
            ]);
        }
    }

    /**
     * Get seller's recent orders for dashboard
     */
    public function sellerRecentOrders()
    {
        $user = Auth::user();

        if (!$user->hasRole('seller')) {
            return response()->json([
                'success' => false,
                'message' => 'Only sellers can access this endpoint'
            ], 403);
        }

        $orders = Order::with(['items', 'buyer'])
            ->where('seller_id', $user->id)
            ->visibleToSeller()
            ->orderBy('created_at', 'desc')
            ->limit(10)
            ->get();

        return response()->json([
            'success' => true,
            'data' => $orders
        ]);
    }

    /**
     * Get order statistics for seller dashboard
     */
    public function sellerOrderStats()
    {
        $user = Auth::user();

        if (!$user->hasRole('seller')) {
            return response()->json([
                'success' => false,
                'message' => 'Only sellers can access this endpoint'
            ], 403);
        }

        $sellerOrders = Order::where('seller_id', $user->id)->visibleToSeller();
        $totalOrders = (clone $sellerOrders)->count();
        $pendingOrders = (clone $sellerOrders)->where('status', self::STATUS_PENDING)->count();
        $confirmedOrders = (clone $sellerOrders)->where('status', self::STATUS_CONFIRMED)->count();
        $shippedOrders = (clone $sellerOrders)->where('status', self::STATUS_SHIPPED)->count();
        $deliveredOrders = (clone $sellerOrders)->where('status', self::STATUS_DELIVERED)->count();

        $totalRevenue = Order::where('seller_id', $user->id)
            ->where('status', self::STATUS_DELIVERED)
            ->sum('total_amount');

        return response()->json([
            'success' => true,
            'data' => [
                'total_orders' => $totalOrders,
                'pending_orders' => $pendingOrders,
                'confirmed_orders' => $confirmedOrders,
                'shipped_orders' => $shippedOrders,
                'delivered_orders' => $deliveredOrders,
                'total_revenue' => $totalRevenue,
                'pending_revenue' => Order::where('seller_id', $user->id)
                    ->visibleToSeller()
                    ->whereIn('status', [self::STATUS_PENDING, self::STATUS_CONFIRMED, self::STATUS_SHIPPED])
                    ->sum('total_amount')
            ]
        ]);
    }

    // Helper methods for delivery
    private function getSupplierAddress($sellerId)
    {
        // This should fetch the supplier's address from their profile
        // For now, return a default address
        return "Supplier Warehouse Address";
    }

    /**
     * @param  array<string, mixed>  $address
     */
    private function formatShippingAddress(array $address): string
    {
        return implode(', ', array_filter([
            $address['full_name'] ?? '',
            $address['phone'] ?? '',
            $address['address'] ?? '',
            $address['township'] ?? '',
            $address['city'] ?? '',
            $address['state'] ?? '',
            $address['postal_code'] ?? '',
            $address['country'] ?? '',
        ]));
    }

    private function calculateOrderWeight($items)
    {
        $totalWeight = 0;
        foreach ($items as $item) {
            $product = $item['product'] ?? null;
            if (! $product) {
                continue;
            }
            $weight = (float) ($product->weight_kg ?? 1);
            if ($weight <= 0) {
                $weight = 1;
            }
            $totalWeight += $weight * ($item['quantity'] ?? 0);
        }
        return $totalWeight;
    }

    private function parseHandlingDays(?string $shippingTime): int
    {
        if (!$shippingTime) {
            return 0;
        }
        if (preg_match_all('/\d+/', $shippingTime, $matches) && !empty($matches[0])) {
            return max(array_map('intval', $matches[0]));
        }
        return 0;
    }

    /**
     * GET /orders/checkout-fees
     *
     * Returns the live platform fee rate (resolved from commission_rules table
     * via CommissionRateResolver) and the zone shipping fee (base + weight
     * surcharge), so the checkout page can display accurate totals.
     *
     * Resolution priority (highest → lowest):
     *   1. Seller tier (account_level rule)
     *   2. Business type rule
     *   3. Category rule (first item's category)
     *   4. Platform default rule
     *
     * For multi-seller carts the default rule is returned as a display estimate;
     * the per-seller rate is applied precisely at order creation time.
     */
    public function checkoutFees(Request $request): \Illuminate\Http\JsonResponse
    {
        try {
            $user = $request->user();

            $country  = $request->query('country', 'Myanmar');
            $state    = $request->query('state');
            $city     = $request->query('city');
            $township = $request->query('township');
            $hasLocation = filled($state) && filled($city);

            $platformFeeRate = 0.05;
            $ruleType        = 'default';

            $cartRows = Cart::where('user_id', $user->id)
                ->with([
                    'product.wholesaleTiers',
                    'product.seller.sellerProfile',
                    'variant',
                ])
                ->get();

            $itemsBySeller = [];
            $subtotal      = 0.0;

            foreach ($cartRows as $row) {
                $product = $row->product;
                if (! $product) {
                    continue;
                }

                $variant  = $row->variant_id ? $row->variant : null;
                $quantity = (float) $row->quantity;

                $baseItemPrice = $variant ? (float) $variant->price : (float) $product->price;
                $resolved  = $variant
                    ? $variant->resolveWholesalePrice($quantity)
                    : $product->resolveWholesalePrice($quantity);
                $tierPrice = $resolved['price'] !== $baseItemPrice ? $resolved['price'] : null;
                $itemPrice = $product->resolveBuyerUnitPrice($baseItemPrice, $tierPrice)['selling_price'];

                $itemTotal = $itemPrice * $quantity;
                $subtotal += $itemTotal;
                $sellerId = $product->seller_id;

                if (! isset($itemsBySeller[$sellerId])) {
                    $itemsBySeller[$sellerId] = [
                        'subtotal'       => 0.0,
                        'weight'         => 0.0,
                        'handling_days'  => 0,
                        'seller_name'    => $product->seller?->sellerProfile?->store_name ?? 'Seller',
                    ];
                }

                $itemWeight = (float) ($product->weight_kg ?? 1);
                if ($itemWeight <= 0) {
                    $itemWeight = 1;
                }

                $itemsBySeller[$sellerId]['subtotal'] += $itemTotal;
                $itemsBySeller[$sellerId]['weight'] += $itemWeight * $quantity;
                $itemsBySeller[$sellerId]['handling_days'] = max(
                    $itemsBySeller[$sellerId]['handling_days'],
                    $this->parseHandlingDays($product->shipping_time ?? null)
                );
            }

            if (! empty($itemsBySeller)) {
                $sellerIds = array_keys($itemsBySeller);

                if (count($sellerIds) === 1) {
                    $sellerId    = $sellerIds[0];
                    $sellerItems = $cartRows->map(fn ($c) => ['product' => $c->product])->values()->toArray();
                    $resolved    = app(CommissionRateResolver::class)->resolveForSeller($sellerId, $sellerItems);
                    $platformFeeRate = $resolved['rate'];
                    $ruleType        = $resolved['rule_type'];
                } else {
                    $rule = CommissionRule::active()->where('type', 'default')->first();
                    if ($rule) {
                        $platformFeeRate = (float) $rule->rate;
                    }
                }
            } else {
                $rule = CommissionRule::active()->where('type', 'default')->first();
                if ($rule) {
                    $platformFeeRate = (float) $rule->rate;
                }
            }

            $sellers               = [];
            $totalShipping         = 0.0;
            $overallEtaMin         = null;
            $overallEtaMax         = null;
            $allSellersHaveEta     = true;
            $defaultShippingPerSeller = 0.0;

            foreach ($itemsBySeller as $sellerId => $info) {
                $sellerSubtotal = $info['subtotal'];
                $sellerWeight   = (float) ($info['weight'] ?? 0);
                $handlingDays   = (int) ($info['handling_days'] ?? 0);
                $shippingFee    = $defaultShippingPerSeller;
                $shippingQuoted = false;
                $etaMin         = null;
                $etaMax         = null;

                if ($hasLocation) {
                    $sellerProfile = SellerProfile::where('user_id', $sellerId)->first();
                    $matchedZone   = $sellerProfile?->activeDeliveryAreas()
                        ->byLocation($country, $state, $city, $township)
                        ->orderByDesc('sort_order')
                        ->first();

                    if ($matchedZone) {
                        $shippingFee = (float) $matchedZone->getShippingFeeForOrder($sellerSubtotal, $sellerWeight);
                        $shippingQuoted = true;
                        [$etaMin, $etaMax] = $matchedZone->getBuyerEtaDays($handlingDays);
                    }
                }

                if ($etaMin === null || $etaMax === null) {
                    $allSellersHaveEta = false;
                } else {
                    $overallEtaMin = $overallEtaMin === null ? $etaMin : max($overallEtaMin, $etaMin);
                    $overallEtaMax = $overallEtaMax === null ? $etaMax : max($overallEtaMax, $etaMax);
                }

                $totalShipping += $shippingFee;
                $sellers[] = [
                    'seller_id'          => $sellerId,
                    'seller_name'        => $info['seller_name'],
                    'shipping_fee'       => round($shippingFee, 2),
                    'shipping_quoted'    => $shippingQuoted,
                    'subtotal'           => round($sellerSubtotal, 2),
                    'weight_kg'          => round($sellerWeight, 2),
                    'estimated_days_min' => $etaMin,
                    'estimated_days_max' => $etaMax,
                ];
            }

            if (! $allSellersHaveEta) {
                $overallEtaMin = null;
                $overallEtaMax = null;
            }

            // Buyer-facing tax is 0% — matches order creation.
            $taxRate = 0.0;
            $tax     = round($subtotal * $taxRate, 2);
            $total   = round($subtotal + $totalShipping + $tax, 2);

            $locationSummary = collect([$township, $city, $state, $country])
                ->filter(fn ($part) => filled($part))
                ->implode(', ');

            return response()->json([
                'success' => true,
                'data'    => [
                    'subtotal'                  => round($subtotal, 2),
                    'shipping_fee'              => round($totalShipping, 2),
                    'shipping_quoted'          => count($sellers) > 0 && collect($sellers)->every(fn ($seller) => $seller['shipping_quoted']),
                    'tax_rate'                  => $taxRate,
                    'tax'                       => $tax,
                    'total'                     => $total,
                    'platform_fee_rate'         => $platformFeeRate,
                    'platform_fee_pct'          => round($platformFeeRate * 100, 2),
                    'rule_type'                 => $ruleType,
                    'sellers'                   => $sellers,
                    'shipping_location_summary' => $locationSummary,
                    'estimated_days_min'        => $overallEtaMin,
                    'estimated_days_max'        => $overallEtaMax,
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('checkoutFees failed: ' . $e->getMessage());

            // Safe fallback so checkout never breaks
            return response()->json([
                'success' => true,
                'data'    => [
                    'subtotal'                  => 0,
                    'shipping_fee'              => 0,
                    'shipping_quoted'         => false,
                    'tax_rate'                  => 0,
                    'tax'                       => 0,
                    'total'                     => 0,
                    'platform_fee_rate'         => 0.05,
                    'platform_fee_pct'          => 5.0,
                    'rule_type'                 => 'fallback',
                    'sellers'                   => [],
                    'shipping_location_summary' => '',
                ],
            ]);
        }
    }

    private function notifyBuyerOrderStatusChanged(Order $order, string $previousStatus): void
    {
        if ($previousStatus === $order->status) {
            return;
        }

        try {
            $order->loadMissing('buyer');
            if ($order->buyer) {
                $order->buyer->notify(new OrderStatusChanged($order, $previousStatus));
            }
        } catch (\Exception $notifEx) {
            Log::warning('OrderStatusChanged notification failed: ' . $notifEx->getMessage(), [
                'order_id' => $order->id,
            ]);
        }
    }

    private function notifyDeliveryStatusChanged(
        Delivery $delivery,
        ?string $previousStatus,
        ?int $actorId = null,
        bool $sendBuyerMail = true
    ): void {
        if ($previousStatus !== null && $previousStatus === $delivery->status) {
            return;
        }

        try {
            $delivery->loadMissing('order.buyer', 'order.seller');
            $order = $delivery->order;

            if ($order?->buyer) {
                $order->buyer->notify(new DeliveryStatusUpdated($delivery, $previousStatus, $sendBuyerMail));
            }

            if ($order?->seller && (int) $order->seller->id !== (int) $actorId) {
                $order->seller->notify(new DeliveryStatusUpdated($delivery, $previousStatus, false));
            }
        } catch (\Exception $notifEx) {
            Log::warning('DeliveryStatusUpdated notification failed: ' . $notifEx->getMessage(), [
                'delivery_id' => $delivery->id,
            ]);
        }
    }
}
