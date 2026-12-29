<?php

declare(strict_types=1);

/**
 * The moderator's damage cases (Plan 3.6, §10.5): the list, one case, and
 * recording, amending and withdrawing its resolution, asking the members for
 * more and escalating to the Admin. The rules live in DamageCaseService.
 */
final class DamageCaseController extends Controller
{
    private const NOT_FOUND = ['Record not found', 'Choose an existing case in your division.'];

    /** GET /moderator/cases */
    public function index(): void
    {
        $division = $this->division();

        if ($division === null) {
            return;
        }

        $state  = isset(DamageClaim::CASE_STATES[$this->queryValue('status')]) ? $this->queryValue('status') : '';
        $claims = new DamageClaim($this->pdo);

        $this->render('moderator/cases/index', [
            'state'         => $state,
            'filterSummary' => $claims->countInDivision($division, 'open') . ' open',
            'cases'         => array_map(self::row(...), $claims->casesInDivision($division, $state, $this->page())),
            'page'          => $this->page(),
            'hasNextPage'   => $this->page() * DamageClaim::PER_PAGE < $claims->countInDivision($division, $state),
        ]);
    }

    /** GET /moderator/cases/{id} */
    public function show(int $id): void
    {
        $this->renderCase($id);
    }

    /** POST /moderator/cases/{id}/resolution — record it, or amend it before anyone signs. */
    public function resolve(int $id): void
    {
        $input = (new Validator($_POST))
            ->required('outcome', 'Outcome')->inList('outcome', 'Outcome', array_keys(DamageCaseService::OUTCOMES))
            ->required('penalty', 'Penalty')->integer('penalty', 'Penalty')
            ->required('met_on', 'Meeting date')->date('met_on', 'Meeting date')
            ->required('notes', 'Mediation decision')->maxLength('notes', 'Mediation decision', DamageCaseService::NOTES_MAX);

        $this->act($id, $input, fn (): string => $this->service()->resolve(
            $id,
            $this->userId(),
            $input->value('outcome'),
            (int) $input->value('penalty'),
            $input->value('notes'),
            $input->value('met_on')
        ) ? 'Resolution amended. Both members were told.' : 'Resolution recorded. Both members can sign it now.');
    }

    /** POST /moderator/cases/{id}/resolution/withdraw */
    public function withdraw(int $id): void
    {
        $this->attempt(function () use ($id): string {
            $this->service()->withdrawResolution($id, $this->userId());

            return 'Resolution withdrawn. You can record a new one.';
        }, '/moderator/cases/' . $id, self::NOT_FOUND);
    }

    /** POST /moderator/cases/{id}/request-info */
    public function requestInfo(int $id): void
    {
        $input = (new Validator($_POST))
            ->required('audience', 'Member')->inList('audience', 'Member', array_keys(DamageCaseService::AUDIENCES))
            ->required('question', 'Question')->maxLength('question', 'Question', DamageCaseService::QUESTION_MAX);

        $this->act($id, $input, function () use ($id, $input): string {
            $this->service()->requestInfo($id, $this->userId(), $input->value('audience'), $input->value('question'));

            return 'Your question was sent.';
        }, 'info');
    }

    /** POST /moderator/cases/{id}/escalate */
    public function escalate(int $id): void
    {
        $input = (new Validator($_POST))
            ->required('reason', 'Reason')->maxLength('reason', 'Reason', DamageCaseService::REASON_MAX);

        $this->act($id, $input, function () use ($id, $input): string {
            $this->service()->escalate($id, $this->userId(), $input->value('reason'));

            return 'Case escalated. The Admin will make the final ruling.';
        }, 'escalate');
    }

    /**
     * A case as a list row, shared with the moderator dashboard.
     *
     * @param array<string, mixed> $case a casesInDivision() row
     *
     * @return array<string, mixed>
     */
    public static function row(array $case): array
    {
        [$status, $label] = self::badge($case);

        return [
            'title'        => (string) $case['item_title'],
            'photo'        => empty($case['photo']) ? null : photo_url((string) $case['photo']),
            'meta'         => sprintf(
                'Case #CD-%04d  ·  %s & %s  ·  %s damage  ·  reported %s',
                (int) $case['id'],
                $case['lender_name'],
                $case['borrower_name'],
                str_replace('_', ' ', (string) $case['severity']),
                date('j M Y', strtotime((string) $case['created_at']))
            ),
            'status'       => $status,
            'status_label' => $label,
            'href'         => base_url() . '/moderator/cases/' . (int) $case['id'],
        ];
    }

    /**
     * Run a form: back to the case with a confirmation, or the case again with
     * the errors, what was typed, and the dialog it came from still open.
     *
     * @param callable(): string $action
     */
    private function act(int $id, Validator $input, callable $action, string $dialog = ''): void
    {
        try {
            if (!$input->passes()) {
                throw new ValidationException($input->errors());
            }

            $this->flash($action());
        } catch (ValidationException $exception) {
            $this->renderCase($id, $exception->errors(), $input->values(), $dialog);

            return;
        } catch (RecordNotFoundException | AccessDeniedException) {
            $this->notice(404, ...self::NOT_FOUND);

            return;
        }

        $this->redirect('/moderator/cases/' . $id);
    }

    /**
     * @param array<string, string> $errors
     * @param array<string, string> $old
     */
    private function renderCase(int $id, array $errors = [], array $old = [], string $dialog = ''): void
    {
        $division = $this->division();

        if ($division === null) {
            return;
        }

        $case = (new DamageClaim($this->pdo))->findCase($id, $division);

        if ($case === null) {
            $this->notice(404, ...self::NOT_FOUND);

            return;
        }

        if ($errors !== []) {
            http_response_code(422);
        }

        $isParty  = DamageCaseService::isParty($case, $this->userId());
        $pending  = $case['status'] === 'pending_moderator';
        $recorded = $case['resolution_id'] !== null;
        $unsigned = $case['lender_signoff_at'] === null && $case['borrower_signoff_at'] === null;
        [$status, $label] = self::badge($case);

        $this->render('moderator/cases/show', [
            'case' => [
                'id'              => $id,
                'title'           => (string) $case['item_title'],
                'status'          => $status,
                'status_label'    => $label,
                'meta'            => sprintf(
                    'Case #CD-%04d  ·  damage reported %s  ·  %s',
                    $id,
                    date('j M Y', strtotime((string) $case['created_at'])),
                    $pending && !$recorded ? 'in-person mediation required' : str_replace('_', ' ', (string) $case['severity']) . ' damage'
                ),
                'conflict'        => $isParty && $pending,
                'can_mediate'     => $pending && !$isParty,
                'can_resolve'     => $pending && !$isParty && $unsigned,
                'can_withdraw'    => $pending && !$isParty && $recorded && $unsigned,
                'recorded'        => $recorded,
                'proposed'        => $case['proposed_penalty'] === null ? null : (int) $case['proposed_penalty'],
                'declared'        => (int) $case['declared_value'],
                'escalation_note' => $pending ? DamageCaseService::escalationBlock(
                    (string) $case['status'],
                    $isParty,
                    $case['met_at'] === null ? null : (string) $case['met_at'],
                    new DateTimeImmutable()
                ) : null,
            ],
            'parties'    => $this->parties($case),
            'statements' => $this->statements($case),
            'evidence'   => $this->evidence($case),
            'timeline'   => $this->timeline($case),
            'signoffs'   => $this->signoffs($case),
            'resolution' => $recorded ? [
                'outcome' => DamageCaseService::OUTCOMES[(string) $case['outcome_category']]
                    ?? ucfirst(str_replace('_', ' ', (string) $case['outcome_category'])),
                'penalty' => number_format((int) $case['penalty_points']) . ' pts',
                'met'     => $case['met_at'] === null ? 'Not recorded' : date('j M Y', strtotime((string) $case['met_at'])),
                'notes'   => (string) $case['notes'],
            ] : null,
            'draft' => $old + [
                'outcome'  => (string) ($case['outcome_category'] ?? ''),
                'penalty'  => $recorded ? (string) $case['penalty_points'] : '',
                'met_on'   => $case['met_at'] === null ? '' : substr((string) $case['met_at'], 0, 10),
                'notes'    => (string) ($case['notes'] ?? ''),
                'audience' => 'both',
                'question' => '',
                'reason'   => '',
            ],
            'errors' => $errors,
            'dialog' => $dialog !== '' ? $dialog : $this->queryValue('dialog'),
        ]);
    }

    /**
     * @param array<string, mixed> $case
     *
     * @return array{0: string, 1: string} badge style and label
     */
    private static function badge(array $case): array
    {
        return match ((string) $case['status']) {
            'resolved'          => ['success', 'Resolved'],
            'closed'            => ['success', 'Closed'],
            'escalated'         => ['error', 'Escalated to Admin'],
            'awaiting_borrower' => ['info', 'With the borrower'],
            default             => $case['met_at'] === null ? ['warning', 'Mediating'] : ['info', 'Awaiting sign-off'],
        };
    }

    /** @return list<array<string, string>> */
    private function parties(array $case): array
    {
        $returned = $case['return_at'] === null ? 'not returned' : 'returned ' . date('j M', strtotime((string) $case['return_at']));

        return [
            ['initials' => User::initials((string) $case['lender_name']), 'name' => (string) $case['lender_name'],
             'meta' => 'Lender  ·  reported the damage  ·  Trust ' . (int) $case['lender_trust']],
            ['initials' => User::initials((string) $case['borrower_name']), 'name' => (string) $case['borrower_name'],
             'meta' => 'Borrower  ·  ' . $returned . '  ·  Trust ' . (int) $case['borrower_trust']],
        ];
    }

    /** What each side wrote, in the order it happened. @return list<array{label: string, text: string}> */
    private function statements(array $case): array
    {
        return array_values(array_filter([
            ['label' => 'Damage report', 'text' => (string) $case['description']],
            ['label' => 'Lender’s note at handover', 'text' => (string) $case['handover_lender_notes']],
            ['label' => 'Borrower’s note at handover', 'text' => (string) $case['handover_borrower_notes']],
            ['label' => 'Lender’s note at return', 'text' => (string) $case['return_lender_notes']],
            ['label' => 'Borrower’s note at return', 'text' => (string) $case['return_borrower_notes']],
        ], static fn (array $row): bool => $row['text'] !== ''));
    }

    /** @return list<array{label: string, photos: list<array{url: string, label: string}>}> */
    private function evidence(array $case): array
    {
        $claimed = PhotoStore::paths($case['evidence_photos']);

        if ($claimed === [] && !empty($case['evidence_path'])) {
            $claimed = [(string) $case['evidence_path']];
        }

        $day    = static fn (mixed $at): string => $at === null ? '' : '  ·  ' . date('j M', strtotime((string) $at));
        $groups = [
            ['Handover baseline' . $day($case['handover_at']), [...PhotoStore::paths($case['handover_lender_photos']), ...PhotoStore::paths($case['handover_borrower_photos'])], 'Handover'],
            ['Return' . $day($case['return_at']), [...PhotoStore::paths($case['return_lender_photos']), ...PhotoStore::paths($case['return_borrower_photos'])], 'Return'],
            ['Damage reported', $claimed, 'Damage'],
        ];

        return array_map(static fn (array $group): array => ['label' => $group[0], 'photos' => photo_list($group[1], $group[2])], $groups);
    }

    /** @return list<array{title: string, note: string, time: string}> */
    private function timeline(array $case): array
    {
        $events = [['Damage reported by ' . $case['lender_name'], '', $case['created_at']]];

        if ($case['responded_at'] !== null) {
            $events[] = [$case['borrower_response'] === 'accepted' ? 'Borrower accepted the claim' : 'Borrower contested the claim', '', $case['responded_at']];
        }

        foreach ((new DamageCaseEvent($this->pdo))->forClaim((int) $case['id']) as $event) {
            $events[] = [match ((string) $event['action']) {
                'info_requested'       => 'More information requested by ' . $event['actor_name'],
                'resolution_recorded'  => 'Resolution recorded by ' . $event['actor_name'],
                'resolution_amended'   => 'Resolution amended by ' . $event['actor_name'],
                'resolution_withdrawn' => 'Resolution withdrawn by ' . $event['actor_name'],
                default                => 'Escalated to the Admin by ' . $event['actor_name'],
            }, (string) ($event['note'] ?? ''), $event['created_at']];
        }

        $events[] = ['Signed by ' . $case['lender_name'], '', $case['lender_signoff_at']];
        $events[] = ['Signed by ' . $case['borrower_name'], '', $case['borrower_signoff_at']];
        $events[] = ['Case settled', '', $case['closed_at']];
        $events   = array_filter($events, static fn (array $event): bool => $event[2] !== null);
        usort($events, static fn (array $a, array $b): int => strcmp((string) $a[2], (string) $b[2]));

        return array_map(static fn (array $event): array => [
            'title' => $event[0], 'note' => $event[1], 'time' => date('j M Y, g:i A', strtotime((string) $event[2])),
        ], $events);
    }

    /** @return list<array{name: string, status: string, status_label: string}> */
    private function signoffs(array $case): array
    {
        $row = static fn (string $name, bool $signed): array => [
            'name' => $name, 'status' => $signed ? 'success' : 'warning', 'status_label' => $signed ? 'Signed' : 'Pending',
        ];

        return [
            $row('Moderator — ' . $case['moderator_name'], $case['met_at'] !== null),
            $row('Lender — ' . $case['lender_name'], $case['lender_signoff_at'] !== null),
            $row('Borrower — ' . $case['borrower_name'], $case['borrower_signoff_at'] !== null),
        ];
    }

    private function division(): ?int
    {
        $division = (new GnDivision($this->pdo))->moderatedBy($this->userId());

        if ($division === null) {
            $this->notice(403, 'No division assigned', 'This account does not moderate a division.');
        }

        return $division;
    }

    private function service(): DamageCaseService
    {
        return new DamageCaseService(
            $this->pdo,
            new DamageClaim($this->pdo),
            new ModeratorResolution($this->pdo),
            new DamageCaseEvent($this->pdo),
            new Booking($this->pdo),
            new Dispute($this->pdo),
            new GnDivision($this->pdo),
            new User($this->pdo),
            new Notification($this->pdo)
        );
    }
}
