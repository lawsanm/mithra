<?php

declare(strict_types=1);

/**
 * Contribution records for the Liaison (read-only for now) and the Moderator,
 * who confirms what arrived. The rules live in DisasterContributionService.
 */
final class DisasterContributionController extends Controller
{
    private const LABELS = ['awaiting' => 'Awaiting Moderator', 'ready' => 'Ready to verify', 'queried' => 'Queried', 'verified' => 'Verified', 'rejected' => 'Rejected'];

    public function show(string $view, array $params = []): void
    {
        $division = str_starts_with($view, 'moderator/') ? (new GnDivision($this->pdo))->moderatedBy($this->userId()) : null;
        if (str_starts_with($view, 'moderator/') && $division === null) {
            $this->notice(403, 'No division assigned', 'This account does not moderate a division.');
            return;
        }
        $rows = (new DisasterContribution($this->pdo))->records($division);
        $id = (int) ($params['id'] ?? 0);
        $row = null;
        foreach ($rows as $record) {
            if ((int) $record['id'] === $id) { $row = $record; break; }
        }
        $data = match ($view) {
            'sponsor-liaison/disasters/contributions/index' => $this->indexData($rows),
            'sponsor-liaison/disasters/contributions/create' => $this->formData(null),
            'sponsor-liaison/disasters/contributions/edit' => $row === null ? null : $this->formData($row),
            'sponsor-liaison/disasters/contributions/show' => $row === null ? null : $this->detail($row),
            'moderator/disasters/contributions/index' => $this->moderatorList($rows),
            'moderator/disasters/contributions/confirm' => $row === null ? null : $this->confirmation($row),
            default => null,
        };
        if ($data === null) {
            $this->notice(404, 'Record not found', 'Choose an existing contribution from the list.');
            return;
        }
        $this->render($view, $data + ['id' => $id]);
    }

    /**
     * POST /moderator/disasters/contributions/{id}/confirm — the Moderator's
     * account of what arrived. Proof is stored first and removed again when
     * the confirmation is refused.
     */
    public function confirm(int $id): void
    {
        $store  = PhotoStore::uploads();
        $stored = [];

        try {
            $stored = $store->storeMany(uploaded_files('moderator_proof'), DisasterContributionService::PROOF_FOLDER, 'proof_files', DisasterContributionService::MAX_PROOFS);
            $this->service()->confirm($this->userId(), $id, ['proof_files' => $stored] + $_POST);
        } catch (ValidationException $exception) {
            $store->delete(...$stored);
            $this->renderRefused($id, $exception->errors());
            return;
        } catch (RecordNotFoundException | AccessDeniedException) {
            $store->delete(...$stored);
            $this->notice(404, 'Record not found', 'Choose an existing contribution from the list.');
            return;
        } catch (Throwable $exception) {
            $store->delete(...$stored);
            throw $exception;
        }

        $this->flash('Confirmation sent. The Sponsor Liaison will check both accounts.');
        $this->redirect('/moderator/disasters/contributions');
    }

    /** The confirmation form again, with what was typed. Files must be chosen again. */
    private function renderRefused(int $id, array $errors): void
    {
        $division = (new GnDivision($this->pdo))->moderatedBy($this->userId());
        $row = (new DisasterContribution($this->pdo))->findWithEvent($id);
        if ($row === null || (int) $row['gn_division_id'] !== $division) {
            $this->notice(404, 'Record not found', 'Choose an existing contribution from the list.');
            return;
        }
        http_response_code(422);
        $typed = (new Validator($_POST))->values();
        $linked = is_array($_POST['relief_record_ids'] ?? null) ? array_filter($_POST['relief_record_ids'], 'is_string') : [];
        $data = $this->confirmation($row + ['created_at' => $row['recorded_at'], 'event_name' => ''], $linked);
        $data['draft'] = array_intersect_key($typed, $data['draft']) + $data['draft'];
        $this->render('moderator/disasters/contributions/confirm', ['id' => $id, 'errors' => $errors] + $data);
    }

    private function service(): DisasterContributionService
    {
        return new DisasterContributionService(
            $this->pdo,
            new DisasterContribution($this->pdo),
            new DisasterEvent($this->pdo),
            new Sponsor($this->pdo),
            new GnDivision($this->pdo),
            new User($this->pdo),
            new Notification($this->pdo)
        );
    }

    private function indexData(array $rows): array
    {
        $selected = $this->queryValue('status');
        $filters = [];
        foreach (['' => 'All'] + self::LABELS as $state => $label) {
            $filters[] = ['state' => $state, 'label' => $label, 'active' => $selected === $state];
        }
        $selectedRows = array_values(array_filter($rows, static fn (array $row): bool => $selected === '' || $row['status'] === $selected));
        return ['stats' => [['label' => 'Recorded contributions', 'value' => (string) count($rows), 'note' => 'Cash and goods for disaster relief']],
            'filters' => $filters, 'filterSummary' => count($selectedRows) . ' contributions',
            'contributions' => array_map(fn (array $row): array => $this->summary($row), $selectedRows)];
    }

    private function summary(array $row): array
    {
        return ['id' => (int) $row['id'], 'reference' => 'DC-' . str_pad((string) $row['id'], 4, '0', STR_PAD_LEFT),
            'sponsor' => $row['company_name'], 'disaster' => $row['event_name'], 'division' => $row['division_name'],
            'moderator' => $row['moderator_name'] ?? 'Not assigned', 'kind' => ucfirst($row['contribution_kind']),
            'description' => $row['description'], 'value' => $row['estimated_value'] === null ? 'Not valued' : 'LKR ' . number_format((int) $row['estimated_value']),
            'sponsor_proof' => $row['receipt_reference'] ?? 'No reference recorded',
            'moderator_check' => $row['ack_reference'] ?? 'Not confirmed',
            'status' => $row['status'] === 'verified' ? 'success' : 'info', 'status_label' => self::LABELS[$row['status']],
            'meta' => $row['division_name'] . ' · Recorded ' . date('j M Y', strtotime($row['created_at'])) . ' · ' . $row['recorder_name'],
            'editable' => $row['status'] !== 'verified'];
    }

    private function formData(?array $row): array
    {
        return ['disasters' => array_map(static fn (array $event): array => ['id' => $event['id'],
                'title' => $event['division_name'] . ' · ' . $event['reason'] . ' · ' . ($event['ended_at'] === null ? 'Active' : 'Ended')], (new DisasterEvent($this->pdo))->records()),
            'sponsors' => array_map(static fn (array $sponsor): array => ['id' => $sponsor['id'], 'name' => $sponsor['company_name']], (new Sponsor($this->pdo))->summaries()),
            'draft' => $row === null ? ['disaster_event_id' => '', 'sponsor_id' => '', 'contribution_kind' => 'goods',
                'description' => '', 'estimated_value' => '', 'handed_over_on' => '', 'receipt_reference' => '', 'notes' => '']
                : array_map(static fn (mixed $value): string => (string) $value, $row) + ['reference' => $this->summary($row)['reference']],
            'errors' => []];
    }

    private function detail(array $row): array
    {
        return ['contribution' => $this->summary($row), 'comparison' => [
                ['label' => 'What was given', 'sponsor' => $row['description'], 'moderator' => $row['received_description'] ?? 'Not confirmed', 'match' => $row['received_description'] === $row['description']],
                ['label' => 'Value', 'sponsor' => (string) ($row['estimated_value'] ?? 'Not valued'), 'moderator' => (string) ($row['received_value'] ?? 'Not valued'), 'match' => $row['received_value'] !== null && $row['received_value'] === $row['estimated_value']],
                ['label' => 'Receipt', 'sponsor' => $row['receipt_reference'] ?? 'Not recorded', 'moderator' => $row['ack_reference'] ?? 'Not recorded', 'match' => $row['confirmed_at'] !== null],
            ], 'evidence' => [], 'reliefRecords' => [], 'reliefTotal' => 'No relief records linked to this contribution.',
            'checks' => [], 'log' => [['title' => 'Recorded by ' . $row['recorder_name'], 'date' => date('j M Y, H:i', strtotime($row['created_at']))]],
            'draft' => ['verified_value' => (string) ($row['verified_value'] ?? ''), 'note' => (string) ($row['notes'] ?? '')]];
    }

    private function moderatorList(array $rows): array
    {
        $pending = [];
        $confirmed = [];
        foreach ($rows as $row) {
            $summary = $this->summary($row);
            if (in_array($row['status'], ['awaiting', 'queried'], true)) {
                $pending[] = $summary + ['claim' => $row['description'] . ' · ' . $summary['value'], 'recorded' => $summary['meta']];
            } elseif ($row['confirmed_at'] !== null) {
                $confirmed[] = $summary + ['received' => $row['received_description'] ?? '', 'ack' => $row['ack_reference'] ?? ''];
            }
        }
        return compact('pending', 'confirmed');
    }

    /** @param list<string>|null $linked relief ids ticked in a refused form; null reads the saved links */
    private function confirmation(array $row, ?array $linked = null): array
    {
        $contributions = new DisasterContribution($this->pdo);
        $id = (int) $row['id'];
        $linked ??= array_map(static fn (array $relief): string => (string) $relief['id'], $contributions->linkedRelief($id));
        $last = $contributions->latestConfirmation($id);
        return ['claim' => $this->summary($row) + ['date' => $row['handed_over_on'] === null ? 'Not recorded' : date('j M Y', strtotime($row['handed_over_on'])),
                'receipt' => $row['receipt_reference'] ?? 'Not recorded'],
            'open' => in_array($row['status'], ['awaiting', 'queried'], true),
            'query' => $row['status'] === 'queried' ? $this->moderatorQuery($contributions->timeline($id), (string) ($row['notes'] ?? '')) : '',
            'reliefRecords' => array_map(static fn (array $relief): array => ['id' => (int) $relief['id'],
                'title' => $relief['description'] . ' · ' . date('j M Y', strtotime($relief['distributed_on'])),
                'checked' => in_array((string) $relief['id'], $linked, true)], $contributions->reliefOptions((int) $row['disaster_event_id'], $this->userId())),
            'draft' => ['outcome' => (string) ($last['outcome'] ?? ''), 'received_description' => (string) ($row['received_description'] ?? ''),
                'received_value' => (string) ($row['received_value'] ?? ''), 'received_on' => (string) ($row['received_on'] ?? ''),
                'ack_reference' => (string) ($row['ack_reference'] ?? ''), 'note' => (string) ($last['note'] ?? '')]];
    }

    /** The Liaison's open question, unless they put it to the sponsor. */
    private function moderatorQuery(array $timeline, string $note): string
    {
        $last = $timeline === [] ? '' : (string) end($timeline)['action'];
        return $last === 'query_sponsor' ? 'The Liaison is asking the sponsor: ' . $note : $note;
    }
}
