-- Downloads were links only: a title and a Google Drive address, one
-- at a time. The client asked for two things -- to upload the files
-- themselves, many at once, and for deeper folders than a 100
-- character category could hold.
--
-- An item is now either a link or a file kept on this server. Both
-- columns are nullable and exactly one is filled; the service
-- enforces that, since MariaDB 10.4 has no CHECK worth relying on.
--
-- To undo:
--   ALTER TABLE site_downloads
--     DROP COLUMN file_path, DROP COLUMN original_name,
--     DROP COLUMN file_size, DROP COLUMN mime,
--     MODIFY drive_url VARCHAR(500) NOT NULL,
--     MODIFY category VARCHAR(100) NULL;

ALTER TABLE site_downloads
    MODIFY drive_url VARCHAR(500) NULL,
    MODIFY category  VARCHAR(255) NULL;

ALTER TABLE site_downloads
    ADD COLUMN IF NOT EXISTS file_path     VARCHAR(500) NULL AFTER drive_url,
    ADD COLUMN IF NOT EXISTS original_name VARCHAR(255) NULL AFTER file_path,
    ADD COLUMN IF NOT EXISTS file_size     INT UNSIGNED NULL AFTER original_name,
    ADD COLUMN IF NOT EXISTS mime          VARCHAR(100) NULL AFTER file_size;

-- Every row that exists today is a link, and stays one.
UPDATE site_downloads SET drive_url = NULLIF(drive_url, '') WHERE file_path IS NULL;
