<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'user_id' => $this->user_id,  // FIX: was $this->type (returned role string instead of ID)
            'name' => $this->name,
            'email' => $this->email,
            'pending_email' => $this->when(
                $request->user()?->is($this->resource),
                $this->pending_email
            ),
            'phone' => $this->phone,
            'type' => $this->type,
            'status' => $this->status,
            'is_active' => $this->is_active,
            'social_id' => $this->social_id,
            'social_provider' => $this->social_provider,
            'has_password' => $this->hasLocalPassword(),
            // Expose whether signup still needs role/phone (client resumes /social/role).
            'registration_incomplete' => $this->type === 'pending',
            // Profile fields — all exist in the users table
            'address' => $this->address,
            'city' => $this->city,
            'township' => $this->township,
            'state' => $this->state,
            'country' => $this->country,
            'postal_code' => $this->postal_code,
            'date_of_birth' => $this->date_of_birth,
            'profile_photo' => $this->profile_photo
                ? (str_starts_with($this->profile_photo, 'http')
                    ? $this->profile_photo
                    : url('storage/' . ltrim($this->profile_photo, '/')))
                : null,
            'email_verified_at' => $this->email_verified_at,
            'deletion_requested_at' => $this->deletion_requested_at,
            'deletion_scheduled_at' => $this->deletionScheduledAt(),
            'account_pending_deletion' => $this->canRecoverFromPendingDeletion(),
            'roles' => $this->whenLoaded('roles', fn() => $this->roles->pluck('name'), []),
            'created_at' => $this->created_at,
            'notification_preferences' => $this->notification_preferences ?? [],
            'updated_at' => $this->updated_at,
        ];
    }
}