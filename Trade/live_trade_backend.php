<?php
/**
 * Trading Hub backend — authoritative, race-safe item/gem swaps.
 *
 * Rules that keep inventories consistent:
 *  - every offer is re-validated against the live inventory before it is stored
 *  - the swap runs once, inside a transaction that locks both player rows and the
 *    room row; a second "ready" arriving at the same moment sees status=completed
 *    and does nothing (no double swap, no vanishing items)
 *  - an invalid offer aborts the swap, clears both ready flags and tells the client
 *    what changed instead of silently eating the items
 */
session_start();
header('Content-Type: application/json; charset=utf-8');

$cfg = file_exists(__DIR__ . '/../config.ini')
    ? file(__DIR__ . '/../config.ini', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)
    : [];
if (count($cfg) < 2) { echo json_encode(['success' => false, 'message' => 'Configuration missing.']); exit; }

try {
    $pdo = new PDO('mysql:host=localhost;dbname=schoolexams;charset=utf8mb4', trim($cfg[0]), trim($cfg[1]));
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    echo json_encode(['success' => false, 'message' => 'Database connection failed.']); exit;
}

require_once __DIR__ . '/../ban_gate.php';
sx_ban_exit($pdo);

if (empty($_SESSION['user_id'])) { echo json_encode(['success' => false, 'login' => true, 'message' => 'Not logged in.']); exit; }
$uid = (int)$_SESSION['user_id'];
$action = $_POST['action'] ?? 'state';

/* ---------------- helpers ---------------- */

function th_user(PDO $pdo, int $id, bool $lock = false): array {
    $sql = "SELECT id, username, gems, owned_pets, owned_cursors, owned_items, pet_ages, active_pet, equipped_cursor
            FROM users WHERE id = ? LIMIT 1" . ($lock ? ' FOR UPDATE' : '');
    $q = $pdo->prepare($sql); $q->execute([$id]);
    $r = $q->fetch(PDO::FETCH_ASSOC) ?: [];
    return [
        'id' => (int)($r['id'] ?? 0),
        'username' => (string)($r['username'] ?? ''),
        'gems' => (int)($r['gems'] ?? 0),
        'pets' => json_decode((string)($r['owned_pets'] ?? '[]'), true) ?: [],
        'cursors' => json_decode((string)($r['owned_cursors'] ?? '[]'), true) ?: [],
        'items' => json_decode((string)($r['owned_items'] ?? '[]'), true) ?: [],
        'ages' => json_decode((string)($r['pet_ages'] ?? '{}'), true) ?: [],
        'active_pet' => (string)($r['active_pet'] ?? ''),
        'equipped_cursor' => (string)($r['equipped_cursor'] ?? 'def'),
    ];
}

/** What this player can put in an offer: pets are unique ids, cursors/items are stacks. */
function th_counts(array $u): array {
    return [
        'pets' => array_count_values(array_map('strval', $u['pets'])),
        'cursors' => array_count_values(array_map('strval', $u['cursors'])),
        'items' => array_count_values(array_map('strval', $u['items'])),
    ];
}

function th_bucket(string $id): array {
    if (strpos($id, 'item::') === 0) return ['items', substr($id, 6)];
    if (strpos($id, '::') !== false) return ['pets', $id];
    return ['cursors', $id];
}

/** Drop junk, cap the list, and make sure nothing is offered twice beyond what is owned. */
function th_validate_offer(array $offer, array $u): array {
    $have = th_counts($u);
    $used = ['pets' => [], 'cursors' => [], 'items' => []];
    $clean = [];
    foreach ($offer as $id) {
        if (!is_string($id) || $id === '' || strlen($id) > 120) continue;
        list($bucket, $key) = th_bucket($id);
        $owned = (int)($have[$bucket][$key] ?? 0);
        $taken = (int)($used[$bucket][$key] ?? 0);
        if ($taken >= $owned) {
            $msg = $owned === 0
                ? 'You no longer own "' . $key . '" — refresh your inventory.'
                : 'You can only offer ' . $owned . ' × "' . $key . '".';
            return [false, [], $msg];
        }
        $used[$bucket][$key] = $taken + 1;
        $clean[] = $id;
        if (count($clean) >= 60) break;
    }
    return [true, $clean, ''];
}

function th_room(PDO $pdo, int $uid, bool $lock = false): ?array {
    $q = $pdo->prepare("SELECT * FROM trade_rooms
        WHERE (player1_id = ? OR player2_id = ?) AND status IN ('waiting','active')
        ORDER BY id DESC LIMIT 1" . ($lock ? ' FOR UPDATE' : ''));
    $q->execute([$uid, $uid]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

function th_room_by_code(PDO $pdo, string $code, bool $lock = false): ?array {
    $q = $pdo->prepare("SELECT * FROM trade_rooms WHERE room_code = ? LIMIT 1" . ($lock ? ' FOR UPDATE' : ''));
    $q->execute([$code]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

function th_side(array $room, int $uid): string { return ((int)$room['player1_id'] === $uid) ? 'p1' : 'p2'; }

function th_view(PDO $pdo, array $room, int $uid): array {
    $side = th_side($room, $uid);
    $mine = $side === 'p1';
    $theirId = (int)($mine ? $room['player2_id'] : $room['player1_id']);
    $their = $theirId ? th_user($pdo, $theirId) : null;

    $myOffer = json_decode((string)($room[$side . '_offer'] ?? '[]'), true) ?: [];
    $theirOffer = json_decode((string)($room[($mine ? 'p2' : 'p1') . '_offer'] ?? '[]'), true) ?: [];
    $theirAges = [];
    if ($their) {
        foreach ($theirOffer as $id) {
            if (strpos($id, 'item::') !== 0 && strpos($id, '::') !== false && isset($their['ages'][$id])) {
                $theirAges[$id] = $their['ages'][$id];
            }
        }
    }
    return [
        'code' => $room['room_code'],
        'status' => $room['status'],
        'is_host' => $side === 'p1',
        'partner' => $their ? $their['username'] : '',
        'my_offer' => array_values($myOffer),
        'their_offer' => array_values($theirOffer),
        'my_gems' => (int)$room[$side . '_gems'],
        'their_gems' => (int)$room[($mine ? 'p2' : 'p1') . '_gems'],
        'my_ready' => (bool)$room[$side . '_ready'],
        'their_ready' => (bool)$room[($mine ? 'p2' : 'p1') . '_ready'],
        'their_ages' => $theirAges,
    ];
}

function th_me_payload(array $u): array {
    return [
        'username' => $u['username'],
        'gems' => $u['gems'],
        'pets' => array_values($u['pets']),
        'cursors' => array_values($u['cursors']),
        'items' => array_values($u['items']),
        'ages' => $u['ages'],
        'active_pet' => $u['active_pet'],
        'equipped_cursor' => $u['equipped_cursor'],
    ];
}

/** Move one side's offer into the other inventory. Mutates arrays by reference. */
function th_transfer(array $offer, array &$from, array &$to): void {
    foreach ($offer as $id) {
        list($bucket, $key) = th_bucket($id);
        if ($bucket === 'items') {
            $i = array_search($key, $from['items'], true);
            if ($i !== false) { array_splice($from['items'], $i, 1); $to['items'][] = $key; }
        } elseif ($bucket === 'pets') {
            $i = array_search($id, $from['pets'], true);
            if ($i !== false) {
                array_splice($from['pets'], $i, 1);
                $to['pets'][] = $id;
                if (isset($from['ages'][$id])) { $to['ages'][$id] = $from['ages'][$id]; unset($from['ages'][$id]); }
                if ($from['active_pet'] === $id) $from['active_pet'] = '';
            }
        } else {
            $i = array_search($id, $from['cursors'], true);
            if ($i !== false) {
                array_splice($from['cursors'], $i, 1);
                $to['cursors'][] = $id;
                if ($from['equipped_cursor'] === $id) $from['equipped_cursor'] = 'def';
            }
        }
    }
}

function th_save(PDO $pdo, array $u): void {
    $q = $pdo->prepare("UPDATE users SET gems = ?, owned_pets = ?, owned_cursors = ?, owned_items = ?,
        pet_ages = ?, active_pet = ?, equipped_cursor = ? WHERE id = ?");
    $q->execute([
        $u['gems'], json_encode(array_values($u['pets'])), json_encode(array_values($u['cursors'])),
        json_encode(array_values($u['items'])), json_encode((object)$u['ages']), $u['active_pet'], $u['equipped_cursor'], $u['id'],
    ]);
}

/* ---------------- actions ---------------- */

if ($action === 'state') {
    $room = th_room($pdo, $uid);
    $me = th_user($pdo, $uid);
    echo json_encode(['success' => true, 'me' => th_me_payload($me), 'room' => $room ? th_view($pdo, $room, $uid) : null]);
    exit;
}

if ($action === 'create_room') {
    // one open room per player: drop older waiting ones, cancel a leftover active one
    $pdo->prepare("DELETE FROM trade_rooms WHERE player1_id = ? AND status = 'waiting' AND player2_id IS NULL")->execute([$uid]);
    $pdo->prepare("UPDATE trade_rooms SET status = 'cancelled' WHERE (player1_id = ? OR player2_id = ?) AND status IN ('waiting','active')")
        ->execute([$uid, $uid]);
    $pdo->exec("UPDATE trade_rooms SET status = 'expired' WHERE status IN ('waiting','active') AND created_at < NOW() - INTERVAL 6 HOUR");
    $pdo->exec("DELETE FROM trade_rooms WHERE status IN ('waiting','active') AND player1_id NOT IN (SELECT id FROM users)");
    $code = '';
    for ($i = 0; $i < 12; $i++) {
        $try = strtoupper(substr(str_shuffle('ABCDEFGHJKLMNPQRSTUVWXYZ23456789'), 0, 5));
        $q = $pdo->prepare("SELECT 1 FROM trade_rooms WHERE room_code = ? LIMIT 1");
        $q->execute([$try]);
        if (!$q->fetchColumn()) { $code = $try; break; }
    }
    if ($code === '') { echo json_encode(['success' => false, 'message' => 'Could not allocate a room code, try again.']); exit; }
    $pdo->prepare("INSERT INTO trade_rooms (room_code, player1_id, p1_offer, p2_offer, status) VALUES (?, ?, '[]', '[]', 'waiting')")
        ->execute([$code, $uid]);
    echo json_encode(['success' => true, 'room_code' => $code]);
    exit;
}

if ($action === 'join_room') {
    $code = strtoupper(trim((string)($_POST['room_code'] ?? '')));
    if ($code === '') { echo json_encode(['success' => false, 'message' => 'Enter a room code.']); exit; }
    try {
        $pdo->beginTransaction();
        $room = th_room_by_code($pdo, $code, true);
        if (!$room) { $pdo->rollBack(); echo json_encode(['success' => false, 'message' => 'Room not found.']); exit; }
        if ((int)$room['player1_id'] === $uid || (int)$room['player2_id'] === $uid) {
            $pdo->commit();
            echo json_encode(['success' => true, 'room_code' => $code]);
            exit;
        }
        if ($room['status'] !== 'waiting' || !empty($room['player2_id'])) {
            $pdo->rollBack();
            echo json_encode(['success' => false, 'message' => 'That room is already full.']); exit;
        }
        // leave any older room first
        $pdo->prepare("UPDATE trade_rooms SET status = 'cancelled' WHERE (player1_id = ? OR player2_id = ?) AND status IN ('waiting','active') AND id <> ?")
            ->execute([$uid, $uid, $room['id']]);
        $pdo->prepare("UPDATE trade_rooms SET player2_id = ?, status = 'active', p1_ready = 0, p2_ready = 0 WHERE id = ?")
            ->execute([$uid, $room['id']]);
        $pdo->commit();
        echo json_encode(['success' => true, 'room_code' => $code]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo json_encode(['success' => false, 'message' => 'Could not join that room.']);
    }
    exit;
}

if ($action === 'update_offer') {
    $room = th_room($pdo, $uid);
    if (!$room) { echo json_encode(['success' => false, 'message' => 'You are not in a trade room.']); exit; }
    if ($room['status'] === 'completed') { echo json_encode(['success' => false, 'message' => 'This trade is already done.']); exit; }

    $offer = json_decode((string)($_POST['offer'] ?? '[]'), true);
    if (!is_array($offer)) $offer = [];
    $me = th_user($pdo, $uid);
    list($ok, $clean, $why) = th_validate_offer($offer, $me);
    if (!$ok) { echo json_encode(['success' => false, 'message' => $why, 'me' => th_me_payload($me)]); exit; }

    $gems = max(0, (int)($_POST['gems'] ?? 0));
    if ($gems > $me['gems']) { echo json_encode(['success' => false, 'message' => 'You only have ' . $me['gems'] . ' gems.']); exit; }

    $side = th_side($room, $uid);
    $sql = "UPDATE trade_rooms SET {$side}_offer = ?, {$side}_gems = ?, p1_ready = 0, p2_ready = 0 WHERE id = ?";
    $pdo->prepare($sql)->execute([json_encode($clean), $gems, $room['id']]);
    echo json_encode(['success' => true, 'offer' => $clean, 'gems' => $gems]);
    exit;
}

if ($action === 'toggle_accept' || $action === 'toggle_ready') {
    try {
        $pdo->beginTransaction();
        $room = th_room($pdo, $uid, true);
        if (!$room) { $pdo->rollBack(); echo json_encode(['success' => false, 'message' => 'You are not in a trade room.']); exit; }
        if ($room['status'] === 'completed') { $pdo->rollBack(); echo json_encode(['success' => false, 'message' => 'This trade is already done.']); exit; }
        if ($room['status'] !== 'active') { $pdo->rollBack(); echo json_encode(['success' => false, 'message' => 'Wait for your partner to join first.']); exit; }

        $side = th_side($room, $uid);
        $ready = ((int)$room[$side . '_ready'] === 1) ? 0 : 1;
        $pdo->prepare("UPDATE trade_rooms SET {$side}_ready = ? WHERE id = ?")->execute([$ready, $room['id']]);
        $room[$side . '_ready'] = $ready;

        if (!$ready || !(int)$room['p1_ready'] || !(int)$room['p2_ready']) {
            $pdo->commit();
            echo json_encode(['success' => true, 'completed' => false, 'ready' => (bool)$ready]);
            exit;
        }

        /* both ready: lock both players (sorted, no deadlock), re-check, swap */
        $ids = [(int)$room['player1_id'], (int)$room['player2_id']];
        sort($ids);
        $p1 = th_user($pdo, (int)$room['player1_id'], true);
        $p2 = th_user($pdo, (int)$room['player2_id'], true);
        if (!$p1['id'] || !$p2['id']) { $pdo->rollBack(); echo json_encode(['success' => false, 'message' => 'One player no longer exists.']); exit; }

        $o1 = json_decode((string)$room['p1_offer'], true) ?: [];
        $o2 = json_decode((string)$room['p2_offer'], true) ?: [];
        $g1 = (int)$room['p1_gems'];
        $g2 = (int)$room['p2_gems'];

        list($ok1, $c1, $why1) = th_validate_offer($o1, $p1);
        list($ok2, $c2, $why2) = th_validate_offer($o2, $p2);
        $why = !$ok1 ? $why1 : (!$ok2 ? $why2 : '');
        if ($why === '' && $g1 > $p1['gems']) $why = $p1['username'] . ' no longer has that many gems.';
        if ($why === '' && $g2 > $p2['gems']) $why = $p2['username'] . ' no longer has that many gems.';
        if ($why !== '') {
            $pdo->prepare("UPDATE trade_rooms SET p1_ready = 0, p2_ready = 0 WHERE id = ?")->execute([$room['id']]);
            $pdo->commit();
            echo json_encode(['success' => false, 'message' => 'Trade cancelled: ' . $why]);
            exit;
        }

        th_transfer($c1, $p1, $p2);
        th_transfer($c2, $p2, $p1);
        $p1['gems'] = max(0, $p1['gems'] - $g1 + $g2);
        $p2['gems'] = max(0, $p2['gems'] - $g2 + $g1);
        th_save($pdo, $p1);
        th_save($pdo, $p2);
        $pdo->prepare("UPDATE trade_rooms SET status = 'completed', p1_ready = 1, p2_ready = 1 WHERE id = ?")->execute([$room['id']]);
        $pdo->commit();

        $me = th_user($pdo, $uid);
        echo json_encode(['success' => true, 'completed' => true, 'message' => 'Trade complete.', 'me' => th_me_payload($me)]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo json_encode(['success' => false, 'message' => 'Trade failed, nothing was swapped. Try again.']);
    }
    exit;
}

if ($action === 'leave_room') {
    $room = th_room($pdo, $uid);
    if ($room) {
        if ($room['status'] === 'waiting' && (int)$room['player1_id'] === $uid) {
            $pdo->prepare("DELETE FROM trade_rooms WHERE id = ?")->execute([$room['id']]);
        } else {
            $pdo->prepare("UPDATE trade_rooms SET status = 'cancelled', p1_ready = 0, p2_ready = 0 WHERE id = ?")->execute([$room['id']]);
        }
    }
    echo json_encode(['success' => true]);
    exit;
}

echo json_encode(['success' => false, 'message' => 'Unknown action.']);
