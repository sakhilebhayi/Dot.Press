<?php

namespace Tests\Feature\Press\Security;

use App\Models\User;
use App\Services\Press\DeckAccess;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Press\AccessTestCase;
use Tests\Support\KnowsTheDatabase;

/**
 * EA-1 S-02: InfoDot's signed membership webhook. Mirrors InfoDot's sender: POST /api/ecosystem/membership, HMAC-SHA256
 * over "{timestamp}.{body}" with the platform's service secret in X-InfoDot-Signature, identifiers only in the body.
 */
class InfoDotMembershipWebhookTest extends AccessTestCase
{
    use KnowsTheDatabase;

    private const SECRET = 'infodot-service-secret-for-tests';

    private const COMPANY = '5f0b8a52-3c1d-4e7a-9b2f-8d6c4e1a7b90';

    protected function setUp(): void
    {
        parent::setUp();

        config(['ecosystem.infodot.secret' => self::SECRET]);
        $this->team->forceFill(['infodot_team_uuid' => self::COMPANY])->save();
    }

    private function send(array $payload, ?string $secret = self::SECRET, ?int $timestamp = null, ?string $body = null)
    {
        $body ??= json_encode($payload, JSON_UNESCAPED_SLASHES);
        $timestamp ??= time();

        return $this->call('POST', '/api/ecosystem/membership', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_INFODOT_TIMESTAMP' => (string) $timestamp,
            'HTTP_X_INFODOT_SIGNATURE' => 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, (string) $secret),
        ], $body);
    }

    private function roleIn(User $user): ?string
    {
        return $this->team->users()->where('users.id', $user->id)->first()?->membership->role;
    }

    public function test_a_removed_member_is_detached_and_their_next_deck_request_is_refused(): void
    {
        $this->editor->forceFill(['email' => 'Edie@Example.test'])->save();
        $this->actingAs($this->editor)->getJson("/api/decks/{$this->deck->id}/document")->assertOk();

        $this->send(['event' => 'member.removed', 'team_uuid' => self::COMPANY, 'email' => 'edie@example.test'])->assertStatus(202);

        $editor = $this->editor->fresh();
        $this->assertFalse($editor->belongsToTeam($this->team->fresh()));
        $this->assertNull($editor->current_team_id);
        $this->assertNull(DeckAccess::roleFor($editor, $this->deck));

        // The next request loads the person afresh (as every real request does): the deck is gone for them.
        $this->app['auth']->forgetGuards();
        $this->actingAs($editor)->getJson("/api/decks/{$this->deck->id}/document")->assertNotFound();
        $this->actingAs($editor)->getJson("/api/decks/{$this->deck->id}")->assertNotFound();
        $this->assertDatabaseHas('decks', ['id' => $this->deck->id]);
    }

    public function test_a_role_change_follows_the_sign_in_mapping(): void
    {
        $cases = ['viewer' => 'viewer', 'editor' => 'editor', 'admin' => 'admin', 'owner' => 'admin', 'something-new' => 'viewer'];

        foreach ($cases as $infodot => $local) {
            $this->send(['event' => 'member.role_changed', 'team_uuid' => self::COMPANY, 'email' => $this->viewer->email, 'role' => $infodot])->assertStatus(202);
            $this->assertSame($local, $this->roleIn($this->viewer), "InfoDot {$infodot} is {$local} here");
        }

        // An admin downgraded in InfoDot can no longer change the team's decks.
        $this->assertSame('owner', DeckAccess::roleFor($this->admin, $this->deck));
        $this->send(['event' => 'member.role_changed', 'team_uuid' => self::COMPANY, 'email' => $this->admin->email, 'role' => 'viewer'])->assertStatus(202);
        $this->assertSame('viewer', DeckAccess::roleFor($this->admin->fresh(), $this->deck));
        $this->assertFalse(DeckAccess::can($this->admin->fresh(), $this->deck, 'update'));
    }

    public function test_a_role_change_never_adds_someone_who_is_not_a_member(): void
    {
        $this->send(['event' => 'member.role_changed', 'team_uuid' => self::COMPANY, 'email' => $this->outsider->email, 'role' => 'admin'])->assertStatus(202);

        $this->assertFalse($this->outsider->fresh()->belongsToTeam($this->team->fresh()));
    }

    public function test_the_local_owner_is_never_detached(): void
    {
        Log::spy();

        $this->send(['event' => 'member.removed', 'team_uuid' => self::COMPANY, 'email' => $this->owner->email])->assertStatus(202);
        $this->send(['event' => 'member.role_changed', 'team_uuid' => self::COMPANY, 'email' => $this->owner->email, 'role' => 'viewer'])->assertStatus(202);

        $this->assertTrue($this->owner->fresh()->ownsTeam($this->team->fresh()));
        $this->assertSame('owner', DeckAccess::roleFor($this->owner->fresh(), $this->deck));
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => $message === 'security.membership_owner_kept')->once();
    }

    public function test_a_deleted_company_detaches_everyone_but_the_owner_and_keeps_the_decks(): void
    {
        $this->send(['event' => 'team.deleted', 'team_uuid' => self::COMPANY])->assertStatus(202);

        $team = $this->team->fresh();
        $this->assertNull($team->infodot_team_uuid);
        $this->assertSame(0, $team->users()->count());
        $this->assertTrue($this->owner->fresh()->ownsTeam($team));
        $this->assertDatabaseHas('decks', ['id' => $this->deck->id]);
        $this->assertSame('owner', DeckAccess::roleFor($this->owner->fresh(), $this->deck));
        $this->assertNull(DeckAccess::roleFor($this->admin->fresh(), $this->deck));
    }

    public function test_every_event_is_idempotent(): void
    {
        foreach (range(1, 2) as $i) {
            // A fresh timestamp, so it is a new delivery and not a replay.
            $this->send(['event' => 'member.removed', 'team_uuid' => self::COMPANY, 'email' => $this->viewer->email], timestamp: time() - $i)->assertStatus(202);
        }

        $this->assertFalse($this->viewer->fresh()->belongsToTeam($this->team->fresh()));
        $this->assertTrue($this->admin->fresh()->belongsToTeam($this->team->fresh()));
    }

    public function test_unknown_teams_and_people_are_ignored_without_a_word(): void
    {
        $before = $this->team->users()->count();

        $this->send(['event' => 'member.removed', 'team_uuid' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'email' => $this->viewer->email])->assertStatus(202);
        $this->send(['event' => 'team.deleted', 'team_uuid' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'])->assertStatus(202);
        $this->send(['event' => 'member.removed', 'team_uuid' => self::COMPANY, 'email' => 'nobody@example.test'])->assertStatus(202);

        $this->assertSame($before, $this->team->users()->count());
        $this->assertSame(self::COMPANY, $this->team->fresh()->infodot_team_uuid);
    }

    public function test_an_ambiguous_address_prefers_the_infodot_linked_account_for_a_role_change(): void
    {
        $this->needsAddressesThatDifferOnlyInCapitals();
        $shadow = User::factory()->create(['email' => 'Sam@Example.test']);
        $sam = User::factory()->create(['email' => 'sam@example.test']);
        $sam->forceFill(['infodot_user_uuid' => 'infodot-sam'])->save();
        $this->team->users()->attach($shadow, ['role' => 'viewer']);
        $this->team->users()->attach($sam, ['role' => 'viewer']);

        $this->send(['event' => 'member.role_changed', 'team_uuid' => self::COMPANY, 'email' => 'sam@example.test', 'role' => 'editor'])->assertStatus(202);

        $this->assertSame('editor', $this->roleIn($sam));
        $this->assertSame('viewer', $this->roleIn($shadow));
    }

    public function test_every_refusal_looks_the_same(): void
    {
        $payload = ['event' => 'member.removed', 'team_uuid' => self::COMPANY, 'email' => $this->viewer->email];
        $refusals = [
            $this->send($payload, secret: 'wrong-secret'),
            $this->send($payload, timestamp: time() - 301),
            $this->send($payload, timestamp: time() + 301),
            $this->call('POST', '/api/ecosystem/membership', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], json_encode($payload)),
        ];

        config(['ecosystem.infodot.secret' => null]);
        $refusals[] = $this->send($payload, secret: '');
        $refusals[] = $this->send($payload);

        foreach ($refusals as $response) {
            $response->assertStatus(401);
            $this->assertSame(['error' => 'invalid_request'], $response->json());
        }

        $this->assertTrue($this->viewer->fresh()->belongsToTeam($this->team->fresh()));
    }

    public function test_a_body_swapped_under_a_signature_is_refused(): void
    {
        $timestamp = time();
        $signed = json_encode(['event' => 'member.removed', 'team_uuid' => self::COMPANY, 'email' => 'nobody@example.test']);
        $swapped = json_encode(['event' => 'member.removed', 'team_uuid' => self::COMPANY, 'email' => $this->viewer->email]);

        $this->call('POST', '/api/ecosystem/membership', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_INFODOT_TIMESTAMP' => (string) $timestamp,
            'HTTP_X_INFODOT_SIGNATURE' => 'sha256='.hash_hmac('sha256', $timestamp.'.'.$signed, self::SECRET),
        ], $swapped)->assertStatus(401);

        $this->assertTrue($this->viewer->fresh()->belongsToTeam($this->team->fresh()));
    }

    public function test_a_replayed_delivery_is_acknowledged_and_not_applied_again(): void
    {
        $timestamp = time();
        $removal = ['event' => 'member.removed', 'team_uuid' => self::COMPANY, 'email' => $this->viewer->email];

        $this->send($removal, timestamp: $timestamp)->assertStatus(202);

        // Someone puts the person back; a replay of the captured removal must not take them out again.
        $this->team->users()->attach($this->viewer, ['role' => 'viewer']);
        $this->send($removal, timestamp: $timestamp)->assertStatus(202)->assertExactJson(['ok' => true]);

        $this->assertTrue($this->viewer->fresh()->belongsToTeam($this->team->fresh()));
    }

    public function test_a_bad_payload_is_refused_with_422(): void
    {
        foreach ([
            ['event' => 'member.deleted', 'team_uuid' => self::COMPANY],
            ['event' => 'member.removed', 'team_uuid' => 'not-a-uuid'],
            ['event' => 'member.removed', 'team_uuid' => self::COMPANY, 'email' => 'not-an-address'],
            ['event' => 'member.role_changed', 'team_uuid' => self::COMPANY, 'email' => $this->viewer->email, 'role' => str_repeat('r', 41)],
        ] as $i => $payload) {
            $this->send($payload, timestamp: time() - $i)->assertStatus(422)->assertExactJson(['error' => 'invalid_request']);
        }

        $this->send([], timestamp: time() - 10, body: 'not json')->assertStatus(422);
        $this->assertTrue($this->viewer->fresh()->belongsToTeam($this->team->fresh()));
    }

    public function test_the_endpoint_needs_no_session_or_csrf_token(): void
    {
        $this->send(['event' => 'member.removed', 'team_uuid' => self::COMPANY, 'email' => $this->viewer->email], timestamp: time())
            ->assertStatus(202)
            ->assertCookieMissing(config('session.cookie'));
    }
}
