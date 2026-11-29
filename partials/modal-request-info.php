<?php

declare(strict_types=1);

/**
 * "Request more info" dialog on Moderator → "Verification — Detail" (349:134).
 *
 * A real POST form: the note is what the applicant reads when they answer.
 * Open with a trigger carrying data-modal-open="request-info"; the host page
 * loads /js/modal.js. Without JavaScript the trigger is a link to ?ask=1,
 * and the host page renders the dialog open for that and after a refused
 * note, so the form still works.
 *
 * @var int    $recordId   the membership the request posts to
 * @var string $infoApplicant the applicant's name
 * @var bool   $isHome     a home application (answered by signing in) or not
 * @var int    $noteMax    the longest note allowed
 * @var string $infoNote   what was typed, after a refusal
 * @var array  $infoErrors per-field messages from the last attempt
 * @var bool   $openInfo   render the dialog open
 */

$infoErrors = $infoErrors ?? [];
$infoNote   = $infoNote ?? '';
$openInfo   = ($openInfo ?? false) || $infoErrors !== [];

$suggestions = $isHome
    ? ['A clearer photo of the front of your NIC', 'A proof of address that shows your name and this division', 'Please bring your original NIC to me in person']
    : ['A clearer photo of your proof of stay', 'Proof that shows your name and an address in this division', 'Proof that is still current'];

?>
<dialog class="modal" id="request-info" aria-labelledby="request-info-title" <?= $openInfo ? 'open' : '' ?>>
    <div class="modal__head">
        <h2 class="modal__title" id="request-info-title">Request more info</h2>
        <button class="modal__close" type="button" data-modal-close aria-label="Close">
            <svg class="icon icon--sm" aria-hidden="true"><use href="#icon-x"></use></svg>
        </button>
    </div>

    <p class="record-meta">
        Tell <?= e($infoApplicant) ?> what you need before you can decide. The application stays in
        your queue as <strong>More info requested</strong> until they answer, and you can still
        approve or reject it at any time.
    </p>

    <form class="stack" method="post" action="<?= base_url() ?>/moderator/verifications/<?= e((string) $recordId) ?>/request-info" novalidate>
        <?= csrf_field() ?>

        <div class="field">
            <label class="field__label" for="info-note">What do you need from the applicant?</label>
            <textarea
                class="input"
                id="info-note"
                name="info_note"
                rows="4"
                aria-describedby="info-note-hint"
                <?= isset($infoErrors['info_note']) ? 'aria-invalid="true"' : '' ?>
            ><?= e($infoNote) ?></textarea>
            <p class="field__hint" id="info-note-hint">
                For example: <?= e(implode(' · ', $suggestions)) ?>. Up to <?= e((string) $noteMax) ?> characters.
            </p>
            <?= field_error($infoErrors, 'info_note') ?>
        </div>

        <p class="notice notice--info">
            <svg class="icon icon--sm" aria-hidden="true"><use href="#icon-info"></use></svg>
            <?php if ($isHome): ?>
                They are emailed your note, and see it when they next sign in. They can reply and send new documents.
            <?php else: ?>
                They are notified in Mithra and can reply and send new proof from their temporary-community page.
            <?php endif; ?>
        </p>

        <div class="modal__footer">
            <button class="btn btn--ghost" type="button" data-modal-close>Cancel</button>
            <button class="btn btn--primary" type="submit">Send request</button>
        </div>
    </form>
</dialog>
