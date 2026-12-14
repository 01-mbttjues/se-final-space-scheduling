<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/bootstrap.php';
echo count(state()['rooms']), " rooms initialized in SQLite.\n";
