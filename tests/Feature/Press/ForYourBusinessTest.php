<?php

namespace Tests\Feature\Press;

use App\Models\Team;
use App\Models\User;
use App\Services\Press\TemplateLibrary;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Hub\PersonContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Connected template library T5, owner decisions 13 December 2026: InfoDot sends the company's journey stage, every
 * built-in deck is tagged Start, Manage or Grow, and the New sheet's Templates tab leads with three decks for the stage,
 * with the reason. Only for the company the person is working in, and only when InfoDot gives that company's profile.
 */
class ForYourBusinessTest extends TestCase
{
    use RefreshDatabase;

    private const PERSON = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const ACME = '11111111-1111-4111-8111-111111111111';

    private User $user;

    private Team $acme;

    /** @var array<string, mixed>|null */
    private ?array $journey = ['stage' => 'manage', 'stage_name' => 'Manage', 'level' => 3, 'level_name' => 'Running the business'];

    private bool $allowed = true;

    private bool $unreachable = false;

    protected function setUp(): void
    {
        parent::setUp();

        config(['dotconnect.enabled' => true, 'dotconnect.platform' => 'press', 'dotconnect.hub' => 'https://hub.test']);

        $this->user = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::PERSON]);
        $this->acme = Team::factory()->create(['name' => 'Acme (Pty) Ltd', 'personal_team' => false, 'user_id' => $this->user->id]);
        $this->acme->forceFill(['infodot_team_uuid' => self::ACME])->save();
        $this->acme->users()->attach($this->user, ['role' => 'admin']);
        $this->user->forceFill(['current_team_id' => $this->acme->id])->save();

        $this->mock(PersonContext::class, function ($mock) {
            $entry = fn () => ['uuid' => self::ACME, 'name' => 'Acme (Pty) Ltd', 'role' => 'owner',
                'access' => ['allowed' => $this->allowed, 'reason' => $this->allowed ? null : 'not_activated'],
                ...($this->allowed ? ['profile' => ['trading_name' => 'Acme Trading', ...($this->journey === null ? [] : ['journey' => $this->journey])]] : [])];
            $mock->shouldReceive('for')->andReturnUsing(function (string $person) use ($entry) {
                if ($this->unreachable) {
                    throw new ConnectUnavailable('unreachable', 'InfoDot could not be reached.');
                }

                return $person === self::PERSON ? ['person' => ['status' => 'active'], 'companies' => [$entry()], 'active_company_uuid' => self::ACME] : null;
            });
            $mock->shouldReceive('company')->andReturnUsing(function (string $person, string $company) use ($entry) {
                if ($this->unreachable) {
                    throw new ConnectUnavailable('unreachable', 'InfoDot could not be reached.');
                }

                return $person === self::PERSON && $company === self::ACME ? $entry() : null;
            });
        });

        $this->actingAs($this->user);
    }

    public function test_every_deck_is_tagged_with_at_least_one_known_stage_and_each_stage_has_a_full_row(): void
    {
        foreach (TemplateLibrary::all() as $t) {
            $this->assertNotSame([], $t['standard']['stages'], $t['key']);
            $this->assertSame([], array_diff($t['standard']['stages'], TemplateLibrary::STAGES), $t['key']);
        }

        $this->assertSame(['sales-proposal', 'product-launch', 'marketing-plan'], TemplateLibrary::forStage('start'));
        $this->assertSame(['quarterly-business-review', 'financial-review', 'budget-presentation'], TemplateLibrary::forStage('manage'));
        $this->assertSame(['company-announcement', 'executive-summary', 'board-pack'], TemplateLibrary::forStage('grow'));
        $this->assertSame([], TemplateLibrary::forStage('unknown'));
    }

    public function test_the_template_list_leads_with_the_decks_for_the_companys_stage_and_says_why(): void
    {
        $this->getJson('/api/templates')->assertOk()
            ->assertJsonPath('for_you.company', 'Acme (Pty) Ltd')
            ->assertJsonPath('for_you.stage', 'manage')
            ->assertJsonPath('for_you.stage_name', 'Manage')
            ->assertJsonPath('for_you.level', 3)
            ->assertJsonPath('for_you.level_name', 'Running the business')
            ->assertJsonPath('for_you.about', 'Running the business well every day.')
            ->assertJsonPath('for_you.templates', ['quarterly-business-review', 'financial-review', 'budget-presentation']);

        $this->journey = ['stage' => 'grow', 'stage_name' => 'Grow', 'level' => 6, 'level_name' => 'Growth'];
        $this->getJson('/api/templates')->assertJsonPath('for_you.templates', ['company-announcement', 'executive-summary', 'board-pack']);
    }

    public function test_there_is_no_row_when_the_stage_is_not_known(): void
    {
        $this->journey = null;
        $this->getJson('/api/templates')->assertOk()->assertJsonPath('for_you', null);

        $this->journey = ['stage' => 'retire', 'stage_name' => 'Retire'];
        $this->getJson('/api/templates')->assertJsonPath('for_you', null);
    }

    public function test_there_is_no_row_when_infodot_does_not_give_the_company_or_cannot_be_reached(): void
    {
        $this->allowed = false;
        $this->getJson('/api/templates')->assertOk()->assertJsonPath('for_you', null);

        $this->allowed = true;
        $this->unreachable = true;
        $this->getJson('/api/templates')->assertOk()->assertJsonPath('for_you', null)->assertJsonCount(21, 'data');
    }

    public function test_there_is_no_row_in_a_personal_team_or_with_connect_off(): void
    {
        $this->user->forceFill(['current_team_id' => $this->user->personalTeam()->id])->save();
        $this->getJson('/api/templates')->assertOk()->assertJsonPath('for_you', null);

        $this->user->forceFill(['current_team_id' => $this->acme->id])->save();
        config(['dotconnect.enabled' => false]);
        $this->getJson('/api/templates')->assertOk()->assertJsonPath('for_you', null);
    }
}
