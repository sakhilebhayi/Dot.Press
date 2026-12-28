<?php

/*
 * For the MariaDB checks: six processes give a new team its very first presentation or picture at the same moment: two make a presentation, two
 * import one and two upload a picture. The team must end with one workspace that holds everything, and nobody may get an error. SQLite has one
 * writer at a time, so the test suite cannot show this. It commits rows: never for a real database.
 *
 *   php tests/Fixtures/workspace-race.php                         (starts the processes and counts)
 *   php tests/Fixtures/workspace-race.php <person> <n> <start>    (one of them)
 */

use App\Http\Controllers\Api\AssetController;
use App\Http\Controllers\Api\DeckController;
use App\Models\Asset;
use App\Models\Deck;
use App\Models\Project;
use App\Models\User;
use App\Services\Press\Import\ImportedDeckBuilder;
use App\Services\Press\Import\ImportResult;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['queue.default' => 'null', 'mail.default' => 'array', 'cache.default' => 'array', 'broadcasting.default' => 'null']);

if (isset($argv[1])) {
    $person = User::findOrFail((int) $argv[1]);
    $n = (int) $argv[2];
    Auth::setUser($person);
    // Pictures go to a folder of this process alone.
    foreach (array_keys((array) config('filesystems.disks')) as $disk) {
        Storage::set($disk, Storage::build(['driver' => 'local', 'root' => sys_get_temp_dir().'/workspace-race-'.getmypid()]));
    }

    $files = [];
    if ($n >= 4) {
        $picture = imagecreatetruecolor(8, 8);
        imagefill($picture, 0, 0, (int) imagecolorallocate($picture, $n * 20, $person->id % 250, 90));
        $path = (string) tempnam(sys_get_temp_dir(), 'race');
        imagepng($picture, $path);
        $files['file'] = new UploadedFile($path, "picture-{$n}.png", 'image/png', null, true);
    }
    $request = Request::create('/', 'POST', $n < 2 ? ['title' => "Made {$n}"] : [], [], $files, ['HTTP_ACCEPT' => 'application/json']);
    $request->setUserResolver(fn () => $person);
    $app->instance('request', $request);

    DB::connection()->getPdo();
    while (microtime(true) < (float) $argv[3]) {
        usleep(200);
    }
    match (true) {
        $n < 2 => app()->call([app(DeckController::class), 'store'], ['request' => $request]),
        $n < 4 => ImportedDeckBuilder::build($person, new ImportResult(['title' => "Imported {$n}"], [['id' => 1, 'title' => 'One', 'els' => []]]), "board-{$n}.pptx"),
        default => app()->call([app(AssetController::class), 'store'], ['request' => $request]),
    };
    echo 'fine';
    exit(0);
}

$bad = 0;
for ($round = 1; $round <= 8; $round++) {
    $person = User::factory()->withPersonalTeam()->create();
    $team = $person->ownedTeams()->firstOrFail();
    $person->forceFill(['current_team_id' => $team->id])->save();

    $start = sprintf('%.4F', microtime(true) + 2);
    $all = array_map(fn (int $n): Process => new Process([PHP_BINARY, __FILE__, (string) $person->id, (string) $n, $start]), range(0, 5));
    array_walk($all, fn (Process $p) => $p->start());
    array_walk($all, fn (Process $p) => $p->wait());
    $said = array_count_values(array_map(fn (Process $p): string => $p->isSuccessful() ? $p->getOutput() : 'ERROR '.trim((string) preg_replace('/\s+/', ' ', mb_substr($p->getOutput().$p->getErrorOutput(), 0, 300))), $all));

    $ids = Project::withoutGlobalScopes()->where('team_id', $team->id)->pluck('id');
    $decks = Deck::withoutGlobalScopes()->whereIn('project_id', $ids)->count();
    $pictures = Asset::withoutGlobalScopes()->whereIn('project_id', $ids)->count();
    $ok = count($ids) === 1 && $decks === 4 && $pictures === 2 && $said === ['fine' => 6];
    $bad += $ok ? 0 : 1;
    echo ($ok ? 'ok   ' : 'FAIL ')."round {$round}: ".count($ids)." workspace, {$decks} presentations, {$pictures} pictures; ".json_encode($said)."\n";
}
exit($bad === 0 ? 0 : 1);
