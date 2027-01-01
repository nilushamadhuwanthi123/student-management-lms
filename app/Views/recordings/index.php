<?php
/**
 * Class Recordings, as the teacher sees them.
 *
 * Deliberately its own page, not a tab inside Class material -- the
 * client asked for recordings to live apart from homework, quizzes,
 * assignments and general material.
 */

$class      = $class ?? [];
$recordings = $recordings ?? [];
$e = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>

<div class="page-header">
    <div>
        <h1 class="page-header__title"><?= te('Class Recordings') ?></h1>
        <p class="text-sm text-muted">
            <?= $e($class['class_name'] ?? '') ?>
            <?php if (!empty($class['institute_name'])): ?>
                &middot; <?= $e($class['institute_name']) ?>
            <?php endif; ?>
        </p>
    </div>
    <div class="page-header__actions">
        <a href="<?= BASE_URL ?>/classes" class="btn btn--ghost">&larr; <?= te('Classes') ?></a>
        <a href="<?= BASE_URL ?>/classes/<?= (int) $class['id'] ?>/recordings/create" class="btn btn--primary">
            + <?= te('Add a recording') ?>
        </a>
    </div>
</div>

<div class="card">
    <?php if ($recordings === []): ?>
        <div style="padding:3rem 1.5rem; text-align:center;">
            <div style="font-size:2.5rem;">&#127909;</div>
            <h4 style="margin:.75rem 0 .35rem;"><?= te('No recordings posted yet') ?></h4>
            <p class="text-sm text-muted" style="margin:0 0 1.25rem;">
                <?= te('Paste a YouTube or Google Drive link, and the class will see it here.') ?>
            </p>
            <a href="<?= BASE_URL ?>/classes/<?= (int) $class['id'] ?>/recordings/create" class="btn btn--primary">
                <?= te('Add the first recording') ?>
            </a>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th><?= te('Recording') ?></th>
                        <th><?= te('Topic') ?></th>
                        <th><?= te('Lesson date') ?></th>
                        <th><?= te('Status') ?></th>
                        <th class="text-right"><?= te('Actions') ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($recordings as $r): ?>
                    <tr<?= $r['status'] === 'draft' ? ' style="opacity:.65;"' : '' ?>>
                        <td>
                            <div style="font-weight:600;"><?= $e($r['title']) ?></div>
                            <?php if (!empty($r['description'])): ?>
                                <div class="text-sm text-muted" style="max-width:46ch;"><?= $e($r['description']) ?></div>
                            <?php endif; ?>
                            <?php if (!empty($r['shared_batch'])): ?>
                                <?php /*
                                 * Say that this one was posted to the
                                 * whole grade, so the teacher does not
                                 * add it again to the next class and
                                 * end up with two of everything.
                                 */ ?>
                                <div class="text-sm" style="color:var(--primary); font-weight:600; margin-top:.25rem;">
                                    <?= te('Shared with the whole grade') ?>
                                </div>
                            <?php endif; ?>
                        </td>
                        <td class="text-sm">
                            <?= !empty($r['topic_title']) ? $e(lang_current() === 'si' && !empty($r['topic_title_si']) ? $r['topic_title_si'] : $r['topic_title']) : '&mdash;' ?>
                        </td>
                        <td class="text-sm">
                            <?= !empty($r['recording_date']) ? lang_date('j M Y', strtotime((string) $r['recording_date'])) : '&mdash;' ?>
                        </td>
                        <td>
                            <span class="badge" style="background:<?= $r['status'] === 'published' ? 'var(--success-light); color:var(--success)' : 'var(--warning-light); color:var(--warning)' ?>;">
                                <?= $r['status'] === 'published' ? te('Published') : te('Draft') ?>
                            </span>
                        </td>
                        <td class="text-right">
                            <a href="<?= $e($r['video_url']) ?>" target="_blank" rel="noopener noreferrer" class="btn btn--ghost btn--sm"><?= te('Preview') ?></a>

                            <button type="button" class="btn btn--ghost btn--sm" onclick="var b=document.getElementById('editRec<?= (int) $r['id'] ?>'); b.hidden=!b.hidden;"><?= te('Edit') ?></button>

                            <?php if ($r['status'] === 'draft'): ?>
                                <form method="POST" action="<?= BASE_URL ?>/classes/<?= (int) $class['id'] ?>/recordings/<?= (int) $r['id'] ?>/publish" style="display:inline;">
                                    <?php if (function_exists('csrfField')): ?><?= csrfField() ?><?php endif; ?>
                                    <button type="submit" class="btn btn--ghost btn--sm"><?= te('Publish') ?></button>
                                </form>
                            <?php endif; ?>

                            <form method="POST" action="<?= BASE_URL ?>/classes/<?= (int) $class['id'] ?>/recordings/<?= (int) $r['id'] ?>/archive"
                                  style="display:inline;" data-confirm="<?= te('Take this down? Students will stop seeing it.') ?>">
                                <?php if (function_exists('csrfField')): ?><?= csrfField() ?><?php endif; ?>
                                <button type="submit" class="btn btn--ghost btn--sm" style="color:var(--danger);"><?= te('Take down') ?></button>
                            </form>
                        </td>
                    </tr>
                    <tr id="editRec<?= (int) $r['id'] ?>" hidden>
                        <td colspan="5" style="background:var(--surface-sunken);">
                            <form method="POST" action="<?= BASE_URL ?>/classes/<?= (int) $class['id'] ?>/recordings/<?= (int) $r['id'] ?>/update" style="display:grid; gap:.75rem; max-width:min(720px, calc(100vw - 7rem)); position:sticky; left:1rem;">
                                <?= csrfField() ?>
                                <label class="form-label" style="margin:0;"><?= te('Title') ?> *
                                    <input type="text" name="title" class="form-control" maxlength="255" required value="<?= $e($r['title']) ?>"></label>
                                <label class="form-label" style="margin:0;"><?= te('Link') ?> *
                                    <input type="url" name="video_url" class="form-control" maxlength="1000" required value="<?= $e($r['video_url']) ?>"></label>
                                <label class="form-label" style="margin:0;"><?= te('Description') ?>
                                    <textarea name="description" class="form-control" rows="2"><?= $e($r['description'] ?? '') ?></textarea></label>
                                <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(180px,1fr)); gap:.75rem;">
                                    <label class="form-label" style="margin:0;"><?= te('Lesson date') ?>
                                        <input type="date" name="recording_date" class="form-control" value="<?= $e($r['recording_date'] ?? '') ?>"></label>
                                    <label class="form-label" style="margin:0;"><?= te("Counts against which month's fee") ?>
                                        <input type="month" name="month_year" class="form-control" required value="<?= substr((string) $r['month_year'], 0, 7) ?>"></label>
                                </div>
                                <?php if (!empty($r['shared_batch'])): ?>
                                    <label style="display:flex; gap:.5rem; align-items:center;"><input type="checkbox" name="every_class" value="1" checked> <?= te('Change it in every class it was shared with') ?></label>
                                <?php endif; ?>
                                <div><button type="submit" class="btn btn--primary btn--sm"><?= te('Save changes') ?></button></div>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
