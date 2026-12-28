<?php

namespace Tests\Feature\Sso;

use App\Models\User;
use App\Sso\PressProvisioner;
use Dot\SsoClient\Tests\Support\FakeIdp;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Support\KnowsTheDatabase;
use Tests\TestCase;

/**
 * EA-8 R1-12: when case variants of one address exist, the SSO e-mail lookup picks the same account every time, in
 * the same order as sharing and the membership webhook: the InfoDot-linked one first, then the oldest.
 */
class SsoEmailLookupOrderTest extends TestCase
{
    use KnowsTheDatabase;
    use RefreshDatabase;

    private function user(string $email, ?string $uuid = null): User
    {
        $user = User::factory()->create(['email' => $email]);
        if ($uuid !== null) {
            $user->forceFill(['infodot_user_uuid' => $uuid])->save();
        }

        return $user;
    }

    public function test_the_linked_variant_wins_over_older_unlinked_ones(): void
    {
        $this->needsAddressesThatDifferOnlyInCapitals();
        $this->user('Pat@Example.test');
        $this->user('PAT@example.test');
        $linked = $this->user('pat@example.test', 'uuid-pat');

        $found = (new PressProvisioner)->findByEmail(' pat@EXAMPLE.test ');

        $this->assertSame($linked->id, $found?->getAuthIdentifier());
    }

    public function test_without_a_linked_variant_the_oldest_wins(): void
    {
        $this->needsAddressesThatDifferOnlyInCapitals();
        $oldest = $this->user('Lee@Example.test');
        $this->user('lee@example.test');

        $this->assertSame($oldest->id, (new PressProvisioner)->findByEmail('LEE@example.test')?->getAuthIdentifier());
    }

    public function test_mariadb_refuses_a_second_account_that_differs_only_in_capitals(): void
    {
        if ($this->onSqlite()) {
            $this->markTestSkipped('SQLite tells capitals apart in a unique index.');
        }
        $this->user('Lee@Example.test');

        $this->expectException(UniqueConstraintViolationException::class);
        $this->user('lee@example.test');
    }

    public function test_a_single_unlinked_account_still_links_at_central_sign_in(): void
    {
        $idp = (new FakeIdp)->install();
        config(['dotsso.provisioner' => PressProvisioner::class, 'dotsso.enabled' => true, 'dotsso.link_verified_email' => true]);
        Mail::fake();
        $user = $this->user('solo@example.test');

        $response = $this->get('/sso/login')->assertRedirect();
        $authorize = FakeIdp::authorizeParams($response->headers->get('Location'));
        $code = $idp->approve($authorize, ['sub' => 'uuid-solo', 'email' => 'Solo@Example.test', 'name' => 'Solo']);
        $this->get('/sso/callback?'.http_build_query(['code' => $code, 'state' => $authorize['state']]))->assertRedirect();

        $this->assertAuthenticatedAs($user);
        $this->assertSame('uuid-solo', $user->refresh()->infodot_user_uuid);
    }
}
