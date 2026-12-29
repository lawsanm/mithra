<?php

declare(strict_types=1);

/**
 * damage_case_events — the append-only history of a moderated damage case.
 * There is deliberately no update or delete method.
 */
final class DamageCaseEvent extends BaseModel
{
    protected string $table = 'damage_case_events';
    protected string $columns = 'id, damage_claim_id, actor_id, action, note, created_at';

    public function record(int $claimId, int $actorId, string $action, ?string $note = null): int
    {
        return $this->insert(
            'INSERT INTO damage_case_events (damage_claim_id, actor_id, action, note)
             VALUES (:claim, :actor, :action, :note)',
            ['claim' => $claimId, 'actor' => $actorId, 'action' => $action, 'note' => $note]
        );
    }

    /** @return list<array<string, mixed>> oldest first */
    public function forClaim(int $claimId): array
    {
        return $this->select(
            'SELECT e.action, e.note, e.created_at, u.full_name AS actor_name
               FROM damage_case_events e JOIN users u ON u.id = e.actor_id
              WHERE e.damage_claim_id = :claim
              ORDER BY e.created_at, e.id',
            ['claim' => $claimId]
        );
    }
}
