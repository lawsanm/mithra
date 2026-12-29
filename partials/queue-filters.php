<?php

declare(strict_types=1);

/**
 * Status pills above a moderator queue, with a count line at the end.
 *
 * @var array<string, string> $filterLabels  status => label; '' is every status
 * @var string                $state         the selected status
 * @var string                $filterPath    the queue's path, e.g. /moderator/cases
 * @var string                $filterSummary
 */

?>
<div class="filter-bar">
    <ul class="filter-pills">
        <?php foreach ($filterLabels as $filterState => $filterLabel): ?>
            <li>
                <a class="pill<?= $filterState === $state ? ' pill--active' : '' ?>"
                   href="<?= e(base_url() . $filterPath . ($filterState === '' ? '' : '?status=' . rawurlencode($filterState))) ?>"
                   <?= $filterState === $state ? 'aria-current="true"' : '' ?>
                ><?= e($filterLabel) ?></a>
            </li>
        <?php endforeach; ?>
    </ul>
    <span class="filter-bar__count"><?= e($filterSummary) ?></span>
</div>
