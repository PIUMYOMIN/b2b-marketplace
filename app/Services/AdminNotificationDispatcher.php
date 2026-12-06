<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Throwable;

class AdminNotificationDispatcher
{
    public function notifyAdmins(Notification $notification, string $failureContext): void
    {
        try {
            $admins = User::query()
                ->where('type', 'admin')
                ->orWhereHas('roles', fn ($query) => $query->where('name', 'admin'))
                ->get()
                ->unique('id');
        } catch (Throwable $exception) {
            Log::warning($failureContext . ' Recipient lookup failed.', [
                'exception' => $exception->getMessage(),
            ]);

            return;
        }

        foreach ($admins as $admin) {
            try {
                $admin->notify($notification);
            } catch (Throwable $exception) {
                Log::warning($failureContext, [
                    'admin_id' => $admin->id,
                    'exception' => $exception->getMessage(),
                ]);
            }
        }
    }
}
