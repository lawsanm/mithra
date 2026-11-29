<?php

declare(strict_types=1);

/**
 * The applicant's half of "Request more info" (Plan §18.1, §6.5).
 *
 * The moderator's question is asked in VerificationService::requestInfo().
 * Here the applicant answers it: an optional note, and fresh copies of
 * whichever documents the moderator asked about. The application then goes
 * back to the moderator's queue, still pending, and the moderator is told.
 *
 * A home applicant answers from the restricted page the sign-in screen sends
 * them to, because a pending account has no session (AuthService). A
 * temporary member answers from their temporary-community page.
 *
 * Replaced documents are kept on disk, as an approved address change keeps
 * the old proof: the row is the record of which file counts.
 */
final class VerificationReplyService
{
    public function __construct(
        private PDO $pdo,
        private User $users,
        private UserDivision $memberships,
        private Notification $notifications,
        private PhotoStore $documents
    ) {
    }

    /**
     * The question a pending home applicant still has to answer, if any.
     *
     * @return array<string, mixed>|null
     */
    public function openHomeRequest(int $userId): ?array
    {
        return $this->memberships->openInfoRequest($userId, 'home');
    }

    /**
     * @return array<string, mixed>|null
     */
    public function openTemporaryRequest(int $userId): ?array
    {
        return $this->memberships->openInfoRequest($userId, 'temporary');
    }

    /**
     * A home applicant's answer: a note, a new NIC photograph, a new proof of
     * address, or any mix — but not nothing.
     *
     * @param array{nic_photo: list<array<string, mixed>>, address_proof: list<array<string, mixed>>} $uploads
     *
     * @throws ValidationException
     */
    public function answerHome(int $userId, string $reply, array $uploads): void
    {
        $request = $this->openHomeRequest($userId) ?? throw $this->nothingOpen();

        $this->answer($request, $reply, [
            'nic_photo'     => $uploads['nic_photo'] ?? [],
            'address_proof' => $uploads['address_proof'] ?? [],
        ], function (array $stored, ?string $note) use ($request, $userId): void {
            if (isset($stored['nic_photo']) && !$this->users->replaceNicPhoto($userId, $stored['nic_photo'])) {
                throw $this->nothingOpen();
            }

            $this->recordAnswer($request, $note, isset($stored['address_proof']) ? ['proof_file_path' => $stored['address_proof']] : []);
        });
    }

    /**
     * A temporary member's answer: a note and/or a new proof of stay. For an
     * extension the new file replaces the fresh proof sent with it.
     *
     * @param list<array<string, mixed>> $uploads
     *
     * @throws ValidationException
     */
    public function answerTemporary(int $userId, string $reply, array $uploads): void
    {
        $request = $this->openTemporaryRequest($userId) ?? throw $this->nothingOpen();
        $column  = VerificationService::isExtension($request) ? 'renewal_proof_path' : 'proof_file_path';

        $this->answer($request, $reply, ['proof' => $uploads], function (array $stored, ?string $note) use ($request, $column): void {
            $this->recordAnswer($request, $note, isset($stored['proof']) ? [$column => $stored['proof']] : []);
        });
    }

    /**
     * Validate, store the chosen files, run the write in one transaction, and
     * tell the moderator. New files are removed again if the write fails.
     *
     * @param array<string, mixed>                       $request
     * @param array<string, list<array<string, mixed>>>  $uploads field => the request's files
     * @param callable(array<string, string>, ?string): void $write receives field => stored path, and the note
     *
     * @throws ValidationException
     */
    private function answer(array $request, string $reply, array $uploads, callable $write): void
    {
        $reply  = trim($reply);
        $chosen = array_map(static fn (array $files): array => PhotoStore::chosen($files), $uploads);
        $errors = [];

        if (mb_strlen($reply) > VerificationService::INFO_NOTE_MAX) {
            $errors['info_reply'] = sprintf('Keep your note to %d characters.', VerificationService::INFO_NOTE_MAX);
        }

        foreach ($chosen as $field => $files) {
            if (count($files) > 1) {
                $errors[$field] = 'Choose one file here.';
            }
        }

        if ($errors === [] && $reply === '' && array_filter($chosen) === []) {
            $errors['form'] = 'Add a note or a document — the moderator is waiting on one of them.';
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $stored = [];

        try {
            foreach ($chosen as $field => $files) {
                if ($files !== []) {
                    $stored[$field] = $this->documents->storeMany($files, RegistrationService::DOCUMENT_FOLDER, $field, 1)[0];
                }
            }
        } catch (ValidationException $exception) {
            $this->documents->delete(...array_values($stored));

            throw $exception;
        }

        Database::transaction(
            $this->pdo,
            fn () => $write($stored, $reply === '' ? null : $reply),
            fn () => $this->documents->delete(...array_values($stored))
        );

        $this->notifyModerator($request, $reply, array_keys($stored));
    }

    /**
     * @param array<string, mixed>  $request
     * @param array<string, string> $documents column => new path
     */
    private function recordAnswer(array $request, ?string $note, array $documents): void
    {
        if (!$this->memberships->answerInfo((int) $request['id'], $note, $documents)) {
            throw $this->nothingOpen();
        }
    }

    /**
     * @param array<string, mixed> $request
     * @param list<string>         $fields which documents were replaced
     */
    private function notifyModerator(array $request, string $reply, array $fields): void
    {
        if ($request['moderator_id'] === null) {
            return;
        }

        $labels = [
            'nic_photo'     => 'a new NIC photograph',
            'address_proof' => 'a new proof of address',
            'proof'         => 'new proof of stay',
        ];
        $sent = array_map(static fn (string $field): string => $labels[$field], $fields);

        if ($reply !== '') {
            $sent[] = 'a note';
        }

        $this->notifications->push((int) $request['moderator_id'], 'verification_info_replied', [
            'title'  => $request['full_name'] . ' answered your request for more information',
            'detail' => 'They sent ' . implode(' and ', $sent) . '. The application is back in your queue.',
            'icon'   => 'users',
            'href'   => '/moderator/verifications/' . (int) $request['id'],
        ]);
    }

    private function nothingOpen(): ValidationException
    {
        return ValidationException::field('form', 'Nothing is waiting for your answer — the moderator may already have decided.');
    }
}
