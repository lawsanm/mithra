<?php

declare(strict_types=1);

/**
 * "Escalate to Admin" on a damage case; ?dialog=escalate opens it without
 * JavaScript.
 *
 * @var array  $case   id
 * @var array  $draft  reason
 * @var array  $errors per-field messages
 * @var string $dialog 'escalate' renders it open
 */

?>
<dialog class="modal" id="case-escalate" aria-labelledby="case-escalate-title"<?= $dialog === 'escalate' ? ' open' : '' ?>>
    <div class="modal__head">
        <h2 class="modal__title" id="case-escalate-title">Escalate to Admin</h2>
        <button class="modal__close" type="button" data-modal-close aria-label="Close">
            <svg class="icon icon--sm" aria-hidden="true"><use href="#icon-x"></use></svg>
        </button>
    </div>
    <form class="stack" method="post" action="<?= base_url() ?>/moderator/cases/<?= e((string) $case['id']) ?>/escalate" novalidate>
        <?= csrf_field() ?>
        <p class="notice notice--warning">
            <svg class="icon icon--sm" aria-hidden="true"><use href="#icon-alert-triangle"></use></svg>
            You cannot take the case back. The Admin’s ruling is final.
        </p>
        <div class="field">
            <label class="field__label" for="case-reason">Reason</label>
            <textarea class="textarea" id="case-reason" name="reason" rows="3"><?= e($draft['reason']) ?></textarea>
            <?= field_error($errors, 'reason') ?>
        </div>
        <div class="modal__footer">
            <button class="btn btn--ghost" type="button" data-modal-close>Cancel</button>
            <button class="btn btn--primary" type="submit">Escalate</button>
        </div>
    </form>
</dialog>
