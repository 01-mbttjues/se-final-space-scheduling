CREATE TABLE IF NOT EXISTS space_aliases (
    alias TEXT PRIMARY KEY,
    classroom_id INTEGER NOT NULL REFERENCES classrooms(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS space_floorplans (
    floor INTEGER PRIMARY KEY CHECK (floor BETWEEN 1 AND 5),
    data TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS space_metadata (
    key TEXT PRIMARY KEY,
    value INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS space_seed_tombstones (
    id TEXT PRIMARY KEY,
    deleted_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS space_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    category TEXT NOT NULL,
    data TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS space_aliases_classroom
    ON space_aliases(classroom_id);

INSERT INTO space_metadata(key, value)
VALUES ('rooms_version', 1)
ON CONFLICT(key) DO NOTHING;

CREATE TRIGGER IF NOT EXISTS spaces_classrooms_insert
AFTER INSERT ON classrooms
BEGIN
    UPDATE space_metadata SET value = value + 1 WHERE key = 'rooms_version';
END;

CREATE TRIGGER IF NOT EXISTS spaces_classrooms_update
AFTER UPDATE ON classrooms
BEGIN
    UPDATE space_metadata SET value = value + 1 WHERE key = 'rooms_version';
END;

CREATE TRIGGER IF NOT EXISTS spaces_classrooms_delete
AFTER DELETE ON classrooms
BEGIN
    UPDATE space_metadata SET value = value + 1 WHERE key = 'rooms_version';
END;
