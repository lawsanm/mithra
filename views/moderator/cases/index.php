<?php

declare(strict_types=1);

/**
 * Damage cases queue — every case this moderator is mediating or has closed,
 * filtered by status.
 *
 * @var string $state         selected status filter
 * @var string $filterSummary count line at the end of the filter bar
 * @var array  $cases         rows: title, meta, status, status_label, href
 * @var int    $page
 * @var bool   $hasNextPage
 */

$pageTitle = 'Damage cases';
$navActive = 'cases';

$chrome = 'moderator';
include __DIR__ . '/../../../partials/header.php';

?>

<header class="page-header">
    <h1 class="page-header__title">Damage cases</h1>
</header>

<?php
$filterLabels = ['' => 'All', 'open' => 'Open', 'resolved' => 'Resolved', 'escalated' => 'Escalated'];
$filterPath   = '/moderator/cases';
include __DIR__ . '/../../../partials/queue-filters.php';
?>

<?php if ($cases === []): ?>
    <div class="empty-state">
        <span class="empty-state__icon">
            <svg class="icon icon--lg" aria-hidden="true"><use href="#icon-handshake"></use></svg>
        </span>
        <p class="empty-state__title">Nothing in this queue</p>
        <p class="empty-state__body">
            No case matches this filter. Try “All” to see every damage case in your division.
        </p>
        <a class="btn btn--primary" href="<?= base_url() ?>/moderator/cases">Show all cases</a>
    </div>
<?php else: ?>
    <ul class="row-list">
        <?php foreach ($cases as $case): ?>
            <li class="list-row">
                <?php $photoUrl = $case['photo']; $photoTitle = $case['title']; $photoClass = 'thumb--sm'; include __DIR__ . '/../../../partials/item-photo.php'; ?>
                <div class="list-row__body">
                    <span class="list-row__title"><?= e($case['title']) ?></span>
                    <span class="list-row__meta"><?= e($case['meta']) ?></span>
                </div>
                <span class="badge badge--<?= e($case['status']) ?>"><?= e($case['status_label']) ?></span>
                <a class="btn btn--ghost" href="<?= e($case['href']) ?>">Open</a>
            </li>
        <?php endforeach; ?>
    </ul>

    <?php
    $pageUrl = static fn (int $target): string => base_url() . $filterPath . '?' . http_build_query(['status' => $state, 'page' => $target]);
    include __DIR__ . '/../../../partials/pager.php';
    ?>
<?php endif; ?>

<?php include __DIR__ . '/../../../partials/footer.php'; ?>
