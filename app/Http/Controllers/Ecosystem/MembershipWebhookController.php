<?php

namespace App\Http\Controllers\Ecosystem;

use App\Actions\Ecosystem\ApplyInfoDotMembershipChange;
use App\Http\Controllers\Controller;
use App\Support\InfoDotSignature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * InfoDot tells Press, signed, that a company's membership changed (POST /api/ecosystem/membership), so a person removed
 * or downgraded in InfoDot loses access here at once, whichever way they signed in (EA-1 S-02: the OIDC sign-in carries
 * no company list, so it never revoked anything). Every refusal looks the same: no secret configured, a bad signature
 * or a stale timestamp all answer 401 `invalid_request`, so a caller learns nothing.
 */
class MembershipWebhookController extends Controller
{
    public function __invoke(Request $request, ApplyInfoDotMembershipChange $apply): JsonResponse
    {
        if (! InfoDotSignature::valid($request)) {
            Log::warning('security.membership_webhook_refused', ['reason' => 'not configured, or bad or stale signature']);

            return response()->json(['error' => 'invalid_request'], 401);
        }

        // A signed request is good for five minutes, so a captured one could be replayed inside that window (an old role
        // change landing after a newer one). The signature is remembered a little longer than the window: a second
        // delivery of the same request is acknowledged and not applied again.
        if (! Cache::add('infodot-membership:'.hash('sha256', (string) $request->header('X-InfoDot-Signature')), 1, 900)) {
            return response()->json(['ok' => true], 202);
        }

        $change = Validator::make((array) json_decode($request->getContent(), true), [
            'event' => ['required', 'string', 'in:member.removed,member.role_changed,team.deleted'],
            'team_uuid' => ['required', 'uuid'],
            'email' => ['nullable', 'email', 'max:255'],
            'user_uuid' => ['nullable', 'string', 'max:64'],
            'role' => ['nullable', 'string', 'max:40'],
        ]);

        if ($change->fails()) {
            return response()->json(['error' => 'invalid_request'], 422);
        }

        $apply($change->validated());

        return response()->json(['ok' => true], 202);
    }
}
