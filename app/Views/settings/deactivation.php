<?php
/**
 * Settings - Deactivation thresholds
 *
 * These three numbers are the ones the daily check reads
 * (App\Models\FeeRisk, run by App\Services\TimedJobs). It counts how many
 * months of fees a student owes and moves them from safe, to grace,
 * to high risk, to deactivated.
 *
 * The page used to offer four options in days plus a target type.
 * Nothing read any of it, and the save threw it all away while saying
 * it had worked, so the office could not tell.
 *
 * Variables: $settings (setting_key => setting_value), $standing (who
 * the numbers apply to today)
 */

$settings = $settings ?? [];
$grace    = (int) ($settings['grace_period_months']      ?? 1);
$high     = (int) ($settings['high_risk_months']         ?? 2);
$auto     = (int) ($settings['auto_deactivation_months'] ?? 3);
$autoOn   = ($settings['auto_deactivation_on'] ?? '0') === '1';
$standing = $standing ?? [];

$presets = [
    1 => ['grace' => 1, 'high' => 2, 'auto' => 3],
    2 => ['grace' => 2, 'high' => 3, 'auto' => 4],
    3 => ['grace' => 2, 'high' => 4, 'auto' => 6],
    4 => ['grace' => 3, 'high' => 6, 'auto' => 9],
];
?>

<div class="page-header">
    <h1 class="page-header__title"><?= te('Deactivation Settings') ?></h1>
</div>

<!-- What the system is using right now -->
<div class="card mb-3">
    <h3 style="margin-bottom:0.75rem;"><?= te('Current Configuration') ?></h3>
    <div class="d-flex flex-wrap gap-2">
        <div>
            <span class="text-xs text-muted"><?= te('Grace Period') ?></span>
            <div class="font-bold text-primary"><?= te('{n} months unpaid', ['n' => $grace]) ?></div>
        </div>
        <div>
            <span class="text-xs text-muted"><?= te('High Risk') ?></span>
            <div class="font-bold"><?= te('{n} months unpaid', ['n' => $high]) ?></div>
        </div>
        <div>
            <span class="text-xs text-muted"><?= te('Automatic Deactivation') ?></span>
            <div class="font-bold"><?= te('{n} months unpaid', ['n' => $auto]) ?> &middot; <?= $autoOn ? te('On') : te('Off') ?></div>
        </div>
    </div>
    <div class="form-hint" style="margin-top:0.75rem;">
        <?= te('Every active student is checked against these three numbers once a day. Only a month that was billed, is late and is still unpaid counts. Free cards are never counted.') ?>
    </div>
</div>

<!-- Configuration Form -->
<div class="card" style="max-width:900px;">
    <h3 style="margin-bottom:1rem;"><?= te('Configure Deactivation Periods') ?></h3>

    <form method="POST" action="<?= BASE_URL ?>/settings/deactivation">
        <?php if (function_exists('csrfField')): ?><?= csrfField() ?><?php endif; ?>

        <div class="form-group">
            <label class="form-label" for="grace_period_months"><?= te('Grace Period') ?></label>
            <input type="number" id="grace_period_months" name="grace_period_months"
                   class="form-control" style="width:120px;" min="1" max="24"
                   value="<?= $grace ?>" required>
            <div class="form-hint"><?= te('Months of unpaid fees before a student is marked as being in the grace period.') ?></div>
        </div>

        <div class="form-group">
            <label class="form-label" for="high_risk_months"><?= te('High Risk') ?></label>
            <input type="number" id="high_risk_months" name="high_risk_months"
                   class="form-control" style="width:120px;" min="1" max="24"
                   value="<?= $high ?>" required>
            <div class="form-hint"><?= te('Months of unpaid fees before a student is marked as high risk.') ?></div>
        </div>

        <div class="form-group">
            <label class="form-label" for="auto_deactivation_months"><?= te('Automatic Deactivation') ?></label>
            <input type="number" id="auto_deactivation_months" name="auto_deactivation_months"
                   class="form-control" style="width:120px;" min="1" max="24"
                   value="<?= $auto ?>" required>
            <div class="form-hint"><?= te('Months of unpaid fees before the student has reached the limit.') ?></div>
        </div>

        <div class="form-group">
            <label class="form-check" style="cursor:pointer;">
                <input type="checkbox" name="auto_deactivation_on" value="1" <?= $autoOn ? 'checked' : '' ?>>
                <strong><?= te('Deactivate a student who reaches the limit automatically') ?></strong>
            </label>
            <div class="form-hint"><?= te('Off: nobody is deactivated, the list below only shows who has reached the limit. On: they are deactivated at the daily check and cannot log in until the office switches them back on.') ?></div>
        </div>

        <div class="form-group">
            <label class="form-label"><?= te('Ready-made settings') ?></label>
            <div class="d-flex flex-wrap gap-2">
                <?php foreach ($presets as $n => $p): ?>
                    <button type="button" class="btn btn--ghost btn--sm js-preset"
                            data-grace="<?= $p['grace'] ?>" data-high="<?= $p['high'] ?>" data-auto="<?= $p['auto'] ?>">
                        <?= te('Option {n}', ['n' => $n]) ?>
                        <span class="text-xs text-muted">(<?= $p['grace'] ?> / <?= $p['high'] ?> / <?= $p['auto'] ?>)</span>
                    </button>
                <?php endforeach; ?>
            </div>
            <div class="form-hint"><?= te('These only fill the three boxes above. Nothing is saved until you press Save.') ?></div>
        </div>

        <button type="submit" class="btn btn--primary"><?= te('Save Configuration') ?></button>
    </form>
</div>

<div class="card mt-3">
    <h3 style="margin-bottom:.75rem;"><?= te('Students with unpaid months today') ?> (<?= count($standing) ?>)</h3>
    <?php if ($standing === []): ?>
        <p class="text-sm text-muted" style="margin:0;"><?= te('Nobody is behind with their fees.') ?></p>
    <?php else: ?>
        <div class="table-wrapper"><table class="data-table">
            <thead><tr><th><?= te('Student') ?></th><th><?= te('Class') ?></th><th class="text-right"><?= te('Unpaid months') ?></th><th class="text-right"><?= te('Amount') ?></th><th><?= te('Status') ?></th></tr></thead>
            <tbody>
            <?php foreach (array_slice($standing, 0, 200) as $r): ?>
                <tr>
                    <td><a href="<?= BASE_URL ?>/students/<?= (int) $r['student_id'] ?>"><?= htmlspecialchars((string) $r['full_name'], ENT_QUOTES, 'UTF-8') ?></a>
                        <div class="text-xs text-muted"><?= htmlspecialchars((string) $r['student_id_display'], ENT_QUOTES, 'UTF-8') ?></div></td>
                    <td><?= htmlspecialchars((string) $r['class_name'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td class="text-right"><?= (int) $r['months'] ?></td>
                    <td class="text-right">Rs. <?= number_format((float) $r['balance'], 2) ?></td>
                    <td><span class="badge badge--<?= $r['state'] === 'grace' ? 'warning' : 'danger' ?>"><?= $r['state'] === 'deactivated' ? te('Limit reached') : ($r['state'] === 'high_risk' ? te('High Risk') : te('Grace Period')) ?></span></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>
</div>

<script>
(function () {
    document.querySelectorAll('.js-preset').forEach(function (b) {
        b.addEventListener('click', function () {
            document.getElementById('grace_period_months').value = b.dataset.grace;
            document.getElementById('high_risk_months').value = b.dataset.high;
            document.getElementById('auto_deactivation_months').value = b.dataset.auto;
        });
    });
})();
</script>
