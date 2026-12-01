<?php

namespace Tests\Feature\Press\Security;

use App\Models\Deck;
use App\Models\User;
use App\Services\Press\DocumentSanitizer;
use App\Services\Press\Import\ImportedDeckBuilder;
use App\Services\Press\Import\ImportException;
use App\Services\Press\Import\ImportResult;
use App\Services\Press\Import\Xml;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * EA-1 X-10 / X-11: an imported deck's own fields (theme, sections, slide background, transition, notes) go through the
 * document rules like every other write, and XML guards cannot be dodged by encoding.
 */
class ImportedFieldsSanitisedTest extends TestCase
{
    use RefreshDatabase;

    public function test_hostile_deck_and_slide_fields_are_cleaned_before_they_are_stored(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $theme = DocumentSanitizer::defaultTheme();
        $theme['t']['heading'] = '"><script>alert(1)</script>';
        $theme['c']['accent'] = 'red;background:url(https://evil.example/x)';

        $result = new ImportResult(
            deck: [
                'title' => 'Hostile', 'w' => 1920, 'h' => 1080, 'theme' => $theme,
                'sections' => [['id' => 'ok1', 'title' => 'Fine'], ['id' => '"><img src=x>', 'title' => 'Bad id'], ['id' => 'sec3', 'title' => '']],
            ],
            slides: [[
                'id' => 's1', 'title' => 'One', 'notes' => 'Plain notes', 'els' => [],
                'bg' => ['type' => 'color', 'value' => 'javascript:alert(1)'],
                'transition' => ['type' => '<script>', 'ms' => 'x'],
                'section_id' => '"><img src=x>', 'hidden' => false,
            ]],
        );

        $deck = ImportedDeckBuilder::build($user, $result, 'hostile.pptx')['deck'];
        $stored = Deck::withoutGlobalScopes()->find($deck->id);
        $slide = $stored->slides()->withoutGlobalScopes()->first();

        $this->assertStringNotContainsString('<script', json_encode($stored->theme));
        $this->assertStringNotContainsString('evil.example', json_encode($stored->theme));
        $this->assertSame([['id' => 'ok1', 'title' => 'Fine'], ['id' => 'sec3', 'title' => 'Section 2']], $stored->sections);
        $this->assertNull($slide->section_id);
        $this->assertStringNotContainsString('javascript:', (string) json_encode($slide->bg));
        $this->assertStringNotContainsString('<script', (string) json_encode($slide->transition));
        $this->assertSame('Plain notes', $slide->notes);
    }

    public function test_a_utf16_part_cannot_hide_a_document_type_declaration(): void
    {
        $xml = "\xFF\xFE".mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE p [<!ENTITY x "y">]><p>&x;</p>', 'UTF-16LE', 'UTF-8');

        $this->expectException(ImportException::class);
        Xml::load($xml);
    }

    public function test_bom_less_utf16_is_refused_too(): void
    {
        $xml = mb_convert_encoding('<p><!DOCTYPE p></p>', 'UTF-16LE', 'UTF-8');

        $this->expectException(ImportException::class);
        Xml::load($xml);
    }

    public function test_ordinary_utf8_parts_still_load(): void
    {
        $this->assertNotNull(Xml::load('<?xml version="1.0" encoding="UTF-8"?><p xmlns="urn:x">Grüße</p>'));
    }
}
