<?php
/**
 * Staff past-paper library. Variables: $papers, $grade
 */
use App\Controllers\PastPaperController;
use App\Services\TopicService;
$h = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title"><?= te('Past papers') ?></h1>
        <p class="text-sm text-muted"><?= te('Term tests, model papers and marking schemes by grade. Students see published papers of their own grade once the month is paid.') ?></p>
    </div>
    <div class="page-header__actions">
        <a href="<?= BASE_URL ?>/past-papers/create<?= $grade ? '?grade=' . (int) $grade : '' ?>" class="btn btn--primary"><?= te('Add a past paper') ?></a>
    </div>
</div>

<div class="mb-3" style="display:flex; flex-wrap:wrap; gap:.5rem;">
    <a class="btn btn--sm <?= $grade === 0 ? 'btn--primary' : 'btn--ghost' ?>" href="<?= BASE_URL ?>/past-papers"><?= te('All grades') ?></a>
    <?php for ($g = 6; $g <= 11; $g++): ?>
        <a class="btn btn--sm <?= $grade === $g ? 'btn--primary' : 'btn--ghost' ?>" href="<?= BASE_URL ?>/past-papers?grade=<?= $g ?>"><?= te('Grade {n}', ['n' => $g]) ?></a>
    <?php endfor; ?>
</div>

<div class="card"><div class="card__body" style="overflow-x:auto;">
<?php if ($papers === []): ?>
    <p class="text-muted" style="margin:0;"><?= te('No papers yet.') ?></p>
<?php else: ?>
    <table class="table">
        <thead><tr><th><?= te('Grade') ?></th><th><?= te('Paper') ?></th><th><?= te('Year') ?></th><th><?= te('Medium') ?></th><th><?= te('Topic (unit)') ?></th><th><?= te('Status') ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($papers as $p): ?>
            <tr>
                <td><?= (int) $p['grade'] ?></td>
                <td><strong><?= $h($p['title']) ?></strong><br><span class="text-xs text-muted"><?= te(PastPaperController::TYPES[$p['paper_type']] ?? 'Other') ?></span></td>
                <td><?= (int) $p['year'] ?></td>
                <td><?= te(PastPaperController::MEDIA[$p['medium']] ?? '') ?></td>
                <td><?= $p['topic_title'] ? $h(TopicService::label(['title' => $p['topic_title'], 'title_si' => $p['topic_title_si'], 'unit_no' => $p['topic_unit']])) : '&ndash;' ?></td>
                <td>
                    <span class="badge <?= $p['status'] === 'published' ? 'badge--success' : 'badge--secondary' ?>"><?= $p['status'] === 'published' ? te('Published') : te('Draft') ?></span>
                    <?php if ($p['answers_path']): ?><br><span class="text-xs text-muted"><?= (int) $p['show_answers'] === 1 ? te('Marking scheme released') : te('Marking scheme hidden') ?></span><?php endif; ?>
                </td>
                <td style="white-space:nowrap;">
                    <a class="btn btn--ghost btn--sm" href="<?= BASE_URL ?>/past-papers/<?= (int) $p['id'] ?>/file/paper"><?= te('Paper') ?></a>
                    <?php if ($p['answers_path']): ?><a class="btn btn--ghost btn--sm" href="<?= BASE_URL ?>/past-papers/<?= (int) $p['id'] ?>/file/answers"><?= te('Marking scheme') ?></a><?php endif; ?>
                    <button type="button" class="btn btn--ghost btn--sm" onclick="var b=document.getElementById('editPaper<?= (int) $p['id'] ?>'); b.hidden=!b.hidden;"><?= te('Edit') ?></button>
                    <?php
                    $actions = $p['status'] === 'published' ? ['draft' => te('Unpublish')] : ['publish' => te('Publish')];
                    if ($p['answers_path']) {
                        $actions += (int) $p['show_answers'] === 1 ? ['answers_off' => te('Hide marking scheme')] : ['answers_on' => te('Release marking scheme')];
                    }
                    $actions['archive'] = te('Remove');
                    foreach ($actions as $to => $label): ?>
                        <form method="POST" action="<?= BASE_URL ?>/past-papers/<?= (int) $p['id'] ?>/status" style="display:inline;"<?= $to === 'archive' ? ' data-confirm="' . te('Remove this paper? Students will stop seeing it.') . '"' : '' ?>>
                            <?= csrfField() ?><input type="hidden" name="to" value="<?= $h($to) ?>">
                            <button type="submit" class="btn btn--ghost btn--sm"><?= $label ?></button>
                        </form>
                    <?php endforeach; ?>
                </td>
            </tr>
            <tr id="editPaper<?= (int) $p['id'] ?>" hidden>
                <td colspan="7" style="background:var(--surface-sunken);">
                    <form method="POST" action="<?= BASE_URL ?>/past-papers/<?= (int) $p['id'] ?>/update" enctype="multipart/form-data" style="display:grid; gap:.75rem; max-width:min(720px, calc(100vw - 7rem)); position:sticky; left:1rem;">
                        <?= csrfField() ?>
                        <label class="form-label" style="margin:0;"><?= te('Title') ?> *
                            <input type="text" name="title" class="form-control" maxlength="255" required value="<?= $h($p['title']) ?>"></label>
                        <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(140px,1fr)); gap:.75rem;">
                            <label class="form-label" style="margin:0;"><?= te('Grade') ?>
                                <input type="number" name="grade" class="form-control" min="1" max="13" required value="<?= (int) $p['grade'] ?>"></label>
                            <label class="form-label" style="margin:0;"><?= te('Year') ?>
                                <input type="number" name="year" class="form-control" min="1990" max="<?= (int) date('Y') + 1 ?>" required value="<?= (int) $p['year'] ?>"></label>
                            <label class="form-label" style="margin:0;"><?= te('Paper type') ?>
                                <select name="paper_type" class="form-control"><?php foreach (PastPaperController::TYPES as $k => $l): ?><option value="<?= $h($k) ?>" <?= $k === $p['paper_type'] ? 'selected' : '' ?>><?= te($l) ?></option><?php endforeach; ?></select></label>
                            <label class="form-label" style="margin:0;"><?= te('Medium') ?>
                                <select name="medium" class="form-control"><?php foreach (PastPaperController::MEDIA as $k => $l): ?><option value="<?= $h($k) ?>" <?= $k === $p['medium'] ? 'selected' : '' ?>><?= te($l) ?></option><?php endforeach; ?></select></label>
                        </div>
                        <label class="form-label" style="margin:0;"><?= $p['answers_path'] ? te('Put another marking scheme in its place') : te('Add the marking scheme') ?>
                            <input type="file" name="answers_file" class="form-control" data-max-mb="15" accept=".pdf,.png,.jpg,.jpeg"></label>
                        <div><button type="submit" class="btn btn--primary btn--sm"><?= te('Save changes') ?></button></div>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>
</div></div>
