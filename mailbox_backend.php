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

/* pet cap: base 50; the Pet Inventory upgrade branch adds 19 per level (50 levels → 1000) */
function sx_pet_cap($pdo, $uid) {
    try {
        $q = $pdo->prepare("SELECT game_stats FROM users WHERE id = ?");
        $q->execute([$uid]);
        $gs = json_decode((string)$q->fetchColumn(), true);
        $inv = (is_array($gs) && isset($gs['upg']['inv'])) ? (int)$gs['upg']['inv'] : 0;
        return 50 + 19 * max(0, min(50, $inv));
    } catch (Exception $e) { return 50; }
}

/* ♾️ infinite buff: while game_stats.infinite_until (ms) is in the future, newly obtained pets
   automatically get the infinite trait (each level-up grants 10 levels). */
function sx_inf_add($pdo, $uid, $userId) {
    try {
        $q = $pdo->prepare("SELECT game_stats FROM users WHERE id = ?");
        $q->execute([$userId]);
        $gs = json_decode((string)$q->fetchColumn(), true);
        $until = (is_array($gs) && isset($gs['infinite_until'])) ? (int)$gs['infinite_until'] : 0;
        if ($until <= (int)round(microtime(true) * 1000)) return $uid;
    } catch (Exception $e) { return $uid; }
    $parts = explode('::', (string)$uid);
    if (count($parts) < 3 || $parts[2] === '') return $uid . '::infinite';
    $mut = ''; $stack = array();
    foreach (explode('+', $parts[2]) as $tk) {
        if ($tk === '') continue;
        if ($tk === 'golden' || $tk === 'rainbow') { if ($mut === '') $mut = $tk; }
        elseif (in_array($tk, array('taco', 'gingerbread', 'infinite', 'thunderstorm'), true) && !in_array($tk, $stack, true)) $stack[] = $tk;
    }
    if (in_array('infinite', $stack, true)) return $uid;
    $stack = array_slice($stack, 0, 2);
    $stack[] = 'infinite';
    $all = ($mut !== '' ? array($mut) : array());
    $all = array_merge($all, $stack);
    $parts[2] = implode('+', $all);
    return implode('::', $parts);
}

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
        return in_array($r, ['admin', 'developer', 'owner'], true) ? 'admin' : null;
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

    // private mail for this player: unclaimed + recently claimed (last 7 days), not expired
    $now_ts = time();
    $private_mails = [];
    try {
        $st = $pdo->prepare("SELECT id, sender, title, message, reward_type, reward_amount, reward_name, reward_uid, pet_age, is_system, created_at, expires_at, claimed, claimed_at
                             FROM private_mail
                             WHERE recipient = ? AND (expires_at = 0 OR expires_at > ?)
                               AND (claimed = 0 OR claimed_at > ?)
                             ORDER BY created_at DESC LIMIT 100");
        $st->execute([$username, $now_ts, $now_ts - 7 * 86400]);
        $private_mails = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($private_mails as &$pm) {
            $pm['reward_type'] = (string)$pm['reward_type'];
            $pm['claimed'] = (int)$pm['claimed'];
            $pm['is_system'] = (int)$pm['is_system'];
            $pm['expires_at'] = (int)$pm['expires_at'];
            $pm['created_at'] = (int)strtotime((string)$pm['created_at']);
        }
        unset($pm);
    } catch (Exception $e) { $private_mails = []; }

    echo json_encode([
        "success" => true,
        "is_admin" => $is_admin,
        "role" => $my_role,
        "role_label" => ($my_role === 'owner' ? 'Owner' : ($is_admin ? 'Admin' : '')),
        "banned" => $my_ban ? ['until' => (int)$my_ban['until'], "reason" => $my_ban['reason']] : null,
        "coins" => (int)$user['coins'],
        "gems" => (int)$user['gems'],
        "claimed" => $claimed,
        "mails" => $mails,
        "private" => $private_mails,
        "now" => $now_ts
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
            // Check if their pet inventory is full (50 + 19 per Pet Inventory upgrade level)
            if (count($owned_pets) >= sx_pet_cap($pdo, $user_id)) {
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
            $uid = sx_inf_add($pdo, $uid, $user_id);
            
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

/* ============================================================
   PRIVATE MAIL  (player → player, with gifts)
   weekly caps per (sender → recipient): 100 gems, 10,000 coins, 1 pet
   every private mail expires 30 days after it was sent
   ============================================================ */
function pm_week_start() {
    $dow = (int)date('N');                       // 1 = Monday … 7 = Sunday
    return strtotime('today 00:00:00') - ($dow - 1) * 86400;
}
function pm_limits($pdo, $sender, $recipient) {
    $out = ['coins_left' => 10000, 'gems_left' => 100, 'pet_left' => 1];
    try {
        $st = $pdo->prepare("SELECT reward_type, reward_amount FROM private_mail
                             WHERE sender = ? AND recipient = ? AND created_at >= ?");
        $st->execute([$sender, $recipient, pm_week_start()]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($r['reward_type'] === 'coins') $out['coins_left'] -= (int)$r['reward_amount'];
            elseif ($r['reward_type'] === 'gems') $out['gems_left'] -= (int)$r['reward_amount'];
            elseif ($r['reward_type'] === 'pet') $out['pet_left'] -= 1;
        }
    } catch (Exception $e) {}
    foreach ($out as $k => $v) { if ($v < 0) $out[$k] = 0; }
    return $out;
}
function pm_find_user($pdo, $name) {
    $st = $pdo->prepare("SELECT id, username FROM users WHERE username = ? LIMIT 1");
    $st->execute([$name]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

// --- weekly quota left for a (sender → recipient) pair (used live by the compose form)
if ($action === 'quota') {
    $recipient = trim((string)($_POST['recipient'] ?? ''));
    $rcpt = $recipient === '' ? null : pm_find_user($pdo, $recipient);
    $lim = $rcpt ? pm_limits($pdo, $username, $rcpt['username']) : ['coins_left' => 10000, 'gems_left' => 100, 'pet_left' => 1];
    echo json_encode([
        "success" => true,
        "exists" => (bool)$rcpt,
        "is_self" => ($recipient !== '' && strcasecmp($recipient, $username) === 0),
        "limits" => $lim,
        "week_reset" => pm_week_start() + 7 * 86400
    ]);
    exit;
}

// --- send private mail (optional gift: coins / gems / 1 pet)
if ($action === 'send_private') {
    $recipient = trim((string)($_POST['recipient'] ?? ''));
    $title = trim((string)($_POST['title'] ?? ''));
    $message = trim((string)($_POST['message'] ?? ''));
    $rtype = (string)($_POST['reward_type'] ?? 'none');
    if (!in_array($rtype, ['none', 'coins', 'gems', 'pet'], true)) $rtype = 'none';
    $amount = (int)($_POST['reward_amount'] ?? 0);
    $pet_uid = trim((string)($_POST['reward_uid'] ?? ''));
    $pet_name = trim((string)($_POST['reward_name'] ?? ''));

    if ($recipient === '') die(json_encode(["success" => false, "message" => "Enter the username of the player you want to mail."]));
    if (strcasecmp($recipient, $username) === 0) die(json_encode(["success" => false, "message" => "You cannot send private mail to yourself."]));
    if ($message === '') die(json_encode(["success" => false, "message" => "Message cannot be empty."]));
    if (function_exists('mb_substr')) { $message = mb_substr($message, 0, 1000); } else { $message = substr($message, 0, 1000); }
    if ($title === '') $title = 'Private message';
    if (function_exists('mb_substr')) { $title = mb_substr($title, 0, 80); } else { $title = substr($title, 0, 80); }

    $now = time();
    $expires = $now + 30 * 86400;          // private mail lives 30 days
    $reward_amount = '';
    $reward_name = '';
    $reward_uid = '';
    $pet_age = 0;

    try {
        $pdo->beginTransaction();
        // lock recipient row first so two concurrent sends can't both slip under the weekly cap
        $rcpt = null;
        $st = $pdo->prepare("SELECT id, username FROM users WHERE username = ? LIMIT 1 FOR UPDATE");
        $st->execute([$recipient]);
        $rcpt = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        if (!$rcpt) throw new Exception('Player "' . $recipient . '" was not found.');
        $recipient = $rcpt['username'];

        $lim = pm_limits($pdo, $username, $recipient);
        $q = $pdo->prepare("SELECT coins, gems, owned_pets, pet_ages, active_pet, game_stats FROM users WHERE id = ? FOR UPDATE");
        $q->execute([$user_id]);
        $me = $q->fetch(PDO::FETCH_ASSOC);

        if ($rtype === 'coins') {
            if ($amount <= 0) throw new Exception('Enter how many coins you want to send.');
            if ($amount > $lim['coins_left']) throw new Exception('Weekly limit for ' . $recipient . ': ' . number_format($lim['coins_left']) . ' coins left this week (max 10,000).');
            if ((int)$me['coins'] < $amount) throw new Exception('You do not have that many coins.');
            $pdo->prepare("UPDATE users SET coins = coins - ? WHERE id = ?")->execute([$amount, $user_id]);
            $reward_amount = (string)$amount;
            $reward_name = number_format($amount) . ' coins';
        } elseif ($rtype === 'gems') {
            if ($amount <= 0) throw new Exception('Enter how many gems you want to send.');
            if ($amount > $lim['gems_left']) throw new Exception('Weekly limit for ' . $recipient . ': ' . number_format($lim['gems_left']) . ' gems left this week (max 100).');
            if ((int)$me['gems'] < $amount) throw new Exception('You do not have that many gems.');
            $pdo->prepare("UPDATE users SET gems = gems - ? WHERE id = ?")->execute([$amount, $user_id]);
            $reward_amount = (string)$amount;
            $reward_name = number_format($amount) . ' gems';
        } elseif ($rtype === 'pet') {
            if ($lim['pet_left'] <= 0) throw new Exception('Weekly limit for ' . $recipient . ': only 1 pet per week. Try again next week.');
            if ($pet_uid === '') throw new Exception('Choose which pet you want to send.');
            $pets = json_decode((string)$me['owned_pets'], true) ?: [];
            $ages = json_decode((string)$me['pet_ages'], true) ?: [];
            if (!in_array($pet_uid, $pets, true)) throw new Exception('You do not own that pet any more.');
            $base = explode('::', $pet_uid)[0];
            $pets = array_values(array_filter($pets, function ($p) use ($pet_uid) { return $p !== $pet_uid; }));
            $pet_age = (int)($ages[$pet_uid] ?? 0);
            unset($ages[$pet_uid]);
            $active = (string)$me['active_pet'];
            if ($active === $pet_uid) $active = isset($pets[0]) ? $pets[0] : '';
            $gs = json_decode((string)$me['game_stats'], true);
            if (!is_array($gs)) $gs = [];
            if (isset($gs['sub_pets']) && is_array($gs['sub_pets'])) {
                $gs['sub_pets'] = array_values(array_filter($gs['sub_pets'], function ($p) use ($pet_uid) { return $p !== $pet_uid; }));
            }
            $pdo->prepare("UPDATE users SET owned_pets = ?, pet_ages = ?, active_pet = ?, game_stats = ? WHERE id = ?")
                ->execute([json_encode($pets), json_encode((object)$ages), $active, json_encode((object)$gs), $user_id]);
            $reward_amount = $base;
            $reward_name = $pet_name !== '' ? $pet_name : $base;
            if (function_exists('mb_substr')) { $reward_name = mb_substr($reward_name, 0, 60); } else { $reward_name = substr($reward_name, 0, 60); }
            $reward_uid = $pet_uid;
        }

        $ins = $pdo->prepare("INSERT INTO private_mail (sender, recipient, title, message, reward_type, reward_amount, reward_name, reward_uid, pet_age, is_system, created_at, expires_at)
                              VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?)");
        $ins->execute([$username, $recipient, $title, $message, $rtype, $reward_amount, $reward_name, $reward_uid, $pet_age, $now, $expires]);
        $new_id = (int)$pdo->lastInsertId();
        $pdo->commit();
        $newlim = pm_limits($pdo, $username, $recipient);
        echo json_encode([
            "success" => true, "id" => $new_id, "expires_at" => $expires, "limits" => $newlim,
            "message" => "Private mail sent to " . $recipient . ($rtype === 'none' ? '.' : ' with a gift 🎁')
        ]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo json_encode(["success" => false, "message" => $e->getMessage()]);
    }
    exit;
}

// --- claim a private mail
if ($action === 'claim_private') {
    $mid = (int)($_POST['mail_id'] ?? 0);
    try {
        $pdo->beginTransaction();
        $st = $pdo->prepare("SELECT * FROM private_mail WHERE id = ? FOR UPDATE");
        $st->execute([$mid]);
        $mail = $st->fetch(PDO::FETCH_ASSOC);
        if (!$mail) throw new Exception("Mail not found.");
        if ($mail['recipient'] !== $username) throw new Exception("This mail is not yours.");
        if ((int)$mail['claimed'] === 1) throw new Exception("You already claimed this mail.");
        if ((int)$mail['expires_at'] > 0 && (int)$mail['expires_at'] <= time()) throw new Exception("This mail has expired.");

        $q = $pdo->prepare("SELECT coins, gems, owned_pets, pet_ages FROM users WHERE id = ? FOR UPDATE");
        $q->execute([$user_id]);
        $u = $q->fetch(PDO::FETCH_ASSOC);
        $coins = (int)$u['coins'];
        $gems = (int)$u['gems'];
        $pets = json_decode((string)$u['owned_pets'], true) ?: [];
        $ages = json_decode((string)$u['pet_ages'], true) ?: [];
        $msg = "Claimed!";

        if ($mail['reward_type'] === 'coins') {
            $coins += (int)$mail['reward_amount'];
            $msg = "Claimed " . number_format((int)$mail['reward_amount']) . " coins!";
        } elseif ($mail['reward_type'] === 'gems') {
            $gems += (int)$mail['reward_amount'];
            $msg = "Claimed " . number_format((int)$mail['reward_amount']) . " gems!";
        } elseif ($mail['reward_type'] === 'pet') {
            if (count($pets) >= sx_pet_cap($pdo, $user_id)) {
                throw new Exception("Your pet inventory is full — free a slot, then claim this pet before the mail expires.");
            }
            $base = $mail['reward_amount'] !== '' ? $mail['reward_amount'] : explode('::', (string)$mail['reward_uid'])[0];
            $uid = (string)$mail['reward_uid'];
            if ($uid === '' || in_array($uid, $pets, true)) {
                $uid = $base . '::' . round(microtime(true) * 1000) . '_' . mt_rand(10, 99);
            }
            $uid = sx_inf_add($pdo, $uid, $user_id);
            $pets[] = $uid;
            $ages[$uid] = (int)$mail['pet_age'];
            $msg = "Claimed " . ($mail['reward_name'] !== '' ? $mail['reward_name'] : "a pet") . "!";
        }

        $pdo->prepare("UPDATE users SET coins = ?, gems = ?, owned_pets = ?, pet_ages = ? WHERE id = ?")
            ->execute([$coins, $gems, json_encode($pets), json_encode((object)$ages), $user_id]);
        $pdo->prepare("UPDATE private_mail SET claimed = 1, claimed_at = ? WHERE id = ?")->execute([time(), $mid]);
        $pdo->commit();
        echo json_encode(["success" => true, "message" => $msg, "coins" => $coins, "gems" => $gems]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo json_encode(["success" => false, "message" => $e->getMessage()]);
    }
    exit;
}

// --- overflow pet → self private mail (expires in 30 days). Called when the pet bag is full
//     so the pet is never simply lost (chest / Taco Rain / conveyor / xmas / admin gifts...).
if ($action === 'deposit_pet') {
    $base = preg_replace('/[^a-z0-9_]/i', '', (string)($_POST['pet_id'] ?? ''));
    $name = trim((string)($_POST['pet_name'] ?? ''));
    $uid = trim((string)($_POST['pet_uid'] ?? ''));
    $age = max(0, (int)($_POST['pet_age'] ?? 0));
    if ($base === '') die(json_encode(["success" => false, "message" => "Missing pet."]));
    if ($name === '') $name = $base;
    if (function_exists('mb_substr')) { $name = mb_substr($name, 0, 60); } else { $name = substr($name, 0, 60); }
    if ($uid === '' || strpos($uid, $base . '::') !== 0) {
        $uid = $base . '::' . round(microtime(true) * 1000) . '_' . mt_rand(10, 99);
    }
    $now = time();
    try {
        $st = $pdo->prepare("INSERT INTO private_mail (sender, recipient, title, message, reward_type, reward_amount, reward_name, reward_uid, pet_age, is_system, created_at, expires_at)
                             VALUES ('System', ?, 'Pet delivery', ?, 'pet', ?, ?, ?, ?, 1, ?, ?)");
        $st->execute([$username,
            "Your pet bag was full, so " . $name . " was delivered here instead. Claim it before this mail expires (30 days).",
            $base, $name, $uid, $age, $now, $now + 30 * 86400]);
        echo json_encode(["success" => true, "id" => (int)$pdo->lastInsertId(), "expires_at" => $now + 30 * 86400]);
    } catch (Exception $e) {
        echo json_encode(["success" => false, "message" => $e->getMessage()]);
    }
    exit;
}
?>
