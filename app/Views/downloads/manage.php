<?php
/**
 * Manage the public Downloads page: super admin or teacher.
 * Variables: $items (every row, newest first)
 */
$items = $items ?? [];
$categories = $categories ?? [];
$e = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

// The list follows the folders, the way the public page shows them.
$folderParts = static fn ($c): array => array_values(array_filter(array_map('trim', explode('/', (string) $c)), static fn (string $p): bool => $p !== ''));
$byFolder = [];
foreach ($items as $it) {
    $parts = $folderParts($it['category'] ?? '');
    for ($n = 1; $n < count($parts); $n++) {
        $byFolder[implode('/', array_slice($parts, 0, $n))] ??= [];
    }
    $byFolder[implode('/', $parts)][] = $it;
}
uksort($byFolder, static fn ($a, $b): int => ((string) $a === '') <=> ((string) $b === '') ?: strnatcasecmp(str_replace('/', "\x01", (string) $a), str_replace('/', "\x01", (string) $b)));
$folderPaths = array_values(array_filter(array_map('strval', array_keys($byFolder)), static fn (string $p): bool => $p !== ''));
?>
<datalist id="downloadCategoryList">
    <?php foreach ($categories as $cat): ?><option value="<?= $e($cat) ?>"><?php endforeach; ?>
</datalist>

<div class="page-header">
    <div>
        <h1 class="page-header__title"><?= te('Downloads') ?></h1>
        <p class="text-sm text-muted"><?= te('Past papers, notes and other files the teacher or super admin has shared.') ?>
            <?= te('Put the files up here, as many at once as you like, or paste a link to a Google Drive folder instead.') ?>
            <?= te('Each one goes into a folder, and folders can hold folders: Grade 11, inside it Science, inside that 1st Term. Choose the folder, or make a new one inside it. With no folder the item sits under "Other files".') ?></p>
    </div>
</div>

<?php if ($items !== []): ?>
<div class="card mb-3" style="padding:0;">
    <?php foreach ($byFolder as $folder => $inFolder): ?>
    <?php $folder = (string) $folder; $names = $folderParts($folder); $depth = max(0, count($names) - 1); ?>
    <details open style="margin-left:<?= $depth * 1.4 ?>rem; border-top:1px solid var(--border-color,#eee);">
        <summary style="display:flex; align-items:center; gap:.6rem; flex-wrap:wrap; padding:.65rem 1.1rem; cursor:pointer; background:var(--surface-sunken); font-weight:700;">
            <span style="flex:1; min-width:0; overflow-wrap:anywhere;">&#128193; <?= $folder === '' ? te('Other files') : $e(end($names)) ?>
                <span class="text-xs text-muted" style="font-weight:500;">(<?= count($inFolder) ?>)</span></span>
            <?php if ($folder !== ''): ?>
                <button type="button" class="btn btn--ghost btn--xs" data-add-here="<?= $e($folder) ?>">+ <?= te('Add files here') ?></button>
                <button type="button" class="btn btn--ghost btn--xs" data-edit-folder><?= te('Rename or move') ?></button>
            <?php endif; ?>
        </summary>
        <?php if ($folder !== ''): ?>
        <div data-folder-form hidden style="padding:1rem 1.1rem; border-top:1px dashed var(--border-color,#ddd);">
            <form method="POST" action="<?= BASE_URL ?>/downloads/folder" style="display:grid; grid-template-columns:repeat(auto-fit, minmax(200px, 1fr)); gap:.75rem; align-items:end;">
                <?= csrfField() ?>
                <input type="hidden" name="from" value="<?= $e($folder) ?>">
                <div class="form-group" style="margin:0;">
                    <label class="form-label"><?= te('Folder name') ?></label>
                    <input type="text" name="name" class="form-control" maxlength="80" required value="<?= $e(end($names)) ?>">
                </div>
                <div class="form-group" style="margin:0;">
                    <label class="form-label"><?= te('Inside') ?></label>
                    <?php $parentNow = implode('/', array_slice($names, 0, -1)); ?>
                    <select name="parent" class="form-control">
                        <option value=""><?= te('At the top, in no folder') ?></option>
                        <?php foreach ($folderPaths as $fp): if ($fp === $folder || str_starts_with($fp, $folder . '/')) { continue; } $fpNames = explode('/', $fp); ?>
                            <option value="<?= $e($fp) ?>" <?= $fp === $parentNow ? 'selected' : '' ?>><?= str_repeat('&emsp;', count($fpNames) - 1) ?>&#128193; <?= $e(end($fpNames)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div><button type="submit" class="btn btn--primary btn--sm"><?= te('Save changes') ?></button></div>
            </form>
            <form method="POST" action="<?= BASE_URL ?>/downloads/folder" style="margin:.75rem 0 0;" data-confirm="<?= te('Take this folder away? The files in it are kept and move one level up.') ?>">
                <?= csrfField() ?>
                <input type="hidden" name="from" value="<?= $e($folder) ?>">
                <input type="hidden" name="what" value="take_away">
                <button type="submit" class="btn btn--ghost btn--xs"><?= te('Take the folder away, keep its files') ?></button>
            </form>
        </div>
        <?php endif; ?>
    <?php foreach ($inFolder as $it): ?>
        <div class="list-row" style="padding:.9rem 1.1rem; border-top:1px solid var(--border-color,#eee);">
            <div style="flex:1; min-width:0;">
                <div style="font-weight:600;">
                    <?= $e($it['title']) ?>
                    <?php if (!empty($it['category'])): ?><span class="badge badge--neutral" style="font-weight:500;">&#128193; <?= $e($it['category']) ?></span><?php endif; ?>
                </div>
                <div class="text-xs text-muted" style="word-break:break-all;">
                    <span class="badge badge--neutral" style="font-weight:600;"><?= $e(\App\Services\DownloadService::kindOf($it)) ?></span>
                    <?php if (!empty($it['file_path'])): ?>
                        <?= $e($it['original_name'] ?? '') ?>
                        <?php $sz = \App\Services\DownloadService::readableSize(isset($it['file_size']) ? (int) $it['file_size'] : null); ?>
                        <?php if ($sz !== ''): ?>&middot; <?= $e($sz) ?><?php endif; ?>
                        &middot; <a href="<?= $e(\App\Services\DownloadService::href($it)) ?>"><?= te('Open') ?></a>
                    <?php else: ?>
                        <?= $e($it['drive_url'] ?? '') ?>
                    <?php endif; ?>
                </div>
            </div>
            <span class="badge <?= $it['is_active'] ? 'badge--success' : 'badge--neutral' ?>"><?= $it['is_active'] ? te('Active') : te('Inactive') ?></span>
            <div class="d-flex gap-1">
                <form method="POST" action="<?= BASE_URL ?>/downloads/<?= (int) $it['id'] ?>/toggle" style="margin:0;">
                    <?= csrfField() ?>
                    <button type="submit" class="btn btn--ghost btn--xs"><?= $it['is_active'] ? te('Deactivate') : te('Activate') ?></button>
                </form>
                <button type="button" class="btn btn--ghost btn--xs" onclick="document.getElementById('editDl<?= (int) $it['id'] ?>').style.display='block'; this.closest('div').style.display='none';"><?= te('Edit') ?></button>
                <form method="POST" action="<?= BASE_URL ?>/downloads/<?= (int) $it['id'] ?>/delete" style="margin:0;" data-confirm="<?= $e(t('Delete {title}? This cannot be undone.', ['title' => $it['title']])) ?>">
                    <?= csrfField() ?>
                    <button type="submit" class="btn btn--danger btn--xs"><?= te('Delete') ?></button>
                </form>
            </div>
        </div>
        <div id="editDl<?= (int) $it['id'] ?>" style="display:none; padding:1rem 1.1rem; border-top:1px dashed var(--border-color,#ddd); background:var(--surface-sunken);">
            <form method="POST" action="<?= BASE_URL ?>/downloads/<?= (int) $it['id'] ?>/update">
                <?= csrfField() ?>
                <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap:.75rem;">
                    <div class="form-group">
                        <label class="form-label"><?= te('Title') ?></label>
                        <input type="text" name="title" class="form-control" value="<?= $e($it['title']) ?>" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label"><?= te('Folder') ?></label>
                        <input type="text" name="category" class="form-control" list="downloadCategoryList" value="<?= $e($it['category'] ?? '') ?>" placeholder="<?= $e(t('e.g. Grade 10 Papers, or Grade 11/Science/1st Term')) ?>">
                    </div>
                    <?php if (empty($it['file_path'])): ?>
                    <div class="form-group">
                        <label class="form-label"><?= te('Link') ?></label>
                        <input type="url" name="drive_url" maxlength="500" class="form-control" value="<?= $e($it['drive_url'] ?? '') ?>" required>
                    </div>
                    <?php else: ?>
                    <div class="form-group">
                        <label class="form-label"><?= te('File') ?></label>
                        <div class="form-control" style="background:var(--surface-sunken); border-style:dashed;">
                            <?= $e($it['original_name'] ?? '') ?>
                        </div>
                        <div class="form-hint text-xs"><?= te('To put a different file in its place, delete this one and upload the new file.') ?></div>
                    </div>
                    <?php endif; ?>
                    <div class="form-group">
                        <label class="form-label"><?= te('Order (lower shows first)') ?></label>
                        <input type="number" name="sort_order" class="form-control" value="<?= (int) $it['sort_order'] ?>">
                    </div>
                </div>
                <label style="display:flex; align-items:center; gap:.4rem; margin:.75rem 0;">
                    <input type="checkbox" name="is_active" value="1" <?= $it['is_active'] ? 'checked' : '' ?>>
                    <?= te('Active') ?>
                </label>
                <button type="submit" class="btn btn--primary btn--sm"><?= te('Save changes') ?></button>
            </form>
        </div>
    <?php endforeach; ?>
    </details>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<div class="card">
    <h3 style="margin-top:0;"><?= te('Add files') ?></h3>
    <p class="text-sm text-muted" style="margin-top:0;">
        <?= te('Choose as many files as you like -- hold Ctrl (or Cmd) to pick several, or select a whole folder\'s worth at once. Each one becomes its own item, named after the file.') ?>
    </p>
    <form method="POST" action="<?= BASE_URL ?>/downloads/manage" enctype="multipart/form-data">
        <?= csrfField() ?>
        <div class="form-group">
            <label class="form-label" for="dlFiles"><?= te('Files') ?> <span class="required" style="color:var(--danger);">*</span></label>
            <input type="file" id="dlFiles" name="files[]" class="form-control" multiple
                   accept=".pdf,.jpg,.jpeg,.png,.webp,.gif,.txt,.zip,.doc,.docx,.xls,.xlsx,.ppt,.pptx">
            <div class="form-hint text-xs">
                <?php $__cap = min(20 * 1024 * 1024, upload_size_limit()); ?>
                <?= te('PDF, Word, Excel, PowerPoint, pictures, text or zip. Up to {size} each.',
                       ['size' => format_bytes($__cap)]) ?>
            </div>
            <div id="dlChosen" class="text-xs text-muted" style="margin-top:.4rem;"></div>
        </div>
        <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap:.75rem;">
            <div class="form-group">
                <label class="form-label"><?= te('Folder') ?></label>
                <input type="text" name="category" class="form-control" list="downloadCategoryList"
                       placeholder="<?= te('e.g. Grade 10 Papers, or Grade 11/Science/1st Term') ?>">
                <div class="form-hint text-xs"><?= te('Every file chosen above goes into this folder.') ?></div>
            </div>
            <div class="form-group">
                <label class="form-label"><?= te('Title (only when adding one file)') ?></label>
                <input type="text" name="title" class="form-control" placeholder="<?= te('Leave blank to use each file\'s own name') ?>">
            </div>
            <div class="form-group">
                <label class="form-label"><?= te('Order (lower shows first)') ?></label>
                <input type="number" name="sort_order" class="form-control" value="0">
            </div>
        </div>
        <label style="display:flex; align-items:center; gap:.4rem; margin:.75rem 0;">
            <input type="checkbox" name="is_active" value="1" checked>
            <?= te('Active') ?>
        </label>
        <button type="submit" class="btn btn--primary"><?= te('Upload files') ?></button>
    </form>
</div>

<div class="card mt-3">
    <h3 style="margin-top:0;"><?= te('Or add a link') ?></h3>
    <p class="text-sm text-muted" style="margin-top:0;">
        <?= te('For a whole Drive folder, or a file too big to put up here.') ?>
    </p>
    <form method="POST" action="<?= BASE_URL ?>/downloads/manage">
        <?= csrfField() ?>
        <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap:.75rem;">
            <div class="form-group">
                <label class="form-label"><?= te('Title') ?> <span class="required" style="color:var(--danger);">*</span></label>
                <input type="text" name="title" class="form-control" placeholder="<?= te('e.g. Grade 10 term test papers') ?>" required>
            </div>
            <div class="form-group">
                <label class="form-label"><?= te('Folder') ?></label>
                <input type="text" name="category" class="form-control" list="downloadCategoryList" placeholder="<?= te('e.g. Grade 10 Papers, or Grade 11/Science/1st Term') ?>">
            </div>
            <div class="form-group">
                <label class="form-label"><?= te('Link') ?> <span class="required" style="color:var(--danger);">*</span></label>
                <input type="url" name="drive_url" maxlength="500" class="form-control" placeholder="https://drive.google.com/..." required>
            </div>
            <div class="form-group">
                <label class="form-label"><?= te('Order (lower shows first)') ?></label>
                <input type="number" name="sort_order" class="form-control" value="0">
            </div>
        </div>
        <label style="display:flex; align-items:center; gap:.4rem; margin:.75rem 0;">
            <input type="checkbox" name="is_active" value="1" checked>
            <?= te('Active') ?>
        </label>
        <button type="submit" class="btn btn--primary"><?= te('Add link') ?></button>
    </form>
</div>

<script>
/**
 * Say what was chosen, and refuse a file too big before it travels.
 *
 * Choosing thirty files and seeing only "30 files" tells the person
 * nothing; and a file over the limit would otherwise be found out
 * only after the whole upload had gone up and been thrown away.
 */
(function () {
    var input = document.getElementById('dlFiles');
    var out = document.getElementById('dlChosen');
    if (!input || !out) { return; }
    var cap = <?= (int) min(20 * 1024 * 1024, upload_size_limit()) ?>;

    input.addEventListener('change', function () {
        var files = Array.prototype.slice.call(input.files || []);
        if (!files.length) { out.textContent = ''; return; }

        var tooBig = files.filter(function (f) { return f.size > cap; });
        if (tooBig.length) {
            alert(<?= json_encode(t('These are too large to upload here: {names}. Put them on Drive and add a link instead.')) ?>
                  .replace('{names}', tooBig.map(function (f) { return f.name; }).join(', ')));
            input.value = '';
            out.textContent = '';
            return;
        }

        var total = files.reduce(function (n, f) { return n + f.size; }, 0);
        var names = files.slice(0, 6).map(function (f) { return f.name; }).join(', ');
        if (files.length > 6) { names += ', ...'; }
        out.textContent = files.length + ' \u00b7 ' + (total / 1048576).toFixed(1) + ' MB \u00b7 ' + names;
    });
}());
</script>

<script>
/**
 * Choose a folder instead of typing its path.
 *
 * The box that is sent is still the one that was typed into, "Grade 11/
 * Science"; it is filled in from the folder chosen and the new folder, if
 * any, to make inside it. Without this script the box is there to type in.
 */
(function () {
    var folders = <?= json_encode($folderPaths, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;
    var say = <?= json_encode([
        'none'  => t('No folder (Other files)'),
        'fresh' => t('New folder inside it (optional)'),
        'goes'  => t('Goes into: {path}'),
        'other' => t('Other files'),
    ], JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;
    var clean = function (path) {
        return path.split('/').map(function (p) { return p.trim(); }).filter(Boolean).join('/');
    };

    [].forEach.call(document.querySelectorAll('input[name="category"]'), function (box) {
        var pick = document.createElement('select');
        pick.className = 'form-control';
        pick.setAttribute('data-folder-pick', '');
        var fresh = document.createElement('input');
        fresh.type = 'text';
        fresh.className = 'form-control';
        fresh.maxLength = 80;
        fresh.style.marginTop = '.4rem';
        fresh.placeholder = say.fresh;
        fresh.setAttribute('aria-label', say.fresh);
        fresh.setAttribute('data-folder-new', '');
        var goes = document.createElement('div');
        goes.className = 'form-hint text-xs';

        var add = function (path) {
            var names = path.split('/');
            var o = new Option(path === '' ? say.none
                : new Array(names.length).join('\u2003') + '\uD83D\uDCC1 ' + names[names.length - 1], path);
            pick.add(o);
        };
        add('');
        folders.forEach(add);

        var send = function () {
            box.value = clean(pick.value + '/' + fresh.value);
            goes.textContent = say.goes.replace('{path}', box.value === '' ? say.other : box.value.split('/').join(' \u203A '));
        };
        // What is in the box decides what is chosen: an item being edited,
        // or a form that came back after an error.
        var show = function () {
            var path = clean(box.value);
            if (![].some.call(pick.options, function (o) { return o.value === path; })) { add(path); }
            pick.value = path;
            fresh.value = '';
            send();
        };
        pick.addEventListener('change', send);
        fresh.addEventListener('input', send);
        box.addEventListener('change', show);

        box.style.display = 'none';
        box.parentNode.insertBefore(pick, box);
        box.parentNode.insertBefore(fresh, box);
        box.parentNode.insertBefore(goes, box);
        show();
    });

    document.addEventListener('click', function (ev) {
        var edit = ev.target.closest('[data-edit-folder]');
        if (!edit) { return; }
        ev.preventDefault();
        var all = edit.closest('details');
        var form = all.querySelector('[data-folder-form]');
        form.hidden = !form.hidden;
        if (!form.hidden) { all.open = true; form.querySelector('[name="name"]').focus(); }
    });

    // "Add files here" on a folder: the upload form, with it chosen.
    document.addEventListener('click', function (ev) {
        var here = ev.target.closest('[data-add-here]');
        if (!here) { return; }
        ev.preventDefault();
        var form = document.getElementById('dlFiles').form;
        var box = form.elements.category;
        box.value = here.getAttribute('data-add-here');
        box.dispatchEvent(new Event('change'));
        form.scrollIntoView({ behavior: 'smooth', block: 'center' });
    });
}());
</script>
