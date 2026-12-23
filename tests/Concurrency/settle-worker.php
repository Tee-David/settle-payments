<?php

/*
 * One worker process for ConcurrentSettlementTest. Boots the app, waits until the agreed start
 * time so every worker hits the database together, settles one payment, and prints the outcome.
 *
 *   php settle-worker.php <reference> <amount> <start unix time with microseconds>
 */

use App\Payments\Settlement;
use App\Payments\VerifiedTransaction;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $reference, $amount, $startAt] = $argv;

usleep(max(0, (int) (((float) $startAt - microtime(true)) * 1_000_000)));

$result = $app->make(Settlement::class)->settle(
    'paystack',
    $reference,
    new VerifiedTransaction($reference, true, (int) $amount, 'NGN'),
);

echo $result->status->value;
