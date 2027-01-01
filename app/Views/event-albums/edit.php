<?php
/**
 * Edit an album: its details, and the photos already in it.
 *
 * The photos are managed in place -- remove one, make one the cover --
 * rather than on a second page, because the person doing it is looking
 * at the pictures and deciding as they go.
 */
$album = $album ?? [];
$photos = $photos ?? [];
$types = $types ?? [];
$institutes = $institutes ?? [];
$e = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$id = (int) ($album['id'] ?? 0);
$coverId = (int) ($album['cover_photo_id'] ?? 0);
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title"><?= $e($album['title'] ?? '') ?></h1>
        <p class="text-sm text-muted">
            <?= te('{n} photos', ['n' => count($photos)]) ?>
            <?php if ((int) ($album['is_published'] ?? 0) === 1 && $photos !== []): ?>
                &middot; <a href="<?= BASE_URL ?>/album/<?= $id ?>" target="_blank" rel="noopener"><?= te('View on the website') ?></a>
            <?php endif; ?>
        </p>
    </div>
    <div class="page-header__actions">
        <a href="<?= BASE_URL ?>/event-albums" class="btn"><?= te('Back') ?></a>
    </div>
</div>

<form method="POST" action="<?= BASE_URL ?>/event-albums/<?= $id ?>/edit" enctype="multipart/form-data">
    <?= csrfField() ?>
    <div class="card">
        <div class="card__body">
            <div class="form-group">
                <label class="form-label" for="title"><?= te('Topic') ?> *</label>
                <input type="text" id="title" name="title" class="form-control" maxlength="160" required
                       value="<?= $e($album['title'] ?? '') ?>"
                       placeholder="<?= te('e.g. Grade 11 practical session on titration') ?>">
            </div>

            <div class="form-group">
                <label class="form-label" for="description"><?= te('Description') ?></label>
                <textarea id="description" name="description" class="form-control" rows="4"
                          placeholder="<?= te('What happened, in a few sentences. Shown under the title on the website.') ?>"><?= $e($album['description'] ?? '') ?></textarea>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label class="form-label" for="event_type"><?= te('Kind of event') ?></label>
                    <select id="event_type" name="event_type" class="form-control">
                        <?php foreach ($types as $k => $label): ?>
                            <option value="<?= $e($k) ?>" <?= ($album['event_type'] ?? 'other') === $k ? 'selected' : '' ?>><?= te($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="event_date"><?= te('Date it happened') ?></label>
                    <input type="date" id="event_date" name="event_date" class="form-control"
                           value="<?= $e($album['event_date'] ?? '') ?>">
                </div>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label class="form-label" for="institute_id"><?= te('Branch') ?></label>
                    <select id="institute_id" name="institute_id" class="form-control">
                        <option value="0"><?= te('All branches') ?></option>
                        <?php foreach ($institutes as $inst): ?>
                            <option value="<?= (int) $inst['id'] ?>" <?= (int) ($album['institute_id'] ?? 0) === (int) $inst['id'] ? 'selected' : '' ?>><?= $e($inst['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="sort_order"><?= te('Display order') ?></label>
                    <input type="number" id="sort_order" name="sort_order" class="form-control" min="0" step="1"
                           value="<?= (int) ($album['sort_order'] ?? 0) ?>">
                    <div class="form-hint text-xs"><?= te('Lower numbers come first. Leave at 0 to order by date.') ?></div>
                </div>
            </div>

            <div class="form-group">
                <label class="form-check">
                    <input type="checkbox" name="is_published" value="1" <?= (int) ($album['is_published'] ?? 0) === 1 ? 'checked' : '' ?>>
                    <span><?= te('Show this album on the website') ?></span>
                </label>
                <div class="form-hint text-xs"><?= te('An album with no photos stays off the website even when this is ticked.') ?></div>
            </div>

            <div class="form-group">
                <label class="form-label" for="photos"><?= te('Add more photos') ?></label>
                <input type="file" id="photos" name="photos[]" class="form-control" accept="image/jpeg,image/png,image/webp" multiple>
                <div class="form-hint text-xs"><?= te('JPG, PNG or WEBP, up to 5MB each, up to 60 in one album. Select several at once.') ?></div>
            </div>
        </div>
        <div class="card__footer">
            <button type="submit" class="btn btn--primary"><?= te('Save album') ?></button>
        </div>
    </div>
</form>

<?php if ($photos !== []): ?>
<div class="card" style="margin-top:1.4rem;">
    <div class="card__header"><h2 class="card__title"><?= te('Photos in this album') ?></h2></div>
    <div class="card__body">
        <div style="display:grid; grid-template-columns:repeat(auto-fill, minmax(170px, 1fr)); gap:1rem;">
            <?php foreach ($photos as $ph): ?>
                <div style="border:1px solid var(--border); border-radius:10px; overflow:hidden;">
                    <div style="aspect-ratio:4/3; background:#F1F5F9;">
                        <img src="<?= BASE_URL . $e($ph['image_path']) ?>" alt="<?= $e($ph['caption'] ?? '') ?>"
                             loading="lazy" style="width:100%; height:100%; object-fit:cover; display:block;">
                    </div>
                    <div style="padding:.5rem .6rem; display:flex; gap:.4rem; align-items:center; justify-content:space-between;">
                        <?php if ($coverId === (int) $ph['id']): ?>
                            <span class="badge badge--success"><?= te('Cover') ?></span>
                        <?php else: ?>
                            <form method="POST" action="<?= BASE_URL ?>/event-albums/<?= $id ?>/photos/<?= (int) $ph['id'] ?>/cover" style="margin:0;">
                                <?= csrfField() ?>
                                <button type="submit" class="btn btn--sm"><?= te('Make cover') ?></button>
                            </form>
                        <?php endif; ?>
                        <form method="POST" action="<?= BASE_URL ?>/event-albums/<?= $id ?>/photos/<?= (int) $ph['id'] ?>/delete" style="margin:0;"
                              onsubmit="return confirm('<?= te('Remove this photo? This cannot be undone.') ?>');">
                            <?= csrfField() ?>
                            <button type="submit" class="btn btn--sm btn--danger"><?= te('Remove') ?></button>
                        </form>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>
<?php endif; ?>

<?php if (in_array(session_get('user_role'), ['super_admin', 'admin'], true)): ?>
<div class="card" style="margin-top:1.4rem; border-color:var(--danger);">
    <div class="card__body" style="display:flex; justify-content:space-between; align-items:center; gap:1rem;">
        <div>
            <strong><?= te('Delete this album') ?></strong>
            <div class="text-sm text-muted"><?= te('The album and every photo in it are removed for good.') ?></div>
        </div>
        <form method="POST" action="<?= BASE_URL ?>/event-albums/<?= $id ?>/delete" style="margin:0;"
              onsubmit="return confirm('<?= te('Delete the whole album and all its photos? This cannot be undone.') ?>');">
            <?= csrfField() ?>
            <button type="submit" class="btn btn--danger"><?= te('Delete album') ?></button>
        </form>
    </div>
</div>
<?php endif; ?>
