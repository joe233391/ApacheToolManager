<?php
/**
 * 工具入口頁：自動掃描同一層的子資料夾，列出每個工具。
 *
 * 每個子資料夾的資訊來源（後面的蓋過前面的）：
 *   1. 資料夾名稱
 *   2. 子資料夾 index.html / index.php 的 <title> 與 <meta name="description">
 *   3. 子資料夾裡的 tool.json（選用）：
 *      { "name": "圖片壓縮", "desc": "批次壓縮 PNG/JPG", "tags": ["圖片"], "icon": "🖼️", "hidden": false, "order": 10 }
 *   4. 在修改模式中改的名稱、說明、標籤、註解（存在 $DATA_FILE）
 *
 * 另外可以在修改模式按「＋ 新增連結」，加入放在別的資料夾或別台主機的工具。
 *
 * 修改模式：按標題旁的「修改模式」按鈕進入。
 * 修改模式可以：編輯工具資訊、新增額外連結、新增/改名/刪除區塊、拖拉工具與區塊排序。
 */

// ---- 設定 ----
$EXCLUDE     = ['assets', 'cgi-bin'];   // 不想列出的資料夾名稱
$PAGE_TITLE  = 'WEB Tools';
// 修改內容的存放位置。檔名以 .ht 開頭，Apache 預設會拒絕外部直接下載。
// Apache 執行身分（如 www-data）需要能寫入此檔案或它所在的資料夾。
$DATA_FILE   = __DIR__ . '/.htportal-data.json';
// --------------

const UNSORTED = '_unsorted';

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function read_html_meta($file) {
    $html = @file_get_contents($file, false, null, 0, 65536); // 只讀前 64KB
    if ($html === false) return [];
    $meta = [];
    if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $m)) {
        $meta['name'] = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES, 'UTF-8'));
    }
    if (preg_match('/<meta\s+[^>]*name=["\']description["\'][^>]*>/i', $html, $m)
        && preg_match('/content=["\']([^"\']*)["\']/i', $m[0], $c)) {
        $meta['desc'] = trim(html_entity_decode($c[1], ENT_QUOTES, 'UTF-8'));
    }
    return $meta;
}

// 資料格式：
// { "tools":    { "<資料夾>": {name, desc, note, tags} },
//   "links":    { "<id>": {name, url, desc, note, tags, created} },      ← 額外新增的連結
//   "sections": [ {id, title, items:["<資料夾>" 或 "link:<id>", ...]} ] }
function normalize_data($d) {
    if (!is_array($d)) $d = [];
    if (!isset($d['tools']) && !isset($d['sections'])) $d = ['tools' => $d]; // 舊版格式
    return [
        'tools'    => is_array($d['tools'] ?? null) ? $d['tools'] : [],
        'links'    => is_array($d['links'] ?? null) ? $d['links'] : [],
        'sections' => is_array($d['sections'] ?? null) ? array_values($d['sections']) : [],
    ];
}

function load_data($file) {
    return normalize_data(is_file($file) ? json_decode(@file_get_contents($file), true) : []);
}

function json_out($code, $arr) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($arr, JSON_UNESCAPED_UNICODE);
    exit;
}

function clean_str($s, $max) {
    $s = trim(str_replace("\r", '', is_scalar($s) ? (string)$s : ''));
    return mb_substr($s, 0, $max);
}

function valid_dir($dir) {
    global $EXCLUDE;
    $dir = (string)$dir;
    return $dir !== '' && $dir[0] !== '.' && basename($dir) === $dir
        && is_dir(__DIR__ . '/' . $dir) && !in_array($dir, $EXCLUDE, true);
}

// 區塊裡的項目：工具資料夾名稱，或 "link:<id>"
function valid_item($key, $data) {
    if (!is_string($key)) return false;
    if (strncmp($key, 'link:', 5) === 0) return is_array($data['links'][substr($key, 5)] ?? null);
    return valid_dir($key);
}

function clean_url($url) {
    $url = clean_str($url, 2000);
    if ($url === '' || preg_match('/\s/', $url)) return null;
    // 只允許 http(s) 或站內路徑（/xxx、../xxx、xxx/），擋掉 javascript: 之類
    if (preg_match('/^[a-z][a-z0-9+.\-]*:/i', $url) && !preg_match('#^https?://#i', $url)) return null;
    return $url;
}

function clean_tags($s) {
    $tags = preg_split('/[,，]/u', clean_str($s, 1000));
    $tags = array_values(array_unique(array_filter(array_map(fn($t) => clean_str($t, 30), $tags), 'strlen')));
    return array_slice($tags, 0, 20);
}

// 鎖住檔案 → 讀出 → 修改 → 寫回
function update_data($file, callable $fn) {
    $fp = @fopen($file, 'c+');
    if (!$fp) json_out(500, ['error' => '無法寫入 ' . basename($file) . '，請確認 Apache 對工具資料夾有寫入權限']);
    flock($fp, LOCK_EX);
    $data = normalize_data(json_decode(stream_get_contents($fp), true));
    $data = $fn($data);
    if (!$data['links']) $data['links'] = new stdClass();   // 空的時候存成 {} 而不是 []
    if (!$data['tools']) $data['tools'] = new stdClass();
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
}

// ---- 修改模式送來的儲存請求 ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $in = json_decode(file_get_contents('php://input'), true);
    if (!is_array($in)) json_out(400, ['error' => '資料格式錯誤']);
    $action = $in['action'] ?? '';

    if ($action === 'save_tool' || $action === 'reset_tool') {
        $dir = (string)($in['dir'] ?? '');
        if (!valid_dir($dir)) json_out(400, ['error' => '找不到這個工具資料夾']);
        update_data($DATA_FILE, function ($data) use ($in, $dir, $action) {
            if ($action === 'reset_tool') { unset($data['tools'][$dir]); return $data; }
            $entry = [
                'name' => clean_str($in['name'] ?? '', 100),
                'desc' => clean_str($in['desc'] ?? '', 300),
                'note' => clean_str($in['note'] ?? '', 5000),
                'tags' => clean_tags($in['tags'] ?? ''),
            ];
            // 空白的名稱 / 說明不覆蓋，沿用原本來源
            if ($entry['name'] === '') unset($entry['name']);
            if ($entry['desc'] === '') unset($entry['desc']);
            $entry['updated'] = date('c');
            $data['tools'][$dir] = $entry;
            return $data;
        });
        json_out(200, ['ok' => true]);
    }

    if ($action === 'save_link') {
        $name = clean_str($in['name'] ?? '', 100);
        $url  = clean_url($in['url'] ?? '');
        if ($name === '') json_out(400, ['error' => '請填寫名稱']);
        if ($url === null) json_out(400, ['error' => '網址格式不正確（需為 http://、https:// 或站內路徑如 /other/tool/）']);
        $id = (string)($in['id'] ?? '');
        if ($id !== '' && !preg_match('/^[a-f0-9]{8}$/', $id)) json_out(400, ['error' => '連結不存在']);
        update_data($DATA_FILE, function ($data) use ($in, $name, $url, &$id) {
            $old = [];
            if ($id === '') {
                $id = bin2hex(random_bytes(4));
            } else {
                if (!is_array($data['links'][$id] ?? null)) json_out(400, ['error' => '連結不存在']);
                $old = $data['links'][$id];
            }
            $data['links'][$id] = [
                'name' => $name,
                'url'  => $url,
                'desc' => clean_str($in['desc'] ?? '', 300),
                'note' => clean_str($in['note'] ?? '', 5000),
                'tags' => clean_tags($in['tags'] ?? ''),
                'created' => $old['created'] ?? time(),
                'updated' => date('c'),
            ];
            return $data;
        });
        json_out(200, ['ok' => true, 'id' => $id]);
    }

    if ($action === 'delete_link') {
        $id = (string)($in['id'] ?? '');
        update_data($DATA_FILE, function ($data) use ($id) {
            unset($data['links'][$id]);
            foreach ($data['sections'] as &$s) {
                if (is_array($s['items'] ?? null)) $s['items'] = array_values(array_diff($s['items'], ["link:$id"]));
            }
            return $data;
        });
        json_out(200, ['ok' => true]);
    }

    if ($action === 'save_layout') {
        update_data($DATA_FILE, function ($data) use ($in) {
            $sections = [];
            $seen = [];
            foreach (array_slice((array)($in['sections'] ?? []), 0, 100) as $s) {
                if (!is_array($s)) continue;
                $id = (string)($s['id'] ?? '');
                if (!preg_match('/^[A-Za-z0-9_-]{1,40}$/', $id) || isset($seen["#$id"])) continue;
                $seen["#$id"] = true;
                $items = [];
                foreach ((array)($s['items'] ?? []) as $key) {
                    if (is_string($key) && !isset($seen[$key]) && valid_item($key, $data)) { $items[] = $key; $seen[$key] = true; }
                }
                $sections[] = ['id' => $id, 'title' => $id === UNSORTED ? '' : clean_str($s['title'] ?? '', 50), 'items' => $items];
            }
            $data['sections'] = $sections;
            return $data;
        });
        json_out(200, ['ok' => true]);
    }

    json_out(400, ['error' => '未知的動作']);
}

// ---- 掃描工具 ----
$data = load_data($DATA_FILE);

$tools = [];
foreach (scandir(__DIR__) as $dir) {
    $path = __DIR__ . '/' . $dir;
    if ($dir[0] === '.' || !is_dir($path) || in_array($dir, $EXCLUDE, true)) continue;

    $info = ['name' => $dir, 'desc' => '', 'note' => '', 'tags' => [], 'icon' => '', 'hidden' => false, 'order' => 1000];
    foreach (['index.html', 'index.htm', 'index.php'] as $idx) {
        if (is_file("$path/$idx")) { $info = array_merge($info, array_filter(read_html_meta("$path/$idx"))); break; }
    }
    if (is_file("$path/tool.json")) {
        $json = json_decode(@file_get_contents("$path/tool.json"), true);
        if (is_array($json)) $info = array_merge($info, $json);
    }
    if (!empty($info['hidden'])) continue;

    $info['orig_name'] = $info['name'];
    $info['orig_desc'] = $info['desc'];
    $info['edited'] = is_array($data['tools'][$dir] ?? null);
    if ($info['edited']) {
        $info = array_merge($info, array_intersect_key($data['tools'][$dir], array_flip(['name', 'desc', 'note', 'tags'])));
    }
    $info['key']   = $dir;
    $info['kind']  = 'dir';
    $info['dir']   = $dir;
    $info['url']   = rawurlencode($dir) . '/';
    $info['mtime'] = filemtime($path);
    $info['tags']  = array_values(array_filter((array)$info['tags'], 'is_string'));
    $tools[$dir] = $info;
}
uasort($tools, fn($a, $b) => [$a['order'], mb_strtolower($a['name'])] <=> [$b['order'], mb_strtolower($b['name'])]);

// 額外新增的連結（放在別的資料夾或別台主機的工具）
foreach ($data['links'] as $id => $l) {
    if (!is_array($l) || !isset($l['url'])) continue;
    $tools["link:$id"] = [
        'key' => "link:$id", 'kind' => 'link', 'id' => (string)$id,
        'name' => (string)($l['name'] ?? $l['url']), 'desc' => (string)($l['desc'] ?? ''), 'note' => (string)($l['note'] ?? ''),
        'tags' => array_values(array_filter((array)($l['tags'] ?? []), 'is_string')), 'icon' => '',
        'url' => (string)$l['url'], 'mtime' => (int)($l['created'] ?? 0),
    ];
}

// ---- 組出區塊 ----
$sections = [];
$placed = [];
foreach ($data['sections'] as $s) {
    if (!is_array($s) || !isset($s['id'])) continue;
    $items = [];
    foreach ((array)($s['items'] ?? []) as $dir) {
        if (is_string($dir) && isset($tools[$dir]) && !isset($placed[$dir])) { $items[] = $dir; $placed[$dir] = true; }
    }
    $sections[] = ['id' => (string)$s['id'], 'title' => (string)($s['title'] ?? ''), 'items' => $items];
}
$unsortedIdx = array_search(UNSORTED, array_column($sections, 'id'), true);
if ($unsortedIdx === false) {
    $sections[] = ['id' => UNSORTED, 'title' => '', 'items' => []];
    $unsortedIdx = count($sections) - 1;
}
foreach ($tools as $dir => $t) {   // 還沒放進任何區塊的工具（例如新增的）→ 未分類
    if (!isset($placed[$dir])) $sections[$unsortedIdx]['items'][] = $dir;
}
$hasUserSections = count($sections) > 1;

$allTags = [];
foreach ($tools as $t) foreach ($t['tags'] as $tag) $allTags[$tag] = true;
ksort($allTags);

function render_card($t, $pos) { ?>
      <a class="card" href="<?= h($t['url']) ?>" target="_blank" rel="noopener"
         data-key="<?= h($t['key']) ?>" data-pos="<?= $pos ?>" data-mtime="<?= (int)$t['mtime'] ?>"
         data-name="<?= h($t['name']) ?>" data-tags="<?= h(implode('|', $t['tags'])) ?>"
         data-info="<?= h(json_encode($t['kind'] === 'link'
             ? ['kind' => 'link', 'id' => $t['id'], 'name' => $t['name'], 'url' => $t['url'], 'desc' => $t['desc'], 'note' => $t['note'], 'tags' => $t['tags']]
             : ['kind' => 'dir', 'name' => $t['name'], 'desc' => $t['desc'], 'note' => $t['note'], 'tags' => $t['tags'],
                'orig_name' => $t['orig_name'], 'orig_desc' => $t['orig_desc'], 'edited' => $t['edited']], JSON_UNESCAPED_UNICODE)) ?>"
         data-search="<?= h(mb_strtolower($t['name'] . ' ' . $t['desc'] . ' ' . $t['note'] . ' ' . ($t['dir'] ?? $t['url']) . ' ' . implode(' ', $t['tags']))) ?>">
        <button class="edit" title="編輯名稱／註解" type="button">✎</button>
        <button class="pin" title="釘選（只存在這個瀏覽器）" type="button">★</button>
        <h3><?= $t['icon'] ? h($t['icon']) . ' ' : '' ?><?= h($t['name']) ?></h3>
        <?php if ($t['desc']): ?><p><?= h($t['desc']) ?></p><?php endif; ?>
        <?php if ($t['note']): ?><div class="note"><?= h($t['note']) ?></div><?php endif; ?>
        <div class="meta">
          <?php foreach ($t['tags'] as $tag): ?><span>#<?= h($tag) ?></span><?php endforeach; ?>
          <?php if ($t['kind'] === 'link'): ?>
          <span class="link-url" title="<?= h($t['url']) ?>">🔗 <?= h($t['url']) ?></span>
          <?php else: ?>
          <span>/<?= h($t['dir']) ?></span>
          <span>· <?= date('Y-m-d', $t['mtime']) ?></span>
          <?php endif; ?>
        </div>
      </a>
<?php }

// 同時輸出修改模式與一般模式的標題，由 CSS 依模式切換顯示
function render_section_head($s) {
    $isUnsorted = $s['id'] === UNSORTED; ?>
      <div class="sec-head">
        <span class="sec-handle" title="拖拉以排序區塊">⋮⋮</span>
        <?php if ($isUnsorted): ?>
          <span class="sec-fixed">未分類 <small>（新加入的工具會出現在這裡）</small></span>
        <?php else: ?>
          <input class="sec-title" value="<?= h($s['title']) ?>" placeholder="區塊名稱" maxlength="50">
          <button class="btn danger sec-del" type="button" title="刪除區塊，裡面的工具會移到未分類">刪除區塊</button>
        <?php endif; ?>
      </div>
      <h2 class="sec-name"><?= $isUnsorted ? '未分類' : h($s['title']) ?></h2>
<?php }
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($PAGE_TITLE) ?></title>
<style>
  :root { --bg:#f6f7f9; --card:#fff; --text:#1f2328; --muted:#656d76; --line:#d8dee4; --accent:#0969da; }
  @media (prefers-color-scheme: dark) {
    :root { --bg:#0d1117; --card:#161b22; --text:#e6edf3; --muted:#8d96a0; --line:#30363d; --accent:#4493f8; }
  }
  * { box-sizing: border-box; }
  body { margin:0; font-family: system-ui, -apple-system, "Segoe UI", "Noto Sans TC", "Microsoft JhengHei", sans-serif;
         background:var(--bg); color:var(--text); }
  main { max-width:1100px; margin:0 auto; padding:32px 20px 60px; }
  h1 { margin:0 0 20px; font-size:26px; }
  .bar { display:flex; gap:12px; flex-wrap:wrap; align-items:center; margin-bottom:12px; }
  #q { flex:1; min-width:220px; padding:10px 14px; font-size:16px; border:1px solid var(--line); border-radius:8px;
       background:var(--card); color:var(--text); }
  select { padding:10px; border:1px solid var(--line); border-radius:8px; background:var(--card); color:var(--text); }
  .tags { display:flex; gap:6px; flex-wrap:wrap; margin-bottom:20px; }
  .tag { border:1px solid var(--line); background:var(--card); color:var(--muted); padding:4px 10px; border-radius:999px;
         font-size:13px; cursor:pointer; }
  .tag.on { background:var(--accent); border-color:var(--accent); color:#fff; }

  .section { margin-bottom:28px; }
  .sec-name { font-size:18px; margin:0 0 12px; padding-bottom:6px; border-bottom:1px solid var(--line); }
  .grid { display:grid; grid-template-columns:repeat(auto-fill, minmax(240px, 1fr)); gap:14px; }

  .card { position:relative; display:block; background:var(--card); border:1px solid var(--line); border-radius:10px;
          padding:16px; color:inherit; text-decoration:none; transition:border-color .15s, transform .15s; }
  .card:hover { border-color:var(--accent); transform:translateY(-2px); }
  .card h3 { margin:0 52px 6px 0; font-size:17px; }
  .card p { margin:0 0 10px; color:var(--muted); font-size:14px; line-height:1.5; }
  .card .meta { font-size:12px; color:var(--muted); }
  .card .meta span { margin-right:6px; }
  .card .meta .link-url { display:inline-block; max-width:100%; overflow:hidden; text-overflow:ellipsis;
                          white-space:nowrap; vertical-align:bottom; }
  .pin, .edit { position:absolute; top:10px; border:0; background:none; cursor:pointer; opacity:.35; color:var(--text); }
  .pin { right:10px; font-size:18px; }
  .edit { right:36px; font-size:16px; }
  .card:hover .edit, .card:hover .pin { opacity:.8; }
  .pin.on { opacity:1; color:#d4a72c; }
  .note { white-space:pre-wrap; font-size:13px; line-height:1.5; margin:0 0 10px; padding:8px 10px;
          border-left:3px solid #d4a72c; background:rgba(212,167,44,.1); border-radius:4px; color:var(--text); }
  .empty { color:var(--muted); padding:40px 0; text-align:center; }

  .btn { padding:8px 16px; border-radius:6px; border:1px solid var(--line); background:var(--bg); color:var(--text);
         cursor:pointer; font-size:14px; text-decoration:none; }
  .btn.primary { background:var(--accent); border-color:var(--accent); color:#fff; }
  .btn.danger { color:#cf222e; }

  /* ---- 修改模式 ---- */
  h1 { display:flex; align-items:center; gap:10px; flex-wrap:wrap; }
  .mode-btn { margin-left:6px; font-size:14px; font-weight:normal; padding:5px 12px; }
  body.admin .mode-btn { background:#d4a72c; border-color:#d4a72c; color:#fff; }
  body:not(.admin) .admin-bar, body:not(.admin) .edit, body:not(.admin) .sec-head { display:none; }
  body.admin .sec-name, body.admin #sort, #sections.single .sec-name { display:none; }
  .admin-bar { display:flex; gap:10px; align-items:center; flex-wrap:wrap; padding:10px 14px; margin-bottom:16px;
               border:1px dashed #d4a72c; border-radius:8px; background:rgba(212,167,44,.08); font-size:14px; }
  .admin-bar .sp { flex:1; }
  #status { color:var(--muted); }
  body.admin .section { padding:12px; border:1px dashed var(--line); border-radius:10px; background:rgba(127,127,127,.04); }
  body.admin .grid { min-height:90px; }
  .sec-head { display:flex; gap:8px; align-items:center; margin-bottom:12px; }
  .sec-handle { cursor:grab; color:var(--muted); font-size:18px; padding:2px 6px; user-select:none; letter-spacing:-3px; }
  .sec-title { flex:1; font:inherit; font-size:17px; font-weight:600; padding:6px 10px; border:1px solid var(--line);
               border-radius:6px; background:var(--card); color:var(--text); }
  .sec-fixed { flex:1; font-size:17px; font-weight:600; padding:6px 0; }
  .sec-fixed small { font-weight:normal; color:var(--muted); font-size:13px; }
  .sec-del { padding:6px 10px; font-size:13px; }
  body.admin .card { cursor:grab; }
  .dragging { opacity:.4; outline:2px dashed var(--accent); }

  dialog { border:1px solid var(--line); border-radius:12px; background:var(--card); color:var(--text);
           width:min(520px, 92vw); padding:20px; }
  dialog::backdrop { background:rgba(0,0,0,.4); }
  dialog h3 { margin:0 0 14px; }
  dialog label { display:block; font-size:13px; color:var(--muted); margin:10px 0 4px; }
  dialog input, dialog textarea { width:100%; padding:8px 10px; font:inherit; font-size:15px; border:1px solid var(--line);
           border-radius:6px; background:var(--bg); color:var(--text); }
  dialog textarea { min-height:110px; resize:vertical; }
  .btns { display:flex; gap:8px; margin-top:16px; }
  .btns .sp { flex:1; }
  #err { color:#cf222e; font-size:13px; margin-top:10px; }
</style>
</head>
<body>
<script>if (sessionStorage.getItem('tools.admin')) document.body.classList.add('admin');</script>
<main>
  <h1><?= h($PAGE_TITLE) ?> <small style="color:var(--muted);font-size:15px">(<?= count($tools) ?>)</small>
    <button class="btn mode-btn" id="mode-toggle" type="button">✎ 修改模式</button></h1>

  <div class="admin-bar">
    <strong>✎ 修改模式</strong>
    <span>拖拉卡片可排序或移到其他區塊；拖拉 ⋮⋮ 可排序區塊。變更會自動儲存。</span>
    <span class="sp"></span>
    <span id="status"></span>
    <button class="btn" id="add-link" type="button">＋ 新增連結</button>
    <button class="btn" id="add-sec" type="button">＋ 新增區塊</button>
  </div>

  <div class="bar">
    <input id="q" type="search" placeholder="搜尋工具…（按 / 聚焦，Enter 開啟第一個）" autofocus>
    <select id="sort">
      <option value="default">預設排序</option>
      <option value="name">依名稱</option>
      <option value="recent">最近更新</option>
      <option value="used">最常使用</option>
    </select>
  </div>

  <?php if ($allTags): ?>
  <div class="tags" id="tags">
    <?php foreach (array_keys($allTags) as $tag): ?>
      <button class="tag" data-tag="<?= h($tag) ?>"><?= h($tag) ?></button>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <div id="sections" class="<?= $hasUserSections ? '' : 'single' ?>">
<?php foreach ($sections as $s): ?>
    <section class="section" data-id="<?= h($s['id']) ?>">
<?php render_section_head($s); ?>
      <div class="grid">
<?php foreach ($s['items'] as $pos => $dir) render_card($tools[$dir], $pos); ?>
      </div>
    </section>
<?php endforeach; ?>
  </div>
  <div class="empty" id="empty" hidden>找不到符合的工具</div>
</main>

<template id="sec-tpl">
  <section class="section">
    <div class="sec-head">
      <span class="sec-handle" title="拖拉以排序區塊">⋮⋮</span>
      <input class="sec-title" placeholder="區塊名稱" maxlength="50">
      <button class="btn danger sec-del" type="button" title="刪除區塊，裡面的工具會移到未分類">刪除區塊</button>
    </div>
    <div class="grid"></div>
  </section>
</template>

<dialog id="dlg">
  <form id="form" method="dialog">
    <h3 id="f-title"></h3>
    <label for="f-name">名稱 <span id="f-name-hint"></span></label>
    <input id="f-name" maxlength="100">
    <div id="f-url-row">
      <label for="f-url">網址（可填站內路徑如 /other/tool/，或完整網址 https://…）</label>
      <input id="f-url" maxlength="2000" placeholder="/other/tool/">
    </div>
    <label for="f-desc">簡短說明</label>
    <input id="f-desc" maxlength="300">
    <label for="f-tags">標籤（用逗號分隔）</label>
    <input id="f-tags" placeholder="例如：圖片, 常用">
    <label for="f-note">註解（顯示在卡片上，可多行）</label>
    <textarea id="f-note" maxlength="5000" placeholder="例如：使用方式、注意事項、待辦…"></textarea>
    <div id="err"></div>
    <div class="btns">
      <button type="button" class="btn danger" id="f-reset">還原預設</button>
      <span class="sp"></span>
      <button type="button" class="btn" id="f-cancel">取消</button>
      <button type="submit" class="btn primary">儲存</button>
    </div>
  </form>
</dialog>

<script>
(() => {
  const ADMIN = document.body.classList.contains('admin');
  const UNSORTED = <?= json_encode(UNSORTED) ?>;
  const $ = id => document.getElementById(id);
  const store = {
    get: (k, d) => { try { return JSON.parse(localStorage.getItem(k)) ?? d; } catch { return d; } },
    set: (k, v) => localStorage.setItem(k, JSON.stringify(v)),
  };
  const container = $('sections');
  const q = $('q');
  const sortSel = $('sort');
  const sections = () => [...container.querySelectorAll('.section')];
  const activeTags = new Set();
  const pins = new Set(store.get('tools.pins', []));
  const uses = store.get('tools.uses', {});
  if (sortSel) sortSel.value = store.get('tools.sort', 'default');

  // ---- 搜尋 / 標籤 / 排序 ----
  function render() {
    const words = q.value.trim().toLowerCase().split(/\s+/).filter(Boolean);
    const key = {
      default: c => +c.dataset.pos,
      name:    c => c.dataset.name.toLowerCase(),
      recent:  c => -c.dataset.mtime,
      used:    c => -(uses[c.dataset.key] || 0),
    }[sortSel ? sortSel.value : 'default'];
    let total = 0;
    for (const sec of sections()) {
      const grid = sec.querySelector('.grid');
      const cards = [...grid.querySelectorAll('.card')];
      let shown = 0;
      for (const c of cards) {
        const tags = c.dataset.tags ? c.dataset.tags.split('|') : [];
        const ok = words.every(w => c.dataset.search.includes(w)) && [...activeTags].every(t => tags.includes(t));
        c.hidden = !ok;
        if (ok) shown++;
        c.querySelector('.pin').classList.toggle('on', pins.has(c.dataset.key));
      }
      total += shown;
      if (!ADMIN) {   // 修改模式中不重新排序，避免把暫時的排序存進版面
        sec.hidden = shown === 0;
        cards.sort((a, b) => {
          const pa = pins.has(a.dataset.key) ? 0 : 1, pb = pins.has(b.dataset.key) ? 0 : 1;
          if (pa !== pb) return pa - pb;
          const ka = key(a), kb = key(b);
          return ka < kb ? -1 : ka > kb ? 1 : 0;
        }).forEach(c => grid.appendChild(c));
      }
    }
    $('empty').hidden = total > 0;
  }

  q.addEventListener('input', render);
  sortSel?.addEventListener('change', () => { store.set('tools.sort', sortSel.value); render(); });
  $('tags')?.addEventListener('click', e => {
    const b = e.target.closest('.tag'); if (!b) return;
    const t = b.dataset.tag;
    activeTags.has(t) ? activeTags.delete(t) : activeTags.add(t);
    b.classList.toggle('on');
    render();
  });
  container.addEventListener('click', e => {
    const card = e.target.closest('.card'); if (!card) return;
    if (e.target.closest('.edit')) { e.preventDefault(); openEditor(card); return; }
    if (e.target.closest('.pin')) {
      e.preventDefault();
      const d = card.dataset.key;
      pins.has(d) ? pins.delete(d) : pins.add(d);
      store.set('tools.pins', [...pins]);
      render();
      return;
    }
    uses[card.dataset.key] = (uses[card.dataset.key] || 0) + 1;
    store.set('tools.uses', uses);
  });
  document.addEventListener('keydown', e => {
    if (document.querySelector('dialog[open]')) return;
    const typing = /^(INPUT|TEXTAREA|SELECT)$/.test(document.activeElement.tagName);
    if (e.key === '/' && !typing) { e.preventDefault(); q.focus(); }
    if (e.key === 'Enter' && document.activeElement === q) {
      const first = [...container.querySelectorAll('.card')].find(c => !c.hidden && !c.closest('.section').hidden);
      if (first) first.click();
    }
    if (e.key === 'Escape' && document.activeElement === q) { q.value = ''; render(); }
  });

  // 切換修改模式（記在這個分頁的 sessionStorage，重新載入後套用）
  const modeBtn = $('mode-toggle');
  modeBtn.textContent = ADMIN ? '✓ 結束修改' : '✎ 修改模式';
  modeBtn.addEventListener('click', () => {
    ADMIN ? sessionStorage.removeItem('tools.admin') : sessionStorage.setItem('tools.admin', '1');
    location.reload();
  });

  if (!ADMIN) { render(); return; }

  container.querySelectorAll('.card').forEach(c => c.draggable = true);

  // ================= 修改模式 =================
  const status = $('status');
  let statusTimer;
  function setStatus(text, isErr) {
    status.textContent = text;
    status.style.color = isErr ? '#cf222e' : '';
    clearTimeout(statusTimer);
    if (!isErr) statusTimer = setTimeout(() => status.textContent = '', 2500);
  }

  async function send(payload) {
    try {
      const res = await fetch(location.pathname, {
        method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) });
      const data = await res.json();
      if (!res.ok) return data.error || '儲存失敗';
      return null;
    } catch { return '連線失敗或伺服器沒有回應'; }
  }

  async function saveLayout() {
    setStatus('儲存中…');
    const layout = sections().map(s => ({
      id: s.dataset.id,
      title: s.querySelector('.sec-title')?.value ?? '',
      items: [...s.querySelectorAll('.card')].map(c => c.dataset.key),
    }));
    const err = await send({ action: 'save_layout', sections: layout });
    err ? setStatus('✗ ' + err, true) : setStatus('✓ 已儲存');
  }

  // ---- 區塊：新增 / 改名 / 刪除 ----
  $('add-sec').addEventListener('click', () => {
    const sec = $('sec-tpl').content.firstElementChild.cloneNode(true);
    sec.dataset.id = 's' + Date.now().toString(36) + Math.random().toString(36).slice(2, 5);
    const unsorted = container.querySelector(`.section[data-id="${UNSORTED}"]`);
    container.insertBefore(sec, unsorted);
    sec.querySelector('.sec-title').value = '新區塊';
    sec.querySelector('.sec-title').select();
    sec.scrollIntoView({ behavior: 'smooth', block: 'center' });
    saveLayout();
  });
  container.addEventListener('change', e => { if (e.target.matches('.sec-title')) saveLayout(); });
  container.addEventListener('keydown', e => { if (e.key === 'Enter' && e.target.matches('.sec-title')) e.target.blur(); });
  container.addEventListener('click', e => {
    const del = e.target.closest('.sec-del'); if (!del) return;
    const sec = del.closest('.section');
    const title = sec.querySelector('.sec-title').value || '（未命名）';
    if (!confirm(`刪除區塊「${title}」？裡面的工具會移到「未分類」。`)) return;
    const target = container.querySelector(`.section[data-id="${UNSORTED}"] .grid`);
    sec.querySelectorAll('.card').forEach(c => target.appendChild(c));
    sec.remove();
    saveLayout();
  });

  // ---- 拖拉：卡片與區塊 ----
  let drag = null, dragType = null, moved = false;

  container.addEventListener('mousedown', e => {   // 只有按住 ⋮⋮ 才能拖整個區塊
    const h = e.target.closest('.sec-handle');
    if (h) h.closest('.section').draggable = true;
  });
  document.addEventListener('mouseup', () => sections().forEach(s => s.draggable = false));

  container.addEventListener('dragstart', e => {
    if (e.target.classList?.contains('section')) { drag = e.target; dragType = 'section'; }
    else if (e.target.closest?.('.card')) { drag = e.target.closest('.card'); dragType = 'card'; }
    else return;
    moved = false;
    e.dataTransfer.effectAllowed = 'move';
    e.dataTransfer.setData('text/plain', '');
    requestAnimationFrame(() => drag && drag.classList.add('dragging'));
  });

  container.addEventListener('dragover', e => {
    if (!drag) return;
    e.preventDefault();
    e.dataTransfer.dropEffect = 'move';
    if (dragType === 'card') {
      const sec = e.target.closest('.section'); if (!sec) return;
      const grid = sec.querySelector('.grid');
      const over = e.target.closest('.card');
      if (over && over !== drag && grid.contains(over)) {
        const r = over.getBoundingClientRect();
        const after = e.clientX > r.left + r.width / 2;
        const ref = after ? over.nextElementSibling : over;
        if (ref !== drag && drag.nextElementSibling !== ref || drag.parentNode !== grid) {
          grid.insertBefore(drag, ref); moved = true;
        }
      } else if (!over) {
        // 在區塊空白處：若游標在最後一張卡片之後（或區塊是空的）就放到最後
        const cards = [...grid.querySelectorAll('.card')].filter(c => c !== drag && !c.hidden);
        const last = cards[cards.length - 1];
        const r = last?.getBoundingClientRect();
        if (!last || e.clientY > r.bottom || (e.clientY > r.top && e.clientX > r.right)) {
          if (grid.lastElementChild !== drag) { grid.appendChild(drag); moved = true; }
        }
      }
    } else {
      const over = e.target.closest('.section');
      if (!over || over === drag) return;
      const r = over.getBoundingClientRect();
      const ref = e.clientY > r.top + r.height / 2 ? over.nextElementSibling : over;
      if (ref !== drag && drag.nextElementSibling !== ref) { container.insertBefore(drag, ref); moved = true; }
    }
  });

  container.addEventListener('drop', e => { if (drag) e.preventDefault(); });
  container.addEventListener('dragend', () => {
    if (!drag) return;
    drag.classList.remove('dragging');
    if (dragType === 'section') drag.draggable = false;
    drag = null;
    if (moved) saveLayout();
  });

  // ---- 編輯工具資訊 / 額外連結 ----
  const dlg = $('dlg');
  let editing = null;   // { kind: 'dir', dir } 或 { kind: 'link', id }（新增時 id 為空）

  function openEditor(card) {
    const info = card ? JSON.parse(card.dataset.info) : { kind: 'link', id: '', name: '', url: '', desc: '', note: '', tags: [] };
    const isLink = info.kind === 'link';
    editing = isLink ? { kind: 'link', id: info.id } : { kind: 'dir', dir: card.dataset.key };
    $('f-title').textContent = isLink ? (info.id ? '編輯連結' : '新增連結') : '編輯：/' + editing.dir;
    $('f-url-row').hidden = !isLink;
    $('f-url').value = info.url || '';
    $('f-name').value = info.name;
    $('f-name').placeholder = isLink ? '工具名稱（必填）' : info.orig_name;
    $('f-name-hint').textContent = !isLink && info.name !== info.orig_name ? '（原本：' + info.orig_name + '）' : '';
    $('f-desc').value = info.desc;
    $('f-desc').placeholder = isLink ? '' : info.orig_desc;
    $('f-tags').value = info.tags.join(', ');
    $('f-note').value = info.note;
    $('f-reset').textContent = isLink ? '刪除連結' : '還原預設';
    $('f-reset').title = isLink ? '從頁面移除這個連結（不會影響工具本身）' : '刪除修改，回到原本的名稱與說明';
    $('f-reset').hidden = isLink ? !info.id : !info.edited;
    $('err').textContent = '';
    dlg.showModal();
    (isLink && !info.id ? $('f-url') : $('f-name')).focus();
  }

  $('add-link').addEventListener('click', () => openEditor(null));

  $('form').addEventListener('submit', async e => {
    e.preventDefault();
    const fields = { name: $('f-name').value, desc: $('f-desc').value, tags: $('f-tags').value, note: $('f-note').value };
    const err = editing.kind === 'link'
      ? await send({ action: 'save_link', id: editing.id, url: $('f-url').value, ...fields })
      : await send({ action: 'save_tool', dir: editing.dir, ...fields });
    err ? $('err').textContent = err : location.reload();
  });
  $('f-reset').addEventListener('click', async () => {
    const isLink = editing.kind === 'link';
    if (!confirm(isLink ? '確定要從頁面移除這個連結？' : '確定要清除這個工具的所有修改（名稱、說明、標籤、註解）？')) return;
    const err = isLink ? await send({ action: 'delete_link', id: editing.id })
                       : await send({ action: 'reset_tool', dir: editing.dir });
    err ? $('err').textContent = err : location.reload();
  });
  $('f-cancel').addEventListener('click', () => dlg.close());

  render();
})();
</script>
</body>
</html>
