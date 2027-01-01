<?php
/**
 * Class material, as the teacher sees it.
 *
 * Grouped by month because that is the unit the fee gate works in: a
 * student who paid for October sees October's shelf. Showing the month
 * prominently keeps the teacher's mental model and the student's the
 * same one.
 */

$class     = $class ?? [];
$materials = $materials ?? [];
$months    = $months ?? [];
$counts    = $counts ?? [];
$types     = $types ?? [];
$month     = $month ?? date('Y-m-01');

$typeIcon = [
    'recording' => '&#127909;',
    'reading'   => '&#128196;',
    'video'     => '&#127916;',
    'link'      => '&#128279;',
];
?>

<div class="page-header">
    <div>
        <h1 class="page-header__title"><?= te('Class material') ?></h1>
        <p class="text-sm text-muted">
            <?= htmlspecialchars($class['class_name'] ?? '', ENT_QUOTES, 'UTF-8') ?>
            <?php if (!empty($class['institute_name'])): ?>
                &middot; <?= htmlspecialchars($class['institute_name'], ENT_QUOTES, 'UTF-8') ?>
            <?php endif; ?>
        </p>
    </div>
    <div class="page-header__actions">
        <a href="<?= BASE_URL ?>/classes" class="btn btn--ghost">&larr; <?= te('Classes') ?></a>
    </div>
</div>

<?php
/*
 * One "Post material" button asked the teacher to decode a Type
 * dropdown before she could start, and then showed her a link box and
 * an upload box together with a paragraph explaining which to use.
 * Four jobs behind one door. They are four doors now, each saying what
 * it is for, and each opens the form already set to that kind.
 */
$mkUrl = BASE_URL . '/classes/' . (int) $class['id'] . '/materials/create?month=' . urlencode($month);
$postKinds = [
    ['recording', '&#127909;', t('Lesson recording'),  t('The Zoom recording of a class you taught.')],
    ['reading',   '&#128196;', t('Notes or a paper'),  t('A PDF or a photo: tutes, notes, a past paper.')],
    ['video',     '&#128250;', t('Lab or lesson video'), t('An experiment you filmed, or any other video.')],
    ['link',      '&#128279;', t('A link'),            t('Anything already on the web that they should read or watch.')],
];
?>
<div class="mk-pick">
    <div class="mk-pick__lead"><?= te('What are you posting? Choose one') ?></div>
    <?php /*
     * These were drawn as quiet cards and read as decoration: the
     * teacher could not tell they were the buttons. Each one now
     * carries a coloured icon chip and a button of its own at the
     * bottom, so what to press is not a guess.
     */ ?>
    <div class="mk-pick__grid">
        <?php foreach ($postKinds as [$kind, $icon, $label, $hint]): ?>
            <a class="mk-card" href="<?= $mkUrl ?>&amp;type=<?= $kind ?>">
                <span class="mk-card__top">
                    <span class="mk-card__icon" aria-hidden="true"><?= $icon ?></span>
                    <span class="mk-card__label"><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></span>
                </span>
                <span class="mk-card__hint"><?= htmlspecialchars($hint, ENT_QUOTES, 'UTF-8') ?></span>
                <span class="mk-card__go"><?= te('Add this') ?> &rarr;</span>
            </a>
        <?php endforeach; ?>
    </div>
</div>

<!-- What is on the shelf overall -->
<div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(150px,1fr)); gap:1rem; margin-bottom:1.5rem;">
    <?php foreach ($types as $key => $label): ?>
        <div class="card" style="padding:1rem;">
            <div style="font-size:1.5rem; line-height:1;"><?= $typeIcon[$key] ?? '&#128196;' ?></div>
            <div style="font-size:1.75rem; font-weight:700; color:var(--primary); margin-top:.35rem;">
                <?= (int) ($counts[$key] ?? 0) ?>
            </div>
            <div class="text-sm text-muted"><?= te((string) $label) ?></div>
        </div>
    <?php endforeach; ?>
</div>

<div class="card">
    <div class="card__header" style="display:flex; justify-content:space-between; align-items:center; gap:1rem; flex-wrap:wrap;">
        <div>
            <h3 style="margin:0;"><?= lang_date('F Y', strtotime($month)) ?></h3>
            <p class="text-sm text-muted" style="margin:.25rem 0 0;">
                <?= te("Students who have settled this month's fee can open everything below.") ?>
            </p>
        </div>

        <form method="GET" action="<?= BASE_URL ?>/classes/<?= (int) $class['id'] ?>/materials"
              style="display:flex; gap:.5rem; align-items:center;">
            <label class="form-label" for="month" style="margin:0;"><?= te('Month') ?></label>
            <select id="month" name="month" class="form-control" style="width:auto;"
                    onchange="this.form.submit()">
                <?php foreach ($months as $value => $label): ?>
                    <option value="<?= htmlspecialchars($value, ENT_QUOTES, 'UTF-8') ?>"
                        <?= $value === $month ? 'selected' : '' ?>>
                        <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <noscript><button type="submit" class="btn btn--ghost btn--sm"><?= te('Go') ?></button></noscript>
        </form>
    </div>

    <?php if ($materials === []): ?>
        <div style="padding:3rem 1.5rem; text-align:center;">
            <div style="font-size:2.5rem;">&#128230;</div>
            <h4 style="margin:.75rem 0 .35rem;"><?= htmlspecialchars(t('Nothing posted for {month} yet', ['month' => lang_date('F', strtotime($month))]), ENT_QUOTES, 'UTF-8') ?></h4>
            <p class="text-sm text-muted" style="margin:0 0 1.25rem;">
                <?= te('Post the lesson recording, the notes and any video you want the class to have.') ?>
            </p>
            <p class="text-sm text-muted" style="margin:0;"><?= te('Pick one of the four above to start.') ?></p>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th><?= te('Item') ?></th>
                        <th><?= te('Type') ?></th>
                        <th><?= te('Lesson date') ?></th>
                        <th class="text-right"><?= te('Opened by') ?></th>
                        <th><?= te('Status') ?></th>
                        <th class="text-right"><?= te('Actions') ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($materials as $m): ?>
                    <tr<?= $m['status'] === 'draft' ? ' style="opacity:.65;"' : '' ?>>
                        <td>
                            <div style="font-weight:600;">
                                <?= $typeIcon[$m['material_type']] ?? '' ?>
                                <?= htmlspecialchars($m['title'], ENT_QUOTES, 'UTF-8') ?>
                            </div>
                            <?php if (!empty($m['description'])): ?>
                                <div class="text-sm text-muted" style="max-width:46ch;">
                                    <?= htmlspecialchars($m['description'], ENT_QUOTES, 'UTF-8') ?>
                                </div>
                            <?php endif; ?>
                            <?php if (!empty($m['duration_minutes'])): ?>
                                <div class="text-sm text-muted"><?= (int) $m['duration_minutes'] ?> min</div>
                            <?php endif; ?>
                            <?php if (!empty($m['shared_batch'])): ?>
                                <?php /* Posted to the whole grade -- see recordings/index.php. */ ?>
                                <div class="text-sm" style="color:var(--primary); font-weight:600; margin-top:.25rem;">
                                    <?= te('Shared with the whole grade') ?>
                                </div>
                            <?php endif; ?>
                        </td>
                        <td class="text-sm"><?= te((string) ($types[$m['material_type']] ?? $m['material_type'])) ?></td>
                        <td class="text-sm">
                            <?= !empty($m['lesson_date']) ? lang_date('j M Y', strtotime($m['lesson_date'])) : '&mdash;' ?>
                        </td>
                        <td class="text-right">
                            <strong><?= (int) ($m['view_count'] ?? 0) === 1 ? te('1 student') : te('{n} students', ['n' => (int) ($m['view_count'] ?? 0)]) ?></strong>
                        </td>
                        <td>
                            <span class="badge" style="background:<?= $m['status'] === 'published' ? 'var(--success-light); color:var(--success)' : 'var(--warning-light); color:var(--warning)' ?>;">
                                <?= te(ucfirst($m['status'])) ?>
                            </span>
                        </td>
                        <td class="text-right">
                            <?php if (!empty($m['external_url'])): ?>
                                <a href="<?= htmlspecialchars($m['external_url'], ENT_QUOTES, 'UTF-8') ?>"
                                   target="_blank" rel="noopener noreferrer"
                                   class="btn btn--ghost btn--sm"><?= te('Open') ?></a>
                            <?php elseif (!empty($m['file_path'])): ?>
                                <a href="<?= BASE_URL ?>/materials/<?= (int) $m['id'] ?>/download"
                                   class="btn btn--ghost btn--sm"><?= te('Download') ?></a>
                            <?php endif; ?>

                            <button type="button" class="btn btn--ghost btn--sm" onclick="var b=document.getElementById('editMat<?= (int) $m['id'] ?>'); b.hidden=!b.hidden;"><?= te('Edit') ?></button>

                            <form method="POST"
                                  action="<?= BASE_URL ?>/classes/<?= (int) $class['id'] ?>/materials/<?= (int) $m['id'] ?>/archive"
                                  style="display:inline;"
                                  data-confirm="<?= te('Take this down? Students will stop seeing it.') ?>">
                                <?php if (function_exists('csrfField')): ?><?= csrfField() ?><?php endif; ?>
                                <button type="submit" class="btn btn--ghost btn--sm" style="color:var(--danger);">
                                    <?= te('Take down') ?>
                                </button>
                            </form>
                        </td>
                    </tr>
                    <tr id="editMat<?= (int) $m['id'] ?>" hidden>
                        <td colspan="6" style="background:var(--surface-sunken);">
                            <form method="POST" action="<?= BASE_URL ?>/classes/<?= (int) $class['id'] ?>/materials/<?= (int) $m['id'] ?>/update" style="display:grid; gap:.75rem; max-width:min(720px, calc(100vw - 7rem)); position:sticky; left:1rem;">
                                <?= csrfField() ?>
                                <label class="form-label" style="margin:0;"><?= te('Title') ?> *
                                    <input type="text" name="title" class="form-control" maxlength="255" required value="<?= htmlspecialchars((string) $m['title'], ENT_QUOTES, 'UTF-8') ?>"></label>
                                <?php if (!empty($m['external_url'])): ?>
                                <label class="form-label" style="margin:0;"><?= te('Link') ?> *
                                    <input type="url" name="external_url" class="form-control" maxlength="1000" required value="<?= htmlspecialchars((string) $m['external_url'], ENT_QUOTES, 'UTF-8') ?>"></label>
                                <?php endif; ?>
                                <label class="form-label" style="margin:0;"><?= te('Description') ?>
                                    <textarea name="description" class="form-control" rows="2"><?= htmlspecialchars((string) ($m['description'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea></label>
                                <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(180px,1fr)); gap:.75rem;">
                                    <label class="form-label" style="margin:0;"><?= te('Lesson date') ?>
                                        <input type="date" name="lesson_date" class="form-control" value="<?= htmlspecialchars((string) ($m['lesson_date'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"></label>
                                    <label class="form-label" style="margin:0;"><?= te("Counts against which month's fee") ?>
                                        <input type="month" name="month_year" class="form-control" required value="<?= substr((string) ($m['month_year'] ?? $month), 0, 7) ?>"></label>
                                </div>
                                <?php if (!empty($m['shared_batch'])): ?>
                                    <label style="display:flex; gap:.5rem; align-items:center;"><input type="checkbox" name="every_class" value="1" checked> <?= te('Change it in every class it was shared with') ?></label>
                                <?php endif; ?>
                                <?php if ($m['status'] === 'draft'): ?>
                                    <label style="display:flex; gap:.5rem; align-items:center;"><input type="checkbox" name="publish" value="1"> <?= te('Publish it now and tell the class') ?></label>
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

<style>
    .mk-pick { margin-bottom:1.5rem; }
    .mk-pick__lead { font-size:.72rem; font-weight:800; letter-spacing:.05em; text-transform:uppercase;
                     color:var(--text-muted); margin-bottom:.5rem; }
    .mk-pick__grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(185px,1fr)); gap:.7rem; }
    .mk-card { display:flex; flex-direction:column; gap:.45rem; padding:.95rem 1rem 1rem;
               text-decoration:none; color:inherit; cursor:pointer;
               background:var(--surface); border:2px solid var(--border);
               border-radius:14px; transition:border-color .15s ease, transform .15s ease,
               box-shadow .15s ease; }
    .mk-card:hover, .mk-card:focus-visible {
               border-color:var(--primary); transform:translateY(-2px);
               box-shadow:0 6px 18px rgba(var(--primary-rgb), .16); }
    .mk-card__top { display:flex; align-items:center; gap:.6rem; }
    .mk-card__icon { font-size:1.15rem; line-height:1; width:34px; height:34px; flex:none;
                     display:inline-flex; align-items:center; justify-content:center;
                     border-radius:9px; background:rgba(var(--primary-rgb), .12); }
    .mk-card__label { font-weight:700; font-size:.95rem; }
    .mk-card__hint { font-size:.78rem; color:var(--text-secondary); line-height:1.45; flex:1 1 auto; }
    /* The button itself, so the card cannot be mistaken for a picture. */
    .mk-card__go { align-self:flex-start; font-size:.8rem; font-weight:700;
                   color:var(--on-primary, #fff); background:var(--primary);
                   padding:.4rem .75rem; border-radius:999px; }
    .mk-card:hover .mk-card__go { filter:brightness(1.08); }
</style>
