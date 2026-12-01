<?php

namespace Tests\Feature\Press;

use App\Models\Project;

class AccessProjectsTest extends AccessTestCase
{
    public function test_a_sharee_outside_the_team_sees_the_project_that_holds_the_deck_and_only_that_deck(): void
    {
        $this->makeDeck('team', 'Not shared');
        $sharee = $this->sharedWith('viewer');

        $this->actingAs($sharee);
        $this->assertTrue($sharee->can('view', $this->project));
        $this->assertFalse($sharee->can('update', $this->project));
        $this->assertFalse($sharee->can('delete', $this->project));
        $this->getJson("/api/projects/{$this->project->id}")->assertOk();
        $this->assertSame(['Quarterly deck'], $this->project->decks()->pluck('title')->all());

        $this->getJson('/api/decks?project_id='.$this->project->id)->assertOk()->assertJsonCount(1, 'data');
        $this->putJson("/api/projects/{$this->project->id}", ['name' => 'Mine now'])->assertForbidden();
    }

    public function test_an_outside_collaborator_sees_no_project_settings(): void
    {
        $this->project->forceFill(['description' => 'Confidential roadmap', 'settings' => ['theme' => 'secret-brand']])->save();
        $sharee = $this->sharedWith('viewer');

        $show = $this->actingAs($sharee)->getJson("/api/projects/{$this->project->id}")->assertOk();
        $this->assertSame(['id', 'name', 'decks'], array_keys($show->json()));
        $this->assertSame('Board', $show->json('name'));
        $this->assertSame(['Quarterly deck'], array_column($show->json('decks'), 'title'));

        $listed = collect($this->getJson('/api/projects')->assertOk()->json('data'))->firstWhere('id', $this->project->id);
        $this->assertSame(['id' => $this->project->id, 'name' => 'Board'], $listed);
        $this->assertStringNotContainsString('Confidential roadmap', $this->getJson('/api/projects')->getContent());
        $this->assertStringNotContainsString('secret-brand', $show->getContent());

        // Team members keep the full record.
        $this->actingAs($this->viewer)->getJson("/api/projects/{$this->project->id}")->assertOk()
            ->assertJsonPath('description', 'Confidential roadmap')->assertJsonPath('team_id', $this->team->id);
        $mine = collect($this->getJson('/api/projects')->json('data'))->firstWhere('id', $this->project->id);
        $this->assertSame('Confidential roadmap', $mine['description']);
    }

    public function test_an_outsider_without_a_share_does_not_see_the_project(): void
    {
        $this->actingAs($this->outsider)->getJson("/api/projects/{$this->project->id}")->assertNotFound();
        $this->actingAs($this->outsider);
        $this->assertSame(0, Project::where('id', $this->project->id)->count());
    }

    public function test_removing_the_share_removes_the_project_again(): void
    {
        $sharee = $this->sharedWith('viewer');
        $this->actingAs($this->owner)->deleteJson("/api/decks/{$this->deck->id}/sharing/people/{$sharee->id}")->assertNoContent();

        $this->actingAs($sharee)->getJson("/api/projects/{$this->project->id}")->assertNotFound();
        $this->getJson("/api/decks/{$this->deck->id}")->assertNotFound();
    }
}
