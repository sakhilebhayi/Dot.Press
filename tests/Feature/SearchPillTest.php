<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Owner, 2026-12-15: every search box looks like the header's search pill (dot-ui .dsr-filter). This file belongs to the
 * platform: tests/Feature/DotUiDriftTest.php is shipped by dot-ui and overwritten on every sync, so the pill's guard lives here.
 */
class SearchPillTest extends TestCase
{
    /**
     * Owner, 2026-12-15: every search box looks like the header's search pill. Since dot-ui 0.7.0 the in-page filter
     * (.dsr-filter) is that pill without the arrow; every search input Press writes, in a view or a Vue component, uses it.
     */
    public function test_every_in_page_search_box_is_the_header_pill(): void
    {
        $this->assertStringStartsWith('0.7.', (string) file(base_path('dot-ui/VERSION'))[1]);

        $css = (string) file_get_contents(base_path('public/dot-ui/css/dot-search.css'));
        $this->assertMatchesRegularExpression('/\.dsr-filter\s*\{[^}]*height:\s*var\(--dsr-h\)[^}]*border-radius:\s*var\(--dsr-radius\)/s', $css);

        $plain = [];
        foreach ([base_path('resources/views'), base_path('resources/js/press')] as $root) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root)) as $file) {
                $path = $file->getPathname();
                if (! str_ends_with($path, '.blade.php') && ! str_ends_with($path, '.vue')) {
                    continue;
                }
                preg_match_all('/<input\b[^>]*>/s', (string) file_get_contents($path), $inputs);
                foreach ($inputs[0] as $input) {
                    if (str_contains($input, 'type="search"') && ! str_contains($input, 'dsr-filter')) {
                        $plain[] = $file->getFilename();
                    }
                }
            }
        }
        $this->assertSame([], $plain, 'a search box that is not the pill: give it the dsr-filter class or use DotFilterSearch');
        // A global focus ring must not square the pill's ends or replace its shadow.
        $this->assertStringContainsString('.pr :focus-visible:where(:not(.dsr-filter))', (string) file_get_contents(base_path('resources/css/press/base.css')));
        $this->assertStringContainsString(':focus-visible:where(:not(.dsr-filter))', (string) file_get_contents(base_path('resources/css/press/errors.css')));
    }
}
