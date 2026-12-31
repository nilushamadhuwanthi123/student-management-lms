<?php
/** Staff list of event photo albums. */
$albums = $albums ?? [];
$types = $types ?? [];
$e = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title"><?= te('Event albums') ?></h1>
        <p class="text-sm text-muted"><?= te('Photos from practical sessions, workshops, prize givings, counselling sessions and field trips. Published albums appear on the Events page of the website.') ?></p>
    </div>
    <div class="page-header__actions">
        <a href="<?= BASE_URL ?>/event-albums/create" class="btn btn--primary">+ <?= te('New album') ?></a>
    </div>
</div>

<?php if ($albums === []): ?>
    <div class="card">
        <div style="padding:3rem 1.5rem; text-align:center;" class="text-sm text-muted">
            <?= te('No albums yet. Create one, add the photos, then publish it.') ?>
        </div>
    </div>
<?php else: ?>
<div class="card">
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th><?= te('Topic') ?></th>
                    <th><?= te('Kind') ?></th>
                    <th><?= te('Date') ?></th>
                    <th><?= te('Branch') ?></th>
                    <th class="text-right"><?= te('Photos') ?></th>
                    <th><?= te('On the website') ?></th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($albums as $a): ?>
                <tr>
                    <td><strong><?= $e($a['title']) ?></strong></td>
                    <td class="text-sm text-muted"><?= te($types[$a['event_type']] ?? $a['event_type']) ?></td>
                    <td class="text-sm"><?= $a['event_date'] ? $e(lang_date('j M Y', strtotime((string) $a['event_date']))) : '<span class="text-muted">&mdash;</span>' ?></td>
                    <td class="text-sm"><?= $a['branch_name'] ? $e($a['branch_name']) : '<span class="text-muted">' . te('All branches') . '</span>' ?></td>
                    <td class="text-right"><?= (int) $a['photo_count'] ?></td>
                    <td>
                        <?php if ((int) $a['is_published'] === 1 && (int) $a['photo_count'] > 0): ?>
                            <span class="badge badge--success"><?= te('Shown') ?></span>
                        <?php elseif ((int) $a['is_published'] === 1): ?>
                            <span class="badge badge--warning"><?= te('Published, but has no photos') ?></span>
                        <?php else: ?>
                            <span class="badge"><?= te('Draft') ?></span>
                        <?php endif; ?>
                    </td>
                    <td class="text-right">
                        <a class="btn btn--sm" href="<?= BASE_URL ?>/event-albums/<?= (int) $a['id'] ?>/edit"><?= te('Open') ?></a>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>
