# Backup and restore

A full backup has **two parts**. You need both.

1. **The database**: students, marks, fees, slips and audit log.
2. **Uploaded files** in `storage/uploads`: payment slips, homework, help attachments and materials. These are not in git.

## The easy way: one command, scheduled

`bin/backup.php` does both parts in one go -- the whole database as SQL, and
every uploaded file (`storage/uploads` and `public/uploads`) -- into
`storage/backups`, and throws away anything older than 14 days.

```
C:\xampp\php\php.exe C:\xampp\htdocs\student-management-lms\bin\backup.php
```

Schedule it once a day. On the office computer, Windows Task Scheduler:

```
schtasks /create /tn "LMS backup" /tr "C:\xampp\php\php.exe C:\xampp\htdocs\student-management-lms\bin\backup.php --quiet" /sc daily /st 01:15
```

On a web host, cron:

```
15 1 * * * php /path/to/site/bin/backup.php --quiet
```

`--keep=30` holds thirty days instead of fourteen. `--quiet` says nothing
unless something goes wrong, which is what you want from a scheduled job:
then the only mail you get is the mail that matters.

The database password goes into a temporary options file, never onto the
command line where the process list would show it.

**`storage/backups` is on the same disk as the site, so it is only half a
backup.** Copy that folder to an external drive or cloud storage as well --
the fire that takes the computer takes everything on its disk with it.

## Take a backup by hand (daily, and before every update)

```
set D=%date:~-4%%date:~4,2%%date:~7,2%
C:\xampp\mysql\bin\mysqldump.exe -u root --single-transaction --routines --triggers student_lms > D:\lms-backup\db_%D%.sql
robocopy C:\xampp\htdocs\student-management-lms\storage\uploads D:\lms-backup\uploads_%D% /E
```

- Keep copies **off the computer** as well (external drive or cloud storage). A backup on the same disk does not survive a disk failure.
- Keep at least 14 daily copies and one copy per month.
- The dump holds personal data about children and parents. Store it encrypted or in a private place.

## Check a backup (once a month)

Restore it into a **separate** test database and open a few pages. Never test against the live database.

```
C:\xampp\mysql\bin\mysql.exe -u root -e "CREATE DATABASE lms_restore_test CHARACTER SET utf8mb4"
C:\xampp\mysql\bin\mysql.exe -u root lms_restore_test < D:\lms-backup\db_YYYYMMDD.sql
```

## Restore after a failure

This is a manual step and overwrites live data, so the person doing it must be sure.

1. Put the site in maintenance mode (stop Apache) so nobody writes while you restore.
2. Take one more backup of the current state, even if it is broken.
3. Load the chosen dump into `student_lms`, then copy the matching `uploads_YYYYMMDD` folder back into `storage/uploads`.
4. Start Apache. Log in as an admin and check students, fees and one payment slip.

There is **no automatic restore button** in the LMS, on purpose.

## Restore drills done (25 Oct 2026, development PC)
- **Database:** `mysqldump` of the live development database loaded into a separate database (`student_lms_rc`). A separate copy of the app ran on it, and the role, payment-material and login tests (218 checks) passed on the restored copy.
- **Uploads:** `robocopy` backup of `storage/uploads` copied back to a separate folder; all 15 files restored byte-identical (SHA-256).
- Not yet done: a restore on the production server. Do one in the first week.
