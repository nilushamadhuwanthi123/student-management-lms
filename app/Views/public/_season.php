<?php
/**
 * Seasonal decoration, drawn by the browser.
 *
 * Nothing here is an image: the snow is a circle, the tree is a few
 * triangles, the lantern is a shape with a glow. That keeps the page
 * light, lets the office change the colour from the CMS without new
 * artwork, and means nothing is fetched from anywhere.
 *
 * It takes itself off for anyone who has asked their phone to reduce
 * motion, and it is drawn behind everything and ignores the mouse,
 * so it can never get in the way of a button.
 *
 * Expects: $season from SeasonService::current().
 */
$s = $season ?? null;
if ($s === null) {
    return;
}

$e = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$count = \App\Services\SeasonService::pieceCount($s['intensity']);
$accent = $s['accent'];
?>
<style>
/* It falls over the top of the page only.
   Snow down the whole length of a long page is noise behind the
   writing; over the hero it reads as weather. The fade at the
   bottom means it thins out instead of stopping on a line. */
.ts-season {
    position: absolute; left: 0; right: 0; top: 0; height: 78vh;
    pointer-events: none; overflow: hidden; z-index: 1; contain: strict;
    -webkit-mask-image: linear-gradient(to bottom, #000 58%, transparent 97%);
            mask-image: linear-gradient(to bottom, #000 58%, transparent 97%);
}
.ts-season i {
    position: absolute; top: -8vh; display: block;
    animation-name: tsFall; animation-timing-function: linear;
    animation-iteration-count: infinite; will-change: transform;
}
@keyframes tsFall {
    0%   { transform: translate3d(0, -12vh, 0) rotate(0deg); }
    100% { transform: translate3d(var(--drift, 2vw), 86vh, 0) rotate(var(--spin, 240deg)); }
}

/* Snow is a six-armed flake, not a dot: a circle reads as dust.
   The shape is one small SVG written into the CSS, so it is still
   nothing to download. */
.ts-season--snow i {
    width: calc(var(--sz) * 1.9); height: calc(var(--sz) * 1.9);
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%23ffffff' stroke-width='1.6' stroke-linecap='round'%3E%3Cpath d='M12 2v20M3.5 7l17 10M20.5 7l-17 10'/%3E%3Cpath d='M12 6.2 9.6 4m2.4 2.2L14.4 4M12 17.8 9.6 20m2.4-2.2 2.4 2.2'/%3E%3Cpath d='m7.1 9.2-3.2-.5m3.2.5-.9 3.1m9.7-3.1 3.2-.5m-3.2.5.9 3.1'/%3E%3Cpath d='m7.1 14.8-3.2.5m3.2-.5-.9-3.1m9.7 3.1 3.2.5m-3.2-.5.9-3.1'/%3E%3C/svg%3E");
    background-size: contain; background-repeat: no-repeat;
    opacity: .9; filter: drop-shadow(0 0 3px rgba(255,255,255,.55));
}
.ts-season--sparkle i {
    width: var(--sz); height: var(--sz); border-radius: 50%;
    background: var(--tint); opacity: .85; box-shadow: 0 0 8px var(--tint);
}

/* petals and leaves: a lopsided oval that tumbles */
.ts-season--petals i, .ts-season--leaves i {
    width: var(--sz); height: calc(var(--sz) * 1.5);
    border-radius: 60% 0 60% 0; background: var(--tint); opacity: .8;
}
.ts-season--leaves i { border-radius: 0 70% 0 70%; }

/* confetti: little rectangles */
.ts-season--confetti i {
    width: calc(var(--sz) * .7); height: calc(var(--sz) * 1.6);
    background: var(--tint); opacity: .9; border-radius: 1px;
}

/* rain: thin lines, falling straight and fast */
.ts-season--rain i {
    width: 1.5px; height: calc(var(--sz) * 3);
    background: linear-gradient(to bottom, transparent, rgba(255,255,255,.55));
}
.ts-season--rain i { animation-name: tsFallStraight; }
@keyframes tsFallStraight {
    0%   { transform: translate3d(0, -12vh, 0); }
    100% { transform: translate3d(0, 86vh, 0); }
}

/* the ornament in the corner */
/* The ornament sits on the left. The chat bubble lives in the
   bottom right corner and a tree on top of it stops people using
   it -- a decoration that breaks a button is worse than none. */
.ts-ornament {
    position: fixed; left: 14px; bottom: 14px; z-index: 2;
    pointer-events: none; width: 104px; height: 128px;
    filter: drop-shadow(0 10px 18px rgba(0,0,0,.28));
}
@media (max-width: 720px) { .ts-ornament { width: 66px; height: 82px; left: 8px; bottom: 80px; } }

/* A greeting, sitting under the menu bar.
   The bar is fixed, so a line at the very top of the page would be
   drawn underneath it and cover the logo. The margin clears it, and
   the script below measures the real height rather than trusting
   64px, which changes with the breakpoint. */
.ts-greeting {
    position: relative; z-index: 3; margin: var(--ts-navh, 64px) 0 0; padding: .45rem 1rem;
    text-align: center; font-weight: 700; font-size: .9rem; letter-spacing: .01em;
    color: #fff; background: var(--ts-season-accent, #D62828);
}

@media (prefers-reduced-motion: reduce) {
    .ts-season { display: none; }
}
</style>

<?php if ($s['greeting'] !== ''): ?>
    <div class="ts-greeting" style="--ts-season-accent: <?= $e($accent) ?>;"><?= $e($s['greeting']) ?></div>
    <script>
    /** Clear whatever height the menu bar actually has. */
    (function () {
        function fit() {
            var bar = document.querySelector('.navbar, header nav, body > nav');
            if (!bar) { return; }
            var cs = getComputedStyle(bar);
            if (cs.position !== 'fixed' && cs.position !== 'sticky') { return; }
            var h = Math.round(bar.getBoundingClientRect().height);
            if (h > 0) { document.documentElement.style.setProperty('--ts-navh', h + 'px'); }
        }
        fit();
        window.addEventListener('resize', fit);
        window.addEventListener('load', fit);
    }());
    </script>
<?php endif; ?>

<?php if ($s['effect'] !== ''): ?>
<div class="ts-season ts-season--<?= $e($s['effect']) ?>" aria-hidden="true" data-season-count="<?= (int) $count ?>"
     style="--tint: <?= $e($accent) ?>;"></div>
<style>body.public-layout { position: relative; }</style>
<script>
/**
 * Scatter the falling pieces.
 *
 * Built here rather than printed by PHP so each visitor gets a
 * different arrangement, and so none of it exists at all for someone
 * who has asked for less motion.
 */
(function () {
    var box = document.querySelector('.ts-season');
    if (!box) { return; }
    if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        box.remove();
        return;
    }

    var n = parseInt(box.getAttribute('data-season-count'), 10) || 30;
    var frag = document.createDocumentFragment();

    for (var i = 0; i < n; i++) {
        var p = document.createElement('i');
        var size = 4 + Math.random() * 9;
        p.style.setProperty('--sz', size.toFixed(1) + 'px');
        p.style.setProperty('--drift', (Math.random() * 16 - 8).toFixed(1) + 'vw');
        p.style.setProperty('--spin', Math.round(Math.random() * 720 - 360) + 'deg');
        p.style.left = (Math.random() * 100).toFixed(2) + '%';
        p.style.animationDuration = (7 + Math.random() * 11).toFixed(1) + 's';
        p.style.animationDelay = (-Math.random() * 18).toFixed(1) + 's';
        frag.appendChild(p);
    }
    box.appendChild(frag);

    // A tab nobody is looking at should not be animating.
    document.addEventListener('visibilitychange', function () {
        box.style.animationPlayState = document.hidden ? 'paused' : 'running';
        box.style.display = document.hidden ? 'none' : '';
    });
}());
</script>
<?php endif; ?>

<?php if ($s['ornament'] !== ''): ?>
<div class="ts-ornament" aria-hidden="true">
<?php if ($s['ornament'] === 'tree'): ?>
    <svg viewBox="0 0 80 100" width="100%" height="100%">
        <rect x="35" y="80" width="10" height="14" rx="2" fill="#7C4A21"/>
        <polygon points="40,6 60,38 20,38" fill="#15803D"/>
        <polygon points="40,24 66,58 14,58" fill="#166534"/>
        <polygon points="40,42 72,82 8,82" fill="#14532D"/>
        <circle cx="30" cy="48" r="3.2" fill="<?= $e($accent) ?>"/>
        <circle cx="52" cy="52" r="3.2" fill="#FACC15"/>
        <circle cx="40" cy="68" r="3.2" fill="<?= $e($accent) ?>"/>
        <circle cx="26" cy="72" r="3" fill="#FACC15"/>
        <circle cx="56" cy="74" r="3" fill="<?= $e($accent) ?>"/>
        <polygon points="40,0 43.5,8 52,8 45,13 48,21 40,16 32,21 35,13 28,8 36.5,8" fill="#FBBF24"/>
    </svg>
<?php elseif ($s['ornament'] === 'lantern'): ?>
    <svg viewBox="0 0 80 100" width="100%" height="100%">
        <line x1="40" y1="0" x2="40" y2="16" stroke="#94A3B8" stroke-width="2"/>
        <polygon points="40,16 68,46 40,76 12,46" fill="<?= $e($accent) ?>" opacity=".92"/>
        <polygon points="40,24 60,46 40,68 20,46" fill="#FDE68A" opacity=".55"/>
        <line x1="40" y1="76" x2="40" y2="86" stroke="<?= $e($accent) ?>" stroke-width="2"/>
        <line x1="30" y1="76" x2="26" y2="90" stroke="<?= $e($accent) ?>" stroke-width="1.6"/>
        <line x1="50" y1="76" x2="54" y2="90" stroke="<?= $e($accent) ?>" stroke-width="1.6"/>
        <circle cx="40" cy="46" r="20" fill="#FEF3C7" opacity=".22"/>
    </svg>
<?php elseif ($s['ornament'] === 'oillamp'): ?>
    <svg viewBox="0 0 80 100" width="100%" height="100%">
        <ellipse cx="40" cy="78" rx="26" ry="8" fill="#92400E"/>
        <path d="M14 78 Q40 58 66 78 Z" fill="#B45309"/>
        <path d="M40 52 q5 7 0 13 q-5-6 0-13 Z" fill="#FBBF24"/>
        <path d="M40 46 q7 10 0 20 q-7-10 0-20 Z" fill="#FDE68A" opacity=".7"/>
        <circle cx="40" cy="58" r="18" fill="#FDE68A" opacity=".18"/>
        <rect x="36" y="84" width="8" height="10" rx="2" fill="#78350F"/>
    </svg>
<?php elseif ($s['ornament'] === 'balloons'): ?>
    <svg viewBox="0 0 80 100" width="100%" height="100%">
        <ellipse cx="26" cy="30" rx="15" ry="19" fill="<?= $e($accent) ?>"/>
        <ellipse cx="54" cy="24" rx="13" ry="17" fill="#FACC15"/>
        <ellipse cx="42" cy="46" rx="12" ry="15" fill="#2563EB"/>
        <path d="M26 49 q6 22 10 44" stroke="#64748B" stroke-width="1.4" fill="none"/>
        <path d="M54 41 q-4 26 -12 52" stroke="#64748B" stroke-width="1.4" fill="none"/>
        <path d="M42 61 q2 18 0 32" stroke="#64748B" stroke-width="1.4" fill="none"/>
    </svg>
<?php else: ?>
    <svg viewBox="0 0 80 100" width="100%" height="100%">
        <polygon points="40,14 50,44 82,44 56,62 66,92 40,74 14,92 24,62 -2,44 30,44" fill="<?= $e($accent) ?>"/>
        <polygon points="40,28 46,46 64,46 50,56 56,74 40,63 24,74 30,56 16,46 34,46" fill="#FDE68A" opacity=".8"/>
    </svg>
<?php endif; ?>
</div>
<?php endif; ?>
