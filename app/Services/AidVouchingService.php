<?php

declare(strict_types=1);

/**
 * The moderator's side of an aid request (Plan 4.4, §12.2–12.3): vouch with a
 * comment, reject with a reason, or ask the member a question first. A vouch
 * can be reworded or withdrawn until the Sponsor Liaison acts on it.
 *
 * Nobody vouches for themselves or for their own household, and every vouch
 * needs the conflict-of-interest declaration. No points move here.
 */
final class AidVouchingService
{
    public const COMMENT_MAX  = 500;
    public const REASON_MAX   = 255;

    /** Days the moderator has to answer a request (§12.2 step 2). */
    public const ANSWER_DAYS = 5;

    public function __construct(
        private PDO $pdo,
        private AidGrant $grants,
        private GnDivision $divisions,
        private User $users,
        private Notification $notifications
    ) {
    }

    /**
     * Why this moderator may not decide this request, or '' when they may.
     * Addresses match whatever their spacing, punctuation and capitals.
     *
     * @param array<string, mixed> $grant needs member_id, member_address, moderator_address
     */
    public static function conflict(array $grant, int $moderatorId): string
    {
        if ((int) $grant['member_id'] === $moderatorId) {
            return 'This is your own request, so you cannot decide it.';
        }

        $member = self::plainAddress((string) $grant['member_address']);

        return $member !== '' && $member === self::plainAddress((string) $grant['moderator_address'])
            ? 'This member lives at your address. You cannot decide a request from your own household.'
            : '';
    }

    /** Whether a request still waits for the moderator: new, or asked a question before any vouch. */
    public static function isAwaiting(array $grant): bool
    {
        return $grant['status'] === 'requested' || ($grant['status'] === 'info_requested' && $grant['vouched_at'] === null);
    }

    /** Whether the vouch can still change: the Sponsor Liaison has not acted on it. */
    public static function canChangeVouch(array $grant): bool
    {
        return $grant['status'] === 'vouched' && $grant['liaison_id'] === null;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws RecordNotFoundException|AccessDeniedException
     */
    public function find(int $grantId, int $moderatorId): array
    {
        return $this->grants->findInDivision($grantId, $this->divisions->moderatedByOrFail($moderatorId))
            ?? throw new RecordNotFoundException('No such request in your division.');
    }

    /** @throws ValidationException|RecordNotFoundException|AccessDeniedException */
    public function vouch(int $grantId, int $moderatorId, string $comment, bool $declared): void
    {
        $comment = $this->text($comment, 'comment', self::COMMENT_MAX, 'Say why you vouch for this request');

        if (!$declared) {
            throw ValidationException::field('declaration', 'Confirm that this member is not from your household or family.');
        }

        Database::transaction($this->pdo, function () use ($grantId, $moderatorId, $comment): void {
            $grant = $this->decidable($grantId, $moderatorId);

            if ($grant['status'] !== 'requested') {
                throw ValidationException::field('form', 'Wait for the member’s answer before you vouch.');
            }

            $this->saved($this->grants->vouch($grantId, $moderatorId, $comment));
            $this->tellMember($grant, 'aid_grant_vouched', 'Your moderator vouched for your aid request', 'The Sponsor Liaison will review it next.');

            foreach ($this->users->idsInRole('sponsor_liaison') as $liaison) {
                $this->notifications->push($liaison, 'aid_grant_vouched', [
                    'title'  => 'Vouched aid request: ' . $grant['member_name'],
                    'detail' => number_format((int) $grant['requested_amount']) . ' pts · ' . $grant['purpose'],
                    'icon'   => 'heart',
                    'href'   => '/sponsor-liaison/aid-grants/' . $grantId,
                ]);
            }
        });
    }

    /** @throws ValidationException|RecordNotFoundException|AccessDeniedException */
    public function reject(int $grantId, int $moderatorId, string $reason): void
    {
        $reason = $this->text($reason, 'reason', self::REASON_MAX, 'Give the member a reason');

        Database::transaction($this->pdo, function () use ($grantId, $moderatorId, $reason): void {
            $grant = $this->decidable($grantId, $moderatorId);
            $this->saved($this->grants->rejectByModerator($grantId, $moderatorId, $reason));
            $this->tellMember($grant, 'aid_grant_rejected', 'Your aid request was not approved', $reason);
        });
    }

    /** @throws ValidationException|RecordNotFoundException|AccessDeniedException */
    public function ask(int $grantId, int $moderatorId, string $question): void
    {
        $question = $this->text($question, 'question', self::REASON_MAX, 'Write your question');

        Database::transaction($this->pdo, function () use ($grantId, $moderatorId, $question): void {
            $grant = $this->decidable($grantId, $moderatorId);
            $this->saved($this->grants->askBeforeVouch($grantId, $question));
            $this->tellMember($grant, 'aid_grant_question', 'Your moderator has a question about your aid request', $question);
        });
    }

    /** @throws ValidationException|RecordNotFoundException|AccessDeniedException */
    public function amend(int $grantId, int $moderatorId, string $comment): void
    {
        $comment = $this->text($comment, 'comment', self::COMMENT_MAX, 'Say why you vouch for this request');

        Database::transaction($this->pdo, function () use ($grantId, $moderatorId, $comment): void {
            $this->changeable($grantId, $moderatorId);
            $this->grants->amendVouch($grantId, $comment);
        });
    }

    /** @throws ValidationException|RecordNotFoundException|AccessDeniedException */
    public function withdraw(int $grantId, int $moderatorId): void
    {
        Database::transaction($this->pdo, function () use ($grantId, $moderatorId): void {
            $grant = $this->changeable($grantId, $moderatorId);
            $this->saved($this->grants->withdrawVouch($grantId));
            $this->tellMember($grant, 'aid_grant_question', 'Your moderator withdrew their vouch', 'Your request is waiting for the moderator again.');
        });
    }

    private static function plainAddress(string $address): string
    {
        return (string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', '', mb_strtolower($address));
    }

    /** @return array<string, mixed> */
    private function decidable(int $grantId, int $moderatorId): array
    {
        $grant = $this->locked($grantId, $moderatorId);

        if (!self::isAwaiting($grant)) {
            throw ValidationException::field('form', 'This request has already been decided or withdrawn.');
        }

        return $grant;
    }

    /** @return array<string, mixed> */
    private function changeable(int $grantId, int $moderatorId): array
    {
        $grant = $this->locked($grantId, $moderatorId);

        if (!self::canChangeVouch($grant)) {
            throw ValidationException::field('form', 'The Sponsor Liaison has already acted on this vouch, so it can no longer be changed.');
        }

        return $grant;
    }

    /** @return array<string, mixed> */
    private function locked(int $grantId, int $moderatorId): array
    {
        $division = $this->divisions->moderatedByOrFail($moderatorId);

        if (!$this->grants->lockInDivision($grantId, $division)) {
            throw new RecordNotFoundException('No such request in your division.');
        }

        $grant    = $this->find($grantId, $moderatorId);
        $conflict = self::conflict($grant, $moderatorId);

        if ($conflict !== '') {
            throw ValidationException::field('form', $conflict);
        }

        return $grant;
    }

    private function saved(bool $changed): void
    {
        if (!$changed) {
            throw ValidationException::field('form', 'This request changed while you were deciding. Reload and try again.');
        }
    }

    private function text(string $value, string $field, int $max, string $prompt): string
    {
        $value = trim($value);

        if (!Validator::hasLetters($value) || mb_strlen($value) > $max) {
            throw ValidationException::field($field, sprintf('%s in up to %d characters.', $prompt, $max));
        }

        return $value;
    }

    /** @param array<string, mixed> $grant */
    private function tellMember(array $grant, string $type, string $title, string $detail): void
    {
        $this->notifications->push((int) $grant['member_id'], $type, [
            'title'  => $title,
            'detail' => $detail,
            'icon'   => 'heart',
            'href'   => '/aid-grants/' . (int) $grant['id'],
        ]);
    }
}
