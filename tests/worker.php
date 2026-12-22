<?php

/** Proses terpisah untuk ConcurrencyTest. Menerima daftar tindakan JSON dan menunggu waktu mulai bersama. */

use App\Domain\Queue\QueueService;
use App\Domain\Support\DomainError;
use App\Models\Ticket;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $file, $start, $now] = $argv;
$job = json_decode(file_get_contents($file), true);
$queue = $app->make(QueueService::class);
$user = User::with('patient')->find($job['user']);
$ticket = isset($job['ticket']) ? Ticket::find($job['ticket']) : null;
DB::select('SELECT 1');
CarbonImmutable::setTestNow(CarbonImmutable::parse($now));
while (microtime(true) < (float) $start) {
    usleep(200);
}
try {
    $result = match ($job['do']) {
        'book' => $queue->bookOnline($user, $job['clinic'], $job['date'], $job['family'] ?? null, $job['key']),
        'walk-in' => $queue->issueWalkIn($user, $job['clinic'], $job['identity'], $job['key']),
        'cancel' => $queue->cancel($user, $ticket, $job['version'], $job['key']),
        'call' => $queue->callNext($user, $job['clinic'], $job['revision'], $job['key']),
    };
    echo json_encode(['ok' => true] + $result);
} catch (DomainError $e) {
    echo json_encode(['ok' => false, 'code' => $e->errorCode]);
}
