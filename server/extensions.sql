-- Additional website data; the three shared tables are never altered.
CREATE TABLE IF NOT EXISTS user_details (user_id INTEGER PRIMARY KEY REFERENCES users(id), data TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS rooms (id TEXT PRIMARY KEY, data TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS metadata (key TEXT PRIMARY KEY, value INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS floorplans (floor INTEGER PRIMARY KEY CHECK(floor BETWEEN 1 AND 5), data TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS logs (id INTEGER PRIMARY KEY AUTOINCREMENT, category TEXT NOT NULL, data TEXT NOT NULL);

-- Invalidate open editors even when another application updates the shared table.
CREATE TRIGGER IF NOT EXISTS classrooms_version_insert AFTER INSERT ON classrooms
BEGIN UPDATE metadata SET value=value+1 WHERE key='rooms_version'; END;
CREATE TRIGGER IF NOT EXISTS classrooms_version_update AFTER UPDATE ON classrooms
BEGIN UPDATE metadata SET value=value+1 WHERE key='rooms_version'; END;
CREATE TRIGGER IF NOT EXISTS classrooms_version_delete AFTER DELETE ON classrooms
BEGIN
    DELETE FROM rooms WHERE id=OLD.code;
    UPDATE metadata SET value=value+1 WHERE key='rooms_version';
END;
CREATE TRIGGER IF NOT EXISTS classrooms_code_update AFTER UPDATE OF code ON classrooms
WHEN OLD.code <> NEW.code
BEGIN
    UPDATE rooms SET id=NEW.code, data=json_set(data,'$.id',NEW.code) WHERE id=OLD.code;
END;
