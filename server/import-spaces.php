<?php
declare(strict_types=1);
// Explicit recovery/import command: never run automatically on page requests,
// because a room intentionally deleted by an administrator must stay deleted.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/bootstrap.php';
$db = db();
$seed = json_decode(file_get_contents(__DIR__ . '/rooms.seed.json'), true, 512, JSON_THROW_ON_ERROR);
$added = 0;
$db->beginTransaction();
try {
    $existingCodes = array_column(room_records(), 'id');
    $insert = $db->prepare('INSERT OR IGNORE INTO rooms(id, data) VALUES (?, ?)');
    foreach ($seed as $room) {
        if (in_array((string)$room['id'], $existingCodes, true)) continue;
        $insert->execute([(string)$room['id'], json_encode($room, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
        $added += $insert->rowCount();
    }
    if ($added > 0) {
        $db->exec("UPDATE metadata SET value=value+1 WHERE key='rooms_version'");
        $log = $db->prepare('INSERT INTO logs(category, data) VALUES (?, ?)');
        $log->execute(['rooms', json_encode([
            'action'=>'匯入原始空間資料', 'roomId'=>'全部空間', 'operator'=>'system:cli',
            'time'=>gmdate('Y-m-d\TH:i:s\Z'), 'result'=>"新增 {$added} 筆，既有資料保留"
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
    }
    $db->commit();
} catch (Throwable $e) {
    $db->rollBack();
    fwrite(STDERR, "Import failed: {$e->getMessage()}\n");
    exit(1);
}
echo "Source: ", count($seed), "; added: $added; existing preserved: ", count($seed)-$added, "\n";
foreach ($db->query("SELECT json_extract(data, '$.floor') AS floor, COUNT(*) AS total FROM rooms GROUP BY floor ORDER BY floor") as $row) {
    echo "Floor {$row['floor']}: {$row['total']} spaces\n";
}
echo "Total: ", $db->query('SELECT COUNT(*) FROM rooms')->fetchColumn(), " spaces\n";
