<?php

namespace Tests\Feature;

use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * EA-8 R2-03: the deploy's rollback tar is for code and files only. It must not hold the live SQLite file (it is taken
 * before maintenance mode, so the copy could be torn), the storage/backups copies or the uploads, and every failure
 * message must name both restore points: the tar for files, the newest checked storage/backups copy for the database.
 */
class DeployRollbackCopyTest extends TestCase
{
    private function workflow(): string
    {
        return (string) file_get_contents(base_path('.github/workflows/deploy.yml'))
            ."\n".(string) file_get_contents(base_path('scripts/deploy/remote-deploy.sh'));
    }

    /** The tar command exactly as the workflow writes it, continuation lines joined. */
    private function tarCommand(): string
    {
        $this->assertSame(1, preg_match('/^\s*(tar czf "\$BACKUP" (?:[^\n]*\\\\\n)*[^\n]*)$/m', $this->workflow(), $match));

        return (string) preg_replace('/\\\\\n\s*/', '', $match[1]);
    }

    public function test_the_tar_leaves_out_the_live_database_backups_and_uploads(): void
    {
        $root = sys_get_temp_dir().'/press-tar-'.uniqid();
        $app = $root.'/app';
        foreach (['database', 'storage/backups', 'storage/app/projects/1', 'storage/logs', 'app', 'vendor/x'] as $dir) {
            mkdir($app.'/'.$dir, 0777, true);
        }
        foreach ([
            'database/database.sqlite', 'database/database.sqlite-wal', 'database/database.sqlite-shm',
            'database/seeders.php', 'storage/backups/press-2026-12-01-101010.sqlite', 'storage/app/projects/1/pic.png',
            'storage/logs/laravel.log', 'app/Kept.php', 'vendor/x/y.php', '.env',
        ] as $file) {
            file_put_contents($app.'/'.$file, 'x');
        }

        $process = Process::fromShellCommandline($this->tarCommand().' && tar tzf "$BACKUP"', $app, ['BACKUP' => $root.'/copy.tgz']);
        $process->mustRun();
        $listed = array_values(array_filter(array_map(fn ($l) => rtrim(preg_replace('#^\./#', '', $l), '/'), explode("\n", $process->getOutput()))));

        $this->assertContains('app/Kept.php', $listed);
        $this->assertContains('.env', $listed);
        $this->assertContains('database/seeders.php', $listed);
        foreach ($listed as $path) {
            $this->assertDoesNotMatchRegularExpression('#^(database/.*\.sqlite|storage/backups|storage/app|storage/logs|vendor)#', $path);
        }
    }

    public function test_only_the_newest_three_tars_are_kept(): void
    {
        $this->assertStringContainsString('ls -1t "$HOME"/dot-press-*.tgz | tail -n +4 | xargs -r rm -f', $this->workflow());
    }

    public function test_the_failure_messages_name_both_restore_points(): void
    {
        $workflow = $this->workflow();

        $this->assertStringContainsString('trap on_deploy_failure ERR', $workflow);
        $this->assertMatchesRegularExpression('/restore_points\(\) \{.*FILES = \$BACKUP.*DATABASE = \$\{DBCOPY/s', $workflow);
        $this->assertStringContainsString('ls -1t storage/backups/press-*.sqlite', $workflow);
        $this->assertSame(2, substr_count($workflow, '$(restore_points)'), 'both trap branches name both restore points');
    }
}
