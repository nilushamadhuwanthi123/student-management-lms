<?php
/**
 * A link to an album that is not published, has no photos, or never
 * existed. Shown as a page rather than a bare 404 so the visitor has
 * somewhere to go next instead of a dead end.
 */
require __DIR__ . '/_site.php';
?>
<section class="ts-hero" style="padding:6rem 0 3rem;">
    <div class="ts-wrap">
        <h1><?= te('That album is not here') ?></h1>
        <p class="ts-muted" style="max-width:52ch;">
            <?= te('It may have been taken down, or the link may be wrong. The other albums are on the Events page.') ?>
        </p>
        <p style="margin-top:1.4rem;">
            <a class="ts-btn" href="<?= BASE_URL ?>/events"><?= te('Go to Events') ?></a>
        </p>
    </div>
</section>
