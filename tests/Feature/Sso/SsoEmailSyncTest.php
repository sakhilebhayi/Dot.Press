<?php

namespace Tests\Feature\Sso;

use App\Models\User;
use App\Sso\PressProvisioner;
use Dot\SsoClient\Tests\Support\FakeIdp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * EA-1 S-01: InfoDot owns the email address. At every central sign-in the local copy follows InfoDot's verified claim,
 * lower-cased, and never takes an address another local account holds.
 */
class SsoEmailSyncTest extends TestCase
{
    use RefreshDatabase;

    private FakeIdp $idp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->idp = (new FakeIdp)->install();
        config(['dotsso.provisioner' => PressProvisioner::class, 'dotsso.enabled' => true]);
        Mail::fake();
    }

    private function signInVia(array $claims)
    {
        $response = $this->get('/sso/login')->assertRedirect();
        $authorize = FakeIdp::authorizeParams($response->headers->get('Location'));
        $code = $this->idp->approve($authorize, $claims);

        return $this->get('/sso/callback?'.http_build_query(['code' => $code, 'state' => $authorize['state']]));
    }

    private function linked(string $email, string $uuid): User
    {
        $user = User::factory()->withPersonalTeam()->unverified()->create(['email' => $email]);
        $user->forceFill(['infodot_user_uuid' => $uuid])->save();

        return $user;
    }

    public function test_a_sign_in_brings_the_local_address_in_step_with_infodot(): void
    {
        Log::spy();
        $user = $this->linked('old@example.test', 'infodot-uuid-1');

        $this->signInVia(['sub' => 'infodot-uuid-1', 'email' => 'New.Address@Example.test', 'name' => 'Nia'])->assertRedirect();

        $this->assertAuthenticatedAs($user);
        $user->refresh();
        $this->assertSame('new.address@example.test', $user->email);
        $this->assertNotNull($user->email_verified_at);
        Log::shouldHaveReceived('info')->with('security.sso_email_synced', ['user_id' => $user->id])->once();
    }

    public function test_an_address_another_local_account_holds_is_never_taken(): void
    {
        Log::spy();
        $other = User::factory()->create(['email' => 'Taken@Example.test']);
        $user = $this->linked('old@example.test', 'infodot-uuid-2');

        $this->signInVia(['sub' => 'infodot-uuid-2', 'email' => 'taken@example.test', 'name' => 'Nia'])->assertRedirect();

        $this->assertAuthenticatedAs($user);
        $this->assertSame('old@example.test', $user->fresh()->email);
        $this->assertSame('Taken@Example.test', $other->fresh()->email);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context = []) => $message === 'security.sso_email_sync_skipped' && ($context['user_id'] ?? null) === $user->id)->once();
    }

    public function test_the_provisioner_ignores_an_empty_invalid_or_unchanged_address(): void
    {
        $user = User::factory()->unverified()->create(['email' => 'Same@Example.test']);
        $provisioner = new PressProvisioner;

        foreach (['', 'not-an-address', 'same@example.test', ' SAME@example.test '] as $email) {
            $provisioner->afterSignIn($user, ['sub' => 'x', 'email' => $email, 'name' => 'N']);
        }

        $this->assertSame('Same@Example.test', $user->fresh()->email);
        $this->assertNull($user->fresh()->email_verified_at, 'nothing was written');
    }
}
