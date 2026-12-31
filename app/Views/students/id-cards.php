<?php
/**
 * A sheet of student ID cards, laid out for an A4 printer.
 *
 * Eight to a page, in the usual 86 x 54 mm card size, with a thin cut
 * line around each. The screen version shows a Print button and a
 * short note; neither appears on the paper.
 *
 * @var array<string, mixed> $class
 * @var array<int, array<string, mixed>> $students
 */

$e = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$initials = static function (string $name): string {
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $first = mb_substr($parts[0] ?? '', 0, 1);
    $last = count($parts) > 1 ? mb_substr((string) end($parts), 0, 1) : '';

    return mb_strtoupper($first . $last);
};
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(function_exists('lang_current') ? lang_current() : 'en', ENT_QUOTES, 'UTF-8') ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $e($pageTitle ?? 'ID cards') ?></title>
<style>
    :root { --ink:#0F2464; --accent:#F5B301; }
    * { box-sizing:border-box; }
    body { margin:0; background:#F1F5F9; font-family:'Segoe UI', system-ui, sans-serif; color:#0f172a; }

    .sheet-head { padding:1.2rem 1.4rem; display:flex; flex-wrap:wrap; gap:1rem; align-items:center; justify-content:space-between; }
    .sheet-head h1 { font-size:1.15rem; margin:0; }
    .sheet-head p { margin:.25rem 0 0; font-size:.85rem; color:#475569; }
    .sheet-head button, .sheet-head a { font:inherit; font-size:.85rem; padding:.5rem .9rem; border-radius:8px; border:1px solid #CBD5E1;
        background:#fff; color:#0f172a; cursor:pointer; text-decoration:none; }
    .sheet-head button { background:var(--ink); color:#fff; border-color:var(--ink); }

    .sheet { display:grid; grid-template-columns:repeat(2, 86mm); gap:6mm; justify-content:center; padding:0 1rem 2rem; }

    /* The card itself: the same face the student sees in their portal. */
    .card { position:relative; overflow:hidden; width:86mm; height:54mm; border-radius:3mm; padding:4mm 4.5mm; color:#fff;
        background:linear-gradient(135deg, #17348A 0%, #0F2464 100%); outline:1px dashed #94A3B8; outline-offset:2mm; }
    .card::before { content:""; position:absolute; left:0; right:0; top:0; height:2mm; background:var(--accent); }
    .card__brand { font-size:2.6mm; font-weight:800; letter-spacing:.04em; margin-top:1mm; }
    .card__body { display:flex; gap:3mm; align-items:center; margin-top:3mm; }
    .card__face { width:14mm; height:14mm; border-radius:2.5mm; background:var(--accent); color:#1a1300; display:grid; place-items:center;
        font-weight:800; font-size:5mm; flex:0 0 14mm; }
    .card__who { min-width:0; flex:1; }
    .card__name { font-weight:800; font-size:3.8mm; line-height:1.15; }
    .card__class { font-size:2.7mm; opacity:.9; margin-top:.6mm; }
    .card__no { font-family:ui-monospace, Consolas, monospace; font-size:3.4mm; letter-spacing:.08em; margin-top:1.2mm; color:var(--accent); }
    /* White behind the code, always: a QR on a dark card will not scan. */
    .card__qr { background:#fff; padding:1mm; border-radius:1.5mm; line-height:0; flex:0 0 auto; }
    .card__qr svg { display:block; width:17mm; height:17mm; }
    .card__foot { position:absolute; left:4.5mm; right:4.5mm; bottom:3mm; display:flex; justify-content:space-between; font-size:2.4mm; opacity:.85; }

    .empty { text-align:center; padding:3rem 1rem; color:#475569; }

    /* The cards keep their real size for the printer; a phone shows one to a
       row instead of cutting both in half. */
    @media screen and (max-width: 720px) { .sheet { grid-template-columns: minmax(0, 86mm); } }
    @media screen and (max-width: 360px) { .card { width: 100%; } }

    @media print {
        @page { size:A4 portrait; margin:10mm; }
        body { background:#fff; }
        .sheet-head { display:none; }
        .sheet { padding:0; gap:4mm; }
        .card { outline:1px dashed #CBD5E1; break-inside:avoid; -webkit-print-color-adjust:exact; print-color-adjust:exact; }
    }
</style>
</head>
<body>

<div class="sheet-head">
    <div>
        <h1><?= $e($class['class_name'] ?? '') ?> &mdash; <?= count($students) ?> <?= count($students) === 1 ? 'card' : 'cards' ?></h1>
        <p>
            <?= $e($class['institute_name'] ?? '') ?>
            <?php if (!empty($class['teacher_name'])): ?> &middot; <?= $e($class['teacher_name']) ?><?php endif; ?>
            &middot; Print on A4 and cut along the dashed lines. The scanner reads the square code.
        </p>
    </div>
    <div style="display:flex; gap:.5rem;">
        <a href="<?= BASE_URL ?>/classes/<?= (int) ($class['id'] ?? 0) ?>/edit">&larr; Back to the class</a>
        <button type="button" onclick="window.print()">&#128424; Print</button>
    </div>
</div>

<?php if ($students === []): ?>
    <p class="empty">No active students are enrolled in this class yet, so there is nothing to print.</p>
<?php else: ?>
    <div class="sheet">
        <?php foreach ($students as $s): ?>
            <div class="card">
                <div class="card__brand">SCIENCE CLASSES<?php if (!empty($class['teacher_name'])): ?> &middot; <?= $e($class['teacher_name']) ?><?php endif; ?></div>
                <div class="card__body">
                    <div class="card__face"><?= $e($initials((string) $s['full_name'])) ?></div>
                    <div class="card__who">
                        <div class="card__name"><?= $e($s['full_name']) ?></div>
                        <div class="card__class"><?= $e($class['class_name'] ?? '') ?></div>
                        <div class="card__no"><?= $e($s['student_id_display']) ?></div>
                    </div>
                    <?php if (!empty($s['student_id_display'])): ?>
                        <div class="card__qr"><?= \App\Services\QrCode::svg((string) $s['student_id_display'], 64) ?></div>
                    <?php endif; ?>
                </div>
                <div class="card__foot">
                    <span><?= $e($class['institute_name'] ?? '') ?></span>
                    <span>Valid <?= date('Y') ?></span>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

</body>
</html>
