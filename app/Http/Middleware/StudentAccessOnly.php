<?php

namespace App\Http\Middleware;

use App\SmStudent;
use Closure;
use Illuminate\Http\Request;

/**
 * Refuses a request whose student id does not belong to the person making it.
 *
 * The parent and student panels pass a student id in the URL - /parent-fees/5,
 * /child-homework/5 - and most of their handlers then looked that id up with
 * nothing but SmStudent::where('id', $id). The only filter was SchoolScope,
 * which narrows to the caller's own school; every family in that school is on
 * the same side of it. So a parent who changed the number in the address bar
 * read another family's fees, discounts, payments, attendance and homework.
 *
 * myChildren() and four of its neighbours did carry the right test -
 * ->where('parent_id', $parent_info->id) - which is why this is a middleware
 * and not twelve more copies of that line. One rule, named on the route, and
 * the next route added to these panels inherits it by saying so.
 *
 * The rule is the same sentence for both panels: the id must name a student
 * this caller is entitled to see. A student may see only themselves; a parent
 * only their own children. Staff fall through untouched, because what staff
 * may open is already decided by userRolePermission and their role's menu -
 * that is a different question, answered elsewhere.
 *
 * A refusal is 404, not 403. A 403 would confirm that the id exists and simply
 * belongs to somebody else, which is half of what an attacker came for.
 *
 * Usage:  ->middleware('own.student')              // the {id} parameter
 *         ->middleware('own.student:student_id')   // a differently named one
 */
class StudentAccessOnly
{
    /** Roles whose access is bounded by family, not by permission. */
    private const STUDENT = 2;
    private const PARENT  = 3;

    public function handle(Request $request, Closure $next, string $parameter = 'id')
    {
        $studentId = $request->route($parameter);
        $user      = $request->user();

        /* No id to check, or nobody to check it against: not this middleware's
           question. Authentication is the auth middleware's job, and a route
           reached without the parameter has nothing to leak. */
        if ($studentId === null || $studentId === '' || $user === null) {
            return $next($request);
        }

        switch ((int) $user->role_id) {
            case self::STUDENT:
                $permitted = SmStudent::where('id', $studentId)
                    ->where('user_id', $user->id)
                    ->exists();
                break;

            case self::PARENT:
                $parentId = optional($user->parent)->id;

                $permitted = $parentId
                    ? SmStudent::where('id', $studentId)
                        ->where('parent_id', $parentId)
                        ->exists()
                    : false;
                break;

            default:
                return $next($request);
        }

        abort_unless($permitted, 404);

        return $next($request);
    }
}
