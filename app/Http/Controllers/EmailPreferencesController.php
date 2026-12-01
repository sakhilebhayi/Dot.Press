<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * EA-4 E-03: the signed-in person's optional email categories, from the profile page. Only the three optional kinds
 * exist here; sign-in codes, password resets and team invitations always go out.
 */
class EmailPreferencesController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $rules = [];
        foreach (array_keys(User::EMAIL_CATEGORIES) as $category) {
            $rules[$category] = ['required', 'boolean'];
        }
        $data = $request->validateWithBag('emailPreferences', $rules);

        $values = [];
        foreach (User::EMAIL_CATEGORIES as $category => $column) {
            $values[$column] = (bool) $data[$category];
        }
        $request->user()->forceFill($values)->save();

        return back(303)->with('status', 'email-preferences-updated');
    }
}
