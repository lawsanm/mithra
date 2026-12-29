<?php

declare(strict_types=1);

/**
 * The moderator's side of a damage case (Plan 3.6, §10.5, §16.4–16.5).
 *
 * The moderator meets both members, then records the outcome. They never move
 * points: the points move in DamageClaimService once both members have signed.
 * Until the first signature the outcome can be amended or withdrawn; after it,
 * nobody may change what was signed.
 *
 * A moderator acts only in their own division and never on a case they are
 * party to — that one goes to the Admin.
 */
final class DamageCaseService
{
    public const OUTCOMES = [
        'no_penalty'     => 'No penalty',
        'minor_wear'     => 'Minor wear',
        'shared_fault'   => 'Shared fault',
        'borrower_fault' => 'Borrower at fault',
    ];

    public const AUDIENCES = ['both' => 'Both members', 'lender' => 'The lender', 'borrower' => 'The borrower'];

    public const NOTES_MAX    = 1000;
    public const QUESTION_MAX = 500;
    public const REASON_MAX   = 255;

    /** Days both members have to sign before the moderator may escalate (§10.5 step 6). */
    public const SIGN_DAYS = 7;

    public function __construct(
        private PDO $pdo,
        private DamageClaim $claims,
        private ModeratorResolution $resolutions,
        private DamageCaseEvent $events,
        private Booking $bookings,
        private Dispute $disputes,
        private GnDivision $divisions,
        private User $users,
        private Notification $notifications
    ) {
    }

    // ── Pure rules ──────────────────────────────────────────────────────────

    /** @return array<string, string> */
    public static function resolutionErrors(
        string $outcome,
        int $penalty,
        string $notes,
        string $metOn,
        int $declaredValue,
        string $reportedOn,
        string $today
    ): array {
        $errors = [];

        if (!isset(self::OUTCOMES[$outcome])) {
            $errors['outcome'] = 'Choose an outcome.';
        } elseif ($outcome === 'no_penalty' && $penalty !== 0) {
            $errors['penalty'] = 'An outcome of no penalty awards 0 points.';
        } elseif ($outcome !== 'no_penalty' && ($penalty < 1 || $penalty > $declaredValue)) {
            $errors['penalty'] = sprintf('The penalty must be between 1 and the declared value, %s pts.', number_format($declaredValue));
        }

        if (!Validator::hasLetters($notes) || mb_strlen($notes) > self::NOTES_MAX) {
            $errors['notes'] = sprintf('Explain the decision in up to %d characters.', self::NOTES_MAX);
        }

        if (!Validator::isDate($metOn)) {
            $errors['met_on'] = 'Enter the date you met both members.';
        } elseif ($metOn < $reportedOn || $metOn > $today) {
            $errors['met_on'] = 'The meeting date must be between the day the damage was reported and today.';
        }

        return $errors;
    }

    /**
     * Why this case cannot go to the Admin now, or '' when it can: the
     * moderator is party to it, or a recorded resolution stayed unsigned.
     */
    public static function escalationBlock(string $status, bool $isParty, ?string $metAt, DateTimeInterface $now): string
    {
        if ($status !== 'pending_moderator') {
            return 'Only a case waiting for the moderator can be escalated.';
        }

        if ($isParty) {
            return '';
        }

        if ($metAt === null) {
            return 'Meet both members and record a resolution first. You can escalate if they do not sign it.';
        }

        $deadline = (new DateTimeImmutable($metAt))->modify('+' . self::SIGN_DAYS . ' days');

        return $now >= $deadline ? '' : 'Both members have until ' . $deadline->format('j M Y') . ' to sign. You can escalate after that.';
    }

    /** @param array<string, mixed> $row a claim's lender_id and borrower_id */
    public static function isParty(array $row, int $moderatorId): bool
    {
        return in_array($moderatorId, [(int) $row['lender_id'], (int) $row['borrower_id']], true);
    }

    // ── Resolution ──────────────────────────────────────────────────────────

    /**
     * Record the outcome, or amend it while nobody has signed.
     *
     * @throws ValidationException|RecordNotFoundException|AccessDeniedException
     *
     * @return bool whether an earlier resolution was amended
     */
    public function resolve(int $claimId, int $moderatorId, string $outcome, int $penalty, string $notes, string $metOn): bool
    {
        $notes = trim($notes);

        return Database::transaction($this->pdo, function () use ($claimId, $moderatorId, $outcome, $penalty, $notes, $metOn): bool {
            [$claim, $booking] = $this->mediated($claimId, $moderatorId);
            $errors = self::resolutionErrors(
                $outcome,
                $penalty,
                $notes,
                $metOn,
                (int) $booking['declared_value'],
                substr((string) $claim['created_at'], 0, 10),
                date('Y-m-d')
            );

            if ($errors !== []) {
                throw new ValidationException($errors);
            }

            $resolution = ['outcome' => $outcome, 'penalty' => $penalty, 'notes' => $notes, 'met_on' => $metOn];
            $amending   = $claim['resolution_id'] !== null;

            if ($amending) {
                $this->requireUnsigned($claim);
                $this->resolutions->amend((int) $claim['resolution_id'], $moderatorId, $resolution);
            } else {
                $this->resolutions->record($claimId, $moderatorId, $resolution);
            }

            $this->events->record(
                $claimId,
                $moderatorId,
                $amending ? 'resolution_amended' : 'resolution_recorded',
                sprintf('%s, %s pts. %s', self::OUTCOMES[$outcome], number_format($penalty), $notes)
            );
            $this->tell($booking, ['lender', 'borrower'], $moderatorId, 'case_resolution', [
                'title'  => ($amending ? 'Resolution changed: ' : 'Resolution to sign: ') . $booking['item_title'],
                'detail' => sprintf('%s, %s pts. Read it and sign, or raise a dispute.', self::OUTCOMES[$outcome], number_format($penalty)),
                'icon'   => 'handshake',
            ]);

            return $amending;
        });
    }

    /**
     * Take an unsigned resolution back; the case returns to mediation.
     *
     * @throws ValidationException|RecordNotFoundException|AccessDeniedException
     */
    public function withdrawResolution(int $claimId, int $moderatorId): void
    {
        Database::transaction($this->pdo, function () use ($claimId, $moderatorId): void {
            [$claim, $booking] = $this->mediated($claimId, $moderatorId);

            if ($claim['resolution_id'] === null) {
                throw ValidationException::field('form', 'There is no resolution to withdraw.');
            }

            $this->requireUnsigned($claim);

            if (!$this->resolutions->withdraw((int) $claim['resolution_id'])) {
                throw ValidationException::field('form', 'This resolution can no longer be withdrawn.');
            }

            $this->events->record($claimId, $moderatorId, 'resolution_withdrawn');
            $this->tell($booking, ['lender', 'borrower'], $moderatorId, 'case_resolution', [
                'title'  => 'Resolution withdrawn: ' . $booking['item_title'],
                'detail' => 'There is nothing to sign for now. Your moderator will record a new outcome.',
                'icon'   => 'info',
            ]);
        });
    }

    // ── Asking and escalating ───────────────────────────────────────────────

    /**
     * Ask one or both members to bring something to the meeting.
     *
     * @throws ValidationException|RecordNotFoundException|AccessDeniedException
     */
    public function requestInfo(int $claimId, int $moderatorId, string $audience, string $question): void
    {
        $question = trim($question);

        if (!isset(self::AUDIENCES[$audience])) {
            throw ValidationException::field('audience', 'Choose who to ask.');
        }

        if (!Validator::hasLetters($question) || mb_strlen($question) > self::QUESTION_MAX) {
            throw ValidationException::field('question', sprintf('Write what you need in up to %d characters.', self::QUESTION_MAX));
        }

        Database::transaction($this->pdo, function () use ($claimId, $moderatorId, $audience, $question): void {
            [, $booking] = $this->mediated($claimId, $moderatorId);
            $this->events->record($claimId, $moderatorId, 'info_requested', self::AUDIENCES[$audience] . ': ' . $question);
            $this->tell($booking, $audience === 'both' ? ['lender', 'borrower'] : [$audience], $moderatorId, 'case_info_requested', [
                'title'  => 'Your moderator needs more information: ' . $booking['item_title'],
                'detail' => $question,
                'icon'   => 'info',
            ]);
        });
    }

    /**
     * Hand the case to the Admin, whose ruling is final.
     *
     * @throws ValidationException|RecordNotFoundException|AccessDeniedException
     */
    public function escalate(int $claimId, int $moderatorId, string $reason): void
    {
        $reason = trim($reason);

        if (!Validator::hasLetters($reason) || mb_strlen($reason) > self::REASON_MAX) {
            throw ValidationException::field('reason', sprintf('Give the Admin a reason of up to %d characters.', self::REASON_MAX));
        }

        Database::transaction($this->pdo, function () use ($claimId, $moderatorId, $reason): void {
            [$claim, $booking] = $this->inOwnDivision($claimId, $moderatorId);
            $block = self::escalationBlock(
                (string) $claim['status'],
                self::isParty($booking, $moderatorId),
                $claim['met_at'] === null ? null : (string) $claim['met_at'],
                new DateTimeImmutable()
            );

            if ($block !== '') {
                throw ValidationException::field('reason', $block);
            }

            if (!$this->claims->move($claimId, 'pending_moderator', 'escalated')
                || !$this->bookings->move((int) $booking['id'], 'pending_moderator', 'escalated')) {
                throw ValidationException::field('reason', 'This case changed while you were deciding. Reload and try again.');
            }

            $disputeId = $this->disputes->open((int) $booking['id'], $claimId, $moderatorId, $reason);
            $this->events->record($claimId, $moderatorId, 'escalated', $reason);

            foreach ($this->users->idsInRole('admin') as $admin) {
                $this->notifications->push($admin, 'dispute_opened', [
                    'title'  => 'Case escalated: ' . $booking['item_title'],
                    'detail' => $reason,
                    'icon'   => 'alert-triangle',
                    'href'   => '/admin/disputes/' . $disputeId,
                ]);
            }

            $this->tell($booking, ['lender', 'borrower'], $moderatorId, 'dispute_opened', [
                'title'  => 'Case sent to the Admin: ' . $booking['item_title'],
                'detail' => 'The Admin will review the claim and make the final ruling.',
                'icon'   => 'alert-triangle',
            ]);
        });
    }

    // ── Plumbing ────────────────────────────────────────────────────────────

    /**
     * The claim and its booking, row-locked claim first like every member
     * action, and only when they belong to this moderator's division.
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function inOwnDivision(int $claimId, int $moderatorId): array
    {
        $division = $this->divisions->moderatedByOrFail($moderatorId);
        $claim    = $this->claims->lockForUpdate($claimId) ?? throw new RecordNotFoundException('No such case.');
        $booking  = $this->bookings->lockForUpdate((int) $claim['booking_id']);

        if ($booking === null || (int) $booking['gn_division_id'] !== $division) {
            throw new RecordNotFoundException('No such case in your division.');
        }

        return [$claim, $booking];
    }

    /**
     * A case this moderator may mediate now.
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function mediated(int $claimId, int $moderatorId): array
    {
        [$claim, $booking] = $this->inOwnDivision($claimId, $moderatorId);

        if (self::isParty($booking, $moderatorId)) {
            throw ValidationException::field('form', 'You are a party to this case, so you cannot mediate it. Escalate it to the Admin.');
        }

        if ($claim['status'] !== 'pending_moderator' || $booking['status'] !== 'pending_moderator') {
            throw ValidationException::field('form', 'This case is not waiting for a moderator’s decision.');
        }

        return [$claim, $booking];
    }

    /** @param array<string, mixed> $claim */
    private function requireUnsigned(array $claim): void
    {
        if ($claim['lender_signoff_at'] !== null || $claim['borrower_signoff_at'] !== null) {
            throw ValidationException::field('form', 'A member has already signed this resolution, so it can no longer be changed.');
        }
    }

    /**
     * @param array<string, mixed>                              $booking
     * @param list<string>                                      $sides
     * @param array{title:string, detail:string, icon:string}   $payload
     */
    private function tell(array $booking, array $sides, int $moderatorId, string $type, array $payload): void
    {
        foreach ($sides as $side) {
            $memberId = (int) $booking[$side . '_id'];

            if ($memberId !== $moderatorId) {
                $this->notifications->push($memberId, $type, $payload + [
                    'href'       => '/bookings/' . (int) $booking['id'] . '#claim',
                    'booking_id' => (int) $booking['id'],
                ]);
            }
        }
    }
}
