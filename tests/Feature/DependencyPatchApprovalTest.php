<?php

namespace Tests\Feature;

use App\Models\DependencyPatchProposal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * EA-3 / Q-01: approving a dependency patch records the decision and never
 * runs anything on the host. The update is made on a branch and shipped
 * through CI and the deploy pipeline.
 */
class DependencyPatchApprovalTest extends TestCase
{
    use RefreshDatabase;

    private const COMMAND = 'composer update league/commonmark --with-dependencies';

    private function operator(): User
    {
        $operator = User::factory()->create();
        $operator->forceFill(['is_platform_operator' => true])->save();

        return $operator;
    }

    private function pendingProposal(): DependencyPatchProposal
    {
        return DependencyPatchProposal::create([
            'manager' => 'composer',
            'advisories' => [['package' => 'league/commonmark', 'severity' => 'moderate', 'title' => 'x', 'identifier' => 'y']],
            'risk_summary' => '1 advisory: 1 moderate',
            'proposed_command' => self::COMMAND,
        ]);
    }

    public function test_operator_sees_the_proposal_and_its_command(): void
    {
        $proposal = $this->pendingProposal();

        $this->actingAs($this->operator())
            ->get(route('operator.dependency-patches.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('DependencyPatches/Index')
                ->has('pending', 1)
                ->where('pending.0.id', $proposal->id)
                ->where('pending.0.proposed_command', self::COMMAND));
    }

    public function test_approving_records_the_decision_and_runs_nothing(): void
    {
        Process::fake();
        Queue::fake();
        Bus::fake();
        $proposal = $this->pendingProposal();
        $operator = $this->operator();

        $this->actingAs($operator)
            ->post(route('operator.dependency-patches.approve', $proposal))
            ->assertRedirect()
            ->assertSessionHas('status', fn (string $status) => str_contains($status, self::COMMAND)
                && str_contains($status, 'pull request'));

        $fresh = $proposal->fresh();
        $this->assertSame('approved', $fresh->status);
        $this->assertSame($operator->id, $fresh->reviewed_by);
        $this->assertNotNull($fresh->reviewed_at);
        $this->assertNull($fresh->applied_at);
        $this->assertNull($fresh->applied_log);

        Process::assertNothingRan();
        Queue::assertNothingPushed();
        Bus::assertNothingDispatched();
    }

    public function test_an_approved_proposal_stays_listed_with_its_command(): void
    {
        $proposal = $this->pendingProposal();
        $operator = $this->operator();
        $this->actingAs($operator)->post(route('operator.dependency-patches.approve', $proposal));

        $this->actingAs($operator)
            ->get(route('operator.dependency-patches.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('pending', 0)
                ->where('reviewed.0.id', $proposal->id)
                ->where('reviewed.0.status', 'approved')
                ->where('reviewed.0.proposed_command', self::COMMAND));
    }

    public function test_the_app_has_no_job_that_applies_a_patch(): void
    {
        $this->assertFileDoesNotExist(app_path('Jobs/ApplyDependencyPatchJob.php'));
        $this->assertStringNotContainsString(
            'Process',
            (string) file_get_contents(app_path('Http/Controllers/DependencyPatchController.php')),
        );
    }

    public function test_rejecting_without_a_reason_is_blocked(): void
    {
        $proposal = $this->pendingProposal();

        $this->actingAs($this->operator())
            ->post(route('operator.dependency-patches.reject', $proposal), [])
            ->assertSessionHasErrors('reason');

        $this->assertSame('pending_approval', $proposal->fresh()->status);
    }

    public function test_rejecting_with_a_reason_marks_it_rejected(): void
    {
        Process::fake();
        Queue::fake();
        $proposal = $this->pendingProposal();

        $this->actingAs($this->operator())
            ->post(route('operator.dependency-patches.reject', $proposal), ['reason' => 'Will patch manually next release.'])
            ->assertRedirect();

        $fresh = $proposal->fresh();
        $this->assertSame('rejected', $fresh->status);
        $this->assertSame('Will patch manually next release.', $fresh->rejected_reason);
        Process::assertNothingRan();
        Queue::assertNothingPushed();
    }

    public function test_non_operator_is_refused_on_index_and_every_action(): void
    {
        $proposal = $this->pendingProposal();
        $nonOperator = User::factory()->create();

        $this->actingAs($nonOperator)
            ->get(route('operator.dependency-patches.index'))
            ->assertForbidden();

        $this->actingAs($nonOperator)
            ->post(route('operator.dependency-patches.approve', $proposal))
            ->assertForbidden();

        $this->actingAs($nonOperator)
            ->post(route('operator.dependency-patches.reject', $proposal), ['reason' => 'no'])
            ->assertForbidden();

        $fresh = $proposal->fresh();
        $this->assertSame('pending_approval', $fresh->status);
        $this->assertNull($fresh->reviewed_by);
    }

    public function test_guest_is_sent_to_login(): void
    {
        $proposal = $this->pendingProposal();

        $this->post(route('operator.dependency-patches.approve', $proposal))->assertRedirect();
        $this->assertSame('pending_approval', $proposal->fresh()->status);
    }

    public function test_approving_an_already_decided_proposal_is_refused(): void
    {
        Queue::fake();
        $proposal = $this->pendingProposal();
        $proposal->update(['status' => 'rejected', 'rejected_reason' => 'Already handled.']);

        $this->actingAs($this->operator())
            ->post(route('operator.dependency-patches.approve', $proposal))
            ->assertSessionHasErrors();

        $this->assertSame('rejected', $proposal->fresh()->status);
        Queue::assertNothingPushed();
    }
}
