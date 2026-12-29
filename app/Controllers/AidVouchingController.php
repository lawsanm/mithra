<?php

declare(strict_types=1);

/**
 * The moderator's aid requests (Plan 4.4, §12.2): the queue, one request, and
 * vouching, rejecting, asking, rewording and withdrawing. The rules live in
 * AidVouchingService.
 */
final class AidVouchingController extends Controller
{
    private const NOT_FOUND = ['Record not found', 'Choose an existing request in your division.'];

    private const STATES = ['', 'awaiting', 'vouched', 'rejected'];

    /** GET /moderator/aid-vouching */
    public function index(): void
    {
        $division = (new GnDivision($this->pdo))->moderatedBy($this->userId());

        if ($division === null) {
            $this->notice(403, 'No division assigned', 'This account does not moderate a division.');

            return;
        }

        $state  = in_array($this->queryValue('status'), self::STATES, true) ? $this->queryValue('status') : '';
        $grants = new AidGrant($this->pdo);

        $this->render('moderator/aid-vouching/index', [
            'state'         => $state,
            'filterSummary' => $grants->countForDivision($division, 'awaiting') . ' awaiting vouch',
            'requests'      => array_map(self::row(...), $grants->queueForDivision($division, $state, $this->page())),
            'page'          => $this->page(),
            'hasNextPage'   => $this->page() * AidGrant::PER_PAGE < $grants->countForDivision($division, $state),
        ]);
    }

    /** GET /moderator/aid-vouching/{id} */
    public function show(int $id): void
    {
        $this->renderRequest($id);
    }

    /** POST /moderator/aid-vouching/{id} — vouch, reject or ask. */
    public function decide(int $id): void
    {
        $input = (new Validator($_POST))
            ->required('decision', 'Decision')->inList('decision', 'Decision', ['vouch', 'reject', 'ask'])
            ->required('comment', 'Comment')->maxLength('comment', 'Comment', AidVouchingService::COMMENT_MAX);

        $this->act($id, $input, function () use ($id, $input): string {
            $text = $input->value('comment');

            switch ($input->value('decision')) {
                case 'vouch':
                    $this->service()->vouch($id, $this->userId(), $text, $input->value('declaration') === '1');

                    return 'Vouched. The Sponsor Liaison will review the request.';
                case 'reject':
                    $this->service()->reject($id, $this->userId(), $text);

                    return 'Request rejected. The member can see your reason.';
                default:
                    $this->service()->ask($id, $this->userId(), $text);

                    return 'Question sent to the member.';
            }
        });
    }

    /** POST /moderator/aid-vouching/{id}/vouch — reword a vouch the Liaison has not acted on. */
    public function amend(int $id): void
    {
        $input = (new Validator($_POST))
            ->required('comment', 'Comment')->maxLength('comment', 'Comment', AidVouchingService::COMMENT_MAX);

        $this->act($id, $input, function () use ($id, $input): string {
            $this->service()->amend($id, $this->userId(), $input->value('comment'));

            return 'Vouch updated.';
        });
    }

    /** POST /moderator/aid-vouching/{id}/withdraw */
    public function withdraw(int $id): void
    {
        $this->attempt(function () use ($id): string {
            $this->service()->withdraw($id, $this->userId());

            return 'Vouch withdrawn. The request is waiting for you again.';
        }, '/moderator/aid-vouching/' . $id, self::NOT_FOUND);
    }

    /**
     * A request as a list row, shared with the disaster relief page.
     *
     * @param array<string, mixed> $grant a queueForDivision() row
     *
     * @return array<string, mixed>
     */
    public static function row(array $grant): array
    {
        [$status, $label] = self::badge($grant);

        return [
            'initials'     => User::initials((string) $grant['member_name']),
            'name'         => (string) $grant['member_name'],
            'title'        => $grant['member_name'] . ' — ' . number_format((int) $grant['requested_amount']) . ' pts',
            'meta'         => $grant['purpose'] . '  ·  requested ' . date('j M Y', strtotime((string) $grant['created_at'])),
            'status'       => $status,
            'status_label' => $label,
            'awaiting'     => $grant['status'] === 'requested',
            'href'         => base_url() . '/moderator/aid-vouching/' . (int) $grant['id'],
        ];
    }

    /** @param callable(): string $action */
    private function act(int $id, Validator $input, callable $action): void
    {
        try {
            if (!$input->passes()) {
                throw new ValidationException($input->errors());
            }

            $this->flash($action());
        } catch (ValidationException $exception) {
            // The one text box carries the comment, the reason or the question.
            $errors = $exception->errors();
            $text   = $errors['reason'] ?? $errors['question'] ?? null;
            $this->renderRequest($id, $text === null ? $errors : $errors + ['comment' => $text], $input->values());

            return;
        } catch (RecordNotFoundException | AccessDeniedException) {
            $this->notice(404, ...self::NOT_FOUND);

            return;
        }

        $this->redirect('/moderator/aid-vouching/' . $id);
    }

    /**
     * @param array<string, string> $errors
     * @param array<string, string> $old
     */
    private function renderRequest(int $id, array $errors = [], array $old = []): void
    {
        try {
            $grant = $this->service()->find($id, $this->userId());
        } catch (RecordNotFoundException | AccessDeniedException) {
            $this->notice(404, ...self::NOT_FOUND);

            return;
        }

        if ($errors !== []) {
            http_response_code(422);
        }

        $grants   = new AidGrant($this->pdo);
        $photos   = PhotoStore::paths($grant['evidence_photos']);
        $conflict = AidVouchingService::conflict($grant, $this->userId());
        $awaiting = AidVouchingService::isAwaiting($grant);
        [$status, $label] = self::badge($grant);

        if ($photos === [] && !empty($grant['evidence_path'])) {
            $photos = [(string) $grant['evidence_path']];
        }

        $this->render('moderator/aid-vouching/show', [
            'request' => [
                'id'           => $id,
                'initials'     => User::initials((string) $grant['member_name']),
                'name'         => (string) $grant['member_name'],
                'status'       => $status,
                'status_label' => $label,
                'meta'         => 'Aid request #A-' . $id . '  ·  requested ' . date('j M Y', strtotime((string) $grant['created_at']))
                    . ($awaiting ? '  ·  answer by ' . date('j M Y', strtotime((string) $grant['created_at'] . ' +' . AidVouchingService::ANSWER_DAYS . ' days')) : ''),
                'details'      => (string) $grant['details'],
                'question'     => (string) $grant['info_request'],
                'answer'       => (string) $grant['member_reply'],
                'vouch'        => (string) $grant['moderator_vouch'],
                'reason'       => (string) $grant['decision_reason'],
                'conflict'     => $awaiting ? $conflict : '',
                'can_decide'   => $awaiting && $conflict === '',
                'can_vouch'    => $grant['status'] === 'requested',
                'can_change'   => $conflict === '' && AidVouchingService::canChangeVouch($grant),
            ],
            'facts' => [
                ['label' => 'Amount', 'value' => number_format((int) $grant['requested_amount']) . ' pts'],
                ['label' => 'Purpose', 'value' => (string) $grant['purpose']],
                ['label' => 'Trust score', 'value' => (string) (int) $grant['trust_score']],
                ['label' => 'Address', 'value' => (string) $grant['member_address']],
            ],
            'photos'    => photo_list($photos, 'Evidence'),
            'household' => array_map(static fn (array $row): string => sprintf(
                '%s  ·  %s pts  ·  %s',
                $row['member_name'],
                number_format((int) $row['requested_amount']),
                $row['purpose']
            ), $grants->liveFromAddress((string) $grant['member_address'], (int) $grant['gn_division_id'], $id)),
            'draft'  => $old + ['decision' => '', 'comment' => (string) $grant['moderator_vouch'], 'declaration' => ''],
            'errors' => $errors,
        ]);
    }

    /**
     * @param array<string, mixed> $grant
     *
     * @return array{0: string, 1: string}
     */
    private static function badge(array $grant): array
    {
        return match ((string) $grant['status']) {
            'requested'          => ['warning', 'Awaiting vouch'],
            'info_requested'     => ['info', $grant['vouched_at'] === null ? 'Waiting for the member' : 'Liaison asked the member'],
            'rejected_moderator' => ['error', 'Rejected'],
            'rejected_liaison'   => ['error', 'Rejected by the Liaison'],
            'vouched'            => ['success', 'Vouched'],
            default              => ['success', ucfirst(str_replace('_', ' ', (string) $grant['status']))],
        };
    }

    private function service(): AidVouchingService
    {
        return new AidVouchingService(
            $this->pdo,
            new AidGrant($this->pdo),
            new GnDivision($this->pdo),
            new User($this->pdo),
            new Notification($this->pdo)
        );
    }
}
