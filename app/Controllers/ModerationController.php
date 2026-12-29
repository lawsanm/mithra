<?php

declare(strict_types=1);

/**
 * The moderator's verification queue — the decision that turns a pending
 * registration into an account that can sign in (Plan §18.1).
 *
 * Each action reads validated input, calls one service method, then renders a
 * view or redirects. Which applications this moderator may see and decide is a
 * business rule, so it lives in VerificationService, not here (§6).
 *
 * Home applications, temporary-community applications and their extension
 * requests share the queue (Plan §6.5). "Request more info" keeps the
 * application waiting and records the question; the applicant answers it from
 * the sign-in screen (home) or their temporary-community page.
 */
final class ModerationController extends Controller
{
    private VerificationService $verifications;

    public function __construct(PDO $pdo)
    {
        parent::__construct($pdo);

        $this->verifications = new VerificationService(
            $pdo,
            new User($pdo),
            new UserDivision($pdo),
            new GnDivision($pdo),
            new Wallet($pdo),
            self::ledgerService($pdo),
            new Notification($pdo)
        );
    }

    /**
     * GET /moderator/verifications.
     */
    public function index(): void
    {
        $filter = $this->filter($this->queryValue('status'));

        try {
            $rows    = $this->verifications->queue($this->userId(), $filter);
            $pending = $this->verifications->pendingCount($this->userId());
        } catch (AccessDeniedException $exception) {
            $this->notice(403, 'No queue here', 'This account does not moderate a division.');

            return;
        }

        $this->render('moderator/verifications/index', [
            'filters'       => $this->filterPills($filter),
            'filterSummary' => $pending . ' pending',
            'verifications' => array_map(fn (array $row): array => $this->queueRow($row), $rows),
        ]);
    }

    /**
     * GET /moderator/verifications/{id}.
     */
    public function show(int $id): void
    {
        try {
            $application = $this->verifications->review($id, $this->userId());
        } catch (RecordNotFoundException | AccessDeniedException $exception) {
            $this->renderException($exception);

            return;
        }

        $this->renderShow($application, [], '', $this->queryValue('ask') === '1');
    }

    /**
     * The detail screen. After a refused request for more information the
     * dialog comes back open with what was typed (§11: forms re-render).
     *
     * @param array<string, mixed>  $application
     * @param array<string, string> $infoErrors
     */
    private function renderShow(array $application, array $infoErrors = [], string $infoNote = '', bool $openInfo = false): void
    {
        if ($infoErrors !== []) {
            http_response_code(422);
        }

        $this->render('moderator/verifications/show', [
            'kind'      => $this->kindOf($application),
            'applicant' => [
                'initials'     => User::initials((string) $application['full_name']),
                'name'         => (string) $application['full_name'],
                'status'       => $this->badgeFor($this->displayState($application)),
                'status_label' => $this->labelFor($this->displayState($application)),
                'submitted'    => $this->submittedLine($application),
            ],
            'infoRequest' => $this->infoRequestView($application),
            'noteMax'     => VerificationService::INFO_NOTE_MAX,
            'infoErrors'  => $infoErrors,
            'infoNote'    => $infoNote,
            'openInfo'    => $openInfo,
            'facts'     => $this->facts($application),
            'documents' => $this->documents($application),
            'decided'  => $this->stateOf($application) !== 'pending',
            'recordId' => (int) $application['id'],
        ]);
    }

    /**
     * POST /moderator/verifications/{id}/approve.
     */
    public function approve(int $id): void
    {
        try {
            $kind = $this->kindOf($this->verifications->review($id, $this->userId()));
        } catch (RecordNotFoundException | AccessDeniedException $exception) {
            $this->renderException($exception);

            return;
        }

        $this->decide(
            $id,
            fn (int $moderatorId): string => $this->verifications->approve($id, $moderatorId),
            match ($kind) {
                'Temporary community' => '%s can now take part here as a temporary member.',
                'Temporary extension' => "%s's temporary membership was extended.",
                default               => '%s is now a verified member and can sign in.',
            }
        );
    }

    /**
     * POST /moderator/verifications/{id}/reject.
     */
    public function reject(int $id): void
    {
        $reason = is_string($_POST['reason'] ?? null) ? $_POST['reason'] : null;

        $this->decide(
            $id,
            fn (int $moderatorId): string => $this->verifications->reject($id, $moderatorId, $reason),
            "%s's request was rejected."
        );
    }

    /**
     * POST /moderator/verifications/{id}/request-info — ask the applicant for
     * more, from the dialog on the detail screen.
     */
    public function requestInfo(int $id): void
    {
        $note = $this->posted('info_note');

        try {
            $application = $this->verifications->requestInfo($id, $this->userId(), $note);
        } catch (ValidationException $exception) {
            $errors = $exception->errors();

            if (isset($errors['info_note'])) {
                // The note itself was refused, so the application is readable.
                $this->renderShow($this->verifications->review($id, $this->userId()), $errors, $note);

                return;
            }

            $this->flash(implode(' ', $errors), 'error');
            $this->redirect('/moderator/verifications/' . $id);

            return;
        } catch (RecordNotFoundException | AccessDeniedException $exception) {
            $this->renderException($exception);

            return;
        }

        $told = $application['membership_type'] === 'temporary'
            ? 'They have been notified in Mithra.'
            : $this->emailHomeApplicant($application, trim($note));

        $this->flash(sprintf('More information requested from %s. %s', (string) $application['full_name'], $told));
        $this->redirect('/moderator/verifications/' . $id);
    }

    // ── Plumbing ────────────────────────────────────────────────────────────

    /**
     * A pending home applicant cannot see in-app notifications, so the question
     * goes by email with a link to sign in and answer it.
     *
     * @param array<string, mixed> $application
     *
     * @return string what to tell the moderator about delivery
     */
    private function emailHomeApplicant(array $application, string $note): string
    {
        $email = (string) ($application['email'] ?? '');
        $base  = rtrim((string) Config::get('app.url', ''), '/');

        if ($base === '' && Config::get('app.env', 'production') === 'local') {
            $base = 'http://' . (string) ($_SERVER['HTTP_HOST'] ?? 'localhost') . base_url();
        }

        $sent = $email !== '' && $base !== '' && Mailer::fromConfig()->send(
            $email,
            'Your Mithra moderator needs more information',
            "Hello {$application['full_name']},\n\nYour {$application['division_name']} moderator needs a little more "
            . "before approving your application:\n\n{$note}\n\nSign in at {$base}/login with the email or mobile number "
            . "and password you registered with to answer.\n"
        );

        return $sent
            ? 'They have been emailed and can answer when they sign in.'
            : 'No email could be sent, so let them know — they can answer when they sign in.';
    }

    /**
     * The open or answered question on this application, for the detail
     * screen, or null when none was asked.
     *
     * @param array<string, mixed> $application
     *
     * @return array<string, mixed>|null
     */
    private function infoRequestView(array $application): ?array
    {
        if ($application['info_requested_at'] === null) {
            return null;
        }

        return [
            'awaiting'   => UserDivision::awaitingApplicant($application),
            'note'       => (string) $application['info_request_note'],
            'asked_on'   => date('j M Y', strtotime((string) $application['info_requested_at'])),
            'replied_on' => $application['info_replied_at'] === null ? '' : date('j M Y', strtotime((string) $application['info_replied_at'])),
            'reply'      => (string) ($application['info_reply'] ?? ''),
        ];
    }

    /**
     * Both decisions differ only in the service call and the sentence they
     * leave behind; everything else — refusal handling, flash, redirect — is
     * identical.
     *
     * @param callable(int): string $decision
     */
    private function decide(int $id, callable $decision, string $message): void
    {
        try {
            $this->flash(sprintf($message, $decision($this->userId())));
        } catch (ValidationException $exception) {
            $this->flash(implode(' ', $exception->errors()), 'error');
            $this->redirect('/moderator/verifications/' . $id);

            return;
        } catch (RecordNotFoundException | AccessDeniedException $exception) {
            $this->renderException($exception);

            return;
        }

        $this->redirect('/moderator/verifications');
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, string>
     */
    private function queueRow(array $row): array
    {
        return [
            'name'         => (string) $row['full_name'],
            'meta'         => sprintf(
                '%s  ·  NIC %s  ·  %s  ·  applied %s',
                $this->kindOf($row),
                (string) $row['nic'],
                (string) $row['division_name'],
                date('j M Y', strtotime((string) $row['created_at']))
            ),
            'status'       => $this->badgeFor($this->displayState($row)),
            'status_label' => $this->labelFor($this->displayState($row)),
            'href'         => base_url() . '/moderator/verifications/' . (string) $row['id'],
        ];
    }

    /**
     * @param array<string, mixed> $application
     *
     * @return list<array{label: string, value: string}>
     */
    private function facts(array $application): array
    {
        return [
            ['label' => 'GN division',     'value' => (string) $application['division_name']],
            ['label' => 'Membership type', 'value' => $this->kindOf($application)],
            ['label' => 'Proof of stay',   'value' => (string) (CommunityService::PROOF_TYPES[$application['proof_type'] ?? ''] ?? ($application['membership_type'] === 'home' ? 'Proof of address' : '—'))],
            ['label' => 'Expires',         'value' => empty($application['expires_at']) ? '—' : date('j M Y', strtotime((string) $application['expires_at']))],
            ['label' => 'NIC',             'value' => (string) $application['nic']],
            ['label' => 'Address',         'value' => (string) $application['address']],
            ['label' => 'Mobile',          'value' => (string) $application['phone']],
            ['label' => 'Email',           'value' => (string) ($application['email'] ?? '') ?: '—'],
        ];
    }

    /**
     * The applicant's uploads, as proxy URLs — the files themselves live
     * outside the web root (§7.5).
     *
     * @param array<string, mixed> $application
     *
     * @return list<array{label: string, url: string}>
     */
    private function documents(array $application): array
    {
        $documents = [];

        $proofLabel = $application['membership_type'] === 'home' ? 'Proof of address' : 'Proof of stay';

        foreach (['nic_photo_path' => 'NIC photograph', 'proof_file_path' => $proofLabel, 'renewal_proof_path' => 'Fresh proof for the extension'] as $column => $label) {
            if (($application[$column] ?? null) !== null) {
                $documents[] = [
                    'label' => $label,
                    'url'   => photo_url((string) $application[$column]),
                ];
            }
        }

        return $documents;
    }

    /**
     * @param array<string, mixed> $application
     */
    private function submittedLine(array $application): string
    {
        $applied = $this->kindOf($application) . ' application  ·  applied '
            . date('j M Y', strtotime((string) $application['created_at']));

        if ($this->stateOf($application) === 'pending' || $application['verified_at'] === null) {
            return $applied;
        }

        return $applied . '  ·  decided ' . date('j M Y', strtotime((string) $application['verified_at']))
            . ($application['decided_by_name'] === null ? '' : ' by ' . (string) $application['decided_by_name']);
    }

    /**
     * @return list<array{label: string, state: string, active: bool}>
     */
    private function filterPills(string $active): array
    {
        $labels = ['' => 'All', 'pending' => 'Pending', 'temporary' => 'Temporary', 'active' => 'Approved', 'rejected' => 'Rejected'];
        $pills  = [];

        foreach ($labels as $state => $label) {
            $pills[] = ['label' => $label, 'state' => $state, 'active' => $state === $active];
        }

        return $pills;
    }

    private function filter(string $requested): string
    {
        return in_array($requested, VerificationService::FILTERS, true) ? $requested : '';
    }

    /**
     * What the moderator is deciding: a home application, a temporary one, or
     * an extension of a temporary one.
     *
     * @param array<string, mixed> $row
     */
    private function kindOf(array $row): string
    {
        if (($row['membership_type'] ?? 'home') === 'home') {
            return 'Home community';
        }

        return $row['status'] !== 'pending' && ($row['renewal_requested_at'] ?? null) !== null
            ? 'Temporary extension'
            : 'Temporary community';
    }

    /**
     * An extension request waits on a live row, so it reads as pending.
     *
     * @param array<string, mixed> $row
     */
    private function stateOf(array $row): string
    {
        return ($row['renewal_requested_at'] ?? null) !== null ? 'pending' : (string) $row['status'];
    }

    /**
     * What the badge says: a waiting application whose moderator asked for
     * more reads as such until the applicant answers.
     *
     * @param array<string, mixed> $row
     */
    private function displayState(array $row): string
    {
        $state = $this->stateOf($row);

        return $state === 'pending' && UserDivision::awaitingApplicant($row) ? 'info_requested' : $state;
    }

    private function badgeFor(string $status): string
    {
        return match ($status) {
            'pending'  => 'warning',
            'info_requested' => 'info',
            'active'   => 'success',
            'rejected' => 'error',
            default    => 'info',
        };
    }

    private function labelFor(string $status): string
    {
        return match ($status) {
            'pending'  => 'Awaiting review',
            'info_requested' => 'More info requested',
            'active'   => 'Approved',
            'rejected' => 'Rejected',
            default    => ucfirst($status),
        };
    }

    private function renderException(RecordNotFoundException|AccessDeniedException $exception): void
    {
        if ($exception instanceof AccessDeniedException) {
            $this->notice(403, 'Not your division', 'You can only review applications from the division you moderate.');

            return;
        }

        $this->notice(404, 'Record not found', 'This review is no longer available. Return to the queue to choose a record.');
    }
}
