-- 4.18: the audit trail gets its own columns in app_log: what happened (act), what kind of object (obj), its name (target), from which address (ip) and on which page (page)
ALTER TABLE app_log ADD COLUMN act VARCHAR(12) NULL;
ALTER TABLE app_log ADD COLUMN obj VARCHAR(40) NULL;
ALTER TABLE app_log ADD COLUMN target VARCHAR(150) NULL;
ALTER TABLE app_log ADD COLUMN ip VARCHAR(45) NULL;
ALTER TABLE app_log ADD COLUMN page VARCHAR(40) NULL;
ALTER TABLE app_log ADD INDEX idx_app_log_act (act);
ALTER TABLE app_log ADD INDEX idx_app_log_usr (usr);
