<?php
declare(strict_types=1);

function db(): PDO {
    static $connection;
    if ($connection) return $connection;
    $dir = getenv('NCNU_DATA_DIR') ?: __DIR__ . '/../storage';
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    $path = getenv('NCNU_DB_FILE') ?: $dir . '/ncnu-compatible.sqlite';
    $connection = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $columns = $connection->query('PRAGMA table_info(users)')->fetchAll(PDO::FETCH_COLUMN, 1);
    if ($columns && !in_array('password_hash', $columns, true)) {
        throw new RuntimeException('Legacy database: migrate to a separate file before connecting.');
    }
    $connection->exec('PRAGMA busy_timeout=5000; PRAGMA journal_mode=WAL; PRAGMA foreign_keys=ON');
    $connection->exec(file_get_contents(__DIR__ . '/schema.sql'));
    $connection->exec(file_get_contents(__DIR__ . '/extensions.sql'));
    $connection->beginTransaction();
    try {
        if (!$connection->query("SELECT COUNT(*) FROM metadata WHERE key='rooms_version'")->fetchColumn()) {
            if (!$connection->query('SELECT COUNT(*) FROM classrooms')->fetchColumn() &&
                !$connection->query('SELECT COUNT(*) FROM rooms')->fetchColumn()) {
                $q = $connection->prepare('INSERT INTO rooms(id,data) VALUES (?,?)');
                foreach (json_decode(file_get_contents(__DIR__ . '/rooms.seed.json'), true, 512, JSON_THROW_ON_ERROR) as $room) {
                    $q->execute([(string)$room['id'], json_encode($room, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
                }
            }
            $connection->exec("INSERT INTO metadata VALUES ('rooms_version',1)");
        }
        $connection->commit();
    } catch (Throwable $e) { $connection->rollBack(); throw $e; }
    return $connection;
}

function auth_db_path(): string {
    $path = getenv('NCNU_AUTH_DB');
    if (!is_string($path) || trim($path) === '') {
        $local = __DIR__ . '/shared-auth.local.php';
        if (is_file($local)) {
            $config = require $local;
            $path = is_array($config) ? ($config['database'] ?? '') : '';
        }
    }
    if (!is_string($path) || trim($path) === '') {
        throw new RuntimeException('Set NCNU_AUTH_DB to the primary project database path.');
    }

    $resolved = realpath($path);
    if ($resolved === false || !is_file($resolved)) {
        throw new RuntimeException('The shared account database does not exist.');
    }
    return $resolved;
}

function auth_db(): PDO {
    static $connection;
    if ($connection) return $connection;

    $connection = new PDO('sqlite:' . auth_db_path(), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $connection->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $connection->exec('PRAGMA busy_timeout=5000; PRAGMA foreign_keys=ON');
    $columns = $connection->query('PRAGMA table_info(users)')->fetchAll(PDO::FETCH_COLUMN, 1);
    if (!in_array('password_hash', $columns, true) ||
        !in_array('email', $columns, true) ||
        !in_array('status', $columns, true)) {
        throw new RuntimeException('The shared database does not contain the primary users table.');
    }
    $connection->exec('CREATE TABLE IF NOT EXISTS user_details (user_id INTEGER PRIMARY KEY REFERENCES users(id), data TEXT NOT NULL)');
    return $connection;
}

function user_profile(array $row): array {
    $q = auth_db()->prepare('SELECT data FROM user_details WHERE user_id=?');
    $q->execute([$row['id']]);
    $extra = json_decode($q->fetchColumn() ?: '{}', true);
    return array_merge($extra, ['id'=>(int)$row['id'], 'account'=>$row['email'], 'email'=>$row['email'],
        'name'=>$row['name'], 'role'=>$row['role'], 'status'=>$row['status'], 'identity'=>identity($row['email'])]);
}

function room_records(): array {
    $records = [];
    foreach (db()->query('SELECT id,data FROM rooms ORDER BY rowid') as $row) {
        $records[$row['id']] = json_decode($row['data'], true, 512, JSON_THROW_ON_ERROR);
    }
    foreach (db()->query('SELECT * FROM classrooms ORDER BY id') as $row) {
        $code = $row['code'];
        $room = $records[$code] ?? ['floor'=>null, 'type'=>'待確認', 'description'=>'',
            'equipment'=>[], 'photos'=>[], 'panorama'=>'', 'positionVerified'=>false];
        $records[$code] = array_merge($room, ['id'=>$code, 'classroomId'=>(int)$row['id'],
            'name'=>$row['name'], 'capacity'=>(int)$row['capacity']]);
    }
    return array_values($records);
}

// Caller owns the transaction. Never replace numeric IDs referenced by courses.
function save_room_records(array $rooms): void {
    $db = db();
    $incoming = [];
    foreach ($rooms as $room) $incoming[(string)$room['id']] = $room;
    foreach ($db->query('SELECT id,code FROM classrooms')->fetchAll(PDO::FETCH_ASSOC) as $old) {
        $room = $incoming[$old['code']] ?? null;
        if (!$room || !is_int($room['capacity']) || $room['capacity'] <= 0) {
            $q = $db->prepare('SELECT COUNT(*) FROM courses WHERE classroom_id=?');
            $q->execute([$old['id']]);
            if ($q->fetchColumn()) throw new DomainException('此教室已有課程紀錄，不能刪除或清除容量。');
            $q = $db->prepare('DELETE FROM classrooms WHERE id=?'); $q->execute([$old['id']]);
        }
    }
    $db->exec('DELETE FROM rooms');
    $detail = $db->prepare('INSERT INTO rooms(id,data) VALUES (?,?)');
    $core = $db->prepare('INSERT INTO classrooms(code,name,capacity) VALUES (?,?,?) ON CONFLICT(code) DO UPDATE SET name=excluded.name,capacity=excluded.capacity WHERE name IS NOT excluded.name OR capacity IS NOT excluded.capacity');
    foreach ($rooms as $room) {
        unset($room['classroomId']);
        $detail->execute([(string)$room['id'], json_encode($room, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
        if (is_int($room['capacity']) && $room['capacity'] > 0) $core->execute([(string)$room['id'], $room['name'], $room['capacity']]);
    }
}
