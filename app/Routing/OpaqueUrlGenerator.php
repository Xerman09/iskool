<?php

namespace App\Routing;

use App\Support\PublicId;
use Illuminate\Routing\UrlGenerator;

/**
 * Writes tokens instead of primary keys into the links of marked routes.
 *
 * The 2,235 route() calls in the views are why this sits here rather than in
 * the views: a Blade that writes route('parent_fees', $student->id) keeps
 * writing exactly that, and the token appears because the route said it should.
 *
 * A route opts in by carrying the opaque.id middleware, which is also what
 * decodes the token on the way back. Reading the marker from the route means
 * the two directions cannot drift apart, and a route that has not opted in
 * takes the identical path through Laravel's own generator as before.
 *
 * Only parameters the marker names are touched. That matters on routes like
 * my-attendance/print/{id}/{month}/{year}, where encoding every number would
 * turn a December into gibberish.
 */
class OpaqueUrlGenerator extends UrlGenerator
{
    /** Parameter names to encode, per route name; false when the route opted out. */
    private array $marked = [];

    public function route($name, $parameters = [], $absolute = true)
    {
        $route = is_string($name) ? $this->routes->getByName($name) : null;

        if ($route !== null && ($names = $this->markedParameters($name, $route)) !== false) {
            $parameters = $this->encode($parameters, $names, $route->parameterNames());
        }

        return parent::route($name, $parameters, $absolute);
    }

    /**
     * Which of this route's parameters are tokens, read from its middleware.
     *
     * Returns false for a route that never opted in - the common case, and the
     * reason the answer is remembered per route name rather than recomputed for
     * every link on a page that prints hundreds.
     */
    private function markedParameters(string $name, $route)
    {
        if (array_key_exists($name, $this->marked)) {
            return $this->marked[$name];
        }

        $found = false;

        foreach ($route->gatherMiddleware() as $middleware) {
            if (!is_string($middleware) || strpos($middleware, 'opaque.id') !== 0) {
                continue;
            }

            $argument = substr($middleware, strlen('opaque.id'));
            $found    = $argument === ''
                ? ['id']
                : array_map('trim', explode(',', ltrim($argument, ':')));

            break;
        }

        return $this->marked[$name] = $found;
    }

    /**
     * Replaces the named parameters with tokens, leaving everything else alone.
     *
     * Models are passed through untouched so Laravel's own getRouteKey() still
     * decides their segment, and anything that is not a plain integer - a slug,
     * a date, a null - is left as it came.
     */
    private function encode($parameters, array $names, array $order)
    {
        if (!is_array($parameters)) {
            $parameters = [($order[0] ?? 0) => $parameters];
        }

        $position = 0;
        $encoded  = [];

        foreach ($parameters as $key => $value) {
            $parameter = is_int($key) ? ($order[$position++] ?? null) : $key;

            $encoded[$key] = ($parameter !== null
                              && in_array($parameter, $names, true)
                              && PublicId::looksLikeKey($value))
                ? PublicId::encode($value)
                : $value;
        }

        return $encoded;
    }
}
