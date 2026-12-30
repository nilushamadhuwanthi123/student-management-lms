-- The branch photo had one shape: wide. A classroom or a teacher photo
-- taken on a phone is portrait, and forcing it into a 16:9 frame crops
-- the top and bottom away -- which is what the client reported: "this
-- frame is too wide, not enough height to show the institute photo".
--
-- Shape is kept apart from size on purpose. banner_size says how big
-- the frame is; this says what shape it is. Mixing the two into one
-- list (the old "large" quietly meant 4:3) meant a branch could not be
-- both small and portrait.
ALTER TABLE institutes
    ADD COLUMN banner_ratio ENUM('16:9', '4:3', '3:4', '9:16') NOT NULL DEFAULT '16:9'
    AFTER banner_size;

-- Branches already set to "large" were using it to get a taller frame,
-- which is the thing this column is for. Keep what they look like now.
UPDATE institutes SET banner_ratio = '4:3' WHERE banner_size = 'large';
