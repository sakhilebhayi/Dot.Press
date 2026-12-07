<?php

namespace App\Http\Middleware;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Models\User;
use Closure;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Support\Connect;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * R-81: while a person works here, their companies and roles follow InfoDot within about a minute, instead of only
 * at sign-in.
 *
 * Does nothing unless DOTCONNECT_ENABLED is on, the request has the browser session, carries no bearer token, someone
 * is signed in with that session and their account is linked to InfoDot. It sits in the web group and in the api group
 * (bootstrap/app.php), in both ahead of EnsureCompanyEntitled: the pages are Inertia visits in the web group, and the
 * library and the editor do their work through /api/* with the session cookie, so one group alone would miss half of
 * what a person does. In the web group it is also ahead of HandleInertiaRequests, so the page's shared props are read
 * after the answer was applied.
 *
 * The editor's machine paths are passed straight through before anyone is looked up (MACHINE_PATHS): they must never
 * wait on InfoDot or read or write anything for this. So are the public pages a link opens (a shared presentation, a
 * live session, the remote control), where the token in the address is the permission and a company plays no part.
 * Nothing is missed by that: a lost membership is applied by InfoDot's event and by the person's next ordinary request
 * (opening a page, the library, comments, an upload), and DeckAccess and the deck scopes answer every one of those
 * paths from team_user on each request, so an open editor stops saving as soon as the membership row is gone.
 *
 * When InfoDot cannot be reached the request carries on with what is already known here: Dot.Press is not one of the
 * platforms that close when the answer is unknown (R-81 decision 4 names Finance, HR and Files). The failure is
 * logged once and InfoDot is not asked again for that person for a minute, so an outage costs one slow request a
 * minute and not every one. A person InfoDot has suspended is signed out.
 */
class FollowBusinessContext
{
    /**
     * Paths that never follow.
     *
     * Called constantly by an open editor or the header, or many at a time by a page loading its pictures:
     * - api/decks/{deck}/ops: the editor's autosave, a batch of operations after every change;
     * - api/decks/{deck}/changes: the editor's poll for what others changed;
     * - api/decks/{deck}/presence: the editor's heartbeat, every three seconds;
     * - api/notifications/count: the bell's poll (the person's own rows, no company in it);
     * - api/assets/{asset}/file and /download: signed picture and media URLs, one request per picture on screen;
     * - api/exports/{export}: the poll while an export renders (and its download);
     * - api/present-sessions/{token}: the presenter's console pushing each slide change to the audience.
     *
     * Opened by a link, signed in or not, with the token as the permission:
     * - s/{token} and below (shared presentations), live/{token} and remote/{token} (a live session).
     */
    public const MACHINE_PATHS = [
        'api/decks/*/ops',
        'api/decks/*/changes',
        'api/decks/*/presence',
        'api/notifications/count',
        'api/assets/*/file',
        'api/assets/*/download',
        'api/exports/*',
        'api/present-sessions/*',
        's/*',
        'live/*',
        'remote/*',
    ];

    /** How long InfoDot is left alone for a person after it could not be reached. */
    public const UNREACHABLE_SECONDS = 60;

    public function __construct(private FollowInfoDotContext $follow) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! Connect::enabled() || ! $request->hasSession() || filled($request->bearerToken()) || $request->is(...self::MACHINE_PATHS)) {
            return $next($request);
        }

        // The browser session's person, as EnsureCompanyEntitled reads them: the route's own sign-in check runs later.
        $user = Auth::guard('web')->user();

        if (! $user instanceof User || blank($user->infodot_user_uuid)) {
            return $next($request);
        }

        $unreachable = self::unreachableKey($user);

        if (Cache::has($unreachable)) {
            return $next($request);
        }

        try {
            $outcome = ($this->follow)($user);
        } catch (ConnectUnavailable $e) {
            Cache::put($unreachable, true, self::UNREACHABLE_SECONDS);
            Log::warning('Dot Connect: the business context could not be read; carrying on with what is known here.', ['reason' => $e->reason]);

            return $next($request);
        }

        if ($outcome === FollowInfoDotContext::ENDED) {
            return $this->signOut($request);
        }

        if ($outcome === FollowInfoDotContext::APPLIED) {
            // The person may have just lost the company they were working in. The removal has cleared it as their
            // current team, and Jetstream opens their own workspace the next time the current team is read.
            $user->unsetRelation('currentTeam');
        }

        return $next($request);
    }

    /** Where "InfoDot could not be reached just now" is kept for a person. */
    public static function unreachableKey(User $user): string
    {
        return 'dotconnect:unreachable:'.$user->getKey();
    }

    private function signOut(Request $request): Response
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // An Inertia visit would follow a redirect inside the page: make the browser load the sign-in page itself.
        if ($request->headers->has('X-Inertia')) {
            return Inertia::location(route('login'));
        }

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return redirect()->route('login');
    }
}
