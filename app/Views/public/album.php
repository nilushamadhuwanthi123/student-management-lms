<?php
/**
 * One photo album, open to anyone.
 *
 * The photos are the page, so they get the room: a column grid that
 * keeps each photo's own shape rather than cropping everything square,
 * and a viewer that opens a photo full-size without leaving the page.
 *
 * The viewer is a few lines of plain JavaScript on purpose. A gallery
 * library would be more than the whole rest of this page, and a parent
 * on a phone pays for every byte.
 */
use App\Services\EventAlbumService;

$album = $album ?? [];
$photos = $album['photos'] ?? [];
$e = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$typeLabel = EventAlbumService::TYPES[$album['event_type'] ?? 'other'] ?? '';
require __DIR__ . '/_site.php';
?>

<section class="ts-hero" style="padding:5.2rem 0 2.4rem;">
    <div class="ts-wrap">
        <div class="ts-eyebrow">
            <a href="<?= BASE_URL ?>/events" style="color:inherit; text-decoration:none;">&larr; <?= te('Events') ?></a>
        </div>
        <h1 style="max-width:26ch;"><?= $e($album['title'] ?? '') ?></h1>
        <p class="ts-muted" style="margin:.4rem 0 0;">
            <?php if ($typeLabel !== ''): ?><?= te($typeLabel) ?><?php endif; ?>
            <?php if (!empty($album['event_date'])): ?>
                &middot; <?= $e(lang_date('j F Y', strtotime((string) $album['event_date']))) ?>
            <?php endif; ?>
            <?php if (!empty($album['branch_name'])): ?>
                &middot; <?= $e($album['branch_name']) ?>
            <?php endif; ?>
            &middot; <?= te('{n} photos', ['n' => count($photos)]) ?>
        </p>
        <?php if (!empty($album['description'])): ?>
            <p style="max-width:70ch; margin-top:1rem;"><?= nl2br($e($album['description'])) ?></p>
        <?php endif; ?>
    </div>
</section>

<section class="ts-section" style="padding-top:1rem;">
    <div class="ts-wrap">
        <div class="ts-album-grid">
            <?php foreach ($photos as $i => $ph): ?>
                <figure class="ts-album-item" style="margin:0;">
                    <button type="button" class="ts-album-open" data-index="<?= (int) $i ?>"
                            data-src="<?= BASE_URL . $e($ph['image_path']) ?>"
                            data-caption="<?= $e($ph['caption'] ?? '') ?>"
                            aria-label="<?= te('Open photo {n}', ['n' => $i + 1]) ?>">
                        <img src="<?= BASE_URL . $e($ph['image_path']) ?>"
                             alt="<?= $e($ph['caption'] ?? ($album['title'] ?? '')) ?>" loading="lazy">
                    </button>
                    <?php if (!empty($ph['caption'])): ?>
                        <figcaption class="ts-muted" style="font-size:.82rem; margin-top:.35rem;">
                            <?= $e($ph['caption']) ?>
                        </figcaption>
                    <?php endif; ?>
                </figure>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<!-- The viewer. Hidden until a photo is clicked, and closed by Escape,
     the backdrop or the button, because a viewer you cannot get out of
     on a phone is a trap. -->
<div id="ts-lightbox" class="ts-lightbox" hidden role="dialog" aria-modal="true"
     aria-label="<?= te('Photo viewer') ?>">
    <button type="button" class="ts-lightbox__close" aria-label="<?= te('Close') ?>">&times;</button>
    <button type="button" class="ts-lightbox__nav ts-lightbox__nav--prev" aria-label="<?= te('Previous photo') ?>">&lsaquo;</button>
    <figure class="ts-lightbox__figure">
        <img alt="">
        <figcaption></figcaption>
    </figure>
    <button type="button" class="ts-lightbox__nav ts-lightbox__nav--next" aria-label="<?= te('Next photo') ?>">&rsaquo;</button>
</div>

<style>
.ts-album-grid { columns: 3 260px; column-gap: 1rem; }
.ts-album-item { break-inside: avoid; margin-bottom: 1rem !important; }
.ts-album-open { display: block; width: 100%; padding: 0; border: 0; background: none; cursor: zoom-in; }
.ts-album-open img { width: 100%; height: auto; display: block; border-radius: 12px; }
.ts-lightbox {
    position: fixed; inset: 0; z-index: 9000; background: rgba(2, 6, 23, .92);
    display: flex; align-items: center; justify-content: center; gap: .5rem; padding: 1rem;
}
.ts-lightbox[hidden] { display: none; }
.ts-lightbox__figure { margin: 0; max-width: min(1100px, 92vw); text-align: center; }
.ts-lightbox__figure img { max-width: 100%; max-height: 82vh; border-radius: 10px; display: block; margin: 0 auto; }
.ts-lightbox__figure figcaption { color: #E2E8F0; font-size: .88rem; margin-top: .7rem; }
.ts-lightbox__close {
    position: absolute; top: .8rem; right: 1rem; background: none; border: 0;
    color: #fff; font-size: 2.2rem; line-height: 1; cursor: pointer;
}
.ts-lightbox__nav {
    background: rgba(255, 255, 255, .12); border: 0; color: #fff; font-size: 2rem;
    width: 2.6rem; height: 3.6rem; border-radius: 10px; cursor: pointer; flex: none;
}
.ts-lightbox__nav:hover { background: rgba(255, 255, 255, .22); }
@media (max-width: 640px) {
    .ts-album-grid { columns: 2 150px; }
    .ts-lightbox__nav { width: 2.1rem; height: 3rem; font-size: 1.6rem; }
}
</style>

<script>
(function () {
    var box = document.getElementById('ts-lightbox');
    if (!box) { return; }
    var shots = [].slice.call(document.querySelectorAll('.ts-album-open'));
    if (!shots.length) { return; }

    var img = box.querySelector('img');
    var cap = box.querySelector('figcaption');
    var at = 0;

    function show(i) {
        at = (i + shots.length) % shots.length;
        var b = shots[at];
        img.src = b.getAttribute('data-src');
        img.alt = b.getAttribute('data-caption') || '';
        cap.textContent = b.getAttribute('data-caption') || '';
        box.hidden = false;
        document.body.style.overflow = 'hidden';
    }
    function hide() {
        box.hidden = true;
        img.src = '';
        document.body.style.overflow = '';
    }

    shots.forEach(function (b, i) {
        b.addEventListener('click', function () { show(i); });
    });
    box.querySelector('.ts-lightbox__close').addEventListener('click', hide);
    box.querySelector('.ts-lightbox__nav--prev').addEventListener('click', function () { show(at - 1); });
    box.querySelector('.ts-lightbox__nav--next').addEventListener('click', function () { show(at + 1); });
    // Clicking the dark area closes it; clicking the photo does not.
    box.addEventListener('click', function (ev) { if (ev.target === box) { hide(); } });
    document.addEventListener('keydown', function (ev) {
        if (box.hidden) { return; }
        if (ev.key === 'Escape') { hide(); }
        if (ev.key === 'ArrowLeft') { show(at - 1); }
        if (ev.key === 'ArrowRight') { show(at + 1); }
    });
}());
</script>
