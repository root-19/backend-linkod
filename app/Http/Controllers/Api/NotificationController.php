<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class NotificationController extends Controller
{
    /**
     * Upper bound for post_time (epoch millis). The column is a MySQL TIMESTAMP,
     * which cannot store values past 2038-01-19 03:14:07 UTC.
     */
    private const MAX_POST_TIME_MS = 2147483647000;

    /**
     * Validation rules for a single notification payload.
     */
    private static function itemRules(string $prefix = ''): array
    {
        return [
            $prefix.'package_name' => 'required|string|max:255',
            $prefix.'app_name' => 'required|string|max:255',
            $prefix.'title' => 'nullable|string|max:65535',
            $prefix.'text' => 'nullable|string|max:65535',
            $prefix.'post_time' => 'required|integer|min:0|max:'.self::MAX_POST_TIME_MS,
        ];
    }

    /**
     * Find-or-create a notification for the user (idempotent on
     * user_id + package_name + post_time + title).
     */
    private function saveForUser(User $user, array $item): Notification
    {
        $postTime = Carbon::createFromTimestampMs((int) $item['post_time'])->format('Y-m-d H:i:s');

        return $user->appNotifications()->firstOrCreate(
            [
                'package_name' => $item['package_name'],
                'post_time' => $postTime,
                'title' => $item['title'] ?? null,
            ],
            [
                'app_name' => $item['app_name'],
                'text' => $item['text'] ?? null,
            ]
        );
    }

    /**
     * Store a new notification from the React Native app.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate(self::itemRules());

        $notification = $this->saveForUser($request->user(), $validated);
        $created = $notification->wasRecentlyCreated;

        return response()->json([
            'success' => true,
            'message' => $created ? 'Notification saved' : 'Notification already saved',
            'data' => $notification,
        ], $created ? 201 : 200);
    }

    /**
     * Store up to 100 notifications at once (offline history sync).
     */
    public function batch(Request $request): JsonResponse
    {
        $validated = $request->validate(array_merge(
            ['notifications' => 'required|array|min:1|max:100'],
            self::itemRules('notifications.*.')
        ));

        $user = $request->user();

        [$saved, $duplicates] = DB::transaction(function () use ($user, $validated) {
            $saved = 0;
            $duplicates = 0;
            foreach ($validated['notifications'] as $item) {
                $this->saveForUser($user, $item)->wasRecentlyCreated ? $saved++ : $duplicates++;
            }

            return [$saved, $duplicates];
        });

        return response()->json([
            'success' => true,
            'message' => 'Notifications synced',
            'saved' => $saved,
            'duplicates' => $duplicates,
        ]);
    }

    /**
     * Get notifications for the authenticated user (paginated).
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => 'nullable|integer|min:1|max:100',
            'package_name' => 'nullable|string|max:255',
            'page' => 'nullable|integer|min:1',
        ]);

        $query = $request->user()->appNotifications();

        if (! empty($validated['package_name'])) {
            $query->where('package_name', $validated['package_name']);
        }

        $notifications = $query
            ->orderByDesc('post_time')
            ->orderByDesc('id')
            ->paginate((int) ($validated['per_page'] ?? 100));

        return response()->json([
            'success' => true,
            'data' => $notifications->items(),
            'current_page' => $notifications->currentPage(),
            'last_page' => $notifications->lastPage(),
            'per_page' => $notifications->perPage(),
            'total' => $notifications->total(),
        ]);
    }
}
