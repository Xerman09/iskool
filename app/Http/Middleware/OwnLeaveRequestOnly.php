<?php

namespace App\Http\Middleware;

use App\SmLeaveRequest;
use App\SmStudent;
use Closure;
use Illuminate\Http\Request;

/**
 * Refuses a request whose leave application was not written by, or for, the caller.
 *
 * The parent and student panels addressed leave applications by primary key and
 * then loaded them with a bare SmLeaveRequest::find($id). Nothing asked whose
 * application it was, so changing the number in /parent-view-leave-details-apply/9
 * read somebody else's reason for being absent - and /parent-leave-delete/9 went
 * further than reading: it deleted the row and unlinked the attached file. A
 * parent could destroy another family's record, or a member of staff's.
 *
 * Ownership is held in staff_id, which despite its name is the user id of whoever
 * the leave belongs to - a student's own user id for a student's absence. So the
 * rule reads: the application's staff_id must be the caller, or one of the
 * caller's children.
 *
 * The id is taken from the route, and failing that from the request body, because
 * SmParentPanelController::update() reads $request->id rather than its route
 * parameter. Both doors, one rule.
 *
 * As with StudentAccessOnly, a refusal is 404 rather than 403, and staff fall
 * through to userRolePermission.
 *
 * Usage:  ->middleware('own.leave')
 */
class OwnLeaveRequestOnly
{
    private const STUDENT = 2;
    private const PARENT  = 3;

    public function handle(Request $request, Closure $next, string $parameter = 'id')
    {
        $leaveId = $request->route($parameter) ?? $request->input($parameter);
        $user    = $request->user();

        if ($leaveId === null || $leaveId === '' || $user === null) {
            return $next($request);
        }

        $role = (int) $user->role_id;

        if ($role !== self::STUDENT && $role !== self::PARENT) {
            return $next($request);
        }

        $owner = SmLeaveRequest::where('id', $leaveId)->value('staff_id');

        abort_if($owner === null, 404);
        abort_unless(in_array((int) $owner, $this->userIdsTheCallerSpeaksFor($user), true), 404);

        return $next($request);
    }

    /**
     * The user ids whose leave this caller may open: their own if they are the
     * student, and their children's if they are the parent.
     */
    private function userIdsTheCallerSpeaksFor($user): array
    {
        if ((int) $user->role_id === self::STUDENT) {
            return [(int) $user->id];
        }

        $parentId = optional($user->parent)->id;

        if (!$parentId) {
            return [];
        }

        return SmStudent::where('parent_id', $parentId)
            ->whereNotNull('user_id')
            ->pluck('user_id')
            ->map(fn($id) => (int) $id)
            ->all();
    }
}
