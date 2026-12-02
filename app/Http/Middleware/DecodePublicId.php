<?php

namespace App\Http\Middleware;

use App\Support\PublicId;
use Closure;
use Illuminate\Http\Request;

/**
 * Reads a token in the URL back into the primary key the controller expects.
 *
 * This runs before anything that uses the id, so the 459 lookups shaped like
 * SmStudent::find($id) keep working untouched: by the time a controller is
 * called, its $id argument is an integer again.
 *
 * The same alias marks a route for OpaqueUrlGenerator, which is what puts the
 * token into the link in the first place. One declaration on the route, both
 * directions - a route cannot end up encoding without decoding, or the reverse.
 *
 * Usage:  ->middleware('opaque.id')                 // the {id} parameter
 *         ->middleware('opaque.id:student_id,id')   // several, by name
 */
class DecodePublicId
{
    public function handle(Request $request, Closure $next, string ...$parameters)
    {
        $route = $request->route();
        $names = $parameters ?: ['id'];

        foreach ($names as $name) {
            $value = $route->parameter($name);

            if ($value === null || $value === '') {
                continue;
            }

            /* A bare key arrives either from a link printed before this route was
               converted, or from somebody typing a number. Honoured while the
               config says so - and harmless either way, because whether this
               caller may open the record is a question already answered. */
            if (PublicId::looksLikeKey($value)) {
                if (config('public_id.accept_plain_keys')) {
                    continue;
                }

                abort(404);
            }

            $id = PublicId::decode((string) $value);

            abort_if($id === null, 404);

            $route->setParameter($name, $id);
        }

        return $next($request);
    }
}
