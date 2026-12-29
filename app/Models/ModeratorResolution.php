<?php

declare(strict_types=1);

/**
 * moderator_resolutions — the outcome a moderator records after meeting both
 * members (Plan §10.5), one per damage claim. It can be amended or withdrawn
 * only while neither member has signed it; the WHERE clauses enforce that.
 */
final class ModeratorResolution extends BaseModel
{
    protected string $table = 'moderator_resolutions';
    protected string $columns = 'id, damage_claim_id, moderator_id, outcome_category, penalty_points, notes, met_at,
                                 lender_signoff_at, borrower_signoff_at, closed_at';

    /** @param array{outcome:string, penalty:int, notes:string, met_on:string} $resolution */
    public function record(int $claimId, int $moderatorId, array $resolution): int
    {
        return $this->insert(
            'INSERT INTO moderator_resolutions
                 (damage_claim_id, moderator_id, outcome_category, penalty_points, notes, met_at)
             VALUES (:claim, :moderator, :outcome, :penalty, :notes, :met_on)',
            $resolution + ['claim' => $claimId, 'moderator' => $moderatorId]
        );
    }

    /** @param array{outcome:string, penalty:int, notes:string, met_on:string} $resolution */
    public function amend(int $id, int $moderatorId, array $resolution): void
    {
        $this->execute(
            'UPDATE moderator_resolutions
                SET moderator_id = :moderator, outcome_category = :outcome, penalty_points = :penalty,
                    notes = :notes, met_at = :met_on
              WHERE id = :id AND lender_signoff_at IS NULL AND borrower_signoff_at IS NULL AND closed_at IS NULL',
            $resolution + ['id' => $id, 'moderator' => $moderatorId]
        );
    }

    public function withdraw(int $id): bool
    {
        return $this->execute(
            'DELETE FROM moderator_resolutions
              WHERE id = :id AND lender_signoff_at IS NULL AND borrower_signoff_at IS NULL AND closed_at IS NULL',
            ['id' => $id]
        ) === 1;
    }

    /**
     * Cases settled in a division this month and the average days they took.
     *
     * @return array{resolved: int, days: float}
     */
    public function settledThisMonth(int $divisionId): array
    {
        $row = $this->selectOne(
            "SELECT COUNT(*) AS resolved, COALESCE(AVG(TIMESTAMPDIFF(HOUR, c.created_at, r.closed_at)) / 24, 0) AS days
               FROM moderator_resolutions r
               JOIN damage_claims c ON c.id = r.damage_claim_id
               JOIN bookings b      ON b.id = c.booking_id
               JOIN items i         ON i.id = b.item_id
              WHERE i.gn_division_id = :division AND r.closed_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')",
            ['division' => $divisionId]
        );

        return ['resolved' => (int) ($row['resolved'] ?? 0), 'days' => (float) ($row['days'] ?? 0)];
    }
}
