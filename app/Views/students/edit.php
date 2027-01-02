<?php
/**
 * Students - Edit Form
 *
 * Variables: $student, $institutes, $classes, $enrollments, $errors, $old
 */

$student     = $student ?? [];
$institutes  = $institutes ?? [];
$classes     = $classes ?? [];
$enrollments = $enrollments ?? [];
$errors      = $errors ?? [];
$old         = $old ?? [];
// The guardian lives in `parents`; $student has no guardian_* columns, so
// without this the boxes below came up empty every time.
$guardian    = $guardian ?? [];

// Merge old input over student data for repopulation
$val = function (string $key) use ($old, $student, $guardian): string {
    $fromGuardian = [
        'guardian_name'  => $guardian['parent_name'] ?? null,
        'guardian_phone' => $guardian['phone1'] ?? null,
        'guardian_email' => $guardian['email'] ?? null,
    ];

    return htmlspecialchars(
        $old[$key] ?? $fromGuardian[$key] ?? $student[$key] ?? '',
        ENT_QUOTES,
        'UTF-8'
    );
};

// Only the classes the child is in now. One they have left keeps its row, and
// ticking it here put them back into it on the next save of anything.
$enrolledClassIds   = array_column(
    array_filter($enrollments, static fn (array $e): bool => ($e['enrollment_status'] ?? 'active') === 'active'),
    'class_id'
);
$scholarshipByClass = [];
foreach ($enrollments as $enr) {
    $scholarshipByClass[$enr['class_id']] = $enr['scholarship_type'] ?? 'full_payment';
}
?>

<?php include __DIR__ . '/../components/breadcrumb.php'; ?>

<div class="page-header">
    <h1 class="page-header__title"><?= te('Edit Student') ?></h1>
</div>

<?php if (!empty($errors)): ?>
    <div class="flash flash--error mb-2">
        <span>&#10007;</span>
        <span><?= te('Please fix the following errors:') ?></span>
    </div>
<?php endif; ?>

<form method="POST" action="<?= BASE_URL ?>/students/<?= (int) $student['id'] ?>" data-validate class="card" style="max-width:800px;">
    <?php if (function_exists('csrfField')): ?><?= csrfField() ?><?php endif; ?>
    <input type="hidden" name="_method" value="PUT">

    <!-- Personal Information -->
    <h3 style="margin-bottom:1rem;"><?= te('Personal Information') ?></h3>

    <div class="form-row form-row--2">
        <div class="form-group">
            <label class="form-label" for="full_name"><?= te('Full Name') ?> <span class="required">*</span></label>
            <input type="text" id="full_name" name="full_name" maxlength="255" class="form-control <?= isset($errors['full_name']) ? 'is-invalid' : '' ?>" value="<?= $val('full_name') ?>" required>
            <?php if (isset($errors['full_name'])): ?>
                <div class="form-feedback form-feedback--invalid"><?= te((string) $errors['full_name']) ?></div>
            <?php endif; ?>
        </div>
        <div class="form-group">
            <label class="form-label" for="date_of_birth"><?= te('Date of Birth') ?></label>
            <input type="date" id="date_of_birth" name="date_of_birth" class="form-control <?= isset($errors['date_of_birth']) ? 'is-invalid' : '' ?>" value="<?= $val('date_of_birth') ?>">
            <?php if (isset($errors['date_of_birth'])): ?>
                <div class="form-feedback form-feedback--invalid"><?= te((string) $errors['date_of_birth']) ?></div>
            <?php endif; ?>
        </div>
    </div>

    <div class="form-row form-row--3">
        <div class="form-group">
            <label class="form-label" for="phone1"><?= te('Phone') ?></label>
            <input type="tel" id="phone1" name="phone1" maxlength="20" class="form-control <?= isset($errors['phone1']) ? 'is-invalid' : '' ?>" value="<?= $val('phone1') ?>" placeholder="+94 XX XXX XXXX">
            <?php if (isset($errors['phone1'])): ?>
                <div class="form-feedback form-feedback--invalid"><?= te((string) $errors['phone1']) ?></div>
            <?php endif; ?>
        </div>
        <div class="form-group">
            <label class="form-label" for="whatsapp"><?= te('WhatsApp') ?></label>
            <input type="tel" id="whatsapp" name="whatsapp" maxlength="20" class="form-control <?= isset($errors['whatsapp']) ? 'is-invalid' : '' ?>" value="<?= $val('whatsapp') ?>" placeholder="+94 XX XXX XXXX">
            <?php if (isset($errors['whatsapp'])): ?>
                <div class="form-feedback form-feedback--invalid"><?= te((string) $errors['whatsapp']) ?></div>
            <?php endif; ?>
        </div>
        <div class="form-group">
            <label class="form-label" for="email"><?= te('Email') ?></label>
            <input type="email" id="email" name="email" class="form-control <?= isset($errors['email']) ? 'is-invalid' : '' ?>" value="<?= $val('email') ?>">
            <?php if (isset($errors['email'])): ?>
                <div class="form-feedback form-feedback--invalid"><?= te((string) $errors['email']) ?></div>
            <?php endif; ?>
        </div>
    </div>

    <div class="form-group">
        <label class="form-label" for="address"><?= te('Address') ?></label>
        <textarea id="address" name="address" class="form-control <?= isset($errors['address']) ? 'is-invalid' : '' ?>" rows="2"><?= htmlspecialchars($old['address'] ?? $student['address'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea>
        <?php if (isset($errors['address'])): ?>
            <div class="form-feedback form-feedback--invalid"><?= te((string) $errors['address']) ?></div>
        <?php endif; ?>
    </div>

    <!-- Guardian Information -->
    <h3 style="margin-top:1.5rem;margin-bottom:1rem;"><?= te('Guardian Information') ?></h3>

    <div class="form-row form-row--2">
        <div class="form-group">
            <label class="form-label" for="guardian_name"><?= te('Guardian Name') ?></label>
            <input type="text" id="guardian_name" name="guardian_name" maxlength="255" class="form-control" value="<?= $val('guardian_name') ?>">
        </div>
        <div class="form-group">
            <label class="form-label" for="guardian_phone"><?= te('Guardian Phone') ?></label>
            <input type="tel" id="guardian_phone" name="guardian_phone" maxlength="50" class="form-control" value="<?= $val('guardian_phone') ?>" placeholder="+94 XX XXX XXXX">
        </div>
    </div>

    <div class="form-group">
        <label class="form-label" for="guardian_email"><?= te('Guardian Email') ?></label>
        <input type="email" id="guardian_email" name="guardian_email" maxlength="255" class="form-control" value="<?= $val('guardian_email') ?>">
    </div>

    <!-- Enrollment Details -->
    <h3 style="margin-top:1.5rem;margin-bottom:1rem;"><?= te('Enrollment Details') ?></h3>

    <div class="form-group">
        <label class="form-label" for="institute_id"><?= te('Institute') ?></label>
        <?php $instVal = $old['institute_id'] ?? $student['institute_id'] ?? ''; ?>
        <select id="institute_id" name="institute_id" class="form-control <?= isset($errors['institute_id']) ? 'is-invalid' : '' ?>">
            <option value=""><?= te('Select Institute') ?></option>
            <?php foreach ($institutes as $inst): ?>
                <option value="<?= (int) $inst['id'] ?>" <?= $instVal == $inst['id'] ? 'selected' : '' ?>>
                    <?= htmlspecialchars($inst['name'], ENT_QUOTES, 'UTF-8') ?>
                </option>
            <?php endforeach; ?>
        </select>
        <div class="form-hint text-xs"><?= te('This only filters the class list below. A student belongs to a branch through the classes they are in.') ?></div>
        <?php if (isset($errors['institute_id'])): ?>
            <div class="form-feedback form-feedback--invalid"><?= te((string) $errors['institute_id']) ?></div>
        <?php endif; ?>
    </div>

    <div class="form-group" id="classSelectionGroup">
        <label class="form-label"><?= te('Classes & Scholarship Type') ?></label>
        <?php /* Which classes this page actually offered. Unticking one of
                 these ends that enrolment; a class the page never showed
                 (another branch's) is left alone. */ ?>
        <input type="hidden" name="shown_class_ids" id="shownClassIds"
               value="<?= htmlspecialchars(implode(',', array_map('intval', array_column($classes, 'id'))), ENT_QUOTES, 'UTF-8') ?>">
        <div id="classCheckboxes" style="display:flex;flex-direction:column;gap:0.75rem;">
            <?php if (!empty($classes)): ?>
                <?php foreach ($classes as $cls): ?>
                    <?php
                    $isChecked   = in_array($cls['id'], (array) ($old['class_ids'] ?? $enrolledClassIds));
                    $schSelected = $old['scholarship_type'][$cls['id']] ?? $scholarshipByClass[$cls['id']] ?? 'full_payment';
                    ?>
                    <div class="card" style="padding:0.75rem 1rem;">
                        <div class="d-flex items-center justify-between flex-wrap gap-1">
                            <label class="form-check" style="margin-bottom:0;">
                                <input type="checkbox" name="class_ids[]" value="<?= (int) $cls['id'] ?>" <?= $isChecked ? 'checked' : '' ?>>
                                <?= htmlspecialchars($cls['class_name'], ENT_QUOTES, 'UTF-8') ?>
                                <?php if (!empty($cls['fee'])): ?>
                                    <span class="text-muted text-sm">(LKR <?= number_format((float) $cls['fee'], 2) ?>)</span>
                                <?php endif; ?>
                            </label>
                            <select name="scholarship_type[<?= (int) $cls['id'] ?>]" class="form-control" style="width:auto;min-width:160px;">
                                <option value="full_payment" <?= $schSelected === 'full_payment' ? 'selected' : '' ?>><?= te('Full Payment') ?></option>
                                <option value="half_payment" <?= $schSelected === 'half_payment' ? 'selected' : '' ?>><?= te('Half Payment (50%)') ?></option>
                                <option value="free_card" <?= $schSelected === 'free_card' ? 'selected' : '' ?>><?= te('Free Card (100%)') ?></option>
                            </select>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php else: ?>
                <p class="text-muted text-sm"><?= te('Select an institute to see available classes.') ?></p>
            <?php endif; ?>
        </div>
    </div>

    <!-- Submit -->
    <div class="d-flex gap-1" style="margin-top:1.5rem;">
        <button type="submit" class="btn btn--primary"><?= te('Update Student') ?></button>
        <a href="<?= BASE_URL ?>/students/<?= (int) $student['id'] ?>" class="btn btn--ghost"><?= te('Cancel') ?></a>
    </div>
</form>

<script>
var TL = <?= json_encode([
    'selectInstitute' => te('Select an institute to see available classes.'),
    'noClasses'       => te('No classes available for this institute.'),
    'fullPayment'     => te('Full Payment'),
    'halfPayment'     => te('Half Payment (50%)'),
    'freeCard'        => te('Free Card (100%)'),
    'failedLoad'      => te('Failed to load classes. Please try again.'),
], JSON_UNESCAPED_UNICODE) ?>;
// Names go onto the page as text: a class or a student is called whatever
// somebody typed, and a "<" in it must stay a "<".
function escHtml(v) {
    return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) {
        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
}
</script>
<script>
document.getElementById('institute_id').addEventListener('change', function () {
    var instituteId = this.value;
    var container = document.getElementById('classCheckboxes');
    if (!instituteId) {
        container.innerHTML = '<p class="text-muted text-sm">' + TL.selectInstitute + '</p>';
        return;
    }
    container.innerHTML = '<div class="spinner-overlay"><div class="spinner spinner--sm"></div></div>';

    fetch('<?= BASE_URL ?>/api/classes-by-institute/' + instituteId, {
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(function (res) { return res.json(); })
    .then(function (classes) {
        if (!classes.length) {
            container.innerHTML = '<p class="text-muted text-sm">' + TL.noClasses + '</p>';
            return;
        }
        var enrolled = <?= json_encode($enrolledClassIds) ?>;
        var scholarships = <?= json_encode($scholarshipByClass) ?>;
        var html = '';
        classes.forEach(function (cls) {
            var isChecked = enrolled.map(Number).indexOf(Number(cls.id)) !== -1 ? ' checked' : '';
            var sch = scholarships[cls.id] || 'full_payment';
            var fee = cls.monthly_fee ? ' (LKR ' + parseFloat(cls.monthly_fee).toLocaleString('en-LK', {minimumFractionDigits: 2}) + ')' : '';
            html += '<div class="card" style="padding:0.75rem 1rem;">'
                + '<div class="d-flex items-center justify-between flex-wrap gap-1">'
                + '<label class="form-check" style="margin-bottom:0;">'
                + '<input type="checkbox" name="class_ids[]" value="' + cls.id + '"' + isChecked + '> '
                + escHtml(cls.class_name) + '<span class="text-muted text-sm">' + fee + '</span>'
                + '</label>'
                + '<select name="scholarship_type[' + cls.id + ']" class="form-control" style="width:auto;min-width:160px;">'
                + '<option value="full_payment"' + (sch === 'full_payment' ? ' selected' : '') + '>' + TL.fullPayment + '</option>'
                + '<option value="half_payment"' + (sch === 'half_payment' ? ' selected' : '') + '>' + TL.halfPayment + '</option>'
                + '<option value="free_card"' + (sch === 'free_card' ? ' selected' : '') + '>' + TL.freeCard + '</option>'
                + '</select>'
                + '</div></div>';
        });
        container.innerHTML = html;
        var shown = document.getElementById('shownClassIds');
        if (shown) {
            shown.value = classes.map(function (c) { return c.id; }).join(',');
        }
    })
    .catch(function () {
        container.innerHTML = '<p class="text-muted text-sm">' + TL.failedLoad + '</p>';
    });
});
</script>
