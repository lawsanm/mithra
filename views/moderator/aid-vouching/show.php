<?php

declare(strict_types=1);

/**
 * One aid request — what the member asked for, and the moderator's vouch,
 * rejection or question (Plan §12.2–12.3).
 *
 * @var array $request   id, initials, name, status, status_label, meta, details, question, answer,
 *                       vouch, reason, conflict, can_decide, can_vouch, can_change
 * @var array $facts     label/value pairs
 * @var array $photos    rows: url, label
 * @var array $household other live requests from the same address, as text lines
 * @var array $draft     decision, comment, declaration
 * @var array $errors    per-field messages
 */

$pageTitle = 'Aid request — ' . $request['name'];
$navActive = 'disasters';
$action    = base_url() . '/moderator/aid-vouching/' . $request['id'];

$chrome = 'moderator';
include __DIR__ . '/../../../partials/header.php';

?>

<nav class="breadcrumb" aria-label="Breadcrumb">
    <a class="breadcrumb__link link" href="<?= base_url() ?>/moderator/aid-vouching">Aid vouching</a>
    <span class="breadcrumb__separator" aria-hidden="true">›</span>
    <span class="breadcrumb__current" aria-current="page"><?= e($request['name']) ?></span>
</nav>

<header class="record-head">
    <span class="avatar avatar--md"><?= e($request['initials']) ?></span>
    <h1 class="record-head__title"><?= e($request['name']) ?></h1>
    <span class="badge badge--<?= e($request['status']) ?>"><?= e($request['status_label']) ?></span>
</header>

<p class="record-meta"><?= e($request['meta']) ?></p>

<?php include __DIR__ . '/../../../partials/flash.php'; ?>

<?php if (isset($errors['form'])): ?>
    <p class="notice notice--error" role="alert"><?= e($errors['form']) ?></p>
<?php endif; ?>

<div class="two-col two-col--wide-main">
    <div class="stack">
        <section class="panel">
            <h2 class="panel__title">Request details</h2>
            <div class="facts">
                <?php foreach ($facts as $fact): ?>
                    <span class="fact">
                        <span class="fact__label"><?= e($fact['label']) ?></span>
                        <span class="fact__value"><?= e($fact['value']) ?></span>
                    </span>
                <?php endforeach; ?>
            </div>
            <?php if ($request['details'] !== ''): ?>
                <p class="panel__prose"><?= e($request['details']) ?></p>
            <?php endif; ?>
        </section>

        <section class="panel">
            <h2 class="panel__title">Evidence</h2>
            <?php if ($photos === []): ?>
                <p class="panel__note">The member did not attach any photos.</p>
            <?php else: ?>
                <?php $gridPhotos = $photos; include __DIR__ . '/../../../partials/photo-grid.php'; ?>
            <?php endif; ?>
        </section>

        <?php if ($request['question'] !== ''): ?>
            <section class="panel">
                <h2 class="panel__title">Question to the member</h2>
                <p class="panel__prose"><?= e($request['question']) ?></p>
                <p class="panel__note"><?= $request['answer'] === '' ? 'No answer yet.' : 'Answer: ' . e($request['answer']) ?></p>
            </section>
        <?php endif; ?>
    </div>

    <div class="stack">
        <?php if ($household !== []): ?>
            <section class="panel">
                <h2 class="panel__title">Same address, also asking</h2>
                <ul class="checklist">
                    <?php foreach ($household as $line): ?>
                        <li><span class="checklist__label"><?= e($line) ?></span></li>
                    <?php endforeach; ?>
                </ul>
                <p class="panel__note">If they need the same thing, vouch for one and reject the other.</p>
            </section>
        <?php endif; ?>

        <?php if ($request['conflict'] !== ''): ?>
            <p class="notice notice--warning">
                <svg class="icon icon--sm" aria-hidden="true"><use href="#icon-alert-triangle"></use></svg>
                <?= e($request['conflict']) ?>
            </p>
        <?php elseif ($request['can_decide']): ?>
            <form class="panel stack" id="decision" method="post" action="<?= e($action) ?>" novalidate>
                <?= csrf_field() ?>
                <h2 class="panel__title">Your decision</h2>
                <fieldset class="field">
                    <legend class="visually-hidden">Decision</legend>
                    <?php foreach (['vouch' => 'Vouch for this request', 'ask' => 'Ask the member a question', 'reject' => 'Reject the request'] as $value => $label): ?>
                        <?php if ($value !== 'vouch' || $request['can_vouch']): ?>
                            <label class="choice" for="decision-<?= e($value) ?>">
                                <input class="choice__input" type="radio" id="decision-<?= e($value) ?>" name="decision" value="<?= e($value) ?>"<?= $draft['decision'] === $value ? ' checked' : '' ?>>
                                <span><?= e($label) ?></span>
                            </label>
                        <?php endif; ?>
                    <?php endforeach; ?>
                    <?= field_error($errors, 'decision') ?>
                </fieldset>
                <div class="field">
                    <label class="field__label" for="vouch-comment">Comment, question or reason</label>
                    <textarea class="textarea" id="vouch-comment" name="comment" rows="4"><?= e($draft['comment']) ?></textarea>
                    <span class="field__hint">The member sees this. A vouch also goes to the Sponsor Liaison.</span>
                    <?= field_error($errors, 'comment') ?>
                </div>
                <?php if ($request['can_vouch']): ?>
                    <div class="field">
                        <label class="cluster">
                            <input type="checkbox" name="declaration" value="1"<?= $draft['declaration'] === '1' ? ' checked' : '' ?>>
                            <span class="checklist__label">I declare this member is not from my household or family (needed to vouch).</span>
                        </label>
                        <?= field_error($errors, 'declaration') ?>
                    </div>
                <?php endif; ?>
                <div class="actions">
                    <button class="btn btn--primary" type="submit">Send decision</button>
                </div>
            </form>
        <?php elseif ($request['can_change']): ?>
            <form class="panel stack" method="post" action="<?= e($action) ?>/vouch" novalidate>
                <?= csrf_field() ?>
                <h2 class="panel__title">Your vouch</h2>
                <div class="field">
                    <label class="field__label" for="vouch-comment">Comment</label>
                    <textarea class="textarea" id="vouch-comment" name="comment" rows="4"><?= e($draft['comment']) ?></textarea>
                    <span class="field__hint">You can change or withdraw it until the Sponsor Liaison decides.</span>
                    <?= field_error($errors, 'comment') ?>
                </div>
                <div class="actions">
                    <button class="btn btn--primary" type="submit">Save changes</button>
                </div>
            </form>
            <form method="post" action="<?= e($action) ?>/withdraw"
                data-confirm="Withdraw your vouch? The request comes back to your queue." novalidate>
                <?= csrf_field() ?>
                <button class="btn btn--ghost u-text-error" type="submit">Withdraw vouch</button>
            </form>
        <?php else: ?>
            <section class="panel">
                <h2 class="panel__title">Outcome</h2>
                <?php if ($request['vouch'] !== ''): ?>
                    <p class="panel__prose">Vouch: <?= e($request['vouch']) ?></p>
                <?php endif; ?>
                <p class="panel__note"><?= e($request['reason'] === '' ? 'This request is no longer waiting for you.' : $request['reason']) ?></p>
            </section>
        <?php endif; ?>
    </div>
</div>

<?php $pageScripts = ['confirm.js']; ?>
<?php include __DIR__ . '/../../../partials/footer.php'; ?>
