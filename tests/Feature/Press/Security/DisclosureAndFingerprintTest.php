<?php

namespace Tests\Feature\Press\Security;

use Carbon\CarbonImmutable;
use Tests\TestCase;

/** EA-1 O-08 / O-10: a disclosure contact is published, and the public page does not fingerprint the stack. */
class DisclosureAndFingerprintTest extends TestCase
{
    public function test_security_txt_names_a_contact_and_has_not_expired(): void
    {
        $txt = (string) file_get_contents(public_path('.well-known/security.txt'));

        $this->assertMatchesRegularExpression('/^Contact: mailto:\S+@\S+$/m', $txt);
        $this->assertMatchesRegularExpression('/^Canonical: https:\/\/pres\.infodot\.co\.za\/\.well-known\/security\.txt$/m', $txt);
        preg_match('/^Expires: (\S+)$/m', $txt, $m);
        $this->assertTrue(CarbonImmutable::parse($m[1])->isAfter(now()->addMonth()), 'security.txt expires within a month');
        $this->assertFileExists(base_path('SECURITY.md'));
    }

    public function test_the_landing_page_does_not_reveal_framework_or_php_versions(): void
    {
        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringNotContainsString('laravelVersion', $html);
        $this->assertStringNotContainsString('phpVersion', $html);
        $this->assertStringNotContainsString(PHP_VERSION, $html);
    }
}
