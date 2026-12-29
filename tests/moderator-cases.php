<?php

declare(strict_types=1);

/**
 * The moderator's damage-case and aid-vouching rules that need no database
 * (Plan §10.5, §12.2–12.3, §16.4–16.5).
 *
 *     C:\xampp\php\php.exe tests\moderator-cases.php
 */

require_once __DIR__ . '/common.php';

$checks = 0;

$errors = static fn (string $outcome, int $penalty, string $notes = 'Both agreed.', string $metOn = '2026-03-05'): array
    => array_keys(DamageCaseService::resolutionErrors($outcome, $penalty, $notes, $metOn, 500, '2026-03-01', '2026-03-10'));

foreach ([
    'a penalty within the declared value'      => [$errors('shared_fault', 500), []],
    'no penalty awards nothing'                => [$errors('no_penalty', 0), []],
    'no penalty cannot award points'           => [$errors('no_penalty', 10), ['penalty']],
    'a fault needs at least one point'         => [$errors('borrower_fault', 0), ['penalty']],
    'never above the declared value'           => [$errors('borrower_fault', 501), ['penalty']],
    'never negative'                           => [$errors('minor_wear', -5), ['penalty']],
    'an unknown outcome'                       => [$errors('anything', 5), ['outcome']],
    'notes must say something'                 => [$errors('minor_wear', 5, '123'), ['notes']],
    'Sinhala notes count as words'             => [$errors('minor_wear', 5, 'එකඟ විය'), []],
    'a meeting before the report'              => [$errors('minor_wear', 5, 'Agreed', '2026-02-28'), ['met_on']],
    'a meeting in the future'                  => [$errors('minor_wear', 5, 'Agreed', '2026-03-11'), ['met_on']],
    'a date that does not exist'               => [$errors('minor_wear', 5, 'Agreed', '2026-02-30'), ['met_on']],
] as $rule => [$actual, $expected]) {
    check($actual === $expected, 'Resolution rule failed: ' . $rule);
    $checks++;
}

$now   = new DateTimeImmutable('2026-03-10 12:00:00');
$block = static fn (string $status, bool $party, ?string $met): bool => DamageCaseService::escalationBlock($status, $party, $met, $now) !== '';

check(!$block('pending_moderator', true, null), 'A moderator who is party to the case may always escalate it.');
check($block('pending_moderator', false, null), 'A case nobody has mediated is not escalated.');
check($block('pending_moderator', false, '2026-03-04 00:00:00'), 'Members have 7 days to sign.');
check(!$block('pending_moderator', false, '2026-03-03 00:00:00'), 'An unsigned resolution can be escalated after 7 days.');
check($block('escalated', true, null) && $block('resolved', true, null), 'Only a waiting case is escalated.');
$checks += 5;

$grant = ['member_id' => 4, 'member_address' => '11 Station Road, Colombo 03', 'moderator_address' => '11, station road  Colombo-03'];
check(AidVouchingService::conflict($grant, 1) !== '', 'A household is recognised whatever the punctuation.');
check(AidVouchingService::conflict(['member_address' => '12 Station Road, Colombo 03'] + $grant, 1) === '', 'A neighbour is not a household.');
check(AidVouchingService::conflict(['member_address' => 'Elsewhere'] + $grant, 4) !== '', 'Nobody decides their own request.');
check(AidVouchingService::conflict(['member_address' => '', 'moderator_address' => ''] + $grant, 1) === '', 'Missing addresses are not a match.');
$checks += 4;

check(AidVouchingService::isAwaiting(['status' => 'info_requested', 'vouched_at' => null]), 'A question before the vouch is still the moderator’s.');
check(!AidVouchingService::isAwaiting(['status' => 'info_requested', 'vouched_at' => '2026-03-01']), 'A question after the vouch is the Liaison’s.');
check(AidVouchingService::canChangeVouch(['status' => 'vouched', 'liaison_id' => null]), 'A vouch can change until the Liaison acts.');
check(!AidVouchingService::canChangeVouch(['status' => 'approved', 'liaison_id' => 5]), 'A decided vouch is final.');
$checks += 4;

echo "Passed {$checks} moderator case and vouching checks.\n";
