<?php

declare(strict_types=1);

/**
 * The Edit Student form: does what it shows actually save?
 *
 * The client's report was "the values do not update". They were right.
 * The form carried the guardian's name and phone, the branch, the classes
 * and the scholarship on each class -- and update() read none of them. It
 * answered "Student updated successfully" and threw them away. The
 * guardian boxes were blank on the way in as well, because the guardian
 * lives in `parents` and the form was reading the student row.
 *
 * So this test fills the form in the way the office does, posts it, and
 * reads every field back out of the database. It also presses Deactivate,
 * which from the office's seat did nothing at all: the request went into
 * an approval queue nobody was told about and nothing on the page said so.
 *
 * It works on a student it creates for itself, and deletes afterwards.
 *
 * Development databases only.
 *
 * Usage:  php tests/student_edit_saves.php
 */

$root = dirname(__DIR__);
require $root . '/bin/_bootstrap.php';
require_once $root . '/config/session.php';
require_once __DIR__ . '/lib/cms_forms.php';

$base = 'http://127.0.0.1/student-management-lms';
$ua   = 'LMS-student-edit/1.0';

$db = Database::connect();

$n = 0;
$fail = 0;
function say(string $step, bool $ok, string $detail = ''): void
{
    global $n, $fail;
    $n++;
    if (!$ok) {
        $fail++;
    }
    printf("  %-62s %s%s\n", $n . '. ' . $step, $ok ? 'OK' : 'FAILED', $detail !== '' ? '   ' . $detail : '');
}
function skip(string $step, string $why): void
{
    printf("  %-62s %s\n", '--. ' . $step, 'skipped (' . $why . ')');
}

[$sid, $who] = cmsSignIn($db, 'sedit');

function press(string $base, string $sid, string $ua, string $tokenPage, string $action, array $fields = []): array
{
    $page = cmsReq($base . $tokenPage, $sid, $ua);
    preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $page['body'], $m);
    if (($m[1] ?? '') === '') {
        return ['status' => 0, 'body' => '', 'error' => 'no csrf token on ' . $tokenPage];
    }

    return cmsReq($base . $action, $sid, $ua, array_merge(['_csrf_token' => $m[1]], $fields));
}

function sessionAs(array $acc, string $role): string
{
    $sid  = 'sedit' . bin2hex(random_bytes(8));
    $data = [
        'user_id' => (int) $acc['id'], 'user_name' => (string) $acc['full_name'], 'user_role' => $role,
        'user_status' => 'active', 'user_institute_id' => null, 'user_display_id' => null,
        'user_type' => 'user', 'credential_version' => (int) ($acc['cv'] ?? 1),
        'last_activity' => time(), 'lang' => 'en',
    ];
    $encoded = '';
    foreach ($data as $k => $v) {
        $encoded .= $k . '|' . serialize($v);
    }
    $dir = session_save_path() ?: sys_get_temp_dir();
    file_put_contents(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sid, $encoded);

    return $sid;
}

$studentId = 0;
$parentId  = 0;

try {
    /* ---- a student of our own, with a guardian and two classes ------ */
    $classes = $db->query(
        "SELECT id, class_name, institute_id FROM classes WHERE status = 'active' ORDER BY id LIMIT 2"
    )->fetchAll(PDO::FETCH_ASSOC);
    if (count($classes) < 2) {
        echo "Needs two active classes.\n";
        exit(2);
    }
    [$classA, $classB] = $classes;

    $display = 'ZZ' . substr((string) time(), -8);
    $db->prepare(
        "INSERT INTO students (student_id_display, full_name, email, phone1, phone2, date_of_birth, address, notes,
                               password_hash, status, created_at, updated_at)
         VALUES (:d, 'ZZ Edit Test Student', 'zz-edit@example.invalid', '0770000001', '0770000002',
                 '2010-01-01', 'ZZ old address', 'ZZ old note', :h, 'active', NOW(), NOW())"
    )->execute([':d' => $display, ':h' => password_hash('ZZ-' . bin2hex(random_bytes(4)), PASSWORD_DEFAULT)]);
    $studentId = (int) $db->lastInsertId();

    $db->prepare(
        "INSERT INTO parents (student_id, parent_name, phone1, email, password_hash, must_change_password, status, created_at, updated_at)
         VALUES (:s, 'ZZ Old Guardian', '0771111111', 'zz-old-guardian@example.invalid', :h, 1, 'active', NOW(), NOW())"
    )->execute([':s' => $studentId, ':h' => password_hash('ZZ-' . bin2hex(random_bytes(4)), PASSWORD_DEFAULT)]);
    $parentId = (int) $db->lastInsertId();

    $db->prepare(
        "INSERT INTO enrollments (student_id, class_id, scholarship_type, enrollment_status, enrolled_at, updated_at)
         VALUES (:s, :c, 'full_payment', 'active', NOW(), NOW())"
    )->execute([':s' => $studentId, ':c' => (int) $classA['id']]);

    echo "\nOpening the form: does it show what is already there?\n";

    $form = cmsReq($base . '/students/' . $studentId . '/edit', $sid, $ua);
    say('the edit page opens', $form['status'] === 200, (string) $form['status']);
    say('the guardian\'s name is in the box, not an empty field',
        str_contains($form['body'], 'ZZ Old Guardian'));
    say('and the guardian\'s phone number with it',
        str_contains($form['body'], '0771111111'));
    say('the class the student is in comes up ticked',
        preg_match('/name="class_ids\[\]" value="' . (int) $classA['id'] . '"[^>]*checked/', $form['body']) === 1);
    say('the form says which classes it is offering',
        str_contains($form['body'], 'name="shown_class_ids"'));

    echo "\nFilling it in the way the office does\n";

    $shown = (int) $classA['id'] . ',' . (int) $classB['id'];
    $post = [
        'full_name'      => 'ZZ Edit Test Student Renamed',
        'date_of_birth'  => '2011-02-03',
        'phone1'         => '0770000009',
        'email'          => 'zz-edit-new@example.invalid',
        'address'        => 'ZZ new address',
        'whatsapp'       => '0770000008',
        'phone2'         => '',
        'notes'          => '',
        'guardian_name'  => 'ZZ New Guardian',
        'guardian_phone' => '0772222222',
        'guardian_email' => 'zz-new-guardian@example.invalid',
        'institute_id'   => (int) ($classB['institute_id'] ?? 0),
        'shown_class_ids' => $shown,
        'class_ids'      => [(int) $classB['id']],
        'scholarship_type' => [(int) $classB['id'] => 'half_payment'],
    ];
    $saved = press($base, $sid, $ua, '/students/' . $studentId . '/edit', '/students/' . $studentId, $post);
    say('the form posts and is accepted', in_array((int) $saved['status'], [200, 302], true), (string) $saved['status']);

    $row = $db->prepare("SELECT * FROM students WHERE id = :i");
    $row->execute([':i' => $studentId]);
    $row = $row->fetch(PDO::FETCH_ASSOC);

    say('the name is saved', ($row['full_name'] ?? '') === 'ZZ Edit Test Student Renamed', (string) ($row['full_name'] ?? ''));
    say('the date of birth is saved', str_starts_with((string) ($row['date_of_birth'] ?? ''), '2011-02-03'), (string) ($row['date_of_birth'] ?? ''));
    say('the phone number is saved', ($row['phone1'] ?? '') === '0770000009', (string) ($row['phone1'] ?? ''));
    say('the email is saved', ($row['email'] ?? '') === 'zz-edit-new@example.invalid', (string) ($row['email'] ?? ''));
    say('the address is saved', ($row['address'] ?? '') === 'ZZ new address', (string) ($row['address'] ?? ''));
    say('the WhatsApp number is saved', ($row['whatsapp'] ?? '') === '0770000008', (string) ($row['whatsapp'] ?? ''));

    // The one that could be changed but never cleared.
    say('a box emptied on purpose is emptied in the record',
        ($row['phone2'] ?? null) === null || trim((string) $row['phone2']) === '',
        var_export($row['phone2'] ?? null, true));
    say('and so is the note', ($row['notes'] ?? null) === null || trim((string) $row['notes']) === '',
        var_export($row['notes'] ?? null, true));

    echo "\nThe guardian, who lives in another table\n";

    $par = $db->prepare("SELECT * FROM parents WHERE id = :i");
    $par->execute([':i' => $parentId]);
    $par = $par->fetch(PDO::FETCH_ASSOC);
    say('the guardian\'s name is saved', ($par['parent_name'] ?? '') === 'ZZ New Guardian', (string) ($par['parent_name'] ?? ''));
    say('the guardian\'s phone number is saved', ($par['phone1'] ?? '') === '0772222222', (string) ($par['phone1'] ?? ''));
    say('the guardian\'s email is saved', ($par['email'] ?? '') === 'zz-new-guardian@example.invalid', (string) ($par['email'] ?? ''));
    say('no second guardian login was made by mistake',
        (int) $db->query("SELECT COUNT(*) FROM parents WHERE student_id = $studentId")->fetchColumn() === 1);

    echo "\nThe classes, and the scholarship on each\n";

    $enr = [];
    $stmt = $db->prepare("SELECT class_id, scholarship_type, enrollment_status FROM enrollments WHERE student_id = :s");
    $stmt->execute([':s' => $studentId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $e) {
        $enr[(int) $e['class_id']] = $e;
    }

    say('the newly ticked class is now an enrolment',
        ($enr[(int) $classB['id']]['enrollment_status'] ?? '') === 'active');
    say('with the scholarship that was chosen for it',
        ($enr[(int) $classB['id']]['scholarship_type'] ?? '') === 'half_payment',
        (string) ($enr[(int) $classB['id']]['scholarship_type'] ?? ''));
    say('the class that was unticked is ended, not deleted',
        isset($enr[(int) $classA['id']]) && $enr[(int) $classA['id']]['enrollment_status'] === 'inactive',
        (string) ($enr[(int) $classA['id']]['enrollment_status'] ?? 'row gone'));

    // Opened again, the class the child left must not be ticked: it was, and
    // the next save of anything at all put them back into it.
    $again = cmsReq($base . '/students/' . $studentId . '/edit', $sid, $ua);
    say('the class they left is offered, and not ticked',
        preg_match('/name="class_ids\[\]" value="' . (int) $classA['id'] . '"\s*>/', $again['body']) === 1);
    say('the class they are in still is',
        preg_match('/name="class_ids\[\]" value="' . (int) $classB['id'] . '"[^>]*checked/', $again['body']) === 1);

    // A class the page never offered must survive a save.
    $third = $db->query(
        "SELECT id FROM classes WHERE status = 'active' AND id NOT IN (" . (int) $classA['id'] . ',' . (int) $classB['id'] . ") ORDER BY id LIMIT 1"
    )->fetchColumn();
    if ($third === false) {
        skip('a class the form never showed is left alone', 'only two active classes');
    } else {
        $db->prepare(
            "INSERT INTO enrollments (student_id, class_id, scholarship_type, enrollment_status, enrolled_at, updated_at)
             VALUES (:s, :c, 'full_payment', 'active', NOW(), NOW())"
        )->execute([':s' => $studentId, ':c' => (int) $third]);

        press($base, $sid, $ua, '/students/' . $studentId . '/edit', '/students/' . $studentId, array_merge($post, [
            'shown_class_ids' => $shown,
            'class_ids'       => [(int) $classB['id']],
        ]));
        $still = $db->prepare("SELECT enrollment_status FROM enrollments WHERE student_id = :s AND class_id = :c");
        $still->execute([':s' => $studentId, ':c' => (int) $third]);
        say('a class the form never showed is left alone', (string) $still->fetchColumn() === 'active');
    }

    echo "\nRegistration: what the form asks for is what gets stored\n";

    $newName = 'ZZ Registered ' . bin2hex(random_bytes(3));
    $reg = press($base, $sid, $ua, '/students/create', '/students/create', [
        'full_name'      => $newName,
        'date_of_birth'  => '2012-05-06',
        'phone1'         => '0773333333',
        'whatsapp'       => '0774444444',
        'email'          => 'zz-reg@example.invalid',
        'address'        => 'ZZ reg address',
        'class_ids'      => [(int) $classA['id']],
        'scholarship_type' => [(int) $classA['id'] => 'free_card'],
    ]);
    $made = $db->prepare("SELECT id, whatsapp, phone1 FROM students WHERE full_name = :n");
    $made->execute([':n' => $newName]);
    $made = $made->fetch(PDO::FETCH_ASSOC);
    say('a student registered through the form is saved', $made !== false, (string) $reg['status']);
    say('and the WhatsApp number the form asked for is stored with them',
        ($made['whatsapp'] ?? '') === '0774444444', (string) ($made['whatsapp'] ?? 'nothing'));
    if ($made !== false) {
        $rid = (int) $made['id'];
        $db->exec("DELETE FROM enrollments WHERE student_id = $rid");
        $db->exec("DELETE FROM parents WHERE student_id = $rid");
        $db->exec("DELETE FROM audit_log WHERE entity_type = 'student' AND entity_id = $rid");
        $db->exec("DELETE FROM students WHERE id = $rid");
        say('and the test took that student away again',
            (int) $db->query("SELECT COUNT(*) FROM students WHERE id = $rid")->fetchColumn() === 0);
    }

    echo "\nDeactivate: the button the client said did nothing\n";

    // As somebody whose deactivation needs agreement from above.
    $admin = $db->query(
        "SELECT id, full_name, COALESCE(credential_version,1) cv FROM users
          WHERE role = 'admin' AND status = 'active' ORDER BY id LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);

    if ($admin === false) {
        skip('a request that needs approval is visible to everyone', 'no active admin');
    } else {
        $adminSid = sessionAs($admin, 'admin');
        $before = (int) $db->query("SELECT COUNT(*) FROM notifications")->fetchColumn();

        press($base, $adminSid, $ua, '/students/' . $studentId, '/students/' . $studentId . '/deactivate', [
            'reason' => 'ZZ test: the family moved',
        ]);

        $wf = $db->prepare(
            "SELECT id, status, current_approver_id, current_approver_role FROM workflows
              WHERE entity_type = 'student' AND entity_id = :s ORDER BY id DESC LIMIT 1"
        );
        $wf->execute([':s' => $studentId]);
        $wf = $wf->fetch(PDO::FETCH_ASSOC);
        say('the request is recorded', $wf !== false && ($wf['status'] ?? '') === 'pending');

        $status = (string) $db->query("SELECT status FROM students WHERE id = $studentId")->fetchColumn();
        say('and the student stays active until somebody approves it', $status === 'active', $status);

        $after = (int) $db->query("SELECT COUNT(*) FROM notifications")->fetchColumn();
        say('the approver is told, instead of the request sitting unseen', $after > $before, $before . ' -> ' . $after);

        if ($wf !== false) {
            $told = (int) $db->query(
                "SELECT COUNT(*) FROM notifications
                  WHERE recipient_id = " . (int) $wf['current_approver_id'] . " AND recipient_type = 'user'
                    AND related_entity_id = " . (int) $wf['id']
            )->fetchColumn();
            say('and it is the person whose turn it is who was told', $told > 0, (string) $told);
        }

        $page = cmsReq($base . '/students/' . $studentId, $adminSid, $ua);
        say('the student\'s page says the deactivation is waiting',
            stripos($page['body'], 'waiting for approval') !== false);

        // Pressing it twice must not stack requests up.
        press($base, $adminSid, $ua, '/students/' . $studentId, '/students/' . $studentId . '/deactivate', [
            'reason' => 'ZZ test: pressed again',
        ]);
        say('pressing it again does not raise a second request',
            (int) $db->query("SELECT COUNT(*) FROM workflows WHERE entity_type = 'student' AND entity_id = $studentId AND status = 'pending'")->fetchColumn() === 1);

        cmsSignOut($adminSid);
        $db->exec("DELETE FROM notifications WHERE related_entity_type = 'workflow' AND related_entity_id = " . (int) ($wf['id'] ?? 0));
        $db->exec("DELETE FROM workflow_steps WHERE workflow_id = " . (int) ($wf['id'] ?? 0));
        $db->exec("DELETE FROM workflows WHERE entity_type = 'student' AND entity_id = $studentId");
    }

    // And the person who needs nobody's agreement.
    press($base, $sid, $ua, '/students/' . $studentId, '/students/' . $studentId . '/deactivate', [
        'reason' => 'ZZ test: straight through',
    ]);
    $status = (string) $db->query("SELECT status FROM students WHERE id = $studentId")->fetchColumn();
    say('a super admin deactivates straight away', $status !== 'active', $status);

    press($base, $sid, $ua, '/students/' . $studentId, '/students/' . $studentId . '/reactivate');
    say('and can put the student back',
        (string) $db->query("SELECT status FROM students WHERE id = $studentId")->fetchColumn() === 'active');
} finally {
    echo "\nCleaning up\n";
    if ($studentId > 0) {
        $db->exec(
            "DELETE FROM notifications
              WHERE related_entity_type = 'workflow'
                AND related_entity_id IN (SELECT id FROM workflows WHERE entity_type = 'student' AND entity_id = $studentId)"
        );
        $db->exec("DELETE FROM workflow_steps WHERE workflow_id IN (SELECT id FROM workflows WHERE entity_type = 'student' AND entity_id = $studentId)");
        $db->exec("DELETE FROM workflows WHERE entity_type = 'student' AND entity_id = $studentId");
        $db->exec("DELETE FROM audit_log WHERE entity_type = 'student' AND entity_id = $studentId");
        $db->exec("DELETE FROM enrollments WHERE student_id = $studentId");
        $db->exec("DELETE FROM parents WHERE student_id = $studentId");
        $db->exec("DELETE FROM students WHERE id = $studentId");
    }
    say('the test student, guardian and enrolments are gone',
        (int) $db->query("SELECT COUNT(*) FROM students WHERE full_name LIKE 'ZZ Edit Test%' OR full_name LIKE 'ZZ Registered%'")->fetchColumn() === 0
        && (int) $db->query("SELECT COUNT(*) FROM parents WHERE parent_name LIKE 'ZZ %Guardian'")->fetchColumn() === 0);

    cmsSignOut($sid);
    printf("\n%d checks, %d failed.\n", $n, $fail);
}

exit($fail > 0 ? 1 : 0);
