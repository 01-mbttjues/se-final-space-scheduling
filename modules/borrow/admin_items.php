<?php
if (
    !isset($user, $isAdmin, $view, $isPost)
    || !is_array($user)
    || !function_exists('borrow_all_items')
    || !function_exists('borrow_update_item_quantities')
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
$submittedQuantities = [];

if ($isPost) {
    $sessionCsrf = $_SESSION['csrf'] ?? null;
    $postedCsrf = $_POST['csrf'] ?? null;
    if (!is_string($sessionCsrf) || $sessionCsrf === '' || !is_string($postedCsrf) || !hash_equals($sessionCsrf, $postedCsrf)) {
        abort_request(403, '表單已失效，請重新整理。');
    }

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
            // Reuse the existing transactional inventory validator & updater.
            $result = borrow_update_item_quantities($cleanQuantities);
            if ($result['ok']) {
                go(borrow_url('admin_items', ['updated' => '1']));
            }
            $error = $result['error'] ?? '物品庫存更新失敗，請稍後再試。';
        }
    }
}

$successMessage = '';
if (!$isPost && is_string($_GET['updated'] ?? null) && $_GET['updated'] === '1') {
    $successMessage = '物品庫存數量已成功更新。';
}

$items = borrow_all_items();

borrow_render_header($view, $isAdmin);
?>

<section class="panel">
    <h2>物品庫存管理</h2>
    <p>檢視與更新各項借用物品的總庫存數量。為確保預約與領還資料正確，總庫存數量不可低於目前進行中預約（含已借出）所需數量。</p>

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
