<?php
/**
 * 1.2 Register Institute View
 * Document 1 Page 5 Specifications:
 * Institute Name*, Coordinator (DDL), Location*, Phone No 1, Phone No 2, Notes, Status (DDL), Created Date
 */

$coordinators = $coordinators ?? [];
?>

<div class="page-header">
    <div>
        <h1 class="page-header__title"><?= te('Register New Institute') ?></h1>
        <p class="text-sm text-muted"><?= te('Add a new campus, education center, or branch to the LMS network') ?></p>
    </div>
    <div class="page-header__actions">
        <a href="<?= BASE_URL ?>/institutes" class="btn btn--ghost">
            &larr; <?= te('Back to Institutes') ?>
        </a>
    </div>
</div>

<div class="card" style="max-width:800px;">
    <form method="POST" action="<?= BASE_URL ?>/institutes/create" enctype="multipart/form-data">
        <?php if (function_exists('csrfField')): ?><?= csrfField() ?><?php endif; ?>

        <!-- Institute Name* -->
        <div class="form-group mb-2">
            <label class="form-label" for="instName"><?= te('Institute Name') ?> <span class="required" style="color:var(--danger);">*</span></label>
            <input type="text" id="instName" name="name" class="form-control" placeholder="<?= te('e.g. Sepala Institute - Pannipitiya') ?>" required>
        </div>

        <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap:1rem;">
            <!-- Coordinator (DDL - data flow from created coordinators) -->
            <div class="form-group">
                <label class="form-label" for="coordinator"><?= te('Assigned Coordinator') ?></label>
                <select id="coordinator" name="coordinator_id" class="form-control">
                    <option value=""><?= te('-- Select Coordinator (Optional) --') ?></option>
                    <?php foreach ($coordinators as $c): ?>
                        <option value="<?= (int) $c['id'] ?>">
                            <?= htmlspecialchars($c['full_name'], ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars($c['user_id_display'] ?? '', ENT_QUOTES, 'UTF-8') ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
                <div class="form-hint text-xs"><?= te('Shows active coordinators created in User Management.') ?></div>
            </div>

            <!-- Status (DDL: Active / Inactive) -->
            <div class="form-group">
                <label class="form-label" for="status"><?= te('Status') ?></label>
                <select id="status" name="status" class="form-control">
                    <option value="active" selected><?= te('Active') ?></option>
                    <option value="inactive"><?= te('Inactive') ?></option>
                </select>
            </div>

            <div class="form-group">
                <label class="form-label" for="sort_order"><?= te('Display order on website') ?></label>
                <input type="number" id="sort_order" name="sort_order" class="form-control" value="0" min="0" step="1">
                <div class="form-hint text-xs"><?= te('Lower numbers show first on the public Classes page, the home page and the footer. Branches with the same number fall back to the order they were added.') ?></div>
            </div>

            <div class="form-group">
                <label class="form-label" for="banner_size"><?= te('Photo/video banner size (Classes page)') ?></label>
                <select id="banner_size" name="banner_size" class="form-control">
                    <option value="small"><?= te('Small') ?></option>
                    <option value="medium" selected><?= te('Medium (default)') ?></option>
                    <option value="large"><?= te('Large') ?></option>
                </select>
                <div class="form-hint text-xs"><?= te('How tall the branch photo/video banner shows on the public Classes page.') ?></div>
            </div>

            <?php $__br = '16:9'; ?>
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
            <input type="text" id="location" name="location" maxlength="500" class="form-control" placeholder="<?= te('e.g. No. 120, High Level Road, Pannipitiya') ?>" required>
        </div>

        <div class="form-group">
            <label class="form-label" for="map_url"><?= te('Where the branch is, on the map') ?></label>
            <input type="text" id="map_url" name="map_url" maxlength="500" class="form-control" placeholder="6.845872, 79.945118">
            <div class="form-hint text-xs">
                <?= te('The surest way: open Google Maps, right-click the exact spot (long-press on a phone), and click the two numbers that appear to copy them. Paste them here.') ?>
                <?= te('A Google Maps link works too. Left blank, the map just searches for the branch name and town, which often pins the wrong building.') ?>
            </div>
            <div style="margin-top:.6rem;">
                <button type="button" class="btn btn--ghost btn--sm" id="mapPreviewBtn"><?= te('Show this spot on the map') ?></button>
                <iframe id="mapPreview" src="" title="<?= te('Map preview') ?>" width="100%" height="220"
                        style="border:0; border-radius:10px; margin-top:.6rem; display:none;"
                        loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe>
                <div class="form-hint text-xs"><?= te('This is exactly what the contact page will show.') ?></div>
            </div>
        </div>

        <!-- Branch photo (public site) -->
        <div class="form-group">
            <label class="form-label" for="photo"><?= te('Branch photo (shown on the public website)') ?></label>
            <input type="file" id="photo" name="photo" class="form-control" data-max-mb="3" accept="image/jpeg,image/png,image/webp">
            <div class="form-hint text-xs"><?= te('JPG, PNG or WEBP, up to 3MB. Shown on the public branches/classes pages.') ?></div>
        </div>

        <!-- Public description -->
        <div class="form-group">
            <label class="form-label" for="public_description"><?= te('Short public description') ?></label>
            <textarea id="public_description" name="public_description" class="form-control" rows="2" maxlength="500" placeholder="<?= te('e.g. Science classes for Grades 6-11, physical and online.') ?>"></textarea>
            <div class="form-hint text-xs"><?= te('Optional. Shown under the branch photo on the public website.') ?></div>
        </div>

        <!-- Branch video (public site) -->
        <div class="form-group">
            <label class="form-label" for="video_url"><?= te('Branch video link') ?></label>
            <input type="url" id="video_url" name="video_url" maxlength="500" class="form-control" placeholder="https://www.youtube.com/watch?v=...">
            <div class="form-hint text-xs"><?= te('Paste a YouTube, Facebook or other video link -- OR upload a video file below. Shown as a "Watch video" button on the public branches/classes pages.') ?></div>
            <label class="form-label mt-2" for="video"><?= te('...or upload a video file') ?></label>
            <input type="file" id="video" name="video" class="form-control" data-max-video-mb="35" accept="video/mp4,video/webm,video/quicktime,video/ogg">
            <div class="form-hint text-xs"><?= te('MP4, WEBM, MOV or OGG, up to 35MB. If both a link and a file are given, the link is used.') ?></div>
        </div>

        <!-- Phone 1 & Phone 2 -->
        <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap:1rem;" class="mt-2">
            <div class="form-group">
                <label class="form-label" for="phone1"><?= te('Phone No 1') ?></label>
                <input type="tel" id="phone1" name="phone1" maxlength="20" class="form-control" placeholder="e.g. +94112853456">
            </div>
            <div class="form-group">
                <label class="form-label" for="phone2"><?= te('Phone No 2') ?></label>
                <input type="tel" id="phone2" name="phone2" maxlength="20" class="form-control" placeholder="e.g. +94112853457">
            </div>
        </div>

        <!-- Notes -->
        <div class="form-group mt-2">
            <label class="form-label" for="notes"><?= te('Notes') ?></label>
            <textarea id="notes" name="notes" class="form-control" rows="3" placeholder="<?= te('Optional details, campus facilities, notes...') ?>"></textarea>
        </div>

        <div class="d-flex justify-end gap-1 mt-4 pt-2" style="border-top:1px solid var(--border);">
            <a href="<?= BASE_URL ?>/institutes" class="btn btn--ghost"><?= te('Cancel') ?></a>
            <button type="submit" class="btn btn--primary">
                <?= te('Save Institute') ?>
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
