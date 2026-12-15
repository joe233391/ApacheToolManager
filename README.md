# ApacheToolManager

放在 Apache 上的網頁工具入口頁（WEB Tools）。單一 PHP 檔案，會自動掃描同一層的子資料夾，把每個工具列成卡片。

## 安裝

把 `index.php` 放到工具資料夾的根目錄，和各工具的子資料夾同一層：

```
/var/www/html/tools/
├── index.php        ← 放這裡
├── json-fmt/
├── img-compress/
└── ...
```

需要 Apache 有啟用 PHP。若 Apache 先開 `index.html`，在 `.htaccess` 加上 `DirectoryIndex index.php index.html`。

修改模式的內容會存在同一層的 `.htportal-data.json`，Apache 執行身分需要能寫入它：

```bash
sudo touch /var/www/html/tools/.htportal-data.json
```

```bash
sudo chown www-data /var/www/html/tools/.htportal-data.json
```

檔名以 `.ht` 開頭，Apache 預設會拒絕外部直接下載。

## 功能

- 自動列出子資料夾；名稱與說明取自 `index.html` 的 `<title>`、`<meta name="description">`，或子資料夾內的 `tool.json`
- 搜尋（`/` 聚焦、Enter 開啟第一個）、標籤篩選、排序、釘選
- 工具一律在新分頁開啟
- **修改模式**（標題旁的按鈕）：
  - 修改工具的名稱、說明、標籤、註解
  - 新增放在其他資料夾或其他主機的連結
  - 新增、改名、刪除區塊，拖拉卡片與區塊排序，自動儲存

### tool.json（選用）

```json
{ "name": "圖片壓縮", "desc": "批次壓縮 PNG/JPG", "tags": ["圖片"], "icon": "🖼️", "hidden": false, "order": 10 }
```

`"hidden": true` 可以不列出這個資料夾。

## 設定

`index.php` 開頭：

- `$EXCLUDE`：不列出的資料夾
- `$PAGE_TITLE`：頁面標題
- `$DATA_FILE`：修改內容的存放位置

## 注意

修改模式沒有密碼，任何能打開頁面的人都能修改。若需要限制，可用 Apache 設定只允許特定 IP 送出 POST。
