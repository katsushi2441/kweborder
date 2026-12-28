<?php
/**
 * Kurage Web Order — 共通部品（DB・ログイン・メール・画面の枠）。
 *
 * PHP 8 と SQLite だけで動く BtoB の WEB 受注。レンタルサーバーに置けば動く（常駐プロセスなし）。
 * 設定は同じフォルダの kwo_config.php（無ければ既定値）。
 */
declare(strict_types=1);
date_default_timezone_set('Asia/Tokyo');   // 注文日時は日本時間で記録する

$KWO = [
    'site'        => 'Kurage Web Order',
    'seller'      => '株式会社クラゲ食材（デモ）',      // 受注する側（商社）の名前
    'db'          => __DIR__ . '/kwo_data/kweborder.sqlite',
    'admin_user'  => 'admin',
    'admin_hash'  => '',                               // password_hash() の値。空なら admin_pass を使う
    'admin_pass'  => '',                               // 管理者パスワード（admin_hash を使うなら空）。両方空なら管理画面に入れない
    'mail_from'   => 'no-reply@example.com',
    'admin_mail'  => '',                               // 新しい注文・会社登録を知らせる先（空なら送らない）
    'demo'        => false,                            // true: メールを送らず画面に出す・データを1日で初期化（当社の公開デモ用。本番は必ず false）
    'public_url'  => '',
    'track_js'    => '',
    'buy_url'     => '',                               // 当社の公開デモだけ：導入版（商品ページ）へのリンク
    'api_token'   => '',                               // AI（MCP）からの窓口 kwo_api.php の合言葉。空なら窓口は閉じている
    'api_readonly'=> false,                            // true: AI は読むだけ（状態を進める・出荷の情報を入れるはできない）
    // 得意先の AI の窓口 kwo_buyer.php（1.1.0・2026-12-29）。取引先ごとに、管理画面で開けるまで閉じている
    'buyer_calls_per_day'   => 500,                    // 鍵1つの1日の呼び出しの上限
    'buyer_submits_per_day' => 20,                     // 鍵1つの1日の申し込みの上限
    'buyer_terms' => '',                               // 得意先が使い始めるときに確かめる決まり。空なら既定の文
    'demo_set'    => 'food',                           // デモの見本: food（食材）・parts（機械部品と AI の窓口）
];
if (is_file(__DIR__ . '/kwo_config.php')) { $KWO = array_merge($KWO, (array)require __DIR__ . '/kwo_config.php'); }
require_once __DIR__ . '/kwo_buyer_lib.php';

const KWO_STATUS = [
    'requested' => '注文受付',
    'accepted'  => '受注済',
    'preparing' => '出荷手配中',
    'shipped'   => '出荷済',
    'done'      => '完了',
    'cancelled' => 'キャンセル',
    'declined'  => 'お断り',
];
/** ステータスごとに、次に進められる先 */
const KWO_NEXT = [
    'requested' => ['accepted', 'declined', 'cancelled'],
    // キャンセル：得意先は「受注済」になる前（注文受付）だけ（index.php で制限）。商社は「出荷済」にする前までできる
    'accepted'  => ['preparing', 'cancelled'],
    'preparing' => ['shipped', 'cancelled'],
    'shipped'   => ['done'],
    'done'      => [],
    'cancelled' => [],
    'declined'  => [],
];

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function cfg(string $k) { global $KWO; return $KWO[$k] ?? null; }
function now(): string { return date('Y-m-d H:i:s'); }
function yen($n): string { return $n === null || $n === '' ? '—' : number_format((float)$n) . '円'; }

function db(): PDO
{
    static $pdo = null;
    if ($pdo) { return $pdo; }
    $f = cfg('db');
    if (!is_dir(dirname($f))) { mkdir(dirname($f), 0775, true); }
    $new = !is_file($f);
    $pdo = new PDO('sqlite:' . $f, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_STATEMENT_CLASS => [KwoStatement::class]]);
    $pdo->exec('PRAGMA busy_timeout=5000; PRAGMA foreign_keys=ON; PRAGMA journal_mode=WAL;');
    $pdo->sqliteCreateFunction('code_key', 'code_key', 1);
    if ($new) { schema($pdo); if (cfg('demo')) { cfg('demo_set') === 'parts' ? seed_parts($pdo) : seed_demo($pdo); } }   // 見本のデータ（demo@example.com など）はデモのときだけ
    else {
        // 列の追加（2026-10-04 運送会社・出荷予定日）。既存のDBにも足す
        $cols = array_column($pdo->query('PRAGMA table_info(orders)')->fetchAll(), 'name');
        foreach (['carrier' => 'TEXT', 'ship_date' => 'TEXT'] as $c => $t) { if (!in_array($c, $cols, true)) { $pdo->exec("ALTER TABLE orders ADD COLUMN $c $t"); } }
        ai_schema($pdo);   // AI の操作記録（2026-12-03）。既存のDBにも足す
        buyer_schema($pdo);   // 得意先の AI の窓口（1.1.0）。既存のDBにも足す
        if (cfg('demo') && cfg('demo_set') !== 'parts' && !$pdo->query('SELECT COUNT(*) FROM ai_log')->fetchColumn()) { seed_ai_demo($pdo); }
        if (cfg('demo') && demo_reset_if_old($pdo)) { $pdo = null; return db(); }
    }
    return $pdo;
}

function schema(PDO $p): void
{
    $p->exec(<<<SQL
CREATE TABLE IF NOT EXISTS meta(k TEXT PRIMARY KEY, v TEXT);
CREATE TABLE IF NOT EXISTS companies(
  id INTEGER PRIMARY KEY, code TEXT UNIQUE, name TEXT NOT NULL, tel TEXT, status TEXT NOT NULL DEFAULT 'pending',
  invite_code TEXT UNIQUE, created TEXT, approved TEXT, memo TEXT);
CREATE TABLE IF NOT EXISTS users(
  id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL REFERENCES companies(id), email TEXT UNIQUE NOT NULL,
  pass_hash TEXT NOT NULL, name TEXT NOT NULL, verified INTEGER NOT NULL DEFAULT 0, verify_token TEXT,
  reset_token TEXT, reset_exp TEXT, active INTEGER NOT NULL DEFAULT 1, created TEXT, last_login TEXT);
CREATE TABLE IF NOT EXISTS products(
  code TEXT PRIMARY KEY, name TEXT NOT NULL, unit TEXT, price INTEGER, active INTEGER NOT NULL DEFAULT 1);
CREATE TABLE IF NOT EXISTS prices(
  company_id INTEGER NOT NULL REFERENCES companies(id), code TEXT NOT NULL, price INTEGER NOT NULL, PRIMARY KEY(company_id, code));
CREATE TABLE IF NOT EXISTS shipto(
  id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL REFERENCES companies(id), label TEXT, name TEXT NOT NULL,
  zip TEXT, addr TEXT NOT NULL, tel TEXT, is_default INTEGER NOT NULL DEFAULT 0);
CREATE TABLE IF NOT EXISTS orders(
  id INTEGER PRIMARY KEY, no TEXT UNIQUE, company_id INTEGER NOT NULL, user_id INTEGER NOT NULL,
  ship_name TEXT, ship_zip TEXT, ship_addr TEXT, ship_tel TEXT, want_date TEXT, customer_po TEXT, note TEXT,
  status TEXT NOT NULL, total INTEGER, created TEXT, updated TEXT, tracking TEXT, admin_note TEXT, source TEXT DEFAULT 'web',
  carrier TEXT, ship_date TEXT);
CREATE TABLE IF NOT EXISTS order_lines(
  order_id INTEGER NOT NULL REFERENCES orders(id), line INTEGER NOT NULL, code TEXT, name TEXT, qty REAL, unit TEXT,
  price INTEGER, price_src TEXT, amount INTEGER, PRIMARY KEY(order_id, line));
CREATE TABLE IF NOT EXISTS status_log(order_id INTEGER, status TEXT, at TEXT, by_who TEXT, memo TEXT);
CREATE TABLE IF NOT EXISTS login_fail(k TEXT, at TEXT);
SQL);
    ai_schema($p);
    buyer_schema($p);
}

function rand_code(int $n = 8): string
{
    $c = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $s = '';
    for ($i = 0; $i < $n; $i++) { $s .= $c[random_int(0, strlen($c) - 1)]; }
    return $s;
}

/** デモ用の商品・取引先・注文。会社名と品目は架空。 */
function seed_demo(PDO $p): void
{
    $p->exec("INSERT OR REPLACE INTO meta VALUES('seeded','" . now() . "')");
    $items = [
        ['A-101', '有機しょうゆ 1L', '本', 680], ['A-102', '有機しょうゆ 500ml', '本', 380], ['A-205', '米みそ 750g', '個', 540],
        ['A-206', '麦みそ 750g', '個', 560], ['B-310', '本みりん 500ml', '本', 420], ['B-311', '料理酒 1L', '本', 390],
        ['C-012', '昆布だし 10袋入', '箱', 380], ['C-013', 'かつおだし 10袋入', '箱', 400], ['D-440', 'かつお節 500g', '袋', 1850],
        ['D-441', '削り節 100g', '袋', 520], ['E-501', '米酢 900ml', '本', 330], ['E-502', '黒酢 500ml', '本', 780],
        ['F-610', '上白糖 1kg', '袋', 260], ['F-611', 'てんさい糖 650g', '袋', 410], ['G-720', '天日塩 1kg', '袋', 480],
        ['H-830', 'ごま油 600g', '缶', 890], ['H-831', '菜種油 1000g', '本', 620], ['J-901', '乾しいたけ 100g', '袋', 1280],
    ];
    $st = $p->prepare('INSERT INTO products(code,name,unit,price) VALUES(?,?,?,?)');
    foreach ($items as $i) { $st->execute($i); }
    $p->prepare("INSERT INTO companies(code,name,tel,status,invite_code,created,approved) VALUES(?,?,?,?,?,?,?)")
      ->execute(['C0001', '株式会社みなと食品', '052-000-1234', 'active', 'MINATO24', now(), now()]);
    $cid = (int)$p->lastInsertId();
    $p->prepare('INSERT INTO users(company_id,email,pass_hash,name,verified,created) VALUES(?,?,?,?,1,?)')
      ->execute([$cid, 'demo@example.com', password_hash('demo2026', PASSWORD_DEFAULT), '佐藤 花子', now()]);
    $uid = (int)$p->lastInsertId();
    foreach ([['A-101', 640], ['A-205', 500], ['C-012', 350], ['D-440', 1780]] as $pr) {
        $p->prepare('INSERT INTO prices VALUES(?,?,?)')->execute([$cid, $pr[0], $pr[1]]);
    }
    $p->prepare('INSERT INTO shipto(company_id,label,name,zip,addr,tel,is_default) VALUES(?,?,?,?,?,?,1)')
      ->execute([$cid, '本社倉庫', '株式会社みなと食品 本社倉庫', '455-0000', '愛知県名古屋市港区港町1-2-3', '052-000-1234']);
    $p->prepare('INSERT INTO shipto(company_id,label,name,zip,addr,tel,is_default) VALUES(?,?,?,?,?,?,0)')
      ->execute([$cid, '第二倉庫', '株式会社みなと食品 第二倉庫', '455-0001', '愛知県名古屋市港区港町4-5-6', '052-000-1236']);
    // 見本の注文を2件
    create_order($cid, $uid, 1, [['A-101', 24], ['C-012', 30]], '2026-10-10', 'PO-1017', '午前中の納品を希望します。');
    $o2 = create_order($cid, $uid, 2, [['D-440', 3], ['H-830', 6]], '', '', '');
    set_status($o2, 'accepted', '商社（デモ）', '');
    // FAX だけで注文してくる取引先（WEBの利用者なし）と、商社の代理入力の見本
    $p->prepare("INSERT INTO companies(code,name,tel,status,invite_code,created,approved) VALUES(?,?,?,?,?,?,?)")
      ->execute(['C0002', 'さくら食堂', '052-000-5678', 'active', 'SAKURA77', now(), now()]);
    $c2 = (int)$p->lastInsertId();
    $o3 = create_order($c2, 0, 0, [['A-101', 6], ['C-012', 5], ['D-440', 3]], '2026-10-05', '1018', '裏口に置いてください', 'fax',
        "さくら食堂\n〒460-0008 名古屋市中区栄9-8-7\n電話 052-000-5678", 'admin');
    set_status($o3, 'accepted', 'admin', '代理入力と同時に受注');
    seed_ai_demo($p);
}

/** デモの AI（見本）の操作記録。AI が受注を探し、注文受付を確かめて、出荷の予定を入れた流れ（AIの操作記録の画面用） */
function seed_ai_demo(PDO $p): void
{
    $o1 = $p->query("SELECT id, no FROM orders WHERE status='requested' ORDER BY id LIMIT 1")->fetch();
    $o2 = $p->query("SELECT id, no FROM orders WHERE status='accepted' ORDER BY id LIMIT 1")->fetch();
    if (!$o1 || !$o2) { return; }
    $ship = ['ship_date' => date('Y-m-d', time() + 86400), 'carrier' => 'ヤマト運輸'];
    foreach ([
        ['orders', ['status' => 'requested'], '注文受付 1件'],
        ['order', ['no' => $o1['no']], $o1['no'] . '（株式会社みなと食品）'],
        ['orders', ['status' => 'accepted'], '受注済 2件'],
        ['set_ship', ['no' => $o2['no']] + $ship, $o2['no'] . ' の出荷の情報を保存'],
    ] as $x) { ai_log('Claude（見本）', $x[0], $x[1], true, $x[2]); }
    save_ship((int)$o2['id'], $ship);
}

/** 1日たった見本を消す。画面は開き直し、AI の窓口（KWO_API）は true を返して作り直す */
function demo_reset_if_old(PDO $p): bool
{
    $s = $p->query("SELECT v FROM meta WHERE k='seeded'")->fetchColumn();
    if ($s && strtotime((string)$s) < time() - 86400) {
        $f = cfg('db');
        $p = null; clearstatcache();
        foreach ([$f, $f . '-wal', $f . '-shm'] as $x) { if (is_file($x)) { @unlink($x); } }
        if (defined('KWO_API')) { return true; }
        header('Location: ' . ($_SERVER['REQUEST_URI'] ?? './'));
        exit;
    }
    return false;
}

/* ---------------- セッション・CSRF ---------------- */
function sess(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) { return; }
    // 置いたフォルダごとに別のセッションにする（同じホストに複数置いても、片方のログインでもう片方に入れない）
    session_name('kwo_' . substr(hash('sha256', __DIR__), 0, 12));
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS']) || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https']);
    session_start();
}
function csrf(): string { sess(); if (empty($_SESSION['csrf'])) { $_SESSION['csrf'] = bin2hex(random_bytes(16)); } return $_SESSION['csrf']; }
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . h(csrf()) . '">'; }
function csrf_check(): void
{
    sess();
    if (!hash_equals($_SESSION['csrf'] ?? '', (string)($_POST['csrf'] ?? ''))) { http_response_code(400); exit('画面を開き直してから、もう一度送ってください（フォームの有効期限切れ）。'); }
}
function flash(string $msg, string $kind = 'ok'): void { sess(); $_SESSION['flash'][] = [$kind, $msg]; }
function go(string $url): void { header('Location: ' . $url); exit; }

/** 総当たりを防ぐ。同じキーで15分に10回失敗したら止める */
function too_many(string $k): bool
{
    db()->prepare("DELETE FROM login_fail WHERE at < ?")->execute([date('Y-m-d H:i:s', time() - 900)]);
    $st = db()->prepare('SELECT COUNT(*) FROM login_fail WHERE k=?'); $st->execute([$k]);
    return (int)$st->fetchColumn() >= 10;
}
function fail(string $k): void { db()->prepare('INSERT INTO login_fail VALUES(?,?)')->execute([$k, now()]); }

/* ---------------- ログインの印 ---------------- */
/** 取引先の人の印：置いたフォルダ＋パスワードのハッシュ */
function user_fp(string $pass_hash): string { return hash('sha256', __DIR__ . "\0" . $pass_hash); }
/** 商社（管理者）の印：置いたフォルダ＋管理者の ID とパスワードの設定。設定を変えると入り直し */
function admin_fp(): string { return hash('sha256', __DIR__ . "\0" . (string)cfg('admin_user') . "\0" . (string)cfg('admin_hash') . "\0" . (string)cfg('admin_pass')); }

/* ---------------- 取引先ユーザー ---------------- */
function me(): ?array
{
    sess();
    if (empty($_SESSION['uid'])) { return null; }
    // ログインの印は、その人のパスワード（ハッシュ）から作る。パスワードを変えると、ほかの端末のログインも切れる
    $st = db()->prepare('SELECT pass_hash FROM users WHERE id=?'); $st->execute([$_SESSION['uid']]);
    $ph = $st->fetchColumn();
    if ($ph === false || !hash_equals(user_fp((string)$ph), (string)($_SESSION['ufp'] ?? ''))) { unset($_SESSION['uid'], $_SESSION['ufp']); return null; }
    $st = db()->prepare('SELECT u.*, c.name AS company, c.code AS company_code, c.status AS company_status, c.invite_code
                         FROM users u JOIN companies c ON c.id=u.company_id WHERE u.id=? AND u.active=1');
    $st->execute([$_SESSION['uid']]);
    return $st->fetch() ?: null;
}

/* ---------------- メール ---------------- */
/** デモでは送らず、画面に「本番ならこのメールが届く」として出す */
function send_mail(string $to, string $subject, string $body): void
{
    if (cfg('demo')) {
        if (defined('KWO_API')) { return; }   // AI の窓口には画面が無い
        flash("（デモのためメールは送っていません。本番では {$to} に次のメールが届きます）\n件名：{$subject}\n\n{$body}", 'mail');
        return;
    }
    mb_language('Japanese'); mb_internal_encoding('UTF-8');
    @mb_send_mail($to, $subject, $body . "\n\n-- \n" . cfg('seller') . "\n", 'From: ' . cfg('mail_from'));
}
function base_url(): string
{
    if (cfg('public_url')) { return rtrim((string)cfg('public_url'), '/') . '/'; }
    $proto = (!empty($_SERVER['HTTPS']) || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') ? 'https' : 'http';
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return $proto . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir . '/';
}

/* ---------------- 価格・注文 ---------------- */
/** 単価を決める：得意先別の価格 → 標準単価 → （どちらも無ければ）null＝得意先が入力 */
function price_for(int $company_id, string $code): array
{
    // 無効にした品番（扱いをやめた品）は、得意先別の価格・標準単価があっても使わず、得意先入力（単価要確認）にする
    $st = db()->prepare('SELECT active FROM products WHERE code=?'); $st->execute([$code]);
    $act = $st->fetchColumn();
    if ($act !== false && (int)$act === 0) { return [null, 'customer']; }
    $st = db()->prepare('SELECT price FROM prices WHERE company_id=? AND code=?'); $st->execute([$company_id, $code]);
    $v = $st->fetchColumn();
    if ($v !== false) { return [(int)$v, 'master']; }
    $st = db()->prepare('SELECT price FROM products WHERE code=?'); $st->execute([$code]);
    $v = $st->fetchColumn();
    if ($v !== false && $v !== null) { return [(int)$v, 'standard']; }
    return [null, 'customer'];
}
const SOURCE_LABEL = ['web' => 'WEB', 'ai' => '得意先のAI', 'fax' => 'FAX', 'tel' => '電話', 'mail' => 'メール', 'other' => 'その他'];
const PRICE_SRC = ['master' => '得意先別', 'standard' => '標準', 'customer' => '得意先入力'];

/**
 * 注文を作る。$lines = [[品番, 数量, (得意先が入れた単価)], ...]
 * 品番が商品マスタに無い行も受ける（品名は品番のまま・単価は得意先入力）。商社が確認して受注済にする。
 */
function create_order(int $cid, int $uid, int $shipto_id, array $lines, string $want, string $po, string $note, string $source = 'web', string $free_ship = '', string $by = '', string $entered = '', string $memo = ''): int
{
    $p = db();
    if ($shipto_id > 0) {
        $st = $p->prepare('SELECT * FROM shipto WHERE id=? AND company_id=?'); $st->execute([$shipto_id, $cid]);
        $sh = $st->fetch();
        if (!$sh) { throw new RuntimeException('出荷先を選んでください'); }
    } else {
        // 出荷先をその場で自由に書く（登録しない）。1行目を宛名、残りを住所として持つ
        $free = trim(str_replace("\r", '', $free_ship));
        if ($free === '') { throw new RuntimeException('出荷先を選ぶか、出荷先を入力してください'); }
        $ls = array_values(array_filter(array_map('trim', explode("\n", $free)), 'strlen'));
        $zip = '';
        foreach ($ls as $i => $l) { if (preg_match('/^〒?\s*(\d{3}-?\d{4})\s*(.*)$/u', $l, $m)) { $zip = $m[1]; $ls[$i] = $m[2]; } }
        $tel = '';
        foreach ($ls as $i => $l) { if (preg_match('/^(TEL|電話|Tel|tel)[:：\s]*([\d\-()]+)$/u', $l, $m)) { $tel = $m[2]; unset($ls[$i]); } }
        $ls = array_values(array_filter($ls, 'strlen'));
        $sh = ['name' => $ls[0] ?? $free, 'zip' => $zip, 'addr' => implode(' ', array_slice($ls, 1)) ?: ($ls[0] ?? ''), 'tel' => $tel];
    }
    $p->beginTransaction();
    $no = date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));
    $p->prepare('INSERT INTO orders(no,company_id,user_id,ship_name,ship_zip,ship_addr,ship_tel,want_date,customer_po,note,status,created,updated,source)
                 VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
      ->execute([$no, $cid, $uid, $sh['name'], $sh['zip'], $sh['addr'], $sh['tel'], $want, $po, $note, 'requested', now(), now(), $source]);
    $oid = (int)$p->lastInsertId();
    $total = 0; $n = 0;
    $pst = $p->prepare('SELECT name, unit FROM products WHERE code=? AND active=1');
    foreach ($lines as $l) {
        $code = trim((string)$l[0]); $qty = (float)$l[1];
        if ($code === '' || $qty <= 0) { continue; }
        $pst->execute([$code]); $pr = $pst->fetch() ?: ['name' => '（商品マスタに無い品番）', 'unit' => ''];
        [$price, $src] = price_for($cid, $code);
        if ($price === null && isset($l[2]) && $l[2] !== '' && is_numeric($l[2])) { $price = (int)$l[2]; }
        $amount = $price === null ? null : (int)round($price * $qty);
        $total += (int)$amount;
        $p->prepare('INSERT INTO order_lines VALUES(?,?,?,?,?,?,?,?,?)')
          ->execute([$oid, ++$n, $code, $pr['name'], $qty, $pr['unit'], $price, $src, $amount]);
    }
    if ($n === 0) { $p->rollBack(); throw new RuntimeException('品番と数量を1行以上入れてください'); }
    $p->prepare('UPDATE orders SET total=? WHERE id=?')->execute([$total, $oid]);
    $p->prepare('INSERT INTO status_log VALUES(?,?,?,?,?)')->execute([$oid, 'requested', now(), $by !== '' ? $by : 'customer:' . $uid, $memo !== '' ? $memo : ($source !== 'web' ? ($by === 'ai' ? 'AI が登録（' : '商社が代理入力（') . (SOURCE_LABEL[$source] ?? $source) . '）' . ($entered !== '' ? '・入力 ' . mb_substr($entered, 0, 40) : '') : '')]);
    $p->commit();
    return $oid;
}

function set_status(int $oid, string $to, string $by, string $memo, string $tracking = '', array $ship = []): void
{
    $p = db();
    $st = $p->prepare('SELECT status FROM orders WHERE id=?'); $st->execute([$oid]);
    $from = (string)$st->fetchColumn();
    if (!in_array($to, KWO_NEXT[$from] ?? [], true)) { throw new RuntimeException('その状態には進められません'); }
    $p->prepare('UPDATE orders SET status=?, updated=? WHERE id=?')->execute([$to, now(), $oid]);
    save_ship($oid, ['tracking' => $tracking] + $ship);
    $p->prepare('INSERT INTO status_log VALUES(?,?,?,?,?)')->execute([$oid, $to, now(), $by, $memo]);
}

/** 出荷の情報（出荷予定日・運送会社・送り状番号）。どれも任意。空で来た項目は変えない */
function save_ship(int $oid, array $ship): void
{
    foreach (['ship_date', 'carrier', 'tracking'] as $k) {
        $v = trim((string)($ship[$k] ?? ''));
        if ($v === '') { continue; }
        if ($k === 'ship_date' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) { throw new RuntimeException('出荷予定日の形が正しくありません'); }
        db()->prepare("UPDATE orders SET $k=?, updated=? WHERE id=?")->execute([mb_substr($v, 0, 100), now(), $oid]);
    }
}

/** 取引先に見せる出荷の情報（画面・メール用の文） */
function ship_text(array $o): string
{
    $t = [];
    if (!empty($o['ship_date'])) { $t[] = '出荷予定日 ' . $o['ship_date']; }
    if (!empty($o['carrier'])) { $t[] = '運送会社 ' . $o['carrier']; }
    if (!empty($o['tracking'])) { $t[] = '送り状番号 ' . $o['tracking']; }
    return implode('／', $t);
}
const CARRIERS = ['ヤマト運輸', '佐川急便', '日本郵便', '西濃運輸', '福山通運', '自社便', '引き取り'];

function order_lines(int $oid): array
{
    $st = db()->prepare('SELECT * FROM order_lines WHERE order_id=? ORDER BY line'); $st->execute([$oid]);
    return $st->fetchAll();
}

/** CSV の列（この順・この名前で固定。基幹への取り込みはこの形に合わせてもらう） */
const CSV_HEAD = ['受注番号', '注文日時', '状態', '受注日時', '取引先コード', '取引先名', '注文者', '注文者メール', '得意先注文番号',
    '出荷先名', '出荷先郵便番号', '出荷先住所', '出荷先電話', '希望納期', '行', '品番', '品名', '数量', '単位', '単価', '単価の出どころ', '金額', '注文合計', '備考', '出荷予定日', '運送会社', '送り状番号', '入力経路'];

function csv_rows(array $where = [], array $args = []): Generator
{
    $sql = "SELECT o.*, c.code ccode, c.name cname, u.name uname, u.email uemail,
              (SELECT at FROM status_log s WHERE s.order_id=o.id AND s.status='accepted' ORDER BY at DESC LIMIT 1) accepted_at
            FROM orders o JOIN companies c ON c.id=o.company_id LEFT JOIN users u ON u.id=o.user_id"
         . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY o.created';
    $st = db()->prepare($sql); $st->execute($args);
    foreach ($st as $o) {
        foreach (order_lines((int)$o['id']) as $l) {
            yield [$o['no'], $o['created'], KWO_STATUS[$o['status']] ?? $o['status'], $o['accepted_at'] ?? '', $o['ccode'], $o['cname'], $o['uname'] ?? '（商社が代理入力）', $o['uemail'] ?? '',
                $o['customer_po'], $o['ship_name'], $o['ship_zip'], $o['ship_addr'], $o['ship_tel'], $o['want_date'], $l['line'], $l['code'], $l['name'],
                $l['qty'] + 0, $l['unit'], $l['price'], PRICE_SRC[$l['price_src']] ?? $l['price_src'], $l['amount'], $o['total'], $o['note'], $o['ship_date'], $o['carrier'], $o['tracking'], SOURCE_LABEL[$o['source']] ?? $o['source']];
        }
    }
}


/** 品番で注文する行の入力欄（取引先の注文と、商社の代理入力で共通）。$suggest は候補のJSONを返すURL */
function lines_ui(string $suggest, string $hint): string
{
    return '<div class="card tw"><table class="lines"><thead><tr><th style="width:150px">品番</th><th>品名</th><th style="width:100px">数量</th><th>単位</th><th style="width:130px">単価</th><th class="n">金額</th></tr></thead><tbody id="rows"></tbody></table>'
        . '<p class="row" style="margin-top:8px"><button type="button" class="btn ghost sm" id="addrow">行を足す</button><span class="note">品番を途中まで打つと候補が出ます。' . h($hint) . '</span></p>'
        . '<p style="text-align:right;font-weight:800">合計（税抜）<span id="total">0</span>円</p></div>'
        . '<datalist id="codes"></datalist><script>var KWO_SUGGEST=' . json_encode($suggest) . ';' . LINES_JS . '</script>';
}

/** 出荷先：登録済みから選ぶか、その場で自由に書く（登録しない） */
function shipto_ui(array $ships, string $manage = ''): string
{
    $h = '<label for="shipto">出荷先</label><select id="shipto" name="shipto">';
    foreach ($ships as $s) { $h .= '<option value="' . (int)$s['id'] . '">' . h(($s['label'] ? $s['label'] . '：' : '') . $s['name'] . '（' . $s['addr'] . '）') . '</option>'; }
    $h .= '<option value="0"' . ($ships ? '' : ' selected') . '>出荷先をここに書く（登録しない）</option></select>'
        . '<div id="freebox"' . ($ships ? ' hidden' : '') . '><label for="free_ship">出荷先（1行目に宛名、続けて郵便番号・住所・電話）</label>'
        . '<textarea id="free_ship" name="free_ship" rows="4" placeholder="株式会社〇〇 △△店&#10;〒460-0000 名古屋市中区…&#10;電話 052-000-0000"></textarea></div>'
        . ($manage ? '<p class="note"><a href="' . h($manage) . '">よく使う出荷先を登録する</a></p>' : '')
        . '<script>(function(){var s=document.getElementById("shipto"),b=document.getElementById("freebox");s.addEventListener("change",function(){b.hidden=s.value!=="0"})})();</script>';
    return $h;
}

/* ---------------- 画面の枠 ---------------- */
function page_head(string $title, array $o = []): void
{
    sess();
    $noindex = $o['noindex'] ?? true;
    $desc = $o['desc'] ?? '取引先がメールアドレスで登録して、品番で注文し、出荷先を選べるBtoBのWEB受注システム。商社側は受注・出荷のステータスを管理してCSVで基幹に取り込めます。';
    echo '<!doctype html><html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<title>' . h($title) . '</title><meta name="description" content="' . h($desc) . '">';
    if ($noindex) { echo '<meta name="robots" content="noindex">'; }
    if (!empty($o['og'])) {
        $u = h(base_url());
        echo '<link rel="canonical" href="' . $u . '"><meta property="og:type" content="website"><meta property="og:title" content="' . h($title) . '">'
           . '<meta property="og:description" content="' . h($desc) . '"><meta property="og:url" content="' . $u . '"><meta property="og:image" content="' . $u . h($o['ogp'] ?? 'kwo_ogp.png') . '">'
           . '<meta property="og:locale" content="ja_JP"><meta name="twitter:card" content="summary_large_image">';
        if (!empty($o['jsonld'])) { echo '<script type="application/ld+json">' . json_encode($o['jsonld'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . '</script>'; }
    }
    echo '<link rel="icon" href="kwo_favicon.png"><style>' . css() . '</style>' . (string)cfg('track_js') . '</head><body>';
    $me = $o['admin'] ?? false ? null : me();
    echo '<header class="top"><div class="in"><a class="brand" href="' . h($o['home'] ?? './') . '"><img src="https://exbridge.jp/images/logo-mark-128.png" width="28" height="28" alt="">'
       . '<span>' . h(cfg('site')) . '<small>' . h($o['admin'] ?? false ? '商社の管理画面' : cfg('seller')) . '</small></span></a><nav>';
    foreach ($o['nav'] ?? [] as [$href, $label]) { echo '<a href="' . h($href) . '">' . h($label) . '</a>'; }
    echo '</nav></div></header><main class="wrap">';
    if (cfg('demo')) {
        echo '<p class="demo">これはデモです。会社名・商品は架空で、登録したデータは1日で消えます。メールは送らず画面に表示します。</p>';
    }
    foreach ($_SESSION['flash'] ?? [] as [$k, $m]) { echo '<div class="flash ' . h($k) . '">' . nl2br(h($m)) . '</div>'; }
    unset($_SESSION['flash']);
}
function page_foot(): void
{
    echo '</main><footer><div class="in">' . h(cfg('site')) . '（BtoB の WEB 受注・オンプレミス）／提供 <a href="https://exbridge.jp/">株式会社エクスブリッジ</a></div></footer></body></html>';
}
function badge(string $s): string { return '<span class="st st-' . h($s) . '">' . h(KWO_STATUS[$s] ?? $s) . '</span>'; }

function css(): string
{
    return <<<CSS
:root{--ink:#14222f;--mut:#5d6b7a;--line:#dde6ec;--bg:#f4f7f9;--teal:#0a8f85;--teal-d:#07756d;--teal-l:#e6f5f3;--red:#c23a2b;--amber:#fff6dc}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.7 "Noto Sans JP","Hiragino Kaku Gothic ProN",Meiryo,sans-serif}
a{color:var(--teal-d)}header.top{background:#fff;border-bottom:1px solid var(--line)}
.in{max-width:1100px;margin:0 auto;padding:10px 16px;display:flex;align-items:center;gap:8px 16px;flex-wrap:wrap}
.brand{display:flex;align-items:center;gap:8px;text-decoration:none;color:var(--ink);font-weight:800}.brand small{display:block;font-size:11px;color:var(--mut);font-weight:600}
header nav{margin-left:auto;display:flex;gap:4px 14px;flex-wrap:wrap;font-size:14px}header nav a{text-decoration:none;font-weight:700}
.wrap{max-width:1100px;margin:0 auto;padding:18px 16px 40px}
h1{font-size:22px;margin:6px 0 12px}h2{font-size:17px;margin:20px 0 10px}
.card{background:#fff;border:1px solid var(--line);border-radius:12px;padding:16px;margin:0 0 14px}
.demo{background:var(--amber);border:1px solid #ecd9a6;border-radius:10px;padding:8px 12px;font-size:13px;margin:0 0 12px}
.flash{border-radius:10px;padding:10px 12px;margin:0 0 12px;font-size:14px}.flash.ok{background:var(--teal-l)}.flash.ng{background:#fdecea;color:var(--red)}.flash.mail{background:#eef3fb;border:1px dashed #9db5d9;font-size:13px}
label{display:block;font-weight:700;font-size:13px;margin:8px 0 3px}
input,select,textarea{font:inherit;padding:8px 10px;border:1px solid var(--line);border-radius:8px;width:100%;max-width:100%;background:#fff}
.btn{display:inline-block;background:var(--teal);color:#fff;border:0;border-radius:10px;padding:10px 18px;font:inherit;font-weight:800;cursor:pointer;text-decoration:none}
.btn.ghost{background:#fff;color:var(--teal-d);border:1px solid var(--line)}.btn.sm{padding:6px 12px;font-size:13px}.btn.red{background:var(--red)}
.btn:focus-visible,input:focus-visible,select:focus-visible{outline:3px solid #f2b705;outline-offset:1px}
.grid2{display:grid;grid-template-columns:1fr 1fr;gap:14px}@media(max-width:720px){.grid2{grid-template-columns:1fr}}
.tw{overflow-x:auto}table{border-collapse:collapse;width:100%;font-size:14px}th,td{border-bottom:1px solid var(--line);padding:7px 8px;text-align:left;vertical-align:top}
th{background:#f1f5f7;font-size:12.5px;white-space:nowrap}td.n{text-align:right;font-variant-numeric:tabular-nums}
table.lines input{padding:6px 8px}table.lines{min-width:620px}
.st{display:inline-block;border-radius:999px;padding:1px 10px;font-size:12px;font-weight:700;background:#eef3f6;white-space:nowrap}
.st-requested{background:#fff1c9}.st-accepted{background:#dff3ee}.st-preparing{background:#dfeafb}.st-shipped{background:#e7e2fb}.st-done{background:#e9eef1;color:#556}.st-cancelled,.st-declined{background:#fbe3e0;color:var(--red)}
.note{color:var(--mut);font-size:13px}.row{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
.filters{display:flex;gap:8px;flex-wrap:wrap;align-items:end}.filters>div{min-width:140px}
footer{border-top:1px solid var(--line);background:#fff;font-size:12.5px;color:var(--mut)}
.src-customer{color:#a05a00;font-weight:700}
.spec{display:inline-block;margin:2px 10px 2px 0;font-size:13px}.spec i{font-style:normal;color:var(--mut);margin-right:5px;font-size:12px}
th.n{text-align:right}table.req{min-width:560px}td.n{white-space:nowrap}
@media(max-width:720px){table.req{min-width:0}.req tr{display:block;border-bottom:1px solid var(--line);padding:6px 0}.req tr.hd{display:none}.req td,.req th{display:block;border:0;padding:2px 0;background:none;text-align:left!important}.req td.n:before{content:attr(data-l)"　";color:var(--mut);font-size:12px}.req td.n br{display:none}.req td.n{font-size:15px}}
.req details{margin-top:6px;font-size:13px}.req summary{cursor:pointer;color:var(--teal-d);font-weight:700}.sim{margin:4px 0 0;padding-left:1.2em}
.flow{display:grid;grid-template-columns:repeat(4,1fr);gap:10px;list-style:none;padding:0;counter-reset:f}.flow li{background:#fff;border:1px solid var(--line);border-radius:12px;padding:12px;font-size:13px;counter-increment:f}.flow b{display:block;font-size:15px}.flow b:before{content:counter(f)" ";color:var(--teal)}@media(max-width:720px){.flow{grid-template-columns:1fr}}
.ck{display:flex;gap:8px;align-items:flex-start;font-size:14px}.ck input{width:auto;margin-top:6px}.key{display:block;background:#f1f5f7;border-radius:8px;padding:8px 10px;margin:6px 0;font-size:12.5px;overflow-wrap:anywhere}
CSS;
}

const LINES_JS = '
(function(){
var rows=document.getElementById("rows"),dl=document.getElementById("codes"),cache={};
function esc(s){return String(s==null?"":s).replace(/[&<>"]/g,function(c){return{"&":"&amp;","<":"&lt;",">":"&gt;","\"":"&quot;"}[c]})}
function add(){var tr=document.createElement("tr");tr.innerHTML=\'<td><input name="code[]" list="codes" autocomplete="off" aria-label="品番"></td><td class="nm note">—</td><td><input name="qty[]" inputmode="decimal" aria-label="数量"></td><td class="un"></td><td><input name="price[]" inputmode="numeric" aria-label="単価"></td><td class="n am"></td>\';rows.appendChild(tr);bind(tr)}
function sum(){var t=0;rows.querySelectorAll("tr").forEach(function(tr){var q=parseFloat(tr.querySelector("[name=\'qty[]\']").value)||0,p=parseFloat(tr.querySelector("[name=\'price[]\']").value)||0,a=Math.round(q*p);tr.querySelector(".am").textContent=a?a.toLocaleString("ja-JP"):"";t+=a});document.getElementById("total").textContent=t.toLocaleString("ja-JP")}
function look(tr){var c=tr.querySelector("[name=\'code[]\']").value.trim(),pr=tr.querySelector("[name=\'price[]\']");if(!c){return}
 var hit=cache[c];if(hit){tr.querySelector(".nm").textContent=hit.name;tr.querySelector(".un").textContent=hit.unit||"";if(hit.price!==null){pr.value=hit.price;pr.readOnly=true;pr.title=hit.src==="master"?"得意先別の価格":"標準単価"}else{pr.readOnly=false;pr.placeholder="単価を入力"}sum();return}
 tr.querySelector(".nm").textContent="（商品マスタに無い品番：単価を入れてください）";pr.readOnly=false;sum()}
function bind(tr){var ci=tr.querySelector("[name=\'code[]\']");
 ci.addEventListener("input",function(){var q=ci.value.trim();if(q.length<1)return;fetch(KWO_SUGGEST+(KWO_SUGGEST.indexOf("?")<0?"?":"&")+"q="+encodeURIComponent(q)).then(function(r){return r.json()}).then(function(js){dl.innerHTML=js.map(function(x){cache[x.code]=x;return \'<option value="\'+esc(x.code)+\'">\'+esc(x.name)+(x.price!==null?" "+x.price+"円":"")+\'</option>\'}).join("");if(cache[q])look(tr)})});
 ci.addEventListener("change",function(){look(tr)});
 tr.querySelectorAll("input").forEach(function(i){i.addEventListener("input",sum)});
 tr.querySelector("[name=\'qty[]\']").addEventListener("keydown",function(e){if(e.key==="Enter"){e.preventDefault();if(tr===rows.lastElementChild)add();rows.lastElementChild.querySelector("input").focus()}})}
for(var i=0;i<5;i++)add();
document.getElementById("addrow").addEventListener("click",add);
})();
';


/* ---------------- 状態を変えたときの取引先へのメール（管理画面と AI の窓口で共通） ---------------- */
function status_mail(int $oid, string $to): void
{
    $st = db()->prepare('SELECT o.*, u.email, u.name FROM orders o LEFT JOIN users u ON u.id=o.user_id WHERE o.id=?'); $st->execute([$oid]); $o = $st->fetch();
    if (!$o) { return; }
    $si = ship_text($o);
    $msg = ['accepted' => "ご注文 {$o['no']} を受注しました。出荷の手配を進めます。", 'preparing' => "ご注文 {$o['no']} の出荷を手配しています。",
            'shipped' => "ご注文 {$o['no']} を出荷しました。", 'declined' => "ご注文 {$o['no']} は、お受けできませんでした。詳しくはご連絡します。",
            'cancelled' => "ご注文 {$o['no']} を取り消しました。"][$to] ?? '';
    if ($msg && $si !== '' && in_array($to, ['accepted', 'preparing', 'shipped'], true)) { $msg .= "\n" . str_replace('／', "\n", $si); }
    if ($msg && $o['email']) { send_mail($o['email'], '【' . cfg('site') . '】' . KWO_STATUS[$to] . '（' . $o['no'] . '）', "{$o['name']} 様\n\n{$msg}\n" . base_url() . '?p=view&id=' . $oid); }
}

/* ---------------- AI（MCP）の窓口（2026-12-03） ----------------
 * kwo_api.php が使う。AI ができるのは「受注を探す・見る」「状態を進める」「出荷の情報を入れる」と、取引先・商品を見ることだけ。
 * 注文を消す・金額や明細を変える・取引先を承認する、はできない。AI の操作は1件ずつ ai_log に残し、管理画面の「AIの操作記録」で見られる。
 */
function ai_schema(PDO $p): void
{
    $p->exec('CREATE TABLE IF NOT EXISTS ai_log(id INTEGER PRIMARY KEY, at TEXT, agent TEXT, cmd TEXT, args TEXT, ok INTEGER, summary TEXT)');
}
function ai_log(string $agent, string $cmd, array $args, bool $ok, string $summary): void
{
    db()->prepare('INSERT INTO ai_log(at,agent,cmd,args,ok,summary) VALUES(?,?,?,?,?,?)')
        ->execute([now(), mb_substr($agent, 0, 60), $cmd, json_encode($args, JSON_UNESCAPED_UNICODE), $ok ? 1 : 0, mb_substr($summary, 0, 300)]);
}
function ai_order_row(array $o): array
{
    return ['no' => $o['no'], 'status' => $o['status'], 'status_label' => KWO_STATUS[$o['status']] ?? $o['status'], 'company' => $o['cname'], 'company_code' => $o['ccode'],
        'created' => $o['created'], 'want_date' => $o['want_date'], 'customer_po' => $o['customer_po'], 'ship_name' => $o['ship_name'], 'total' => $o['total'] === null ? null : (int)$o['total'],
        'source' => SOURCE_LABEL[$o['source']] ?? $o['source'], 'ship_date' => $o['ship_date'], 'carrier' => $o['carrier'], 'tracking' => $o['tracking']];
}
function ai_find_order(string $no): array
{
    $st = db()->prepare('SELECT o.*, c.name cname, c.code ccode FROM orders o JOIN companies c ON c.id=o.company_id WHERE o.no=?'); $st->execute([$no]);
    $o = $st->fetch();
    if (!$o) { throw new RuntimeException('その受注番号の注文はありません: ' . $no); }
    return $o;
}
/** AI の1回の呼び出し。戻り値は [結果の配列, 記録に残す要約] */
function ai_call(string $cmd, array $in): array
{
    $p = db();
    switch ($cmd) {
        case 'orders':
            $w = []; $a = [];
            if (($s = (string)($in['status'] ?? '')) !== '') { if (!isset(KWO_STATUS[$s])) { throw new RuntimeException('status は ' . implode('・', array_keys(KWO_STATUS)) . ' のどれか'); } $w[] = 'o.status=?'; $a[] = $s; }
            if (($c = trim((string)($in['company'] ?? ''))) !== '') { $w[] = '(c.name LIKE ? OR c.code=?)'; array_push($a, "%$c%", $c); }
            if (($f = (string)($in['from'] ?? '')) !== '') { $w[] = 'o.created>=?'; $a[] = $f; }
            if (($t = (string)($in['to'] ?? '')) !== '') { $w[] = 'o.created<?'; $a[] = date('Y-m-d', strtotime($t . ' +1 day')); }
            if (($q = trim((string)($in['q'] ?? ''))) !== '') { $w[] = '(o.no LIKE ? OR o.customer_po LIKE ? OR o.ship_name LIKE ?)'; array_push($a, "%$q%", "%$q%", "%$q%"); }
            $lim = max(1, min(200, (int)($in['limit'] ?? 50)));
            $st = $p->prepare('SELECT o.*, c.name cname, c.code ccode FROM orders o JOIN companies c ON c.id=o.company_id' . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY o.id DESC LIMIT ' . $lim);
            $st->execute($a); $rows = array_map('ai_order_row', $st->fetchAll());
            $cnt = $p->query('SELECT status, COUNT(*) n FROM orders GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);
            return [['orders' => $rows, 'counts_by_status' => $cnt], (($s ?? '') !== '' ? KWO_STATUS[$s] . ' ' : '') . count($rows) . '件'];
        case 'order':
            $o = ai_find_order((string)($in['no'] ?? ''));
            $lines = array_map(fn($l) => ['line' => (int)$l['line'], 'code' => $l['code'], 'name' => $l['name'], 'qty' => $l['qty'] + 0, 'unit' => $l['unit'], 'price' => $l['price'] === null ? null : (int)$l['price'], 'price_source' => PRICE_SRC[$l['price_src']] ?? '', 'amount' => $l['amount'] === null ? null : (int)$l['amount']], order_lines((int)$o['id']));
            $lg = $p->prepare('SELECT at, status, by_who, memo FROM status_log WHERE order_id=? ORDER BY at'); $lg->execute([$o['id']]);
            $log = array_map(fn($g) => ['at' => $g['at'], 'status' => KWO_STATUS[$g['status']] ?? $g['status'], 'by' => str_starts_with((string)$g['by_who'], 'customer') ? '取引先' : (str_starts_with((string)$g['by_who'], 'ai') ? 'AI' : '商社'), 'memo' => $g['memo']], $lg->fetchAll());
            $r = ai_order_row($o) + ['ship_zip' => $o['ship_zip'], 'ship_addr' => $o['ship_addr'], 'ship_tel' => $o['ship_tel'], 'note' => $o['note'], 'admin_note' => $o['admin_note'],
                'lines' => $lines, 'customer_entered_price' => in_array('customer', array_column(order_lines((int)$o['id']), 'price_src'), true), 'next' => KWO_NEXT[$o['status']] ?? [], 'log' => $log];
            return [$r, $o['no'] . '（' . $o['cname'] . '・' . count($lines) . '行・' . number_format((int)$o['total']) . '円）'];
        case 'set_status':
            if (cfg('api_readonly')) { throw new RuntimeException('読むだけの設定です（api_readonly）'); }
            $o = ai_find_order((string)($in['no'] ?? ''));
            $to = (string)($in['to'] ?? '');
            if (!isset(KWO_STATUS[$to])) { throw new RuntimeException('to は ' . implode('・', array_keys(KWO_STATUS)) . ' のどれか'); }
            set_status((int)$o['id'], $to, 'ai', trim((string)($in['memo'] ?? '')), trim((string)($in['tracking'] ?? '')), ['ship_date' => (string)($in['ship_date'] ?? ''), 'carrier' => (string)($in['carrier'] ?? '')]);
            status_mail((int)$o['id'], $to);
            return [['ok' => true, 'no' => $o['no'], 'status' => $to, 'status_label' => KWO_STATUS[$to], 'mailed' => !cfg('demo')], $o['no'] . ' を「' . KWO_STATUS[$to] . '」に'];
        case 'set_ship':
            if (cfg('api_readonly')) { throw new RuntimeException('読むだけの設定です（api_readonly）'); }
            $o = ai_find_order((string)($in['no'] ?? ''));
            if (!in_array($o['status'], ['accepted', 'preparing', 'shipped', 'done'], true)) { throw new RuntimeException('出荷の情報は受注済にしてから入れられます'); }
            save_ship((int)$o['id'], ['ship_date' => (string)($in['ship_date'] ?? ''), 'carrier' => (string)($in['carrier'] ?? ''), 'tracking' => (string)($in['tracking'] ?? '')]);
            return [['ok' => true, 'no' => $o['no']], $o['no'] . ' の出荷の情報を保存'];
        case 'create_order':   // 外（OCR Work の中継・AI）から注文を入れる。状態は必ず「注文受付」。受注済にするのは人（2026-12-27）
            if (cfg('api_readonly')) { throw new RuntimeException('読むだけの設定です（api_readonly）'); }
            $code = trim((string)($in['company'] ?? ''));
            $st = $p->prepare("SELECT id, status FROM companies WHERE code=? AND code<>''"); $st->execute([$code]); $c = $st->fetch();
            if (!$c) { throw new RuntimeException('取引先コードが見つかりません: ' . $code); }
            if ($c['status'] !== 'active') { throw new RuntimeException('利用中ではない取引先です: ' . $code); }
            $src = (string)($in['source'] ?? 'fax'); if (!isset(SOURCE_LABEL[$src]) || $src === 'web' || $src === 'ai') { $src = 'other'; }
            $lines = [];
            foreach ((array)($in['lines'] ?? []) as $l) {
                if (!is_array($l)) { continue; }
                $lines[] = [(string)($l['code'] ?? ''), (float)str_replace(',', '', (string)($l['qty'] ?? '0')), isset($l['price']) ? (string)$l['price'] : ''];
            }
            if (count($lines) > 200) { throw new RuntimeException('明細は200行まで'); }
            $ship = trim((string)($in['ship_to'] ?? ''));
            $sid = 0;
            if ($ship === '') {
                $sh = $p->prepare('SELECT id FROM shipto WHERE company_id=? ORDER BY is_default DESC, id LIMIT 1'); $sh->execute([(int)$c['id']]);
                $sid = (int)$sh->fetchColumn();
            }
            $oid = create_order((int)$c['id'], 0, $sid, $lines, trim((string)($in['want'] ?? '')), mb_substr(trim((string)($in['po'] ?? '')), 0, 100),
                mb_substr(trim((string)($in['note'] ?? '')), 0, 1000), $src, $ship, 'ai', trim((string)($in['entered_by'] ?? '')));
            $o = $p->prepare('SELECT o.*, c.name cname, c.code ccode FROM orders o JOIN companies c ON c.id=o.company_id WHERE o.id=?'); $o->execute([$oid]); $o = $o->fetch();
            $need = in_array('customer', array_column(order_lines($oid), 'price_src'), true) || in_array(null, array_column(order_lines($oid), 'price'), true);
            return [['ok' => true, 'no' => $o['no'], 'status' => 'requested', 'status_label' => KWO_STATUS['requested'], 'total' => (int)$o['total'], 'price_needs_check' => $need],
                $o['no'] . '（' . $o['cname'] . '）を注文受付で登録'];
        case 'companies':
            $rows = $p->query("SELECT c.code, c.name, c.status, (SELECT COUNT(*) FROM orders o WHERE o.company_id=c.id) orders FROM companies c ORDER BY c.name")->fetchAll();
            return [['companies' => $rows], count($rows) . '社'];
        case 'products':
            $q = trim((string)($in['q'] ?? ''));
            $st = $p->prepare('SELECT code, name, unit, price, active FROM products' . ($q !== '' ? ' WHERE code LIKE ? OR name LIKE ?' : '') . ' ORDER BY code LIMIT 200');
            $st->execute($q !== '' ? ["%$q%", "%$q%"] : []); $rows = $st->fetchAll();
            return [['products' => $rows], count($rows) . '品番'];
    }
    throw new RuntimeException('知らない操作です: ' . $cmd);
}
