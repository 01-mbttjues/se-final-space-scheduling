<?php
if (
    !isset($user, $isAdmin, $view, $isPost)
    || !is_array($user)
    || !function_exists('borrow_all_items')
    || !function_exists('borrow_all_classrooms')
    || !function_exists('borrow_all_classroom_item_limits')
    || !function_exists('borrow_update_item_quantities')
    || !function_exists('borrow_save_classroom_item_limits')
    || !function_exists('borrow_active_item_demand')
    || !function_exists('borrow_unreturned_active_item_quantity')
) {
    http_response_code(403);
    exit;
}

// Enforce admin-only access directly as defense in depth.
$user = require_user(['admin']);
$isAdmin = true;

if (PHP_SAPI !== 'cli' && !headers_sent()) {
    header('Cache-Control: no-store, no-cache, must-revalidate');
}

$error = '';
$limitsError = '';
$submittedQuantities = [];
$submittedLimits = [];

if ($isPost) {
    $sessionCsrf = $_SESSION['csrf'] ?? null;
    $postedCsrf = $_POST['csrf'] ?? null;
    if (!is_string($sessionCsrf) || $sessionCsrf === '' || !is_string($postedCsrf) || !hash_equals($sessionCsrf, $postedCsrf)) {
        abort_request(403, '表單已失效，請重新整理。');
    }

    $rawFormAction = $_POST['form_action'] ?? null;
    if ($rawFormAction === null || $rawFormAction === '') {
        // Backward compatibility: omit form_action => update_inventory.
        $formAction = 'update_inventory';
    } elseif (is_string($rawFormAction)) {
        $formAction = trim($rawFormAction);
    } else {
        $formAction = '';
    }

    if ($formAction === 'update_inventory') {
        $rawQuantities = $_POST['quantities'] ?? null;
        if (!is_array($rawQuantities) || $rawQuantities === []) {
            $error = '請提供有效的物品庫存數量資料。';
        } else {
            $cleanQuantities = [];
            foreach ($rawQuantities as $rawItemId => $rawQty) {
                if (is_int($rawQty) || is_string($rawQty)) {
                    $submittedQuantities[(string) $rawItemId] = is_string($rawQty) ? trim($rawQty) : (string) $rawQty;
                }
            }

            foreach ($rawQuantities as $rawItemId => $rawQty) {
                $parsedItemId = borrow_parse_positive_int($rawItemId);
                if ($parsedItemId === null) {
                    $error = '無效的物品編號。';
                    break;
                }
                if (isset($cleanQuantities[$parsedItemId])) {
                    $error = '不可重複更新相同物品。';
                    break;
                }
                if (!is_int($rawQty) && !is_string($rawQty)) {
                    $error = '物品庫存數量格式無效，請輸入非負整數。';
                    break;
                }
                $cleanQuantities[$parsedItemId] = is_string($rawQty) ? trim($rawQty) : $rawQty;
            }

            if ($error === '') {
                $result = null;
                try {
                    // Reuse the existing transactional inventory validator & updater.
                    $result = borrow_update_item_quantities($cleanQuantities);
                } catch (Throwable $e) {
                    $error = '物品庫存更新失敗，請稍後再試。';
                }

                if ($result !== null) {
                    if ($result['ok']) {
                        go(borrow_url('admin_items', ['updated' => '1']));
                    }
                    $error = $result['error'] ?? '物品庫存更新失敗，請稍後再試。';
                }
            }
        }
    } elseif ($formAction === 'update_limits') {
        $rawLimits = $_POST['limits'] ?? null;
        if (!is_array($rawLimits) || $rawLimits === []) {
            $limitsError = '請提供有效的各教室物品借用上限資料。';
        } else {
            foreach ($rawLimits as $rawClassroomId => $rawItemMap) {
                if (!is_array($rawItemMap)) {
                    continue;
                }
                foreach ($rawItemMap as $rawItemId => $rawQty) {
                    if (is_int($rawQty) || is_string($rawQty)) {
                        $submittedLimits[(string) $rawClassroomId][(string) $rawItemId] = is_string($rawQty)
                            ? trim($rawQty)
                            : (string) $rawQty;
                    }
                }
            }

            $cleanLimits = [];
            foreach ($rawLimits as $rawClassroomId => $rawItemMap) {
                $parsedClassroomId = borrow_parse_positive_int($rawClassroomId);
                if ($parsedClassroomId === null) {
                    $limitsError = '無效的教室編號。';
                    break;
                }
                if (isset($cleanLimits[$parsedClassroomId])) {
                    $limitsError = '不可重複更新相同教室的借用上限。';
                    break;
                }
                if (!is_array($rawItemMap) || $rawItemMap === []) {
                    $limitsError = '教室借用上限資料格式無效。';
                    break;
                }

                $cleanItemLimits = [];
                foreach ($rawItemMap as $rawItemId => $rawQty) {
                    $parsedItemId = borrow_parse_positive_int($rawItemId);
                    if ($parsedItemId === null) {
                        $limitsError = '無效的物品編號。';
                        break 2;
                    }
                    if (array_key_exists($parsedItemId, $cleanItemLimits)) {
                        $limitsError = '不可重複更新相同教室與物品的借用上限。';
                        break 2;
                    }
                    if (!is_int($rawQty) && !is_string($rawQty)) {
                        $limitsError = '教室借用上限格式無效，請輸入非負整數。';
                        break 2;
                    }
                    $cleanItemLimits[$parsedItemId] = is_string($rawQty) ? trim($rawQty) : $rawQty;
                }

                $cleanLimits[$parsedClassroomId] = $cleanItemLimits;
            }

            if ($limitsError === '') {
                $result = null;
                try {
                    $result = borrow_save_classroom_item_limits($cleanLimits);
                } catch (Throwable $e) {
                    $limitsError = '教室借用上限更新失敗，請稍後再試。';
                }

                if ($result !== null) {
                    if ($result['ok']) {
                        go(borrow_url('admin_items', ['limits_updated' => '1']));
                    }
                    $limitsError = $result['error'] ?? '教室借用上限更新失敗，請稍後再試。';
                }
            }
        }
    } else {
        $error = '無效的表單操作。';
    }
}

$successMessage = '';
if (!$isPost && is_string($_GET['updated'] ?? null) && $_GET['updated'] === '1') {
    $successMessage = '物品庫存數量已成功更新。';
}

$limitsSuccessMessage = '';
if (!$isPost && is_string($_GET['limits_updated'] ?? null) && $_GET['limits_updated'] === '1') {
    $limitsSuccessMessage = '各教室物品借用上限已成功更新。';
}

$items = borrow_all_items();
$classrooms = borrow_all_classrooms();
$configuredLimits = borrow_all_classroom_item_limits();

borrow_render_header($view, $isAdmin);
?>

<section class="panel">
    <h2>物品庫存管理</h2>
    <p>檢視與更新各項借用物品的全系統總庫存數量。為確保預約與領還資料正確，總庫存數量不可低於目前進行中預約（含已借出）所需數量。</p>

    <?php if ($successMessage !== ''): ?>
        <p class="notice" role="status"><?= e($successMessage) ?></p>
    <?php endif ?>

    <?php if ($error !== ''): ?>
        <p class="notice error" role="alert"><?= e($error) ?></p>
    <?php endif ?>

    <?php if ($items === []): ?>
        <p class="notice">目前資料庫中尚無任何可管理的借用物品資料。</p>
    <?php else: ?>
        <form method="post" action="<?= e(borrow_url('admin_items')) ?>" class="fields">
            <?= csrf_field() ?>
            <input type="hidden" name="form_action" value="update_inventory">

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>品項名稱</th>
                            <th style="width:8rem;">總庫存數量</th>
                            <th style="width:8rem;">目前可用數量</th>
                            <th style="width:10rem;">更新總庫存</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($items as $item):
                            $itemId = (int) ($item['id'] ?? 0);
                            $itemName = is_string($item['name'] ?? null) ? trim($item['name']) : '';
                            $itemNameDisplay = $itemName !== '' ? $itemName : '未知物品';
                            $totalQuantity = max(0, (int) ($item['total_quantity'] ?? 0));
                            $minRequired = $itemId > 0 ? borrow_active_item_demand($itemId) : 0;
                            $unreturnedActive = $itemId > 0 ? borrow_unreturned_active_item_quantity($itemId) : 0;
                            $availableQuantity = max(0, $totalQuantity - $unreturnedActive);
                            $inputValue = $submittedQuantities[(string) $itemId] ?? (string) $totalQuantity;
                        ?>
                            <tr>
                                <td>
                                    <label for="inventory-qty-<?= e($itemId) ?>" style="display:inline;cursor:pointer;">
                                        <?= e($itemNameDisplay) ?>
                                    </label>
                                </td>
                                <td><?= e($totalQuantity) ?></td>
                                <td><?= e($availableQuantity) ?></td>
                                <td>
                                    <input type="number"
                                           id="inventory-qty-<?= e($itemId) ?>"
                                           name="quantities[<?= e($itemId) ?>]"
                                           aria-label="<?= e($itemNameDisplay) ?> 總庫存數量"
                                           min="<?= e($minRequired) ?>"
                                           step="1"
                                           required
                                           value="<?= e($inputValue) ?>">
                                </td>
                            </tr>
                        <?php endforeach ?>
                    </tbody>
                </table>
            </div>

            <div class="actions">
                <button type="submit">儲存庫存變更</button>
            </div>
        </form>
    <?php endif ?>
</section>

<section class="panel">
    <h2>各教室物品借用上限設定</h2>
    <p>此處設定為各教室單筆預約可申請的物品數量上限，不代表該教室內的實體庫存；實際可借數量仍受全系統總庫存與時段可用量限制。留空表示沿用全系統總庫存，不設個別教室上限；設為 0 表示該教室不開放借用該物品。</p>

    <?php if ($limitsSuccessMessage !== ''): ?>
        <p class="notice" role="status"><?= e($limitsSuccessMessage) ?></p>
    <?php endif ?>

    <?php if ($limitsError !== ''): ?>
        <p class="notice error" role="alert"><?= e($limitsError) ?></p>
    <?php endif ?>

    <?php if ($classrooms === [] || $items === []): ?>
        <p class="notice">目前資料庫中尚無教室或可借用物品資料，無法設定教室借用上限。</p>
    <?php else: ?>
        <form method="post" action="<?= e(borrow_url('admin_items')) ?>" class="fields">
            <?= csrf_field() ?>
            <input type="hidden" name="form_action" value="update_limits">

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th style="min-width:11rem;">教室</th>
                            <?php foreach ($items as $item):
                                $itemName = is_string($item['name'] ?? null) ? trim($item['name']) : '';
                                $itemNameDisplay = $itemName !== '' ? $itemName : '未知物品';
                                $totalQuantity = max(0, (int) ($item['total_quantity'] ?? 0));
                            ?>
                                <th style="min-width:7.5rem;">
                                    <?= e($itemNameDisplay) ?>
                                    <div style="font-size:.8rem;font-weight:400;color:var(--muted);">總庫存：<?= e($totalQuantity) ?></div>
                                </th>
                            <?php endforeach ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($classrooms as $classroom):
                            $classroomId = (int) ($classroom['id'] ?? 0);
                            $classroomCode = is_string($classroom['code'] ?? null) ? trim($classroom['code']) : '';
                            $classroomName = is_string($classroom['name'] ?? null) ? trim($classroom['name']) : '';
                            if ($classroomCode !== '' && $classroomName !== '') {
                                $classroomDisplay = $classroomCode . ' — ' . $classroomName;
                            } elseif ($classroomCode !== '') {
                                $classroomDisplay = $classroomCode;
                            } elseif ($classroomName !== '') {
                                $classroomDisplay = $classroomName;
                            } else {
                                $classroomDisplay = '未知教室';
                            }
                        ?>
                            <tr>
                                <th scope="row"><?= e($classroomDisplay) ?></th>
                                <?php foreach ($items as $item):
                                    $itemId = (int) ($item['id'] ?? 0);
                                    $itemName = is_string($item['name'] ?? null) ? trim($item['name']) : '';
                                    $itemNameDisplay = $itemName !== '' ? $itemName : '未知物品';
                                    $totalQuantity = max(0, (int) ($item['total_quantity'] ?? 0));
                                    $hasConfigured = isset($configuredLimits[$classroomId])
                                        && array_key_exists($itemId, $configuredLimits[$classroomId]);
                                    $configuredLimit = $hasConfigured
                                        ? $configuredLimits[$classroomId][$itemId]
                                        : null;
                                    $limitInputValue = $submittedLimits[(string) $classroomId][(string) $itemId]
                                        ?? ($hasConfigured ? (string) $configuredLimit : '');
                                ?>
                                    <td>
                                        <input type="number"
                                               id="classroom-limit-<?= e($classroomId) ?>-<?= e($itemId) ?>"
                                               name="limits[<?= e($classroomId) ?>][<?= e($itemId) ?>]"
                                               aria-label="<?= e($classroomDisplay . ' ' . $itemNameDisplay . ' 借用上限') ?>"
                                               min="0"
                                               step="1"
                                               placeholder="<?= e($totalQuantity) ?>"
                                               value="<?= e($limitInputValue) ?>"
                                               style="width:5.5rem;">
                                        <?php if (!$hasConfigured): ?>
                                            <div style="font-size:.75rem;color:var(--muted);">預設（同總庫存 <?= e($totalQuantity) ?>）</div>
                                        <?php elseif ($configuredLimit === 0): ?>
                                            <div style="font-size:.75rem;color:#8b300d;">0（不開放）</div>
                                        <?php else: ?>
                                            <div style="font-size:.75rem;color:var(--muted);">已設定上限</div>
                                        <?php endif ?>
                                    </td>
                                <?php endforeach ?>
                            </tr>
                        <?php endforeach ?>
                    </tbody>
                </table>
            </div>

            <div class="actions">
                <button type="submit">儲存教室借用上限</button>
            </div>
        </form>
    <?php endif ?>
</section>
