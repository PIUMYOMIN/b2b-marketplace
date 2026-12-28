<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaymentSetting extends Model
{
    protected $fillable = ['method', 'enabled', 'label', 'sort_order'];

    protected $casts = [
        'enabled' => 'boolean',
    ];

    // ── Helpers ───────────────────────────────────────────────────────────────

    /** Return enabled payment method keys, falling back to COD if none are enabled. */
    public static function enabledMethods(): array
    {
        $enabled = static::where('enabled', true)
            ->orderBy('sort_order')
            ->pluck('method')
            ->toArray();

        return $enabled ?: ['cash_on_delivery'];
    }

    /**
     * Return a full settings map keyed by method.
     *
     * @return array<string, array{method: string, enabled: bool, label: string, sort_order: int}>
     */
    public static function allSettings(): array
    {
        return static::orderBy('sort_order')
            ->get(['method', 'enabled', 'label', 'sort_order'])
            ->keyBy('method')
            ->toArray();
    }
}
