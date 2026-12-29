<?php

declare(strict_types=1);

/** The moderator dashboard: the first few records of every queue waiting on them. */
final class ModeratorScreenController extends Controller
{
    /** Rows shown per queue; "View all" opens the rest. */
    private const ROWS = 5;

    public function show(string $view, array $params = []): void
    {
        $division = (new GnDivision($this->pdo))->moderatedBy($this->userId());
        if ($division === null) {
            $this->notice(403, 'No division assigned', 'This account does not moderate a division.');
            return;
        }
        if ($view !== 'moderator/dashboard/index') {
            $this->notice(404, 'Record not found', 'Choose an existing record in your division.');
            return;
        }
        $this->render($view, $this->dashboard($division));
    }

    private function dashboard(int $division): array
    {
        $user = (new User($this->pdo))->findWithDivision($this->userId());
        $verifications = (new UserDivision($this->pdo))->queueForDivision($division, 'pending');
        $approvals = array_values(array_filter((new Item($this->pdo))->reviewQueue([$division], 'pending'),
            fn (array $row): bool => (int) $row['owner_id'] !== $this->userId()));
        $claims = new DamageClaim($this->pdo);
        $settled = (new ModeratorResolution($this->pdo))->settledThisMonth($division);
        $awaitingVouch = (new AidGrant($this->pdo))->countForDivision($division, 'awaiting');
        $disaster = (new DisasterEvent($this->pdo))->activeForDivision($division) !== null;
        return ['moderator' => ['greeting' => $this->greeting(User::shortName((string) $user['full_name'])),
                'membership' => $user['division_name'] . ' GN Division moderator · Conduct bond: '
                    . number_format((new Wallet($this->pdo))->bondLocked($this->userId())) . ' pts held'],
            'stats' => [
                ['label' => 'Pending verifications', 'value' => (string) count($verifications), 'note' => 'Home and temporary membership', 'href' => base_url() . '/moderator/verifications'],
                ['label' => 'Listings to approve', 'value' => (string) count($approvals), 'note' => 'Your review queue', 'href' => base_url() . '/moderator/listing-approvals'],
                ['label' => 'Active damage cases', 'value' => (string) $claims->countInDivision($division, 'open'), 'note' => $claims->countAwaitingSignature($division) . ' awaiting sign-off', 'href' => base_url() . '/moderator/cases?status=open'],
                ['label' => 'Cases resolved this month', 'value' => (string) $settled['resolved'], 'note' => $settled['resolved'] === 0 ? 'None closed yet' : 'Avg ' . number_format($settled['days'], 1) . ' days to close', 'href' => base_url() . '/moderator/cases?status=resolved'],
            ],
            'verifications' => array_map(static fn (array $row): array => ['initials' => User::initials($row['full_name']),
                'title' => $row['full_name'], 'meta' => $row['division_name'] . ' · ' . date('j M Y', strtotime($row['created_at'])),
                'status' => 'warning', 'status_label' => 'Pending', 'href' => base_url() . '/moderator/verifications/' . $row['id']], array_slice($verifications, 0, self::ROWS)),
            'approvals' => array_map(static fn (array $row): array => ['title' => $row['title'],
                'photo' => empty($row['photo']) ? null : photo_url((string) $row['photo']),
                'meta' => 'Listed by ' . $row['owner_name'] . ' · ' . date('j M Y', strtotime($row['created_at'])),
                'status' => 'warning', 'status_label' => 'Pending approval', 'href' => base_url() . '/moderator/listing-approvals/' . $row['id']], array_slice($approvals, 0, self::ROWS)),
            'cases' => array_map(DamageCaseController::row(...), $claims->casesInDivision($division, 'open', 1, self::ROWS)),
            'disasterActive' => $disaster,
            'relief' => ($disaster ? 'Disaster Mode is active in your division' : 'No active disaster')
                . '  ·  ' . plural($awaitingVouch, 'aid request') . ' pending your vouch'];
    }
}
