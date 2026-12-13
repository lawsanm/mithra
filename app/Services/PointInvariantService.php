<?php

declare(strict_types=1);

/** Verifies that all points in the six pools match the append-only creation ledger. */
final class PointInvariantService
{
    private const POOL_CODES = ['sponsor', 'aid', 'reserve', 'in_flight', 'member_wallets', 'retired'];

    public function __construct(private PointPool $pools, private PointLedger $ledger, private Wallet $wallets)
    {
    }

    /**
     * @throws RuntimeException when the pool set or point total is inconsistent
     */
    public function check(): string
    {
        $pools = $this->pools->all();
        $actualCodes = array_column($pools, 'pool_code');
        $expectedCodes = self::POOL_CODES;
        sort($actualCodes, SORT_STRING);
        sort($expectedCodes, SORT_STRING);

        $issues = [];
        if ($actualCodes !== $expectedCodes) {
            $issues[] = sprintf(
                'Point invariant failed: expected six pools (%s); found (%s).',
                implode(', ', $expectedCodes),
                implode(', ', $actualCodes)
            );
        }

        $poolTotal = array_sum(array_map(static fn (array $pool): int => (int) $pool['balance'], $pools));
        $createdTotal = $this->ledger->totalCreated();

        if ($poolTotal !== $createdTotal) {
            $issues[] = sprintf(
                'Point invariant failed: pools hold %s pts; the ledger records %s pts created.',
                number_format($poolTotal),
                number_format($createdTotal)
            );
        }

        $walletPoolBalance = 0;
        foreach ($pools as $pool) {
            if ($pool['pool_code'] === 'member_wallets') {
                $walletPoolBalance = (int) $pool['balance'];
                break;
            }
        }
        $cachedWalletTotal = $this->wallets->totalCachedBalance();
        if ($walletPoolBalance !== $cachedWalletTotal) {
            $issues[] = sprintf(
                'Member Wallets pool holds %s pts; member wallet rows total %s pts.',
                number_format($walletPoolBalance),
                number_format($cachedWalletTotal)
            );
        }

        $walletMismatches = $this->wallets->ledgerMismatchCount();
        if ($walletMismatches > 0) {
            $issues[] = sprintf('%d member wallet balance(s) do not match their ledger movements.', $walletMismatches);
        }

        if ($issues !== []) {
            throw new RuntimeException(implode(' ', $issues));
        }

        return sprintf('total points in six pools = total points created (%s pts)', number_format($poolTotal));
    }
}
