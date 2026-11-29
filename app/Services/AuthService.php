<?php

declare(strict_types=1);

/**
 * Sign-in rules: who a typed identifier belongs to, whether the password
 * matches, and whether that account is allowed in yet.
 *
 * Everything here is a business decision, so none of it sits in the controller
 * (Rules/CONVENTIONS.md §6). The service reads no superglobals and starts no
 * session — it is handed two strings and returns the account row, or refuses.
 */
final class AuthService
{
    /**
     * A real bcrypt hash of a random string, matched to the cost the seeded
     * accounts use. An unknown identifier is still verified against it so a
     * wrong identifier and a wrong password take the same time to refuse (§7).
     */
    private const ABSENT_ACCOUNT_HASH = '$2y$10$S.UjDRRMER1LfC7iFEErY.DmuxwBXu4TBl.TEwVm9xwqCdaZ6T6PO';

    /** The throttle scope for sign-in attempts. */
    public const SCOPE = 'login';

    public function __construct(private User $users, private LoginThrottle $throttle)
    {
    }

    /**
     * Verify one login attempt.
     *
     * @param string $identifier email address or mobile number, as typed
     * @param string $password   as typed — never trimmed, never logged
     * @param string $ip         the client address, for throttling
     *
     * @throws ValidationException when the pair does not match an account that
     *                             may sign in. The message is keyed to 'form'
     *                             because it belongs to the attempt, not to one
     *                             field.
     *
     * @return array<string, mixed> id, full_name, status, role_code and the
     *                              home membership's status
     */
    public function authenticate(string $identifier, string $password, string $ip): array
    {
        // Refused before the password is even checked, so a locked-out guesser
        // learns nothing from continuing (§21.1).
        if ($this->throttle->isBlocked(self::SCOPE, $identifier, $ip)) {
            throw ValidationException::field('form', LoginThrottle::refusal());
        }

        $account = $this->lookup($identifier);

        if ($account === null || !password_verify($password, (string) $account['password_hash'])) {
            // Same refusal either way: which half was wrong is not the
            // attacker's business, and neither is whether the account exists.
            password_verify($password, self::ABSENT_ACCOUNT_HASH);
            $this->throttle->record(self::SCOPE, $identifier, $ip, false);

            throw ValidationException::field(
                'form',
                'That email or mobile number and password do not match an account.'
            );
        }

        // The password has now proved this is the account holder. One whose
        // moderator is waiting on them is shown the question instead of a
        // refusal — the account itself stays pending and gets no session.
        if (self::mayAnswerInfoRequest($account)) {
            $this->throttle->record(self::SCOPE, $identifier, $ip, true);

            throw new InfoRequestedException((int) $account['id']);
        }

        // Naming the real obstacle tells them something they are entitled to know.
        $refusal = $this->refusalFor(
            (string) $account['status'],
            $account['membership_status'] === null ? null : (string) $account['membership_status']
        );

        if ($refusal !== null) {
            throw ValidationException::field('form', $refusal);
        }

        $this->throttle->record(self::SCOPE, $identifier, $ip, true);

        // A hash made at an older cost is upgraded while the plain password
        // is briefly in hand, so the stored hashes keep pace with PHP.
        if (password_needs_rehash((string) $account['password_hash'], PASSWORD_DEFAULT)) {
            $this->users->rehashPassword((int) $account['id'], PasswordPolicy::hash($password));
        }

        unset($account['password_hash']);

        return $account;
    }

    /**
     * A pending account whose pending home application has an unanswered
     * request for more information. Every other shape of account — active,
     * rejected, suspended, or pending with nothing asked — is not.
     *
     * @param array<string, mixed> $account a login row
     */
    public static function mayAnswerInfoRequest(array $account): bool
    {
        return ($account['status'] ?? null) === 'pending'
            && ($account['membership_status'] ?? null) === 'pending'
            && UserDivision::awaitingApplicant($account);
    }

    /**
     * An identifier holding '@' is an email address; anything else is treated
     * as a mobile number and reduced to digits.
     *
     * @return array<string, mixed>|null
     */
    private function lookup(string $identifier): ?array
    {
        if (str_contains($identifier, '@')) {
            return $this->users->findForLoginByEmail($identifier);
        }

        $digits = RegistrationService::phoneDigits($identifier);

        if (strlen($digits) < RegistrationService::PHONE_DIGITS) {
            return null;
        }

        return $this->users->findForLoginByPhone($digits);
    }

    /**
     * Why this account may not sign in, or null when it may. Fail closed: an
     * unrecognised status is refused rather than waved through (§8).
     *
     * The membership is consulted first because it is the more specific
     * answer: a rejected applicant and an unreviewed one are both 'pending'
     * accounts, and telling the first to keep waiting would be false.
     *
     * @param string|null $membership the home membership's status, or null for
     *                                a staff account that holds no division
     */
    private function refusalFor(string $status, ?string $membership): ?string
    {
        if ($membership === 'rejected') {
            return 'Your application was not approved. Speak with the Admin or your division moderator '
                 . 'for next steps.';
        }

        return match ($status) {
            'active'    => null,
            'pending'   => 'Your division has not verified this account yet. '
                         . 'The Admin or moderator must finish the review before you can sign in.',
            'suspended' => 'This account is suspended. Your division moderator can tell you what happens next.',
            default     => 'This account has been closed.',
        };
    }
}
