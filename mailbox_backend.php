<?php
session_start();
header('Content-Type: application/json');

$config_file = 'config.ini';
if (!file_exists($config_file)) die(json_encode(["success" => false, "message" => "Config missing."]));

$lines = file($config_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
$db_user = trim($lines[0]); $db_pass = trim($lines[1]);

try {
    $pdo = new PDO("mysql:host=localhost;dbname=schoolexams;charset=utf8mb4", $db_user, $db_pass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die(json_encode(["success" => false, "message" => "Database connection failed."]));
}

// 🍪 姜饼词条只在 Gingerbread buff（打碎姜饼后的 60 秒）期间才可能摇到
function gingerbread_event_active($pdo) {
    try {
        $st = $pdo->prepare("SELECT 1 FROM live_feed WHERE kind = 'event' AND extra = 'gingerbread' AND until > ? LIMIT 1");
        $st->execute([time()]);
        return (bool)$st->fetchColumn();
    } catch (Exception $e) { return false; }
}

// 🌮 Taco 词条只在 Taco Rain 活动进行中才可能摇到（读 live_feed，一次索引查询；表不在就当没活动）
function taco_event_active($pdo) {
    try {
        $st = $pdo->prepare("SELECT 1 FROM live_feed WHERE kind = 'event' AND extra = 'taco_rain' AND until > ? LIMIT 1");
        $st->execute([time()]);
        return (bool)$st->fetchColumn();
    } catch (Exception $e) { return false; }
}

require_once __DIR__ . '/ban_gate.php';
sx_ban_exit($pdo);

if (!isset($_SESSION['user_id'])) die(json_encode(["success" => false, "message" => "Not logged in."]));

$action = $_POST['action'] ?? '';
$user_id = $_SESSION['user_id'];
$username = $_SESSION['username'];

// --- 角色 & 封禁（主人 Admin + admin_roles 里的管理员）---
function mb_role($pdo, $u) {
    if ($u === '') return null;
    if ($u === 'Admin') return 'owner';
    try {
        $st = $pdo->prepare("SELECT role FROM admin_roles WHERE username = ? LIMIT 1");
        $st->execute([$u]);
        $r = $st->fetchColumn();
        return ($r === 'admin' || $r === 'owner') ? 'admin' : null;
    } catch (Exception $e) { return null; }
}
function mb_ban($pdo, $u) {
    try {
        $st = $pdo->prepare("SELECT until, reason FROM player_bans WHERE username = ? AND until > ? LIMIT 1");
        $st->execute([$u, time()]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Exception $e) { return null; }
}
$my_role = mb_role($pdo, $username);
$is_admin = ($my_role !== null);
$my_ban = mb_ban($pdo, $username);
if ($my_ban && $action !== 'load') {
    die(json_encode(["success" => false, "banned" => true,
        "message" => "You are banned until " . date('Y-m-d H:i', (int)$my_ban['until']) . ($my_ban['reason'] !== '' ? '. Reason: ' . $my_ban['reason'] : '')]));
}

// --- LOAD MAILBOX ---
if ($action === 'load') {
    // Get user's claimed mail list
    $stmt = $pdo->prepare("SELECT claimed_mail, coins, gems FROM users WHERE id = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    $claimed = json_decode($user['claimed_mail'], true) ?: [];

    // Get all global mail — 过期的（expires_at 到点）不再下发给任何人
    try {
        $stmt = $pdo->prepare("SELECT * FROM global_mail WHERE expires_at = 0 OR expires_at > ? ORDER BY created_at DESC");
        $stmt->execute([time()]);
        $mails = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        // 还没跑过期列迁移的老库：退回原查询，别让邮箱整页挂掉
        $stmt = $pdo->query("SELECT * FROM global_mail ORDER BY created_at DESC");
        $mails = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    echo json_encode([
        "success" => true,
        "is_admin" => $is_admin,
        "role" => $my_role,
        "role_label" => ($my_role === 'owner' ? 'Owner' : ($is_admin ? 'Admin' : '')),
        "banned" => $my_ban ? ['until' => (int)$my_ban['until'], "reason" => $my_ban['reason']] : null,
        "coins" => (int)$user['coins'],
        "gems" => (int)$user['gems'],
        "claimed" => $claimed,
        "mails" => $mails
    ]);
    exit;
}

// --- SEND GLOBAL MAIL (ADMIN ONLY) ---
if ($action === 'send_mail') {
    if (!$is_admin) die(json_encode(["success" => false, "message" => "Unauthorized. Admin only."]));

    $title = trim($_POST['title'] ?? 'New Message');
    $message = trim($_POST['message'] ?? '');
    $reward_type = $_POST['reward_type'] ?? 'none';
    $reward_amount = trim($_POST['reward_amount'] ?? ''); // Left as string to handle Pet IDs
    $reward_name = trim($_POST['reward_name'] ?? '');

    if (empty($message)) die(json_encode(["success" => false, "message" => "Message cannot be empty."]));

    // 持续时间必填（和 admin_api 的 mail_send 同一套规则，别只在一个入口拦）
    $days = (float)($_POST['days'] ?? 0);
    if ($days <= 0) die(json_encode(["success" => false, "message" => "Set how long this mail should stay (duration is required)."]));
    if ($days > 90) $days = 90;
    $seconds = max(600, (int)round($days * 86400));
    $expires = time() + $seconds;

    try {
        $stmt = $pdo->prepare("INSERT INTO global_mail (sender, title, message, reward_type, reward_amount, reward_name, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$username, $title, $message, $reward_type, $reward_amount, $reward_name, $expires]);
    } catch (Exception $e) {
        $stmt = $pdo->prepare("INSERT INTO global_mail (sender, title, message, reward_type, reward_amount, reward_name) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->execute([$username, $title, $message, $reward_type, $reward_amount, $reward_name]);
        die(json_encode(["success" => false, "message" => "Sent, but the expiry column is missing — run the mail migration in the admin panel first."]));
    }

    echo json_encode(["success" => true, "expires_at" => $expires,
        "message" => "Global mail sent · disappears in " . round($seconds / 3600, 1) . "h."]);
    exit;
}

// --- CLAIM REWARD ---
if ($action === 'claim') {
    $mail_id = (int)$_POST['mail_id'];

    try {
        $pdo->beginTransaction();

        // 1. Lock user row and get data (Added owned_pets and pet_ages)
        $stmt = $pdo->prepare("SELECT coins, gems, claimed_mail, owned_pets, pet_ages FROM users WHERE id = ? FOR UPDATE");
        $stmt->execute([$user_id]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        
        $claimed = json_decode($user['claimed_mail'], true) ?: [];
        $owned_pets = json_decode($user['owned_pets'], true) ?: [];
        $pet_ages = json_decode($user['pet_ages'], true) ?: [];

        // 2. Check if already claimed
        if (in_array($mail_id, $claimed)) throw new Exception("You already claimed this reward!");

        // 3. Get the mail data
        $stmt = $pdo->prepare("SELECT * FROM global_mail WHERE id = ?");
        $stmt->execute([$mail_id]);
        $mail = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$mail) throw new Exception("Mail not found.");
        if (!empty($mail['expires_at']) && (int)$mail['expires_at'] <= time()) throw new Exception("This mail has expired.");

        // 4. Apply Rewards
        $new_coins = (int)$user['coins'];
        $new_gems = (int)$user['gems'];
        $response_message = "Reward Claimed!";

        if ($mail['reward_type'] === 'coins') {
            $new_coins += (int)$mail['reward_amount'];
            $response_message = "Claimed " . number_format((int)$mail['reward_amount']) . " ExamCoins!";
        } 
        elseif ($mail['reward_type'] === 'gems') {
            $new_gems += (int)$mail['reward_amount'];
            $response_message = "Claimed " . number_format((int)$mail['reward_amount']) . " Gems!";
        } 
        elseif ($mail['reward_type'] === 'pet') {
            // Check if their pet inventory is full (max 50)
            if (count($owned_pets) >= 50) {
                throw new Exception("Your Pet Inventory is full! Make some space before claiming.");
            }
            
            // Create a unique ID for the pet
            $baseId = $mail['reward_amount']; // e.g. "dragon"
            // 词条 trait：5% golden（金币 ×2）/ 30% taco（金币 ×1.25），与前端 makePetUid 同一规则；
            // trait 存在 uid 的第三段，owned_pets JSON 原样保存，无需改表。
            $roll = mt_rand(1, 1000);
            $trait = $roll <= 50 ? '::golden'
                   : (($roll <= 350 && taco_event_active($pdo)) ? '::taco'
                   : (($roll <= 100 && gingerbread_event_active($pdo)) ? '::gingerbread' : ''));
            $uid = $baseId . '::' . round(microtime(true) * 1000) . '_' . mt_rand(10, 99) . $trait;
            
            $owned_pets[] = $uid;
            $pet_ages[$uid] = 0;
            $trait_label = $trait === '::golden' ? ' ⭐ Golden (coins ×2)'
                         : ($trait === '::taco' ? ' 🌮 Taco (coins ×1.25)'
                         : ($trait === '::gingerbread' ? ' 🍪 Gingerbread (+1.5%/level)' : ''));
            $response_message = "🐾 You adopted the " . ($mail['reward_name'] ?: "New Pet") . $trait_label . "!";
        }

        // 5. Save claim record
        $claimed[] = $mail_id;

        // Save everything back to the database
        $stmt = $pdo->prepare("UPDATE users SET coins = ?, gems = ?, claimed_mail = ?, owned_pets = ?, pet_ages = ? WHERE id = ?");
        $stmt->execute([$new_coins, $new_gems, json_encode($claimed), json_encode($owned_pets), json_encode((object)$pet_ages), $user_id]);

        $pdo->commit();
        echo json_encode([
            "success" => true, 
            "message" => $response_message, 
            "coins" => $new_coins, 
            "gems" => $new_gems,
            "claimed" => $claimed
        ]);
    } catch (Exception $e) {
        $pdo->rollBack();
        echo json_encode(["success" => false, "message" => $e->getMessage()]);
    }
    exit;
}
?>
