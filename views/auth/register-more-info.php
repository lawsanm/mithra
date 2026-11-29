<?php

declare(strict_types=1);

/**
 * Sign-up, answering the moderator: the question they asked and the form
 * that answers it (Plan §18.1). Built from the registration screens' parts —
 * Figma: Common → "Register — Step 2" (93:187) and "Register — Pending
 * Review" (93:240) — for the "Request more info" action on Moderator →
 * "Verification — Detail" (349:134).
 *
 * A pending account cannot sign in, so the sign-in screen sends an applicant
 * here once their password is proved, and nowhere else (AuthController).
 * Every part of the answer is optional except that it must contain something.
 *
 * @var string $firstName     the applicant's first name
 * @var string $divisionName  the division they applied to
 * @var string $moderatorName who asked
 * @var string $askedOn       when they asked, already formatted
 * @var string $note          what they asked for
 * @var string $reply         the applicant's note, sent back after a problem
 * @var int    $noteMax       the longest note allowed
 * @var array  $errors        per-field messages, plus 'form'
 * @var array|null $flash
 */

$errors = $errors ?? [];
$reply  = $reply ?? '';

$pageTitle = 'More information needed';
$navActive = '';
$pageClass = 'page--auth';

$chrome = 'public';
include __DIR__ . '/../../partials/header.php';

?>

<h1 class="auth-title">More information needed</h1>

<?php
$wizardSteps = [1 => 'Personal & division info', 2 => 'Document upload', 3 => 'Application review'];
$wizardStep  = 3;
$wizardClass = 'wizard--center';
include __DIR__ . '/../../partials/wizard-steps.php';
?>

<form class="form-card form-card--auth form-card--register" method="post" action="<?= base_url() ?>/register/more-info" enctype="multipart/form-data" novalidate>
    <?= csrf_field() ?>

    <?php include __DIR__ . '/../../partials/flash.php'; ?>

    <?php if (isset($errors['form'])): ?>
        <p class="notice notice--error" role="alert">
            <svg class="icon icon--sm" aria-hidden="true"><use href="#icon-info"></use></svg>
            <?= e($errors['form']) ?>
        </p>
    <?php endif; ?>

    <p class="pending-card__lede">
        Hi <?= e($firstName) ?>. <?= e($moderatorName) ?>, the <?= e($divisionName) ?> moderator,
        needs a little more before approving your application.
    </p>

    <section class="panel">
        <h2 class="panel__title">What your moderator asked</h2>
        <p><?= nl2br(e($note)) ?></p>
        <p class="record-meta">Asked on <?= e($askedOn) ?></p>
    </section>

    <?php if ($errors !== []): ?>
        <p class="notice notice--warning">
            Files are not kept after a problem — choose any documents again.
        </p>
    <?php endif; ?>

    <div class="field">
        <label class="field__label" for="info-reply">Your reply (optional)</label>
        <textarea
            class="input"
            id="info-reply"
            name="info_reply"
            rows="4"
            <?= isset($errors['info_reply']) ? 'aria-invalid="true"' : '' ?>
        ><?= e($reply) ?></textarea>
        <?= field_error($errors, 'info_reply') ?>
    </div>

    <p class="form-card__legend">Send new documents, if you were asked for them</p>

    <?php
    $documents = [
        'nic_photo'     => ['New NIC photograph (optional)', 'Upload a clear photo of the front of your NIC'],
        'address_proof' => ['New proof of address (optional)', 'Utility bill or Grama Niladhari letter showing your division address'],
    ];
    ?>
    <?php foreach ($documents as $field => [$label, $prompt]): ?>
        <div class="field">
            <span class="field__label" id="<?= e($field) ?>-label"><?= e($label) ?></span>
            <label class="upload-drop<?= isset($errors[$field]) ? ' upload-drop--invalid' : '' ?>">
                <span class="upload-drop__glyph" aria-hidden="true">＋</span>
                <span data-upload-name><?= e($prompt) ?></span>
                <input
                    class="visually-hidden"
                    type="file"
                    name="<?= e($field) ?>"
                    accept="image/jpeg,image/png,image/webp"
                    aria-labelledby="<?= e($field) ?>-label"
                    <?= isset($errors[$field]) ? 'aria-invalid="true"' : '' ?>
                >
            </label>
            <?= field_error($errors, $field) ?>
        </div>
    <?php endforeach; ?>

    <p class="notice notice--info">
        <svg class="icon icon--sm" aria-hidden="true"><use href="#icon-info"></use></svg>
        A new document replaces the one you sent before. Only your division moderator and the Admin can see them.
    </p>

    <div class="actions">
        <a class="btn btn--ghost" href="<?= base_url() ?>/login">Not now</a>
        <button class="btn btn--primary" type="submit">Send to moderator</button>
    </div>
</form>

<?php $pageScripts = ['upload-name.js']; ?>
<?php include __DIR__ . '/../../partials/footer.php'; ?>
