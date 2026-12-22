<?php

declare(strict_types=1);

/**
 * Sponsor Fund Ledger — every sponsor contribution converted to points.
 *
 * @var array $summary totalReceived, totalUsed, remaining (each: value, sub)
 * @var array $inflows rows: date, sponsor, ref, category, cash, pts, status, status_label
 */

$pageTitle = 'Sponsor Fund Ledger';
$navActive = 'pools';

$stats = [
    [
        'label' => 'Total Received',
        'value' => $summary['totalReceived']['value'],
        'note'  => $summary['totalReceived']['sub'],
        'tone'  => 'primary',
    ],
    [
        'label' => 'Outside Sponsor Pool',
        'value' => $summary['totalUsed']['value'],
        'note'  => 'Aid allocation and points distributed across the other pools and wallets',
        'tone'  => 'accent',
    ],
    [
        'label' => 'Sponsor Pool Balance',
        'value' => $summary['remaining']['value'],
        'note'  => $summary['remaining']['sub'],
        'tone'  => 'success',
    ],
];

$chrome = 'admin';
include __DIR__ . '/../../../partials/header.php';

?>

<header class="page-header">
    <div>
        <h1 class="page-header__title">Sponsor Fund Ledger</h1>
        <p class="page-intro__meta">Offline sponsor contributions recorded at a 1:1 rupee-to-point ratio, with the sponsor’s chosen allocation.</p>
    </div>
    <div class="page-header__action actions">
        <a class="btn btn--ghost" href="<?= base_url() ?>/admin/pools">Back to Pools</a>
    </div>
</header>

<div class="stat-grid stat-grid--3">
    <?php foreach ($stats as $stat): ?>
        <?php $statTone = ''; include __DIR__ . '/../../../partials/stat-card.php'; ?>
    <?php endforeach; ?>
</div>

<h2 class="section__title">Contributions received</h2>

<div class="notice notice--info notice--full">
    Each contribution is recorded by the Sponsor Liaison against its receipt and converted at 1 rupee = 1 point, split between the Sponsor Pool and the Aid Pool as the sponsor chose.
</div>

<?php if ($inflows === []): ?>
    <p class="empty-state__body">No sponsor contribution has been recorded yet.</p>
<?php else: ?>
    <div class="scroll-x">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Sponsor</th>
                    <th>Ref</th>
                    <th>Split</th>
                    <th>Cash (Rs)</th>
                    <th>Pts Credited</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($inflows as $row): ?>
                    <tr>
                        <td><?= e($row['date']) ?></td>
                        <td><strong><?= e($row['sponsor']) ?></strong></td>
                        <td><?= e($row['ref']) ?></td>
                        <td><span class="badge badge--info"><?= e($row['category']) ?></span></td>
                        <td><?= e($row['cash']) ?></td>
                        <td><strong class="u-text-success"><?= e($row['pts']) ?></strong></td>
                        <td><span class="badge badge--<?= e($row['status']) ?>"><?= e($row['status_label']) ?></span></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<?php include __DIR__ . '/../../../partials/footer.php'; ?>
