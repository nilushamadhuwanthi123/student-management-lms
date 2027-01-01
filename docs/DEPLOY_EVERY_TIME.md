# Putting a new version on the live server

Do these in order, every time. It takes about five minutes.

1. **Back up the database.** In the site's folder: `php bin/backup.php` (or export it in phpMyAdmin).
2. **Keep the uploads.** They are the client's photos, videos, payment slips and homework. They are **not in git**, so nothing can bring them back if they are deleted. Copy these two folders somewhere outside the site's folder first:
   - `public/uploads`
   - `storage/uploads`
3. **Get the new code inside the folder that is already there:** `git pull origin main`.
   Do not delete the site's folder, do not put a new folder in its place, and do not run `git clean`. If your hosting always makes a new folder, copy the two folders above and `.env` into it.
4. **Update the database:** `php bin/migrate.php`. Without a command line: log in as super admin, **Settings > System check > Update the database**.
5. **Look at Settings > System check.** All four lights should say OK. Then open the home page, Events and Downloads.

From this version on the site also keeps its own second copy of every upload in a folder beside it, named `<site folder>-files`, and brings the files back by itself if the folder is replaced. Leave that folder alone. It is a safety net, not a reason to skip step 2: it is on the same disk.

To keep the copy somewhere else, set `FILES_COPY_DIR` in `.env` to a folder the web server can write to.
