<?php

declare(strict_types=1);

/**
 * Aid vouching queue — aid requests in this moderator's division. Each opens on
 * its own page, where the moderator vouches, asks or rejects.
 *
 * @var string $state         selected status filter
 * @var string $filterSummary count line at the end of the filter bar
 * @var array  $requests      rows: title, meta, status, status_label, awaiting, href
 * @var int    $page
 * @var bool   $hasNextPage
 */

$pageTitle = 'Aid vouching';
$navActive = 'disasters';

$chrome = 'moderator';
include __DIR__ . '/../../../partials/header.php';

?>

<nav class="breadcrumb" aria-label="Breadcrumb">
    <a class="breadcrumb__link link" href="<?= base_url() ?>/moderator/disasters">Disasters</a>
    <span class="breadcrumb__separator" aria-hidden="true">›</span>
    <span class="breadcrumb__current" aria-current="page">Aid vouching</span>
</nav>

<header class="page-header">
    <h1 class="page-header__title">Aid vouching</h1>
</header>

<?php
$filterLabels = ['' => 'All', 'awaiting' => 'Awaiting vouch', 'vouched' => 'Vouched', 'rejected' => 'Rejected'];
$filterPath   = '/moderator/aid-vouching';
include __DIR__ . '/../../../partials/queue-filters.php';
?>

<?php if ($requests === []): ?>
    <div class="empty-state">
        <span class="empty-state__icon">
            <svg class="icon icon--lg" aria-hidden="true"><use href="#icon-heart"></use></svg>
        </span>
        <p class="empty-state__title">Nothing in this queue</p>
        <p class="empty-state__body">
            No aid request matches this filter. Try “All” to see every request in your division.
        </p>
        <a class="btn btn--primary" href="<?= base_url() ?>/moderator/aid-vouching">Show all requests</a>
    </div>
<?php else: ?>
    <ul class="row-list">
        <?php foreach ($requests as $request): ?>
            <li class="list-row">
                <div class="list-row__body">
                    <span class="list-row__title"><?= e($request['title']) ?></span>
                    <span class="list-row__meta"><?= e($request['meta']) ?></span>
                </div>
                <span class="badge badge--<?= e($request['status']) ?>"><?= e($request['status_label']) ?></span>
                <a class="btn btn--ghost" href="<?= e($request['href']) ?>"><?= $request['awaiting'] ? 'Vouch' : 'Open' ?></a>
            </li>
        <?php endforeach; ?>
    </ul>

    <?php
    $pageUrl = static fn (int $target): string => base_url() . $filterPath . '?' . http_build_query(['status' => $state, 'page' => $target]);
    include __DIR__ . '/../../../partials/pager.php';
    ?>
<?php endif; ?>

<?php include __DIR__ . '/../../../partials/footer.php'; ?>
