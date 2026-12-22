<?php
header('Content-Type: application/json');
error_reporting(E_ALL);
ini_set('display_errors', 0); 

// --- LOAD CONFIG ---
$host = 'localhost';
$db   = 'schoolexams';
$user = 'root';
$pass = '';

$configFile = 'config.ini';
if (!file_exists($configFile) && file_exists('../config.ini')) {
    $configFile = '../config.ini';
}

if (file_exists($configFile)) {
    $lines = file($configFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (isset($lines[0])) $user = trim($lines[0]);
    if (isset($lines[1])) $pass = trim($lines[1]);
}

try {
    $pdo = new PDO("mysql:host=$host;dbname=$db;charset=utf8mb4", $user, $pass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch(Exception $e) {
    echo json_encode(["success" => false, "message" => "DB Error"]);
    exit;
}

// --- CREATE TABLES ---
$pdo->exec("CREATE TABLE IF NOT EXISTS sc_servers (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50), owner VARCHAR(50))");
$pdo->exec("CREATE TABLE IF NOT EXISTS sc_channels (id INT AUTO_INCREMENT PRIMARY KEY, server_id INT, name VARCHAR(50), is_readonly TINYINT(1) DEFAULT 0)");
$pdo->exec("CREATE TABLE IF NOT EXISTS sc_messages (id INT AUTO_INCREMENT PRIMARY KEY, channel_id INT, sender VARCHAR(50), receiver VARCHAR(50) DEFAULT '', content TEXT, created_at BIGINT, is_poll TINYINT(1) DEFAULT 0)");
$pdo->exec("CREATE TABLE IF NOT EXISTS sc_server_members (server_id INT, username VARCHAR(50), PRIMARY KEY(server_id, username))");
$pdo->exec("CREATE TABLE IF NOT EXISTS sc_friends (user1 VARCHAR(50), user2 VARCHAR(50), status VARCHAR(20) DEFAULT 'pending', PRIMARY KEY(user1, user2))");
$pdo->exec("CREATE TABLE IF NOT EXISTS user_ips (username VARCHAR(50) PRIMARY KEY, ip_address VARCHAR(45) NOT NULL, last_updated BIGINT NOT NULL)");
$pdo->exec("CREATE TABLE IF NOT EXISTS sc_poll_votes (message_id INT, username VARCHAR(50), option_index INT, PRIMARY KEY(message_id, username))");

// NOTE: the old schema-upgrade block (3x ALTER TABLE ADD COLUMN, which always failed
// with "Duplicate column name") was removed from the request path on purpose.
// Each failing ALTER still opened the table, negotiated a metadata lock and flushed
// the data dictionary: measured 305-570 ms PER STATEMENT (0.9-1.4 s per request) and
// they serialised every concurrent request (12 parallel -> 15.9 s, 24 parallel -> 34 s).
// The CREATE TABLE IF NOT EXISTS statements above already contain is_readonly/receiver/is_poll,
// so fresh databases are created correctly and the hot path stays at ~3 ms.

$action = $_POST['action'] ?? '';
$username = trim((string)($_POST['username'] ?? ''));

// --- 登录校验：没有账号的人（游客）不能用对话 ---
// 有 PHP 会话时以会话身份为准（防止冒用别人的名字发消息），
// 没会话时退回「这个名字必须是真实注册用户」——游客拿不到可用身份，直接被挡。
if (session_status() !== PHP_SESSION_ACTIVE) { @session_start(); }
$sessionUser = trim((string)($_SESSION['username'] ?? ''));
if ($sessionUser !== '') $username = $sessionUser;

function sc_account_ok($pdo, $u) {
    if ($u === '' || strlen($u) > 50) return false;
    try {
        $st = $pdo->prepare("SELECT 1 FROM users WHERE username = ? LIMIT 1");
        $st->execute([$u]);
        return (bool)$st->fetchColumn();
    } catch (Exception $e) { return false; }
}
if ($action !== '' && !sc_account_ok($pdo, $username)) {
    echo json_encode(['success' => false, 'need_login' => true,
                      'message' => 'Sign in on the portal to use Studycord.']);
    exit;
}

sc_prune($pdo);

// --- 权限：只有服务器成员可以读写该服务器的频道 ---
function sc_is_member($pdo, $server_id, $username) {
    $st = $pdo->prepare("SELECT 1 FROM sc_server_members WHERE server_id = ? AND username = ? LIMIT 1");
    $st->execute([(int)$server_id, $username]);
    return (bool)$st->fetchColumn();
}

// --- 3 天保留：只在确实有过期数据时才删（MIN(created_at) 走索引，~0.1ms）---
function sc_prune($pdo) {
    $cut = time() - 3 * 86400;
    try {
        $min = $pdo->query("SELECT MIN(created_at) FROM sc_messages")->fetchColumn();
        if ($min === false || $min === null || (int)$min >= $cut) return;   // 没有过期数据
        $pdo->prepare("DELETE FROM sc_messages WHERE created_at < ?")->execute([$cut]);
        $pdo->exec("DELETE v FROM sc_poll_votes v LEFT JOIN sc_messages m ON m.id = v.message_id WHERE m.id IS NULL");
        // 上传的图片同样只留 3 天
        foreach ((array)glob(__DIR__ . '/studycord/uploads/*') as $file) {
            if (is_file($file) && @filemtime($file) < $cut) @unlink($file);
        }
    } catch (Exception $e) { }
}

// --- 敏感词（仇恨/歧视类）自动封禁 ---
function sc_norm($text) {
    $t = function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
    // 常见替代写法：n1gger / n!gger / n@zi …
    $t = strtr($t, ['0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's', '@' => 'a', '$' => 's', '!' => 'i']);
    // \p{L} keeps å ä ö, so Swedish words in chat_words.json still match
    $t = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $t);
    $t = preg_replace('/\s+/u', ' ', (string)$t);
    return ' ' . trim($t) . ' ';
}
function sc_sensitive_hit($text) {
    return sx_chat_hit($text);   // ['w'=>word,'tier'=>'hard'|'soft'] or null
}
function sc_hit_days($hit) {
    return (isset($hit['tier']) && $hit['tier'] === 'soft') ? (1 / 24) : 1;
}
// 封禁时把导致封禁的消息（以及同一人最近 10 分钟的发言）从库里删掉
function sc_purge_messages($pdo, $username, $word) {
    $n = 0;
    try {
        $st = $pdo->prepare("DELETE FROM sc_messages WHERE sender = ? AND content LIKE ?");
        $st->execute([$username, '%' . $word . '%']);
        $n += $st->rowCount();
        $st = $pdo->prepare("DELETE FROM sc_messages WHERE sender = ? AND created_at > ?");
        $st->execute([$username, time() - 600]);
        $n += $st->rowCount();
        $pdo->exec("DELETE v FROM sc_poll_votes v LEFT JOIN sc_messages m ON m.id = v.message_id WHERE m.id IS NULL");
    } catch (Exception $e) { }
    return $n;
}

function sc_autoban($pdo, $username, $word, $where, $days = 1) {
    return sx_chat_autoban($username, $word, $where, $days);
}

require_once __DIR__ . '/chat_guard.php';   // shared word list + auto-ban (soft 1h / hard 1d)

// --- 聊天需要验证邮箱（账号创建不需要） ---
function sc_email_verified($pdo, $u) {
    try {
        $q = $pdo->prepare("SELECT email_verified FROM users WHERE username = ? LIMIT 1");
        $q->execute([(string)$u]);
        $v = $q->fetchColumn();
        return $v === false ? true : ((int)$v === 1);   // unknown name: let the rest of the checks decide
    } catch (Exception $e) { return true; }
}

// --- 管理员 / 封禁 ---
function sc_role($pdo, $u) {
    if ($u === '') return null;
    if ($u === 'Admin') return 'owner';
    try {
        $st = $pdo->prepare("SELECT role FROM admin_roles WHERE username = ? LIMIT 1");
        $st->execute([$u]);
        $r = $st->fetchColumn();
        return in_array($r, ['admin', 'developer', 'owner'], true) ? 'admin' : null;
    } catch (Exception $e) { return null; }
}
// 特殊服务器：SCHOOLEXAMS OFFICIAL(16) / Admins Chat(191)
// 创作者能发言的地方，所有管理员都能发言
function sc_special_server($server_id) {
    return in_array((int)$server_id, [16, 191], true);
}
function sc_may_speak($pdo, $chanInfo, $username) {
    $sid   = (int)($chanInfo['server_id'] ?? 0);
    $owner = $chanInfo['owner'] ?? '';
    if (sc_special_server($sid) && sc_role($pdo, $username) !== null) {
        try {   // 管理员拿成员身份（列表里能看到、也不被“不是成员”挡住）
            $pdo->prepare("INSERT IGNORE INTO sc_server_members (server_id, username) VALUES (?, ?)")
                ->execute([$sid, $username]);
        } catch (Exception $e) { }
        return true;
    }
    if (!sc_is_member($pdo, $sid, $username)) return 'You are not a member of this server.';
    if ((int)($chanInfo['is_readonly'] ?? 0) === 1 && $owner !== $username) return 'This channel is read-only.';
    return true;
}

function sc_ban($pdo, $u) {
    try {
        $st = $pdo->prepare("SELECT until, reason FROM player_bans WHERE username = ? AND until > ? LIMIT 1");
        $st->execute([$u, time()]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Exception $e) { return null; }
}

// 频道 -> 所属服务器
function sc_channel_server($pdo, $channel_id) {
    $st = $pdo->prepare("SELECT server_id, is_readonly FROM sc_channels WHERE id = ?");
    $st->execute([(int)$channel_id]);
    return $st->fetch(PDO::FETCH_ASSOC);
}

if (!$username) {
    echo json_encode(["success" => false, "message" => "Not logged in"]);
    exit;
}

// ⭐ BACKGROUND IP TRACKER ⭐
$current_ip = $_SERVER['REMOTE_ADDR'];
if (isset($_SERVER["HTTP_CF_CONNECTING_IP"])) {
    $current_ip = $_SERVER["HTTP_CF_CONNECTING_IP"];
} else if (isset($_SERVER['HTTP_X_FORWARDED_FOR'])) {
    $ipList = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
    $current_ip = trim($ipList[0]);
}
$current_time = time();
$stmt = $pdo->prepare("SELECT ip_address, last_updated FROM user_ips WHERE username = ?");
$stmt->execute([$username]);
$ip_data = $stmt->fetch();

if (!$ip_data) {
    $stmt = $pdo->prepare("INSERT INTO user_ips (username, ip_address, last_updated) VALUES (?, ?, ?)");
    $stmt->execute([$username, $current_ip, $current_time]);
} else if (($current_time - $ip_data['last_updated']) > 3600 || $ip_data['ip_address'] !== $current_ip) {
    $stmt = $pdo->prepare("UPDATE user_ips SET ip_address = ?, last_updated = ? WHERE username = ?");
    $stmt->execute([$current_ip, $current_time, $username]);
}

// --- API ROUTER ---

if ($action === 'create_server') {
    $name = strip_tags($_POST['server_name'] ?? 'New Server');
    $stmt = $pdo->prepare("INSERT INTO sc_servers (name, owner) VALUES (?, ?)");
    $stmt->execute([$name, $username]);
    $server_id = $pdo->lastInsertId();

    $stmt = $pdo->prepare("INSERT INTO sc_channels (server_id, name, is_readonly) VALUES (?, 'general', 0)");
    $stmt->execute([$server_id]);

    $stmt = $pdo->prepare("INSERT INTO sc_server_members (server_id, username) VALUES (?, ?)");
    $stmt->execute([$server_id, $username]);

    echo json_encode(["success" => true, "server_id" => $server_id]);
    exit;
}

if ($action === 'join_server') {
    $server_id = (int)$_POST['server_id'];
    $stmt = $pdo->prepare("SELECT id, name FROM sc_servers WHERE id = ?");
    $stmt->execute([$server_id]);
    $srv = $stmt->fetch();
    
    if ($srv) {
        $stmt = $pdo->prepare("INSERT IGNORE INTO sc_server_members (server_id, username) VALUES (?, ?)");
        $stmt->execute([$server_id, $username]);
        echo json_encode(["success" => true, "server_id" => $server_id, "server_name" => $srv['name']]);
    } else {
        echo json_encode(["success" => false, "message" => "Server not found."]);
    }
    exit;
}

if ($action === 'create_channel') {
    $server_id = (int)$_POST['server_id'];
    $name = strip_tags($_POST['channel_name'] ?? 'new-channel');
    $is_readonly = (int)($_POST['is_readonly'] ?? 0);

    $stmt = $pdo->prepare("SELECT owner FROM sc_servers WHERE id = ?");
    $stmt->execute([$server_id]);
    $server = $stmt->fetch();

    if ($server && $server['owner'] === $username) {
        $stmt = $pdo->prepare("INSERT INTO sc_channels (server_id, name, is_readonly) VALUES (?, ?, ?)");
        $stmt->execute([$server_id, $name, $is_readonly]);
        echo json_encode(["success" => true]);
    } else {
        echo json_encode(["success" => false, "message" => "Only the server owner can create channels."]);
    }
    exit;
}

if ($action === 'load_servers') {
    $sc_ban = sc_ban($pdo, $username);
    if ($sc_ban) {
        echo json_encode(["success" => false, "banned" => true,
            "message" => "You are banned until " . date('Y-m-d H:i', (int)$sc_ban['until']) . ($sc_ban['reason'] !== '' ? '. Reason: ' . $sc_ban['reason'] : '')]);
        exit;
    }
    // 管理员自动加入 191（Admins Chat）
    if (sc_role($pdo, $username)) {
        try {
            $pdo->prepare("INSERT IGNORE INTO sc_server_members (server_id, username) VALUES (191, ?)")->execute([$username]);
            $pdo->prepare("INSERT IGNORE INTO sc_server_members (server_id, username) VALUES (16, ?)")->execute([$username]);
        } catch (Exception $e) { }
    }
    $stmt = $pdo->query("SELECT id FROM sc_servers WHERE id = 16");
    if ($stmt->fetch()) {
        $stmt = $pdo->prepare("INSERT IGNORE INTO sc_server_members (server_id, username) VALUES (16, ?)");
        $stmt->execute([$username]);
    }

    $stmt = $pdo->prepare("SELECT s.id, s.name FROM sc_servers s JOIN sc_server_members m ON s.id = m.server_id WHERE m.username = ?");
    $stmt->execute([$username]);
    echo json_encode(["success" => true, "servers" => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    exit;
}

if ($action === 'load_channels') {
    $server_id = (int)$_POST['server_id'];
    if (!sc_is_member($pdo, $server_id, $username)) {
        echo json_encode(["success" => false, "message" => "You are not a member of this server."]);
        exit;
    }
    $stmt = $pdo->prepare("SELECT owner FROM sc_servers WHERE id = ?");
    $stmt->execute([$server_id]);
    $owner = $stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT id, name, is_readonly FROM sc_channels WHERE server_id = ?");
    $stmt->execute([$server_id]);
    echo json_encode(["success" => true, "channels" => $stmt->fetchAll(PDO::FETCH_ASSOC), "owner" => $owner, "role" => sc_role($pdo, $username)]);
    exit;
}

if ($action === 'send_message') {
    if (!sc_email_verified($pdo, $username)) {
        echo json_encode(["success" => false, "verify" => true,
            "message" => "Verify your email on the portal (profile → email code) before chatting."]);
        exit;
    }
    $sc_ban = sc_ban($pdo, $username);
    if ($sc_ban) {
        echo json_encode(["success" => false, "banned" => true,
            "message" => "You are banned until " . date('Y-m-d H:i', (int)$sc_ban['until']) . ($sc_ban['reason'] !== '' ? '. Reason: ' . $sc_ban['reason'] : '')]);
        exit;
    }
    $channel_id = (int)$_POST['channel_id'];
    $receiver = strip_tags($_POST['receiver'] ?? '');
    $content = strip_tags($_POST['content'] ?? '');

    if ($content) {
        $hit = sc_sensitive_hit($content);
        if ($hit) {
            $chName = '';
            if ($channel_id > 0) {
                try {
                    $st = $pdo->prepare("SELECT name FROM sc_channels WHERE id = ?");
                    $st->execute([$channel_id]);
                    $chName = (string)$st->fetchColumn();
                } catch (Exception $e) { }
            }
            $where = ($channel_id === 0) ? ('a DM') : ('#' . ($chName !== '' ? $chName : $channel_id));
            list($until, $reason) = sc_autoban($pdo, $username, $hit['w'], $where, sc_hit_days($hit));
            $purged = sc_purge_messages($pdo, $username, $hit['w']);
            echo json_encode([
                'success' => false, 'banned' => true, 'word' => $hit['w'], 'tier' => $hit['tier'],
                'until' => $until, 'deleted' => $purged,
                'message' => 'You are banned until ' . date('Y-m-d H:i', $until) . '. Reason: ' . $reason
                             . ' Your message was deleted.',
            ]);
            exit;
        }
    }

    if ($content) {
        if ($channel_id === 0 && $receiver) {
            $stmt = $pdo->prepare("INSERT INTO sc_messages (channel_id, sender, receiver, content, created_at, is_poll) VALUES (0, ?, ?, ?, ?, 0)");
            $stmt->execute([$username, $receiver, $content, time()]);
            echo json_encode(["success" => true]);
            exit;
        } else if ($channel_id > 0) {
            $stmt = $pdo->prepare("SELECT c.is_readonly, c.server_id, s.owner FROM sc_channels c JOIN sc_servers s ON c.server_id = s.id WHERE c.id = ?");
            $stmt->execute([$channel_id]);
            $chanInfo = $stmt->fetch();

            if ($chanInfo) {
                $_speak = sc_may_speak($pdo, $chanInfo, $username);
                if ($_speak !== true) {
                    echo json_encode(["success" => false, "message" => $_speak]);
                    exit;
                }
                $stmt = $pdo->prepare("INSERT INTO sc_messages (channel_id, sender, content, created_at, is_poll) VALUES (?, ?, ?, ?, 0)");
                $stmt->execute([$channel_id, $username, $content, time()]);
                echo json_encode(["success" => true]);
                exit;
            }
        }
    }
    echo json_encode(["success" => false]);
    exit;
}

if ($action === 'send_poll') {
    if (!sc_email_verified($pdo, $username)) {
        echo json_encode(["success" => false, "verify" => true,
            "message" => "Verify your email on the portal (profile → email code) before chatting."]);
        exit;
    }
    $channel_id = (int)$_POST['channel_id'];
    $question = strip_tags($_POST['question'] ?? '');
    $options = json_decode($_POST['options'] ?? '[]');
    
    $clean_options = [];
    foreach($options as $opt) {
        $val = strip_tags($opt);
        if($val) $clean_options[] = $val;
    }

    $hit = sc_sensitive_hit($question . ' ' . implode(' ', $clean_options));
    if ($hit) {
        $chName = '';
        try {
            $st = $pdo->prepare("SELECT name FROM sc_channels WHERE id = ?");
            $st->execute([(int)$_POST['channel_id']]);
            $chName = (string)$st->fetchColumn();
        } catch (Exception $e) { }
        list($until, $reason) = sc_autoban($pdo, $username, $hit['w'], '#' . ($chName !== '' ? $chName : (int)$_POST['channel_id']), sc_hit_days($hit));
        $purged = sc_purge_messages($pdo, $username, $hit['w']);
        echo json_encode([
            'success' => false, 'banned' => true, 'word' => $hit['w'], 'tier' => $hit['tier'], 'until' => $until, 'deleted' => $purged,
            'message' => 'You are banned until ' . date('Y-m-d H:i', $until) . '. Reason: ' . $reason
                         . ' Your message was deleted.',
        ]);
        exit;
    }
    
    if ($question && count($clean_options) >= 2 && $channel_id > 0) {
        $stmt = $pdo->prepare("SELECT c.is_readonly, c.server_id, s.owner FROM sc_channels c JOIN sc_servers s ON c.server_id = s.id WHERE c.id = ?");
        $stmt->execute([$channel_id]);
        $chanInfo = $stmt->fetch();

        if ($chanInfo) {
            $_speak = sc_may_speak($pdo, $chanInfo, $username);
            if ($_speak !== true) {
                echo json_encode(["success" => false, "message" => $_speak]);
                exit;
            }
            $content = json_encode(["q" => $question, "options" => $clean_options]);
            $stmt = $pdo->prepare("INSERT INTO sc_messages (channel_id, sender, content, created_at, is_poll) VALUES (?, ?, ?, ?, 1)");
            $stmt->execute([$channel_id, $username, $content, time()]);
            echo json_encode(["success" => true]);
            exit;
        }
    }
    echo json_encode(["success" => false, "message" => "Invalid poll data"]);
    exit;
}

if ($action === 'vote_poll') {
    $message_id = (int)$_POST['message_id'];
    $option_index = (int)$_POST['option_index'];

    $stmt = $pdo->prepare("SELECT channel_id, content, is_poll FROM sc_messages WHERE id = ?");
    $stmt->execute([$message_id]);
    $msg = $stmt->fetch();

    if (!$msg || (int)$msg['is_poll'] !== 1 || (int)$msg['channel_id'] === 0) {
        echo json_encode(["success" => false, "message" => "Poll not found."]);
        exit;
    }
    $chInfo = sc_channel_server($pdo, $msg['channel_id']);
    if (!$chInfo || !sc_is_member($pdo, $chInfo['server_id'], $username)) {
        echo json_encode(["success" => false, "message" => "You are not a member of this server."]);
        exit;
    }
    $poll = json_decode($msg['content'], true);
    $nopts = is_array($poll) && isset($poll['options']) && is_array($poll['options']) ? count($poll['options']) : 0;
    if ($option_index < 0 || $option_index >= $nopts) {
        echo json_encode(["success" => false, "message" => "Invalid option."]);
        exit;
    }

    $stmt = $pdo->prepare("INSERT INTO sc_poll_votes (message_id, username, option_index) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE option_index = ?");
    $stmt->execute([$message_id, $username, $option_index, $option_index]);
    echo json_encode(["success" => true]);
    exit;
}

// 🛡️ CRASH-PROOF FETCHING 🛡️
if ($action === 'fetch_messages') {
    try {
        $channel_id = (int)$_POST['channel_id'];
        $receiver = strip_tags($_POST['receiver'] ?? '');
        $last_id = (int)($_POST['last_id'] ?? 0); 
        
        if ($channel_id === 0 && $receiver) {
            // LIMIT: 首屏只取最近 200 条，避免频道历史越长首屏越慢（子查询倒序取最新，再正序返回）
            $stmt = $pdo->prepare("SELECT * FROM (SELECT id, sender, content, created_at, is_poll FROM sc_messages WHERE channel_id = 0 AND ((sender = ? AND receiver = ?) OR (sender = ? AND receiver = ?)) AND id > ? ORDER BY id DESC LIMIT 200) t ORDER BY id ASC");
            $stmt->execute([$username, $receiver, $receiver, $username, $last_id]);
        } else {
            $chInfo = sc_channel_server($pdo, $channel_id);
            if (!$chInfo || !sc_is_member($pdo, $chInfo['server_id'], $username)) {
                echo json_encode(["success" => false, "message" => "You are not a member of this server."]);
                exit;
            }
            $stmt = $pdo->prepare("SELECT * FROM (SELECT id, sender, content, created_at, is_poll FROM sc_messages WHERE channel_id = ? AND id > ? ORDER BY id DESC LIMIT 200) t ORDER BY id ASC");
            $stmt->execute([$channel_id, $last_id]);
        }
        $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $poll_votes = [];
        if ($channel_id > 0) {
            $stmt = $pdo->prepare("
                SELECT v.message_id, v.option_index, v.username 
                FROM sc_poll_votes v
                JOIN sc_messages m ON v.message_id = m.id
                WHERE m.channel_id = ? AND m.is_poll = 1
            ");
            $stmt->execute([$channel_id]);
            $poll_votes = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        echo json_encode(["success" => true, "messages" => $messages, "poll_votes" => $poll_votes]);
    } catch (Exception $e) {
        // If the database crashes, we catch it gracefully so the chat doesn't freeze.
        echo json_encode(["success" => false, "message" => "Database missing tables. Please run the SQL fix."]);
    }
    exit;
}

if ($action === 'add_friend') {
    $target = strip_tags($_POST['target'] ?? '');
    if (!$target || $target === $username) {
        echo json_encode(["success" => false, "message" => "Invalid username."]);
        exit;
    }
    // 只能加真实存在的用户（曾经打开过 Studycord / 发过言 / 进过服务器）
    $stmt = $pdo->prepare("SELECT 1 FROM user_ips WHERE username = ? UNION SELECT 1 FROM sc_server_members WHERE username = ? UNION SELECT 1 FROM sc_messages WHERE sender = ? LIMIT 1");
    $stmt->execute([$target, $target, $target]);
    if (!$stmt->fetchColumn()) {
        echo json_encode(["success" => false, "message" => "User not found. They need to open Studycord first."]);
        exit;
    }
    $stmt = $pdo->prepare("SELECT status FROM sc_friends WHERE (user1 = ? AND user2 = ?) OR (user1 = ? AND user2 = ?) LIMIT 1");
    $stmt->execute([$username, $target, $target, $username]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row && $row['status'] === 'accepted') {
        echo json_encode(["success" => false, "message" => "Already friends."]);
        exit;
    }
    $stmt = $pdo->prepare("INSERT IGNORE INTO sc_friends (user1, user2, status) VALUES (?, ?, 'pending')");
    $stmt->execute([$username, $target]);
    echo json_encode(["success" => true]);
    exit;
}

if ($action === 'load_friends') {
    $stmt = $pdo->prepare("SELECT user1 FROM sc_friends WHERE user2 = ? AND status = 'pending'");
    $stmt->execute([$username]);
    $pending = $stmt->fetchAll(PDO::FETCH_COLUMN);

    $stmt = $pdo->prepare("SELECT IF(user1 = ?, user2, user1) as friend FROM sc_friends WHERE (user1 = ? OR user2 = ?) AND status = 'accepted'");
    $stmt->execute([$username, $username, $username]);
    $friends = $stmt->fetchAll(PDO::FETCH_COLUMN);

    echo json_encode(["success" => true, "pending" => $pending, "friends" => $friends]);
    exit;
}

if ($action === 'accept_friend') {
    $target = strip_tags($_POST['target'] ?? '');
    $stmt = $pdo->prepare("UPDATE sc_friends SET status = 'accepted' WHERE user1 = ? AND user2 = ?");
    $stmt->execute([$target, $username]);
    $n = $stmt->rowCount();
    // 交叉请求（我也先发过他一条）：直接合并，否则我这边会永远挂着一条 pending
    $pdo->prepare("DELETE FROM sc_friends WHERE user1 = ? AND user2 = ? AND status = 'pending'")->execute([$username, $target]);
    if (!$n) {
        // 反向也可能已经 accepted
        $chk = $pdo->prepare("SELECT 1 FROM sc_friends WHERE status = 'accepted' AND ((user1 = ? AND user2 = ?) OR (user1 = ? AND user2 = ?))");
        $chk->execute([$target, $username, $username, $target]);
        if (!$chk->fetchColumn()) {
            echo json_encode(["success" => false, "message" => "Request not found."]);
            exit;
        }
    }
    echo json_encode(["success" => true]);
    exit;
}

if ($action === 'upload_image') {
    $sc_ban = sc_ban($pdo, $username);
    if ($sc_ban) {
        echo json_encode(["success" => false, "banned" => true,
            "message" => "You are banned until " . date('Y-m-d H:i', (int)$sc_ban['until']) . ($sc_ban['reason'] !== '' ? '. Reason: ' . $sc_ban['reason'] : '')]);
        exit;
    }
    $channel_id = (int)($_POST['channel_id'] ?? 0);
    $receiver   = strip_tags($_POST['receiver'] ?? '');
    if ($channel_id > 0) {
        $st = $pdo->prepare("SELECT c.is_readonly, c.server_id, s.owner FROM sc_channels c JOIN sc_servers s ON c.server_id = s.id WHERE c.id = ?");
        $st->execute([$channel_id]);
        $ci = $st->fetch(PDO::FETCH_ASSOC);
        if (!$ci) { echo json_encode(["success" => false, "message" => "Channel not found."]); exit; }
        $sp = sc_may_speak($pdo, $ci, $username);
        if ($sp !== true) { echo json_encode(["success" => false, "message" => $sp]); exit; }
    } else if ($receiver === '') {
        echo json_encode(["success" => false, "message" => "Open a channel or a DM first."]); exit;
    }

    if (empty($_FILES['image']) || !is_array($_FILES['image'])) {
        echo json_encode(["success" => false, "message" => "No image received."]); exit;
    }
    $f = $_FILES['image'];
    if ((int)$f['error'] !== 0) {
        $why = (int)$f['error'] === 1 || (int)$f['error'] === 2 ? "Image is too large for the server limit." : "Upload failed.";
        echo json_encode(["success" => false, "message" => $why]); exit;
    }
    if ((int)$f['size'] > 8 * 1024 * 1024) {
        echo json_encode(["success" => false, "message" => "Image is too large (max 8 MB)."]); exit;
    }
    $info = @getimagesize($f['tmp_name']);
    $allowed = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'];
    if (!$info || !isset($allowed[$info[2]])) {
        echo json_encode(["success" => false, "message" => "Only JPG, PNG, GIF or WebP images."]); exit;
    }
    $dir = __DIR__ . '/studycord/uploads';
    if (!is_dir($dir)) @mkdir($dir, 0777, true);
    $name = bin2hex(random_bytes(8)) . '.' . $allowed[$info[2]];
    if (!@move_uploaded_file($f['tmp_name'], $dir . '/' . $name)) {
        echo json_encode(["success" => false, "message" => "Could not store the image (folder not writable)."]); exit;
    }
    echo json_encode(["success" => true, "url" => "uploads/" . $name,
                      "w" => $info[0], "h" => $info[1], "bytes" => (int)$f['size']]);
    exit;
}

echo json_encode(["success" => false, "message" => "Unknown action"]);
?>
