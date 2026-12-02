<?php
namespace App\Scopes;

use Illuminate\Support\Facades\Auth;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Session;

class SchoolScope implements Scope
{
    public function apply(Builder $builder, Model $model)
    {
        $table = $model->getTable();

        if (!Auth::check()) {
            return;
        }

        /* A school_id arriving with the request used to be obeyed on sight. It can
           come from a query string, a form field or a route segment - request()
           reads all three - so any signed-in user could append ?school_id=2 and
           point every scoped query in the application at another school's data.
           The 224 saas routes shaped like school/{school_id}/... are why it is read
           at all, and they are not the problem: a legitimate caller on one of them
           names the school they already belong to.

           So the value is still read, but it now has to be the caller's own school,
           or the caller has to be the one kind of account that is allowed to stand
           outside a single school. Anything else falls through to the rules below
           and is scoped to where the account actually lives, rather than refused -
           a wrong school_id is then simply ignored, not a crash. */
        $requested = request('school_id');

        if ($requested && $this->maySelectSchool($requested)) {
            $builder->where($table . '.school_id', $requested);

            return;
        }

        if ($this->isCrossSchoolAdministrator()) {
            return;
        }

        $builder->where(
            $table . '.school_id',
            app()->bound('school') ? app('school')->id : Auth::user()->school_id
        );
    }

    /**
     * Whether this caller may be served the school they asked for.
     */
    private function maySelectSchool($requested): bool
    {
        return (int) $requested === (int) Auth::user()->school_id
            || $this->isCrossSchoolAdministrator();
    }

    /**
     * The one account that legitimately sees past a single school: the platform
     * owner in a Saas deployment, while they are not standing inside a school.
     *
     * This is the same test the scope already made further down; it is named here
     * because two decisions now depend on it.
     */
    private function isCrossSchoolAdministrator(): bool
    {
        return moduleStatusCheck('Saas') == true
            && Auth::user()->is_administrator == 'yes'
            && Session::get('isSchoolAdmin') == false
            && Auth::user()->role_id == 1;
    }
}
