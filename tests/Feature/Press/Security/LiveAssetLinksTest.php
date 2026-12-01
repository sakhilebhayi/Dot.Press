<?php

namespace Tests\Feature\Press\Security;

use App\Models\Slide;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Press\AccessTestCase;

/** EA-1 S-09: picture links handed to a live audience stop working the moment the session ends. */
class LiveAssetLinksTest extends AccessTestCase
{
    public function test_a_live_sessions_picture_links_die_with_the_session(): void
    {
        Storage::fake('local');
        $asset = $this->asset('live.png');
        Storage::disk('local')->put($asset->path, "\x89PNG");
        Slide::withoutGlobalScopes()->whereKey($this->slide->id)->update(['els' => json_encode([
            ['id' => 'pic1', 'type' => 'image', 'x' => 0, 'y' => 0, 'w' => 10, 'h' => 10, 'src' => ['asset' => $asset->id]],
        ])]);

        $session = $this->actingAs($this->editor)->postJson('/api/decks/'.$this->deck->id.'/present-sessions')->assertCreated()->json();
        $this->app['auth']->forgetGuards();

        $payload = json_decode($this->get('/live/'.$session['token'].'/payload')->streamedContent(), true);
        $url = $payload['assets'][(string) $asset->id]['url'];
        $this->assertStringContainsString('ls='.$session['token'], $url);
        $this->get($url)->assertOk();

        // The signature covers `ls`: dropping it breaks the link rather than escaping the session check.
        $this->get(preg_replace('/[?&]ls=[^&]+/', '', $url))->assertForbidden();

        $this->actingAs($this->editor)->deleteJson('/api/present-sessions/'.$session['token'])->assertSuccessful();
        $this->app['auth']->forgetGuards();

        $this->get($url)->assertStatus(410);
    }
}
