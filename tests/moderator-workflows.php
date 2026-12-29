<?php

declare(strict_types=1);

/**
 * The moderator's workflows end to end against the migrated local database:
 * damage cases, aid vouching and contribution proof. Everything rolls back.
 *
 *     C:\xampp\php\php.exe tests\moderator-workflows.php
 */

require_once __DIR__ . '/common.php';

$pdo    = Database::connection();
$checks = 0;

$notifications = new Notification($pdo);
$divisions     = new GnDivision($pdo);
$users         = new User($pdo);
$bookings      = new Booking($pdo);
$claims        = new DamageClaim($pdo);
$disputes      = new Dispute($pdo);
$wallets       = new Wallet($pdo);
$pools         = new PointPool($pdo);
$ledger        = new LedgerService($pdo, new PointLedger($pdo), $pools, $wallets);
$cases         = new DamageCaseService($pdo, $claims, new ModeratorResolution($pdo), new DamageCaseEvent($pdo), $bookings, $disputes, $divisions, $users, $notifications);
$vouching      = new AidVouchingService($pdo, new AidGrant($pdo), $divisions, $users, $notifications);

$ok = static function (bool $condition, string $message) use (&$checks): void {
    check($condition, $message);
    $checks++;
};
$refused = static function (callable $action, string $type, string $message) use ($ok): void {
    try {
        $action();
    } catch (ValidationException | RecordNotFoundException | AccessDeniedException $exception) {
        $ok($exception instanceof $type, $message . ' (' . $exception::class . ')');

        return;
    }
    $ok(false, $message);
};
$one = static function (string $sql, array $params = []) use ($pdo): mixed {
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
};

$moderator = 1;
$other     = 8;   // moderates another division
$lender    = 2;
$borrower  = 3;
$today     = date('Y-m-d');

$pdo->beginTransaction();

try {
    $item = (int) $one('SELECT id FROM items WHERE owner_id = :owner AND gn_division_id = 1 LIMIT 1', ['owner' => $lender]);
    $pdo->prepare('UPDATE items SET declared_value = 500 WHERE id = ?')->execute([$item]);

    $newCase = static function (int $lenderId, int $borrowerId) use ($pdo, $item, $claims): array {
        $pdo->prepare("INSERT INTO bookings (item_id, borrower_id, lender_id, start_date, end_date, rate_basis, agreed_rate, rental_charge, late_buffer, status)
                       VALUES (?, ?, ?, CURDATE() - INTERVAL 1 DAY, CURDATE(), 'daily', 10, 20, 5, 'pending_moderator')")->execute([$item, $borrowerId, $lenderId]);
        $booking = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO return_records (booking_id, return_at, lender_decision) VALUES (?, NOW(), 'claim_raised')")->execute([$booking]);
        $claim = $claims->open(['booking_id' => $booking, 'raised_by' => $lenderId, 'severity' => 'moderate', 'description' => 'Cracked',
            'proposed_penalty' => 100, 'track' => 'moderator', 'status' => 'pending_moderator']);

        return [$claim, $booking];
    };

    // ── Damage cases ────────────────────────────────────────────────────────
    [$claim, $booking] = $newCase($lender, $borrower);

    $refused(fn () => $cases->resolve($claim, $other, 'shared_fault', 40, 'Agreed', $today), RecordNotFoundException::class, 'Another division’s moderator must not reach the case.');
    $refused(fn () => $cases->resolve($claim, $lender, 'shared_fault', 40, 'Agreed', $today), AccessDeniedException::class, 'A member must not decide a case.');
    $refused(fn () => $cases->resolve($claim, $moderator, 'shared_fault', 501, 'Agreed', $today), ValidationException::class, 'A penalty above the declared value must be refused.');
    $refused(fn () => $cases->withdrawResolution($claim, $moderator), ValidationException::class, 'There is nothing to withdraw yet.');
    $refused(fn () => $cases->escalate($claim, $moderator, 'Too hard'), ValidationException::class, 'An unmediated case must not be escalated.');

    $cases->requestInfo($claim, $moderator, 'borrower', 'Please bring the charger.');
    $ok((int) $one("SELECT COUNT(*) FROM notifications WHERE type = 'case_info_requested' AND user_id = ? AND payload LIKE '%charger%'", [$borrower]) === 1, 'The borrower must get the question.');
    $ok((int) $one("SELECT COUNT(*) FROM notifications WHERE type = 'case_info_requested' AND user_id = ? AND payload LIKE '%charger%'", [$lender]) === 0, 'The lender was not asked.');

    $before = [$pools->totalBalance(), $wallets->balance($lender), $wallets->balance($borrower)];
    $ok($cases->resolve($claim, $moderator, 'shared_fault', 40, 'Agreed', $today) === false, 'The first decision is a new resolution.');
    $ok($cases->resolve($claim, $moderator, 'shared_fault', 60, 'Agreed again', $today) === true, 'The second decision amends it.');
    $ok($before === [$pools->totalBalance(), $wallets->balance($lender), $wallets->balance($borrower)], 'Recording a resolution must move no points.');
    $cases->withdrawResolution($claim, $moderator);
    $ok($claims->findCase($claim, 1)['resolution_id'] === null, 'Withdrawing must remove the resolution.');
    $cases->resolve($claim, $moderator, 'shared_fault', 60, 'Agreed again', $today);


    $method  = new ReflectionMethod(DamageClaimController::class, 'service');
    $member  = $method->invoke(null, $pdo);
    $refused(fn () => $member->signOff($claim, $lender, '40'), ValidationException::class, 'A member must not sign a penalty that has changed.');
    $ok($member->signOff($claim, $lender, '60') === false, 'The first signature does not settle the case.');
    $refused(fn () => $cases->resolve($claim, $moderator, 'shared_fault', 10, 'Changed', $today), ValidationException::class, 'A signed resolution must not be amended.');
    $refused(fn () => $cases->withdrawResolution($claim, $moderator), ValidationException::class, 'A signed resolution must not be withdrawn.');

    $pdo->prepare('UPDATE member_wallets SET balance = balance + 100 WHERE user_id = ?')->execute([$borrower]);
    $pdo->exec("UPDATE point_pools SET balance = balance + 100 WHERE pool_code = 'member_wallets'");
    $pdo->exec("UPDATE point_pools SET balance = balance + 5 WHERE pool_code = 'in_flight'");
    $before = [$pools->totalBalance(), $wallets->balance($lender), $wallets->balance($borrower)];
    $ok($member->signOff($claim, $borrower, '60') === true, 'The second signature settles the case.');
    $ok($wallets->balance($lender) === $before[1] + 60 && $wallets->balance($borrower) === $before[2] - 60 + 5, 'Exactly the recorded penalty must move, and the unused late buffer comes back.');
    $ok($pools->totalBalance() === $before[0], 'The pool total must not change.');
    $ok($claims->findCase($claim, 1)['status'] === 'resolved', 'The settled case must be resolved.');
    $actions = array_column((new DamageCaseEvent($pdo))->forClaim($claim), 'action');
    $ok($actions === ['info_requested', 'resolution_recorded', 'resolution_amended', 'resolution_withdrawn', 'resolution_recorded'], 'Every step must be in the history.');

    [$claim, $booking] = $newCase($moderator, $borrower);
    $refused(fn () => $cases->resolve($claim, $moderator, 'no_penalty', 0, 'Mine', $today), ValidationException::class, 'A moderator must not mediate their own case.');
    $cases->escalate($claim, $moderator, 'I am the lender.');
    $ok($claims->findCase($claim, 1)['status'] === 'escalated' && $one('SELECT status FROM bookings WHERE id = ?', [$booking]) === 'escalated', 'The claim and booking must escalate together.');
    $ok($disputes->countOpenForClaim($claim) === 1, 'The Admin must have one dispute to rule on.');
    $refused(fn () => $cases->escalate($claim, $moderator, 'Again'), ValidationException::class, 'A case is escalated once.');

    // ── Aid vouching ────────────────────────────────────────────────────────
    $pdo->prepare("INSERT INTO aid_grants (member_id, gn_division_id, requested_amount, purpose, status) VALUES (?, 1, 200, 'Medical costs', 'requested')")->execute([$borrower]);
    $grant  = (int) $pdo->lastInsertId();
    $status = static fn (): string => (string) $one('SELECT status FROM aid_grants WHERE id = ?', [$grant]);

    $refused(fn () => $vouching->vouch($grant, $other, 'I know them', true), RecordNotFoundException::class, 'Another division’s moderator must not vouch.');
    $refused(fn () => $vouching->vouch($grant, $moderator, 'I know them', false), ValidationException::class, 'A vouch needs the declaration.');
    $vouching->ask($grant, $moderator, 'Which clinic?');
    $refused(fn () => $vouching->vouch($grant, $moderator, 'I know them', true), ValidationException::class, 'A vouch waits for the answer.');
    $ok((new AidGrant($pdo))->reply($grant, $borrower, 'The one on Galle Road') && $status() === 'requested', 'The answer must come back to the moderator.');
    $vouching->vouch($grant, $moderator, 'I know them', true);
    $vouching->amend($grant, $moderator, 'I have visited them');
    $ok($status() === 'vouched' && $one('SELECT moderator_vouch FROM aid_grants WHERE id = ?', [$grant]) === 'I have visited them', 'A vouch can be reworded.');
    $vouching->withdraw($grant, $moderator);
    $ok($status() === 'requested' && $one('SELECT vouched_at FROM aid_grants WHERE id = ?', [$grant]) === null, 'A withdrawn vouch returns the request.');
    $vouching->vouch($grant, $moderator, 'I know them', true);
    $pdo->prepare('UPDATE aid_grants SET liaison_id = 5 WHERE id = ?')->execute([$grant]);
    $refused(fn () => $vouching->withdraw($grant, $moderator), ValidationException::class, 'A vouch the Liaison acted on is final.');
    $pdo->prepare("UPDATE aid_grants SET liaison_id = NULL, status = 'requested', vouched_at = NULL WHERE id = ?")->execute([$grant]);
    $pdo->prepare('UPDATE users SET address = (SELECT a FROM (SELECT address a FROM users WHERE id = ?) x) WHERE id = ?')->execute([$moderator, $borrower]);
    $refused(fn () => $vouching->vouch($grant, $moderator, 'My brother', true), ValidationException::class, 'A moderator must not vouch for their household.');
    $pdo->prepare("UPDATE users SET address = 'Another street' WHERE id = ?")->execute([$borrower]);
    $vouching->reject($grant, $moderator, 'Not an essential need');
    $ok($status() === 'rejected_moderator', 'A rejection must be stored.');
    $refused(fn () => $vouching->vouch($grant, $moderator, 'Changed my mind', true), ValidationException::class, 'A rejected request is closed.');

    // ── Contribution proof ──────────────────────────────────────────────────
    $path = 'disaster-proofs/' . str_repeat('a', 32) . '.jpg';
    $contributions = new DisasterContribution($pdo);
    $service = new DisasterContributionService($pdo, $contributions, new DisasterEvent($pdo), new Sponsor($pdo), $divisions, $users, $notifications);
    $input = ['outcome' => 'received', 'received_description' => 'All of it', 'received_value' => '', 'received_on' => $today,
        'ack_reference' => 'ACK-1', 'note' => '', 'proof_files' => [$path], 'relief_record_ids' => []];
    $ok($contributions->proofViewers($path) === null, 'An unknown proof has no viewers.');
    $refused(fn () => $service->confirm($other, 1, $input), RecordNotFoundException::class, 'Another division’s moderator must not confirm.');
    $service->confirm($moderator, 1, $input);
    $ok($contributions->findWithEvent(1)['status'] === 'ready', 'A confirmed contribution is ready to verify.');
    $ok($contributions->proofViewers($path) === [$moderator], 'Only that division’s moderator sees the proof by id.');
    $refused(fn () => $service->confirm($moderator, 1, $input), ValidationException::class, 'A confirmation is sent once.');
} finally {
    $pdo->rollBack();
}

echo "Passed {$checks} moderator workflow checks; all database changes rolled back.\n";
