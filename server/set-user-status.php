<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/bootstrap.php';
$email = trim($argv[1] ?? '');
$status = $argv[2] ?? '';
if (!$email || !in_array($status,['pending','approved','rejected'],true)) {
    fwrite(STDERR,"Usage: php server/set-user-status.php email pending|approved|rejected\n"); exit(1);
}
$db=auth_db(); $db->beginTransaction();
$q=$db->prepare('SELECT id,role,status FROM users WHERE email=?'); $q->execute([$email]);
$row=$q->fetch(PDO::FETCH_ASSOC);
if (!$row) { $db->rollBack(); fwrite(STDERR,"User not found.\n"); exit(1); }
if ($row['role']==='admin' && $row['status']==='approved' && $status!=='approved' &&
    (int)$db->query("SELECT COUNT(*) FROM users WHERE role='admin' AND status='approved'")->fetchColumn()<=1) {
    $db->rollBack(); fwrite(STDERR,"Cannot disable the last approved administrator.\n"); exit(1);
}
$q=$db->prepare('UPDATE users SET status=? WHERE id=?'); $q->execute([$status,$row['id']]);
$db->commit();
$logs=db();
$q=$logs->prepare('INSERT INTO logs(category,data) VALUES (?,?)');
$q->execute(['users',json_encode(['action'=>'更新帳號審核狀態','roomId'=>$email,'operator'=>'system:cli','time'=>gmdate(DATE_ATOM),'result'=>$status],JSON_UNESCAPED_UNICODE)]);
echo "User status updated.\n";
