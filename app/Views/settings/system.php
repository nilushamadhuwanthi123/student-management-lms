<?php
/**
 * Settings - System check
 *
 * Variables: $plan (database files still to apply), $missing (files the
 * database names that are not on the server), $uploadLimit (bytes),
 * $copyWorks (can the second copy of the uploads be kept), $jobRuns
 */
$plan = $plan ?? [];
$missing = $missing ?? [];
$uploadLimit = $uploadLimit ?? 0;
$copyWorks = $copyWorks ?? false;
$e = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$lamp = static fn (bool $good): string => '<span class="badge badge--' . ($good ? 'success' : 'danger') . '">' . ($good ? te('OK') : te('Needs attention')) . '</span>';
$smallUploads = $uploadLimit < 20 * 1024 * 1024;
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title"><?= te('System check') ?></h1>
        <p class="text-sm text-muted"><?= te('Look here after every new version of the site has been put on the server.') ?></p>
    </div>
</div>

<div class="card mb-3">
    <div class="d-flex justify-between items-center mb-1"><h3 style="margin:0;"><?= te('Database') ?></h3><?= $lamp($plan === []) ?></div>
    <?php if ($plan === []): ?>
        <p class="text-sm text-muted" style="margin:0;"><?= te('The database matches the site.') ?></p>
    <?php else: ?>
        <p><?= te('The site is newer than its database, so some pages do not work yet. Press the button to add what is missing. It only adds: no student, payment or setting is removed.') ?></p>
        <p class="text-sm text-muted"><?= te('If the server has a backup, take one first.') ?></p>
        <form method="POST" action="<?= BASE_URL ?>/settings/system/update-database" data-confirm="<?= te('Update the database now?') ?>">
            <?= csrfField() ?>
            <button type="submit" class="btn btn--primary"><?= te('Update the database') ?> (<?= count($plan) ?>)</button>
        </form>
        <p class="text-xs text-muted" style="margin:.75rem 0 0;"><?= $e(implode(', ', $plan)) ?></p>
    <?php endif; ?>
</div>

<div class="card mb-3">
    <div class="d-flex justify-between items-center mb-1"><h3 style="margin:0;"><?= te('Photos and files') ?></h3><?= $lamp($missing === []) ?></div>
    <?php if ($missing === []): ?>
        <p class="text-sm text-muted" style="margin:0;"><?= te('Every photo and file the site uses is on the server.') ?></p>
    <?php else: ?>
        <p><?= te('{n} files are not on the server any more. Put the "uploads" folder back from a backup, or open each one below and upload it again.', ['n' => count($missing)]) ?></p>
        <div style="overflow-x:auto;"><table class="table">
            <thead><tr><th><?= te('What') ?></th><th><?= te('Name') ?></th><th><?= te('File') ?></th><th></th></tr></thead>
            <tbody>
            <?php foreach (array_slice($missing, 0, 200) as $m): ?>
                <tr>
                    <td><?= te($m['what']) ?></td>
                    <td><?= $m['name'] !== '' ? $e($m['name']) : '&mdash;' ?></td>
                    <td class="text-xs text-muted"><?= $e($m['path']) ?></td>
                    <td class="text-right"><a class="btn btn--ghost btn--xs" href="<?= BASE_URL . $e($m['fix']) ?>"><?= te('Open') ?></a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>
</div>

<div class="card mb-3">
    <div class="d-flex justify-between items-center mb-1"><h3 style="margin:0;"><?= te('Second copy of the uploads') ?></h3><?= $lamp($copyWorks) ?></div>
    <p class="text-sm text-muted" style="margin:0;"><?= $copyWorks
        ? te('Every uploaded file is also kept beside the site\'s folder. If a new version replaces the folder, the files are brought back by themselves.')
        : te('The server does not let the site keep a second copy beside its own folder. Ask whoever looks after the server to set FILES_COPY_DIR in .env to a folder the site can write to. Until then, never delete the "uploads" folders when putting up a new version.') ?></p>
</div>

<div class="card mb-3">
    <div class="d-flex justify-between items-center mb-1"><h3 style="margin:0;"><?= te('Largest file the server accepts') ?></h3><?= $lamp(!$smallUploads) ?></div>
    <p class="text-sm text-muted" style="margin:0;"><?= $e(format_bytes($uploadLimit)) ?><?php if ($smallUploads): ?>.
        <?= te('That is too small for most videos and some PDFs. Ask whoever looks after the server to set upload_max_filesize and post_max_size to 40M.') ?><?php endif; ?></p>
</div>

<?php
$jobRuns = $jobRuns ?? ['last' => null, 'timer' => null];
$timerWorks = $jobRuns['timer'] !== null && strtotime($jobRuns['timer']) > time() - 86400;
?>
<div class="card mb-3">
    <div class="d-flex justify-between items-center mb-1"><h3 style="margin:0;"><?= te('Things done at a set time') ?></h3><?= $lamp(true) ?></div>
    <p class="text-sm text-muted" style="margin:0;">
        <?= te('Notices set for later, reminders, seminar alerts and the daily check of unpaid fees.') ?>
        <?= $jobRuns['last'] !== null ? te('Last done: {when}.', ['when' => lang_date('j M Y, g:i a', $jobRuns['last'])]) : te('Not done yet. It starts by itself in a moment.') ?>
        <?= $timerWorks
            ? te('The server\'s own timer does this.')
            : te('The server\'s own timer is not set up, so the site does this whenever somebody opens a page. Late at night it can be a little late. To be exact, ask whoever looks after the server to run bin/run_jobs.php every ten minutes.') ?>
    </p>
</div>
