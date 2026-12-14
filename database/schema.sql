CREATE TABLE IF NOT EXISTS users (
    id INTEGER PRIMARY KEY,
    name TEXT NOT NULL,
    email TEXT NOT NULL UNIQUE COLLATE NOCASE,
    password_hash TEXT NOT NULL,
    role TEXT NOT NULL CHECK (role IN ('teacher', 'admin', 'borrower')),
    status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'approved', 'rejected'))
);

CREATE TABLE IF NOT EXISTS classrooms (
    id INTEGER PRIMARY KEY,
    code TEXT NOT NULL UNIQUE,
    name TEXT NOT NULL,
    capacity INTEGER CHECK (capacity IS NULL OR capacity > 0),
    booking_enabled INTEGER NOT NULL DEFAULT 1 CHECK (booking_enabled IN (0, 1)),
    space_data TEXT NOT NULL DEFAULT '{}'
);

CREATE TABLE IF NOT EXISTS courses (
    id INTEGER PRIMARY KEY,
    user_id INTEGER NOT NULL REFERENCES users(id),
    classroom_id INTEGER NOT NULL REFERENCES classrooms(id),
    title TEXT NOT NULL,
    booking_date TEXT NOT NULL,
    start_time TEXT NOT NULL,
    end_time TEXT NOT NULL CHECK (end_time > start_time),
    series_override INTEGER NOT NULL DEFAULT 0
);

CREATE INDEX IF NOT EXISTS courses_classroom_time ON courses(classroom_id, booking_date, start_time);
CREATE INDEX IF NOT EXISTS courses_teacher_time ON courses(user_id, booking_date, start_time);
CREATE INDEX IF NOT EXISTS courses_teacher_title ON courses(user_id, title, booking_date);

CREATE TABLE IF NOT EXISTS items (
    id INTEGER PRIMARY KEY,
    name TEXT NOT NULL UNIQUE,
    total_quantity INTEGER NOT NULL DEFAULT 1 CHECK (total_quantity >= 0)
);

CREATE TABLE IF NOT EXISTS reservations (
    id INTEGER PRIMARY KEY,
    user_id INTEGER NOT NULL REFERENCES users(id),
    classroom_id INTEGER NOT NULL REFERENCES classrooms(id),
    booking_date TEXT NOT NULL,
    start_time TEXT NOT NULL,
    end_time TEXT NOT NULL CHECK (end_time > start_time),
    status TEXT NOT NULL DEFAULT 'Pending' CHECK (status IN ('Pending', 'Approved', 'Rejected')),
    reviewed_by INTEGER REFERENCES users(id),
    reviewed_at TEXT,
    created_at TEXT NOT NULL DEFAULT (datetime('now', '+8 hours'))
);

CREATE TABLE IF NOT EXISTS reservation_items (
    id INTEGER PRIMARY KEY,
    reservation_id INTEGER NOT NULL REFERENCES reservations(id) ON DELETE CASCADE,
    item_id INTEGER NOT NULL REFERENCES items(id),
    quantity INTEGER NOT NULL DEFAULT 1 CHECK (quantity >= 1),
    UNIQUE (reservation_id, item_id)
);

CREATE TABLE IF NOT EXISTS reservation_comments (
    id INTEGER PRIMARY KEY,
    reservation_id INTEGER NOT NULL REFERENCES reservations(id) ON DELETE CASCADE,
    admin_id INTEGER NOT NULL REFERENCES users(id),
    comment TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now', '+8 hours'))
);

CREATE TABLE IF NOT EXISTS borrowing_records (
    id INTEGER PRIMARY KEY,
    reservation_item_id INTEGER NOT NULL UNIQUE REFERENCES reservation_items(id) ON DELETE CASCADE,
    checked_out_by INTEGER REFERENCES users(id),
    checked_out_at TEXT,
    returned_by INTEGER REFERENCES users(id),
    returned_at TEXT
);

CREATE TABLE IF NOT EXISTS classroom_item_limits (
    id INTEGER PRIMARY KEY,
    classroom_id INTEGER NOT NULL REFERENCES classrooms(id) ON DELETE CASCADE,
    item_id INTEGER NOT NULL REFERENCES items(id) ON DELETE CASCADE,
    max_borrow_quantity INTEGER NOT NULL CHECK (max_borrow_quantity >= 0),
    UNIQUE (classroom_id, item_id)
);

CREATE INDEX IF NOT EXISTS reservations_classroom_time ON reservations(classroom_id, booking_date, start_time);
CREATE INDEX IF NOT EXISTS reservations_user_date ON reservations(user_id, booking_date);
CREATE INDEX IF NOT EXISTS reservations_status_date ON reservations(status, booking_date);
CREATE INDEX IF NOT EXISTS reservation_items_item ON reservation_items(item_id, reservation_id);
CREATE INDEX IF NOT EXISTS classroom_item_limits_item ON classroom_item_limits(item_id, classroom_id);
