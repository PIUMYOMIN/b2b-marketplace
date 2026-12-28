<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PaymentSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Manages which payment methods are active on the platform.
 *
 * Admin routes  (require role:admin middleware):
 *   GET  /admin/payment-settings          → list all methods with enabled flag
 *   PATCH /admin/payment-settings/{method} → toggle a single method
 *   PUT  /admin/payment-settings           → bulk update all methods at once
 *
 * Public route (no auth required, cached 5 min):
 *   GET  /payment-methods                  → list of enabled method keys
 */
class PaymentSettingController extends Controller
{
    // ── Admin ─────────────────────────────────────────────────────────────────

    /**
     * GET /admin/payment-settings
     * Returns the full list of payment methods with their enabled/disabled state.
     */
    public function adminIndex(): JsonResponse
    {
        $settings = PaymentSetting::orderBy('sort_order')->get();

        return response()->json([
            'success' => true,
            'data'    => $settings,
        ]);
    }

    /**
     * PATCH /admin/payment-settings/{method}
     * Toggle a single payment method on or off.
     *
     * Body: { enabled: true|false }
     *
     * COD can be disabled while another method remains enabled.
     */
    public function adminToggle(Request $request, string $method): JsonResponse
    {
        $request->validate(['enabled' => 'required|boolean']);

        $setting = PaymentSetting::where('method', $method)->firstOrFail();

        if (
            $method === 'cash_on_delivery'
            && $setting->enabled
            && !$request->boolean('enabled')
            && !PaymentSetting::where('enabled', true)->where('method', '!=', $method)->exists()
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Enable another payment method before turning off Cash on Delivery.',
            ], 422);
        }

        if (
            $method !== 'cash_on_delivery'
            && $setting->enabled
            && !$request->boolean('enabled')
            && !PaymentSetting::where('enabled', true)->where('method', '!=', $method)->exists()
        ) {
            return response()->json([
                'success' => false,
                'message' => 'At least one payment method must remain enabled.',
            ], 422);
        }

        $setting->update(['enabled' => $request->boolean('enabled')]);

        Cache::forget('payment_methods_enabled');

        return response()->json([
            'success' => true,
            'message' => "Payment method '{$setting->label}' has been " . ($setting->enabled ? 'enabled' : 'disabled') . '.',
            'data'    => $setting->fresh(),
        ]);
    }

    /**
     * PUT /admin/payment-settings
     * Bulk update — accepts an array of { method, enabled } objects.
     *
     * Body: { methods: [{ method: "mmqr", enabled: true }, ...] }
     */
    public function adminBulkUpdate(Request $request): JsonResponse
    {
        $request->validate([
            'methods'           => 'required|array',
            'methods.*.method'  => 'required|string|distinct|exists:payment_settings,method',
            'methods.*.enabled' => 'required|boolean',
        ]);

        $requested = collect($request->input('methods'))
            ->keyBy('method')
            ->map(fn (array $item) => (bool) $item['enabled']);
        $current = PaymentSetting::query()->pluck('enabled', 'method');
        $next = $current->merge($requested);

        if (!$next->contains(true)) {
            return response()->json([
                'success' => false,
                'message' => 'At least one payment method must remain enabled.',
            ], 422);
        }

        foreach ($requested as $method => $enabled) {
            PaymentSetting::where('method', $method)->update(['enabled' => $enabled]);
        }

        Cache::forget('payment_methods_enabled');

        return response()->json([
            'success' => true,
            'message' => 'Payment settings updated successfully.',
            'data'    => PaymentSetting::orderBy('sort_order')->get(),
        ]);
    }

    // ── Public ────────────────────────────────────────────────────────────────

    /**
     * GET /payment-methods
     * Returns the list of enabled payment method keys.
     * Cached for 5 minutes to reduce DB hits.
     * Falls back to COD only if no methods are enabled.
     */
    public function publicIndex(): JsonResponse
    {
        $methods = Cache::remember('payment_methods_enabled', 300, fn () => PaymentSetting::enabledMethods());

        return response()->json([
            'success' => true,
            'data'    => $methods,
        ]);
    }
}
