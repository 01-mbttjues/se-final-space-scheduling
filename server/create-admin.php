<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/bootstrap.php';
$account = strtolower(trim($argv[1] ?? ''));
$password = getenv('NCNU_ADMIN_PASSWORD') ?: '';
if (!identity($account) || strlen($password)<12 || strlen($password)>72) exit("Usage: set NCNU_ADMIN_PASSWORD (12-72 bytes), then php server/create-admin.php account@mail.ncnu.edu.tw\n");
$profile=['account'=>$account,'email'=>$account,'name'=>'管理員','identifier'=>'ADMIN','identity'=>identity($account),'role'=>'admin','createdAt'=>gmdate(DATE_ATOM)];
$db=auth_db();
try {
    $db->beginTransaction();
    $q=$db->prepare("INSERT INTO users(name,email,password_hash,role,status) VALUES (?, ?, ?, 'admin', 'approved')");
    $q->execute([$profile['name'],$account,password_hash($password,PASSWORD_DEFAULT)]);
    $q=$db->prepare('INSERT INTO user_details(user_id,data) VALUES (?,?)');
    $q->execute([(int)$db->lastInsertId(),json_encode($profile,JSON_UNESCAPED_UNICODE)]);
    $db->commit();
} catch (PDOException $e) { if ($db->inTransaction()) $db->rollBack(); fwrite(STDERR,"Account already exists or database is unavailable.\n"); exit(1); }
echo "Administrator created.\n";
