-- 4.22: each user can choose a font of their own (empty = follow the global font under Settings)
ALTER TABLE users ADD COLUMN font VARCHAR(30) NULL;
