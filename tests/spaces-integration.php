<?php
declare(strict_types=1);

$projectRoot = dirname(__DIR__);
if (!getenv('APP_DB_FILE')) {
    fwrite(STDERR, "Set APP_DB_FILE to an isolated, initialized test database.\n");
    exit(2);
}

$_GET['page'] = 'test';
$_SERVER['REQUEST_METHOD'] = 'GET';
require $projectRoot . '/app/bootstrap.php';
require $projectRoot . '/modules/spaces/controller.php';
require_once $projectRoot . '/modules/spaces/init.php';
require_once $projectRoot . '/modules/borrow/helpers.php';

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$db = db();
$baselinePath = getenv('APP_DB_BASELINE_FILE');
if ($baselinePath) {
    $baseline = new PDO('sqlite:' . $baselinePath);
    foreach (['users', 'classrooms', 'courses', 'reservations', 'items', 'reservation_items', 'loan_logs'] as $table) {
        $tableStatement = $baseline->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
        $tableStatement->execute([$table]);
        if (!$tableStatement->fetchColumn()) {
            continue;
        }

        $quotedTable = '"' . str_replace('"', '""', $table) . '"';
        $baselineColumns = array_column($baseline->query('PRAGMA table_info(' . $quotedTable . ')')->fetchAll(), 'name');
        $currentColumns = array_column($db->query('PRAGMA table_info(' . $quotedTable . ')')->fetchAll(), 'name');
        $commonColumns = array_values(array_intersect($baselineColumns, $currentColumns));
        $quotedColumns = implode(', ', array_map(
            static fn(string $column): string => '"' . str_replace('"', '""', $column) . '"',
            $commonColumns
        ));
        $beforeCount = (int) $baseline->query('SELECT COUNT(*) FROM ' . $quotedTable)->fetchColumn();
        $afterCount = (int) $db->query('SELECT COUNT(*) FROM ' . $quotedTable)->fetchColumn();
        $assert($afterCount >= $beforeCount, 'Initialization removed rows from ' . $table . '.');

        if (!in_array('id', $commonColumns, true)) {
            continue;
        }
        $existingRows = $baseline->query('SELECT ' . $quotedColumns . ' FROM ' . $quotedTable)->fetchAll(PDO::FETCH_ASSOC);
        $selectExisting = $db->prepare(
            'SELECT ' . $quotedColumns . ' FROM ' . $quotedTable . ' WHERE "id" = ?'
        );
        foreach ($existingRows as $existingRow) {
            $selectExisting->execute([$existingRow['id']]);
            $currentRow = $selectExisting->fetch(PDO::FETCH_ASSOC);
            $selectExisting->closeCursor();
            $assert(
                $currentRow !== false && $currentRow === $existingRow,
                'Initialization changed or removed an existing row in ' . $table . '.'
            );
        }
    }
}

$seed = json_decode(
    file_get_contents($projectRoot . '/modules/spaces/rooms.seed.json'),
    true,
    512,
    JSON_THROW_ON_ERROR
);
$officialRecords = array_values(array_filter(
    $seed,
    static fn(array $room): bool => isset($room['sourceUrl'])
));
$officialById = array_column($officialRecords, null, 'id');
$layout = array_values(array_filter(
    $seed,
    static fn(array $room): bool => isset($room['hotspotId'])
));
$sourceLayoutAliases = [];
foreach ($seed as $room) {
    foreach ($room['legacyIds'] ?? [] as $legacyId) {
        $sourceLayoutAliases[$legacyId] = $room['id'];
    }
}
$assert(!is_file($projectRoot . '/modules/spaces/floorplan-layout.json'), 'Floorplan data should be integrated into the single seed file.');
$assert(count($seed) === 103, 'The combined room seed should contain all unique spaces.');
$assert(count($layout) === 87, 'The room seed should retain all 87 original positions.');
$assert(count($officialRecords) === 47, 'The room seed should contain all 47 official source entries.');
foreach ($officialRecords as $id => $official) {
    $storedOfficial = query('SELECT space_data FROM classrooms WHERE code = ?', [$official['id']])->fetchColumn();
    $assert($storedOfficial !== false, 'Official space was not imported into classrooms: ' . $official['id']);
    $storedOfficial = json_decode($storedOfficial, true, 512, JSON_THROW_ON_ERROR);
    $assert(
        $storedOfficial['name'] === $official['name'],
        'Official space name was not used for the imported record: ' . $official['id']
    );
}
$assert(
    (int) query('SELECT COUNT(*) FROM classrooms')->fetchColumn() >= count($seed),
    'All room seed records should be merged into classrooms.'
);
$assert(
    query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'space_records'")->fetchColumn() === false,
    'The separate space_records table should not remain after migration.'
);
$assert(spaces_resolve_id('213') === '管213', 'Numeric room aliases should resolve to the main classroom code.');
$assert(spaces_resolve_id('203') === '管203', 'Numeric non-classroom floorplan IDs should resolve to official space codes.');

$legacyLayoutId = $sourceLayoutAliases['203'] ?? null;
$assert($legacyLayoutId === '管203', 'The legacy floorplan ID should map to its official room code.');
$legacyLayout = $officialById[$legacyLayoutId] ?? null;
$assert($legacyLayout !== null, 'The legacy floorplan should contain room 203.');
$canonicalData = json_decode(
    query('SELECT space_data FROM classrooms WHERE code = ?', [$legacyLayoutId])->fetchColumn(),
    true,
    512,
    JSON_THROW_ON_ERROR
);
$canonicalData['floor'] = null;
$canonicalData['hotspotId'] = null;
$canonicalData['positionVerified'] = null;
$canonicalData['position'] = null;
query(
    'UPDATE classrooms SET space_data = ? WHERE code = ?',
    [json_encode($canonicalData, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $legacyLayoutId]
);
$legacyData = array_merge(spaces_default_record('203'), [
    'name' => '203 空間',
    'floor' => (int) $legacyLayout['floor'],
    'description' => '舊代號資料管理員自訂說明',
    'hotspotId' => $legacyLayout['hotspotId'],
    'positionVerified' => (bool) $legacyLayout['positionVerified'],
    'position' => $legacyLayout['position'],
    'building' => '管理學院',
]);
$db->exec(
    'CREATE TABLE space_records (
        id TEXT PRIMARY KEY,
        classroom_id INTEGER UNIQUE REFERENCES classrooms(id) ON DELETE CASCADE,
        data TEXT NOT NULL
    )'
);
query(
    'INSERT INTO space_records(id, classroom_id, data) VALUES (?, NULL, ?)',
    ['203', json_encode($legacyData, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]
);
spaces_migrate_legacy_records();
$migratedLayout = json_decode(
    query('SELECT space_data FROM classrooms WHERE code = ?', [$legacyLayoutId])->fetchColumn(),
    true,
    512,
    JSON_THROW_ON_ERROR
);
$assert(
    query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'space_records'")->fetchColumn() === false &&
        $migratedLayout['position'] === $legacyLayout['position'] &&
        $migratedLayout['hotspotId'] === $legacyLayout['hotspotId'] &&
        $migratedLayout['description'] === '舊代號資料管理員自訂說明',
    'Legacy space records should migrate into classrooms preserving administrator data and floorplan positions.'
);

try {
    spaces_capacity('999999999999999999999999999999');
    throw new RuntimeException('An overflowing capacity must be rejected.');
} catch (InvalidArgumentException) {
}
foreach (spaces_state()['rooms'] as $room) {
    try {
        spaces_validate_record($room);
    } catch (Throwable $error) {
        throw new RuntimeException('Existing room cannot be saved: ' . $room['id'] . ' (' . $error->getMessage() . ')');
    }
}

$unverifiedRoom = null;
foreach ($layout as $layoutRoom) {
    if (isset($layoutRoom['sourceUrl'])) {
        continue;
    }
    $canonicalId = spaces_resolve_id((string) $layoutRoom['id']);
    $classroom = spaces_find_classroom($canonicalId);
    if (!$classroom || (bool) $classroom['booking_enabled']) {
        continue;
    }
    $stored = query('SELECT code, space_data FROM classrooms WHERE code = ?', [$canonicalId])->fetch();
    if ($stored) {
        $unverifiedRoom = [
            'id' => $stored['code'],
            'data' => json_decode($stored['space_data'], true, 512, JSON_THROW_ON_ERROR),
        ];
        break;
    }
}
$assert($unverifiedRoom !== null, 'At least one layout-only space should remain browse-only.');
$assert(
    $unverifiedRoom['data']['capacity'] === '尚未提供' &&
        $unverifiedRoom['data']['bookingEnabled'] === false,
    'Layout-only spaces must not receive invented capacity or booking access.'
);

$unusedSeedId = $unverifiedRoom['id'];
$seedRoom = json_decode(
    query('SELECT space_data FROM classrooms WHERE code = ?', [$unusedSeedId])->fetchColumn(),
    true,
    512,
    JSON_THROW_ON_ERROR
);
$assert($seedRoom['id'] === $unusedSeedId, 'Layout-only space IDs should remain stable.');

$officialCapacity = $officialById['管213']['reportedCapacity'] ?? null;
$storedOfficialRoom = json_decode(
    query('SELECT space_data FROM classrooms WHERE code = ?', ['管213'])->fetchColumn(),
    true,
    512,
    JSON_THROW_ON_ERROR
);
$assert(
    $storedOfficialRoom['reportedCapacity'] === $officialCapacity,
    'Officially reported capacity should be retained separately from the shared classroom capacity.'
);
$classroomBeforeImport = spaces_find_classroom('管213');
spaces_seed_initial_data();
$classroomAfterImport = spaces_find_classroom('管213');
$assert(
    $classroomAfterImport['id'] === $classroomBeforeImport['id'] &&
        $classroomAfterImport['capacity'] === $classroomBeforeImport['capacity'],
    'Reinitialization must preserve the shared classroom ID and valid capacity.'
);
$sourceOffice = array_values(array_filter(
    $officialRecords,
    static fn(array $room): bool => $room['type'] === '辦公室'
))[0] ?? null;
$assert($sourceOffice !== null, 'The official list should contain an office entry.');
$officeData = json_decode(
    query('SELECT space_data FROM classrooms WHERE code = ?', [$sourceOffice['id']])->fetchColumn(),
    true,
    512,
    JSON_THROW_ON_ERROR
);
$assert(
    $officeData['bookingEnabled'] === false &&
        (int) spaces_find_classroom($sourceOffice['id'])['booking_enabled'] === 0,
    'An office must remain browse-only in the unified table.'
);
$borrowRooms = borrow_all_classrooms();
$scheduleRooms = query(
    'SELECT id, code, name, capacity FROM classrooms
     WHERE booking_enabled = 1 AND capacity > 0 ORDER BY code'
)->fetchAll();
$assert(
    !in_array($sourceOffice['id'], array_column($borrowRooms, 'code'), true) &&
        !in_array($sourceOffice['id'], array_column($scheduleRooms, 'code'), true),
    'Browse-only spaces must not appear as options in the borrow or schedule modules.'
);

$canonicalClassroom = spaces_find_classroom('管213');
query(
    'INSERT INTO classrooms(code, name, capacity, booking_enabled, space_data)
     VALUES (?, ?, NULL, 0, ?)',
    [
        'LEGACY-213',
        '舊代號資料',
        json_encode(spaces_default_record('LEGACY-213'), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
    ]
);
$duplicateClassroomId = (int) db()->lastInsertId();
$db->exec('CREATE TABLE integration_test_merge_refs (classroom_id INTEGER REFERENCES classrooms(id))');
query('INSERT INTO integration_test_merge_refs(classroom_id) VALUES (?)', [$duplicateClassroomId]);
spaces_rekey_layout_record('LEGACY-213', '管213');
$assert(
    (int) spaces_find_classroom('管213')['id'] === (int) $canonicalClassroom['id'] &&
        (int) query('SELECT classroom_id FROM integration_test_merge_refs')->fetchColumn() === (int) $canonicalClassroom['id'] &&
        spaces_find_classroom('LEGACY-213') === null,
    'Merging duplicate space rows must retain the existing bookable classroom ID and its references.'
);
$db->exec('DROP TABLE integration_test_merge_refs');

$classroom = spaces_find_classroom('管213');
$assert($classroom !== null, 'The existing classroom should be present.');
$existing = spaces_validate_record([
    'id' => '管213',
    'name' => $classroom['name'],
    'type' => '教室',
    'capacity' => '尚未提供',
    'bookingEnabled' => true,
]);
spaces_save_record($existing);
$afterSave = spaces_find_classroom('管213');
$assert(
    $afterSave['id'] === $classroom['id'] && $afterSave['capacity'] === $classroom['capacity'],
    'Saving unknown capacity must preserve the existing classroom ID and capacity.'
);

$managedData = json_decode(
    query('SELECT space_data FROM classrooms WHERE code = ?', ['管213'])->fetchColumn(),
    true,
    512,
    JSON_THROW_ON_ERROR
);
$managedData['description'] = '整合測試管理員自訂說明';
query(
    'UPDATE classrooms SET space_data = ? WHERE code = ?',
    [json_encode($managedData, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), '管213']
);
spaces_seed_initial_data();
$reinitializedData = json_decode(
    query('SELECT space_data FROM classrooms WHERE code = ?', ['管213'])->fetchColumn(),
    true,
    512,
    JSON_THROW_ON_ERROR
);
$assert(
    $reinitializedData['description'] === '整合測試管理員自訂說明',
    'Reinitialization must preserve administrator-edited space data.'
);

$newRoom = spaces_validate_record([
    'id' => 'TEST-ROOM-01',
    'name' => '測試教室',
    'type' => '教室',
    'floor' => 2,
    'capacity' => 25,
    'bookingEnabled' => true,
]);
spaces_save_record($newRoom);
$created = spaces_find_classroom('TEST-ROOM-01');
$assert($created !== null && (int) $created['capacity'] === 25, 'Eligible rooms should sync to classrooms.');
$borrowRooms = borrow_all_classrooms();
$scheduleRooms = query(
    'SELECT id, code, name, capacity FROM classrooms
     WHERE booking_enabled = 1 AND capacity > 0 ORDER BY code'
)->fetchAll();
$assert(
    in_array('TEST-ROOM-01', array_column($borrowRooms, 'code'), true) &&
        in_array('TEST-ROOM-01', array_column($scheduleRooms, 'code'), true),
    'An enabled space should appear in both borrow and schedule classroom lists.'
);
$borrowRoom = array_values(array_filter(
    $borrowRooms,
    static fn(array $room): bool => $room['code'] === 'TEST-ROOM-01'
))[0];
$assert(
    $borrowRoom['name'] === '測試教室',
    'The borrow module should receive the space name alongside code and capacity.'
);
$scheduleRoom = array_values(array_filter(
    $scheduleRooms,
    static fn(array $room): bool => $room['code'] === 'TEST-ROOM-01'
))[0];
$assert(
    $scheduleRoom['name'] === '測試教室' && (int) $scheduleRoom['capacity'] === 25,
    'The schedule module should receive the updated space name and capacity.'
);

$office = spaces_validate_record([
    'id' => 'TEST-OFFICE-01',
    'name' => '測試辦公室',
    'type' => '辦公室',
    'capacity' => 25,
    'bookingEnabled' => true,
]);
try {
    spaces_save_record($office);
    throw new RuntimeException('An office must not be added as a bookable classroom.');
} catch (InvalidArgumentException) {
}
$assert(spaces_find_classroom('TEST-OFFICE-01') === null, 'Rejected offices must not enter classrooms.');

$db->exec('CREATE TABLE integration_test_refs (classroom_id INTEGER REFERENCES classrooms(id))');
query('INSERT INTO integration_test_refs(classroom_id) VALUES (?)', [(int) $created['id']]);
spaces_rename_record('TEST-ROOM-01', 'TEST-ROOM-02');
$renamed = spaces_validate_record([
    'id' => 'TEST-ROOM-02',
    'name' => '測試教室',
    'type' => '教室',
    'floor' => 2,
    'capacity' => 25,
    'bookingEnabled' => true,
]);
spaces_save_record($renamed);
$afterRename = spaces_find_classroom('TEST-ROOM-02');
$assert(
    $afterRename['id'] === $created['id'] &&
        spaces_resolve_id('TEST-ROOM-01') === 'TEST-ROOM-02' &&
        (int) query('SELECT classroom_id FROM integration_test_refs')->fetchColumn() === (int) $created['id'],
    'Renaming a classroom must preserve its ID, references, and old-code alias.'
);
try {
    spaces_delete('TEST-ROOM-02');
    throw new RuntimeException('A referenced classroom must not be deleted.');
} catch (DomainException) {
}
$assert(spaces_find_classroom('TEST-ROOM-02') !== null, 'Referenced classrooms must remain intact.');
$db->exec('DROP TABLE integration_test_refs');

spaces_delete('TEST-ROOM-02');
$assert(spaces_find_classroom('TEST-ROOM-02') === null, 'Unreferenced classrooms should be deletable.');
spaces_delete($unusedSeedId);
spaces_seed_initial_data();
$assert(
    !spaces_find_classroom($unusedSeedId),
    'Explicitly deleted seed spaces must not reappear after initialization.'
);

echo "Space integration checks passed.\n";
