<?php

declare(strict_types=1);

/**
 * Global ledger — admin append-only transaction log with filters.
 *
 * @var array  $filters     label, slug, active(bool)
 * @var array  $entries     ref, date, title, meta, amount, amount_class
 * @var string $filter      the active reason group ('' for all)
 * @var string $search      search across members, transaction references, pools and reasons
 * @var int    $page
 * @var bool   $hasNextPage
 */

$pageQuery = static function (array $changes) use ($filter, $search, $page): string {
    return base_url() . '/admin/ledger?' . http_build_query(array_filter(
        $changes + ['filter' => $filter, 'q' => $search, 'page' => $page],
        static fn (mixed $value): bool => $value !== '' && $value !== 1
    ));
};

$pageTitle = 'Global ledger';
$navActive = 'ledger';

$chrome = 'admin';
include __DIR__ . '/../../../partials/header.php';

?>

<header class="page-header">
    <h1 class="page-header__title">Global ledger</h1>
</header>

<ul class="filter-pills">
    <?php foreach ($filters as $pill): ?>
        <li>
            <a
                class="pill<?= !empty($pill['active']) ? ' pill--active' : '' ?>"
                href="<?= e($pageQuery(['filter' => $pill['slug'], 'page' => 1])) ?>"
                <?= !empty($pill['active']) ? 'aria-current="true"' : '' ?>
            ><?= e($pill['label']) ?></a>
        </li>
    <?php endforeach; ?>
</ul>

<form class="field-row" method="get" action="<?= base_url() ?>/admin/ledger" role="search" novalidate>
    <input type="hidden" name="filter" value="<?= e($filter) ?>">
    <div class="field">
        <input class="input" type="search" name="q" placeholder="Search member, transaction ref, pool or reason" aria-label="Search member, transaction reference, pool or reason" value="<?= e($search) ?>">
    </div>
    <button class="btn btn--ghost" type="submit">Search</button>
</form>

<?php if ($entries === []): ?>
    <p class="empty-state__body">No ledger entries match.</p>
<?php endif; ?>

<table class="data-table">
    <thead>
        <tr>
            <th>Ref</th>
            <th>Date</th>
            <th>Description</th>
            <th class="u-text-right">Amount</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($entries as $entry): ?>
            <tr>
                <td><?= e($entry['ref']) ?></td>
                <td><?= e($entry['date']) ?></td>
                <td>
                    <strong><?= e($entry['title']) ?></strong>
                    <span class="text-muted"><?= e($entry['meta']) ?></span>
                </td>
                <td class="u-text-right">
                    <?php if ($entry['amount_class'] === 'error'): ?>
                        <span class="u-text-error"><?= e($entry['amount']) ?></span>
                    <?php elseif ($entry['amount_class'] === 'success'): ?>
                        <span class="u-text-success"><?= e($entry['amount']) ?></span>
                    <?php else: ?>
                        <?= e($entry['amount']) ?>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
    </tbody>
</table>

<?php
$pageUrl = static fn (int $target): string => $pageQuery(['page' => $target]);
$pagerLabels = ['Newer', 'Older'];
include __DIR__ . '/../../../partials/pager.php';
?>

<div class="notice notice--info notice--full">
    Append-only: entries can never be edited or deleted. Corrections are new reversing entries. The nightly invariant check reconciles this ledger against every pool and wallet.
</div>

<?php include __DIR__ . '/../../../partials/footer.php'; ?>
