# 管理學院空間查詢：PHP 8.3 + SQLite

保留既有 HTML / JavaScript 介面，由 PHP API 提供持久化資料與 Session 登入。所有頁面必須經由 `router.php` 啟動，不能直接開啟 HTML 或使用原本 Python 靜態伺服器。

## 啟動

### 本機快速開啟

在專案目錄開啟 PowerShell，執行：

```powershell
.\start-ncnu-server.bat
```

保留此終端機執行服務，再於另一個 PowerShell 視窗開啟網站：

```powershell
Start-Process 'http://127.0.0.1:5500'
```

在服務終端機按 `Ctrl+C` 可停止服務。

## 專案導覽

| 路徑 | 用途 |
| --- | --- |
| `/?page=spaces` | 空間查詢入口，由 `modules/spaces/` 提供 |
| `index.html` | 相容舊連結並轉至空間查詢入口 |
| `browse.html`、`floorplan.html`、`classroom.html` | 空間瀏覽、樓層平面圖、教室詳情 |
| `login.html`、`register.html` | 登入與註冊 |
| `admin/index.html` | 管理介面，須以管理員帳號登入 |
| `css/`、`js/`、`images/` | 前端樣式、互動程式與圖片 |
| `router.php` | 網站入口、路由與前端初始資料注入 |
| `modules/spaces/` | 空間查詢模組頁面 |
| `server/` | API、資料庫初始化、種子資料與管理指令 |
| `storage/` | 正式 SQLite 資料與持久化內容，備份時須保留 |
| `runtime/php/` | 本機 PHP 執行環境 |
| `tests/` | Python 整合測試與 JavaScript 資料儲存測試 |
| `start-ncnu-server.bat` | 本機啟動指令 |

`assets/source-svg/` 保存與網站版本不同的原始 SVG，正式網站使用 `images/` 的素材。已移除未引用的舊版程式、診斷報告、原始碼匯出檔、`.bak` 備份與已解壓的 PHP 壓縮包；刪除清單、大小與 SHA-256 記錄在 `docs/cleanup-manifest.json`。`storage/` 的正式資料、資料庫備份及匯入報告均保留。

## 環境與初次設定

本工作目錄已備妥官方 PHP **8.3.37** 於 `runtime/php`，並啟用 PDO SQLite；啟動批次檔會優先使用它，不影響原有 XAMPP。此目錄不納入 Git，搬移程式到其他電腦時須自行安裝或攜帶 runtime。

1. 安裝 PHP **8.3.x**，在 `php.ini` 啟用 `extension=pdo_sqlite`。Windows 請將 PHP 目錄加入 PATH（包含 `libsqlite3.dll`）。不需要另裝 SQLite 伺服器或 Composer 套件。
2. 使用 `php -v` 和 `php -m` 確認版本及 `pdo_sqlite`。
3. 建立管理員，在 PowerShell 執行（請自行設定強密碼）：

   ```powershell
   $env:NCNU_ADMIN_PASSWORD = '請換成至少12字元的獨立密碼'
   .\runtime\php\php.exe server/create-admin.php admin@mail.ncnu.edu.tw
   Remove-Item Env:NCNU_ADMIN_PASSWORD
   ```

4. 執行 `start-ncnu-server.bat`，或：

   ```powershell
   php -d post_max_size=150M -d memory_limit=512M -S 127.0.0.1:5500 router.php
   ```

5. 開啟 <http://127.0.0.1:5500>。若 PHP 未加入 PATH，可先設定 `$env:PHP_BIN = 'C:\路徑\php.exe'` 再執行批次檔。

## 資料庫

目前使用 `storage/ncnu-compatible.sqlite`，配合指定的 `users`／`classrooms`／`courses` 結構；原本 `storage/ncnu.sqlite` 已保留且未修改。101 筆空間完整保留，其中 42 筆有效容量教室進入 `classrooms`，59 筆容量未知的空間保留在輔助資料中。結構對應、轉換指令、帳號審核與連線設定請見 [資料庫相容說明](docs/database-compatibility.md)。

### 合併全部空間資料

`全部空間資料.txt` 的 47 篇來源紀錄可透過下列指令合併。先預覽，再寫入：

```powershell
python -X utf8 server/merge-space-data.py
python -X utf8 server/merge-space-data.py --apply
```

合併以明確房號為準，補齊原始佔位欄位，保留管理員已修改的值、照片、全景與熱區。正式寫入前使用 SQLite 備份 API 建立 `storage/backups/before-space-merge-*.sqlite`，結果記錄於 `storage/space-merge-*.json`；重複匯入不新增重複空間。所有來源原文存於 `space_sources`，公告不列為教室。兩篇同名研究室以文章編號區分，房號不明者不猜測配對；教師研究室範圍維持一筆範圍紀錄，不展開成虛構房間。

此次來源與原始 87 筆空間合併後為 101 筆：補齊 31 筆、新增 14 筆。包含教育學院與地下室；地下室樓層值為 `-1`，教育學院以 `EDU-` 識別碼區分。新增空間尚無平面圖座標。新電腦初始化後也需執行此合併指令，原始種子檔仍保留為平面圖資料基準。

合併驗證：`python -X utf8 tests/space_merge_test.py`。

全新環境第一次啟動自動建立 `storage/ncnu-compatible.sqlite`，由 `server/rooms.seed.json` 匯入原有教室與熱區資料，後續啟動不會覆蓋資料。

原始空間共 87 筆：2 樓 24 筆、3 樓 30 筆、4 樓 33 筆。編號、名稱、樓層、類型、容量、說明、設備、照片、全景、座標與熱區綁定均儲存在 `rooms.data` JSON 欄位。未提供的容量／設備等仍保留原始未知或空白值；1 樓與 5 樓沒有原始空間清單，不建立虛構資料。前端 `classroom-data.js` 只讀取 PHP 注入的 SQLite 資料，不再包含另一份寫死的空間清單。

需要補回原始清單缺少的空間時，可手動執行以下指令；已存在的編號會保留管理員編輯內容。此指令也會補回曾刪除的原始空間，因此不會在一般啟動時自動執行：

```powershell
.\runtime\php\php.exe server/import-spaces.php
```

| 資料表 | 內容 |
| --- | --- |
| users | 數字 ID、姓名、email、password_hash、角色與審核狀態 |
| classrooms | 數字 ID、空間代碼、名稱與正整數容量 |
| courses | 使用者、教室、課程名稱、日期與起迄時間 |
| user_details | 其他個人資料、個資同意紀錄 |
| rooms | 空間補充資料、設備、照片／全景路徑與自訂熱區；包含容量未知的空間 |
| floorplans | 各樓層自訂平面圖、刪除狀態與版本 |
| logs | 伺服器產生的操作人員、時間與異動紀錄 |
| metadata | 教室資料版本，避免同時編輯互相覆蓋 |

教室、批次匯入與平面圖變更使用資料庫交易；權限及 CSRF 由伺服器檢查。一般註冊按身分取得 teacher／borrower 角色，預設 pending，須由管理員核准。原本 `Demo1234` 測試登入已移除，本站帳號未串接學校 SSO，也未進行信箱所有權驗證。

舊瀏覽器 localStorage / IndexedDB 的個人修改不會自動匯入。初始資料來自專案原始教室清單；若需保留舊資料，請先從舊系統備份並透過管理介面重新匯入，平面圖需重新上傳。

停止伺服器後，備份整個 `storage` 目錄即可。可透過 `NCNU_DATA_DIR` 指定其他資料目錄；PHP 必須有寫入權限。請勿刪除資料庫來更新程式。路由器只提供前台頁面和靜態資源，禁止直接下載資料庫與後端原始碼。

現有教室／登入介面採同步呼叫，本次保留同步 API 相容層；大量資料寫入時可能短暫阻塞畫面。平面圖上傳使用非同步請求。其他使用者的教室修改於重新整理後顯示；過期版本寫入會被拒絕。

此啟動方式適用本機開發與期末展示。若部署至 Apache / Nginx，必須將請求導向 `router.php` 並保護 `server`、`storage`、測試及設定檔；不要直接公開整個專案目錄。

## 驗證

```powershell
python tests/integration.py --php .\runtime\php\php.exe
node tests/store.test.cjs
```

測試使用獨立暫存資料庫，不修改正式資料。涵蓋初始化、註冊、登入、權限、CSRF、教室儲存與衝突、平面圖、登出及重新啟動後持久性。

PHP SQLite 安裝參考：[PHP 官方 PDO_SQLITE 文件](https://www.php.net/pdo-sqlite)。
