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

/* Identity comes from the portal session (created by backend.php login/register).
   A username in the request body is never used for authentication. */
$__sx_action = $_POST['action'] ?? '';
if (!in_array($__sx_action, ['portal_ping', 'grant_ack'], true) && session_status() === PHP_SESSION_NONE) {
    $__sx_https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
    @ini_set('session.gc_maxlifetime', '2592000');
    session_set_cookie_params([
        'lifetime' => 2592000, 'path' => '/', 'secure' => $__sx_https,
        'httponly' => true, 'samesite' => 'Lax',
    ]);
    @session_start();
}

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
$me     = trim((string)($_SESSION['username'] ?? ''));   // session only — never trust POST username

// 超过 post_max_size 时 PHP 会把整个 $_POST 丢掉；别让上传静默变成 "Unknown action"
if ($action === '' && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    echo json_encode(['success' => false, 'message' => 'Upload too large for the server limit (post_max_size).']);
    exit;
}

function role_of($pdo, $username) {
    if ($username === '') return null;
    if ($username === OWNER) return 'owner';
    try {
        $st = $pdo->prepare("SELECT role FROM admin_roles WHERE username = ? LIMIT 1");
        $st->execute([$username]);
        $r = $st->fetchColumn();
        if ($r === 'owner') return 'owner';
        if ($r === 'developer') return 'developer';
        return $r === 'admin' ? 'admin' : null;
    } catch (Exception $e) { return null; }
}
function role_label($role) {
    if ($role === 'owner') return 'Owner';
    if ($role === 'admin') return 'Admin';
    return $role === 'developer' ? 'Developer' : '';
}
function user_exists($pdo, $username) {
    $st = $pdo->prepare("SELECT 1 FROM users WHERE username = ? LIMIT 1");
    $st->execute([$username]);
    return (bool)$st->fetchColumn();
}
function sx_stat_get($pdo, $k, $def = 0) {
    try {
        $q = $pdo->prepare("SELECT v FROM site_stats WHERE k = ?");
        $q->execute([$k]);
        $v = $q->fetchColumn();
        return $v === false ? $def : (int)$v;
    } catch (Exception $e) { return $def; }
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
    // who did what, so a suspicious unban/demotion leaves a trail
    $pdo->exec("CREATE TABLE IF NOT EXISTS admin_audit (id BIGINT AUTO_INCREMENT PRIMARY KEY,
        actor VARCHAR(50) NOT NULL, act VARCHAR(24) NOT NULL, target VARCHAR(200) DEFAULT '',
        detail VARCHAR(255) DEFAULT '', ts BIGINT NOT NULL, ip VARCHAR(64) DEFAULT '',
        KEY ts (ts))");
}
/* append one line to the admin trail; never let logging break the action */
function sx_audit($pdo, $actor, $act, $target = '', $detail = '') {
    try {
        $st = $pdo->prepare("INSERT INTO admin_audit (actor, act, target, detail, ts, ip) VALUES (?,?,?,?,?,?)");
        $ip = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '');
        if (strpos($ip, ',') !== false) { $parts = explode(',', $ip); $ip = trim(end($parts)); }
        $st->execute([substr((string)$actor, 0, 50), substr((string)$act, 0, 24),
                      substr((string)$target, 0, 200), substr((string)$detail, 0, 255),
                      time(), substr($ip, 0, 64)]);
    } catch (Exception $e) { }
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

/* --- daily unique accounts: everyone who was actually online today ---
   The first sighting of a user per day costs one INSERT; the temp map keeps
   every following heartbeat write-free (writes on this box are slow). */
function sx_seen_path() { return sys_get_temp_dir() . '/sx_seen_' . date('Ymd') . '.json'; }
function sx_seen_today($pdo, $u) {
    static $map = null;
    if ($map === null) {
        $f = sx_seen_path();
        $map = is_file($f) ? (json_decode(@file_get_contents($f) ?: '{}', true) ?: []) : [];
    }
    if (isset($map[$u])) return;
    $map[$u] = time();
    @file_put_contents(sx_seen_path(), json_encode($map), LOCK_EX);
    try {
        $st = $pdo->prepare("INSERT IGNORE INTO user_daily (d, username, first_seen) VALUES (?, ?, ?)");
        $st->execute([date('Y-m-d'), $u, time()]);
    } catch (Exception $e) {}
}

/* --- peak concurrent sessions, sampled at most once a minute --- */
function sx_peak_sample($pdo, $online) {
    $online = (int)$online;
    if ($online <= 0) return;
    $f = sys_get_temp_dir() . '/sx_peak_sample_ts';
    $last = is_file($f) ? (int)@file_get_contents($f) : 0;
    if (time() - $last < 60) return;
    @file_put_contents($f, (string)time(), LOCK_EX);
    try {
        $st = $pdo->prepare("INSERT INTO site_daily (d, peak_online, peak_at) VALUES (?, ?, NOW())
            ON DUPLICATE KEY UPDATE
              peak_at = IF(VALUES(peak_online) > peak_online, NOW(), peak_at),
              peak_online = GREATEST(peak_online, VALUES(peak_online))");
        $st->execute([date('Y-m-d'), $online]);
    } catch (Exception $e) {}
}

/* --- tiny JSON POST helper (curl when available) --- */
function sx_post_json($url, $payload, $timeout = 10) {
    $body = json_encode($payload);
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_TIMEOUT => $timeout,
        ]);
        $res = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ($res !== false && $code === 200) ? $res : false;
    }
    $ctx = stream_context_create(['http' => [
        'method' => 'POST', 'header' => "Content-Type: application/json\r\n",
        'content' => $body, 'timeout' => $timeout,
    ]]);
    return @file_get_contents($url, false, $ctx);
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
                     'gingerbread_raid' => '🍪 Gingerbread Raid',
                     'treasure_time' => '🎁 Treasure Time',
                     'wild_rush' => '🐾 Wild Rush',
                     'thunderstorm' => '⚡ Thunderstorm'];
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
$need = function ($owner_only = false) use ($my_role, $me, $pdo) {
    if ($me === '') {
        echo json_encode(['success' => false, 'login_required' => true,
                          'message' => 'Session expired — please log in again from the portal.']);
        exit;
    }
    if (!$my_role) {
        echo json_encode(['success' => false, 'message' => 'Admin permission required.']);
        exit;
    }
    /* a banned account must not keep admin powers (owner can never be banned) */
    if ($my_role !== 'owner') {
        $b = active_ban($pdo, $me);
        if ($b) {
            echo json_encode(['success' => false, 'banned' => true, 'ban' => [
                'until' => (int)$b['until'], 'reason' => $b['reason'], 'by' => $b['banned_by'],
                'seconds_left' => max(0, (int)$b['until'] - time()),
            ]]);
            exit;
        }
    }
    if ($owner_only && $my_role !== 'owner') {
        echo json_encode(['success' => false, 'message' => 'Only the owner (Admin) can do that.']);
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
    if ($u !== '') sx_seen_today($pdo, $u);
    sx_peak_sample($pdo, (int)$st['sessions']);
    $grants = [];
    if ($u !== '' && active_ban($pdo, $u)) $u = '';   // banned: no presence, no rewards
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
                      'grants' => $grants, 'ver' => $ver['v'], 'server_ts' => time(),
                      'abuse_at' => sx_stat_get($pdo, 'abuse_at')]);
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
                      'feed' => $feed, 'pending_grants' => $pending, 'server_ts' => $now,
                      'abuse_at' => sx_stat_get($pdo, 'abuse_at')]);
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
    if ($u === '' || $ev <= 0 || !user_exists($pdo, $u) || active_ban($pdo, $u)) {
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
    if ($u === '' || $ev <= 0 || $n < 1 || !user_exists($pdo, $u) || active_ban($pdo, $u)) {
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
    if (!user_exists($pdo, $u) || active_ban($pdo, $u)) {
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
    sx_audit($pdo, $me, 'live_reward', 'online x' . count($names),
             $type . '=' . ($type === 'pet' ? $pet : $amount));
    echo json_encode(['success' => true, 'count' => count($names), 'names' => array_slice($names, 0, 40),
                      'message' => 'Sent ' . ($type === 'pet' ? ($pet_name ?: $pet) : $amount . ' ' . $type)
                                  . ' to ' . count($names) . ' online player' . (count($names) === 1 ? '' : 's') . '.']);
    exit;
}

/* ---------------- who am I ---------------- */
if ($action === 'whoami') {
    if ($me === '') {
        echo json_encode(['success' => false, 'login_required' => true, 'role' => null,
                          'message' => 'Not logged in.']);
        exit;
    }
    /* no touch_roles() here: whoami runs on every page load (and every 60s poll),
       and three CREATE TABLE IF NOT EXISTS per call is DDL on the hot path.
       role_of()/active_ban() already swallow a missing table. */
    $ban = active_ban($pdo, $me);
    echo json_encode([
        'success' => true,
        'username' => $me,
        'role' => $my_role,
        'role_label' => role_label($my_role),
        'is_owner' => $my_role === 'owner',
        'can_add_admins' => $my_role === 'owner',
        'can_remove_admins' => ($my_role === 'owner' || $my_role === 'developer'),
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
        $role = ($r['role'] === 'developer') ? 'developer' : 'admin';
        $out[] = ['username' => $r['username'], 'role' => $role, 'label' => role_label($role),
                  'added_by' => $r['added_by'], 'added_at' => (int)$r['added_at']];
    }
    echo json_encode([
        'success' => true, 'admins' => $out,
        'my_role' => $my_role,
        'can_add' => $my_role === 'owner',                              // only the owner adds people
        'can_remove' => ($my_role === 'owner' || $my_role === 'developer'), // Developers remove admins
    ]);
    exit;
}

if ($action === 'add_admin') {
    // 只有 Owner（账号 Admin）能加人 / 改头衔；其他 admin、Developer 一律拒绝。
    // role: admin（默认）或 developer；对已是 developer 的人再 add 一次 role=admin 就是升级为 Admin。
    $need(true);
    touch_roles($pdo);
    $target = trim($_POST['target'] ?? '');
    $role = (($_POST['role'] ?? 'admin') === 'developer') ? 'developer' : 'admin';
    $label = role_label($role);
    if ($target === '') { echo json_encode(['success' => false, 'message' => 'Enter a username.']); exit; }
    if (!user_exists($pdo, $target)) { echo json_encode(['success' => false, 'message' => 'No such player.']); exit; }
    if (role_of($pdo, $target) === 'owner') { echo json_encode(['success' => false, 'message' => 'The owner already holds the highest role.']); exit; }
    $st = $pdo->prepare("INSERT INTO admin_roles (username, role, added_by, added_at) VALUES (?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE role = VALUES(role), added_by = VALUES(added_by), added_at = VALUES(added_at)");
    $st->execute([$target, $role, $me, time()]);
    sx_audit($pdo, $me, 'add_admin', $target, 'role=' . $role);
    echo json_encode(['success' => true, 'role' => $role, 'message' => $target . ' is now ' . ($role === 'admin' ? 'an admin' : 'a Developer') . '.']);
    exit;
}

if ($action === 'remove_admin') {
    $need();   // owner or developer (Developers may remove admins, never add them)
    if (!in_array($my_role, ['owner', 'developer'], true)) {
        echo json_encode(['success' => false, 'message' => 'Only the owner or a Developer can remove admins.']);
        exit;
    }
    touch_roles($pdo);
    $target = trim($_POST['target'] ?? '');
    if ($target === '') { echo json_encode(['success' => false, 'message' => 'Enter a username.']); exit; }
    if ($target === OWNER) { echo json_encode(['success' => false, 'message' => 'The owner cannot be demoted.']); exit; }
    $trole = role_of($pdo, $target);
    if ($my_role === 'developer' && $trole !== 'admin') {
        echo json_encode(['success' => false, 'message' => 'Developers can only remove admins.']);
        exit;
    }
    $st = $pdo->prepare("DELETE FROM admin_roles WHERE username = ?");
    $st->execute([$target]);
    sx_audit($pdo, $me, 'remove_admin', $target, 'removed=' . $st->rowCount() . ' role=' . (string)$trole);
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
    sx_audit($pdo, $me, 'ban', $target, 'days=' . round($seconds / 86400, 2) . ' reason=' . $reason);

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
                $norm = ' ' . trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', strtr($txt,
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
    sx_audit($pdo, $me, 'unban', $target, 'removed=' . $st->rowCount());
    echo json_encode(['success' => true, 'removed' => $st->rowCount(), 'message' => $target . ' unbanned.']);
    exit;
}

/* recent admin actions — owner/admin only; lets you see who unbanned/demoted whom */
if ($action === 'audit_list') {
    $need();
    touch_roles($pdo);
    $rows = [];
    try {
        foreach ($pdo->query("SELECT actor, act, target, detail, ts, ip FROM admin_audit ORDER BY id DESC LIMIT 120") as $r) {
            $rows[] = ['actor' => $r['actor'], 'act' => $r['act'], 'target' => $r['target'],
                       'detail' => $r['detail'], 'ts' => (int)$r['ts'], 'ip' => $r['ip']];
        }
    } catch (Exception $e) { }
    echo json_encode(['success' => true, 'actions' => $rows, 'server_ts' => time()]);
    exit;
}

/* ---------------- item ownership overview (admin panel → Items) ----------------
   Read-only aggregate over every account: how many of each special item exist,
   how many accounts hold it, and exactly who they are. Tokens count as items. */
if ($action === 'items_overview') {
    $need();
    $items = [];
    $tok = [
        'rainbow' => ['total' => 0, 'accounts' => 0, 'owners' => []],
        'gold'    => ['total' => 0, 'accounts' => 0, 'owners' => []],
    ];
    $scanned = 0; $withItems = 0; $ownerCap = 300;
    $lower = function ($s) { return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s); };
    try {
        $st = $pdo->query("SELECT username, owned_items, rainbow_tokens, gold_tokens FROM users");
        foreach ($st as $r) {
            $scanned++;
            $u = (string)$r['username'];
            foreach (['rainbow' => 'rainbow_tokens', 'gold' => 'gold_tokens'] as $tk => $col) {
                $n = (int)$r[$col];
                if ($n > 0) {
                    $tok[$tk]['total'] += $n;
                    $tok[$tk]['accounts']++;
                    if (count($tok[$tk]['owners']) < $ownerCap) $tok[$tk]['owners'][] = ['u' => $u, 'n' => $n];
                }
            }
            $arr = json_decode((string)$r['owned_items'], true);
            if (!is_array($arr) || !$arr) continue;
            $withItems++;
            $per = [];
            foreach ($arr as $it) {
                if (!is_string($it)) continue;
                $it = trim($it);
                if ($it === '') continue;
                $k = $lower($it);
                if (!isset($items[$k])) $items[$k] = ['label' => $it, 'labels' => [], 'qty' => 0, 'accounts' => 0, 'owners' => []];
                $items[$k]['labels'][$it] = ($items[$k]['labels'][$it] ?? 0) + 1;
                $per[$k] = ($per[$k] ?? 0) + 1;
            }
            foreach ($per as $k => $n) {
                $items[$k]['qty'] += $n;
                $items[$k]['accounts']++;
                if (count($items[$k]['owners']) < $ownerCap) $items[$k]['owners'][] = ['u' => $u, 'n' => $n];
            }
        }
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => 'Could not read inventories: ' . $e->getMessage()]);
        exit;
    }
    $out = [];
    foreach ($items as $k => $v) {
        arsort($v['labels']);
        $labels = array_keys($v['labels']);
        $out[] = [
            'id' => $k,
            'label' => $labels[0] ?? $v['label'],
            'variants' => array_slice($labels, 1),
            'qty' => $v['qty'],
            'accounts' => $v['accounts'],
            'owners' => $v['owners'],
        ];
    }
    usort($out, function ($a, $b) { return $b['qty'] <=> $a['qty']; });
    echo json_encode([
        'success' => true, 'scanned' => $scanned, 'with_items' => $withItems,
        'items' => $out, 'tokens' => $tok, 'server_ts' => time(),
    ]);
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


/* ---------------- account browser (Stats → Browse account) ----------------
   Read-only deep view of one account: identity, money, pets, chests, bans,
   recorded IPs + geo, and console-cheat flags. No password hash ever leaves. */
if ($action === 'account_browse') {
    $need();
    $target = trim((string)($_POST['target'] ?? ''));
    if ($target === '') { echo json_encode(['success' => false, 'message' => 'Enter a username.']); exit; }
    try {
        $st = $pdo->prepare("SELECT id, username, coins, gems, playtime, owned_pets, pet_ages, active_pet,
                owned_cursors, equipped_cursor, owned_items, owned_chests, prestige_level,
                rainbow_tokens, gold_tokens, sakura_coins, last_online, game_stats, team, profile_pic,
                email, email_verified, boost_end FROM users WHERE username = ? LIMIT 1");
        $st->execute([$target]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) { echo json_encode(['success' => false, 'message' => 'No such account.']); exit; }

        $ages = json_decode((string)($row['pet_ages'] ?? '{}'), true) ?: [];
        $pets = json_decode((string)($row['owned_pets'] ?? '[]'), true) ?: [];
        $curs = json_decode((string)($row['owned_cursors'] ?? '[]'), true) ?: [];
        $items = json_decode((string)($row['owned_items'] ?? '[]'), true) ?: [];
        $chestRow = null;
        try {
            $q = $pdo->prepare("SELECT stock, games FROM user_chests WHERE username = ? LIMIT 1");
            $q->execute([$target]);
            $chestRow = $q->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Exception $e) {}
        $chest = [
            'stock' => (int)($chestRow['stock'] ?? 0),
            'games' => count(json_decode((string)($chestRow['games'] ?? '[]'), true) ?: []),
        ];

        $ban = null;
        try {
            $q = $pdo->prepare("SELECT reason, banned_by, banned_at, until FROM player_bans WHERE username = ? ORDER BY until DESC LIMIT 1");
            $q->execute([$target]);
            $b = $q->fetch(PDO::FETCH_ASSOC);
            if ($b) $ban = ['reason' => $b['reason'], 'by' => $b['banned_by'], 'until' => (int)$b['until'],
                            'active' => (int)$b['until'] > time(), 'seconds_left' => max(0, (int)$b['until'] - time())];
        } catch (Exception $e) {}
        $banHistory = [];
        $banCount = 0;
        try {
            $q = $pdo->prepare("SELECT COUNT(*) FROM admin_audit WHERE target = ? AND act IN ('ban','auto_ban_chat')");
            $q->execute([$target]);
            $banCount = (int)$q->fetchColumn();
            $q = $pdo->prepare("SELECT act, actor, detail, ts FROM admin_audit WHERE target = ? AND act IN ('ban','auto_ban_chat') ORDER BY id DESC LIMIT 12");
            $q->execute([$target]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $h) {
                $banHistory[] = ['act' => $h['act'], 'by' => $h['actor'], 'detail' => $h['detail'], 'ts' => (int)$h['ts']];
            }
        } catch (Exception $e) {}

        $ips = [];
        try {
            $q = $pdo->prepare("SELECT ip_address, last_updated FROM user_ips WHERE username = ? ORDER BY last_updated DESC LIMIT 20");
            $q->execute([$target]);
            $geoStmt = $pdo->prepare("SELECT country, country_code, region, city, isp FROM ip_geo WHERE ip = ? LIMIT 1");
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $geo = null;
                try { $geoStmt->execute([$r['ip_address']]); $geo = $geoStmt->fetch(PDO::FETCH_ASSOC) ?: null; } catch (Exception $e) {}
                $ips[] = ['ip' => $r['ip_address'], 'last' => (int)$r['last_updated'], 'geo' => $geo];
            }
        } catch (Exception $e) {}

        $flags = [];
        try {
            $q = $pdo->prepare("SELECT detail, ts FROM admin_audit WHERE target = ? AND act = 'coin_spike' ORDER BY id DESC LIMIT 10");
            $q->execute([$target]);
            $flags = $q->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {}

        $games = [];
        $gs = json_decode((string)($row['game_stats'] ?? '{}'), true);
        if (is_array($gs)) {
            foreach ($gs as $f => $v) {
                $sec = is_array($v) ? (int)($v['playtime'] ?? 0) : (int)$v;
                if ($sec > 0) $games[] = ['f' => (string)$f, 'sec' => $sec];
            }
            usort($games, function ($a, $b) { return $b['sec'] <=> $a['sec']; });
            $games = array_slice($games, 0, 6);
        }

        $petList = [];
        foreach ($pets as $pid) {
            $pid = (string)$pid;
            $petList[] = ['id' => $pid, 'age' => (int)($ages[$pid] ?? 0)];
        }

        echo json_encode([
            'success' => true,
            'account' => [
                'id' => (int)$row['id'], 'username' => $row['username'], 'role' => role_of($pdo, $row['username']),
                'last_online' => (int)$row['last_online'], 'playtime' => (int)$row['playtime'],
                'prestige' => (int)$row['prestige_level'], 'team' => (string)$row['team'],
                'email' => (string)$row['email'], 'email_verified' => (int)$row['email_verified'] === 1,
                'boost_end' => (int)$row['boost_end'],
            ],
            'money' => ['coins' => (int)$row['coins'], 'gems' => (int)$row['gems'], 'sakura' => (int)$row['sakura_coins'],
                        'rainbow' => (int)$row['rainbow_tokens'], 'gold' => (int)$row['gold_tokens']],
            'pets' => ['count' => count($petList), 'active' => (string)$row['active_pet'], 'list' => $petList, 'cap' => 50],
            'inventory' => ['cursors' => $curs, 'items' => $items, 'equipped_cursor' => (string)$row['equipped_cursor'],
                            'owned_chests' => json_decode((string)($row['owned_chests'] ?? '{}'), true) ?: []],
            'chests' => $chest,
            'ban' => $ban, 'ban_count' => $banCount, 'ban_history' => $banHistory,
            'ips' => $ips, 'flags' => $flags, 'games' => $games,
        ]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => 'Could not load that account.']);
    }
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
        sx_audit($pdo, $me, 'mail_send', 'ALL', $title . ' · ' . $rtype . ' ' . $ramount);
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

/* ---------------- uploads: PNG/GIF images + hosted HTML pages ---------------- */
const UPLOAD_DIR   = 'uploads';
const UPLOAD_IMG_MAX  = 10485760;  // 10 MB
const UPLOAD_HTML_MAX = 2097152;   // 2 MB

function up_dir() {
    $d = __DIR__ . '/' . UPLOAD_DIR;
    if (!is_dir($d)) @mkdir($d, 0777, true);
    return $d;
}
function up_ext_ok($ext) { return in_array($ext, ['png', 'gif', 'html', 'htm'], true); }
function up_kind($ext) { return ($ext === 'png' || $ext === 'gif') ? 'image' : 'html'; }
function up_slug($raw, $ext) {
    $base = preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', (string)$raw);
    $base = strtolower($base);
    $base = preg_replace('/[^a-z0-9_-]+/', '-', $base);
    $base = trim($base, '-_');
    if ($base === '') $base = 'asset-' . date('Ymd-His');
    return substr($base, 0, 48) . '.' . $ext;
}
function up_unique($dir, $name) {
    $ext = pathinfo($name, PATHINFO_EXTENSION);
    $base = pathinfo($name, PATHINFO_FILENAME);
    $n = $name; $i = 2;
    while (file_exists($dir . '/' . $n) && $i <= 999) { $n = $base . '-' . $i . '.' . $ext; $i++; }
    return $n;
}
function up_out($dir, $name) {
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    return ['success' => true, 'name' => $name, 'url' => '/uploads/' . rawurlencode($name),
            'size' => (int)@filesize($dir . '/' . $name), 'kind' => up_kind($ext)];
}

if ($action === 'assets_list') {
    $need();
    $dir = up_dir();
    $out = [];
    foreach ((scandir($dir) ?: []) as $f) {
        if ($f === '.' || $f === '..') continue;
        $p = $dir . '/' . $f;
        if (!is_file($p)) continue;
        $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
        if (!up_ext_ok($ext)) continue;
        $out[] = ['name' => $f, 'url' => '/uploads/' . rawurlencode($f),
                  'size' => (int)@filesize($p), 'mtime' => (int)@filemtime($p), 'kind' => up_kind($ext)];
    }
    usort($out, function ($a, $b) { return $b['mtime'] <=> $a['mtime']; });
    echo json_encode(['success' => true, 'assets' => array_slice($out, 0, 200),
        'limits' => ['upload_max_filesize' => ini_get('upload_max_filesize'),
                     'post_max_size' => ini_get('post_max_size')]]);
    exit;
}

if ($action === 'asset_upload') {
    $need();
    $dir = up_dir();
    if (!is_dir($dir) || !is_writable($dir)) {
        echo json_encode(['success' => false, 'message' => 'Upload folder is not writable on the server.']); exit;
    }
    $want = trim((string)($_POST['name'] ?? ''));

    // A) HTML pasted into the textarea
    $code = isset($_POST['html']) ? (string)$_POST['html'] : '';
    if ($code !== '') {
        if (strlen($code) > UPLOAD_HTML_MAX) {
            echo json_encode(['success' => false, 'message' => 'HTML code is too large (max 2 MB).']); exit;
        }
        if (stripos($code, '<') === false) {
            echo json_encode(['success' => false, 'message' => 'That does not look like HTML (no tags found).']); exit;
        }
        $name = up_unique($dir, up_slug($want !== '' ? $want : 'page', 'html'));
        if (@file_put_contents($dir . '/' . $name, $code) === false) {
            echo json_encode(['success' => false, 'message' => 'Could not write the file.']); exit;
        }
        @chmod($dir . '/' . $name, 0644);
        $o = up_out($dir, $name);
        $o['message'] = 'Saved ' . $name;
        echo json_encode($o); exit;
    }

    // B) uploaded file
    if (empty($_FILES['file']) || !isset($_FILES['file']['error'])) {
        echo json_encode(['success' => false, 'message' => 'Choose a PNG, GIF or HTML file first.']); exit;
    }
    $f = $_FILES['file'];
    $err = (int)$f['error'];
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        echo json_encode(['success' => false, 'message' => 'File is larger than the server allows (upload_max_filesize).']); exit;
    }
    if ($err === UPLOAD_ERR_NO_FILE) {
        echo json_encode(['success' => false, 'message' => 'No file received.']); exit;
    }
    if ($err !== UPLOAD_ERR_OK) {
        echo json_encode(['success' => false, 'message' => 'Upload failed (error ' . $err . ').']); exit;
    }
    $orig = (string)($f['name'] ?? '');
    $ext  = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
    if (!up_ext_ok($ext)) {
        echo json_encode(['success' => false, 'message' => 'Only PNG, GIF or HTML files are allowed.']); exit;
    }
    $isImg = ($ext === 'png' || $ext === 'gif');
    $size  = (int)$f['size'];
    if ($size <= 0) { echo json_encode(['success' => false, 'message' => 'That file looks empty.']); exit; }
    if ($size > ($isImg ? UPLOAD_IMG_MAX : UPLOAD_HTML_MAX)) {
        echo json_encode(['success' => false, 'message' => $isImg ? 'Image is too large (max 10 MB).' : 'HTML file is too large (max 2 MB).']); exit;
    }
    if (!is_uploaded_file($f['tmp_name'])) {
        echo json_encode(['success' => false, 'message' => 'Upload could not be verified.']); exit;
    }
    $data = @file_get_contents($f['tmp_name']);
    if ($data === false || strlen($data) === 0) {
        echo json_encode(['success' => false, 'message' => 'Could not read the uploaded file.']); exit;
    }
    if ($ext === 'png' && substr($data, 0, 8) !== "\x89PNG\r\n\x1a\n") {
        echo json_encode(['success' => false, 'message' => 'That file is not a valid PNG.']); exit;
    }
    if ($ext === 'gif' && substr($data, 0, 6) !== 'GIF87a' && substr($data, 0, 6) !== 'GIF89a') {
        echo json_encode(['success' => false, 'message' => 'That file is not a valid GIF.']); exit;
    }
    if (!$isImg && stripos($data, '<') === false) {
        echo json_encode(['success' => false, 'message' => 'That does not look like HTML.']); exit;
    }
    $saveExt = ($ext === 'htm') ? 'html' : $ext;
    $name = up_unique($dir, up_slug($want !== '' ? $want : $orig, $saveExt));
    if (!@move_uploaded_file($f['tmp_name'], $dir . '/' . $name)) {
        echo json_encode(['success' => false, 'message' => 'Could not save the upload.']); exit;
    }
    @chmod($dir . '/' . $name, 0644);
    $o = up_out($dir, $name);
    $o['message'] = 'Uploaded ' . $name;
    echo json_encode($o); exit;
}

if ($action === 'asset_delete') {
    $need();
    $name = basename((string)($_POST['name'] ?? ''));
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,80}$/', $name)) {
        echo json_encode(['success' => false, 'message' => 'Invalid file name.']); exit;
    }
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (!up_ext_ok($ext)) {
        echo json_encode(['success' => false, 'message' => 'Invalid file type.']); exit;
    }
    $p = up_dir() . '/' . $name;
    if (!is_file($p)) { echo json_encode(['success' => false, 'message' => 'File not found.']); exit; }
    if (!@unlink($p)) { echo json_encode(['success' => false, 'message' => 'Could not delete the file.']); exit; }
    echo json_encode(['success' => true, 'message' => 'Deleted ' . $name]); exit;
}

/* ---------------- ADMIN ABUSE EVENT COUNTDOWN ---------------- */
if ($action === 'abuse_set') {
    $need();
    $ts = (int)($_POST['ts'] ?? 0);
    if ($ts < 0) $ts = 0;
    try {
        $st = $pdo->prepare("INSERT INTO site_stats (k, v) VALUES ('abuse_at', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)");
        $st->execute([$ts]);
        echo json_encode(['success' => true, 'abuse_at' => $ts]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => 'Could not save the countdown.']);
    }
    exit;
}

/* ---------------- STATS: accounts + IP locations ---------------- */
if ($action === 'insights') {
    $need();
    $today    = date('Y-m-d');
    $dayStart = strtotime('today');

    $totalUsers = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();

    $todayOnline = 0;
    try {
        $q = $pdo->prepare("SELECT COUNT(*) FROM user_daily WHERE d = ?");
        $q->execute([$today]);
        $todayOnline = (int)$q->fetchColumn();
    } catch (Exception $e) {}

    $todaySaved = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE last_online >= " . ($dayStart * 1000))->fetchColumn();

    $peak = ['peak_online' => 0, 'peak_ts' => null];
    try {
        $q = $pdo->prepare("SELECT peak_online, UNIX_TIMESTAMP(peak_at) AS peak_ts FROM site_daily WHERE d = ?");
        $q->execute([$today]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        if ($r) $peak = $r;
    } catch (Exception $e) {}

    $nowStats = live_portal_stats(live_read_map(live_portal_path()), time(), 90);

    $geo = [];
    try {
        foreach ($pdo->query("SELECT ip, country, country_code, region, city, isp FROM ip_geo") as $g) $geo[$g['ip']] = $g;
    } catch (Exception $e) {}

    // group in PHP: GROUP_CONCAT would truncate the big shared-IP lists
    $byIp = [];
    foreach ($pdo->query("SELECT username, ip_address, last_updated FROM user_ips ORDER BY username") as $r) {
        $ip = (string)$r['ip_address'];
        if (!isset($byIp[$ip])) $byIp[$ip] = ['ip' => $ip, 'accounts' => 0, 'last_seen' => 0, 'usernames' => []];
        $byIp[$ip]['accounts']++;
        $byIp[$ip]['last_seen'] = max($byIp[$ip]['last_seen'], (int)$r['last_updated']);
        $byIp[$ip]['usernames'][] = (string)$r['username'];
    }
    $ips = [];
    $missing = 0;
    foreach ($byIp as $ip => $x) {
        $public = (bool)filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        if ($public && !isset($geo[$ip])) $missing++;
        $x['public'] = $public;
        $x['geo'] = $geo[$ip] ?? null;
        $ips[] = $x;
    }
    usort($ips, function ($a, $b) {
        if ($a['accounts'] !== $b['accounts']) return $b['accounts'] <=> $a['accounts'];
        return $b['last_seen'] <=> $a['last_seen'];
    });

    echo json_encode([
        'success' => true,
        'stats' => [
            'total_users'  => $totalUsers,
            'today_online' => $todayOnline,
            'today_saved'  => $todaySaved,
            'peak_today'   => (int)($peak['peak_online'] ?? 0),
            'peak_ts'      => isset($peak['peak_ts']) ? (int)$peak['peak_ts'] : null,
            'online_now'   => (int)$nowStats['sessions'],
            'players_now'  => count($nowStats['players']),
            'server_ts'    => time(),
        ],
        'ips' => $ips,
        'geo_missing' => $missing,
    ]);
    exit;
}

if ($action === 'geo_refresh') {
    $need();
    $list = [];
    try {
        $q = $pdo->query("SELECT DISTINCT u.ip_address ip FROM user_ips u
            LEFT JOIN ip_geo g ON g.ip = u.ip_address WHERE g.ip IS NULL LIMIT 40");
        foreach ($q as $r) {
            $ip = (string)$r['ip'];
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) $list[] = $ip;
        }
    } catch (Exception $e) {}
    if (!$list) { echo json_encode(['success' => true, 'updated' => 0, 'requested' => 0]); exit; }

    $res = sx_post_json('http://ip-api.com/batch?fields=status,message,country,countryCode,regionName,city,isp,query', $list, 12);
    $data = $res === false ? null : json_decode($res, true);
    if (!is_array($data)) { echo json_encode(['success' => false, 'message' => 'Location service unavailable.']); exit; }

    $up = 0;
    try {
        $st = $pdo->prepare("INSERT INTO ip_geo (ip, country, country_code, region, city, isp, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE country=VALUES(country), country_code=VALUES(country_code),
                region=VALUES(region), city=VALUES(city), isp=VALUES(isp), updated_at=VALUES(updated_at)");
        foreach ($data as $d) {
            if (($d['status'] ?? '') !== 'success' || empty($d['query'])) continue;
            $st->execute([$d['query'], $d['country'] ?? '', $d['countryCode'] ?? '',
                          $d['regionName'] ?? '', $d['city'] ?? '', $d['isp'] ?? '', time()]);
            $up++;
        }
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => 'db']); exit;
    }
    echo json_encode(['success' => true, 'updated' => $up, 'requested' => count($list)]);
    exit;
}

echo json_encode(['success' => false, 'message' => 'Unknown action.']);
