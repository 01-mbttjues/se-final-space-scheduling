<?php
if (PHP_SAPI !== 'cli') {
    exit;
}
require __DIR__ . '/../app/bootstrap.php';

$local = __DIR__ . '/../config/local.php';
$config = require is_file($local) ? $local : __DIR__ . '/../config/example.php';
$directory = dirname($config['database']);
if (!is_dir($directory)) {
    mkdir($directory, 0777, true);
}

db()->beginTransaction();
db()->exec(file_get_contents(__DIR__ . '/schema.sql'));
$courseColumns = array_column(query('PRAGMA table_info(courses)')->fetchAll(), 'name');
if (!in_array('series_key', $courseColumns, true)) {
    db()->exec('ALTER TABLE courses ADD COLUMN series_key TEXT');
}
if (!in_array('series_override', $courseColumns, true)) {
    db()->exec('ALTER TABLE courses ADD COLUMN series_override INTEGER NOT NULL DEFAULT 0');
}
db()->exec('CREATE INDEX IF NOT EXISTS courses_series ON courses(series_key, booking_date)');
$moduleRooms = [
    ['管115', '管115教室', 40],
    ['管112', '管112教室', 40],
    ['管213', '管213教室', 40],
    ['管215', '管215教室', 40],
    ['管226', '管226教室', 40],
    ['管228', '管228教室', 40],
    ['管241', '管241教室', 40],
    ['管268', '管268教室', 40],
];
foreach ($moduleRooms as $room) {
    query('INSERT INTO classrooms (code, name, capacity) VALUES (?, ?, ?) ON CONFLICT(code) DO NOTHING', $room);
}
$moduleItems = [
    ['房間鑰匙', 10],
    ['轉接頭', 5],
    ['HDMI線', 5],
    ['延長線', 5],
    ['冷氣遙控器', 5],
];
foreach ($moduleItems as $item) {
    query('INSERT INTO items (name, total_quantity) VALUES (?, ?) ON CONFLICT(name) DO NOTHING', $item);
}
if (in_array('--demo', $argv, true)) {
    $accounts = [
        ['測試管理員', 'admin@example.test', 'admin'],
        ['測試老師', 'teacher@example.test', 'teacher'],
        ['第二位老師', 'teacher2@example.test', 'teacher'],
        ['測試借用者', 'borrower@example.test', 'borrower'],
    ];
    $hash = password_hash('DemoSpace2026!', PASSWORD_DEFAULT);
    foreach ($accounts as [$name, $email, $role]) {
        query("INSERT INTO users (name, email, role, password_hash, status)
            VALUES (?, ?, ?, ?, 'approved') ON CONFLICT(email) DO NOTHING", [$name, $email, $role, $hash]);
    }
}
db()->commit();
echo "Database initialized.\n";
