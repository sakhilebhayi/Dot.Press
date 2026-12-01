<?php

namespace App\Support;

use App\Models\User;

/**
 * Where the "Sign in" and "Create account" entry points of the signed-out pages go. With DOTSSO_ENABLED they go straight
 * to the central sign-in (no hop through the local pages); otherwise they behave exactly as before. The interception in
 * the shared package would catch /login and /register anyway, so this only saves the extra redirect.
 */
class CentralSignIn
{
    public static function active(): bool
    {
        return (bool) config('dotsso.enabled') && ! (bool) config('dotsso.allow_local_login');
    }

    public static function login(): string
    {
        return self::active() ? route('dotsso.login') : route('login');
    }

    /**
     * Whether InfoDot owns this person's email address, so it cannot be changed here (EA-1 S-01): the account is linked
     * to InfoDot, or the central sign-in is switched on at all (it matches people by that address). The address then
     * only changes in InfoDot and reaches this app at the next sign-in (PressProvisioner::afterSignIn).
     */
    public static function managesEmail(User $user): bool
    {
        return filled($user->infodot_user_uuid) || (bool) config('dotsso.enabled');
    }

    /** @param  string  $fallback  where "Create account" goes when the central sign-in is off */
    public static function register(string $fallback): string
    {
        return self::active() ? route('dotsso.login', ['screen' => 'register']) : $fallback;
    }
}
