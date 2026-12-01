<?php
/**
 * SchoolExams admin API — roles (owner/admin), bans (max 7 days), and global mail.
 *
 * Roles live in admin_roles(username, role) where role is 'owner' or 'admin'.
 * The account "Admin" is seeded as owner (displayed as Owner); other admins are added
 * from the portal panel. Only the owner may remove admin rights.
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

$my_role = role_of($pdo, $me);
$need = function ($owner_only = false) use ($my_role) {
    if ($owner_only ? ($my_role !== 'owner') : (!$my_role)) {
        echo json_encode(['success' => false, 'message' => $owner_only ? 'Only the owner can do that.' : 'Admin permission required.']);
        exit;
    }
};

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
    $need();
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
if ($action === 'mail_send') {
    $need();
    $title = substr(trim($_POST['title'] ?? 'Message'), 0, 120);
    $message = trim($_POST['message'] ?? '');
    $rtype = $_POST['reward_type'] ?? 'none';
    $ramount = trim($_POST['reward_amount'] ?? '');
    $rname = trim($_POST['reward_name'] ?? '');
    if ($message === '') { echo json_encode(['success' => false, 'message' => 'Message cannot be empty.']); exit; }
    if (!in_array($rtype, ['none', 'coins', 'gems', 'pet'], true)) $rtype = 'none';
    $st = $pdo->prepare("INSERT INTO global_mail (sender, title, message, reward_type, reward_amount, reward_name) VALUES (?, ?, ?, ?, ?, ?)");
    $st->execute([$me, $title, $message, $rtype, $ramount, $rname]);
    echo json_encode(['success' => true, 'id' => $pdo->lastInsertId(), 'message' => 'Sent to all players.']);
    exit;
}

echo json_encode(['success' => false, 'message' => 'Unknown action.']);
