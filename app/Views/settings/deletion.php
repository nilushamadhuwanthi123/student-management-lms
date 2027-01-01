<?php
/**
 * Settings - Deletion Path Configuration
 *
 * Variables: $settings
 */

$settings      = $settings ?? [];
$approvalChain = $settings['deletion_approval_chain'] ?? 'teacher_coordinator_admin';
$withCoordinator = $approvalChain === 'teacher_coordinator_admin';

// Who has to agree, by who asks. StudentController::delete() does this.
$paths = [
    ['who' => 'Staff',       'then' => $withCoordinator ? ['Coordinator', 'Admin', 'Super Admin'] : ['Admin', 'Super Admin']],
    ['who' => 'Coordinator', 'then' => ['Admin', 'Super Admin']],
    ['who' => 'Admin',       'then' => ['Super Admin']],
    ['who' => 'Super Admin', 'then' => []],
];
?>

<div class="page-header">
    <div>
        <h1 class="page-header__title"><?= te('Deletion Settings') ?></h1>
        <p class="text-sm text-muted"><?= te('Who has to agree before a student is deleted for good.') ?></p>
    </div>
</div>

<div class="card mb-3" style="max-width:900px;">
    <h3 style="margin-bottom:1rem;"><?= te('What happens now') ?></h3>
    <?php foreach ($paths as $path): ?>
        <div class="d-flex items-center gap-1 flex-wrap" style="padding:.6rem 0; border-top:1px solid var(--border);">
            <span class="text-sm" style="min-width:11rem;"><?= te('{role} asks', ['role' => t($path['who'])]) ?></span>
            <?php if ($path['then'] === []): ?>
                <span class="text-sm text-muted"><?= te('Deleted straight away') ?></span>
            <?php endif; ?>
            <?php foreach ($path['then'] as $step): ?>
                <span class="text-muted">&rarr;</span><span class="badge badge--info"><?= te($step) ?></span>
            <?php endforeach; ?>
        </div>
    <?php endforeach; ?>
    <p class="form-hint" style="margin:.75rem 0 0;"><?= te('If nobody has one of these roles, that step is left out.') ?></p>
</div>

<!-- Configuration Form -->
<div class="card" style="max-width:900px;">
    <h3 style="margin-bottom:1rem;"><?= te('Configure Approval Chain') ?></h3>

    <form method="POST" action="<?= BASE_URL ?>/settings/deletion">
        <?php if (function_exists('csrfField')): ?><?= csrfField() ?><?php endif; ?>

        <div class="form-group">
            <label class="form-label"><?= te('Approval Chain') ?></label>
            <div class="d-flex flex-wrap gap-2">
                <label class="form-check" style="padding:1rem;border:1px solid var(--border);border-radius:var(--radius);flex:1;min-width:220px;cursor:pointer;<?= $approvalChain === 'teacher_coordinator_admin' ? 'border-color:var(--primary);background:var(--primary-light);' : '' ?>">
                    <input type="radio" name="approval_chain" value="teacher_coordinator_admin" <?= $approvalChain === 'teacher_coordinator_admin' ? 'checked' : '' ?>>
                    <div>
                        <strong><?= te('Staff') ?> &rarr; <?= te('Coordinator') ?> &rarr; <?= te('Admin') ?> &rarr; <?= te('Super Admin') ?></strong>
                        <div class="text-sm text-muted"><?= te('The coordinator looks at it first') ?></div>
                    </div>
                </label>
                <label class="form-check" style="padding:1rem;border:1px solid var(--border);border-radius:var(--radius);flex:1;min-width:220px;cursor:pointer;<?= $approvalChain === 'teacher_admin' ? 'border-color:var(--primary);background:var(--primary-light);' : '' ?>">
                    <input type="radio" name="approval_chain" value="teacher_admin" <?= $approvalChain === 'teacher_admin' ? 'checked' : '' ?>>
                    <div>
                        <strong><?= te('Staff') ?> &rarr; <?= te('Admin') ?> &rarr; <?= te('Super Admin') ?></strong>
                        <div class="text-sm text-muted"><?= te('Straight to the admin') ?></div>
                    </div>
                </label>
            </div>
        </div>

        <button type="submit" class="btn btn--primary"><?= te('Save Configuration') ?></button>
    </form>
</div>
