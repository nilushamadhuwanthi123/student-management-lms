<?php
/**
 * Settings - Deactivation thresholds
 *
 * These three numbers are the ones the nightly job actually reads
 * (App\Models\FeeRisk::checkAndUpdateRiskStates). It counts how many
 * months of fees a student owes and moves them from safe, to grace,
 * to high risk, to deactivated.
 *
 * The page used to offer four options in days plus a target type.
 * Nothing read any of it, and the save threw it all away while saying
 * it had worked, so the office could not tell.
 *
 * Variables: $settings (setting_key => setting_value)
 */

$settings = $settings ?? [];
$grace    = (int) ($settings['grace_period_months']      ?? 1);
$high     = (int) ($settings['high_risk_months']         ?? 2);
$auto     = (int) ($settings['auto_deactivation_months'] ?? 3);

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
            <div class="font-bold"><?= te('{n} months unpaid', ['n' => $auto]) ?></div>
        </div>
    </div>
    <div class="form-hint" style="margin-top:0.75rem;">
        <?= te('The nightly job checks every active student against these three numbers. A student under the grace number is safe.') ?>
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
            <div class="form-hint"><?= te('Months of unpaid fees before the account is deactivated by the nightly job.') ?></div>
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
