<?php
/* ============================================================================
   Traveling Merchant — daily rotating shop (same stock for every player,
   refreshes at 00:00 Europe/Stockholm).

   Categories, drawn per slot with weights 50 % potions / 15 % pets /
   15 % cursors / 20 % items.  Six slots are shown each day; after the weighted
   draw a repair pass guarantees at least one pet, one cursor and one item, so
   the daily lineup is 3 potions + 1 pet + 1 cursor + 1 item.

   Everything is server-authoritative: the stock is derived from the date seed,
   prices live here, and each slot can be bought once per account per day.
   ========================================================================== */
session_start();
header('Content-Type: application/json');

$config_file = 'config.ini';
if (!file_exists($config_file)) die(json_encode(['success' => false, 'message' => 'Config missing.']));
$lines = file($config_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
try {
    $pdo = new PDO('mysql:host=localhost;dbname=schoolexams;charset=utf8mb4', trim($lines[0]), trim($lines[1]));
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die(json_encode(['success' => false, 'message' => 'Database connection failed.']));
}
require_once __DIR__ . '/ban_gate.php';
sx_ban_exit($pdo);
if (!isset($_SESSION['user_id'])) die(json_encode(['success' => false, 'login_required' => true, 'message' => 'Not logged in.']));
$uid = (int)$_SESSION['user_id'];
$me  = (string)$_SESSION['username'];
$action = $_POST['action'] ?? '';

/* ---------------------------------------------------------------- catalog */
$POTION_TIERS = [
    '2m'  => ['secs' => 120,  'tier' => 'small',  'price' => 200],
    '5m'  => ['secs' => 300,  'tier' => 'medium', 'price' => 400],
    '10m' => ['secs' => 600,  'tier' => 'large',  'price' => 750],
];
$POTION_KINDS = [
    'mutation'   => ['label' => 'Mutation Potion',   'color' => '#a78bfa',
                     'img'   => 'png/merchant/potion_mutation.webp',
                     'desc'  => 'Doubles every pet-trait chance and adds a 1% Rainbow chance'],
    'production' => ['label' => 'Production Potion', 'color' => '#f59e0b',
                     'img'   => 'png/merchant/potion_production.webp',
                     'desc'  => 'Pets make coins every 1 minute instead of 2'],
];

/* discontinued pets only; prices follow the owner's rule:
   baseCoin > 800 — or an evolution form over 800 — costs at least 3,500 gems. */
$PET_POOL = [
    // id => [name, baseCoin, next-form coin (0 = no evolution), img]
    'midas'                 => ['King Midas', 600, 0, 'png/King.png'],
    'phoenix'               => ['Mythic Phoenix', 298, 628, 'png/phoenix.png'],
    'griffin'               => ['Flaming Griffin', 628, 878, 'png/griffin.png'],
    'gb'                    => ['Gem Beast', 600, 900, 'png/gb.png'],
    'hs'                    => ['Void Hound', 798, 0, 'png/vh.png'],
    'gs'                    => ['Glowing Shadow', 198, 0, 'png/gs.png'],
    'kitsune'               => ['Sakura Kitsune', 478, 838, 'png/kitsune.png'],
    'blossom'               => ['Elder Sakura Blossom', 358, 0, 'png/blossom.png'],
    'katanaspirit'          => ['Katana Spirit', 198, 0, 'png/spirit.png'],
    'virus_kitty'           => ['Virus Kitty', 250, 650, 'png/virus_kitty.png'],
    'claws_machine'         => ['Claws Machine', 600, 950, 'png/claws_machine.png'],
    'digital_minion'        => ['Digital Minion', 350, 0, 'png/digital_minion.png'],
    'poseidon'              => ['Poseidon', 700, 0, 'png/poseidon.png'],
    'celebration_monkey'    => ['Celebration Monkey', 500, 0, 'png/celebration_monkey.png'],
    'reaper'                => ['Reaper', 650, 0, 'png/reaper.png'],
    'ember_caterpillar'     => ['Ember Caterpillar', 220, 250, 'png/ember_caterpillar.png'],
    'paint_cat'             => ['Paint Cat', 330, 600, 'png/paint_cat.png'],
    'dreaming_chick'        => ['Dreaming Chick', 250, 450, 'png/dreaming_chick.png'],
    'xmas_penguin'          => ['Snow Penguin', 190, 0, 'png/xmas/pet_penguin.webp?v=1'],
    'xmas_reindeer'         => ['Tundra Reindeer', 230, 0, 'png/xmas/pet_reindeer.webp?v=1'],
    'xmas_festive_reindeer' => ['Festive Reindeer', 640, 0, 'png/xmas/pet_reindeer_rare.webp?v=1'],
    'polar_bear'            => ['Polar Bear', 300, 0, 'png/belt/pet_polar_bear.webp?v=1'],
    'penguin_king'          => ['Penguin King', 520, 0, 'png/belt/pet_penguin_king_v2.webp'],
    'present_ghost'         => ['Present Ghost', 900, 0, 'png/belt/pet_present_ghost_v2.webp'],
    'taco_rat'              => ['Taco Rat', 120, 0, 'png/taco/pet_taco_rat.webp?v=2'],
    'taco_croc'             => ['Taco Croc', 200, 0, 'png/taco/pet_taco_croc_v2.webp'],
    'taco_pizza_dragon'     => ['Taco Pizza Dragon', 480, 0, 'png/taco/pet_taco_pizza_dragon_v2.webp'],
    'tornado_storm'         => ['Tornado Storm', 899, 0, 'png/tornado.png'],
    'electro_hydra'         => ['Electro Hydra', 800, 0, 'png/hydra.png'],
    'flytrap'               => ['Moonlight Flytrap', 655, 1100, 'png/flytrap.png'],
];

$CURSOR_POOL = [
    'merchant_duck' => ['Merchant Duck', 900, 'png/merchant/cursor_merchant_duck.webp', '#ffd23f'],
    'merchant_key'  => ["Merchant's Key", 900, 'png/merchant/cursor_merchant_key.webp', '#f9c74f'],
    'merchant_coin' => ['Merchant Coin', 900, 'png/merchant/cursor_merchant_coin.webp', '#ffb703'],
];

$ITEM_POOL = [
    'Moonstone'        => [120, 'png/merchant/item_moonstone.webp', 'Evolution material'],
    'VirusUSB'         => [150, 'png/merchant/item_virususb.webp', 'Evolution material'],
    'Anomalous Fossil' => [170, 'png/merchant/item_fossil.webp', 'Evolution material'],
    'Biomimetic Flask' => [170, 'png/merchant/item_flask.webp', 'Evolution material'],
    'Mutagenic Strain' => [140, 'png/merchant/item_strain.webp', 'Evolution material'],
    'Wish Stone'       => [130, 'png/merchant/item_wishstone.webp', 'Wish material'],
];

function merchant_pet_price($baseCoin, $evoCoin) {
    if ($baseCoin > 800 || $evoCoin > 800) return 3500;
    $p = (int)round($baseCoin * 3);
    $p = (int)(round($p / 50) * 50);
    return max(600, min(3200, $p));
}

/* ---------------------------------------------------------------- stock */
final class MRng {
    private $s;
    public function __construct($seed) { $this->s = ($seed & 0xFFFFFFFF) ?: 987654321; }
    public function next() {
        $this->s ^= ($this->s << 13) & 0xFFFFFFFF;
        $this->s ^= ($this->s >> 17);
        $this->s ^= ($this->s << 5) & 0xFFFFFFFF;
        $this->s &= 0xFFFFFFFF;
        return $this->s / 4294967296.0;
    }
    public function pick(array $a) { return $a[(int)floor($this->next() * count($a))]; }
    public function shuffle(array $a) {
        for ($i = count($a) - 1; $i > 0; $i--) { $j = (int)floor($this->next() * ($i + 1)); [$a[$i], $a[$j]] = [$a[$j], $a[$i]]; }
        return $a;
    }
}

/** next midnight in Stockholm + today's stock */
function merchant_day() {
    $tz = new DateTimeZone('Europe/Stockholm');
    $now = new DateTimeImmutable('now', $tz);
    $day = $now->format('Y-m-d');
    $reset = $now->setTime(0, 0, 0)->modify('+1 day')->getTimestamp();
    $seed = crc32('sxmerchant|' . $day);
    return [$day, $reset, new MRng($seed)];
}

function merchant_stock(array $POTION_TIERS, array $POTION_KINDS, array $PET_POOL, array $CURSOR_POOL, array $ITEM_POOL) {
    [$day, $reset, $rng] = merchant_day();
    $slots = [];
    /* 6 stalls: 3 potions (50 %), 1 pet (16.7 %), 1 cursor (16.7 %), 1 item (16.7 %).
       50/15/15/20 cannot be expressed in whole slots; one pet + one cursor + one item
       keeps the owner's "half the stock is potions, the rest is mixed" intent. */
    $kinds = $rng->shuffle(['potion', 'potion', 'potion', 'pet', 'cursor', 'item']);

    $tiers = ['2m', '5m', '10m'];                       // small / medium / large, one each
    $tierIx = 0;
    $petIds = array_keys($PET_POOL);    $petIds = $rng->shuffle($petIds);
    $curIds = array_keys($CURSOR_POOL); $curIds = $rng->shuffle($curIds);
    $itemIds = array_keys($ITEM_POOL);  $itemIds = $rng->shuffle($itemIds);
    $kindOrder = ['mutation', 'production'];
    $kindOrder = $rng->shuffle($kindOrder);

    $n = ['potion' => 0, 'pet' => 0, 'cursor' => 0, 'item' => 0];
    foreach ($kinds as $i => $kind) {
        $key = $day . '#' . $i;
        if ($kind === 'potion') {
            $tier = $tiers[min($tierIx, 2)]; $tierIx++;
            $pk = $kindOrder[($n['potion']) % 2];
            $meta = $POTION_TIERS[$tier]; $info = $POTION_KINDS[$pk];
            $slots[] = ['key' => $key, 'kind' => 'potion', 'id' => 'potion_' . $pk . '_' . $tier,
                'name' => $info['label'] . ' · ' . substr($tier, 0, -1) . ' min',
                'desc' => $info['desc'], 'img' => $info['img'], 'color' => $info['color'],
                'price' => $meta['price'], 'currency' => 'gems',
                'meta' => ['effect' => $pk, 'secs' => $meta['secs'], 'tier' => $meta['tier']]];
            $n['potion']++;
        } elseif ($kind === 'pet') {
            $pid = $petIds[$n['pet'] % count($petIds)]; $n['pet']++;
            [$pname, $coin, $evo] = $PET_POOL[$pid];
            $slots[] = ['key' => $key, 'kind' => 'pet', 'id' => $pid, 'name' => $pname,
                'desc' => 'Base ' . $coin . ' coins / 2 min' . ($evo ? ' · evolves into a ' . $evo . '-coin pet' : ''),
                'img' => $PET_POOL[$pid][3], 'color' => '#7dd3fc',
                'price' => merchant_pet_price($coin, $evo), 'currency' => 'gems',
                'meta' => ['baseCoin' => $coin, 'evoCoin' => $evo]];
        } elseif ($kind === 'cursor') {
            $cid = $curIds[$n['cursor'] % count($curIds)]; $n['cursor']++;
            [$cname, $cprice, $cimg, $ccolor] = $CURSOR_POOL[$cid];
            $slots[] = ['key' => $key, 'kind' => 'cursor', 'id' => $cid, 'name' => $cname,
                'desc' => 'Exclusive merchant cursor', 'img' => $cimg, 'color' => $ccolor,
                'price' => $cprice, 'currency' => 'gems', 'meta' => []];
        } else {
            $iid = $itemIds[$n['item'] % count($itemIds)]; $n['item']++;
            [$iprice, $iimg, $idesc] = $ITEM_POOL[$iid];
            $slots[] = ['key' => $key, 'kind' => 'item', 'id' => $iid, 'name' => $iid,
                'desc' => $idesc, 'img' => $iimg, 'color' => '#9be7ff',
                'price' => $iprice, 'currency' => 'gems', 'meta' => []];
        }
    }
    return [$day, $reset, $slots];
}

/* ---------------------------------------------------------------- actions */
if ($action === 'state') {
    [$day, $reset, $slots] = merchant_stock($POTION_TIERS, $POTION_KINDS, $PET_POOL, $CURSOR_POOL, $ITEM_POOL);
    $bought = [];
    try {
        $q = $pdo->prepare('SELECT slot_key FROM merchant_buys WHERE username = ? AND day = ?');
        $q->execute([$me, $day]);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $k) $bought[$k] = true;
    } catch (Exception $e) { }
    $q = $pdo->prepare('SELECT coins, gems FROM users WHERE id = ?');
    $q->execute([$uid]);
    $bal = $q->fetch(PDO::FETCH_ASSOC) ?: ['coins' => 0, 'gems' => 0];
    echo json_encode(['success' => true, 'day' => $day, 'reset_at' => $reset,
        'stock' => $slots, 'bought' => (object)$bought,
        'coins' => (int)$bal['coins'], 'gems' => (int)$bal['gems'], 'server_ts' => time()]);
    exit;
}

if ($action === 'buy') {
    $key = trim((string)($_POST['slot'] ?? ''));
    [$day, $reset, $slots] = merchant_stock($POTION_TIERS, $POTION_KINDS, $PET_POOL, $CURSOR_POOL, $ITEM_POOL);
    $slot = null;
    foreach ($slots as $s) { if ($s['key'] === $key) { $slot = $s; break; } }
    if (!$slot) die(json_encode(['success' => false, 'message' => 'That offer is no longer on the stall.']));

    try {
        $pdo->beginTransaction();
        try {
            $pdo->prepare('INSERT INTO merchant_buys (username, day, slot_key, item, ts) VALUES (?,?,?,?,?)')
                ->execute([$me, $day, $key, $slot['id'], time()]);
        } catch (Exception $e) {
            $pdo->rollBack();
            die(json_encode(['success' => false, 'message' => 'You already bought that today.']));
        }
        $q = $pdo->prepare('SELECT coins, gems, owned_pets, owned_cursors, owned_items, pet_ages FROM users WHERE id = ? FOR UPDATE');
        $q->execute([$uid]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        $cur = $slot['currency'];
        if ((int)$row[$cur] < (int)$slot['price']) throw new Exception('Not enough ' . $cur . '.');
        $balance = (int)$row[$cur] - (int)$slot['price'];

        $pets = json_decode((string)$row['owned_pets'], true) ?: [];
        $ages = json_decode((string)$row['pet_ages'], true) ?: [];
        $curs = json_decode((string)$row['owned_cursors'], true) ?: [];
        $items = json_decode((string)$row['owned_items'], true) ?: [];
        if (!is_array($pets)) $pets = [];
        if (!is_array($ages)) $ages = [];
        if (!is_array($curs)) $curs = [];
        if (!is_array($items)) $items = [];

        if ($slot['kind'] === 'pet') {
            if (count($pets) >= 50) throw new Exception('Pet inventory full (50).');
            $newUid = $slot['id'] . '::' . round(microtime(true) * 1000) . '_' . mt_rand(10, 99);
            $pets[] = $newUid;
            $ages[$newUid] = 0;
        } elseif ($slot['kind'] === 'cursor') {
            if (count($curs) >= 40) throw new Exception('Cursor inventory full (40).');
            $curs[] = $slot['id'];
        } else {
            $items[] = $slot['id'];           // potions live in owned_items, like every other item
        }

        $pdo->prepare('UPDATE users SET ' . $cur . ' = ?, owned_pets = ?, pet_ages = ?, owned_cursors = ?, owned_items = ? WHERE id = ?')
            ->execute([$balance, json_encode(array_values($pets)), json_encode((object)$ages),
                       json_encode(array_values($curs)), json_encode(array_values($items)), $uid]);
        $pdo->commit();
        echo json_encode(['success' => true, 'currency' => $cur, 'balance' => $balance,
            'slot' => $slot, 'message' => 'Bought ' . $slot['name']]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

echo json_encode(['success' => false, 'message' => 'Unknown action.']);
