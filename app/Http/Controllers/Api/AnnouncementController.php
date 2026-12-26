<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\BlogPost;
use App\Services\AnnouncementPushService;
use App\Services\ImageOptimizationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

class AnnouncementController extends Controller
{
    public function __construct(private readonly AnnouncementPushService $announcementPush) {}

    /** GET /announcements — public, returns active announcements for current visitor */
    public function index(Request $request)
    {
        $userType = null;
        if ($request->bearerToken() || $request->user()) {
            try {
                $user = Auth::guard('sanctum')->user() ?? $request->user();
                $userType = $user?->type;
            } catch (\Throwable) {}
        }

        $announcements = Announcement::active()
            ->forAudience($userType)
            ->orderBy('sort_order')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn ($a) => $this->format($a));

        return response()->json([
            'success' => true,
            'data'    => $announcements,
        ]);
    }

    /** GET /admin/announcements — full list for admin management */
    public function adminIndex()
    {
        $announcements = Announcement::orderBy('sort_order')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn ($a) => $this->format($a));

        return response()->json(['success' => true, 'data' => $announcements]);
    }

    /** POST /admin/announcements */
    public function store(Request $request)
    {
        $v = Validator::make($request->all(), [
            'title'           => 'required|string|max:255',
            'content'         => 'nullable|string|max:2000',
            'type'            => 'required|in:announcement,promotion,newsletter,advertisement,sponsorship',
            'display_style'   => 'nullable|in:popup_card,popup_banner,page_banner,notification',
            'banner_link_url' => $this->announcementLinkRules(),
            'banner_aspect_ratio' => 'nullable|in:16:9,4:3,3:1,1:1',
            'image'           => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:4096',
            'cta_label'       => 'nullable|string|max:80',
            'cta_url'         => $this->announcementLinkRules(),
            'cta_style'       => 'nullable|in:primary,outline',
            'badge_label'     => 'nullable|string|max:40',
            'badge_color'     => 'nullable|in:green,red,blue,yellow,purple,orange',
            'target_audience' => 'nullable|in:all,guests,buyers,sellers',
            'is_active'       => 'boolean',
            'show_once'       => 'boolean',
            'delay_seconds'   => 'nullable|integer|min:0|max:30',
            'starts_at'       => 'nullable|date',
            'ends_at'         => 'nullable|date|after_or_equal:starts_at',
            'sort_order'      => 'nullable|integer|min:0',
            'send_push'       => 'sometimes|boolean',
        ]);

        if ($v->fails()) {
            return response()->json(['success' => false, 'errors' => $v->errors()], 422);
        }

        $data = $v->validated();
        $sendPush = (bool) ($data['send_push'] ?? false)
            || ($data['display_style'] ?? null) === 'notification';
        unset($data['send_push']);

        if ($request->hasFile('image')) {
            $result = app(ImageOptimizationService::class)->store(
                $request->file('image'),
                'announcements',
                'banner'
            );
            $data['image'] = $result['path'];
        }

        $announcement = Announcement::create($data);

        $pushResult = null;
        if ($sendPush && $announcement->is_active) {
            $pushResult = $this->announcementPush->broadcast($announcement);
        }

        return response()->json([
            'success' => true,
            'data'    => $this->format($announcement),
            'message' => 'Announcement created.',
            'push'    => $pushResult,
        ], 201);
    }

    /** PUT /admin/announcements/{id} */
    public function update(Request $request, int $id)
    {
        $announcement = Announcement::findOrFail($id);

        $v = Validator::make($request->all(), [
            'title'           => 'sometimes|required|string|max:255',
            'content'         => 'nullable|string|max:2000',
            'type'            => 'sometimes|in:announcement,promotion,newsletter,advertisement,sponsorship',
            'display_style'   => 'nullable|in:popup_card,popup_banner,page_banner,notification',
            'banner_link_url' => $this->announcementLinkRules(),
            'banner_aspect_ratio' => 'nullable|in:16:9,4:3,3:1,1:1',
            'image'           => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:4096',
            'cta_label'       => 'nullable|string|max:80',
            'cta_url'         => $this->announcementLinkRules(),
            'cta_style'       => 'nullable|in:primary,outline',
            'badge_label'     => 'nullable|string|max:40',
            'badge_color'     => 'nullable|in:green,red,blue,yellow,purple,orange',
            'target_audience' => 'nullable|in:all,guests,buyers,sellers',
            'is_active'       => 'boolean',
            'show_once'       => 'boolean',
            'delay_seconds'   => 'nullable|integer|min:0|max:30',
            'starts_at'       => 'nullable|date',
            'ends_at'         => 'nullable|date|after_or_equal:starts_at',
            'sort_order'      => 'nullable|integer|min:0',
            'send_push'       => 'sometimes|boolean',
        ]);

        if ($v->fails()) {
            return response()->json(['success' => false, 'errors' => $v->errors()], 422);
        }

        $data = $v->validated();
        $sendPush = (bool) ($data['send_push'] ?? false)
            || (($data['display_style'] ?? null) === 'notification'
                && $announcement->display_style !== 'notification');
        unset($data['send_push']);

        if ($request->hasFile('image')) {
            if ($announcement->image) Storage::disk('public')->delete($announcement->image);
            $result = app(ImageOptimizationService::class)->store(
                $request->file('image'),
                'announcements',
                'banner'
            );
            $data['image'] = $result['path'];
        } elseif ($request->input('remove_image') == '1' && $announcement->image) {
            Storage::disk('public')->delete($announcement->image);
            $data['image'] = null;
        }

        $announcement->update($data);

        $pushResult = null;
        if ($sendPush && $announcement->is_active) {
            $pushResult = $this->announcementPush->broadcast($announcement->fresh());
        }

        return response()->json([
            'success' => true,
            'data'    => $this->format($announcement->fresh()),
            'message' => 'Announcement updated.',
            'push'    => $pushResult,
        ]);
    }

    /** DELETE /admin/announcements/{id} */
    public function destroy(int $id)
    {
        $announcement = Announcement::findOrFail($id);
        if ($announcement->image) Storage::disk('public')->delete($announcement->image);
        $announcement->delete();

        return response()->json(['success' => true, 'message' => 'Deleted.']);
    }

    /** PATCH /admin/announcements/{id}/toggle */
    public function toggle(Request $request, int $id)
    {
        $announcement = Announcement::findOrFail($id);
        $wasActive = (bool) $announcement->is_active;
        $announcement->update(['is_active' => !$announcement->is_active]);

        $pushResult = null;
        if (!$wasActive && $announcement->is_active && $request->boolean('send_push')) {
            $pushResult = $this->announcementPush->broadcast($announcement->fresh());
        }

        return response()->json([
            'success'   => true,
            'is_active' => $announcement->is_active,
            'push'      => $pushResult,
        ]);
    }

    private function announcementLinkRules(): array
    {
        return [
            'nullable',
            'string',
            'max:500',
            function (string $attribute, mixed $value, \Closure $fail) {
                $value = trim((string) $value);
                if ($value === '') {
                    return;
                }

                if (str_starts_with($value, '/')) {
                    // The published blog route is /blogs/{slug}; keep /blog/{slug}
                    // accepted for links created before the route was renamed.
                    if (preg_match('#^/blogs?/([^/?#]+)#', $value, $matches)) {
                        $slug = urldecode($matches[1]);
                        $exists = BlogPost::query()->visible()->where('slug', $slug)->exists();
                        if (! $exists) {
                            $fail('That blog post is not published. Use a live /blogs/{slug} path or another in-app link.');
                        }
                    }

                    return;
                }

                if (! filter_var($value, FILTER_VALIDATE_URL)) {
                    $fail('Use an in-app path like /blogs/my-post or a full http(s) URL.');
                }
            },
        ];
    }

    private function format(Announcement $a): array
    {
        return [
            'id'              => $a->id,
            'title'           => $a->title,
            'content'         => $a->content,
            'type'            => $a->type,
            'image'           => $a->image ? asset('storage/' . $a->image) : null,
            'cta_label'       => $a->cta_label,
            'cta_url'         => $a->cta_url,
            'cta_style'       => $a->cta_style,
            'badge_label'     => $a->badge_label,
            'badge_color'     => $a->badge_color,
            'target_audience'     => $a->target_audience,
            'display_style'       => $a->display_style ?? 'popup_card',
            'banner_link_url'     => $a->banner_link_url,
            'banner_aspect_ratio' => $a->banner_aspect_ratio ?? '16:9',
            'is_active'           => $a->is_active,
            'show_once'           => $a->show_once,
            'delay_seconds'       => $a->delay_seconds,
            'starts_at'           => $a->starts_at?->toIso8601String(),
            'ends_at'             => $a->ends_at?->toIso8601String(),
            'sort_order'          => $a->sort_order,
            'created_at'          => $a->created_at->toIso8601String(),
        ];
    }
}
