<?php
declare(strict_types=1);

require_once __DIR__ . '/data.php';

function spaces_upgrade_classrooms_schema(): void
{
    $db = db();
    $columns = query('PRAGMA table_info(classrooms)')->fetchAll();
    $columnNames = array_column($columns, 'name');
    $capacity = null;
    foreach ($columns as $column) {
        if ($column['name'] === 'capacity') {
            $capacity = $column;
            break;
        }
    }

    if (in_array('booking_enabled', $columnNames, true) &&
        in_array('space_data', $columnNames, true) &&
        $capacity !== null && (int) $capacity['notnull'] === 0) {
        return;
    }

    $db->exec('PRAGMA foreign_keys = OFF');
    try {
        $db->beginTransaction();
        $db->exec(
            "CREATE TABLE classrooms_unified (
                id INTEGER PRIMARY KEY,
                code TEXT NOT NULL UNIQUE,
                name TEXT NOT NULL,
                capacity INTEGER CHECK (capacity IS NULL OR capacity > 0),
                booking_enabled INTEGER NOT NULL DEFAULT 1 CHECK (booking_enabled IN (0, 1)),
                space_data TEXT NOT NULL DEFAULT '{}'
            )"
        );
        $db->exec(
            "INSERT INTO classrooms_unified (id, code, name, capacity, booking_enabled, space_data)
             SELECT id, code, name, capacity, 1, '{}'
             FROM classrooms ORDER BY id"
        );
        $db->exec('DROP TABLE classrooms');
        $db->exec('ALTER TABLE classrooms_unified RENAME TO classrooms');
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $db->exec('PRAGMA foreign_keys = ON');
        throw $error;
    }
    $db->exec('PRAGMA foreign_keys = ON');
    $violations = $db->query('PRAGMA foreign_key_check')->fetchAll();
    if ($violations) {
        throw new RuntimeException('教室資料表升級後發現外鍵不一致，已停止初始化。');
    }
}

function spaces_migrate_legacy_records(): void
{
    $db = db();
    $tableExists = query(
        "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'space_records'"
    )->fetchColumn();
    if (!$tableExists) {
        return;
    }

    $seed = json_decode(
        file_get_contents(__DIR__ . '/rooms.seed.json'),
        true,
        512,
        JSON_THROW_ON_ERROR
    );
    $canonicalIds = [];
    foreach ($seed as $source) {
        foreach ($source['legacyIds'] ?? [] as $legacyId) {
            $canonicalIds[(string) $legacyId] = (string) $source['id'];
        }
    }

    $db->beginTransaction();
    try {
        foreach (query('SELECT id, classroom_id, data FROM space_records ORDER BY rowid')->fetchAll() as $row) {
            $data = json_decode($row['data'], true, 512, JSON_THROW_ON_ERROR);
            $id = (string) $row['id'];
            $classroom = $row['classroom_id'] !== null
                ? query('SELECT * FROM classrooms WHERE id = ?', [(int) $row['classroom_id']])->fetch()
                : null;
            $code = $classroom
                ? (string) $classroom['code']
                : ($canonicalIds[$id] ?? spaces_resolve_id($id));
            $data['id'] = $code;
            $target = $classroom ?: query('SELECT * FROM classrooms WHERE code = ?', [$code])->fetch();

            if ($target) {
                $storedData = json_decode($target['space_data'], true, 512, JSON_THROW_ON_ERROR);
                $merged = spaces_merge_persisted_data($data, $storedData, $code);
                $name = spaces_is_import_placeholder('name', $target['name'], $code)
                    ? (string) ($merged['name'] ?? $target['name'])
                    : (string) $target['name'];
                $capacity = $target['capacity'];
                if ($capacity === null && isset($merged['capacity'])) {
                    $candidate = spaces_capacity($merged['capacity']);
                    $capacity = $candidate;
                }
                $merged['name'] = $name;
                $merged['capacity'] = $capacity ?? '尚未提供';
                $merged['bookingEnabled'] = (bool) $target['booking_enabled'];
                query(
                    'UPDATE classrooms SET name = ?, capacity = ?, space_data = ? WHERE id = ?',
                    [
                        $name,
                        $capacity,
                        json_encode($merged, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                        (int) $target['id'],
                    ]
                );
                continue;
            }

            $name = (string) ($data['name'] ?? $code);
            $capacity = spaces_capacity($data['capacity'] ?? null);
            $data['name'] = $name;
            $data['capacity'] = $capacity ?? '尚未提供';
            $data['bookingEnabled'] = false;
            query(
                'INSERT INTO classrooms(code, name, capacity, booking_enabled, space_data)
                 VALUES (?, ?, ?, 0, ?)',
                [
                    $code,
                    $name,
                    $capacity,
                    json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                ]
            );
        }
        $db->exec('DROP TABLE space_records');
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}

function spaces_initialize(): void
{
    db()->exec(file_get_contents(__DIR__ . '/../../database/spaces.sql'));
    spaces_migrate_legacy_records();
    spaces_seed_initial_data();
}
