-- v37: free grid layout on the dashboard (card positions per user and view)
ALTER TABLE users ADD COLUMN card_pos TEXT NULL;
