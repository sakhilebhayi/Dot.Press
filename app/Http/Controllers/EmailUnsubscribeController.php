<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * R3-11: the target of the List-Unsubscribe header on optional mail (mentions, reviews, shares; never account or
 * security mail). The URL is signed for one person and one category, so it needs no sign-in:
 *   POST (RFC 8058 one-click, sent by the mail provider): switches that category off and says so.
 *   GET (a person following the link): changes nothing and goes to the profile's email preferences, where every
 *   optional category can be switched on or off (sign-in required there).
 */
class EmailUnsubscribeController extends Controller
{
    public function show(): RedirectResponse
    {
        return redirect()->to(route('profile.show').'#email-preferences');
    }

    public function oneClick(string $user, string $category): Response
    {
        $column = User::EMAIL_CATEGORIES[$category] ?? null;
        $person = User::query()->find((int) $user);
        abort_if($column === null || ! $person instanceof User, 404);

        $person->forceFill([$column => false])->save();

        return response('You will no longer get these emails. You can switch them back on in your Dot.Press profile.', 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
