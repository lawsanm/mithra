<?php

declare(strict_types=1);

/**
 * "Request more info" on a damage case. The trigger is a link to
 * ?dialog=info, so it works without JavaScript (see public/js/modal.js).
 *
 * @var array  $case   id
 * @var array  $draft  audience, question
 * @var array  $errors per-field messages
 * @var string $dialog 'info' renders it open
 */

?>
<dialog class="modal" id="case-info" aria-labelledby="case-info-title"<?= $dialog === 'info' ? ' open' : '' ?>>
    <div class="modal__head">
        <h2 class="modal__title" id="case-info-title">Request more information</h2>
        <button class="modal__close" type="button" data-modal-close aria-label="Close">
            <svg class="icon icon--sm" aria-hidden="true"><use href="#icon-x"></use></svg>
        </button>
    </div>
    <form class="stack" method="post" action="<?= base_url() ?>/moderator/cases/<?= e((string) $case['id']) ?>/request-info" novalidate>
        <?= csrf_field() ?>
        <div class="field">
            <label class="field__label" for="case-audience">Who to ask</label>
            <select class="input" id="case-audience" name="audience">
                <?php foreach (DamageCaseService::AUDIENCES as $value => $label): ?>
                    <option value="<?= e($value) ?>"<?= $draft['audience'] === $value ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
            <?= field_error($errors, 'audience') ?>
        </div>
        <div class="field">
            <label class="field__label" for="case-question">What you need</label>
            <textarea class="textarea" id="case-question" name="question" rows="3" placeholder="Please bring the charger and the original box to our meeting…"><?= e($draft['question']) ?></textarea>
            <span class="field__hint">They get this as a notification and answer when you meet.</span>
            <?= field_error($errors, 'question') ?>
        </div>
        <div class="modal__footer">
            <button class="btn btn--ghost" type="button" data-modal-close>Cancel</button>
            <button class="btn btn--primary" type="submit">Send request</button>
        </div>
    </form>
</dialog>
