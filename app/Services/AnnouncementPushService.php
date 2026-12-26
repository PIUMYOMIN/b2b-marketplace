<?php

namespace App\Services;

use App\Models\Announcement;
use App\Models\PushToken;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AnnouncementPushService
{
    public function __construct(
        private readonly ExpoPushService $expoPush,
    ) {}

    /**
     * @return array{sent: int, skipped: bool, reason?: string}
     */
    public function broadcast(Announcement $announcement): array
    {
        if (!$announcement->is_active) {
            return ['sent' => 0, 'skipped' => true, 'reason' => 'inactive'];
        }

        $audience = $announcement->target_audience ?? 'all';
        $userIds = $this->resolveAudienceUserIds($audience);
        $includeGuests = $announcement->display_style === 'notification'
            && ($audience === 'all' || $audience === 'guests');
        $tokens = $this->resolveTokens($userIds, $includeGuests);

        if ($tokens->isEmpty()) {
            return ['sent' => 0, 'skipped' => true, 'reason' => 'no_tokens'];
        }

        $body = Str::limit(trim(strip_tags((string) ($announcement->content ?: $announcement->title))), 120);
        if ($body === '') {
            $body = (string) $announcement->title;
        }

        $message = [
            'title' => (string) $announcement->title,
            'body' => $body,
            'channelId' => 'announcements',
            'sound' => 'default',
            'priority' => 'default',
            'data' => [
                'type' => 'announcement',
                'announcement_id' => (string) $announcement->id,
                'url' => $this->resolveDeepLink($announcement),
            ],
        ];

        $this->expoPush->sendToTokens($tokens, $message);

        Log::info('Announcement push broadcast dispatched.', [
            'announcement_id' => $announcement->id,
            'audience' => $audience,
            'token_count' => $tokens->count(),
        ]);

        return ['sent' => $tokens->count(), 'skipped' => false];
    }

    /** @return Collection<int, int> */
    private function resolveAudienceUserIds(string $audience): Collection
    {
        if ($audience === 'guests') {
            return collect();
        }

        $userQuery = User::query()->select('id', 'notification_preferences', 'type');

        if ($audience === 'buyers') {
            $userQuery->where('type', 'buyer');
        } elseif ($audience === 'sellers') {
            $userQuery->where('type', 'seller');
        }

        return $userQuery
            ->get()
            ->filter(fn (User $user) => $this->announcementPushEnabled($user))
            ->pluck('id');
    }

    /** @return Collection<int, PushToken> */
    private function resolveTokens(Collection $allowedUserIds, bool $includeGuests): Collection
    {
        if ($allowedUserIds->isEmpty() && !$includeGuests) {
            return collect();
        }

        return PushToken::query()
            ->where(function ($query) use ($allowedUserIds, $includeGuests) {
                if ($allowedUserIds->isNotEmpty()) {
                    $query->whereIn('user_id', $allowedUserIds);
                }
                if ($includeGuests) {
                    $allowedUserIds->isNotEmpty()
                        ? $query->orWhere(fn ($guestQuery) => $guestQuery
                            ->whereNull('user_id')
                            ->whereNotNull('installation_id'))
                        : $query->whereNull('user_id')->whereNotNull('installation_id');
                }
            })
            ->where('provider', 'expo')
            ->where('token', 'like', 'ExponentPushToken[%')
            ->get();
    }

    private function announcementPushEnabled(User $user): bool
    {
        $prefs = $user->notification_preferences ?? [];
        if (is_string($prefs)) {
            $prefs = json_decode($prefs, true) ?: [];
        }

        return (bool) (
            (is_array($prefs) ? ($prefs['announcement_notifications'] ?? $prefs['marketing_notifications'] ?? true) : true)
        );
    }

    private function resolveDeepLink(Announcement $announcement): string
    {
        return '/notices?id='.$announcement->id;
    }
}
