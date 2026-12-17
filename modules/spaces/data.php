<?php
declare(strict_types=1);

function spaces_db(): PDO
{
    return db();
}

function spaces_find_classroom(string $code): ?array
{
    $row = query(
        'SELECT id, code, name, capacity, booking_enabled, space_data FROM classrooms WHERE code = ?',
        [$code]
    )->fetch();
    return $row ?: null;
}

function spaces_valid_booking_type(string $type): bool
{
    return preg_match('/教室|會議室|演講廳|研討室|自習室/u', $type) === 1
        && preg_match('/辦公室|走廊|樓梯|電梯|廁所|茶水間|儲藏室/u', $type) !== 1;
}

function spaces_capacity(mixed $value): ?int
{
    if ($value === null || $value === '' || $value === '尚未提供') {
        return null;
    }
    if (is_int($value) && $value > 0) {
        return $value;
    }
    if (is_string($value) && preg_match('/^[1-9][0-9]*$/', $value)) {
        $capacity = filter_var($value, FILTER_VALIDATE_INT);
        if ($capacity === false) {
            throw new InvalidArgumentException('容納人數超出可接受範圍。');
        }
        return $capacity;
    }
    throw new InvalidArgumentException('容納人數必須為正整數；未知時請留空。');
}

function spaces_sync_aliases(): void
{
    $insert = db()->prepare(
        'INSERT INTO space_aliases(alias, classroom_id) VALUES (?, ?)
         ON CONFLICT(alias) DO UPDATE SET classroom_id = excluded.classroom_id'
    );
    foreach (query('SELECT id, code FROM classrooms ORDER BY id')->fetchAll() as $classroom) {
        if (preg_match('/^管([0-9]+)$/u', $classroom['code'], $matches)) {
            $insert->execute([$matches[1], (int) $classroom['id']]);
        }
    }
}

function spaces_resolve_id(string $id): string
{
    $id = trim($id);
    if ($id === '') {
        return '';
    }

    $alias = query(
        'SELECT c.code FROM space_aliases a
         JOIN classrooms c ON c.id = a.classroom_id WHERE a.alias = ?',
        [$id]
    )->fetchColumn();
    if (is_string($alias)) {
        return $alias;
    }

    $code = query('SELECT code FROM classrooms WHERE code = ?', [$id])->fetchColumn();
    if (is_string($code)) {
        return $code;
    }

    if (preg_match('/^[0-9]+$/', $id)) {
        $prefixed = '管' . $id;
        $code = query('SELECT code FROM classrooms WHERE code = ?', [$prefixed])->fetchColumn();
        if (is_string($code)) {
            return $code;
        }
    }

    return $id;
}

function spaces_default_record(string $id): array
{
    return [
        'id' => $id,
        'name' => $id,
        'floor' => null,
        'type' => '待確認',
        'capacity' => '尚未提供',
        'description' => '',
        'equipment' => [],
        'photos' => [],
        'panorama' => '',
        'hotspotId' => null,
        'positionVerified' => false,
        'position' => null,
        'bookingEnabled' => false,
    ];
}

function spaces_record_for_classroom(array $classroom, ?array $stored = null): array
{
    $record = array_merge(spaces_default_record((string) $classroom['code']), $stored ?? []);
    $record['id'] = (string) $classroom['code'];
    $record['name'] = (string) $classroom['name'];
    $record['capacity'] = $classroom['capacity'] === null
        ? '尚未提供'
        : (int) $classroom['capacity'];
    $record['classroomId'] = (int) $classroom['id'];
    $record['bookingEnabled'] = (bool) $classroom['booking_enabled'];
    return $record;
}

function spaces_state(): array
{
    spaces_sync_aliases();
    $records = [];
    foreach (query('SELECT * FROM classrooms ORDER BY id')->fetchAll() as $classroom) {
        $stored = json_decode($classroom['space_data'], true, 512, JSON_THROW_ON_ERROR);
        $records[] = spaces_record_for_classroom($classroom, $stored);
    }

    $aliases = [];
    foreach (query(
        'SELECT a.alias, c.code FROM space_aliases a
         JOIN classrooms c ON c.id = a.classroom_id ORDER BY a.alias'
    )->fetchAll() as $row) {
        $aliases[(string) $row['alias']] = (string) $row['code'];
    }
    foreach (query('SELECT code, id FROM classrooms ORDER BY id')->fetchAll() as $row) {
        if (preg_match('/^管([0-9]+)$/u', (string) $row['code'], $matches) &&
            !isset($aliases[$matches[1]])) {
            $aliases[$matches[1]] = (string) $row['code'];
        }
    }
    $version = (int) query(
        "SELECT value FROM space_metadata WHERE key = 'rooms_version'"
    )->fetchColumn();
    $logs = [];
    if ((current_user()['role'] ?? '') === 'admin') {
        $logs = array_map(
            static fn(array $row): array => json_decode($row['data'], true, 512, JSON_THROW_ON_ERROR),
            query('SELECT data FROM space_logs ORDER BY id DESC LIMIT 500')->fetchAll()
        );
    }

    return ['rooms' => $records, 'aliases' => $aliases, 'logs' => $logs, 'version' => $version];
}

function spaces_is_import_placeholder(string $field, mixed $value, string $id): bool
{
    return match ($field) {
        'name' => !is_string($value) || $value === '' ||
            $value === $id ||
            $value === $id . ' 空間' || preg_match('/^[0-9]+(?:-[0-9]+)? 空間$/u', $value) === 1,
        'type' => !is_string($value) || $value === '' || $value === '待確認',
        'capacity' => $value === null || $value === '' || $value === '尚未提供',
        'description' => !is_string($value) || $value === '' ||
            $value === '空間編號依管理學院樓層平面圖建立，詳細用途及設備資料待補充。',
        'equipment' => !is_array($value) || $value === [],
        default => $value === null || $value === '',
    };
}

function spaces_merge_import_data(array $existing, array $source): array
{
    $id = (string) $source['id'];
    $merged = array_merge(spaces_default_record($id), $existing);
    foreach ([
        'name', 'type', 'capacity', 'description', 'equipment', 'building',
        'managementUnit', 'locationText', 'usage', 'sourceUrl', 'reportedCapacity',
    ] as $field) {
        if (array_key_exists($field, $source) &&
            spaces_is_import_placeholder($field, $merged[$field] ?? null, $id)) {
            $merged[$field] = $source[$field];
        }
    }
    if (($merged['floor'] ?? null) === null && $source['floor'] !== null) {
        $merged['floor'] = $source['floor'];
    }
    $merged['id'] = $id;
    return $merged;
}

function spaces_merge_persisted_data(array $preferred, array $fallback, string $id): array
{
    $merged = array_merge(spaces_default_record($id), $preferred);
    foreach ($fallback as $field => $value) {
        if ($field === 'id') {
            continue;
        }
        if (!array_key_exists($field, $merged) ||
            spaces_is_import_placeholder((string) $field, $merged[$field], $id)) {
            $merged[$field] = $value;
        }
    }
    $merged['id'] = $id;
    return $merged;
}

function spaces_classroom_references(int $classroomId): array
{
    $references = [];
    $tables = query(
        "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'"
    )->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $table) {
        if ($table === 'space_aliases') {
            continue;
        }
        $quotedTable = '"' . str_replace('"', '""', (string) $table) . '"';
        $columns = query('PRAGMA table_info(' . $quotedTable . ')')->fetchAll();
        foreach ($columns as $column) {
            if ($column['name'] !== 'classroom_id') {
                continue;
            }
            $quotedColumn = '"' . str_replace('"', '""', (string) $column['name']) . '"';
            $count = (int) query(
                'SELECT COUNT(*) FROM ' . $quotedTable . ' WHERE ' . $quotedColumn . ' = ?',
                [$classroomId]
            )->fetchColumn();
            if ($count > 0) {
                $references[] = ['table' => (string) $table, 'count' => $count];
            }
        }
    }
    return $references;
}

function spaces_reassign_classroom_references(int $fromId, int $toId): void
{
    if ($fromId === $toId) {
        return;
    }

    foreach (query(
        "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'"
    )->fetchAll(PDO::FETCH_COLUMN) as $table) {
        if (in_array($table, ['classrooms', 'space_aliases'], true)) {
            continue;
        }
        $columns = query('PRAGMA table_info("' . str_replace('"', '""', (string) $table) . '")')->fetchAll();
        if (!in_array('classroom_id', array_column($columns, 'name'), true)) {
            continue;
        }
        if ($table === 'classroom_item_limits') {
            $limits = query(
                'SELECT item_id, max_borrow_quantity FROM classroom_item_limits WHERE classroom_id = ?',
                [$fromId]
            )->fetchAll();
            foreach ($limits as $limit) {
                $existing = query(
                    'SELECT max_borrow_quantity FROM classroom_item_limits
                     WHERE classroom_id = ? AND item_id = ?',
                    [$toId, (int) $limit['item_id']]
                )->fetchColumn();
                if ($existing === false) {
                    query(
                        'UPDATE classroom_item_limits SET classroom_id = ?
                         WHERE classroom_id = ? AND item_id = ?',
                        [$toId, $fromId, (int) $limit['item_id']]
                    );
                } else {
                    query(
                        'UPDATE classroom_item_limits SET max_borrow_quantity = ?
                         WHERE classroom_id = ? AND item_id = ?',
                        [max((int) $existing, (int) $limit['max_borrow_quantity']), $toId, (int) $limit['item_id']]
                    );
                    query(
                        'DELETE FROM classroom_item_limits WHERE classroom_id = ? AND item_id = ?',
                        [$fromId, (int) $limit['item_id']]
                    );
                }
            }
            continue;
        }
        $quotedTable = '"' . str_replace('"', '""', (string) $table) . '"';
        query(
            'UPDATE ' . $quotedTable . ' SET classroom_id = ? WHERE classroom_id = ?',
            [$toId, $fromId]
        );
    }
}

function spaces_rekey_layout_record(string $from, string $to): void
{
    if ($from === $to) {
        return;
    }
    $old = spaces_find_classroom($from);
    $target = spaces_find_classroom($to);
    $oldTombstone = query('SELECT deleted_at FROM space_seed_tombstones WHERE id = ?', [$from])->fetchColumn();

    if ($old && $target) {
        $winner = (bool) $old['booking_enabled'] && !(bool) $target['booking_enabled']
            ? $old
            : $target;
        $loser = (int) $winner['id'] === (int) $old['id'] ? $target : $old;
        spaces_reassign_classroom_references((int) $loser['id'], (int) $winner['id']);
        query(
            'UPDATE space_aliases SET classroom_id = ? WHERE classroom_id = ?',
            [(int) $winner['id'], (int) $loser['id']]
        );
        $winnerData = json_decode($winner['space_data'], true, 512, JSON_THROW_ON_ERROR);
        $loserData = json_decode($loser['space_data'], true, 512, JSON_THROW_ON_ERROR);
        $merged = spaces_merge_persisted_data($winnerData, $loserData, $to);
        $winnerCapacity = $winner['capacity'] !== null
            ? (int) $winner['capacity']
            : ($loser['capacity'] !== null ? (int) $loser['capacity'] : null);
        $winnerName = spaces_is_import_placeholder('name', $winner['name'], $to)
            ? (string) $loser['name']
            : (string) $winner['name'];
        $bookingEnabled = (int) $winner['booking_enabled'] === 1 ||
            (int) $loser['booking_enabled'] === 1;
        query(
            'DELETE FROM classrooms WHERE id = ?',
            [(int) $loser['id']]
        );
        query(
            'UPDATE classrooms SET code = ?, name = ?, capacity = ?, booking_enabled = ?, space_data = ?
             WHERE id = ?',
            [
                $to,
                $winnerName,
                $winnerCapacity,
                $bookingEnabled ? 1 : 0,
                json_encode($merged, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                (int) $winner['id'],
            ]
        );
        $winner = spaces_find_classroom($to);
        $loserCode = (string) $loser['code'];
        if ($loserCode !== $to) {
            query(
                'INSERT INTO space_aliases(alias, classroom_id) VALUES (?, ?)
                 ON CONFLICT(alias) DO UPDATE SET classroom_id = excluded.classroom_id',
                [$loserCode, (int) $winner['id']]
            );
        }
    } elseif ($old) {
        $data = json_decode($old['space_data'], true, 512, JSON_THROW_ON_ERROR);
        $data['id'] = $to;
        $oldName = spaces_is_import_placeholder('name', $old['name'], $to)
            ? $to
            : (string) $old['name'];
        query(
            'UPDATE classrooms SET code = ?, name = ?, space_data = ? WHERE id = ?',
            [$to, $oldName, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), (int) $old['id']]
        );
    }

    if ($oldTombstone !== false) {
        query(
            'INSERT INTO space_seed_tombstones(id, deleted_at) VALUES (?, ?)
             ON CONFLICT(id) DO NOTHING',
            [$to, $oldTombstone]
        );
        query('DELETE FROM space_seed_tombstones WHERE id = ?', [$from]);
    }
}

function spaces_import_record(array $source): int
{
    $id = spaces_resolve_id((string) $source['id']);
    $source['id'] = $id;
    if (query('SELECT 1 FROM space_seed_tombstones WHERE id = ?', [$id])->fetchColumn()) {
        return 0;
    }
    $existing = spaces_find_classroom($id);
    $data = $existing
        ? json_decode($existing['space_data'], true, 512, JSON_THROW_ON_ERROR)
        : spaces_default_record($id);
    $data = spaces_merge_import_data($data, $source);
    // Apply demo media once so later edits and removals survive restarts.
    if (!empty($source['photos']) || !empty($source['panorama'])) {
        $firstImport = query(
            'INSERT OR IGNORE INTO space_metadata(key, value) VALUES (?, 1)',
            ['media_seed:' . $id]
        )->rowCount();
        if ($firstImport && empty($data['photos']) && empty($data['panorama'])) {
            $data['photos'] = $source['photos'] ?? [];
            $data['panorama'] = $source['panorama'] ?? '';
        }
    }
    $capacity = $existing && $existing['capacity'] !== null
        ? (int) $existing['capacity']
        : spaces_capacity($data['capacity'] ?? null);
    $name = $existing && !spaces_is_import_placeholder('name', $existing['name'], $id)
        ? (string) $existing['name']
        : (string) ($data['name'] ?? $id);
    $bookingEnabled = $existing
        ? (bool) $existing['booking_enabled']
        : (bool) ($source['bookingEnabled'] ?? false);
    if ($bookingEnabled && ($capacity === null || !spaces_valid_booking_type((string) ($data['type'] ?? '')))) {
        throw new RuntimeException('可預約教室必須有正整數容量與合格空間類型：' . $id);
    }
    $data['id'] = $id;
    $data['name'] = $name;
    $data['capacity'] = $capacity ?? '尚未提供';
    $data['bookingEnabled'] = $bookingEnabled;
    query(
        'INSERT INTO classrooms(code, name, capacity, booking_enabled, space_data)
         VALUES (?, ?, ?, ?, ?)
         ON CONFLICT(code) DO UPDATE SET
            space_data = excluded.space_data,
            name = excluded.name,
            capacity = excluded.capacity,
            booking_enabled = excluded.booking_enabled',
        [
            $id,
            $name,
            $capacity,
            $bookingEnabled ? 1 : 0,
            json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]
    );
    if (preg_match('/^管([0-9]+)$/u', $id, $matches)) {
        query(
            'INSERT INTO space_aliases(alias, classroom_id) VALUES (?, ?)
             ON CONFLICT(alias) DO UPDATE SET classroom_id = excluded.classroom_id',
            [$matches[1], (int) ($existing['id'] ?? db()->lastInsertId())]
        );
    }
    return $existing ? 0 : 1;
}

function spaces_seed_initial_data(): int
{
    $seedPath = __DIR__ . '/rooms.seed.json';
    $seed = json_decode(file_get_contents($seedPath), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($seed) || !array_is_list($seed)) {
        throw new RuntimeException('空間初始資料格式錯誤。');
    }
    $added = 0;
    $db = db();

    spaces_sync_aliases();
    $db->beginTransaction();
    try {
        $seen = [];
        foreach ($seed as $source) {
            if (!is_array($source) || !isset($source['id']) || !is_string($source['id'])) {
                throw new RuntimeException('空間初始資料包含無效紀錄。');
            }
            $id = trim($source['id']);
            if (!preg_match('/^[\p{Han}A-Za-z0-9-]{1,30}$/u', $id) || isset($seen[$id])) {
                throw new RuntimeException('空間初始資料包含無效或重複代號：' . $id);
            }
            $seen[$id] = true;
            $legacyIds = $source['legacyIds'] ?? [];
            if (!is_array($legacyIds) || !array_is_list($legacyIds)) {
                throw new RuntimeException('空間初始資料的舊代號格式錯誤：' . $id);
            }
            foreach ($legacyIds as $legacyId) {
                if (!is_string($legacyId) ||
                    !preg_match('/^[\p{Han}A-Za-z0-9-]{1,30}$/u', $legacyId)) {
                    throw new RuntimeException('空間初始資料包含無效舊代號：' . $id);
                }
                spaces_rekey_layout_record($legacyId, $id);
            }
            $id = spaces_resolve_id($id);
            if ($source['id'] !== $id) {
                spaces_rekey_layout_record($source['id'], $id);
            }
            if (query('SELECT 1 FROM space_seed_tombstones WHERE id = ?', [$id])->fetchColumn()) {
                continue;
            }
            $source['id'] = $id;
            unset($source['legacyIds']);
            $added += spaces_import_record($source);
        }

        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }

    spaces_sync_aliases();
    return $added;
}

function spaces_log(string $category, string $action, string $id, string $result = '成功'): void
{
    $user = current_user();
    query(
        'INSERT INTO space_logs(category, data) VALUES (?, ?)',
        [
            $category,
            json_encode([
                'action' => $action,
                'roomId' => $id,
                'operator' => $user['email'] ?? 'system',
                'time' => gmdate(DATE_ATOM),
                'result' => $result,
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]
    );
}
