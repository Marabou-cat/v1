<?php
/**
 * Creator Games API — player-uploaded HTML games with in-game currencies
 * that other players can buy with gems (creator receives 70%).
 *
 * Identity comes from the portal session ($_SESSION['username'], set by backend.php login).
 */
header('Content-Type: application/json');
header('Cache-Control: no-store');
if (session_status() === PHP_SESSION_NONE) { @session_start(); }

$config_file = __DIR__ . '/config.ini';
if (!file_exists($config_file)) { echo json_encode(['success' => false, 'message' => 'Config missing.']); exit; }
$lines = file($config_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
try {
    $pdo = new PDO('mysql:host=localhost;dbname=schoolexams;charset=utf8mb4', trim($lines[0]), trim($lines[1] ?? ''));
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    echo json_encode(['success' => false, 'message' => 'Database connection failed.']); exit;
}

$pdo->exec("CREATE TABLE IF NOT EXISTS creator_games (
    id INT AUTO_INCREMENT PRIMARY KEY,
    slug VARCHAR(60) NOT NULL UNIQUE,
    name VARCHAR(80) NOT NULL,
    img VARCHAR(200) DEFAULT '',
    dir VARCHAR(120) NOT NULL,
    creator VARCHAR(50) NOT NULL,
    currencies TEXT,
    buyable TINYINT DEFAULT 0,
    plays INT DEFAULT 0,
    status VARCHAR(12) DEFAULT 'live',
    created_at BIGINT DEFAULT 0,
    KEY (creator)
)");
$pdo->exec("CREATE TABLE IF NOT EXISTS creator_purchases (
    id INT AUTO_INCREMENT PRIMARY KEY,
    game_id INT, buyer VARCHAR(50), currency VARCHAR(40),
    units INT, gems INT, creator_cut INT, creator VARCHAR(50), created_at BIGINT,
    KEY (game_id), KEY (creator), KEY (buyer)
)");

require_once __DIR__ . '/ban_gate.php';
sx_ban_exit($pdo);

$action = $_POST['action'] ?? ($_GET['action'] ?? '');
$me = $_SESSION['username'] ?? '';

function cg_out($a) { echo json_encode($a, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
function cg_role($pdo, $u) {
    if ($u === '') return null;
    if ($u === 'Admin') return 'owner';
    try {
        $st = $pdo->prepare("SELECT role FROM admin_roles WHERE username = ? LIMIT 1");
        $st->execute([$u]);
        $r = $st->fetchColumn();
        return in_array($r, ['owner', 'admin', 'developer'], true) ? $r : null;
    } catch (Exception $e) { return null; }
}
function cg_is_admin($pdo, $u) {
    return cg_role($pdo, $u) !== null;
}
/* Developers (and the owner) skip the review queue: uploads go live immediately */
function cg_skips_review($pdo, $u) {
    $r = cg_role($pdo, $u);
    return $r === 'owner' || $r === 'developer';
}
function cg_require_admin($pdo, $me) {
    if (!cg_is_admin($pdo, $me)) cg_out(['success' => false, 'message' => 'Admin permission required.']);
}

function cg_localize($html) {
    // 学校网络常屏蔽 CDN：把常见依赖换成本地副本（/vendor/）
    $map = [
        'https://cdnjs.cloudflare.com/ajax/libs/three.js/r128/three.min.js' => '/vendor/three.r128.min.js',
        'https://cdn.tailwindcss.com/3.4.16' => '/vendor/tailwind.cdn.js',
        'https://cdn.tailwindcss.com' => '/vendor/tailwind.cdn.js',
    ];
    foreach ($map as $from => $to) $html = str_replace($from, $to, $html);
    return $html;
}
function cg_fix_truncated($html) {
    // 上传被截断（常见于从聊天/网盘复制）时补齐尾部闭合标签，避免整段 <script> 语法错误
    $t = rtrim($html);
    if (stripos($t, '</html>') !== false) return $html;
    if (substr($t, -1) === '<') $t = rtrim(substr($t, 0, -1));
    if (substr_count($t, '<script') > substr_count($t, '</script')) $t .= "\n</script>";
    return $t . "\n</body>\n</html>\n";
}

function cg_slug($name) {
    $s = strtolower(trim($name));
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);
    $s = trim($s, '-');
    if ($s === '') $s = 'game';
    return substr($s, 0, 28) . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
}
function cg_row_out($r) {
    $cur = json_decode($r['currencies'] ?: '[]', true) ?: [];
    return [
        'id' => (int)$r['id'], 'slug' => $r['slug'], 'name' => $r['name'], 'img' => $r['img'],
        'creator' => $r['creator'], 'plays' => (int)$r['plays'],
        'buyable' => (int)$r['buyable'], 'currencies' => $cur,
        'status' => $r['status'] ?? 'live',
        'url' => '/creator/' . $r['slug'] . '/',
    ];
}
function cg_detect_vars($html) {
    $cands = [];
    // let/var/const name = <number>
    if (preg_match_all('/\b(?:var|let|const)\s+(?:window\.)?([A-Za-z_$][\w$]{0,24})\s*=\s*(-?\d+(?:\.\d+)?)\b/', $html, $m, PREG_SET_ORDER)) {
        foreach ($m as $x) $cands[$x[1]] = ['key' => $x[1], 'init' => $x[2], 'kind' => 'var'];
    }
    // state objects: { coins: 0, gems: 12 }
    if (preg_match_all('/\{\s*(?:[^{}]{0,400}?)\}/s', $html, $objs)) {
        foreach ($objs[0] as $obj) {
            if (preg_match_all('/([A-Za-z_$][\w$]{0,24})\s*:\s*(-?\d+(?:\.\d+)?)\s*(?=[,}])/', $obj, $pm, PREG_SET_ORDER)) {
                foreach ($pm as $x) if (!isset($cands[$x[1]])) $cands[$x[1]] = ['key' => $x[1], 'init' => $x[2], 'kind' => 'property'];
            }
        }
    }
    $skip = ['i','j','k','x','y','z','w','h','n','m','t','dt','id','px','py','vx','vy','r','g','b','a','len','lenght','size','width','height','top','left','fps','alpha','scale','angle','speed','time','frame','count2'];
    $curWords = '/coin|gold|gem|money|cash|credit|exp|point|star|token|buck|dollar|rp|tp|score|soul|ore|wood|food|energy|mana|hp|hp2/i';
    $scored = [];
    foreach ($cands as $c) {
        $k = $c['key'];
        if (in_array(strtolower($k), $skip, true)) continue;
        if (strlen($k) < 2) continue;
        $score = 0;
        if (preg_match($curWords, $k)) $score += 10;
        if ($c['kind'] === 'property') $score += 3;
        if ((float)$c['init'] > 0) $score += 1;
        $scored[] = $c + ['score' => $score];
    }
    usort($scored, fn($a, $b) => $b['score'] <=> $a['score']);
    return array_slice($scored, 0, 24);
}
function cg_require_login($me) {
    if ($me === '') cg_out(['success' => false, 'login' => true, 'message' => 'Please log in from the portal first.']);
}

/* ---------------- list (public) ---------------- */
if ($action === 'list') {
    $rows = $pdo->query("SELECT * FROM creator_games WHERE status='live' ORDER BY created_at DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
    cg_out(['success' => true, 'games' => array_map('cg_row_out', $rows), 'count' => count($rows)]);
}

if ($action === 'mine') {
    cg_require_login($me);
    $st = $pdo->prepare("SELECT * FROM creator_games WHERE creator = ? ORDER BY created_at DESC");
    $st->execute([$me]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $earned = $pdo->prepare("SELECT COALESCE(SUM(creator_cut),0) FROM creator_purchases WHERE creator = ?");
    $earned->execute([$me]);
    $games = [];
    foreach ($rows as $r) {
        $o = cg_row_out($r);
        // 暂存中的新版本（等管理员批准）
        $o['staged'] = is_file(__DIR__ . '/' . $r['dir'] . '/index.pending.html');
        $o['has_live'] = is_file(__DIR__ . '/' . $r['dir'] . '/index.html');
        $games[] = $o;
    }
    cg_out(['success' => true, 'games' => $games, 'earned_gems' => (int)$earned->fetchColumn()]);
}

/* ---------------- step 1: image ---------------- */
if ($action === 'upload_image') {
    cg_require_login($me);
    if (empty($_FILES['image']) || (int)$_FILES['image']['error'] !== 0) cg_out(['success' => false, 'message' => 'No image received.']);
    $f = $_FILES['image'];
    if ((int)$f['size'] > 4 * 1024 * 1024) cg_out(['success' => false, 'message' => 'Image is too large (max 4 MB).']);
    $info = @getimagesize($f['tmp_name']);
    $ok = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'];
    if (!$info || !isset($ok[$info[2]])) cg_out(['success' => false, 'message' => 'Only JPG, PNG, GIF or WebP.']);
    $dir = __DIR__ . '/creator/_assets';
    if (!is_dir($dir)) @mkdir($dir, 0777, true);
    $name = 'c' . bin2hex(random_bytes(7)) . '.' . $ok[$info[2]];
    if (!@move_uploaded_file($f['tmp_name'], $dir . '/' . $name)) cg_out(['success' => false, 'message' => 'Could not store the image.']);
    cg_out(['success' => true, 'url' => '/creator/_assets/' . $name]);
}

/* ---------------- step 2: html + variable detection ---------------- */
if ($action === 'upload_html') {
    cg_require_login($me);
    if (empty($_FILES['html']) || (int)$_FILES['html']['error'] !== 0) cg_out(['success' => false, 'message' => 'No file received.']);
    $f = $_FILES['html'];
    if ((int)$f['size'] > 12 * 1024 * 1024) cg_out(['success' => false, 'message' => 'File is too large (max 12 MB).']);
    if ((int)$f['size'] < 200) cg_out(['success' => false, 'message' => 'That file looks empty.']);
    $html = file_get_contents($f['tmp_name']);
    if (stripos($html, '<html') === false && stripos($html, '<body') === false && stripos($html, '<canvas') === false && stripos($html, '<script') === false) {
        cg_out(['success' => false, 'message' => 'That does not look like an HTML game.']);
    }
    $html = cg_fix_truncated(cg_localize($html));
    $dir = __DIR__ . '/creator/_tmp';
    if (!is_dir($dir)) @mkdir($dir, 0777, true);
    $token = bin2hex(random_bytes(10));
    file_put_contents($dir . '/' . $token . '.html', $html);
    cg_out([
        'success' => true, 'token' => $token,
        'vars' => cg_detect_vars($html),
        'bytes' => (int)$f['size'],
    ]);
}

/* ---------------- step 3: publish ---------------- */
if ($action === 'publish') {
    cg_require_login($me);
    $name = trim($_POST['name'] ?? '');
    $token = preg_replace('/[^a-f0-9]/', '', $_POST['token'] ?? '');
    $img = trim($_POST['img'] ?? '');
    $curIn = json_decode($_POST['currencies'] ?? '[]', true);
    $buyable = (int)!empty($_POST['buyable']);
    if ($name === '' || mb_strlen($name) > 60) cg_out(['success' => false, 'message' => 'Give the game a name (max 60 chars).']);
    if ($token === '' || !is_file(__DIR__ . '/creator/_tmp/' . $token . '.html')) cg_out(['success' => false, 'message' => 'Upload the HTML file again.']);
    if (!is_array($curIn)) $curIn = [];

    $cur = [];
    foreach (array_slice($curIn, 0, 6) as $c) {
        $key = preg_replace('/[^A-Za-z0-9_$]/', '', $c['key'] ?? '');
        if ($key === '') continue;
        $price = max(1, min(5000, (int)($c['price'] ?? 25)));
        $units = max(1, min(1000000, (int)($c['units'] ?? 100)));
        $cur[] = ['key' => $key, 'label' => mb_substr(trim($c['label'] ?? $key), 0, 24), 'price' => $price, 'units' => $units];
    }
    if (!count($cur)) $buyable = 0;   // 没有货币就不能卖

    $slug = cg_slug($name);
    $dirRel = 'creator/' . $slug;
    $abs = __DIR__ . '/' . $dirRel;
    if (!is_dir($abs)) @mkdir($abs, 0777, true);
    if (!@rename(__DIR__ . '/creator/_tmp/' . $token . '.html', $abs . '/index.html')) {
        cg_out(['success' => false, 'message' => 'Could not move the file into place.']);
    }
    @chmod($abs . '/index.html', 0666);
    if ($img === '' || !preg_match('#^/creator/_assets/[A-Za-z0-9._-]+$#', $img)) $img = '';

    $skip = cg_skips_review($pdo, $me);
    $status = $skip ? 'live' : 'pending';
    $st = $pdo->prepare("INSERT INTO creator_games (slug, name, img, dir, creator, currencies, buyable, plays, status, created_at)
                         VALUES (?,?,?,?,?,?,?,0,?,?)");
    $st->execute([$slug, $name, $img, $dirRel, $me, json_encode($cur, JSON_UNESCAPED_UNICODE), $buyable, $status, time()]);
    cg_out(['success' => true, 'id' => (int)$pdo->lastInsertId(), 'slug' => $slug, 'status' => $status,
            'url' => '/creator/' . $slug . '/',
            'message' => $skip
                ? 'Published — your game is live now.'
                : 'Submitted for review — an admin will approve it shortly.']);
}

/* ---------------- creator: replace the code of my game ---------------- */
if ($action === 'update') {
    cg_require_login($me);
    $id = (int)($_POST['id'] ?? 0);
    $st = $pdo->prepare("SELECT * FROM creator_games WHERE id = ?");
    $st->execute([$id]);
    $g = $st->fetch(PDO::FETCH_ASSOC);
    if (!$g) cg_out(['success' => false, 'message' => 'Game not found.']);
    if ($g['creator'] !== $me) cg_out(['success' => false, 'message' => 'That is not your game.']);

    if (empty($_FILES['html']) || (int)$_FILES['html']['error'] !== 0) {
        cg_out(['success' => false, 'message' => 'No file received.']);
    }
    $f = $_FILES['html'];
    if ((int)$f['size'] > 12 * 1024 * 1024) cg_out(['success' => false, 'message' => 'File is too large (max 12 MB).']);
    if ((int)$f['size'] < 200) cg_out(['success' => false, 'message' => 'That file looks empty.']);
    $html = file_get_contents($f['tmp_name']);
    if (stripos($html, '<html') === false && stripos($html, '<body') === false && stripos($html, '<canvas') === false && stripos($html, '<script') === false) {
        cg_out(['success' => false, 'message' => 'That does not look like an HTML game.']);
    }
    $html = cg_fix_truncated(cg_localize($html));

    $abs = __DIR__ . '/' . $g['dir'];
    if (!is_dir($abs)) @mkdir($abs, 0777, true);
    $live = is_file($abs . '/index.html');

    if (cg_skips_review($pdo, $me)) {
        // Developer / owner: no review queue — swap the live build right away
        $tmp = $abs . '/index.new';
        if (@file_put_contents($tmp, $html) === false) cg_out(['success' => false, 'message' => 'Could not write the file.']);
        @chmod($tmp, 0666);
        if ($live) @copy($abs . '/index.html', $abs . '/index.html.bak');
        if (!@rename($tmp, $abs . '/index.html')) cg_out(['success' => false, 'message' => 'Could not swap in the new build.']);
        @chmod($abs . '/index.html', 0666);
        $pdo->prepare("UPDATE creator_games SET status = 'live' WHERE id = ?")->execute([$id]);
        cg_out([
            'success' => true, 'staged' => false, 'has_live' => true,
            'status' => 'live', 'bytes' => strlen($html),
            'vars' => cg_detect_vars($html),
            'message' => 'Updated — the new build is live now.',
        ]);
    }

    // STAGED: 新版本先放 index.pending.html，线上版本继续可玩，审核通过才交换
    $tmp = $abs . '/index.pending.new';
    if (@file_put_contents($tmp, $html) === false) cg_out(['success' => false, 'message' => 'Could not write the file.']);
    @chmod($tmp, 0666);
    if (!@rename($tmp, $abs . '/index.pending.html')) cg_out(['success' => false, 'message' => 'Could not stage the file.']);

    // 已有线上版本时状态保持 live（游戏不下架）；首次上传才进 pending
    if (!$live) {
        $pdo->prepare("UPDATE creator_games SET status = 'pending' WHERE id = ?")->execute([$id]);
    }

    $vars = cg_detect_vars($html);
    cg_out([
        'success' => true, 'staged' => true, 'has_live' => $live,
        'status' => $live ? 'live' : 'pending', 'bytes' => strlen($html),
        'vars' => $vars,
        'message' => $live
            ? 'New build staged — the current version stays playable until an admin approves it.'
            : 'New build uploaded — waiting for admin approval.',
    ]);
}

/* ---------------- admin review queue ---------------- */
if ($action === 'pending') {
    cg_require_admin($pdo, $me);
    $cand = $pdo->query("SELECT * FROM creator_games WHERE status='pending' OR status='live' ORDER BY created_at ASC LIMIT 300")->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($cand as $r) {
        $abs = __DIR__ . '/' . $r['dir'];
        $hasLive = is_file($abs . '/index.html');
        $hasPending = is_file($abs . '/index.pending.html');
        if ($r['status'] === 'pending' || $hasPending) {
            $o = cg_row_out($r);
            $o['has_live'] = $hasLive;
            $o['staged'] = $hasPending;
            $o['kind'] = ($r['status'] === 'pending' && !$hasLive) ? 'new' : 'update';
            $out[] = $o;
        }
    }
    cg_out(['success' => true, 'games' => $out, 'count' => count($out)]);
}

if ($action === 'review') {
    cg_require_admin($pdo, $me);
    $id = (int)($_POST['id'] ?? 0);
    $approve = (int)!empty($_POST['approve']);
    $st = $pdo->prepare("SELECT * FROM creator_games WHERE id = ?");
    $st->execute([$id]);
    $g = $st->fetch(PDO::FETCH_ASSOC);
    if (!$g) cg_out(['success' => false, 'message' => 'Game not found.']);
    $abs = __DIR__ . '/' . $g['dir'];
    $hasPending = is_file($abs . '/index.pending.html');
    $hasLive = is_file($abs . '/index.html');

    if ($approve) {
        if ($hasPending) {
            if ($hasLive) @copy($abs . '/index.html', $abs . '/index.html.bak');
            if (!@rename($abs . '/index.pending.html', $abs . '/index.html')) {
                cg_out(['success' => false, 'message' => 'Could not swap in the new build.']);
            }
            @chmod($abs . '/index.html', 0666);
        }
        $pdo->prepare("UPDATE creator_games SET status = 'live' WHERE id = ?")->execute([$id]);
        cg_out(['success' => true, 'status' => 'live', 'swapped' => $hasPending,
                'message' => 'Approved and published: ' . $g['name']]);
    }

    // reject
    if ($hasPending) @unlink($abs . '/index.pending.html');
    $status = $hasLive ? 'live' : 'rejected';
    $pdo->prepare("UPDATE creator_games SET status = ? WHERE id = ?")->execute([$status, $id]);
    cg_out(['success' => true, 'status' => $status, 'rejected_build' => $hasPending,
            'message' => 'Rejected: ' . $g['name'] . ($hasLive ? ' (previous version stays live)' : '')]);
}

/* ---------------- play counter ---------------- */
if ($action === 'play') {
    $id = (int)($_POST['id'] ?? 0);
    if ($id) $pdo->prepare("UPDATE creator_games SET plays = plays + 1 WHERE id = ?")->execute([$id]);
    cg_out(['success' => true]);
}

/* ---------------- buy currency with gems (creator gets 70%) ---------------- */
if ($action === 'buy') {
    cg_require_login($me);
    $gid = (int)($_POST['id'] ?? 0);
    $key = preg_replace('/[^A-Za-z0-9_$]/', '', $_POST['key'] ?? '');
    $st = $pdo->prepare("SELECT * FROM creator_games WHERE id = ? AND status='live'");
    $st->execute([$gid]);
    $g = $st->fetch(PDO::FETCH_ASSOC);
    if (!$g) cg_out(['success' => false, 'message' => 'Game not found.']);
    if (!(int)$g['buyable']) cg_out(['success' => false, 'message' => 'This creator does not sell currency.']);
    if ($g['creator'] === $me) cg_out(['success' => false, 'message' => 'That is your own game.']);
    $cur = json_decode($g['currencies'] ?: '[]', true) ?: [];
    $pick = null;
    foreach ($cur as $c) if ($c['key'] === $key) $pick = $c;
    if (!$pick) cg_out(['success' => false, 'message' => 'Unknown currency.']);
    $price = max(1, (int)$pick['price']);

    $gems = $pdo->prepare("SELECT gems FROM users WHERE username = ?");
    $gems->execute([$me]);
    $have = (int)$gems->fetchColumn();
    if ($have < $price) cg_out(['success' => false, 'message' => 'You need ' . $price . ' gems (you have ' . $have . ').']);

    $cut = (int)floor($price * 0.7);
    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE users SET gems = gems - ? WHERE username = ?")->execute([$price, $me]);
        $pdo->prepare("UPDATE users SET gems = gems + ? WHERE username = ?")->execute([$cut, $g['creator']]);
        $pdo->prepare("INSERT INTO creator_purchases (game_id, buyer, currency, units, gems, creator_cut, creator, created_at)
                       VALUES (?,?,?,?,?,?,?,?)")
            ->execute([$gid, $me, $key, (int)$pick['units'], $price, $cut, $g['creator'], time()]);
        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        cg_out(['success' => false, 'message' => 'Purchase failed, try again.']);
    }
    cg_out(['success' => true, 'units' => (int)$pick['units'], 'currency' => $key,
            'paid' => $price, 'creator_cut' => $cut,
            'message' => 'Bought ' . (int)$pick['units'] . ' ' . $pick['label'] . ' for ' . $price . ' gems.']);
}

cg_out(['success' => false, 'message' => 'Unknown action.']);
