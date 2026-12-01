<?php

namespace Tests\Feature\Press\Security;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** EA-1 S-10: every API route carries a rate limit, so no endpoint can be called without bound. */
class ApiRoutesThrottledTest extends TestCase
{
    public function test_every_api_route_has_a_throttle(): void
    {
        $missing = [];
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/')) {
                continue;
            }
            $throttled = collect($route->gatherMiddleware())->contains(fn ($m) => is_string($m) && (str_starts_with($m, 'throttle:') || str_contains($m, 'ThrottleRequests')));
            if (! $throttled) {
                $missing[] = implode('|', $route->methods()).' '.$route->uri();
            }
        }

        $this->assertSame([], $missing, 'API routes without a rate limit');
    }
}
