<?php
$__sx_action = $_POST['action'] ?? '';
if (!in_array($__sx_action, ['presence_ping', 'presence_leave', 'presence_top'], true)) { session_start(); }
header('Content-Type: application/json');

// --- 1. CONFIG & CONNECTION ---
$config_file = 'config.ini'; 
if (!file_exists($config_file)) {
    die(json_encode(["success" => false, "message" => "Server Error: Configuration file missing."]));
}

$lines = file($config_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
if (count($lines) < 2) {
    die(json_encode(["success" => false, "message" => "Server Error: Invalid configuration file format."]));
}

$db_host = 'localhost';
$db_name = 'schoolexams';
$db_user = trim($lines[0]); 
$db_pass = trim($lines[1]); 

try {
    $pdo = new PDO("mysql:host=$db_host;dbname=$db_name;charset=utf8mb4", $db_user, $db_pass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die(json_encode(["success" => false, "message" => "Database connection failed."]));
}

$action = $_POST['action'] ?? '';

// --- 2. INSTANT RECONNECT HELPER ---
if (($action === 'load' || $action === 'save' || $action === 'enter_evolution_event') && !isset($_SESSION['user_id']) && !empty($_POST['username'])) {
    $stmt = $pdo->prepare("SELECT id, username FROM users WHERE username = ?");
    $stmt->execute([$_POST['username']]);
    $u = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($u) {
        $_SESSION['user_id'] = $u['id'];
        $_SESSION['username'] = $u['username'];
    }
}

// --- 3. REGISTER ---
if ($action === 'register') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    if (strlen($username) < 3 || strlen($password) < 4) {
        die(json_encode(["success" => false, "message" => "Username >= 3 chars, Password >= 4 chars."]));
    }

    $stmt = $pdo->prepare("SELECT id FROM users WHERE username = ?");
    $stmt->execute([$username]);
    if ($stmt->fetch()) {
        die(json_encode(["success" => false, "message" => "Username already exists!"]));
    }

    $hashed = password_hash($password, PASSWORD_DEFAULT);
    $stmt = $pdo->prepare("INSERT INTO users (username, password, last_online) VALUES (?, ?, ?)");
    if ($stmt->execute([$username, $hashed, time() * 1000])) {
        $_SESSION['user_id'] = $pdo->lastInsertId();
        $_SESSION['username'] = $username;
        echo json_encode(["success" => true, "message" => "Registration successful!"]);
    } else {
        echo json_encode(["success" => false, "message" => "Error creating account."]);
    }
    exit;
}

// --- 4. LOGIN ---
if ($action === 'login') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ?");
    $stmt->execute([$username]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($user && password_verify($password, $user['password'])) {
        $_SESSION['user_id'] = $user['id'];
        $_SESSION['username'] = $user['username'];
        echo json_encode(["success" => true, "data" => $user]);
    } else {
        echo json_encode(["success" => false, "message" => "Invalid username or password."]);
    }
    exit;
}

// --- 5. LOAD DATA ---
if ($action === 'load') {
    if (!isset($_SESSION['user_id'])) die(json_encode(["success" => false, "message" => "Not logged in."]));

    // ADDED event_playtime_count to the SELECT query
    $stmt = $pdo->prepare("SELECT coins, gems, playtime, owned_cursors, equipped_cursor, owned_pets, active_pet, pet_ages, last_online, sakura_coins, event_tasks, owned_chests, prestige_level, profile_pic, owned_items, boost_end, boost_cd, game_stats, owned_gamer_cards, equipped_gamer_card, has_entered_event, event_playtime_count, xmas_gifts, xmas_sec, xmas_opened FROM users WHERE id = ?");
    $stmt->execute([$_SESSION['user_id']]);
    $data = $stmt->fetch(PDO::FETCH_ASSOC);
    
    echo json_encode(["success" => true, "data" => $data]);
    exit;
}

// --- 6. SAVE DATA ---
if ($action === 'save') {
    if (!isset($_SESSION['user_id'])) die(json_encode(["success" => false, "message" => "Not logged in."]));

    $stmt = $pdo->prepare("SELECT prestige_level, profile_pic FROM users WHERE id = ?");
    $stmt->execute([$_SESSION['user_id']]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);

    $coins = (int)$_POST['coins'];
    $gems = (int)$_POST['gems'];
    $playtime = (int)$_POST['playtime'];
    $owned_cursors = $_POST['owned_cursors'];
    $equipped_cursor = $_POST['equipped_cursor'];
    $owned_pets = $_POST['owned_pets'];
    $active_pet = $_POST['active_pet'];
    $pet_ages = $_POST['pet_ages'];
    $last_online = time() * 1000;
    
    $sakura_coins = (int)($_POST['sakura_coins'] ?? 0);
    $event_tasks = $_POST['event_tasks'] ?? '[]';
    $owned_chests = $_POST['owned_chests'] ?? '{}';
    $owned_items = $_POST['owned_items'] ?? '[]';
    $boost_end = (int)($_POST['boost_end'] ?? 0);
    $boost_cd = (int)($_POST['boost_cd'] ?? 0);
    $game_stats = $_POST['game_stats'] ?? '{}';
    
    $owned_gamer_cards = $_POST['owned_gamer_cards'] ?? '[]';
    $equipped_gamer_card = $_POST['equipped_gamer_card'] ?? '';
    
    $prestige_level = isset($_POST['prestige_level']) ? (int)$_POST['prestige_level'] : (int)$existing['prestige_level'];
    $profile_pic = isset($_POST['profile_pic']) ? $_POST['profile_pic'] : $existing['profile_pic'];

    // ADDED event_playtime_count
    $event_playtime_count = (int)($_POST['event_playtime_count'] ?? 0);
    $xmas_gifts  = (int)($_POST['xmas_gifts'] ?? 0);
    $xmas_sec    = (int)($_POST['xmas_sec'] ?? 0);
    $xmas_opened = (int)($_POST['xmas_opened'] ?? 0);
    if ($xmas_sec < 0) $xmas_sec = 0;
    if ($xmas_sec > 599) $xmas_sec = 599;
    if ($xmas_gifts < 0) $xmas_gifts = 0;

    // ADDED event_playtime_count TO UPDATE QUERY
    $stmt = $pdo->prepare("UPDATE users SET coins=?, gems=?, playtime=?, owned_cursors=?, equipped_cursor=?, owned_pets=?, active_pet=?, pet_ages=?, last_online=?, sakura_coins=?, event_tasks=?, owned_chests=?, prestige_level=?, profile_pic=?, owned_items=?, boost_end=?, boost_cd=?, game_stats=?, owned_gamer_cards=?, equipped_gamer_card=?, event_playtime_count=?, xmas_gifts=?, xmas_sec=?, xmas_opened=? WHERE id=?");
    $stmt->execute([
        $coins, $gems, $playtime, $owned_cursors, $equipped_cursor, $owned_pets, $active_pet, $pet_ages, $last_online, $sakura_coins, $event_tasks, $owned_chests, $prestige_level, $profile_pic, $owned_items, $boost_end, $boost_cd, $game_stats, $owned_gamer_cards, $equipped_gamer_card, $event_playtime_count, $xmas_gifts, $xmas_sec, $xmas_opened, $_SESSION['user_id']
    ]);

    echo json_encode(["success" => true]);
    exit;
}

// --- 7. ENTER EVOLUTION EVENT ---
if ($action === 'enter_evolution_event') {
    if (!isset($_SESSION['user_id'])) die(json_encode(["success" => false, "message" => "Not logged in."]));

    try {
        $stmt = $pdo->prepare("UPDATE users SET has_entered_event = 1 WHERE id = ?");
        $stmt->execute([$_SESSION['user_id']]);
        echo json_encode(['success' => true, 'message' => 'Event entry locked successfully.']);
    } catch (PDOException $e) {
        echo json_encode(['success' => false, 'message' => 'Failed to save event entry.']);
    }
    exit;
}

// --- 8. UPDATE GLOBAL GAME STATS ---
if ($action === 'update_global_stat') {
    $game = $_POST['game'] ?? '';
    $clicks = (int)($_POST['clicks'] ?? 0);
    $playtime = (int)($_POST['playtime'] ?? 0);
    
    if ($game) {
        $stmt = $pdo->prepare("INSERT INTO global_game_stats (game_file, total_clicks, total_playtime) 
                               VALUES (?, ?, ?) 
                               ON DUPLICATE KEY UPDATE total_clicks = total_clicks + ?, total_playtime = total_playtime + ?");
        $stmt->execute([$game, $clicks, $playtime, $clicks, $playtime]);
    }
    echo json_encode(['success' => true]);
    exit;
}

// --- 9. GET GLOBAL GAME STATS ---
if ($action === 'get_global_stats') {
    $stmt = $pdo->query("SELECT * FROM global_game_stats");
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $stats = [];
    foreach($rows as $r) {
        $stats[$r['game_file']] = [
            'clicks' => (int)$r['total_clicks'], 
            'playtime' => (int)$r['total_playtime']
        ];
    }
    echo json_encode(['success' => true, 'data' => $stats]);
    exit;
}

// --- 10. GET LEADERBOARD & REWARDS ---
if ($action === 'get_leaderboard') {
    $current_month = date('Y-m'); 
    $stmt = $pdo->query("SELECT key_value FROM global_state WHERE key_name = 'last_reward_month'");
    $last_reward = $stmt->fetchColumn() ?: '';

    if ($last_reward !== $current_month) {
        $pdo->beginTransaction();
        try {
            $top_stmt = $pdo->query("SELECT id, owned_pets, pet_ages FROM users ORDER BY prestige_level DESC, coins DESC LIMIT 10");
            $top_players = $top_stmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($top_players as $p) {
                $pets = json_decode($p['owned_pets'], true) ?: [];
                $ages = json_decode($p['pet_ages'], true) ?: [];
                
                if (count($pets) < 50) {
                    // 月度奖励同样保留词条规则：5% golden / 30% taco
                    $roll = mt_rand(1, 1000);
                    $tr = $roll <= 50 ? '::golden' : ($roll <= 350 ? '::taco' : '');
                    $uid = 'gb::' . round(microtime(true) * 1000) . '_' . mt_rand(100, 999) . $tr;
                    $pets[] = $uid;
                    $ages[$uid] = 0; 
                    
                    $upd = $pdo->prepare("UPDATE users SET owned_pets = ?, pet_ages = ? WHERE id = ?");
                    $upd->execute([json_encode(array_values($pets)), json_encode($ages), $p['id']]);
                }
            }
            
            $stmt = $pdo->prepare("INSERT INTO global_state (key_name, key_value) VALUES ('last_reward_month', ?) ON DUPLICATE KEY UPDATE key_value = ?");
            $stmt->execute([$current_month, $current_month]);
            $pdo->commit();
        } catch (Exception $e) {
            $pdo->rollBack();
        }
    }

    $stmt = $pdo->query("SELECT username, prestige_level, profile_pic, coins FROM users ORDER BY prestige_level DESC, coins DESC LIMIT 100");
    $leaderboardData = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode(["success" => true, "data" => $leaderboardData]);
    exit;
}

// --- 11. LIVE PRESENCE (who is playing right now) ---
// 用文件而不是 MariaDB：这台 NAS 上一次事务写要 60-270ms，心跳如果走库会和全站抢写盘。
// 每条心跳 = flock + 1 次小文件重写（~1ms），读的时候只 file_get_contents。
function sx_presence_path() { return sys_get_temp_dir() . '/sx_presence_v1.json'; }

if ($action === 'presence_ping') {
    $game = substr(trim($_POST['game'] ?? ''), 0, 160);
    $sid  = substr(preg_replace('/[^A-Za-z0-9_-]/', '', $_POST['sid'] ?? ''), 0, 40);
    if ($game === '' || $sid === '') { echo json_encode(['success' => false, 'message' => 'bad ping']); exit; }

    $f = sx_presence_path();
    // 独立的 lock 文件 + tmp/rename 原子发布：读的人永远看不到写了一半或刚被截断的空文件
    $lockfp = @fopen(sys_get_temp_dir() . '/sx_presence_v1.lock', 'c');
    if (!$lockfp) { echo json_encode(['success' => false, 'message' => 'no storage']); exit; }
    flock($lockfp, LOCK_EX);
    $raw = @file_get_contents($f);
    $map = $raw ? (json_decode($raw, true) ?: []) : [];
    $now = time();
    if (!isset($map[$game]) || !is_array($map[$game])) $map[$game] = [];
    $map[$game][$sid] = $now;
    // 顺手清掉 5 分钟没心跳的会话
    foreach ($map as $g => $sids) {
        if (!is_array($sids)) { unset($map[$g]); continue; }
        foreach ($sids as $s => $t) {
            if (!is_numeric($t) || ($now - (int)$t) > 600) unset($map[$g][$s]);
        }
        if (!$map[$g]) unset($map[$g]);
    }
    $tmp = $f . '.' . getmypid() . '.tmp';
    if (@file_put_contents($tmp, json_encode($map)) !== false) { @rename($tmp, $f); }
    else { @unlink($tmp); }
    flock($lockfp, LOCK_UN);
    fclose($lockfp);
    echo json_encode(['success' => true, 'game' => $game, 'sid' => $sid]);
    exit;
}

if ($action === 'presence_leave') {
    $sid = substr(preg_replace('/[^A-Za-z0-9_-]/', '', $_POST['sid'] ?? ''), 0, 40);
    if ($sid !== '') {
        $f = sx_presence_path();
        $lockfp = @fopen(sys_get_temp_dir() . '/sx_presence_v1.lock', 'c');
        if ($lockfp) {
            flock($lockfp, LOCK_EX);
            $raw = @file_get_contents($f);
            $map = $raw ? (json_decode($raw, true) ?: []) : [];
            foreach ($map as $g => $sids) {
                if (is_array($sids) && isset($sids[$sid])) unset($map[$g][$sid]);
                if (is_array($map[$g] ?? null) && !$map[$g]) unset($map[$g]);
            }
            $tmp = $f . '.' . getmypid() . '.tmp';
            if (@file_put_contents($tmp, json_encode($map)) !== false) { @rename($tmp, $f); }
            else { @unlink($tmp); }
            flock($lockfp, LOCK_UN);
            fclose($lockfp);
        }
    }
    echo json_encode(['success' => true]);
    exit;
}

if ($action === 'presence_top') {
    $now = time();
    $sx_sid = substr(preg_replace('/[^A-Za-z0-9_-]/', '', $_POST['sid'] ?? ''), 0, 40);
    $sx_game = substr(trim($_POST['game'] ?? ''), 0, 160);
    $me_counted = false;
    $me_online = 0;
    $live = [];   // game => count of sessions with a heartbeat in the last 90s
    $map = [];
    $f = sx_presence_path();
    if (is_file($f)) { $map = json_decode(@file_get_contents($f) ?: '{}', true) ?: []; }
    $total = 0;
    foreach ($map as $game => $sids) {
        if (!is_array($sids)) continue;
        $c = 0;
        foreach ($sids as $sid => $t) {
            if (!is_numeric($t) || ($now - (int)$t) > 150) continue;   // 150s 窗口（心跳 20s → 容 7 次丢包/后台限流）
            $c++;
            if ($sx_sid !== '' && $sid === $sx_sid && $game === $sx_game) { $me_counted = true; }
        }
        if ($c > 0) { $live[$game] = $c; $total += $c; }
    }
    arsort($live);

    $top = [];
    foreach (array_slice($live, 0, 5, true) as $game => $c) {
        $top[] = ['f' => $game, 'online' => $c, 'clicks' => 0];
    }
    if (count($top) < 30) {
        // 在线人数不足时按累计点击补位（前端过滤掉已下架路径后取前 5，显示 "—" 而不是假人数）
        $rows = $pdo->query("SELECT game_file, total_clicks FROM global_game_stats WHERE game_file LIKE '/%' ORDER BY total_clicks DESC LIMIT 60")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            if (count($top) >= 30) break;
            if (isset($live[$r['game_file']])) continue;
            $top[] = ['f' => $r['game_file'], 'online' => 0, 'clicks' => (int)$r['total_clicks']];
        }
    }
    if (count($top)) {
        $in = implode(',', array_fill(0, count($top), '?'));
        $st = $pdo->prepare("SELECT game_file, total_clicks FROM global_game_stats WHERE game_file IN ($in)");
        $st->execute(array_column($top, 'f'));
        $clicks = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $clicks[$r['game_file']] = (int)$r['total_clicks'];
        foreach ($top as &$t) { $t['clicks'] = $clicks[$t['f']] ?? $t['clicks']; }
        unset($t);
    }
    echo json_encode(['success' => true, 'total' => $total, 'top' => $top,
        'me' => ['game' => $sx_game, 'counted' => $me_counted, 'online' => ($live[$sx_game] ?? 0)]]);
    exit;
}

echo json_encode(["success" => false, "message" => "Invalid action."]);
?>
