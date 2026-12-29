<?php

declare(strict_types=1);

final class PointLedger extends BaseModel
{
    protected string $table = 'point_ledger';
    protected string $columns = 'id, from_pool_code, from_user_id, to_pool_code, to_user_id, amount, reason, created_at';

    private const PER_PAGE = 25;

    public function sponsorPoolActivity(): array
    {
        return $this->select(
            "SELECT l.amount, l.reason, l.created_at, l.from_pool_code, l.to_pool_code,
                    fu.full_name AS from_name, tu.full_name AS to_name,
                    s.company_name, c.receipt_number
               FROM point_ledger l
          LEFT JOIN users fu ON fu.id = l.from_user_id
          LEFT JOIN users tu ON tu.id = l.to_user_id
          LEFT JOIN sponsor_contributions c ON c.id = l.contribution_id
          LEFT JOIN sponsors s ON s.id = c.sponsor_id
              WHERE l.from_pool_code IN ('sponsor','aid') OR l.to_pool_code IN ('sponsor','aid')
              ORDER BY l.created_at DESC, l.id DESC LIMIT 50"
        );
    }

    /** Total points created by entries whose source side is empty. */
    public function totalCreated(): int
    {
        return (int) $this->selectValue(
            'SELECT COALESCE(SUM(amount), 0)
               FROM point_ledger
              WHERE from_pool_code IS NULL AND from_user_id IS NULL'
        );
    }

    /** Filter pill => the ledger reasons it covers (Plan §7.3). */
    public const GROUPS = [
        'escrow'  => ['rental_charge', 'buffer_hold', 'buffer_refund', 'rental_payout', 'booking_refund'],
        'gifts'   => ['gift'],
        'aid'     => ['aid_grant', 'aid_return', 'parting_gift'],
        'fees'    => ['late_fee', 'damage_penalty', 'dispute_refund'],
        'sponsor' => ['sponsor_contribution', 'welcome_bonus', 'moderator_stipend', 'community_reward', 'bond_hold', 'bond_return'],
        'reserve' => ['shortfall_cover', 'reserve_topup', 'bond_forfeit'],
        'closures' => ['account_closure', 'parting_gift', 'recycle'],
    ];

    /** @return array{rows: list<array<string, mixed>>, total: int, page: int, per_page: int} */
    public function adminList(string $filter, string $search, int $page): array
    {
        $where = '1=1';
        $params = [];

        if (isset(self::GROUPS[$filter])) {
            $where .= ' AND pl.reason IN ' . self::inList('reason', self::GROUPS[$filter], $params);
        }

        if ($search !== '') {
            $where .= ' AND (
                fu.full_name LIKE :sender_name
                OR tu.full_name LIKE :recipient_name
                OR CONCAT(\'TXN-\', pl.id) LIKE :reference
                OR fp.pool_code LIKE :from_pool_code
                OR fp.name LIKE :from_pool_name
                OR tp.pool_code LIKE :to_pool_code
                OR tp.name LIKE :to_pool_name
                OR pl.reason LIKE :reason_code
                OR REPLACE(pl.reason, \'_\', \' \') LIKE :reason_words
            )';
            $pattern = "%{$search}%";
            $params += [
                'sender_name'    => $pattern,
                'recipient_name' => $pattern,
                'reference'      => $pattern,
                'from_pool_code' => $pattern,
                'from_pool_name' => $pattern,
                'to_pool_code'   => $pattern,
                'to_pool_name'   => $pattern,
                'reason_code'    => $pattern,
                'reason_words'   => $pattern,
            ];
        }

        $total = (int) $this->selectValue(
            "SELECT COUNT(*)
               FROM point_ledger pl
               LEFT JOIN users fu ON fu.id = pl.from_user_id
               LEFT JOIN users tu ON tu.id = pl.to_user_id
               LEFT JOIN point_pools fp ON fp.pool_code = pl.from_pool_code
               LEFT JOIN point_pools tp ON tp.pool_code = pl.to_pool_code
              WHERE {$where}",
            $params
        );

        $rows = $this->selectPage(
            "SELECT pl.id, pl.from_pool_code, pl.from_user_id, pl.to_pool_code, pl.to_user_id,
                    pl.amount, pl.reason, pl.booking_id, pl.gift_id, pl.aid_grant_id,
                    pl.contribution_id, pl.created_at,
                    fu.full_name AS from_user_name,
                    tu.full_name AS to_user_name
               FROM point_ledger pl
               LEFT JOIN users fu ON fu.id = pl.from_user_id
               LEFT JOIN users tu ON tu.id = pl.to_user_id
               LEFT JOIN point_pools fp ON fp.pool_code = pl.from_pool_code
               LEFT JOIN point_pools tp ON tp.pool_code = pl.to_pool_code
              WHERE {$where}
              ORDER BY pl.created_at DESC",
            $params,
            $page,
            self::PER_PAGE
        );

        return [
            'rows'     => $rows,
            'total'    => $total,
            'page'     => $page,
            'per_page' => self::PER_PAGE,
        ];
    }

    /**
     * Append one movement. The ledger is INSERT-only (Plan §15.5): there is no
     * update or delete method on this model, and there never will be.
     *
     * Each side is a pool code or a member id, never both. The optional links
     * tie the movement to the booking, gift or aid grant behind it, so the
     * wallet's escrow figure and activity lines can find their record.
     *
     * @param array{from_pool_code:?string, from_user_id:?int, to_pool_code:?string,
     *              to_user_id:?int, amount:int, reason:string, booking_id?:?int,
     *              gift_id?:?int, aid_grant_id?:?int} $entry
     */
    public function record(array $entry): int
    {
        return $this->insert(
            'INSERT INTO point_ledger
                 (from_pool_code, from_user_id, to_pool_code, to_user_id, amount, reason,
                  booking_id, gift_id, aid_grant_id)
             VALUES
                 (:from_pool_code, :from_user_id, :to_pool_code, :to_user_id, :amount, :reason,
                  :booking_id, :gift_id, :aid_grant_id)',
            $entry + ['booking_id' => null, 'gift_id' => null, 'aid_grant_id' => null]
        );
    }

    /** Whether this member has ever received a movement of this kind. */
    public function hasReceived(int $memberId, string $reason): bool
    {
        return (int) $this->selectValue(
            'SELECT COUNT(*) FROM point_ledger WHERE to_user_id = :id AND reason = :reason',
            ['id' => $memberId, 'reason' => $reason]
        ) > 0;
    }
}
