<?php

namespace App\Actions\Fortify;

use App\Models\User;
use App\Support\CentralSignIn;
use Closure;
use Illuminate\Support\Facades\Validator;
use Laravel\Fortify\Contracts\UpdatesUserProfileInformation;

/**
 * The profile form: name, photo and, only where this app owns it, the email address.
 *
 * EA-1 S-01: sharing, team invitations and the central sign-in all find people by email address, so it is an identity
 * attribute. An account linked to InfoDot, or any account while the central sign-in is on, cannot change it here: a
 * different address is refused on the email field, and InfoDot's verified address arrives at the next sign-in instead.
 * Where the address is still local (no InfoDot link, central sign-in off), a new address is stored lower-cased, must
 * not belong to another account in any letter case, and is no longer counted as verified.
 */
class UpdateUserProfileInformation implements UpdatesUserProfileInformation
{
    /**
     * Validate and update the given user's profile information.
     *
     * @param  array<string, mixed>  $input
     */
    public function update(User $user, array $input): void
    {
        $managed = CentralSignIn::managesEmail($user);
        $current = mb_strtolower(trim((string) $user->email));

        if (is_string($input['email'] ?? null)) {
            $input['email'] = mb_strtolower(trim($input['email']));
        }

        Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'email' => $managed
                ? ['nullable', 'string', function (string $attribute, mixed $value, Closure $fail) use ($current) {
                    if ($value !== null && $value !== $current) {
                        $fail('Your email address is managed by InfoDot. Change it there and it will follow here when you next sign in.');
                    }
                }]
                : ['required', 'email', 'max:255', function (string $attribute, mixed $value, Closure $fail) use ($user) {
                    if (User::query()->whereRaw('lower(email) = ?', [$value])->whereKeyNot($user->getKey())->exists()) {
                        $fail('The email has already been taken.');
                    }
                }],
            'photo' => ['nullable', 'mimes:jpg,jpeg,png', 'max:1024'],
        ])->validateWithBag('updateProfileInformation');

        if (isset($input['photo'])) {
            $user->updateProfilePhoto($input['photo']);
        }

        $changes = ['name' => $input['name']];

        if (! $managed && $input['email'] !== $current) {
            $changes['email'] = $input['email'];
            $changes['email_verified_at'] = null;
        }

        $user->forceFill($changes)->save();
    }
}
