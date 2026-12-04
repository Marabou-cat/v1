<?php
/**
 * SchoolExams admin API — roles (owner/admin), bans (max 7 days), and global mail.
 *
 * Roles live in admin_roles(username, role) where role is 'owner' or 'admin'.
 * The account "Admin" is seeded as owner (displayed as Owner); other admins are added
 * from the portal panel. Only the owner may ADD or REMOVE admin rights — a plain admin
 * can review games, ban players and send mail, but cannot grow the admin list.
 *
 * Auth model matches the rest of the site: the caller states its username
 * (localStorage on the portal), and the *role* is always verified here against the DB.
 */
header('Content-Type: application/json');
header('Cache-Control: no-store');

$config_file = __DIR__ . '/config.ini';
if (!file_exists($config_file)) { echo json_encode(['success' => false, 'message' => 'Config missing.']); exit; }
$lines = file($config_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
try {
    $pdo = new PDO('mysql:host=localhost;dbname=schoolexams;charset=utf8mb4', trim($lines[0]), trim($lines[1] ?? ''));
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    echo json_encode(['success' => false, 'message' => 'Database connection failed.']); exit;
}

const OWNER = 'Admin';
const MAX_BAN_DAYS = 7;
const MAX_MAIL_DAYS = 90;      // 全服邮件最长挂 90 天
const MIN_MAIL_SECONDS = 600;  // 最短 10 分钟（防手滑设成 0 秒）

$action = $_POST['action'] ?? '';
$me     = trim($_POST['username'] ?? '');

function role_of($pdo, $username) {
    if ($username === '') return null;
    if ($username === OWNER) return 'owner';
    try {
        $st = $pdo->prepare("SELECT role FROM admin_roles WHERE username = ? LIMIT 1");
        $st->execute([$username]);
        $r = $st->fetchColumn();
        return $r === 'owner' ? 'owner' : ($r === 'admin' ? 'admin' : null);
    } catch (Exception $e) { return null; }
}
function role_label($role) { return $role === 'owner' ? 'Owner' : ($role === 'admin' ? 'Admin' : ''); }
function user_exists($pdo, $username) {
    $st = $pdo->prepare("SELECT 1 FROM users WHERE username = ? LIMIT 1");
    $st->execute([$username]);
    return (bool)$st->fetchColumn();
}
function active_ban($pdo, $username) {
    $st = $pdo->prepare("SELECT username, reason, banned_by, banned_at, until FROM player_bans WHERE username = ? AND until > ? LIMIT 1");
    $st->execute([$username, time()]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
function touch_roles($pdo) {
    // create tables once (IF NOT EXISTS, ~0.1ms, never throws)
    $pdo->exec("CREATE TABLE IF NOT EXISTS admin_roles (username VARCHAR(50) NOT NULL PRIMARY KEY,
        role VARCHAR(12) NOT NULL DEFAULT 'admin', added_by VARCHAR(50) DEFAULT '', added_at BIGINT DEFAULT 0)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS player_bans (username VARCHAR(50) NOT NULL PRIMARY KEY,
        reason VARCHAR(200) DEFAULT '', banned_by VARCHAR(50) DEFAULT '', banned_at BIGINT DEFAULT 0,
        until BIGINT NOT NULL)");
}

/* ---------------- live: banners, portal presence, instant rewards ---------------- */
function touch_live($pdo) {
    // 只在 admin/live 写路径调用；玩家轮询走 banner_get，不碰 DDL
    static $done = false;
    if ($done) return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS live_feed (id INT AUTO_INCREMENT PRIMARY KEY,
        kind VARCHAR(16) NOT NULL DEFAULT 'event', text VARCHAR(300) NOT NULL DEFAULT '',
        sender VARCHAR(50) DEFAULT '', created_at BIGINT NOT NULL DEFAULT 0, until BIGINT NOT NULL DEFAULT 0,
        extra VARCHAR(300) DEFAULT '') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS live_grants (id INT AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(50) NOT NULL, gtype VARCHAR(10) NOT NULL DEFAULT 'coins',
        amount INT NOT NULL DEFAULT 0, item VARCHAR(60) DEFAULT '', item_name VARCHAR(80) DEFAULT '',
        created_at BIGINT NOT NULL DEFAULT 0, acked TINYINT NOT NULL DEFAULT 0,
        KEY idx_user (username, acked)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $done = true;
}
function live_portal_path() { return sys_get_temp_dir() . '/sx_portal_v1.json'; }
/* 站点版本令牌：admin 点一下就让所有开着的页面重新加载（客户端在 8s 心跳里对比） */
function site_version_path() { return sys_get_temp_dir() . '/sx_site_version.json'; }
function site_version_info() {
    $f = site_version_path();
    $d = is_file($f) ? (json_decode(@file_get_contents($f) ?: '{}', true) ?: []) : [];
    $v = (string)($d['v'] ?? '');
    return ['v' => $v === '' ? '0' : $v, 'at' => (int)($d['at'] ?? 0)];
}
function site_version_bump() {
    $f = site_version_path();
    $now = time();
    $v = $now . '-' . mt_rand(1000, 9999);   // 同一秒点两次也要拿到不同的 token
    $tmp = $f . '.' . getmypid() . '.tmp';
    if (@file_put_contents($tmp, json_encode(['v' => $v, 'at' => $now])) !== false) @rename($tmp, $f);
    else @unlink($tmp);
    return ['v' => $v, 'at' => $now];
}
function live_read_map($f) { return is_file($f) ? (json_decode(@file_get_contents($f) ?: '{}', true) ?: []) : []; }

/* 门户心跳：和游戏心跳同一套「flock + tmp/rename」写法，读的人永远看不到半个文件 */
function live_portal_touch($sid, $u) {
    $f = live_portal_path();
    $now = time();
    $fp = @fopen(sys_get_temp_dir() . '/sx_portal_v1.lock', 'c');
    if (!$fp) return ['sessions' => 0, 'players' => []];
    flock($fp, LOCK_EX);
    $map = live_read_map($f);
    $map[$sid] = ['u' => $u, 't' => $now];
    foreach ($map as $k => $v) {
        if (!is_array($v) || !is_numeric($v['t'] ?? null) || ($now - (int)$v['t']) > 600) unset($map[$k]);
    }
    $tmp = $f . '.' . getmypid() . '.tmp';
    if (@file_put_contents($tmp, json_encode($map)) !== false) @rename($tmp, $f);
    else @unlink($tmp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return live_portal_stats($map, $now, 120);
}
function live_portal_stats($map, $now, $window = 90) {
    $sessions = 0; $players = [];
    foreach ($map as $v) {
        if (!is_array($v) || !is_numeric($v['t'] ?? null)) continue;
        if (($now - (int)$v['t']) > $window) continue;
        $sessions++;
        $u = trim((string)($v['u'] ?? ''));
        if ($u !== '') $players[strtolower($u)] = $u;
    }
    return ['sessions' => $sessions, 'players' => array_values($players)];
}
function live_online_usernames($window = 90) {
    return live_portal_stats(live_read_map(live_portal_path()), time(), $window)['players'];
}
function live_active_banner($pdo) {
    try {
        $st = $pdo->prepare("SELECT id, text, sender, created_at, until FROM live_feed
            WHERE kind = 'banner' AND until > ? ORDER BY id DESC LIMIT 1");
        $st->execute([time()]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return null;
        return ['id' => (int)$r['id'], 'text' => $r['text'], 'by' => $r['sender'],
                'created_at' => (int)$r['created_at'], 'until' => (int)$r['until']];
    } catch (Exception $e) { return null; }
}
/* 正在进行的活动事件（可以多个同时跑：每种类型各一条，extra 列存类型） */
function live_active_events($pdo) {
    try {
        $st = $pdo->prepare("SELECT id, text, sender, created_at, until, extra FROM live_feed
            WHERE kind = 'event' AND until > ? ORDER BY id DESC");
        $st->execute([time()]);
        $out = []; $seen = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $t = (string)$r['extra'];
            if (isset($seen[$t])) continue;          // 同类型只保留最新的那条
            $seen[$t] = 1;
            $out[] = ['id' => (int)$r['id'], 'type' => $t, 'text' => $r['text'], 'by' => $r['sender'],
                      'created_at' => (int)$r['created_at'], 'until' => (int)$r['until']];
        }
        return $out;
    } catch (Exception $e) { return []; }
}
/* 最新的那一条（兼容老调用点 / 老客户端） */
function live_active_event($pdo) {
    $all = live_active_events($pdo);
    return $all ? $all[0] : null;
}
/* 指定 id + 类型是否正在跑（活动可以重叠，所以按 id 精确匹配） */
function live_event_by_id($pdo, $id, $type) {
    foreach (live_active_events($pdo) as $e) {
        if ((int)$e['id'] === (int)$id && $e['type'] === $type) return $e;
    }
    return null;
}
const LIVE_EVENTS = ['taco_rain' => '🌮 Taco Rain', 'gift_belt' => '🎁 Present Conveyor',
                     'gingerbread_raid' => '🍪 Gingerbread Raid'];
const GINGERBREAD_BUFF_SECONDS = 60;   // 打碎姜饼后开启的 buff 时长
/* Present Conveyor：服务端掷骰发「传送带上会出现什么」，客户端负责动画。
   圣诞礼物（纯摆设）/ Polar Bear 3% / Ice Shard pointer 2% / Penguin King 0.9% / Present Ghost 0.1%
   注意：3+2+0.9+0.1 = 6%，所以礼物实际是 94%（你给的 95% 加总会到 101%）。
   想把礼物钉死在 95%，说一声，我把四个稀有按 2.5 / 1.67 / 0.75 / 0.08 缩放。 */
const BELT_MAX = 240;        // 每个活动每人最多生成 240 件
const BELT_GAP_MS = 900;     // 客户端约 950ms 生成一件，这里做服务端上限
const BELT_DROPS = [
    ['w' => 94000, 'k' => 'gift'],
    ['w' => 3000,  'k' => 'polar_bear'],
    ['w' => 2000,  'k' => 'ice_shard'],
    ['w' => 900,   'k' => 'penguin_king'],
    ['w' => 100,   'k' => 'present_ghost'],
];
function belt_roll_one() {
    $r = random_int(1, 100000);
    $acc = 0;
    foreach (BELT_DROPS as $d) {
        $acc += $d['w'];
        if ($r <= $acc) return $d['k'];
    }
    return 'gift';
}

/* Taco Rain 的接饼记账（公开接口，玩家点卷饼时调用）：
   - 每次 +5 ExamCoins，单个活动每人上限 120 个（600 币）
   - 服务端限速 220ms/个（客户端每 1.6s 批量上报一次，正常点击不会被限）
   - 计数写在 /tmp 里用 flock 做原子读改写，不碰 MySQL 热路径（写库 ~270ms） */
const TACO_MAX = 120;
const TACO_MIN_GAP_MS = 220;
/* 单个卷饼的掉落表（权重 0~100000）：
   90% 金币（max(5, 宠物每2分钟产出/20)）· 5% 钻石×5
   剩下 5%：taco mouse 25% / taco rat 40% / taco croc 25% / burrito mouse 4% / taco pizza dragon 5.9% / golden taco 0.1% */
const TACO_DROPS = [
    ['w' => 90000, 'k' => 'coins'],
    ['w' => 5000,  'k' => 'gems',   'v' => 5],
    ['w' => 1250,  'k' => 'cursor', 'id' => 'taco_mouse'],
    ['w' => 2000,  'k' => 'pet',    'id' => 'taco_rat'],
    ['w' => 1250,  'k' => 'pet',    'id' => 'taco_croc'],
    ['w' => 200,   'k' => 'cursor', 'id' => 'burrito_mouse'],
    ['w' => 295,   'k' => 'pet',    'id' => 'taco_pizza_dragon'],
    ['w' => 5,     'k' => 'item',   'id' => 'golden_taco'],
];
function taco_roll_one($py) {
    $r = random_int(1, 100000);
    $acc = 0;
    foreach (TACO_DROPS as $d) {
        $acc += $d['w'];
        if ($r <= $acc) {
            if ($d['k'] === 'coins') {
                // 宠物每 2 分钟的金币产出 / 20，最少 5
                $v = (int)round(max(0, $py) / 20);
                return ['k' => 'coins', 'v' => max(5, $v)];
            }
            $out = ['k' => $d['k']];
            if (isset($d['v'])) $out['v'] = $d['v'];
            if (isset($d['id'])) $out['id'] = $d['id'];
            return $out;
        }
    }
    return ['k' => 'coins', 'v' => 5];
}

$my_role = role_of($pdo, $me);
$need = function ($owner_only = false) use ($my_role) {
    if ($owner_only ? ($my_role !== 'owner') : (!$my_role)) {
        echo json_encode(['success' => false, 'message' => $owner_only
            ? 'Only the owner (Admin) can do that — other admins cannot add or remove admins.'
            : 'Admin permission required.']);
        exit;
    }
};

/* ---------------- public live (no auth): every player polls this ---------------- */
/* 心跳 + 当前公告 + 未领取的管理员奖励，一次请求全拿到（12s 一次） */
if ($action === 'portal_ping') {
    $sid = substr(preg_replace('/[^A-Za-z0-9_-]/', '', $_POST['sid'] ?? ''), 0, 40);
    if ($sid === '') { echo json_encode(['success' => false, 'message' => 'bad sid']); exit; }
    $u = substr(trim($_POST['u'] ?? ''), 0, 50);
    if ($u !== '') { try { if (!user_exists($pdo, $u)) $u = ''; } catch (Exception $e) { $u = ''; } }
    $st = live_portal_touch($sid, $u);
    $grants = [];
    if ($u !== '') {
        try {
            $q = $pdo->prepare("SELECT id, gtype, amount, item, item_name FROM live_grants
                WHERE username = ? AND acked = 0 ORDER BY id ASC LIMIT 20");
            $q->execute([$u]);
            $grants = $q->fetchAll(PDO::FETCH_ASSOC);
            foreach ($grants as &$g) { $g['id'] = (int)$g['id']; $g['amount'] = (int)$g['amount']; }
            unset($g);
        } catch (Exception $e) { $grants = []; }
    }
    $ver = site_version_info();
    $evs = live_active_events($pdo);
    echo json_encode(['success' => true, 'online' => $st['sessions'], 'players' => count($st['players']),
                      'banner' => live_active_banner($pdo), 'event' => $evs ? $evs[0] : null,
                      'events' => $evs, 'notice' => live_notice_info(),
                      'grants' => $grants, 'ver' => $ver['v'], 'server_ts' => time()]);
    exit;
}

if ($action === 'grant_ack') {
    $u = trim($_POST['u'] ?? '');
    $ids = array_values(array_filter(array_map('intval', explode(',', (string)($_POST['ids'] ?? ''))),
        function ($x) { return $x > 0; }));
    $ids = array_slice($ids, 0, 50);
    if ($u === '' || !$ids) { echo json_encode(['success' => false]); exit; }
    try {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stq = $pdo->prepare("UPDATE live_grants SET acked = 1 WHERE username = ? AND id IN ($in)");
        $stq->execute(array_merge([$u], $ids));
        echo json_encode(['success' => true, 'acked' => $stq->rowCount()]);
    } catch (Exception $e) { echo json_encode(['success' => false, 'message' => 'db']); }
    exit;
}

/* ---------------- ADMIN LIVE TAB ---------------- */
if ($action === 'live_state') {
    $need();
    touch_live($pdo);
    $now = time();
    $pstat = live_portal_stats(live_read_map(live_portal_path()), $now, 90);
    $games = [];
    foreach (live_read_map(sys_get_temp_dir() . '/sx_presence_v1.json') as $g => $sids) {
        if (!is_array($sids)) continue;
        $c = 0;
        foreach ($sids as $t) { if (is_numeric($t) && ($now - (int)$t) <= 150) $c++; }
        if ($c > 0) $games[] = ['f' => $g, 'online' => $c];
    }
    usort($games, function ($a, $b) { return $b['online'] - $a['online']; });
    $games = array_slice($games, 0, 8);

    $feed = [];
    $rows = $pdo->query("SELECT id, kind, text, sender, created_at, until, extra FROM live_feed
                         ORDER BY id DESC LIMIT 12")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        $feed[] = ['id' => (int)$r['id'], 'kind' => $r['kind'], 'text' => $r['text'], 'by' => $r['sender'],
                   'created_at' => (int)$r['created_at'], 'until' => (int)$r['until'], 'extra' => $r['extra']];
    }
    $pending = 0;
    try { $pending = (int)$pdo->query("SELECT COUNT(*) FROM live_grants WHERE acked = 0")->fetchColumn(); } catch (Exception $e) {}
    // 每个在跑的活动单独统计（/tmp 计数文件，活动 id 前缀；几毫秒，不查库）
    $evAll = live_active_events($pdo);
    $evStats = [];
    foreach ($evAll as $e) {
        $id = (int)$e['id'];
        if ($e['type'] === 'taco_rain') {
            $caught = 0; $paid = 0; $who = 0;
            foreach (glob(sys_get_temp_dir() . '/sx_taco_' . $id . '_*.json') ?: [] as $fp) {
                $d = json_decode(@file_get_contents($fp) ?: '{}', true) ?: [];
                $c = (int)($d['c'] ?? 0);
                if ($c > 0) { $caught += $c; $paid += (int)($d['g'] ?? 0); $who++; }
            }
            $evStats[$id] = ['kind' => 'taco', 'caught' => $caught, 'coins' => $paid, 'players' => $who];
        } elseif ($e['type'] === 'gift_belt') {
            $rolled = 0; $who = 0;
            foreach (glob(sys_get_temp_dir() . '/sx_belt_' . $id . '_*.json') ?: [] as $fp) {
                $d = json_decode(@file_get_contents($fp) ?: '{}', true) ?: [];
                $c = (int)($d['c'] ?? 0);
                if ($c > 0) { $rolled += $c; $who++; }
            }
            $evStats[$id] = ['kind' => 'belt', 'caught' => $rolled, 'coins' => 0, 'players' => $who];
        } elseif ($e['type'] === 'gingerbread_raid') {
            $evStats[$id] = ['kind' => 'raid', 'caught' => 0, 'coins' => 0, 'players' => 0];
        } elseif ($e['type'] === 'gingerbread') {
            $evStats[$id] = ['kind' => 'buff', 'caught' => 0, 'coins' => 0, 'players' => 0];
        }
    }
    $ver = site_version_info();
    echo json_encode(['success' => true, 'online' => $pstat, 'games' => $games,
                      'banner' => live_active_banner($pdo), 'event' => $evAll ? $evAll[0] : null,
                      'events' => $evAll, 'event_stats' => $evStats, 'notice' => live_notice_info(),
                      'ver' => $ver['v'], 'ver_at' => $ver['at'],
                      'feed' => $feed, 'pending_grants' => $pending, 'server_ts' => $now]);
    exit;
}

if ($action === 'live_broadcast') {
    $need();
    touch_live($pdo);
    $text = substr(trim($_POST['text'] ?? ''), 0, 240);
    if ($text === '') { echo json_encode(['success' => false, 'message' => 'Write a message first.']); exit; }
    $seconds = (int)($_POST['seconds'] ?? 60);
    if ($seconds < 15) $seconds = 15;
    if ($seconds > 3600) $seconds = 3600;
    $now = time();
    $st = $pdo->prepare("INSERT INTO live_feed (kind, text, sender, created_at, until) VALUES ('banner', ?, ?, ?, ?)");
    $st->execute([$text, $me, $now, $now + $seconds]);
    echo json_encode(['success' => true, 'id' => $pdo->lastInsertId(), 'until' => $now + $seconds,
                      'message' => 'Banner is live on every screen · ' . $seconds . 's']);
    exit;
}

if ($action === 'live_stop') {
    $need();
    touch_live($pdo);
    $st = $pdo->prepare("UPDATE live_feed SET until = ? WHERE kind = 'banner' AND until > ?");
    $st->execute([time(), time()]);
    echo json_encode(['success' => true, 'stopped' => $st->rowCount(), 'message' => 'Banner removed.']);
    exit;
}

/* ---------------- EVENTS (Taco Rain …) ---------------- */
if ($action === 'live_event_start') {
    $need();
    touch_live($pdo);
    $type = $_POST['etype'] ?? '';
    if (!isset(LIVE_EVENTS[$type])) {
        echo json_encode(['success' => false, 'message' => 'Unknown event.']); exit;
    }
    $minutes = (float)($_POST['minutes'] ?? 0);
    if ($minutes < 1) { echo json_encode(['success' => false, 'message' => 'Duration must be at least 1 minute.']); exit; }
    if ($minutes > 180) $minutes = 180;
    $seconds = (int)round($minutes * 60);
    $now = time();
    // 活动可以重叠（例如 Taco Rain 跑着的同时打姜饼），但同一种类型不能同时开两个
    foreach (live_active_events($pdo) as $e) {
        if ($e['type'] === $type) {
            echo json_encode(['success' => false, 'message' => LIVE_EVENTS[$type] . ' is already running — stop it first.']);
            exit;
        }
    }
    $st = $pdo->prepare("INSERT INTO live_feed (kind, text, sender, created_at, until, extra)
                         VALUES ('event', ?, ?, ?, ?, ?)");
    $st->execute([LIVE_EVENTS[$type], $me, $now, $now + $seconds, $type]);
    echo json_encode(['success' => true, 'id' => (int)$pdo->lastInsertId(), 'until' => $now + $seconds,
                      'minutes' => $minutes,
                      'message' => LIVE_EVENTS[$type] . ' is live for ' . rtrim(rtrim(number_format($minutes, 1), '0'), '.') . ' min.']);
    exit;
}

if ($action === 'live_event_stop') {
    $need();
    touch_live($pdo);
    $etype = trim((string)($_POST['etype'] ?? ''));
    if ($etype !== '') {
        // 只停这一类（活动可重叠，面板上每个活动一个 Stop）
        $st = $pdo->prepare("UPDATE live_feed SET until = ? WHERE kind = 'event' AND extra = ? AND until > ?");
        $st->execute([time(), $etype, time()]);
    } else {
        $st = $pdo->prepare("UPDATE live_feed SET until = ? WHERE kind = 'event' AND until > ?");
        $st->execute([time(), time()]);
    }
    echo json_encode(['success' => true, 'stopped' => $st->rowCount(),
                      'message' => $etype !== '' ? 'Event stopped.' : 'All events stopped.']);
    exit;
}

/* ---------------- SITE VERSION: 一键让所有打开的页面重新加载 ---------------- */
if ($action === 'site_version_bump') {
    $need();
    touch_live($pdo);
    $ver = site_version_bump();
    try {
        $st = $pdo->prepare("INSERT INTO live_feed (kind, text, sender, created_at, until, extra) VALUES ('version', ?, ?, ?, 0, '')");
        $st->execute(['✨ New site version pushed', $me, $ver['at']]);
    } catch (Exception $e) {}
    echo json_encode(['success' => true, 'version' => $ver['v'],
                      'message' => 'Pushed — every open page reloads within ~8 seconds.']);
    exit;
}

/* ---------------- 管理员快速信息：顶部金色横幅，客户端只显示 4 秒 ---------------- */
function live_notice_info() {
    $f = sys_get_temp_dir() . '/sx_notice.json';
    if (!is_file($f)) return null;
    $d = json_decode(@file_get_contents($f) ?: '', true);
    if (!is_array($d) || empty($d['id'])) return null;
    $age = time() - (int)($d['at'] ?? 0);
    if ($age > 600) return null;          // 10 分钟前的旧通知不再下发
    return ['id' => (string)$d['id'], 'text' => (string)($d['text'] ?? ''), 'at' => (int)($d['at'] ?? 0), 'age' => $age];
}
if ($action === 'live_notice') {
    $need();
    touch_live($pdo);
    $text = trim((string)($_POST['text'] ?? ''));
    if ($text === '') { echo json_encode(['success' => false, 'message' => 'Write the quick info first.']); exit; }
    if (function_exists('mb_substr')) $text = mb_substr($text, 0, 160); else $text = substr($text, 0, 160);
    $id = time() . '-' . mt_rand(1000, 9999);
    $now = time();
    @file_put_contents(sys_get_temp_dir() . '/sx_notice.json',
        json_encode(['id' => $id, 'text' => $text, 'at' => $now, 'by' => $me], JSON_UNESCAPED_UNICODE), LOCK_EX);
    echo json_encode(['success' => true, 'id' => $id, 'at' => $now,
                      'message' => 'Quick info sent — every open screen shows it for 4 seconds.']);
    exit;
}

/* ---------------- GINGERBREAD RAID: 打碎巨型姜饼 → 60 秒姜饼词条 buff ---------------- */
if ($action === 'gingerbread_smash') {
    $u  = substr(trim($_POST['u'] ?? ''), 0, 50);
    $ev = (int)($_POST['ev'] ?? 0);
    if ($u === '' || $ev <= 0 || !user_exists($pdo, $u)) {
        echo json_encode(['success' => false, 'message' => 'guest']); exit;
    }
    $cur = live_event_by_id($pdo, $ev, 'gingerbread_raid');
    if (!$cur) { echo json_encode(['success' => false, 'message' => 'noevent']); exit; }
    $now = time();
    // 原子抢：只有一个人能把「还在跑的 boss」收掉，避免两个人同时打碎开出两条 buff
    $upd = $pdo->prepare("UPDATE live_feed SET until = ? WHERE id = ? AND extra = 'gingerbread_raid' AND until > ?");
    $upd->execute([$now, $ev, $now]);
    if ($upd->rowCount() !== 1) {
        echo json_encode(['success' => false, 'message' => 'already']); exit;
    }
    $until = $now + GINGERBREAD_BUFF_SECONDS;
    $st = $pdo->prepare("INSERT INTO live_feed (kind, text, sender, created_at, until, extra)
                         VALUES ('event', '🍪 Gingerbread Time', ?, ?, ?, 'gingerbread')");
    $st->execute([$u, $now, $until]);
    echo json_encode(['success' => true, 'by' => $u, 'id' => (int)$pdo->lastInsertId(), 'until' => $until,
                      'seconds' => GINGERBREAD_BUFF_SECONDS,
                      'message' => 'Smashed! Gingerbread pets for ' . GINGERBREAD_BUFF_SECONDS . 's']);
    exit;
}

/* ---------------- PRESENT CONVEYOR: 服务端发牌（客户端只做动画） ---------------- */
if ($action === 'belt_roll') {
    $u  = substr(trim($_POST['u'] ?? ''), 0, 50);
    $ev = (int)($_POST['ev'] ?? 0);
    $n  = (int)($_POST['n'] ?? 0);
    if ($u === '' || $ev <= 0 || $n < 1 || !user_exists($pdo, $u)) {
        echo json_encode(['success' => false, 'items' => [], 'message' => 'guest']); exit;
    }
    $evRow = live_event_by_id($pdo, $ev, 'gift_belt');
    if (!$evRow) { echo json_encode(['success' => false, 'items' => [], 'message' => 'noevent']); exit; }
    $n = min(12, $n);
    $f  = sys_get_temp_dir() . '/sx_belt_' . $ev . '_' . substr(md5(strtolower($u)), 0, 16) . '.json';
    $lk = @fopen($f . '.lock', 'c');
    if (!$lk) { echo json_encode(['success' => false, 'items' => [], 'message' => 'busy']); exit; }
    flock($lk, LOCK_EX);
    $st = is_file($f) ? (json_decode(@file_get_contents($f) ?: '{}', true) ?: []) : [];
    $count = (int)($st['c'] ?? 0);
    $last  = (float)($st['t'] ?? 0);
    $now   = microtime(true);
    $rateAllowed = ($last > 0) ? ((int)floor(($now - $last) * 1000 / BELT_GAP_MS) + 2) : $n;
    $credit = min($n, $rateAllowed, BELT_MAX - $count);
    if ($credit < 0) $credit = 0;
    $items = [];
    for ($i = 0; $i < $credit; $i++) $items[] = ['i' => $count + $i + 1, 'k' => belt_roll_one()];
    if ($credit > 0) {
        $count += $credit;
        $tmp = $f . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, json_encode(['c' => $count, 't' => $now])) !== false) @rename($tmp, $f);
        else @unlink($tmp);
    }
    flock($lk, LOCK_UN); fclose($lk);
    if (mt_rand(1, 150) === 1) {
        foreach (glob(sys_get_temp_dir() . '/sx_belt_*.json') ?: [] as $old) {
            if (@filemtime($old) < time() - 259200) @unlink($old);
        }
    }
    echo json_encode(['success' => true, 'items' => $items, 'total' => $count, 'cap' => BELT_MAX,
                      'message' => $credit < $n ? 'limit' : 'ok']);
    exit;
}

/* ---------------- TACO RAIN: 接住卷饼 → 金币（服务端记账 + 限速 + 上限） ---------------- */
if ($action === 'taco_catch') {
    $u  = substr(trim($_POST['u'] ?? ''), 0, 50);
    $ev = (int)($_POST['ev'] ?? 0);
    $n  = (int)($_POST['n'] ?? 0);
    if ($u === '' || $ev <= 0 || $n < 1) {
        echo json_encode(['success' => false, 'credit' => 0, 'message' => 'guest']); exit;
    }
    if (!user_exists($pdo, $u)) {
        echo json_encode(['success' => false, 'credit' => 0, 'message' => 'guest']); exit;
    }
    $evRow = live_event_by_id($pdo, $ev, 'taco_rain');   // 只读：一次索引查询，不写库
    if (!$evRow) { echo json_encode(['success' => false, 'credit' => 0, 'message' => 'noevent']); exit; }
    $n = min(60, $n);   // 一次上报最多 60 个（正常 1.6s 最多十来个）
    $py = (int)($_POST['py'] ?? 0);
    if ($py < 0) $py = 0;
    if ($py > 20000) $py = 20000;   // 防作弊上限：单次金币奖励最多 1000
    $f  = sys_get_temp_dir() . '/sx_taco_' . $ev . '_' . substr(md5(strtolower($u)), 0, 16) . '.json';
    $lk = @fopen($f . '.lock', 'c');
    if (!$lk) { echo json_encode(['success' => false, 'credit' => 0, 'message' => 'busy']); exit; }
    flock($lk, LOCK_EX);
    $st = is_file($f) ? (json_decode(@file_get_contents($f) ?: '{}', true) ?: []) : [];
    $count = (int)($st['c'] ?? 0);
    $last  = (float)($st['t'] ?? 0);
    $now   = microtime(true);
    // 距上次上报已经过了多少「最小间隔」：新玩家 last=0 直接放行整批
    $rateAllowed = ($last > 0) ? ((int)floor(($now - $last) * 1000 / TACO_MIN_GAP_MS) + 1) : $n;
    $credit = min($n, $rateAllowed, TACO_MAX - $count);
    if ($credit < 0) $credit = 0;
    // 先掷骰，拿到这次实际付出去的金币，再和计数一起原子写回（面板统计要用 g）
    $rewards = [];
    $coins = 0;
    for ($i = 0; $i < $credit; $i++) {
        $r = taco_roll_one($py);
        if ($r['k'] === 'coins') $coins += (int)$r['v'];
        $rewards[] = $r;
    }
    if ($credit > 0) {
        $count += $credit;
        $paid = (int)($st['g'] ?? 0) + $coins;
        $tmp = $f . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, json_encode(['c' => $count, 't' => $now, 'g' => $paid])) !== false) @rename($tmp, $f);
        else @unlink($tmp);
    }
    flock($lk, LOCK_UN); fclose($lk);
    // 顺手清理：1/200 的请求删掉 3 天前的旧计数文件（每玩家每活动一个文件，否则会一直堆）
    if (mt_rand(1, 200) === 1) {
        foreach (glob(sys_get_temp_dir() . '/sx_taco_*.json') ?: [] as $old) {
            if (@filemtime($old) < time() - 259200) @unlink($old);
        }
    }
    echo json_encode(['success' => true, 'credit' => $credit, 'total' => $count, 'cap' => TACO_MAX,
                      'rewards' => $rewards, 'coins' => $coins,
                      'message' => $credit < $n ? 'limit' : 'ok']);
    exit;
}

if ($action === 'live_reward') {
    $need();
    touch_live($pdo);
    $type = $_POST['rtype'] ?? 'coins';
    if (!in_array($type, ['coins', 'gems', 'pet'], true)) $type = 'coins';
    $amount = (int)($_POST['amount'] ?? 0);
    $pet = preg_replace('/[^a-zA-Z0-9_-]/', '', $_POST['pet'] ?? '');
    $pet = substr($pet, 0, 40);
    $pet_name = substr(trim($_POST['pet_name'] ?? ''), 0, 80);
    if ($type === 'pet') {
        if ($pet === '') { echo json_encode(['success' => false, 'message' => 'Pick a pet from the shop.']); exit; }
    } else {
        if ($amount < 1) { echo json_encode(['success' => false, 'message' => 'Amount must be at least 1.']); exit; }
        if ($amount > 1000000) $amount = 1000000;
    }
    $names = live_online_usernames(90);
    if (!$names) { echo json_encode(['success' => false, 'message' => 'No signed-in players are online right now.']); exit; }
    $names = array_slice($names, 0, 500);
    $now = time();
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("INSERT INTO live_grants (username, gtype, amount, item, item_name, created_at)
                             VALUES (?, ?, ?, ?, ?, ?)");
        foreach ($names as $n) {
            $st->execute([$n, $type, $type === 'pet' ? 0 : $amount, $pet, $pet_name, $now]);
        }
        $what = $type === 'pet'
            ? '🐾 ' . ($pet_name !== '' ? $pet_name : $pet)
            : ($type === 'gems' ? '💎 ' . number_format($amount) . ' Gems' : '🪙 ' . number_format($amount) . ' ExamCoins');
        $feed = $pdo->prepare("INSERT INTO live_feed (kind, text, sender, created_at, until, extra) VALUES ('reward', ?, ?, ?, 0, ?)");
        $feed->execute([$what . ' → ' . count($names) . ' online player' . (count($names) === 1 ? '' : 's'),
                        $me, $now, implode(',', array_slice($names, 0, 30))]);
        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        echo json_encode(['success' => false, 'message' => 'Reward failed: ' . $e->getMessage()]);
        exit;
    }
    echo json_encode(['success' => true, 'count' => count($names), 'names' => array_slice($names, 0, 40),
                      'message' => 'Sent ' . ($type === 'pet' ? ($pet_name ?: $pet) : $amount . ' ' . $type)
                                  . ' to ' . count($names) . ' online player' . (count($names) === 1 ? '' : 's') . '.']);
    exit;
}

/* ---------------- who am I ---------------- */
if ($action === 'whoami') {
    touch_roles($pdo);
    $ban = active_ban($pdo, $me);
    echo json_encode([
        'success' => true,
        'username' => $me,
        'role' => $my_role,
        'role_label' => role_label($my_role),
        'is_owner' => $my_role === 'owner',
        'ban' => $ban ? [
            'until' => (int)$ban['until'],
            'reason' => $ban['reason'],
            'by' => $ban['banned_by'],
            'seconds_left' => max(0, (int)$ban['until'] - time()),
        ] : null,
        'server_ts' => time(),
    ]);
    exit;
}

/* ---------------- admins ---------------- */
if ($action === 'admins') {
    $need();
    touch_roles($pdo);
    $rows = $pdo->query("SELECT username, role, added_by, added_at FROM admin_roles ORDER BY role DESC, username ASC")->fetchAll(PDO::FETCH_ASSOC);
    $out = [['username' => OWNER, 'role' => 'owner', 'label' => 'Owner', 'added_by' => '—', 'added_at' => 0]];
    foreach ($rows as $r) {
        if ($r['username'] === OWNER) continue;
        $out[] = ['username' => $r['username'], 'role' => 'admin', 'label' => 'Admin',
                  'added_by' => $r['added_by'], 'added_at' => (int)$r['added_at']];
    }
    echo json_encode(['success' => true, 'admins' => $out, 'can_remove' => $my_role === 'owner']);
    exit;
}

if ($action === 'add_admin') {
    // 只有 Owner（账号 Admin）能加管理员；其他 admin 一律拒绝（这是本文件里
    // 唯一一个「admin 不能做、只有 owner 能做」的写操作，别退化成 $need()）
    $need(true);
    touch_roles($pdo);
    $target = trim($_POST['target'] ?? '');
    if ($target === '') { echo json_encode(['success' => false, 'message' => 'Enter a username.']); exit; }
    if (!user_exists($pdo, $target)) { echo json_encode(['success' => false, 'message' => 'No such player.']); exit; }
    if (role_of($pdo, $target) === 'owner') { echo json_encode(['success' => false, 'message' => 'The owner already holds the highest role.']); exit; }
    $st = $pdo->prepare("INSERT INTO admin_roles (username, role, added_by, added_at) VALUES (?, 'admin', ?, ?)
                         ON DUPLICATE KEY UPDATE role = 'admin', added_by = VALUES(added_by), added_at = VALUES(added_at)");
    $st->execute([$target, $me, time()]);
    echo json_encode(['success' => true, 'message' => $target . ' is now an admin.']);
    exit;
}

if ($action === 'remove_admin') {
    $need(true); // owner only
    touch_roles($pdo);
    $target = trim($_POST['target'] ?? '');
    if ($target === '') { echo json_encode(['success' => false, 'message' => 'Enter a username.']); exit; }
    if ($target === OWNER) { echo json_encode(['success' => false, 'message' => 'The owner cannot be demoted.']); exit; }
    $st = $pdo->prepare("DELETE FROM admin_roles WHERE username = ?");
    $st->execute([$target]);
    echo json_encode(['success' => true, 'removed' => $st->rowCount(), 'message' => $target . ' no longer has admin rights.']);
    exit;
}

/* ---------------- bans ---------------- */
if ($action === 'bans') {
    $need();
    touch_roles($pdo);
    $now = time();
    $st = $pdo->prepare("SELECT username, reason, banned_by, banned_at, until FROM player_bans WHERE until > ? ORDER BY until DESC LIMIT 200");
    $st->execute([$now]);
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rows[] = [
            'username' => $r['username'],
            'reason' => $r['reason'],
            'by' => $r['banned_by'],
            'until' => (int)$r['until'],
            'seconds_left' => max(0, (int)$r['until'] - $now),
        ];
    }
    echo json_encode(['success' => true, 'bans' => $rows, 'max_days' => MAX_BAN_DAYS, 'server_ts' => $now]);
    exit;
}

if ($action === 'ban') {
    $need();
    touch_roles($pdo);
    $target = trim($_POST['target'] ?? '');
    $days = (float)($_POST['days'] ?? 0);
    $reason = substr(trim($_POST['reason'] ?? ''), 0, 180);
    if ($target === '') { echo json_encode(['success' => false, 'message' => 'Enter a username.']); exit; }
    if ($target === OWNER || role_of($pdo, $target)) { echo json_encode(['success' => false, 'message' => 'Cannot ban an admin or the owner.']); exit; }
    if (!user_exists($pdo, $target)) { echo json_encode(['success' => false, 'message' => 'No such player.']); exit; }
    if ($days <= 0) { echo json_encode(['success' => false, 'message' => 'Duration must be greater than 0.']); exit; }
    if ($days > MAX_BAN_DAYS) { $days = MAX_BAN_DAYS; }
    // floor at 10 minutes so a typo cannot ban for 0s
    $seconds = max(600, (int)round($days * 86400));
    $until = time() + $seconds;
    $st = $pdo->prepare("INSERT INTO player_bans (username, reason, banned_by, banned_at, until) VALUES (?, ?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE reason = VALUES(reason), banned_by = VALUES(banned_by),
                         banned_at = VALUES(banned_at), until = VALUES(until)");
    $st->execute([$target, $reason, $me, time(), $until]);

    // 封禁同时把这个人含屏蔽词的消息删掉（封禁理由通常就是这些消息）
    $purged = 0;
    $words = @include __DIR__ . '/sc_words.php';
    if (is_array($words)) {
        try {
            $sel = $pdo->prepare("SELECT id, content FROM sc_messages WHERE sender = ?");
            $sel->execute([$target]);
            $del = $pdo->prepare("DELETE FROM sc_messages WHERE id = ?");
            foreach ($sel->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $txt = function_exists('mb_strtolower') ? mb_strtolower($row['content'], 'UTF-8') : strtolower($row['content']);
                $norm = ' ' . trim(preg_replace('/[^a-z0-9]+/', ' ', strtr($txt,
                    ['0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's', '@' => 'a', '$' => 's', '!' => 'i']))) . ' ';
                foreach ($words as $w) {
                    if (strpos($norm, ' ' . $w . ' ') !== false) { $del->execute([$row['id']]); $purged++; break; }
                }
            }
            $pdo->exec("DELETE v FROM sc_poll_votes v LEFT JOIN sc_messages m ON m.id = v.message_id WHERE m.id IS NULL");
        } catch (Exception $e) { }
    }

    echo json_encode(['success' => true, 'until' => $until, 'seconds' => $seconds, 'deleted' => $purged,
                      'message' => $target . ' banned for ' . round($seconds / 86400, 2) . ' days.'
                                   . ($purged ? ' ' . $purged . ' message(s) removed.' : '')]);
    exit;
}

if ($action === 'unban') {
    $need();
    touch_roles($pdo);
    $target = trim($_POST['target'] ?? '');
    if ($target === '') { echo json_encode(['success' => false, 'message' => 'Enter a username.']); exit; }
    $st = $pdo->prepare("DELETE FROM player_bans WHERE username = ?");
    $st->execute([$target]);
    echo json_encode(['success' => true, 'removed' => $st->rowCount(), 'message' => $target . ' unbanned.']);
    exit;
}

/* ---------------- players (picker) ---------------- */
if ($action === 'find_player') {
    $need();
    $q = trim($_POST['q'] ?? '');
    if ($q === '') { echo json_encode(['success' => true, 'players' => []]); exit; }
    $st = $pdo->prepare("SELECT username FROM users WHERE username LIKE ? ORDER BY username ASC LIMIT 8");
    $st->execute([$q . '%']);
    echo json_encode(['success' => true, 'players' => $st->fetchAll(PDO::FETCH_COLUMN)]);
    exit;
}

/* ---------------- global mail (same table as mailbox) ---------------- */
/* 一次性迁移：加 expires_at（毫秒时间戳，0 = 永不过期）。
   只在 owner 手动调用时跑，绝不放在 load/send 这种热路径里（DDL 会把 fpm 池拖死）。 */
if ($action === 'mail_migrate') {
    $need(true);
    $has = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'global_mail' AND COLUMN_NAME = 'expires_at'")->fetchColumn();
    if (!$has) $pdo->exec("ALTER TABLE global_mail ADD COLUMN expires_at BIGINT NOT NULL DEFAULT 0");
    echo json_encode(['success' => true, 'message' => $has ? 'already migrated' : 'expires_at added']);
    exit;
}

if ($action === 'mail_list') {
    $need();
    $rows = $pdo->query("SELECT id, sender, title, created_at, expires_at FROM global_mail ORDER BY id DESC LIMIT 100")
               ->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    $now = time();
    foreach ($rows as $r) {
        $exp = (int)$r['expires_at'];
        $out[] = ['id' => (int)$r['id'], 'sender' => $r['sender'], 'title' => $r['title'],
                  'created_at' => (int)$r['created_at'], 'expires_at' => $exp,
                  'expired' => ($exp > 0 && $exp <= $now),
                  'seconds_left' => ($exp > 0 ? max(0, $exp - $now) : 0)];
    }
    echo json_encode(['success' => true, 'mails' => $out, 'server_ts' => $now, 'is_owner' => $my_role === 'owner']);
    exit;
}

if ($action === 'mail_delete') {
    $need(true);
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) { echo json_encode(['success' => false, 'message' => 'Bad id.']); exit; }
    $st = $pdo->prepare("DELETE FROM global_mail WHERE id = ?");
    $st->execute([$id]);
    echo json_encode(['success' => true, 'deleted' => $st->rowCount(), 'message' => 'Mail #' . $id . ' deleted.']);
    exit;
}

if ($action === 'mail_clear') {
    $need(true);
    $st = $pdo->query("DELETE FROM global_mail");
    echo json_encode(['success' => true, 'deleted' => $st->rowCount(), 'message' => 'All global mail deleted.']);
    exit;
}

if ($action === 'mail_send') {
    $need();
    $title = substr(trim($_POST['title'] ?? 'Message'), 0, 120);
    $message = trim($_POST['message'] ?? '');
    $rtype = $_POST['reward_type'] ?? 'none';
    $ramount = trim($_POST['reward_amount'] ?? '');
    $rname = trim($_POST['reward_name'] ?? '');
    $days = (float)($_POST['days'] ?? 0);
    if ($message === '') { echo json_encode(['success' => false, 'message' => 'Message cannot be empty.']); exit; }
    // 邮件必须带持续时间：到点后所有玩家邮箱里都不再出现
    if ($days <= 0) { echo json_encode(['success' => false, 'message' => 'Set how long this mail should stay (duration is required).']); exit; }
    if ($days > MAX_MAIL_DAYS) $days = MAX_MAIL_DAYS;
    $seconds = max(MIN_MAIL_SECONDS, (int)round($days * 86400));
    $expires = time() + $seconds;
    if (!in_array($rtype, ['none', 'coins', 'gems', 'pet'], true)) $rtype = 'none';
    // 老库没有 expires_at 时用 INSERT 的降级路径，别让发信直接 500
    try {
        $st = $pdo->prepare("INSERT INTO global_mail (sender, title, message, reward_type, reward_amount, reward_name, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $st->execute([$me, $title, $message, $rtype, $ramount, $rname, $expires]);
    } catch (Exception $e) {
        $st = $pdo->prepare("INSERT INTO global_mail (sender, title, message, reward_type, reward_amount, reward_name) VALUES (?, ?, ?, ?, ?, ?)");
        $st->execute([$me, $title, $message, $rtype, $ramount, $rname]);
        echo json_encode(['success' => false, 'message' => 'Sent, but the expiry column is missing — run the mail migration first.']);
        exit;
    }
    echo json_encode(['success' => true, 'id' => $pdo->lastInsertId(), 'expires_at' => $expires,
                      'message' => 'Sent to all players · disappears in ' . round($seconds / 3600, 1) . 'h.']);
    exit;
}

echo json_encode(['success' => false, 'message' => 'Unknown action.']);
