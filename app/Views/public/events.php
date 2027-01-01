<?php
/**
 * Public Events page -- every seminar/event the staff chose to show on
 * the website (SiteAdService/SeminarController already manage the
 * poster upload; this page is just the public listing). A separate nav
 * tab from "About", placed right after it.
 */
use App\Services\SiteContentService;

$events = $events ?? [];
$pastEvents = $pastEvents ?? [];
$albums = $albums ?? [];

/**
 * One event card. Written once because the page draws the same card
 * twice -- what is coming, and the gallery of what has already run.
 */
$card = static function (array $ev, bool $past) use (&$e): void {
    $poster = \App\Services\SeminarService::coverSrc($ev['cover_image_url'] ?? null);
    ?>
    <a class="ts-card ts-reveal" href="<?= BASE_URL ?>/seminar/<?= (int) $ev['id'] ?>"
       style="display:block; padding:0; overflow:hidden; text-decoration:none; color:inherit;<?= $past ? ' opacity:.92;' : '' ?>">
        <div style="position:relative;">
            <?php if ($poster !== ''): ?>
                <div style="aspect-ratio:4/3; max-height:260px; overflow:hidden; background:#EFF6FF;">
                    <img src="<?= $e($poster) ?>" alt="<?= $e($ev['title']) ?>" loading="lazy"
                         style="width:100%; height:100%; object-fit:cover; display:block;">
                </div>
            <?php else: ?>
                <div style="aspect-ratio:4/3; max-height:260px; background:linear-gradient(135deg,#0A2A6B,#1D4ED8); display:flex; align-items:center; justify-content:center; padding:1rem;">
                    <span style="color:#fff; font-weight:700; font-size:1.05rem; text-align:center;"><?= $e($ev['title']) ?></span>
                </div>
            <?php endif; ?>
            <?php if ($past): ?>
                <span style="position:absolute; top:.6rem; left:.6rem; background:rgba(10,20,50,.65); backdrop-filter:blur(6px); color:#fff; font-size:.7rem; font-weight:700; padding:.25rem .55rem; border-radius:999px;">
                    <?= te('Held') ?>
                </span>
            <?php endif; ?>
        </div>
        <div style="padding:1.1rem 1.2rem;">
            <div class="ts-muted" style="font-size:.82rem; font-weight:600; margin-bottom:.3rem;">
                &#128197; <?= $e(lang_date('j M Y', (string) $ev['event_date'])) ?>
                <?php if (!empty($ev['start_time'])): ?> &middot; <?= $e(date('g:i A', strtotime((string) $ev['start_time']))) ?><?php endif; ?>
            </div>
            <h3 style="margin:0 0 .3rem; font-size:1.05rem;"><?= $e($ev['title']) ?></h3>
            <?php if (!empty($ev['venue']) || !empty($ev['branch_name'])): ?>
                <div class="ts-muted" style="font-size:.85rem; margin-bottom:.4rem;">
                    &#128205; <?= $e(trim(($ev['venue'] ?? '') !== '' ? (string) $ev['venue'] : (string) ($ev['branch_name'] ?? ''))) ?>
                </div>
            <?php endif; ?>
            <?php if (!empty($ev['description'])): ?>
                <p class="ts-muted" style="margin:0; font-size:.88rem; line-height:1.5;">
                    <?= $e(mb_strimwidth(strip_tags((string) $ev['description']), 0, 110, '...')) ?>
                </p>
            <?php endif; ?>
            <?php if (!$past && !empty($ev['registration_required'])): ?>
                <span class="badge badge--warning" style="margin-top:.6rem; display:inline-block;"><?= te('Registration required') ?></span>
            <?php endif; ?>
        </div>
    </a>
    <?php
};
$e = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$sc = new SiteContentService();
require __DIR__ . '/_site.php';
?>
<section class="ts-hero" style="padding:5.6rem 0 3rem;">
    <div class="ts-wrap">
        <div class="ts-eyebrow"><?= $e(\App\Services\PublicSite::content('events_eyebrow')) ?></div>
        <h1 style="max-width:22ch;"><?= $e(\App\Services\PublicSite::content('events_title')) ?></h1>
        <p><?= $e(\App\Services\PublicSite::content('events_text')) ?></p>
    </div>
</section>

<section class="ts-section">
    <div class="ts-wrap">
        <?php if ($events === [] && $pastEvents === []): ?>
            <p class="ts-muted"><?= $e(\App\Services\PublicSite::content('events_empty_text')) ?></p>
        <?php endif; ?>

        <?php if ($events !== []): ?>
            <div class="ts-kicker"><?= te('Coming up') ?></div>
            <?php /* auto-fill, not auto-fit: with one event, auto-fit
                     collapses the empty tracks and stretches that card
                     across the whole page, which turned a single card
                     into a screen-high blue block. */ ?>
            <div style="display:grid; grid-template-columns:repeat(auto-fill, minmax(280px, 1fr)); gap:1.6rem; margin-top:1rem;">
                <?php foreach ($events as $ev) { $card($ev, false); } ?>
            </div>
        <?php endif; ?>

        <?php if ($pastEvents !== []): ?>
            <?php /*
             * The gallery. A parent deciding whether to send their
             * child learns more from the seminars that have already
             * run -- the hall, the turnout, the posters -- than from a
             * line saying nothing is coming up.
             */ ?>
            <div class="ts-kicker" style="margin-top:<?= $events !== [] ? '3rem' : '0' ?>;"><?= te('Past events') ?></div>
            <p class="ts-muted" style="margin:.3rem 0 0;"><?= te('Seminars and workshops we have already held.') ?></p>
            <div style="display:grid; grid-template-columns:repeat(auto-fill, minmax(260px, 1fr)); gap:1.4rem; margin-top:1rem;">
                <?php foreach ($pastEvents as $ev) { $card($ev, true); } ?>
            </div>
        <?php endif; ?>

        <?php if ($albums !== []): ?>
            <?php /*
             * Photo albums: what the classes actually did. A seminar is
             * an announcement with a date; an album is what is left
             * afterwards -- the practical session, the workshop, the
             * prize giving. They are the reason this page is worth
             * visiting when nothing is coming up.
             */ ?>
            <div class="ts-kicker" style="margin-top:3rem;"><?= te('Photo albums') ?></div>
            <p class="ts-muted" style="margin:.3rem 0 0;"><?= te('Moments from our classes, workshops and trips.') ?></p>
            <div style="display:grid; grid-template-columns:repeat(auto-fill, minmax(260px, 1fr)); gap:1.4rem; margin-top:1rem;">
                <?php foreach ($albums as $al): ?>
                    <a class="ts-card ts-reveal" href="<?= BASE_URL ?>/album/<?= (int) $al['id'] ?>"
                       style="text-decoration:none; color:inherit; padding:0; overflow:hidden; display:block;">
                        <div style="aspect-ratio:4/3; overflow:hidden; background:#EFF6FF; position:relative;">
                            <img src="<?= BASE_URL . $e($al['cover_path']) ?>" alt="<?= $e($al['title']) ?>"
                                 loading="lazy" style="width:100%; height:100%; object-fit:cover; display:block;">
                            <span style="position:absolute; right:.6rem; bottom:.6rem; background:rgba(10,20,50,.72);
                                         color:#fff; font-size:.72rem; font-weight:600; padding:.2rem .55rem;
                                         border-radius:999px;">
                                <?= te('{n} photos', ['n' => (int) $al['photo_count']]) ?>
                            </span>
                        </div>
                        <div style="padding:1rem 1.1rem;">
                            <h3 style="margin:0 0 .3rem; font-size:1.02rem;"><?= $e($al['title']) ?></h3>
                            <div class="ts-muted" style="font-size:.84rem;">
                                <?php if (!empty($al['event_date'])): ?>
                                    <?= $e(lang_date('j M Y', strtotime((string) $al['event_date']))) ?>
                                <?php endif; ?>
                                <?php if (!empty($al['branch_name'])): ?>
                                    &middot; <?= $e($al['branch_name']) ?>
                                <?php endif; ?>
                            </div>
                        </div>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</section>
