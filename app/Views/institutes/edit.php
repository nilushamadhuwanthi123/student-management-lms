<?php
/**
 * 1.2 Edit Institute View
 */

$institute    = $institute ?? [];
$coordinators = $coordinators ?? [];
?>

<div class="page-header">
    <div>
        <h1 class="page-header__title"><?= te('Edit Institute') ?> - <?= htmlspecialchars($institute['name'] ?? '', ENT_QUOTES, 'UTF-8') ?></h1>
        <p class="text-sm text-muted"><?= te('Update campus contact details and assigned coordinator') ?></p>
    </div>
    <div class="page-header__actions">
        <a href="<?= BASE_URL ?>/institutes" class="btn btn--ghost">
            &larr; <?= te('Back to Institutes') ?>
        </a>
    </div>
</div>

<div class="card" style="max-width:800px;">
    <form method="POST" action="<?= BASE_URL ?>/institutes/<?= (int) $institute['id'] ?>/edit" enctype="multipart/form-data">
        <?php if (function_exists('csrfField')): ?><?= csrfField() ?><?php endif; ?>

        <!-- Institute Name* -->
        <div class="form-group mb-2">
            <label class="form-label" for="instName"><?= te('Institute Name') ?> <span class="required" style="color:var(--danger);">*</span></label>
            <input type="text" id="instName" name="name" class="form-control" value="<?= htmlspecialchars($institute['name'] ?? '', ENT_QUOTES, 'UTF-8') ?>" required>
        </div>

        <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap:1rem;">
            <!-- Coordinator -->
            <div class="form-group">
                <label class="form-label" for="coordinator"><?= te('Assigned Coordinator') ?></label>
                <select id="coordinator" name="coordinator_id" class="form-control">
                    <option value=""><?= te('-- Select Coordinator (Optional) --') ?></option>
                    <?php foreach ($coordinators as $c): ?>
                        <option value="<?= (int) $c['id'] ?>" <?= ((int) ($institute['coordinator_id'] ?? 0) === (int) $c['id']) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($c['full_name'], ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars($c['user_id_display'] ?? '', ENT_QUOTES, 'UTF-8') ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <!-- Status -->
            <div class="form-group">
                <label class="form-label" for="status"><?= te('Status') ?></label>
                <select id="status" name="status" class="form-control">
                    <option value="active" <?= ($institute['status'] ?? '') === 'active' ? 'selected' : '' ?>><?= te('Active') ?></option>
                    <option value="inactive" <?= ($institute['status'] ?? '') === 'inactive' ? 'selected' : '' ?>><?= te('Inactive') ?></option>
                </select>
            </div>

            <div class="form-group">
                <label class="form-label" for="sort_order"><?= te('Display order on website') ?></label>
                <input type="number" id="sort_order" name="sort_order" class="form-control" value="<?= (int) ($institute['sort_order'] ?? 0) ?>" min="0" step="1">
                <div class="form-hint text-xs"><?= te('Lower numbers show first on the public Classes page, the home page and the footer.') ?></div>
            </div>

            <?php $__bs = $institute['banner_size'] ?? 'medium'; ?>
            <div class="form-group">
                <label class="form-label" for="banner_size"><?= te('Photo/video banner size (Classes page)') ?></label>
                <select id="banner_size" name="banner_size" class="form-control">
                    <option value="small" <?= $__bs === 'small' ? 'selected' : '' ?>><?= te('Small') ?></option>
                    <option value="medium" <?= $__bs === 'medium' ? 'selected' : '' ?>><?= te('Medium (default)') ?></option>
                    <option value="large" <?= $__bs === 'large' ? 'selected' : '' ?>><?= te('Large') ?></option>
                </select>
                <div class="form-hint text-xs"><?= te('How tall the branch photo/video banner shows on the public Classes page.') ?></div>
            </div>

            <?php $__br = in_array($institute['banner_ratio'] ?? '', ['16:9', '4:3', '3:4', '9:16'], true) ? $institute['banner_ratio'] : '16:9'; ?>
            <div class="form-group">
                <label class="form-label" for="banner_ratio"><?= te('Photo/video frame shape (Classes page)') ?></label>
                <select id="banner_ratio" name="banner_ratio" class="form-control">
                    <option value="16:9" <?= $__br === '16:9' ? 'selected' : '' ?>><?= te('Wide 16:9 (landscape photo)') ?></option>
                    <option value="4:3" <?= $__br === '4:3' ? 'selected' : '' ?>><?= te('4:3 (slightly taller)') ?></option>
                    <option value="3:4" <?= $__br === '3:4' ? 'selected' : '' ?>><?= te('Portrait 3:4 (photo taken upright)') ?></option>
                    <option value="9:16" <?= $__br === '9:16' ? 'selected' : '' ?>><?= te('Tall 9:16 (phone photo or reel)') ?></option>
                </select>
                <div class="form-hint text-xs"><?= te('Choose the shape that matches the photo. A portrait photo in a wide frame loses its top and bottom.') ?></div>
            </div>
        </div>

        <!-- Location* -->
        <div class="form-group mt-2">
            <label class="form-label" for="location"><?= te('Location / Address') ?> <span class="required" style="color:var(--danger);">*</span></label>
            <input type="text" id="location" name="location" maxlength="500" class="form-control" value="<?= htmlspecialchars($institute['location'] ?? '', ENT_QUOTES, 'UTF-8') ?>" required>
        </div>

        <div class="form-group">
            <label class="form-label" for="map_url"><?= te('Where the branch is, on the map') ?></label>
            <?php $__coords = \App\Services\MapLocation::coordsOf($institute['map_url'] ?? null); ?>
            <input type="text" id="map_url" name="map_url" maxlength="500" class="form-control"
                   value="<?= htmlspecialchars($__coords ?? ($institute['map_url'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                   placeholder="6.845872, 79.945118">
            <div class="form-hint text-xs">
                <?= te('The surest way: open Google Maps, right-click the exact spot (long-press on a phone), and click the two numbers that appear to copy them. Paste them here.') ?>
                <?= te('A Google Maps link works too. Left blank, the map just searches for the branch name and town, which often pins the wrong building.') ?>
            </div>
            <div style="margin-top:.6rem;">
                <button type="button" class="btn btn--ghost btn--sm" id="mapPreviewBtn"><?= te('Show this spot on the map') ?></button>
                <iframe id="mapPreview"
                        src="<?= htmlspecialchars(\App\Services\MapLocation::embedUrl($institute), ENT_QUOTES, 'UTF-8') ?>"
                        title="<?= te('Map preview') ?>"
                        width="100%" height="220"
                        style="border:0; border-radius:10px; margin-top:.6rem; display:block;"
                        loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe>
                <div class="form-hint text-xs"><?= te('This is exactly what the contact page will show.') ?></div>
            </div>
        </div>

        <!-- Branch photo (public site) -->
        <div class="form-group">
            <label class="form-label" for="photo"><?= te('Branch photo (shown on the public website)') ?></label>
            <?php if (!empty($institute['photo'])): ?>
                <div class="mb-2"><img src="<?= BASE_URL . htmlspecialchars($institute['photo'], ENT_QUOTES, 'UTF-8') ?>" alt="" style="max-width:220px; border-radius:10px; display:block;"></div>
            <?php endif; ?>
            <input type="file" id="photo" name="photo" class="form-control" data-max-mb="3" accept="image/jpeg,image/png,image/webp">
            <div class="form-hint text-xs"><?= te('JPG, PNG or WEBP, up to 3MB. Shown on the public branches/classes pages. Leave blank to keep the current photo.') ?></div>
            <?php if (!empty($institute['photo'])): ?>
                <label class="form-check text-sm" style="margin-top:.35rem;"><input type="checkbox" name="remove_photo" value="1"> <?= te('Take this photo off') ?></label>
            <?php endif; ?>
        </div>

        <!-- Public description -->
        <div class="form-group">
            <label class="form-label" for="public_description"><?= te('Short public description') ?></label>
            <textarea id="public_description" name="public_description" class="form-control" rows="2" maxlength="500" placeholder="<?= te('e.g. Science classes for Grades 6-11, physical and online.') ?>"><?= htmlspecialchars($institute['public_description'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea>
            <div class="form-hint text-xs"><?= te('Optional. Shown under the branch photo on the public website.') ?></div>
        </div>

        <!-- Branch video (public site) -->
        <div class="form-group">
            <label class="form-label" for="video_url"><?= te('Branch video link') ?></label>
            <?php $__curVideo = $institute['video_url'] ?? ''; ?>
            <?php if ($__curVideo !== '' && str_starts_with($__curVideo, '/uploads/')): ?>
                <div class="mb-2">
                    <video src="<?= BASE_URL . htmlspecialchars($__curVideo, ENT_QUOTES, 'UTF-8') ?>" controls preload="metadata" style="max-width:280px; border-radius:10px; display:block;"></video>
                </div>
            <?php endif; ?>
            <input type="url" id="video_url" name="video_url" maxlength="500" class="form-control" value="<?= str_starts_with($__curVideo, 'http') ? htmlspecialchars($__curVideo, ENT_QUOTES, 'UTF-8') : '' ?>" placeholder="https://www.youtube.com/watch?v=...">
            <div class="form-hint text-xs"><?= te('Paste a YouTube, Facebook or other video link -- OR upload a video file below. Shown as a "Watch video" button on the public branches/classes pages.') ?></div>
            <label class="form-label mt-2" for="video"><?= te('...or upload a video file') ?></label>
            <input type="file" id="video" name="video" class="form-control" data-max-video-mb="35" accept="video/mp4,video/webm,video/quicktime,video/ogg">
            <div class="form-hint text-xs"><?= te('MP4, WEBM, MOV or OGG, up to 35MB. If both a link and a file are given, the link is used. Leave both blank to keep the current video.') ?></div>
            <?php if ($__curVideo !== ''): ?>
                <label class="form-check text-sm" style="margin-top:.35rem;"><input type="checkbox" name="remove_video" value="1" onchange="if(this.checked){document.getElementById('video_url').value='';}"> <?= te('Take this video off') ?></label>
            <?php endif; ?>
        </div>

        <!-- Phone 1 & Phone 2 -->
        <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap:1rem;" class="mt-2">
            <div class="form-group">
                <label class="form-label" for="phone1"><?= te('Phone No 1') ?></label>
                <input type="tel" id="phone1" name="phone1" maxlength="20" class="form-control" value="<?= htmlspecialchars($institute['phone1'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
            </div>
            <div class="form-group">
                <label class="form-label" for="phone2"><?= te('Phone No 2') ?></label>
                <input type="tel" id="phone2" name="phone2" maxlength="20" class="form-control" value="<?= htmlspecialchars($institute['phone2'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
            </div>
        </div>

        <!-- Notes -->
        <div class="form-group mt-2">
            <?php if (session_get('user_role') === 'super_admin'): ?>
            <div style="display:flex; gap:1.25rem; flex-wrap:wrap; margin:0 0 1rem;">
                <label style="display:flex; gap:.45rem; align-items:center;">
                    <input type="checkbox" name="is_public" value="1" <?= !empty($institute['is_public']) ? 'checked' : '' ?>>
                    <?= te('Show this branch and its classes on the public website') ?>
                </label>
                <label style="display:flex; gap:.45rem; align-items:center;">
                    <input type="checkbox" name="public_show_fees" value="1" <?= !empty($institute['public_show_fees']) ? 'checked' : '' ?>>
                    <?= te('Show monthly fees publicly') ?>
                </label>
            </div>
            <?php endif; ?>
            <label class="form-label" for="notes"><?= te('Notes') ?></label>
            <textarea id="notes" name="notes" class="form-control" rows="3"><?= htmlspecialchars($institute['notes'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea>
        </div>

        <div class="d-flex justify-end gap-1 mt-4 pt-2" style="border-top:1px solid var(--border);">
            <a href="<?= BASE_URL ?>/institutes" class="btn btn--ghost"><?= te('Cancel') ?></a>
            <button type="submit" class="btn btn--primary">
                <?= te('Save Changes') ?>
            </button>
        </div>
    </form>
</div>

<script>
/* The office should see the pin before it is live, not after the client
   phones about it. Whatever is in the box -- two numbers or a Maps link
   -- the preview shows the same address the contact page will embed. */
(function () {
    var box = document.getElementById('map_url');
    var frame = document.getElementById('mapPreview');
    var btn = document.getElementById('mapPreviewBtn');
    if (!box || !frame || !btn) { return; }

    function embedFor(value) {
        value = (value || '').trim();
        if (value === '') { return ''; }

        var pair = value.match(/^(-?\d{1,2}(?:\.\d+)?)\s*,\s*(-?\d{1,3}(?:\.\d+)?)$/);
        if (!pair) { pair = value.match(/@(-?\d{1,2}(?:\.\d+)?),(-?\d{1,3}(?:\.\d+)?)/); }
        if (!pair) { pair = value.match(/!3d(-?\d{1,2}(?:\.\d+)?)!4d(-?\d{1,3}(?:\.\d+)?)/); }
        if (pair) {
            return 'https://www.google.com/maps?q=' + encodeURIComponent(pair[1] + ',' + pair[2]) + '&output=embed';
        }
        if (/^https:\/\/(www\.)?google\.[a-z.]{2,6}\//i.test(value) || /^https:\/\/maps\.google\.com\//i.test(value)) {
            return value + (value.indexOf('?') === -1 ? '?' : '&') + 'output=embed';
        }
        // A short link cannot be put in a frame; the server resolves it on save.
        return '';
    }

    btn.addEventListener('click', function () {
        var url = embedFor(box.value);
        if (url === '') {
            btn.textContent = <?= json_encode(t('Paste coordinates or a full Google Maps link first'), JSON_UNESCAPED_UNICODE) ?>;
            window.setTimeout(function () {
                btn.textContent = <?= json_encode(t('Show this spot on the map'), JSON_UNESCAPED_UNICODE) ?>;
            }, 2500);
            return;
        }
        frame.src = url;
        frame.style.display = 'block';
    });
})();
</script>
