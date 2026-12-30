-- Photo albums for the Events page.
--
-- A seminar announces something that has not happened yet: a date, a
-- venue, a registration link. An album is the opposite -- it is what is
-- left after the thing happened: a practical session, a workshop, a
-- prize giving, a counselling session, a field trip.
--
-- They are separate tables on purpose. Stretching seminars to cover
-- both would mean every seminar carrying album columns it never uses,
-- and every album pretending to have a venue and a start time. The
-- Events page shows both: what is coming, then what has been.
CREATE TABLE IF NOT EXISTS event_albums (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title           VARCHAR(160) NOT NULL,
    description     TEXT NULL,
    event_type      ENUM('practical', 'workshop', 'prize_giving', 'counselling',
                         'field_trip', 'seminar', 'other') NOT NULL DEFAULT 'other',
    event_date      DATE NULL,
    -- unsigned, because institutes.id is int(10) unsigned and a
    -- foreign key between a signed and an unsigned column is
    -- rejected outright (errno 150).
    institute_id    INT UNSIGNED NULL,
    -- Which photo represents the album in a list. Null means the first
    -- photo is used, so an album is never a blank card.
    cover_photo_id  INT UNSIGNED NULL,
    is_published    TINYINT(1) NOT NULL DEFAULT 0,
    sort_order      INT NOT NULL DEFAULT 0,
    created_by      INT UNSIGNED NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_event_albums_institute
        FOREIGN KEY (institute_id) REFERENCES institutes (id) ON DELETE SET NULL,
    INDEX idx_event_albums_public (is_published, event_date),
    INDEX idx_event_albums_branch (institute_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per photo. Deleting the album takes its photos with it; the
-- files themselves are removed by the service, which is the only place
-- that knows where they were written.
CREATE TABLE IF NOT EXISTS event_album_photos (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    album_id    INT UNSIGNED NOT NULL,
    image_path  VARCHAR(255) NOT NULL,
    caption     VARCHAR(255) NULL,
    sort_order  INT NOT NULL DEFAULT 0,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_event_album_photos_album
        FOREIGN KEY (album_id) REFERENCES event_albums (id) ON DELETE CASCADE,
    INDEX idx_event_album_photos_album (album_id, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
