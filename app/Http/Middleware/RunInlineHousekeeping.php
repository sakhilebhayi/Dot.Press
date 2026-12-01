<?php

namespace App\Http\Middleware;

use App\Services\Press\Housekeeping\InlineHousekeeping;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Runs InlineHousekeeping after the response of a signed-in web or API request has been sent (terminate runs after
 * fastcgi/litespeed_finish_request), so nobody waits for it. Signed-out traffic (share links, the landing page,
 * probes) never triggers it.
 */
class RunInlineHousekeeping
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        try {
            if (! InlineHousekeeping::enabled() || $request->user() === null) {
                return;
            }
            app(InlineHousekeeping::class)->runIfDue();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
