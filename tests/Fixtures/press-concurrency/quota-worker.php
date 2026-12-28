<?php

use App\Services\Ai\AiQuota;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

/**
 * One request for ConcurrentOpsTest: connects, waits for the given moment, then asks for one unit of the person's daily AI allowance.
 *
 *   php quota-worker.php <userId> <allowance> <start as a Unix time with decimals>
 */
require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $userId, $allowance, $start] = $argv;
config(['ai.limits.daily_quota' => (int) $allowance]);
DB::connection()->getPdo();
usleep((int) max(0, ((float) $start - microtime(true)) * 1_000_000));

echo json_encode(['worker' => getmypid(), 'reserved' => AiQuota::reserve((int) $userId, 1, 'race') !== null]), "\n";
