<?php

declare(strict_types=1);

/**
 * Verification detail — one applicant's file, and the moderator's decision on
 * it. Approve and Reject are two POST forms carrying a CSRF token, so the
 * screen works without JavaScript (§7.3, §11).
 *
 * The NIC photograph and proof of address are the applicant's own uploads
 * (Plan §18.1), served through the access-checked photo proxy to this
 * division's moderator and the Admin only (Plan §25.3). "Request more info"
 * opens a dialog (partials/modal-request-info.php) whose note the applicant
 * answers; the application keeps waiting meanwhile, so Approve and Reject stay
 * available. The checklist is the moderator's own aid and is not recorded, so
 * it is not rendered as a form field.
 *
 * @var array $documents label/url pairs for the submitted documents
 * @var array $applicant initials, name, status, status_label, submitted
 * @var array $facts     label/value pairs describing the application
 * @var bool  $decided   whether this application has already been decided
 * @var int   $recordId  the membership id the decisions post to
 * @var string $kind     Home community, Temporary community or Temporary extension
 * @var array|null $infoRequest awaiting, note, asked_on, replied_on, reply — or null
 * @var int    $noteMax    the longest request note allowed
 * @var array  $infoErrors refusals of the last request note, to reopen the dialog
 * @var string $infoNote   the refused note, sent back
 * @var bool   $openInfo   show the request dialog open (?ask=1, without JavaScript)
 * @var array|null $flash
 */

$applicant = ($applicant ?? []) + [
    'initials'     => '?',
    'name'         => 'Verification',
    'status'       => 'info',
    'status_label' => 'Unknown',
    'submitted'    => '',
];
$facts     = $facts ?? [];
$decided   = $decided ?? true;
$recordId  = (int) ($recordId ?? 0);
$kind      = (string) ($kind ?? 'Home community');
$isHome    = $kind === 'Home community';
$infoRequest = $infoRequest ?? null;
$noteMax     = (int) ($noteMax ?? VerificationService::INFO_NOTE_MAX);

$pageTitle = (string) $applicant['name'];
$navActive = 'verifications';

$chrome = 'moderator';
include __DIR__ . '/../../../partials/header.php';

?>

<nav class="breadcrumb" aria-label="Breadcrumb">
    <a class="breadcrumb__link link" href="<?= base_url() ?>/moderator/verifications">Verifications</a>
    <span class="breadcrumb__separator" aria-hidden="true">›</span>
    <span class="breadcrumb__current" aria-current="page"><?= e((string) $applicant['name']) ?></span>
</nav>

<header class="record-head">
    <span class="avatar avatar--lg"><?= e((string) $applicant['initials']) ?></span>
    <h1 class="record-head__title"><?= e((string) $applicant['name']) ?></h1>
    <span class="badge badge--<?= e((string) $applicant['status']) ?>"><?= e((string) $applicant['status_label']) ?></span>
</header>

<p class="record-meta"><?= e((string) $applicant['submitted']) ?></p>

<?php include __DIR__ . '/../../../partials/flash.php'; ?>

<div class="stack stack--loose" id="decision">

    <div class="two-col two-col--wide-main">
        <div class="stack">

            <section class="panel">
                <h2 class="panel__title">Application details</h2>
                <div class="facts">
                    <?php foreach ($facts as $fact): ?>
                        <span class="fact">
                            <span class="fact__label"><?= e($fact['label']) ?></span>
                            <span class="fact__value"><?= e($fact['value']) ?></span>
                        </span>
                    <?php endforeach; ?>
                </div>
            </section>

            <section class="panel">
                <h2 class="panel__title">Submitted proof</h2>
                <?php if ($documents === []): ?>
                    <p class="demo-note">
                        No documents are on file for this application. Ask to see the original NIC
                        and a proof of address before approving.
                    </p>
                <?php else: ?>
                    <?php $gridPhotos = $documents; include __DIR__ . '/../../../partials/photo-grid.php'; ?>
                <?php endif; ?>
            </section>

        </div>

        <div class="stack">

            <?php if ($infoRequest !== null): ?>
                <section class="panel" aria-labelledby="info-request-title">
                    <h2 class="panel__title" id="info-request-title">More information</h2>
                    <p class="line-item">
                        <span class="line-item__label">You asked on <?= e($infoRequest['asked_on']) ?></span>
                        <span class="badge badge--<?= $infoRequest['awaiting'] ? 'info' : 'success' ?>">
                            <?= $infoRequest['awaiting'] ? 'Waiting for the applicant' : 'Answered ' . e($infoRequest['replied_on']) ?>
                        </span>
                    </p>
                    <p><?= nl2br(e($infoRequest['note'])) ?></p>
                    <?php if (!$infoRequest['awaiting']): ?>
                        <p class="record-meta"><strong>Their reply:</strong></p>
                        <p><?= $infoRequest['reply'] === '' ? 'No note — check the documents they sent again under Submitted proof.' : nl2br(e($infoRequest['reply'])) ?></p>
                    <?php endif; ?>
                </section>
            <?php endif; ?>

            <section class="panel">
                <h2 class="panel__title">Before you approve</h2>
                <?php if ($isHome): ?>
                    <ul class="checklist">
                        <li><span class="checklist__label">The NIC matches the name on the application.</span></li>
                        <li><span class="checklist__label">The address is inside this GN division.</span></li>
                        <li><span class="checklist__label">Somebody in the division knows this person.</span></li>
                    </ul>
                    <p class="record-meta">
                        Approving opens the account, lets this member sign in and credits the
                        <?= e((string) VerificationService::WELCOME_BONUS) ?>-point welcome bonus from the Sponsor Pool.
                    </p>
                <?php else: ?>
                    <ul class="checklist">
                        <li><span class="checklist__label">The proof names this member.</span></li>
                        <li><span class="checklist__label">The stay it shows is inside this GN division.</span></li>
                        <li><span class="checklist__label">The proof is current.</span></li>
                    </ul>
                    <p class="record-meta">
                        <?php if ($kind === 'Temporary extension'): ?>
                            Approving extends the membership by <?= e((string) CommunityService::TERM_MONTHS) ?> months.
                        <?php else: ?>
                            Approving lets this verified member browse, list and borrow here for
                            <?= e((string) CommunityService::TERM_MONTHS) ?> months. Their home community is unchanged.
                        <?php endif; ?>
                    </p>
                <?php endif; ?>
            </section>

        </div>
    </div>

    <?php if ($decided): ?>
        <p class="notice notice--info">
            <svg class="icon icon--sm" aria-hidden="true"><use href="#icon-info"></use></svg>
            This application has been decided. Nothing further is needed here.
        </p>
    <?php else: ?>
        <div class="actions">
            <form class="stack" method="post" action="<?= base_url() ?>/moderator/verifications/<?= e((string) $recordId) ?>/reject" novalidate>
                <?= csrf_field() ?>
                <div class="field">
                    <label class="field__label" for="reject-reason">Reason for the member<?= $isHome ? ' (optional)' : '' ?></label>
                    <input class="input" type="text" id="reject-reason" name="reason">
                </div>
                <button class="btn btn--ghost" type="submit">Reject</button>
            </form>

            <a class="btn btn--ghost" href="?ask=1#request-info" data-modal-open="request-info">
                <?= $infoRequest !== null && $infoRequest['awaiting'] ? 'Change request' : 'Request more info' ?>
            </a>

            <form method="post" action="<?= base_url() ?>/moderator/verifications/<?= e((string) $recordId) ?>/approve" novalidate>
                <?= csrf_field() ?>
                <button class="btn btn--primary" type="submit"><?= e($kind === 'Temporary extension' ? 'Approve extension' : 'Approve membership') ?></button>
            </form>
        </div>
    <?php endif; ?>

</div>

<?php if (!$decided): ?>
    <?php $infoApplicant = (string) $applicant['name']; include __DIR__ . '/../../../partials/modal-request-info.php'; ?>
<?php endif; ?>

<?php $pageScripts = ['modal.js']; ?>
<?php include __DIR__ . '/../../../partials/footer.php'; ?>
