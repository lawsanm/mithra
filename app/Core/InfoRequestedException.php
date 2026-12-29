<?php

declare(strict_types=1);

/**
 * A pending applicant proved their password, and their moderator is waiting
 * on them for more information (Plan §18.1).
 *
 * The account still may not sign in, so AuthService refuses it. This refusal
 * carries the account id so AuthController can open the one page such an
 * applicant may use — the answer page — and nothing else.
 */
final class InfoRequestedException extends RuntimeException
{
    public function __construct(public readonly int $userId)
    {
        parent::__construct('The moderator asked this applicant for more information.');
    }
}
