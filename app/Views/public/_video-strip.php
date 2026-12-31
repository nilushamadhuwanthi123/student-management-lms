<?php
/**
 * The video about the classes, on the home page.
 *
 * A YouTube video is not embedded until someone presses play: the
 * iframe is built on the click. An embed that loads with the page
 * pulls several hundred kilobytes and sets cookies for every visitor
 * who never watches it, and on a phone in a Sri Lankan suburb that
 * is the difference between a page that opens and one that does not.
 *
 * An MP4 link is given to the browser's own player, which loads
 * nothing until it is played either.
 *
 * Switched on, titled and placed from the CMS; nothing shows while
 * the switch is off or no link has been saved.
 */
$p = \App\Services\PublicSite::class;

if (!$p::isOn('home_video_on')) {
    return;
}

$url = trim((string) $p::content('home_video_url'));
if ($url === '') {
    return;
}

$e = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

$youTube = null;
if (preg_match('#^https?://(?:www\.)?(?:youtube\.com/(?:watch\?v=|embed/|shorts/)|youtu\.be/)([A-Za-z0-9_-]{6,})#i', $url, $m)) {
    $youTube = $m[1];
}

$poster = trim((string) $p::content('home_video_poster'));
if ($poster === '' && $youTube !== null) {
    $poster = 'https://img.youtube.com/vi/' . $youTube . '/maxresdefault.jpg';
}

$title = trim((string) $p::content('home_video_title'));
$sub   = trim((string) $p::content('home_video_subtitle'));
?>
<section class="ts-section ts-video">
    <div class="ts-wrap">
        <?php if ($title !== ''): ?>
            <h2 class="ts-video__title ts-reveal"><?= $e($title) ?></h2>
        <?php endif; ?>
        <?php if ($sub !== ''): ?>
            <p class="ts-video__sub ts-reveal"><?= $e($sub) ?></p>
        <?php endif; ?>

        <div class="ts-video__frame ts-reveal">
            <?php if ($youTube !== null): ?>
                <button type="button" class="ts-video__play"
                        data-youtube="<?= $e($youTube) ?>"
                        aria-label="<?= $e(t('Play the video')) ?>">
                    <?php if ($poster !== ''): ?>
                        <img src="<?= $e($poster) ?>" alt="" loading="lazy" decoding="async">
                    <?php endif; ?>
                    <span class="ts-video__button" aria-hidden="true">
                        <svg width="30" height="30" viewBox="0 0 24 24" fill="#fff"><path d="M8 5v14l11-7z"/></svg>
                    </span>
                </button>
            <?php else: ?>
                <video controls preload="none" playsinline
                       <?= $poster !== '' ? 'poster="' . $e($poster) . '"' : '' ?>>
                    <source src="<?= $e($url) ?>">
                </video>
            <?php endif; ?>
        </div>
    </div>
</section>

<style>
.ts-video__title { text-align: center; margin: 0 0 .4rem; color: var(--text, #0F172A); }
.ts-video__sub { text-align: center; margin: 0 auto 1.6rem; max-width: 620px; color: var(--text-secondary, #475569); }
.ts-video__frame {
    position: relative; max-width: 940px; margin: 0 auto; aspect-ratio: 16 / 9;
    border-radius: 18px; overflow: hidden; background: #0B1220;
    box-shadow: 0 28px 60px -28px rgba(2,6,23,.55);
}
.ts-video__frame iframe, .ts-video__frame video { width: 100%; height: 100%; border: 0; display: block; }
.ts-video__play {
    position: absolute; inset: 0; width: 100%; height: 100%; padding: 0;
    border: 0; cursor: pointer; background: #0B1220; display: block;
}
.ts-video__play img { width: 100%; height: 100%; object-fit: cover; display: block; }
.ts-video__button {
    position: absolute; left: 50%; top: 50%; transform: translate(-50%, -50%);
    display: grid; place-items: center; width: 74px; height: 74px; border-radius: 50%;
    background: rgba(220,38,38,.94); box-shadow: 0 10px 30px -8px rgba(0,0,0,.6);
    transition: transform .18s ease;
}
.ts-video__play:hover .ts-video__button { transform: translate(-50%, -50%) scale(1.08); }
</style>

<script>
/**
 * Load the embed on the click, not before.
 */
(function () {
    var btn = document.querySelector('.ts-video__play');
    if (!btn) { return; }
    btn.addEventListener('click', function () {
        var id = btn.getAttribute('data-youtube');
        if (!id) { return; }
        var frame = document.createElement('iframe');
        frame.setAttribute('allow', 'accelerometer; autoplay; encrypted-media; picture-in-picture');
        frame.setAttribute('allowfullscreen', '');
        frame.setAttribute('title', btn.getAttribute('aria-label') || 'Video');
        frame.src = 'https://www.youtube-nocookie.com/embed/' + encodeURIComponent(id) + '?autoplay=1&rel=0';
        btn.replaceWith(frame);
    });
}());
</script>
