# 三人整合規格

大家共用同一個專案與 `database/schema.sql`。各自開發自己的模組並留下 commit。先以需求簡報的基本整合版為準，請勿提交本機 SQLite 或本機設定。

| 模組 | 網頁路徑 | 程式目錄 | 本輪狀態 |
| --- | --- | --- | --- |
| 管院空間查詢 | `/?page=spaces` | `modules/spaces/` | 公開教室列表和資料接點 |
| 空間／物品預約借用 | `/?page=borrow` | `modules/borrow/` | 已接共用登入，流程由模組 2 負責 |
| 志願排課 | `/?page=schedule` | `modules/schedule/` | 老師和管理員操作、週曆、衝突清單 |

## 共用登入與權限

`public/index.php` 負責路由、Session 和 POST 的 CSRF 檢查。要加子頁時可先在自己的入口依固定動作切換，新增全站路由時請與框架維護者協調。

- `current_user()` 回傳 `id`、`name`、`email`、`role`，訪客回傳 `null`。
- `require_user()` 要求登入。需要限定權限時用 `require_user(['admin'])` 或傳入允許的角色陣列。
- 每個 POST 表單放 `<?= csrf_field() ?>`。以 `query($sql, $params)` 綁定 SQL 參數，HTML 顯示值使用 `e()`。
- 帳號角色是 `teacher`、`admin`、`borrower`。註冊可選老師或借用者，管理員審核後才能登入。借用入口暫時允許三種已核准角色。排課週曆允許已登入者查看，老師可編輯及拖移自己的課程，管理員可調整全體課程並查閱衝突。
- 空間查詢公開。模組 1 的教室增刪改需檢查管理員權限，教室已有課程參照時，刪除會受外鍵限制，停用規則待訂。

## 正式共用資料表

| 表 | 關鍵欄位 |
| --- | --- |
| `users` | `id` 主鍵、`name`、`email` 唯一、`password_hash`、`role`、`status` |
| `classrooms` | `id` 主鍵、`code` 唯一、`name`、`capacity` |
| `courses` | `id` 主鍵、`user_id` 對應老師、`classroom_id` 對應希望的教室、`title`、`booking_date`、`start_time`、`end_time` |

借用日後也用 `user_id`、`classroom_id` 引用共用主鍵。畫面用 `classrooms.code` 顯示編號。日期用 `YYYY-MM-DD`，時間用 24 小時 `HH:mm`，以台北時間和同日起訖為準。時段以開始含、結束不含計算，10:00 結束接 10:00 開始無重疊。排課限 08:00–22:00。同一位老師且課名相同的課程，以 `courses.user_id` 與 `courses.title` 歸組。單堂調整後設為 `series_override = 1`，整批修改會略過該堂。同教室或同老師重疊都會拒絕新增、修改及拖移。已存在的衝突會保留在管理員清單供調整。

## 模組 2 草案

| 草案表 | 欄位 |
| --- | --- |
| `reservations` | `id`、`user_id`、`classroom_id`、`booking_date`、`start_time`、`end_time`、`status`、`reviewed_by`、`reviewed_at`、`review_note` |
| `items` | `id`、`name`、`total_quantity` |
| `reservation_items` | `reservation_id`、`item_id`、`quantity` |
| `loan_logs` | `id`、`reservation_id`、`item_id`、`action`、`quantity`、`handled_by`、`handled_at`、`note`。鑰匙是否列為物品待確認 |

審核狀態暫擬待審核、通過、退件。領用與歸還由管理員寫入紀錄。預約列表以教室與週起訖篩選。草案尚未加入正式 schema。

## 待三人決定

- 借用者資格與帳號審核標準。老師、管理員是否也能以自身帳號申請借用。
- 借用可用時段、提前多久申請、取消規則、個別物品數量與是否支援分次領還。
- 目前排課把希望的教室當作衝突比對的教室。是否另設確認教室、排課審核或公開範圍。
- 是否做完整整合。若做，先定義哪些預約狀態占用教室，以及排課和借用衝突時由哪方處理。
- 模組 1 的教室管理、360 全景、平面圖和照片來源由模組負責人補上。

## 組員如何啟動與提修改

Windows 安裝 PHP 8.3+，在專案根目錄執行 `powershell -NoProfile -ExecutionPolicy Bypass -File .\run.ps1 -Demo`，再以同一指令拿掉 `-Demo` 啟動，開啟 `http://127.0.0.1:8000/`。展示時使用正式教室，例如管112／管115，帳號為 `admin@example.test`、`teacher@example.test`、`teacher2@example.test`、`borrower@example.test`，密碼皆為 `DemoSpace2026!`。

需要新增或修改欄位時，請把用途、型別、可否為空、預設值、外鍵、受影響功能及範例資料貼給 schema 維護者。由維護者更新正式 schema，並在需要時附上能保留既有資料的 migration。
