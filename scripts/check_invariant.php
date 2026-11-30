<?php

declare(strict_types=1);

/** Nightly: verify the six-pool total against all points created in the ledger. */
require_once __DIR__ . '/../app/autoload.php';

$pdo = Database::connection();
$check = new PointInvariantService(new PointPool($pdo), new PointLedger($pdo), new Wallet($pdo));

exit((new CronJob(new CronRun($pdo)))->run(
    'check_invariant',
    static fn (): string => $check->check()
));
