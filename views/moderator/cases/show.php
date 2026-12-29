<?php

declare(strict_types=1);

/**
 * Damage case detail — the moderator mediating one case between lender and
 * borrower (Plan §10.5).
 *
 * When the moderator is party to the case the badge carries a "!" flag and the
 * only step open to them is "Escalate to Admin". Otherwise they mediate, and
 * escalation opens only when a recorded resolution stays unsigned.
 *
 * @var array      $case       id, title, status, status_label, meta, conflict, can_mediate, can_resolve,
 *                             can_withdraw, recorded, proposed, declared, escalation_note
 * @var array      $parties    rows: initials, name, meta
 * @var array      $statements rows: label, text
 * @var array      $evidence   photo groups: label, photos
 * @var array      $timeline   events: title, note, time
 * @var array      $signoffs   rows: name, status, status_label
 * @var array|null $resolution outcome, penalty, met, notes
 * @var array      $draft      outcome, penalty, met_on, notes, audience, question, reason
 * @var array      $errors     per-field messages
 * @var string     $dialog     'info' or 'escalate' renders that dialog open
 */

$severityLegend = 'Severity reference:  Minor = cosmetic  ·  Moderate = works, needs repair  ·  '
                . 'Major = unusable, repairable  ·  Total loss = beyond repair';

$caseUrl     = base_url() . '/moderator/cases/' . $case['id'];
$canEscalate = $case['escalation_note'] === '';

$pageTitle = $case['title'];
$navActive = 'cases';

$chrome = 'moderator';
include __DIR__ . '/../../../partials/header.php';

?>

<nav class="breadcrumb" aria-label="Breadcrumb">
    <a class="breadcrumb__link link" href="<?= base_url() ?>/moderator/cases">Damage cases</a>
    <span class="breadcrumb__separator" aria-hidden="true">›</span>
    <span class="breadcrumb__current" aria-current="page"><?= e($case['title']) ?></span>
</nav>

<header class="record-head">
    <h1 class="record-head__title"><?= e($case['title']) ?></h1>
    <span class="badge badge--<?= e($case['status']) ?>"><?= $case['conflict'] ? '! ' : '' ?><?= e($case['status_label']) ?></span>
</header>

<p class="record-meta"><?= e($case['meta']) ?></p>

<?php include __DIR__ . '/../../../partials/flash.php'; ?>

<?php if (isset($errors['form'])): ?>
    <p class="notice notice--error" role="alert"><?= e($errors['form']) ?></p>
<?php endif; ?>

<?php if ($case['conflict']): ?>
    <p class="notice notice--warning">
        <svg class="icon icon--sm" aria-hidden="true"><use href="#icon-alert-triangle"></use></svg>
        You are a party to this case, so you cannot mediate it. Hand it to an Admin before it goes further.
    </p>
<?php endif; ?>

<div class="stack stack--loose">
    <div class="two-col two-col--wide-main">
        <div class="stack">

            <section class="panel">
                <h2 class="panel__title">Parties</h2>
                <?php foreach ($parties as $party): ?>
                    <div class="media">
                        <span class="avatar avatar--md"><?= e($party['initials']) ?></span>
                        <span class="media__body">
                            <span class="media__title media__title--sm"><?= e($party['name']) ?></span>
                            <span class="media__meta"><?= e($party['meta']) ?></span>
                        </span>
                    </div>
                <?php endforeach; ?>
            </section>

            <section class="panel">
                <h2 class="panel__title">Damage report &amp; evidence</h2>
                <?php foreach ($statements as $statement): ?>
                    <p class="panel__prose"><strong><?= e($statement['label']) ?>:</strong> <?= e($statement['text']) ?></p>
                <?php endforeach; ?>

                <?php foreach ($evidence as $group): ?>
                    <div class="photo-group">
                        <span class="photo-group__label"><?= e($group['label']) ?></span>
                        <?php if ($group['photos'] === []): ?>
                            <span class="panel__note">No photos</span>
                        <?php else: ?>
                            <?php $gridPhotos = $group['photos']; include __DIR__ . '/../../../partials/photo-grid.php'; ?>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>

                <p class="panel__note"><?= e($severityLegend) ?></p>
            </section>

        </div>

        <div class="stack">

            <section class="panel">
                <h2 class="panel__title">Case timeline</h2>
                <div class="timeline">
                    <?php foreach ($timeline as $event): ?>
                        <div class="timeline__item">
                            <p class="timeline__title"><?= e($event['title']) ?></p>
                            <span class="timeline__date"><?= e($event['time']) ?></span>
                            <?php if ($event['note'] !== ''): ?>
                                <p class="panel__note"><?= e($event['note']) ?></p>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>

            <section class="panel">
                <h2 class="panel__title">Three-party sign-off</h2>
                <?php foreach ($signoffs as $signoff): ?>
                    <div class="setting-row">
                        <span class="setting-row__body">
                            <span class="setting-row__title"><?= e($signoff['name']) ?></span>
                        </span>
                        <span class="badge badge--<?= e($signoff['status']) ?>"><?= e($signoff['status_label']) ?></span>
                    </div>
                <?php endforeach; ?>
            </section>

            <?php if ($case['can_resolve']): ?>
                <form class="panel stack" id="resolution-form" method="post" action="<?= e($caseUrl) ?>/resolution" novalidate>
                    <?= csrf_field() ?>
                    <h2 class="panel__title">Mediation decision</h2>
                    <div class="field">
                        <label class="field__label" for="resolution-outcome">Outcome</label>
                        <select class="input" id="resolution-outcome" name="outcome">
                            <option value="">Choose an outcome</option>
                            <?php foreach (DamageCaseService::OUTCOMES as $value => $label): ?>
                                <option value="<?= e($value) ?>"<?= $draft['outcome'] === $value ? ' selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?= field_error($errors, 'outcome') ?>
                    </div>
                    <div class="field">
                        <label class="field__label" for="resolution-penalty">Points the borrower pays the lender</label>
                        <input class="input" type="number" id="resolution-penalty" name="penalty" value="<?= e($draft['penalty']) ?>">
                        <span class="field__hint">
                            <?php if ($case['proposed'] !== null): ?>The lender asked for <?= e(number_format($case['proposed'])) ?> pts. <?php endif; ?>
                            Declared value: <?= e(number_format($case['declared'])) ?> pts.
                        </span>
                        <?= field_error($errors, 'penalty') ?>
                    </div>
                    <div class="field">
                        <label class="field__label" for="resolution-met">Date you met both members</label>
                        <input class="input" type="date" id="resolution-met" name="met_on" value="<?= e($draft['met_on']) ?>">
                        <?= field_error($errors, 'met_on') ?>
                    </div>
                    <div class="field">
                        <label class="field__label" for="resolution-notes">What was agreed</label>
                        <textarea class="textarea" id="resolution-notes" name="notes" rows="4" placeholder="Record the agreed resolution and any points awarded…"><?= e($draft['notes']) ?></textarea>
                        <span class="field__hint">Both members read this before they sign. Points move only when both have signed.</span>
                        <?= field_error($errors, 'notes') ?>
                    </div>
                </form>
            <?php elseif ($resolution !== null): ?>
                <section class="panel">
                    <h2 class="panel__title">Mediation decision</h2>
                    <div class="facts">
                        <span class="fact"><span class="fact__label">Outcome</span><span class="fact__value"><?= e($resolution['outcome']) ?></span></span>
                        <span class="fact"><span class="fact__label">Penalty</span><span class="fact__value"><?= e($resolution['penalty']) ?></span></span>
                        <span class="fact"><span class="fact__label">Met on</span><span class="fact__value"><?= e($resolution['met']) ?></span></span>
                    </div>
                    <p class="panel__prose"><?= e($resolution['notes']) ?></p>
                </section>
            <?php endif; ?>

        </div>
    </div>

    <?php if ($case['escalation_note'] !== null): ?>
        <div class="actions">
            <?php if ($canEscalate): ?>
                <a class="btn btn--ghost" href="<?= e($caseUrl) ?>?dialog=escalate" data-modal-open="case-escalate">Escalate to Admin</a>
            <?php else: ?>
                <button class="btn btn--ghost" type="button" disabled>Escalate to Admin</button>
            <?php endif; ?>
            <?php if ($case['can_mediate']): ?>
                <a class="btn btn--ghost" href="<?= e($caseUrl) ?>?dialog=info" data-modal-open="case-info">Request more info</a>
            <?php endif; ?>
            <?php if ($case['can_withdraw']): ?>
                <form method="post" action="<?= e($caseUrl) ?>/resolution/withdraw"
                    data-confirm="Withdraw this resolution? The members will have nothing to sign until you record a new one." novalidate>
                    <?= csrf_field() ?>
                    <button class="btn btn--ghost u-text-error" type="submit">Withdraw resolution</button>
                </form>
            <?php endif; ?>
            <?php if ($case['can_resolve']): ?>
                <button class="btn btn--primary" type="submit" form="resolution-form"><?= $case['recorded'] ? 'Save changes' : 'Record resolution' ?></button>
            <?php endif; ?>
        </div>
        <?php if (!$canEscalate): ?>
            <p class="panel__note"><?= e($case['escalation_note']) ?></p>
        <?php endif; ?>
    <?php endif; ?>
</div>

<?php
if ($canEscalate) {
    include __DIR__ . '/../../../partials/modal-case-escalate.php';
}
if ($case['can_mediate']) {
    include __DIR__ . '/../../../partials/modal-case-info.php';
}
$pageScripts = ['modal.js', 'confirm.js'];
?>
<?php include __DIR__ . '/../../../partials/footer.php'; ?>
