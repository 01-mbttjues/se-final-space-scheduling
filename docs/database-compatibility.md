# 資料庫結構相容說明

目前網站預設使用 `storage/ncnu-compatible.sqlite`。原本 `storage/ncnu.sqlite` 保留不變，不再作為網站預設資料庫。此次轉換前後原檔 SHA-256 相同。

## 固定結構

`server/schema.sql` 完整保留指定的 `users`、`classrooms`、`courses` 三張表及兩個時間索引；欄位、正容量限制、角色、審核狀態與外鍵均不變。

| 原資料 | 相容結構 |
| --- | --- |
| 帳號 `account` | `users.email`，不區分大小寫且唯一 |
| 密碼 `password` | `users.password_hash`，保留原雜湊，不重設密碼 |
| 個人資料名稱／角色 | `users.name`／`users.role` |
| 一般教職員／學生 | `teacher`／`borrower` |
| 空間編號（例如 `260`、`B11`） | `classrooms.code`；數字 `id` 專供外鍵關聯 |
| 名稱／有效容量 | `classrooms.name`／`classrooms.capacity` |
| 課程 | `courses`，依 `users.id`、`classrooms.id` 關聯 |

網站以共用表的名稱、容量與帳號狀態為準。教室更新使用 UPSERT，保留數字主鍵。已有課程的教室不能刪除或清除容量，避免破壞既有課程。外部程式修改 `classrooms` 時，輔助觸發器會更新網站版本，過期頁面儲存時須重新整理。

## 輔助資料

原網站的照片、全景、設備、熱區、樓層及來源資訊保留於 `rooms`；個人額外欄位保存於 `user_details`。`floorplans`、`logs`、`metadata`、`space_sources` 也保留。輔助定義在 `server/extensions.sql`，不向三張共用表增加欄位。

101 筆空間完整保留，其中 42 筆有正整數容量，建立於 `classrooms`。另外 59 筆容量未知，僅保留於輔助資料，網站仍顯示；管理員填入正整數容量後才會建立 `classrooms` 紀錄。這些空間在補齊前不能被 `courses.classroom_id` 引用。

兩篇無房號的同名研究室仍分開保存；範圍型研究室不拆成虛構房號。此修改處理資料結構與既有網站功能相容，沒有新增課程預約操作畫面。

## 帳號審核

舊帳號遷移為 `approved`，維持原本使用權限。新註冊預設 `pending`，無法自行指定管理員角色或核准狀態。`pending`／`rejected` 帳號不能登入；已登入後若撤銷核准，也會失去權限。

在伺服器上核准帳號：

```powershell
.\runtime\php\php.exe server/set-user-status.php s12345678@mail1.ncnu.edu.tw approved
```

最後一個已核准管理員不能透過此指令停用。可用狀態為 `pending`、`approved`、`rejected`。

## 轉換與連線

轉換指令只讀舊資料，必須輸出到尚不存在的新檔案，不覆寫現有資料庫：

```powershell
python -B -X utf8 server/migrate-compatible.py --source storage/ncnu.sqlite --target storage/new-compatible.sqlite
```

如需連接其他符合固定結構的 SQLite，在啟動伺服器前設定：

```powershell
$env:NCNU_DB_FILE = 'D:\路徑\compatible.sqlite'
.\start-ncnu-server.bat
```

若連線的資料庫只有三張共用表，網站會建立必要輔助表。已有教室時不加入原始種子空間。共用表未提供的樓層與設備不會捏造；須透過網站補充。外部寫入程式也應啟用 `PRAGMA foreign_keys=ON`。

資料匯入指令 `merge-space-data.py` 預設使用相容資料庫，並遵循 `NCNU_DB_FILE`／`NCNU_DATA_DIR`。可用 `--database` 明確指定其他檔案。

## 驗證

```powershell
python -B -X utf8 tests/compatibility_test.py
python tests/integration.py --php .\runtime\php\php.exe
python -B -X utf8 tests/space_merge_test.py
node tests/store.test.cjs
```

驗證涵蓋結構與索引一致、來源檔不變、遷移不覆寫、外鍵與容量限制、角色及審核狀態、課程關聯保留、重複匯入、版本衝突，以及原有登入與網站資料功能。
