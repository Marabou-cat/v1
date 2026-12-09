<?php
$__sx_action = $_POST['action'] ?? '';
header('Content-Type: application/json');

/* Identity lives ONLY in the PHP session (set by login/register).
   The username in localStorage is display data — never proof of identity. */
if (!in_array($__sx_action, ['presence_ping', 'presence_leave', 'presence_top', 'visit'], true)) {
    if (session_status() === PHP_SESSION_NONE) {
        $__sx_https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
            || (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
        @ini_set('session.gc_maxlifetime', '2592000');   // keep sessions for 30 days
        @ini_set('session.use_strict_mode', '1');
        session_set_cookie_params([
            'lifetime' => 2592000, 'path' => '/', 'secure' => $__sx_https,
            'httponly' => true, 'samesite' => 'Lax',
        ]);
        @session_start();
    }
}

function sx_auth_fail() {
    echo json_encode(['success' => false, 'login_required' => true,
                      'message' => 'Session expired — please log in again.']);
    exit;
}

/* Games (creator uploads, /ug/ third-party pages) must never read or write the
   player's account: they are arbitrary HTML on this origin and used to be able
   to call backend.php with the player's session. Browsers send the game's URL as
   Referer for these same-origin fetches, so refuse those requests. */
function sx_from_game_frame() {
    $ref = (string)($_SERVER['HTTP_REFERER'] ?? '');
    if ($ref === '') return false;                    // no referer: not from a game page
    $path = (string)(parse_url($ref, PHP_URL_PATH) ?: '');
    return (strpos($path, '/creator/') === 0 || strpos($path, '/ug/') === 0);
}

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

/* --- 2. BAN GATE -----------------------------------------------------------
   The ban screen in the portal is only a hint: hiding that div from the console
   used to leave the session fully working (load/save/coins/games). This gate is
   the real wall — while player_bans has an active row for the session user,
   every authenticated action refuses below. */
function sx_active_ban($pdo, $username) {
    try {
        $st = $pdo->prepare("SELECT reason, banned_by, until FROM player_bans WHERE username = ? AND until > ? LIMIT 1");
        $st->execute([(string)$username, time()]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Exception $e) { return null; }   // no table yet = nobody banned
}
function sx_ban_payload($ban) {
    return [
        'success' => false,
        'banned' => true,
        'ban' => [
            'until' => (int)$ban['until'],
            'reason' => (string)($ban['reason'] ?? ''),
            'by' => (string)($ban['banned_by'] ?? ''),
            'seconds_left' => max(0, (int)$ban['until'] - time()),
        ],
        'message' => 'This account is banned until ' . date('Y-m-d H:i', (int)$ban['until']) . '.',
    ];
}
/* actions that must keep working while banned: logging in (to see the ban),
   logging out, the visit counter and the anonymous presence beacons */
$__sx_ban_open = ['visit', 'login', 'register', 'logout', 'presence_ping', 'presence_leave', 'presence_top'];
if (!in_array($action, $__sx_ban_open, true) && !empty($_SESSION['username'])) {
    $__sx_ban = sx_active_ban($pdo, (string)$_SESSION['username']);
    if ($__sx_ban) { echo json_encode(sx_ban_payload($__sx_ban)); exit; }
}


/* --- 2b. CHAT EMAIL VERIFICATION ------------------------------------------
   Creating an account needs nothing extra; *chatting* needs a verified email.
   chat_verify_state → chat_send_code (6 digits, 15 min, 5/hour) → chat_verify_code.
   Codes go through werewolf/lib/mailer.php (hand-rolled SMTP, no local MTA). */
function sx_mask_email($e) {
    $e = (string)$e;
    $at = strpos($e, '@');
    if ($at === false || $at < 1) return $e === '' ? '' : '•••';
    $name = substr($e, 0, $at);
    $dom = substr($e, $at);
    $keep = substr($name, 0, min(2, strlen($name)));
    return $keep . str_repeat('•', max(1, strlen($name) - strlen($keep))) . $dom;
}
function sx_email_valid($e) {
    return strlen($e) <= 120 && filter_var($e, FILTER_VALIDATE_EMAIL) !== false;
}
/* lowercase + trim: "Foo@Bar.com" and "foo@bar.com" are the same mailbox */
function sx_email_norm($e) {
    $e = trim((string)$e);
    return function_exists('mb_strtolower') ? mb_strtolower($e, 'UTF-8') : strtolower($e);
}

if ($action === 'chat_verify_state') {
    if (!isset($_SESSION['user_id'])) sx_auth_fail();
    $q = $pdo->prepare("SELECT email, email_verified FROM users WHERE id = ?");
    $q->execute([$_SESSION['user_id']]);
    $r = $q->fetch(PDO::FETCH_ASSOC) ?: ['email' => '', 'email_verified' => 0];
    echo json_encode(['success' => true, 'verified' => (int)$r['email_verified'] === 1,
                      'email' => (string)$r['email'], 'masked' => sx_mask_email((string)$r['email'])]);
    exit;
}

if ($action === 'chat_send_code') {
    if (!isset($_SESSION['user_id'])) sx_auth_fail();
    $email = sx_email_norm((string)($_POST['email'] ?? ''));
    $u = (string)$_SESSION['username'];
    if (!sx_email_valid($email)) { echo json_encode(['success' => false, 'message' => 'Enter a valid email address.']); exit; }
    try {
        /* one email = one verified account (checked again on verify) */
        $q = $pdo->prepare("SELECT id FROM users WHERE email = ? AND email_verified = 1 AND id <> ? LIMIT 1");
        $q->execute([$email, $_SESSION['user_id']]);
        if ($q->fetchColumn()) {
            echo json_encode(['success' => false, 'message' => 'That email is already verified on another account.']);
            exit;
        }
        /* per-address hourly cap: stops one victim mailbox being spammed from many accounts */
        $q = $pdo->prepare("SELECT COUNT(*) FROM email_codes WHERE email = ? AND created_at > ?");
        $q->execute([$email, time() - 3600]);
        if ((int)$q->fetchColumn() >= 5) {
            echo json_encode(['success' => false, 'message' => 'Too many codes sent to that address — try again later.']);
            exit;
        }
        $q = $pdo->prepare("SELECT COUNT(*), MAX(created_at) FROM email_codes WHERE username = ? AND created_at > ?");
        $q->execute([$u, time() - 3600]);
        $row = $q->fetch(PDO::FETCH_NUM);
        if ((int)$row[0] >= 5) { echo json_encode(['success' => false, 'message' => 'Too many codes — try again in an hour.']); exit; }
        if ((int)$row[1] > 0 && time() - (int)$row[1] < 60) { echo json_encode(['success' => false, 'message' => 'Wait a minute before asking for another code.']); exit; }
        $code = (string)random_int(100000, 999999);
        $pdo->prepare("INSERT INTO email_codes (username, email, code, created_at, expires, tries, used) VALUES (?,?,?,?,?,0,0)")
            ->execute([$u, $email, $code, time(), time() + 900]);
        $id = (int)$pdo->lastInsertId();
        require_once __DIR__ . '/werewolf/lib/mailer.php';
        $body = "Hi " . $u . ",\n\nYour SchoolExams chat verification code is:\n\n    " . $code . "\n\nIt expires in 15 minutes. If you did not ask for this, ignore this mail.\n";
        $err = '';
        $sent = smtpSendMail($email, 'SchoolExams chat verification code', $body, $err);
        if (!$sent) {
            try { $pdo->prepare("DELETE FROM email_codes WHERE id = ?")->execute([$id]); } catch (Exception $e) {}
            echo json_encode(['success' => false, 'message' => 'Could not send the mail — check the address and try again.']);
            exit;
        }
        echo json_encode(['success' => true, 'message' => 'Code sent to ' . sx_mask_email($email) . '. It expires in 15 minutes.']);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => 'Code service unavailable.']);
    }
    exit;
}

if ($action === 'chat_verify_code') {
    if (!isset($_SESSION['user_id'])) sx_auth_fail();
    $u = (string)$_SESSION['username'];
    $code = preg_replace('/[^0-9]/', '', (string)($_POST['code'] ?? ''));
    if (strlen($code) !== 6) { echo json_encode(['success' => false, 'message' => 'Enter the 6-digit code.']); exit; }
    try {
        $q = $pdo->prepare("SELECT id, email, code, tries, expires FROM email_codes WHERE username = ? AND used = 0 ORDER BY id DESC LIMIT 1");
        $q->execute([$u]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) { echo json_encode(['success' => false, 'message' => 'Ask for a new code first.']); exit; }
        if ((int)$row['expires'] < time()) { echo json_encode(['success' => false, 'message' => 'That code expired — ask for a new one.']); exit; }
        if ((int)$row['tries'] >= 5) { echo json_encode(['success' => false, 'message' => 'Too many wrong tries — ask for a new code.']); exit; }
        if (!hash_equals((string)$row['code'], $code)) {
            $pdo->prepare("UPDATE email_codes SET tries = tries + 1 WHERE id = ?")->execute([$row['id']]);
            echo json_encode(['success' => false, 'message' => 'Wrong code.']); exit;
        }
        $email = sx_email_norm((string)$row['email']);
        /* one email can verify exactly one account (case-insensitive) */
        $q = $pdo->prepare("SELECT id FROM users WHERE email = ? AND email_verified = 1 AND id <> ? LIMIT 1");
        $q->execute([$email, $_SESSION['user_id']]);
        if ($q->fetchColumn()) {
            $pdo->prepare("UPDATE email_codes SET used = 1 WHERE id = ?")->execute([$row['id']]);
            echo json_encode(['success' => false, 'message' => 'That email is already verified on another account.']);
            exit;
        }
        $pdo->prepare("UPDATE email_codes SET used = 1 WHERE id = ?")->execute([$row['id']]);
        $pdo->prepare("UPDATE users SET email = ?, email_verified = 1 WHERE id = ?")->execute([$email, $_SESSION['user_id']]);
        echo json_encode(['success' => true, 'message' => 'Email verified — you can chat now.']);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => 'Verification failed.']);
    }
    exit;
}

/* a banned session cannot log into or create another account in this browser.
   (logging out is still allowed; a fresh browser/incognito is a different story —
   that is what the ban_evade audit line below is for) */
if (($action === 'login' || $action === 'register') && !empty($_SESSION['username'])) {
    $__cur_ban = sx_active_ban($pdo, (string)$_SESSION['username']);
    if ($__cur_ban) { echo json_encode(sx_ban_payload($__cur_ban)); exit; }
}

/* --- 2. VISIT COUNTER (public, no session, one row in site_stats) --- */
if ($action === 'visit') {
    try {
        $pdo->exec("INSERT INTO site_stats (k, v) VALUES ('visits', 1)
                    ON DUPLICATE KEY UPDATE v = v + 1");
        $n = (int)$pdo->query("SELECT v FROM site_stats WHERE k = 'visits'")->fetchColumn();
        echo json_encode(['success' => true, 'visits' => $n]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => 'counter unavailable']);
    }
    exit;
}

/* ---------------- TREASURE HUNT: 10 chests per account, per cycle ---------------- */
function chest_catalog_path() { return __DIR__ . '/chest_catalog.json'; }

/* small int stat helper (site_stats rows: visits, chests_global, chests_round, abuse_at) */
function sx_stat_get($pdo, $k, $def = 0) {
    try {
        $q = $pdo->prepare("SELECT v FROM site_stats WHERE k = ?");
        $q->execute([$k]);
        $v = $q->fetchColumn();
        return $v === false ? $def : (int)$v;
    } catch (Exception $e) { return $def; }
}

/* every game can hold one chest; no rounds, no reshuffle — chests are placed
   on games the moment they are earned and stay there until opened */
define('CHEST_CAP', 100);

function chest_all_games() {
    $list = is_file(chest_catalog_path()) ? (json_decode(@file_get_contents(chest_catalog_path()), true) ?: []) : [];
    $paths = [];
    foreach ($list as $g) { if (!empty($g['f'])) $paths[] = (string)$g['f']; }
    return array_values(array_unique($paths));
}

/* put $n new chests on random games that do not hold one yet (max 100 total) */
function chest_spawn($pdo, $u, $n) {
    $n = (int)$n;
    if ($n <= 0) return null;
    $st = $pdo->prepare("SELECT games FROM user_chests WHERE username = ?");
    $st->execute([$u]);
    $games = json_decode((string)$st->fetchColumn(), true);
    if (!is_array($games)) $games = [];
    $room = CHEST_CAP - count($games);
    if ($room <= 0) return $games;
    $free = array_values(array_diff(chest_all_games(), $games));
    if (!$free) return $games;
    shuffle($free);
    $games = array_merge($games, array_slice($free, 0, min($n, $room, count($free))));
    $pdo->prepare("UPDATE user_chests SET games = ?, stock = ?, updated_at = ? WHERE username = ?")
        ->execute([json_encode(array_values($games)), count($games), time(), $u]);
    return $games;
}

/* `games` is now the list of games that currently carry a chest */
function chest_games($pdo, $u) {
    $st = $pdo->prepare("SELECT games FROM user_chests WHERE username = ?");
    $st->execute([$u]);
    $g = json_decode((string)$st->fetchColumn(), true);
    return is_array($g) ? array_values($g) : [];
}

function chest_state_row($pdo, $u) {
    $st = $pdo->prepare("SELECT tick FROM user_chests WHERE username = ?");
    $st->execute([$u]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        $pdo->prepare("INSERT INTO user_chests (username, cycle, games, opened, stock, tick, updated_at) VALUES (?,0,'[]','[]',0,0,?)")
            ->execute([$u, time()]);
        chest_spawn($pdo, $u, 10);          // starter chests, straight onto games
        return ['games' => chest_games($pdo, $u), 'tick' => 0];
    }
    return ['games' => chest_games($pdo, $u), 'tick' => (int)$row['tick']];
}

/* effective playtime for chest grants: take the client's live counter (the page
   ticks it every second) but never let it jump absurdly far past the saved one */
function chest_effective_pt($pdo, $userId) {
    $q = $pdo->prepare("SELECT playtime FROM users WHERE id = ?");
    $q->execute([$userId]);
    $db = (int)$q->fetchColumn();
    $pt = isset($_POST['pt']) ? (int)$_POST['pt'] : 0;
    if ($pt <= 0 || $pt < $db) return $db;
    return min($pt, $db + 21600);
}

/* active "Treasure Time" event → returns its end timestamp (0 when off) */
function chest_event_on($pdo) {
    try {
        $st = $pdo->prepare("SELECT until FROM live_feed WHERE kind = 'event' AND extra = 'treasure_time' AND until > ? ORDER BY id DESC LIMIT 1");
        $st->execute([time()]);
        $u = $st->fetchColumn();
        return $u ? (int)$u : 0;
    } catch (Exception $e) { return 0; }
}

/* 1 chest per 5 minutes of playtime (1 per 10s during Treasure Time). Each chest
   is immediately spawned onto a random free game; the board holds at most 100. */
function chest_grant($pdo, $u, $playtime) {
    $pt = max(0, (int)$playtime);
    try {
        $st = $pdo->prepare("SELECT tick, tick_interval FROM user_chests WHERE username = ?");
        $st->execute([$u]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) return 0;
        $tick = (int)$row['tick'];
        $interval = chest_event_on($pdo) ? 10 : 300;
        /* Treasure Time just started (or ended): re-anchor the tick to now so the
           seconds played before the switch are not converted at the new rate */
        if ((int)($row['tick_interval'] ?? 300) !== $interval) {
            $pdo->prepare("UPDATE user_chests SET tick = ?, tick_interval = ?, updated_at = ? WHERE username = ?")
                ->execute([$pt, $interval, time(), $u]);
            return count(chest_games($pdo, $u));
        }
        if ($pt >= $tick + $interval) {
            $gained = (int)floor(($pt - $tick) / $interval);
            if ($gained > 30) $gained = 30;           // no giant bursts after a long pause
            $tick = $tick + $gained * $interval;
            chest_spawn($pdo, $u, $gained);
            $pdo->prepare("UPDATE user_chests SET tick = ?, updated_at = ? WHERE username = ?")
                ->execute([$tick, time(), $u]);
            // keep the saved playtime in step with the tick, otherwise a reload
            // would drop the client counter below the tick and stall generation
            try {
                $pdo->prepare("UPDATE users SET playtime = GREATEST(playtime, ?) WHERE username = ?")
                    ->execute([$tick, $u]);
            } catch (Exception $e) {}
        }
        return count(chest_games($pdo, $u));
    } catch (Exception $e) { return 0; }
}



if ($action === 'chest_state') {
    if (!isset($_SESSION['user_id'])) {
        $gUntil = chest_event_on($pdo);
        echo json_encode(['success' => true, 'guest' => true,
            'global' => ['count' => sx_stat_get($pdo, 'chests_global') % 1000, 'goal' => 1000],
            'event' => $gUntil ? 'treasure_time' : null, 'event_until' => $gUntil,
            'interval' => $gUntil ? 10 : 300]);
        exit;
    }
    try {
        $u = (string)$_SESSION['username'];
        chest_state_row($pdo, $u);
        if (!chest_all_games()) { echo json_encode(['success' => false, 'message' => 'Chest catalog missing.']); exit; }
        $ptNow = chest_effective_pt($pdo, $_SESSION['user_id']);
        chest_grant($pdo, $u, $ptNow);
        $games = chest_games($pdo, $u);
        $evUntil = chest_event_on($pdo);
        $interval = $evUntil ? 10 : 300;
        /* seconds of playtime left before the next chest drops */
        $tickNow = 0;
        try {
            $tk = $pdo->prepare("SELECT tick FROM user_chests WHERE username = ?");
            $tk->execute([(string)$_SESSION['username']]);
            $tickNow = (int)$tk->fetchColumn();
        } catch (Exception $e) {}
        $nextIn = max(0, $tickNow + $interval - $ptNow);
        $tot = $pdo->prepare("SELECT coins, gems, rainbow_tokens, gold_tokens FROM users WHERE id = ?");
        $tot->execute([$_SESSION['user_id']]);
        $t = $tot->fetch(PDO::FETCH_ASSOC) ?: [];
        echo json_encode([
            'success' => true, 'games' => $games, 'count' => count($games), 'cap' => CHEST_CAP,
            'stock' => count($games), 'active' => $games,
            'event' => $evUntil ? 'treasure_time' : null, 'event_until' => $evUntil,
            'interval' => $interval, 'next_in' => $nextIn,
            'gems' => (int)($t['gems'] ?? 0), 'coins' => (int)($t['coins'] ?? 0),
            'rainbow_tokens' => (int)($t['rainbow_tokens'] ?? 0), 'gold_tokens' => (int)($t['gold_tokens'] ?? 0),
            'global' => ['count' => sx_stat_get($pdo, 'chests_global') % 1000, 'goal' => 1000,
                         'total' => sx_stat_get($pdo, 'chests_global')],
        ]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => 'Chest state unavailable.']);
    }
    exit;
}

if ($action === 'chest_open') {
    if (!isset($_SESSION['user_id'])) sx_auth_fail();
    $u = (string)$_SESSION['username'];
    $f = trim((string)($_POST['f'] ?? ''));
    if ($f === '' || strpos($f, '/ug/') !== 0) { echo json_encode(['success' => false, 'message' => 'Bad game.']); exit; }

    try {
        chest_state_row($pdo, $u);
        $ptNow = chest_effective_pt($pdo, $_SESSION['user_id']);
        chest_grant($pdo, $u, $ptNow);
        $games = chest_games($pdo, $u);
        if (!in_array($f, $games, true)) { echo json_encode(['success' => false, 'message' => 'No chest there — play 5 more minutes to earn one.']); exit; }

        // odds: 90% coins / 9% gems / 0.5% gold cursor / 0.3% gold dragon / 0.2% rainbow token
        // Treasure Time: rainbow token ×5 (1%), the extra 0.8% is taken from the coin slice.
        $evUntil = chest_event_on($pdo);
        $roll = mt_rand(0, 999);
        $reward = ['type' => 'coins', 'amount' => 500, 'item' => '', 'label' => '+500 coins'];
        if ($evUntil) {
            if ($roll < 892) {
                $reward = ['type' => 'coins', 'amount' => 500, 'item' => '', 'label' => '+500 coins'];
            } elseif ($roll < 982) {
                $reward = ['type' => 'gems', 'amount' => 25, 'item' => '', 'label' => '+25 gems'];
            } elseif ($roll < 987) {
                $reward = ['type' => 'cursor', 'amount' => 1, 'item' => 'solid_gold', 'label' => 'Solid Gold Cursor'];
            } elseif ($roll < 990) {
                $reward = ['type' => 'pet', 'amount' => 1, 'item' => 'solid_gold_dragon', 'label' => 'Solid Gold Dragon'];
            } else {
                $reward = ['type' => 'token', 'amount' => 1, 'item' => 'rainbow_token', 'label' => 'Rainbow Token'];
            }
        } elseif ($roll < 900) {
            $reward = ['type' => 'coins', 'amount' => 500, 'item' => '', 'label' => '+500 coins'];
        } elseif ($roll < 990) {
            $reward = ['type' => 'gems', 'amount' => 25, 'item' => '', 'label' => '+25 gems'];
        } elseif ($roll < 995) {
            $reward = ['type' => 'cursor', 'amount' => 1, 'item' => 'solid_gold', 'label' => 'Solid Gold Cursor'];
        } elseif ($roll < 998) {
            $reward = ['type' => 'pet', 'amount' => 1, 'item' => 'solid_gold_dragon', 'label' => 'Solid Gold Dragon'];
        } else {
            $reward = ['type' => 'token', 'amount' => 1, 'item' => 'rainbow_token', 'label' => 'Rainbow Token'];
        }

        $pdo->beginTransaction();

        if ($reward['type'] === 'coins' || $reward['type'] === 'gems') {
            $col = $reward['type'];
            $pdo->prepare("UPDATE users SET $col = $col + ? WHERE id = ?")->execute([(int)$reward['amount'], $_SESSION['user_id']]);
        } elseif ($reward['type'] === 'cursor') {
            $q = $pdo->prepare("SELECT owned_cursors FROM users WHERE id = ?");
            $q->execute([$_SESSION['user_id']]);
            $curs = json_decode((string)$q->fetchColumn(), true) ?: [];
            if (!in_array('solid_gold', $curs, true)) {
                $curs[] = 'solid_gold';
                $pdo->prepare("UPDATE users SET owned_cursors = ? WHERE id = ?")->execute([json_encode($curs), $_SESSION['user_id']]);
            } else {
                // duplicate → compensates in coins
                $pdo->prepare("UPDATE users SET coins = coins + 1000 WHERE id = ?")->execute([$_SESSION['user_id']]);
                $reward = ['type' => 'coins', 'amount' => 1000, 'item' => '', 'label' => 'Duplicate cursor → +1,000 coins'];
            }
        } elseif ($reward['type'] === 'pet') {
            $q = $pdo->prepare("SELECT owned_pets FROM users WHERE id = ?");
            $q->execute([$_SESSION['user_id']]);
            $pets = json_decode((string)$q->fetchColumn(), true) ?: [];
            if (count($pets) < 50) {
                $pets[] = 'solid_gold_dragon::' . (time() * 1000) . '_' . mt_rand(10, 99);
                $pdo->prepare("UPDATE users SET owned_pets = ? WHERE id = ?")->execute([json_encode($pets), $_SESSION['user_id']]);
            } else {
                $pdo->prepare("UPDATE users SET coins = coins + 5000 WHERE id = ?")->execute([$_SESSION['user_id']]);
                $reward = ['type' => 'coins', 'amount' => 5000, 'item' => '', 'label' => 'Pet inventory full → +5,000 coins'];
            }
        } elseif ($reward['type'] === 'token') {
            $pdo->prepare("UPDATE users SET rainbow_tokens = rainbow_tokens + 1 WHERE id = ?")->execute([$_SESSION['user_id']]);
        }

        /* the chest is consumed: that game simply loses its chest, no rounds */
        $games = array_values(array_diff($games, [$f]));
        $pdo->prepare("UPDATE user_chests SET games = ?, opened = '[]', stock = ?, updated_at = ? WHERE username = ?")
            ->execute([json_encode($games), count($games), time(), $u]);

        $pdo->prepare("INSERT INTO chest_log (username, game, reward, amount, item, ts) VALUES (?,?,?,?,?,?)")
            ->execute([$u, $f, $reward['type'], (int)$reward['amount'], (string)$reward['item'], time()]);

        $pdo->commit();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo json_encode(['success' => false, 'message' => 'Could not open the chest.']);
        exit;
    }

    /* community counter: lifetime chests opened, every 1,000 gives everyone a
       Gold Token (10 % also a Rainbow Token). No round numbers any more. */
    $global = ['count' => 0, 'goal' => 1000, 'total' => 0];
    $global_done = false;
    try {
        $pdo->exec("INSERT INTO site_stats (k, v) VALUES ('chests_global', 1) ON DUPLICATE KEY UPDATE v = v + 1");
        $g = sx_stat_get($pdo, 'chests_global');
        $paid = sx_stat_get($pdo, 'chests_milestone', 0);
        if ($g >= $paid + 1000) {
            $pdo->exec("UPDATE users SET gold_tokens = gold_tokens + 1");
            $pdo->exec("UPDATE users SET rainbow_tokens = rainbow_tokens + 1 WHERE RAND() < 0.10");
            $pdo->prepare("INSERT INTO site_stats (k, v) VALUES ('chests_milestone', ?) ON DUPLICATE KEY UPDATE v = ?")
                ->execute([$g, $g]);
            $global_done = true;
        }
        $global = ['count' => $g % 1000, 'goal' => 1000, 'total' => $g];
    } catch (Exception $e) {}

    $tot = $pdo->prepare("SELECT coins, gems, rainbow_tokens, gold_tokens FROM users WHERE id = ?");
    $tot->execute([$_SESSION['user_id']]);
    $t = $tot->fetch(PDO::FETCH_ASSOC) ?: [];

    $interval = $evUntil ? 10 : 300;
    $nextIn = null;
    try {
        $tk = $pdo->prepare("SELECT tick FROM user_chests WHERE username = ?");
        $tk->execute([$u]);
        $nextIn = max(0, (int)$tk->fetchColumn() + $interval - $ptNow);
    } catch (Exception $e) {}

    echo json_encode([
        'success' => true,
        'reward' => $reward,
        'games' => $games, 'count' => count($games), 'cap' => CHEST_CAP,
        'stock' => count($games), 'active' => $games,
        'coins' => (int)($t['coins'] ?? 0), 'gems' => (int)($t['gems'] ?? 0),
        'rainbow_tokens' => (int)($t['rainbow_tokens'] ?? 0), 'gold_tokens' => (int)($t['gold_tokens'] ?? 0),
        'global' => $global, 'global_done' => $global_done,
        'event' => $evUntil ? 'treasure_time' : null, 'event_until' => $evUntil,
        'interval' => $interval, 'next_in' => $nextIn,
    ]);
    exit;
}

/* NOTE: there used to be an "instant reconnect" helper here that trusted
   $_POST['username'] and silently bound the session to that account. That made
   any username (including Admin) forgeable by anyone. Removed — the session can
   only be created by a real password login/register. */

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
        @session_regenerate_id(true);
        $_SESSION['user_id'] = $pdo->lastInsertId();
        $_SESSION['username'] = $username;
        $_SESSION['auth_at'] = time();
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
        /* banned accounts can authenticate only to be told they are banned —
           no session is created, so there is nothing to reuse from the console */
        $__login_ban = sx_active_ban($pdo, (string)$user['username']);
        if ($__login_ban) { echo json_encode(sx_ban_payload($__login_ban)); exit; }
        @session_regenerate_id(true);   // prevent session fixation
        $_SESSION['user_id'] = $user['id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['auth_at'] = time();
        echo json_encode(["success" => true, "data" => $user]);
    } else {
        echo json_encode(["success" => false, "message" => "Invalid username or password."]);
    }
    exit;
}

// --- 4b. LOGOUT ---
if ($action === 'logout') {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    @session_destroy();
    echo json_encode(["success" => true]);
    exit;
}

// --- 5. LOAD DATA ---
if ($action === 'load') {
    if (sx_from_game_frame()) { echo json_encode(['success' => false, 'message' => 'Account data is not available inside games.']); exit; }
    if (!isset($_SESSION['user_id'])) sx_auth_fail();

    // ADDED event_playtime_count to the SELECT query
    $stmt = $pdo->prepare("SELECT coins, gems, playtime, rainbow_tokens, gold_tokens, owned_cursors, equipped_cursor, owned_pets, active_pet, pet_ages, last_online, sakura_coins, event_tasks, owned_chests, prestige_level, profile_pic, owned_items, boost_end, boost_cd, game_stats, owned_gamer_cards, equipped_gamer_card, has_entered_event, event_playtime_count, xmas_gifts, xmas_sec, xmas_opened FROM users WHERE id = ?");
    $stmt->execute([$_SESSION['user_id']]);
    $data = $stmt->fetch(PDO::FETCH_ASSOC);

    /* JSON-map columns MUST leave here as objects. An empty PHP array serialises
       as `[]`, the browser parses that as a JS Array, and `ages[uid] = 600` on an
       Array is a non-index property that JSON.stringify drops → pet levels were
       never saved again (accounts poisoned by chest/mail/evolve/trade writes).
       Normalising on read repairs those rows for every client, old pages too. */
    if (is_array($data)) {
        foreach (['pet_ages', 'game_stats'] as $mapCol) {
            $m = $data[$mapCol] ?? null;
            if (is_string($m)) { $m = json_decode($m, true); }
            $data[$mapCol] = json_encode(is_array($m) ? (object)$m : new stdClass());
        }
    }

    echo json_encode(["success" => true, "data" => $data]);
    exit;
}

/* 三向合并：base=客户端上次看到的值，cur=客户端现在的值，db=数据库现在的值。
   客户端删掉的（base 有、cur 没有）从 db 里减掉；客户端加的照加。
   这样「另一个页面/服务端刚发的东西」不会被整包存档覆盖掉，卖掉的也不会诈尸。
   只对「同一 id 可重复」的计数器列表有意义（宠物 uid 唯一，等价于 0/1）。*/
function merge_counts3($baseJson, $curJson, $dbJson) {
    $b = json_decode($baseJson, true);
    $c = json_decode($curJson, true);
    $d = json_decode($dbJson, true);
    if (!is_array($b) || !is_array($c) || !is_array($d)) return null;
    $count = function ($arr) {
        $m = [];
        foreach ($arr as $v) { $k = (string)$v; $m[$k] = ($m[$k] ?? 0) + 1; }
        return $m;
    };
    $cb = $count($b); $cc = $count($c); $cd = $count($d);
    $out = [];
    $ids = array_unique(array_merge(array_keys($cb), array_keys($cc), array_keys($cd)));
    foreach ($ids as $id) {
        $n = ($cd[$id] ?? 0) + (($cc[$id] ?? 0) - ($cb[$id] ?? 0));
        if ($n < 0) $n = 0;
        for ($i = 0; $i < $n; $i++) $out[] = $id;
    }
    return $out;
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

// --- 6. SAVE DATA ---
if ($action === 'save') {
    if (sx_from_game_frame()) { echo json_encode(['success' => false, 'message' => 'Account data is not available inside games.']); exit; }
    if (!isset($_SESSION['user_id'])) sx_auth_fail();

    // 只更新客户端真的提交了的列。
    // 以前这里对没提交的列用 ?? '{}' 兜底 → 门户每次存档都会把 owned_chests 写成 {}，
    // 直接把 chest_backend.php 存进去的宝箱清空（宝箱、开箱奖励都这么没的）。
    // 现在没提交的列一律不碰，谁管的列谁写。
    $post = $_POST;

    /* JSON-map columns (pet_ages / game_stats): always store an OBJECT.
       A legacy client that loaded a poisoned `[]` row keeps re-sending `[]`
       (JSON.stringify of an Array holding uid keys is always "[]"). Such a
       payload carries NO information, so the column is left untouched instead
       of being overwritten — the DB value survives until that tab reloads.
       A real map is re-encoded from the decoded array, which also turns a
       stored `[]`/garbage into `{}`. */
    foreach (['pet_ages', 'game_stats'] as $mapCol) {
        if (!array_key_exists($mapCol, $post)) continue;
        $raw = trim((string)$post[$mapCol]);
        if ($raw !== '' && $raw[0] === '[') { unset($post[$mapCol]); continue; }  // JSON list ⇒ nothing to save
        $dec = json_decode($raw, true);
        if (!is_array($dec)) $dec = [];
        $post[$mapCol] = json_encode((object)$dec);
    }

    // 夹一下圣诞计时，防止客户端传脏值
    if (isset($post['xmas_sec'])) {
        $post['xmas_sec'] = max(0, min(599, (int)$post['xmas_sec']));
    }
    if (isset($post['xmas_gifts'])) {
        $post['xmas_gifts'] = max(0, (int)$post['xmas_gifts']);
    }

    // Rainbow / Gold Tokens are granted by the server (chest world reward) and
    // only spent by the client. Never let a save raise them above what the
    // account owns.
    foreach (['rainbow_tokens', 'gold_tokens'] as $tokCol) {
        if (!array_key_exists($tokCol, $post)) continue;
        try {
            $q = $pdo->prepare("SELECT $tokCol FROM users WHERE id = ?");
            $q->execute([$_SESSION['user_id']]);
            $dbTok = (int)$q->fetchColumn();
            $post[$tokCol] = max(0, min((int)$post[$tokCol], $dbTok));
        } catch (Exception $e) {
            unset($post[$tokCol]);
        }
    }

    /* console-cheat detection (record only, never blocks): one save that raises
       coins by >1,000,000 (or gems by >10,000) is not gameplay income — it shows
       up in the admin panel's audit list with the username and IP. */
    if (array_key_exists('coins', $post) || array_key_exists('gems', $post)) {
        try {
            $q = $pdo->prepare("SELECT coins, gems FROM users WHERE id = ?");
            $q->execute([$_SESSION['user_id']]);
            $cur = $q->fetch(PDO::FETCH_ASSOC) ?: ['coins' => 0, 'gems' => 0];
            $dc = array_key_exists('coins', $post) ? (int)$post['coins'] - (int)$cur['coins'] : 0;
            $dg = array_key_exists('gems', $post) ? (int)$post['gems'] - (int)$cur['gems'] : 0;
            if ($dc > 1000000 || $dg > 10000) {
                $ip = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '');
                if (strpos($ip, ',') !== false) { $pi = explode(',', $ip); $ip = trim(end($pi)); }
                $pdo->prepare("INSERT INTO admin_audit (actor, act, target, detail, ts, ip) VALUES (?,?,?,?,?,?)")
                    ->execute([
                        (string)$_SESSION['username'], 'coin_spike', (string)$_SESSION['username'],
                        'coins+' . $dc . ' gems+' . $dg . ' pt=' . (int)($post['playtime'] ?? 0)
                        . ' (' . (int)$cur['coins'] . '->' . (int)($post['coins'] ?? $cur['coins']) . ')',
                        time(), substr($ip, 0, 64),
                    ]);
            }
        } catch (Exception $e) {}
    }

    if (isset($post['playtime'])) {
        try { chest_grant($pdo, (string)$_SESSION['username'], (int)$post['playtime']); } catch (Exception $e) {}
    }

    $num_cols = ['coins', 'gems', 'playtime', 'rainbow_tokens', 'gold_tokens', 'sakura_coins', 'boost_end', 'boost_cd',
                 'xmas_gifts', 'xmas_sec', 'xmas_opened', 'prestige_level', 'event_playtime_count'];
    $txt_cols = ['owned_cursors', 'equipped_cursor', 'owned_pets', 'active_pet', 'pet_ages',
                 'event_tasks', 'owned_chests', 'owned_items', 'game_stats',
                 'owned_gamer_cards', 'equipped_gamer_card', 'profile_pic'];

    // 三个「会从别的页面进东西」的集合列做三向合并（宝箱奖励、开箱宠物、邮箱物品等）
    $merge_cols = ['owned_pets', 'owned_cursors', 'owned_items'];
    $merged_out = [];
    $needMerge = false;
    foreach ($merge_cols as $c) {
        if (isset($post[$c]) && isset($post['base_' . $c])) { $needMerge = true; break; }
    }
    $dbRow = null;
    if ($needMerge) {
        try {
            $sel = $pdo->prepare("SELECT owned_pets, owned_cursors, owned_items FROM users WHERE id = ?");
            $sel->execute([$_SESSION['user_id']]);
            $dbRow = $sel->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Exception $e) { $dbRow = null; }
    }
    if (is_array($dbRow)) {
        foreach ($merge_cols as $c) {
            if (!isset($post[$c]) || !isset($post['base_' . $c])) continue;
            $baseJ = (string)$post['base_' . $c];
            $dbV   = (string)($dbRow[$c] ?? '[]');
            // 旧客户端 / base 为空但库里已经有东西：按「并集」处理，绝不把客户端列表当成新增再叠一遍
            if (trim($baseJ) === '' || trim($baseJ) === '[]' || trim($baseJ) === 'null') $baseJ = $dbV;
            $m = merge_counts3($baseJ, (string)$post[$c], $dbV);
            if ($m !== null) {
                $post[$c] = json_encode($m);
                $merged_out[$c] = $m;
            }
        }
    }

    $sets = []; $vals = [];
    foreach ($num_cols as $c) {
        if (array_key_exists($c, $post)) { $sets[] = "$c = ?"; $vals[] = (int)$post[$c]; }
    }
    foreach ($txt_cols as $c) {
        if (array_key_exists($c, $post)) { $sets[] = "$c = ?"; $vals[] = (string)$post[$c]; }
    }
    $sets[] = 'last_online = ?'; $vals[] = time() * 1000;
    $vals[] = $_SESSION['user_id'];

    $stmt = $pdo->prepare("UPDATE users SET " . implode(', ', $sets) . " WHERE id = ?");
    $stmt->execute($vals);

    echo json_encode(["success" => true, "cols" => count($sets) - 1,
                      "merged" => $merged_out]);
    exit;
}

// --- 7. ENTER EVOLUTION EVENT ---
if ($action === 'enter_evolution_event') {
    if (sx_from_game_frame()) { echo json_encode(['success' => false, 'message' => 'Account data is not available inside games.']); exit; }
    if (!isset($_SESSION['user_id'])) sx_auth_fail();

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
                    // 月度奖励同样保留词条规则：5% golden；🌮 taco 只在 Taco Rain 活动期间
                    $roll = mt_rand(1, 1000);
                    $tr = $roll <= 50 ? '::golden'
                        : (($roll <= 350 && taco_event_active($pdo)) ? '::taco'
                        : (($roll <= 100 && gingerbread_event_active($pdo)) ? '::gingerbread' : ''));
                    $uid = 'gb::' . round(microtime(true) * 1000) . '_' . mt_rand(100, 999) . $tr;
                    $pets[] = $uid;
                    $ages[$uid] = 0; 
                    
                    $upd = $pdo->prepare("UPDATE users SET owned_pets = ?, pet_ages = ? WHERE id = ?");
                    $upd->execute([json_encode(array_values($pets)), json_encode((object)$ages), $p['id']]);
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
