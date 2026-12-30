<?php
/** New event album: the details first, photos once it exists. */
$types = $types ?? [];
$institutes = $institutes ?? [];
$album = [];
$e = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title"><?= te('New event album') ?></h1>
        <p class="text-sm text-muted"><?= te('Describe what happened, then add the photos. You can add more photos at any time.') ?></p>
    </div>
    <div class="page-header__actions">
        <a href="<?= BASE_URL ?>/event-albums" class="btn"><?= te('Back') ?></a>
    </div>
</div>

<form method="POST" action="<?= BASE_URL ?>/event-albums/create" enctype="multipart/form-data">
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
                <label class="form-label" for="photos"><?= te('Photos') ?></label>
                <input type="file" id="photos" name="photos[]" class="form-control" accept="image/jpeg,image/png,image/webp" multiple>
                <div class="form-hint text-xs"><?= te('JPG, PNG or WEBP, up to 5MB each, up to 60 in one album. Select several at once.') ?></div>
            </div>
        </div>
        <div class="card__footer">
            <button type="submit" class="btn btn--primary"><?= te('Create album') ?></button>
        </div>
    </div>
</form>
