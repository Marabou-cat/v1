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

    // Get all global mail
    $stmt = $pdo->query("SELECT * FROM global_mail ORDER BY created_at DESC");
    $mails = $stmt->fetchAll(PDO::FETCH_ASSOC);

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

    // Updated INSERT statement to include reward_name
    $stmt = $pdo->prepare("INSERT INTO global_mail (sender, title, message, reward_type, reward_amount, reward_name) VALUES (?, ?, ?, ?, ?, ?)");
    $stmt->execute([$username, $title, $message, $reward_type, $reward_amount, $reward_name]);

    echo json_encode(["success" => true, "message" => "Global mail sent successfully!"]);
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
            $uid = $baseId . '::' . round(microtime(true) * 1000) . '_' . mt_rand(10, 99);
            
            $owned_pets[] = $uid;
            $pet_ages[$uid] = 0;
            $response_message = "🐾 You adopted the " . ($mail['reward_name'] ?: "New Pet") . "!";
        }

        // 5. Save claim record
        $claimed[] = $mail_id;

        // Save everything back to the database
        $stmt = $pdo->prepare("UPDATE users SET coins = ?, gems = ?, claimed_mail = ?, owned_pets = ?, pet_ages = ? WHERE id = ?");
        $stmt->execute([$new_coins, $new_gems, json_encode($claimed), json_encode($owned_pets), json_encode($pet_ages), $user_id]);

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
