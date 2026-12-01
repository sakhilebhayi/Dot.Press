<?php

namespace Tests\Feature\Press\Security;

use App\Models\Asset;
use App\Models\DeckShare;
use App\Models\Project;
use App\Models\User;
use App\Services\Press\Assets\AssetUrls;
use App\Services\Press\DeckAccess;
use App\Services\Press\Export\ExportService;
use App\Services\Press\PresentPackage;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Press\AccessTestCase;

/**
 * People a deck was shared with from outside its team (X-01, X-05 / S-04 of the EA-1 audit).
 *
 * They see and fetch the pictures the deck uses, and nothing else of the team's asset library: an outside editor
 * cannot put an unused team asset into the deck, so it never reaches the export, the offline package, a live session
 * or a public link, and its id answers 404 on the signed file routes.
 */
class OutsideCollaboratorAssetsTest extends AccessTestCase
{
    private string $bundle;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['inertia.testing.ensure_pages_exist' => false, 'security.live_access_cache_seconds' => 0]);

        // The offline package needs the player bundle; a stand-in is enough to read what the file inlines.
        $this->bundle = sys_get_temp_dir().'/press-bundle-'.bin2hex(random_bytes(4));
        mkdir($this->bundle, 0777, true);
        file_put_contents($this->bundle.'/press-player.iife.js', 'window.__press = "player";');
        file_put_contents($this->bundle.'/press-player.css', '.pp-root{position:fixed}');
        $this->app->bind(PresentPackage::class, fn () => new PresentPackage($this->bundle));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->bundle.'/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->bundle);
        parent::tearDown();
    }

    private function stored(string $name, string $bytes, ?Project $project = null, array $extra = []): Asset
    {
        $asset = $this->asset($name, $project);
        $asset->forceFill(['size' => strlen($bytes)] + $extra)->save();
        Storage::disk('local')->put($asset->path, $bytes);

        return $asset;
    }

    private function image(string $id, int $assetId): array
    {
        return ['id' => $id, 'type' => 'image', 'x' => 0, 'y' => 0, 'w' => 10, 'h' => 10, 'src' => ['asset' => $assetId]];
    }

    private function useInDeck(Asset ...$assets): void
    {
        $els = $this->slide->els;
        foreach ($assets as $i => $asset) {
            $els[] = $this->image('used'.$i, $asset->id);
        }
        $this->slide->forceFill(['els' => $els])->save();
    }

    private function send(User $user, array $ops)
    {
        return $this->actingAs($user)->postJson("/api/decks/{$this->deck->id}/ops", ['client' => 'tab-1', 'key' => 'k-'.Str::uuid(), 'ops' => $ops]);
    }

    // ---- X-01: the write side ---------------------------------------------------------------------------------

    public function test_an_outside_editor_cannot_place_an_unused_team_asset_through_any_field(): void
    {
        $used = $this->stored('used.png', 'USED-BYTES');
        $this->useInDeck($used);
        $secret = $this->stored('secret.png', 'SECRET-BYTES');
        $sharee = $this->sharedWith('editor');
        $slideId = $this->slide->id;

        $response = $this->send($sharee, [
            ['op' => 'el.add', 'slide' => $slideId, 'el' => $this->image('i1', $secret->id)],
            ['op' => 'el.set', 'slide' => $slideId, 'id' => 'used0', 'p' => ['src' => ['asset' => $secret->id]]],
            ['op' => 'slide.set', 'id' => $slideId, 'bg' => ['img' => ['asset' => $secret->id]]],
            ['op' => 'deck.set', 'theme' => ['id' => 'x', 'bg' => ['img' => ['asset' => $secret->id]]]],
            ['op' => 'slide.add', 'tid' => 'n', 'slide' => ['els' => [$this->image('i2', $secret->id)]]],
            // An asset the deck already uses stays usable: copying a picture within the deck is ordinary editing.
            ['op' => 'el.add', 'slide' => $slideId, 'el' => $this->image('i3', $used->id)],
        ])->assertOk();

        $this->assertSame([0, 1, 2, 3, 4], collect($response->json('skipped'))->pluck('index')->all());
        $this->assertNotContains($secret->id, DeckAccess::assetIdsOfDeck($this->deck->fresh()));
        $this->assertContains($used->id, DeckAccess::assetIdsOfDeck($this->deck->fresh()));
    }

    public function test_team_members_can_still_place_any_team_asset(): void
    {
        $fresh = $this->stored('fresh.png', 'FRESH');
        $other = Project::create(['user_id' => $this->owner->id, 'team_id' => $this->team->id, 'name' => 'Second', 'slug' => 'second-'.uniqid()]);
        $elsewhere = $this->stored('elsewhere.png', 'ELSEWHERE', $other);

        foreach ([$this->editor, $this->admin, $this->owner] as $i => $member) {
            $response = $this->send($member, [
                ['op' => 'el.add', 'slide' => $this->slide->id, 'el' => $this->image('m'.$i, $fresh->id)],
                ['op' => 'el.add', 'slide' => $this->slide->id, 'el' => $this->image('e'.$i, $elsewhere->id)],
            ])->assertOk();
            $this->assertSame([], $response->json('skipped'));
        }

        // A team member who also holds a share keeps the team rule.
        $private = $this->makeDeck('private', 'Mine', $this->owner);
        DeckShare::create(['deck_id' => $private->id, 'user_id' => $this->editor->id, 'role' => 'editor']);
        $response = $this->actingAs($this->editor)->postJson("/api/decks/{$private->id}/ops", ['client' => 't', 'key' => 'k-'.Str::uuid(), 'ops' => [
            ['op' => 'el.add', 'slide' => $private->slides()->first()->id, 'el' => $this->image('p1', $fresh->id)],
        ]])->assertOk();
        $this->assertSame([], $response->json('skipped'));
    }

    public function test_the_refused_asset_reaches_no_package_export_live_session_or_public_link(): void
    {
        $used = $this->stored('used.png', 'USED-PICTURE-BYTES');
        $this->useInDeck($used);
        $secret = $this->stored('secret.png', 'TOP-SECRET-PICTURE-BYTES');
        $sharee = $this->sharedWith('editor');

        $this->send($sharee, [['op' => 'el.add', 'slide' => $this->slide->id, 'el' => $this->image('steal', $secret->id)]])
            ->assertOk()->assertJsonPath('skipped.0.index', 0);

        // offline package: the used picture is inlined, the secret one is not
        $html = $this->actingAs($sharee)->get("/api/decks/{$this->deck->id}/present-package")->assertOk()->streamedContent();
        $this->assertStringContainsString(base64_encode('USED-PICTURE-BYTES'), $html);
        $this->assertStringNotContainsString(base64_encode('TOP-SECRET-PICTURE-BYTES'), $html);

        // PDF/PPTX export: the exporters read this document and resolve only the ids it names
        $exported = json_encode(ExportService::document($this->deck->fresh()));
        $this->assertStringContainsString('"asset":'.$used->id, $exported);
        $this->assertStringNotContainsString('"asset":'.$secret->id, $exported);

        // live session (an outside editor may not publish one since EA-1 S-03, so the team's editor starts it): the
        // refused id never made it into the deck, so it is not in the audience payload either
        $live = $this->actingAs($this->editor)->postJson("/api/decks/{$this->deck->id}/present-sessions", ['slide_index' => 0, 'step' => 0])->assertCreated()->json('token');
        $this->app['auth']->forgetGuards();
        $payload = json_decode($this->get("/live/{$live}/payload")->streamedContent(), true);
        $this->assertArrayHasKey((string) $used->id, $payload['assets']);
        $this->assertArrayNotHasKey((string) $secret->id, $payload['assets']);

        // public link
        $token = Str::random(40);
        $this->deck->forceFill(['visibility' => 'link', 'share_token' => $token])->save();
        $this->assertArrayNotHasKey((string) $secret->id, $this->getJson("/s/{$token}/document")->assertOk()->json('assets'));
        $this->get("/s/{$token}/asset/{$secret->id}")->assertNotFound();
        $this->get("/s/{$token}/asset/{$used->id}")->assertOk();
    }

    // ---- S-04 / X-05: reading the deck's own pictures ---------------------------------------------------------

    public function test_a_named_collaborator_outside_the_team_gets_working_asset_urls(): void
    {
        $poster = $this->stored('frame.png', 'POSTER-BYTES', null, ['kind' => 'poster']);
        $video = $this->stored('clip.mp4', 'VIDEO-BYTES', null, ['kind' => 'video', 'mime_type' => 'video/mp4', 'metadata' => ['poster_asset_id' => $poster->id]]);
        $picture = $this->stored('pic.png', 'PICTURE-BYTES', null, ['kind' => 'image']);
        $this->slide->forceFill(['els' => [
            $this->image('im', $picture->id),
            ['id' => 'v', 'type' => 'video', 'x' => 0, 'y' => 0, 'w' => 10, 'h' => 10, 'src' => ['asset' => $video->id]],
        ]])->save();

        foreach (['viewer', 'editor'] as $role) {
            $sharee = $this->sharedWith($role, null, 'Erin '.$role);

            $assets = json_decode($this->actingAs($sharee)->get("/api/decks/{$this->deck->id}/document")->assertOk()->streamedContent(), true)['assets'];
            $this->assertEqualsCanonicalizing([$picture->id, $video->id], array_map('intval', array_keys($assets)), $role);

            $this->assertSame('PICTURE-BYTES', $this->actingAs($sharee)->get($assets[$picture->id]['url'])->assertOk()->streamedContent());
            $this->assertSame('VIDEO-BYTES', $this->actingAs($sharee)->get($assets[$video->id]['url'])->assertOk()->streamedContent());
            $this->assertNotNull($assets[$video->id]['poster'], 'the poster frame of a used video is listed');
            $this->actingAs($sharee)->get($assets[$video->id]['poster']['url'])->assertOk();
            $this->actingAs($sharee)->get(AssetUrls::download($picture))->assertOk()->assertHeader('Content-Disposition');

            // The editor page (inline document) builds the same map.
            $page = $this->actingAs($sharee)->get("/decks/{$this->deck->id}")->assertOk();
            $this->assertArrayHasKey($picture->id, (array) $page->viewData('page')['props']['document']['assets']);

            // The library API itself is not widened.
            $this->actingAs($sharee)->getJson("/api/assets/{$picture->id}")->assertNotFound();
        }
    }

    public function test_an_outsider_cannot_fetch_an_unused_team_asset_by_id(): void
    {
        $used = $this->stored('used.png', 'USED');
        $this->useInDeck($used);
        $unused = $this->stored('unused.png', 'UNUSED');
        $otherDeckPicture = $this->stored('other.png', 'OTHER');
        $otherDeck = $this->makeDeck('team', 'Other deck');
        $otherDeck->slides()->first()->forceFill(['els' => [$this->image('o', $otherDeckPicture->id)]])->save();
        $sharee = $this->sharedWith('editor');

        // A validly signed URL is not enough: the id must be used by a deck the person may view.
        $this->actingAs($sharee)->get(AssetUrls::signed($used))->assertOk();
        foreach ([$unused, $otherDeckPicture] as $asset) {
            $this->actingAs($sharee)->get(AssetUrls::signed($asset))->assertNotFound();
            $this->actingAs($sharee)->get(AssetUrls::download($asset))->assertNotFound();
        }

        // Someone with no share at all gets nothing, even for a used picture.
        $this->actingAs($this->outsider)->get(AssetUrls::signed($used))->assertNotFound();

        // A deck shared with the person in one team does not open the same id when it is used by a deck of another team.
        $theirs = Project::create(['user_id' => $this->outsider->id, 'team_id' => $this->otherTeam->id, 'name' => 'Theirs', 'slug' => 'theirs-'.uniqid()]);
        $foreign = $this->stored('foreign.png', 'FOREIGN', $theirs);
        $this->slide->forceFill(['els' => [...$this->slide->fresh()->els, $this->image('f', $foreign->id)]])->save();
        $this->assertFalse(DeckAccess::canViewAssetThroughDeck($sharee, $foreign));
        $this->actingAs($sharee)->get(AssetUrls::signed($foreign))->assertNotFound();
    }

    public function test_losing_the_share_closes_the_files_again(): void
    {
        $used = $this->stored('used.png', 'USED');
        $this->useInDeck($used);
        $sharee = $this->sharedWith('viewer');
        $url = AssetUrls::signed($used);

        $this->actingAs($sharee)->get($url)->assertOk();
        DeckShare::query()->withoutGlobalScopes()->where('user_id', $sharee->id)->delete();
        $this->actingAs($sharee)->get($url)->assertNotFound();
    }
}
