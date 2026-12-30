<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Models\Notice;
use App\Models\User;
use App\Services\PlanService;
use Illuminate\Http\Request;

class NoticeController extends Controller
{
    public function fetch(Request $request)
    {
        $current = max(1, (int) $request->input('current', 1));
        $requestedPageSize = $request->input('page_size', $request->input('pageSize', 20));
        $pageSize = max(1, min(50, (int) $requestedPageSize));

        $authUser = $request->user();
        $user = $authUser instanceof User
            ? $authUser
            : ($authUser && isset($authUser->id) ? User::find($authUser->id) : null);
        $userIsTW = PlanService::isTWUser($user);
        $hostIsTW = PlanService::isTWRequest($request);

        $ordered = Notice::orderBy('sort', 'ASC')
            ->orderBy('id', 'DESC')
            ->where('show', true)
            ->get()
            ->filter(static fn (Notice $notice): bool => $notice->isVisibleForContext($userIsTW, $hostIsTW))
            ->values();

        $pinned = $ordered->filter(static fn (Notice $notice): bool => $notice->isPinned())->values();
        $regular = $ordered->reject(static fn (Notice $notice): bool => $notice->isPinned())->values();
        $sorted = $pinned->concat($regular)->values();

        $total = $sorted->count();
        $res = $sorted
            ->forPage($current, $pageSize)
            ->values()
            ->map(static function (Notice $notice): array {
                $item = $notice->toArray();
                $item['tags'] = $notice->getDisplayTags();
                $item['is_pinned'] = $notice->isPinned();
                $item['is_popup'] = $notice->isPopup();
                return $item;
            })
            ->all();

        return response([
            'data' => $res,
            'total' => $total
        ]);
    }
}
