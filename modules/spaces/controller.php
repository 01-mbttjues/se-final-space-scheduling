<?php
declare(strict_types=1);

require_once __DIR__ . '/data.php';

function spaces_json_error(string $message, int $status): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

function spaces_admin(): array
{
    $user = current_user();
    if (!$user) {
        spaces_json_error('請先登入。', 401);
    }
    if ($user['role'] !== 'admin') {
        spaces_json_error('沒有空間管理權限。', 403);
    }
    return $user;
}

function spaces_identifier(string $value): bool
{
    return (bool) preg_match('/^[\p{Han}A-Za-z0-9-]{1,30}$/u', $value);
}

function spaces_media_path(mixed $value, string $field): string
{
    if (!is_string($value) || strlen($value) > 1500000) {
        throw new InvalidArgumentException($field . '格式錯誤。');
    }
    $value = trim($value);
    if ($value === '') {
        return '';
    }
    if (preg_match('~^https://[^\s<>"\']+$~i', $value)) {
        return $value;
    }
    if (preg_match('~^(?:images|spaces-assets/images)/(?!.*\.\.)[^\s<>"\'\\\\]+$~i', $value)) {
        return str_starts_with($value, 'images/') ? 'spaces-assets/' . $value : $value;
    }
    if (preg_match('~^data:image/(?:jpeg|png|webp);base64,[a-zA-Z0-9+/=]+$~', $value)) {
        return $value;
    }
    throw new InvalidArgumentException($field . '必須是 HTTPS 網址或空間圖片目錄中的路徑。');
}

function spaces_validate_record(array $input): array
{
    $sourceId = trim((string) ($input['id'] ?? ''));
    if (!spaces_identifier($sourceId)) {
        throw new InvalidArgumentException('空間編號格式不正確。');
    }
    $id = spaces_resolve_id($sourceId);
    $name = trim((string) ($input['name'] ?? ''));
    $type = trim((string) ($input['type'] ?? ''));
    if ($name === '' || mb_strlen($name) > 100) {
        throw new InvalidArgumentException('請輸入 1 至 100 字的空間名稱。');
    }
    if ($type === '' || mb_strlen($type) > 50) {
        throw new InvalidArgumentException('請輸入 1 至 50 字的空間類型。');
    }
    $floor = $input['floor'] ?? null;
    if (!in_array($floor, [null, -1, 1, 2, 3, 4, 5, ''], true)) {
        throw new InvalidArgumentException('樓層必須為 B1 或 1 至 5；未知時請留空。');
    }
    $capacity = spaces_capacity($input['capacity'] ?? null);
    $equipment = $input['equipment'] ?? [];
    $photos = $input['photos'] ?? [];
    if (!is_array($equipment) || !array_is_list($equipment) || count($equipment) > 100) {
        throw new InvalidArgumentException('設備資料格式錯誤。');
    }
    foreach ($equipment as $item) {
        if (!is_string($item) || mb_strlen($item) > 100) {
            throw new InvalidArgumentException('設備資料格式錯誤。');
        }
    }
    if (!is_array($photos) || !array_is_list($photos) || count($photos) > 30) {
        throw new InvalidArgumentException('每個空間最多設定 30 張照片。');
    }
    foreach ($photos as &$photo) {
        $photo = spaces_media_path($photo, '照片');
    }
    unset($photo);
    $panorama = spaces_media_path($input['panorama'] ?? '', '全景照片');
    $description = (string) ($input['description'] ?? '');
    if (mb_strlen($description) > 2000) {
        throw new InvalidArgumentException('空間介紹不得超過 2000 字。');
    }

    $position = $input['position'] ?? null;
    if ($position !== null) {
        if (!is_array($position) ||
            !is_numeric($position['x'] ?? null) ||
            !is_numeric($position['y'] ?? null) ||
            $position['x'] < 0 || $position['x'] > 100 ||
            $position['y'] < 0 || $position['y'] > 100) {
            throw new InvalidArgumentException('空間平面圖座標須介於 0 至 100。');
        }
        $position = ['x' => (float) $position['x'], 'y' => (float) $position['y']];
    }

    $record = array_merge(spaces_default_record($id), $input, [
        'id' => $id,
        'name' => $name,
        'type' => $type,
        'floor' => $floor === '' ? null : $floor,
        'capacity' => $capacity ?? '尚未提供',
        'description' => $description,
        'equipment' => array_values($equipment),
        'photos' => array_values($photos),
        'panorama' => $panorama,
        'position' => $position,
        'bookingEnabled' => ($input['bookingEnabled'] ?? false) === true,
    ]);

    if (isset($input['hotspotId']) &&
        $input['hotspotId'] !== null &&
        (!is_string($input['hotspotId']) || strlen($input['hotspotId']) > 100)) {
        throw new InvalidArgumentException('平面圖熱區編號格式錯誤。');
    }
    if (isset($input['positionOverride'])) {
        $override = $input['positionOverride'];
        if (!is_array($override) ||
            !in_array($override['mode'] ?? '', ['custom', 'remove', 'original'], true) ||
            !in_array($override['floor'] ?? null, [1, 2, 3, 4, 5], true) ||
            !is_string($override['version'] ?? null)) {
            throw new InvalidArgumentException('熱區調整資料格式錯誤。');
        }
        if (($override['mode'] ?? '') === 'custom') {
            $points = $override['points'] ?? null;
            if (!is_array($points) || count($points) < 3 || count($points) > 1000) {
                throw new InvalidArgumentException('自訂熱區至少需要三個座標點。');
            }
            foreach ($points as $point) {
                foreach (['x', 'y'] as $axis) {
                    if (!is_numeric($point[$axis] ?? null) || $point[$axis] < 0 || $point[$axis] > 100) {
                        throw new InvalidArgumentException('熱區座標須介於 0 至 100。');
                    }
                }
            }
        }
    }
    return $record;
}

function spaces_save_record(array $record): void
{
    $classroom = spaces_find_classroom($record['id']);
    $capacity = $record['capacity'] === '尚未提供' ? null : (int) $record['capacity'];
    $bookingEnabled = (bool) $record['bookingEnabled'];
    if ($capacity === null && $classroom && $classroom['capacity'] !== null) {
        $capacity = (int) $classroom['capacity'];
    }

    if ($bookingEnabled) {
        if ($capacity === null) {
            throw new InvalidArgumentException('加入預約／排課清單前，必須提供正整數容量。');
        }
        if (!spaces_valid_booking_type($record['type'])) {
            throw new InvalidArgumentException('只有明確標示為教室、會議室或研討空間的項目可加入預約／排課清單。');
        }
    } elseif ($classroom && (bool) $classroom['booking_enabled']) {
        $references = spaces_classroom_references((int) $classroom['id']);
        if ($references) {
            throw new DomainException('此教室已有課程、預約或其他關聯紀錄，不能停用。請先處理相關紀錄。');
        }
    }

    $record['capacity'] = $capacity ?? '尚未提供';
    $record['bookingEnabled'] = $bookingEnabled;
    $record['id'] = (string) $record['id'];
    query(
        'INSERT INTO classrooms(code, name, capacity, booking_enabled, space_data)
         VALUES (?, ?, ?, ?, ?)
         ON CONFLICT(code) DO UPDATE SET
            name = excluded.name,
            capacity = excluded.capacity,
            booking_enabled = excluded.booking_enabled,
            space_data = excluded.space_data',
        [
            $record['id'],
            $record['name'],
            $capacity,
            $bookingEnabled ? 1 : 0,
            json_encode($record, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]
    );
    if (preg_match('/^管([0-9]+)$/u', $record['id'], $matches)) {
        $savedClassroom = spaces_find_classroom($record['id']);
        query(
            'INSERT INTO space_aliases(alias, classroom_id) VALUES (?, ?)
             ON CONFLICT(alias) DO UPDATE SET classroom_id = excluded.classroom_id',
            [$matches[1], (int) $savedClassroom['id']]
        );
    }
}

function spaces_rename_record(string $rawFrom, string $to): void
{
    $from = spaces_resolve_id($rawFrom);
    if ($from === $to) {
        return;
    }

    $classroom = spaces_find_classroom($from);
    if (!$classroom) {
        throw new DomainException('找不到欲修改代號的空間。');
    }

    $classroomId = (int) $classroom['id'];
    $targetClassroom = spaces_find_classroom($to);
    if ($targetClassroom && (int) $targetClassroom['id'] !== $classroomId) {
        throw new DomainException('新的空間代號已被其他空間使用。');
    }
    $targetAliasId = query(
        'SELECT classroom_id FROM space_aliases WHERE alias = ?',
        [$to]
    )->fetchColumn();
    if ($targetAliasId !== false && (int) $targetAliasId !== $classroomId) {
        throw new DomainException('新的空間代號與既有教室別名衝突。');
    }
    $data = json_decode($classroom['space_data'], true, 512, JSON_THROW_ON_ERROR);
    $data['id'] = $to;
    query(
        'UPDATE classrooms SET code = ?, space_data = ? WHERE id = ?',
        [$to, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $classroomId]
    );
    query(
        'INSERT INTO space_aliases(alias, classroom_id) VALUES (?, ?)
         ON CONFLICT(alias) DO UPDATE SET classroom_id = excluded.classroom_id',
        [$from, $classroomId]
    );
}

function spaces_delete(string $rawId): void
{
    $db = db();
    $db->beginTransaction();
    try {
        $id = spaces_resolve_id($rawId);
        $classroom = spaces_find_classroom($id);
        if (!$classroom) {
            throw new DomainException('找不到欲刪除的空間。');
        }
        $classroomId = (int) $classroom['id'];
        if ($classroomId > 0) {
            $references = spaces_classroom_references($classroomId);
            if ($references) {
                throw new DomainException('此教室已有課程、預約或其他關聯紀錄，不能刪除。請先處理相關紀錄，或保留此教室。');
            }
        }

        query(
            'INSERT INTO space_seed_tombstones(id, deleted_at) VALUES (?, ?)
             ON CONFLICT(id) DO UPDATE SET deleted_at = excluded.deleted_at',
            [$id, gmdate(DATE_ATOM)]
        );
        query('DELETE FROM classrooms WHERE id = ?', [$classroomId]);
        spaces_log('rooms', '刪除空間', $id);
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}

function spaces_floorplans(): array
{
    $records = [];
    foreach (query('SELECT floor, data FROM space_floorplans ORDER BY floor')->fetchAll() as $row) {
        $records[] = json_decode($row['data'], true, 512, JSON_THROW_ON_ERROR);
    }
    return $records;
}

function spaces_api(): never
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $action = $_GET['action'] ?? '';
    $method = $_SERVER['REQUEST_METHOD'];
    if (!is_string($action) || !in_array($method, ['GET', 'POST'], true)) {
        spaces_json_error('請求方式或操作無效。', 405);
    }
    if ($method === 'GET') {
        if ($action === 'state') {
            echo json_encode(spaces_state(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            exit;
        }
        if ($action === 'floorplans') {
            echo json_encode(spaces_floorplans(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            exit;
        }
        if ($action === 'floorplan-logs') {
            spaces_admin();
            $logs = array_map(
                static fn(array $row): array => json_decode($row['data'], true, 512, JSON_THROW_ON_ERROR),
                query("SELECT data FROM space_logs WHERE category = 'floorplans' ORDER BY id DESC LIMIT 500")->fetchAll()
            );
            echo json_encode($logs, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            exit;
        }
        spaces_json_error('找不到空間 API。', 404);
    }

    $body = file_get_contents('php://input');
    if ($body === false || strlen($body) > 150 * 1024 * 1024) {
        spaces_json_error('資料過大或無法讀取。', 413);
    }
    try {
        $input = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        spaces_json_error('JSON 資料格式錯誤。', 400);
    }
    if (!is_array($input)) {
        spaces_json_error('資料格式錯誤。', 400);
    }

    try {
        $user = spaces_admin();
        if ($action === 'save-rooms') {
            $records = $input['rooms'] ?? null;
            if (!is_array($records) || !array_is_list($records) || count($records) > 5000) {
                throw new InvalidArgumentException('空間資料格式錯誤。');
            }
            if (($input['action'] ?? '') === '刪除空間' || ($input['action'] ?? '') === '刪除教室') {
                $roomId = $input['roomId'] ?? '';
                if (!is_string($roomId) || !spaces_identifier($roomId)) {
                    throw new InvalidArgumentException('刪除空間編號格式錯誤。');
                }
                spaces_delete($roomId);
                echo json_encode(spaces_state(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                exit;
            }
            $seen = [];
            $validated = [];
            foreach ($records as $record) {
                if (!is_array($record)) {
                    throw new InvalidArgumentException('空間資料格式錯誤。');
                }
                $room = spaces_validate_record($record);
                if (isset($seen[$room['id']])) {
                    throw new InvalidArgumentException('空間編號正規化後重複，請確認是否為相同教室。');
                }
                $seen[$room['id']] = true;
                $validated[] = $room;
            }
            $renames = $input['renames'] ?? [];
            if (!is_array($renames) || !array_is_list($renames) || count($renames) > 5000) {
                throw new InvalidArgumentException('空間代號修改資料格式錯誤。');
            }
            $normalizedRenames = [];
            $renamedFrom = [];
            foreach ($renames as $rename) {
                if (!is_array($rename)) {
                    throw new InvalidArgumentException('空間代號修改項目必須是物件。');
                }
                if (!is_string($rename['from'] ?? null) || !is_string($rename['to'] ?? null)) {
                    throw new InvalidArgumentException('空間代號修改項目缺少舊代號或新代號。');
                }
                if (!spaces_identifier($rename['from']) || !spaces_identifier($rename['to'])) {
                    throw new InvalidArgumentException('空間代號修改項目的代號格式不正確。');
                }
                $from = spaces_resolve_id($rename['from']);
                $to = $rename['to'];
                if ($from === $to || isset($renamedFrom[$from]) ||
                    !isset($seen[$to]) || isset($seen[$from])) {
                    throw new InvalidArgumentException('空間代號修改資料不一致，請重新整理後再試。');
                }
                $renamedFrom[$from] = true;
                $normalizedRenames[] = ['from' => $from, 'to' => $to];
            }
            $db = db();
            $db->beginTransaction();
            try {
                $version = $input['version'] ?? null;
                if (!is_int($version)) {
                    throw new InvalidArgumentException('資料版本無效，請重新整理頁面。');
                }
                $updated = query(
                    "UPDATE space_metadata SET value = value + 1
                     WHERE key = 'rooms_version' AND value = ?",
                    [$version]
                );
                if ($updated->rowCount() !== 1) {
                    throw new DomainException('資料已被其他使用者修改，請重新整理後再操作。');
                }
                foreach ($normalizedRenames as $rename) {
                    spaces_rename_record($rename['from'], $rename['to']);
                }
                foreach ($validated as $room) {
                    spaces_save_record($room);
                }
                spaces_log(
                    'rooms',
                    mb_substr((string) ($input['action'] ?? '更新空間資料'), 0, 200),
                    mb_substr((string) ($input['roomId'] ?? ''), 0, 200)
                );
                $db->commit();
            } catch (Throwable $error) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                throw $error;
            }
            echo json_encode(spaces_state(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            exit;
        }

        if ($action === 'save-floorplans') {
            $items = $input['items'] ?? null;
            if (!is_array($items) || !array_is_list($items) || count($items) < 1 || count($items) > 5) {
                throw new InvalidArgumentException('平面圖資料格式錯誤。');
            }
            $seen = [];
            $db = db();
            $db->beginTransaction();
            try {
                foreach ($items as $item) {
                    if (!is_array($item)) {
                        throw new InvalidArgumentException('平面圖項目格式錯誤。');
                    }
                    $floor = $item['floor'] ?? null;
                    $operation = $item['action'] ?? '';
                    if (!in_array($floor, [1, 2, 3, 4, 5], true) ||
                        isset($seen[$floor]) ||
                        !in_array($operation, ['save', 'delete', 'restore'], true)) {
                        throw new InvalidArgumentException('樓層或平面圖操作無效。');
                    }
                    $seen[$floor] = true;
                    if ($operation === 'restore') {
                        query('DELETE FROM space_floorplans WHERE floor = ?', [$floor]);
                    } else {
                        $image = '';
                        $filename = '';
                        if ($operation === 'save') {
                            $image = $item['image'] ?? '';
                            if (!is_string($image) || strlen($image) > 28 * 1024 * 1024 ||
                                !preg_match('~^data:image/(?:svg\+xml|jpeg|png|webp);base64,([a-zA-Z0-9+/=]+)$~', $image, $matches) ||
                                base64_decode($matches[1], true) === false) {
                                throw new InvalidArgumentException('平面圖格式或大小錯誤。');
                            }
                            $filename = mb_substr((string) ($item['filename'] ?? ''), 0, 255);
                        }
                        $data = [
                            'floor' => $floor,
                            'image' => $image,
                            'filename' => $filename,
                            'deleted' => $operation === 'delete',
                            'custom' => true,
                            'updatedAt' => bin2hex(random_bytes(12)),
                        ];
                        query(
                            'INSERT INTO space_floorplans(floor, data) VALUES (?, ?)
                             ON CONFLICT(floor) DO UPDATE SET data = excluded.data',
                            [$floor, json_encode($data, JSON_THROW_ON_ERROR)]
                        );
                    }
                    spaces_log(
                        'floorplans',
                        ['save' => '更新平面圖', 'delete' => '刪除平面圖', 'restore' => '恢復原始平面圖'][$operation],
                        $floor . 'F'
                    );
                }
                $db->commit();
            } catch (Throwable $error) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                throw $error;
            }
            echo json_encode(spaces_floorplans(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            exit;
        }
        spaces_json_error('找不到空間 API。', 404);
    } catch (DomainException $error) {
        spaces_json_error($error->getMessage(), 409);
    } catch (InvalidArgumentException $error) {
        spaces_json_error($error->getMessage(), 422);
    } catch (Throwable $error) {
        error_log((string) $error);
        spaces_json_error('空間資料處理失敗，請檢查輸入或伺服器紀錄。', 500);
    }
}

function spaces_render(string $view): never
{
    $viewFiles = [
        'spaces' => 'browse.html',
        'spaces-floorplan' => 'floorplan.html',
        'spaces-classroom' => 'classroom.html',
        'spaces-admin' => 'admin.html',
    ];
    if (!isset($viewFiles[$view])) {
        abort_request(404, '找不到空間頁面。');
    }
    if ($view === 'spaces-admin') {
        $user = current_user();
        if (!$user) {
            go('/?page=login');
        }
        if ($user['role'] !== 'admin') {
            abort_request(403, '沒有空間管理權限。');
        }
    }

    $template = file_get_contents(__DIR__ . '/views/' . $viewFiles[$view]);
    if ($template === false) {
        abort_request(500, '空間頁面範本無法讀取。');
    }
    $user = current_user();
    $boot = json_encode([
        'user' => $user ? [
            'id' => (int) $user['id'],
            'name' => $user['name'],
            'email' => $user['email'],
            'account' => $user['email'],
            'role' => $user['role'],
        ] : null,
        'csrf' => $_SESSION['csrf'],
        'state' => spaces_state(),
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
    $injected = '<script>window.NCNUBoot=' . $boot . ';</script>'
        . '<script src="/spaces-assets/js/api.js"></script>';
    $html = preg_replace('/<head>/i', '<head>' . $injected, $template, 1);
    if (!is_string($html)) {
        abort_request(500, '空間頁面初始化失敗。');
    }
    if ($view !== 'spaces-admin') {
        $page = $view;
        ob_start();
        require __DIR__ . '/../../app/header.php';
        $sharedHeader = ob_get_clean();
        $html = preg_replace_callback('/<header\b[^>]*>.*?<\/header>/is', static fn () => $sharedHeader, $html, 1);
        $html = str_replace('</head>', '<link rel="stylesheet" href="/header.css"></head>', $html);
    }
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo $html;
    exit;
}

$page = $_GET['page'] ?? 'home';
if (!is_string($page)) {
    abort_request(404, '找不到頁面。');
}
if ($page === 'spaces-api') {
    spaces_api();
}
if (in_array($page, ['spaces', 'spaces-floorplan', 'spaces-classroom', 'spaces-admin'], true)) {
    spaces_render($page);
}
