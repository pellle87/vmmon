-- Graph cards per view: 'both', 'normal' or 'compact'
ALTER TABLE dash_graphs ADD COLUMN v VARCHAR(8) NOT NULL DEFAULT 'both';
