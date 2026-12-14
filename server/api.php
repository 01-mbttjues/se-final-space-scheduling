<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try {
    $action = $_GET['action'] ?? '';
    $post = $_SERVER['REQUEST_METHOD'] === 'POST';
    if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'POST'], true)) fail('Method not allowed', 405);
    if ($post && !hash_equals($_SESSION['csrf'], $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) fail('驗證已失效，請重新整理。', 403);
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 150 * 1024 * 1024) fail('資料過大。', 413);
    $input = $post ? json_decode(file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR) : [];
    if (!is_array($input)) fail('資料格式錯誤。');
    if (!in_array($action, ['state', 'floorplans', 'floorplan-logs'], true) && !$post) fail('必須使用 POST。', 405);
    $account = strtolower(trim($input['account'] ?? ''));
    $password = $input['password'] ?? '';
    $result = [];
    switch ($action) {
        case 'state': $result = state(); break;
        case 'verify':
            $result = ['valid'=>identity($account) !== null && strlen($password) >= 10 && strlen($password) <= 72]; break;
        case 'registered':
            $q = auth_db()->prepare('SELECT COUNT(*) FROM users WHERE email=?'); $q->execute([$account]);
            $result = ['registered'=>(bool)$q->fetchColumn()]; break;
        case 'register':
            $profile = $input['data'] ?? [];
            $kind = identity($account);
            if (!$kind || strlen($password) < 10 || strlen($password) > 72) fail('帳號格式錯誤，或密碼未介於 10 至 72 位元組。');
            $name = trim($profile['name'] ?? ''); $identifier = trim($profile['identifier'] ?? '');
            if (!$name || strlen($name) > 200 || !preg_match('/^[a-zA-Z0-9-]{1,30}$/', $identifier)) fail('姓名或學號／教職員編號錯誤。');
            if ($kind === 'student' && $identifier !== substr(explode('@', $account)[0], 1)) fail('學號與帳號不一致。');
            if (($profile['consent'] ?? false) !== true || strtolower(trim($profile['email'] ?? '')) !== $account) fail('請確認電子郵件及個資同意欄位。');
            $result = ['account'=>$account,'email'=>$account,'name'=>$name,'identifier'=>$identifier,'identity'=>$kind,'role'=>$kind === 'staff' ? 'teacher' : 'borrower','status'=>'pending','consent'=>true,'consentVersion'=>'local-v1','consentAt'=>gmdate(DATE_ATOM),'createdAt'=>gmdate(DATE_ATOM)];
            $db=auth_db(); $db->beginTransaction();
            $q = $db->prepare('INSERT INTO users(name,email,password_hash,role) VALUES (?,?,?,?) ON CONFLICT(email) DO NOTHING');
            $q->execute([$name, $account, password_hash($password, PASSWORD_DEFAULT), $result['role']]);
            if (!$q->rowCount()) { $db->rollBack(); fail('此帳號已註冊。', 409); }
            $result['id']=(int)$db->lastInsertId();
            $q=$db->prepare('INSERT INTO user_details(user_id,data) VALUES (?,?)');
            $q->execute([$result['id'],json_encode($result,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
            $db->commit();
            break;
        case 'login':
            $q = auth_db()->prepare('SELECT * FROM users WHERE email=?'); $q->execute([$account]); $row = $q->fetch(PDO::FETCH_ASSOC);
            if (!$row || !password_verify($password, $row['password_hash'])) { $result = ['status'=>'invalid']; break; }
            if ($row['status'] !== 'approved') { unset($_SESSION['user_id'], $_SESSION['account'], $_SESSION['expires']); $result=['status'=>$row['status']]; break; }
            session_regenerate_id(true);
            $_SESSION['user_id']=(int)$row['id'];
            $_SESSION['account']=$account;
            unset($_SESSION['expires']);
            $result = ['status'=>'success','user'=>user_profile($row)]; break;
        case 'logout':
            $_SESSION = ['csrf'=>bin2hex(random_bytes(32))]; session_regenerate_id(true);
            $result = ['csrf'=>$_SESSION['csrf']]; break;
        case 'save-rooms':
            admin();
            $rooms = $input['rooms'] ?? null;
            if (!is_array($rooms) || !array_is_list($rooms) || count($rooms) > 5000) fail('教室資料格式錯誤。');
            $seen=[];
            foreach ($rooms as $r) {
                $id = (string)($r['id'] ?? '');
                if (!preg_match('/^[a-zA-Z0-9-]{1,30}$/', $id) || isset($seen[$id])) fail('教室編號錯誤或重複。');
                $seen[$id]=true;
                if (!is_string($r['name'] ?? null) || !trim($r['name']) || strlen($r['name']) > 400 || !is_string($r['type'] ?? null) || !trim($r['type'])) fail('教室名稱與類型必填。');
                if (!in_array($r['floor'] ?? null, [null,-1,1,2,3,4,5], true)) fail('樓層必須為 B1 或 1 至 5。');
                if (($r['capacity'] ?? null) !== '尚未提供' && (!is_int($r['capacity'] ?? null) || $r['capacity'] <= 0)) fail('容量必須為正整數，或標示尚未提供。');
                foreach (['equipment','photos'] as $field) if (!is_array($r[$field] ?? null) || !array_is_list($r[$field])) fail('設備與照片必須為陣列。');
                foreach ($r['equipment'] as $item) if (!is_string($item)) fail('設備格式錯誤。');
                if (count($r['photos']) > 30) fail('照片不得超過 30 張。');
                foreach ([...$r['photos'], $r['panorama'] ?? ''] as $url) {
                    if (!is_string($url) || strlen($url) > 1500000 || ($url !== '' && !preg_match('~^(?:https://[^\s<>"\x27]+|images/(?!.*\.\.)[^\s<>"\x27\\\\]+|data:image/(?:jpeg|png|webp);base64,[a-zA-Z0-9+/=]+)$~', $url))) fail('圖片路徑格式錯誤。');
                }
                if (isset($r['positionOverride'])) {
                    $p=$r['positionOverride'];
                    if (!is_array($p) || !in_array($p['mode'] ?? '', ['custom','remove','original'], true) || !in_array($p['floor'] ?? null,[1,2,3,4,5],true) || !is_string($p['version'] ?? null)) fail('熱區格式錯誤。');
                    if (($p['mode'] ?? '') === 'custom') {
                        if (!is_array($p['points'] ?? null) || count($p['points']) < 3 || count($p['points']) > 1000) fail('熱區至少需要三個點。');
                        foreach ($p['points'] as $point) foreach (['x','y'] as $axis) if (!is_numeric($point[$axis] ?? null) || $point[$axis] < 0 || $point[$axis] > 100) fail('熱區座標錯誤。');
                    }
                }
            }
            $db=db(); $db->beginTransaction();
            $q=$db->prepare("UPDATE metadata SET value=value+1 WHERE key='rooms_version' AND value=?"); $q->execute([$input['version'] ?? -1]);
            if (!$q->rowCount()) { $db->rollBack(); fail('資料已被其他使用者修改，請重新整理後再操作。',409); }
            save_room_records($rooms);
            audit('rooms', substr((string)($input['action'] ?? '更新教室資料'),0,200), substr((string)($input['roomId'] ?? ''),0,200));
            $db->commit(); $result=state(); break;
        case 'floorplans': $result=rows('floorplans'); break;
        case 'floorplan-logs': admin(); $result=logs('floorplans'); break;
        case 'save-floorplans':
            admin(); $items=$input['items'] ?? [];
            if (!is_array($items) || count($items)<1 || count($items)>5) fail('平面圖資料錯誤。');
            $seen=[];
            foreach ($items as $item) {
                $floor=$item['floor'] ?? 0;
                if (!in_array($floor,[1,2,3,4,5],true) || isset($seen[$floor]) || !in_array($item['action'] ?? '',['save','delete','restore'],true)) fail('平面圖操作錯誤。');
                $seen[$floor]=true;
                if ($item['action']==='save') {
                    $image=$item['image'] ?? '';
                    if (!is_string($image) || strlen($image)>28*1024*1024 || !preg_match('~^data:image/(?:svg\+xml|jpeg|png|webp);base64,([a-zA-Z0-9+/=]+)$~',$image,$m) || base64_decode($m[1],true)===false) fail('平面圖格式或大小錯誤。');
                }
            }
            $db=db(); $db->beginTransaction();
            foreach ($items as $item) {
                $floor=$item['floor'];
                if ($item['action']==='restore') { $q=$db->prepare('DELETE FROM floorplans WHERE floor=?'); $q->execute([$floor]); }
                else {
                    $row=['floor'=>$floor,'image'=>$item['action']==='save'?$item['image']:'','filename'=>substr((string)($item['filename'] ?? ''),0,255),'deleted'=>$item['action']==='delete','custom'=>true,'updatedAt'=>bin2hex(random_bytes(12))];
                    $q=$db->prepare('INSERT OR REPLACE INTO floorplans VALUES (?,?)'); $q->execute([$floor,json_encode($row,JSON_THROW_ON_ERROR)]);
                }
                audit('floorplans',['save'=>'更新平面圖','delete'=>'刪除平面圖','restore'=>'恢復原始平面圖'][$item['action']],$floor.'F');
            }
            $db->commit(); $result=rows('floorplans'); break;
        default: fail('找不到 API。',404);
    }
    echo json_encode($result, JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
} catch (DomainException $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    fail($e->getMessage(),409);
} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    error_log((string)$e);
    fail('資料處理失敗，請檢查輸入或伺服器紀錄。',500);
}
