<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * EA-3 C-06 / EA-8 R2-14: every third-party action in every workflow is pinned by a full commit SHA with its tag in a
 * comment, and actions/checkout and actions/setup-node are on v6 (Node 24), not the Node 20 v4 releases.
 */
class WorkflowActionPinsTest extends TestCase
{
    public function test_every_action_is_pinned_by_sha_and_the_github_actions_are_on_v6(): void
    {
        $files = glob(base_path('.github/workflows/*.yml')) ?: [];
        $this->assertNotEmpty($files);
        $seen = [];

        foreach ($files as $file) {
            preg_match_all('/^\s*-?\s*uses:\s*(\S+)(.*)$/m', (string) file_get_contents($file), $matches, PREG_SET_ORDER);
            foreach ($matches as [, $ref, $rest]) {
                if (str_starts_with($ref, './')) {
                    continue; // a workflow of this repository
                }
                $this->assertMatchesRegularExpression('/^[\w.-]+\/[\w.-]+@[0-9a-f]{40}$/', $ref, basename($file).": {$ref} is not pinned by SHA");
                $this->assertMatchesRegularExpression('/^\s*#\s*v\d+/', $rest, basename($file).": {$ref} has no tag comment");
                [$action] = explode('@', $ref);
                $seen[$action][] = trim($rest);
            }
        }

        foreach (['actions/checkout', 'actions/setup-node'] as $action) {
            $this->assertArrayHasKey($action, $seen);
            $this->assertSame(['# v6'], array_values(array_unique($seen[$action])), "{$action} is on v6 everywhere");
        }
    }
}
