<?php
/**
 * Kurage Web Order — 得意先の AI の窓口（1.1.0・2026-12-29）。
 *
 * 得意先（買う会社）の AI が、自社の価格で部品を探し、見積を取り、注文を申し込み、状態を見るための部品。
 *  - AI ができるのは「申し込み」まで。商社が「受注済」にしたときに注文が成立する（画面の注文と同じ）。
 *  - 1回と1か月の上限額・品番の範囲・はじめての品番・いつもより多い数・同じ中身の申し込みは、買う会社の「承認する人」が見てから商社に届く。
 *  - 単価は AI が入れられない。商品マスタに無い品番・単価の決まっていない品番・無効の品番は申し込めない。
 *  - 出荷先は登録済みのものだけ。AI が住所を書くことはできない。
 *  - 与信の枠（商社が決める）を超える申し込みは止める。枠の金額は AI にも得意先にも見せない。
 */
declare(strict_types=1);

const KWO_VERSION = '1.1.0';
/** 商品の仕様の列（画面・CSV・AI の窓口で同じ順に出す） */
const SPEC_COLS = ['maker' => 'メーカー', 'dims' => '寸法', 'clearance' => 'すきま', 'material' => '材質', 'spec_note' => 'そのほかの仕様'];
const REQ_STATE = ['quoted' => '見積', 'held' => '社内の承認待ち', 'ordered' => '商社に申し込み済み', 'rejected' => '社内で見送り', 'expired' => '期限切れ'];

function buyer_schema(PDO $p): void
{
    $cols = array_column($p->query('PRAGMA table_info(products)')->fetchAll(), 'name');
    foreach (['maker', 'dims', 'clearance', 'material', 'spec_note', 'alt'] as $c) { if (!in_array($c, $cols, true)) { $p->exec("ALTER TABLE products ADD COLUMN $c TEXT"); } }
    $cols = array_column($p->query('PRAGMA table_info(users)')->fetchAll(), 'name');
    if (!in_array('approver', $cols, true)) {
        // 承認する人。前の版から使っている会社は、最初に登録した人にする
        $p->exec('ALTER TABLE users ADD COLUMN approver INTEGER NOT NULL DEFAULT 0');
        $p->exec('UPDATE users SET approver=1 WHERE id IN (SELECT MIN(id) FROM users WHERE active=1 GROUP BY company_id)');
    }
    $p->exec(<<<SQL
CREATE TABLE IF NOT EXISTS buyer_rules(
  company_id INTEGER PRIMARY KEY REFERENCES companies(id), opened INTEGER NOT NULL DEFAULT 0, opened_at TEXT,
  agreed_at TEXT, agreed_by TEXT, always_ok INTEGER NOT NULL DEFAULT 1, first_ok INTEGER NOT NULL DEFAULT 1,
  per_order INTEGER NOT NULL DEFAULT 30000, per_month INTEGER NOT NULL DEFAULT 100000, codes TEXT NOT NULL DEFAULT '',
  credit_limit INTEGER, ar_balance INTEGER NOT NULL DEFAULT 0, ar_date TEXT);
CREATE TABLE IF NOT EXISTS buyer_keys(
  id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL REFERENCES companies(id), user_id INTEGER NOT NULL, label TEXT NOT NULL,
  key_hash TEXT UNIQUE NOT NULL, created TEXT, revoked TEXT, last_used TEXT);
CREATE TABLE IF NOT EXISTS buyer_requests(
  id INTEGER PRIMARY KEY, no TEXT UNIQUE, company_id INTEGER NOT NULL, key_id INTEGER NOT NULL, lines TEXT NOT NULL, total INTEGER NOT NULL,
  shipto_id INTEGER, want_date TEXT, customer_po TEXT, note TEXT, state TEXT NOT NULL, reasons TEXT, created TEXT, expires TEXT, sent TEXT,
  decided TEXT, decided_by TEXT, memo TEXT, order_id INTEGER);
CREATE TABLE IF NOT EXISTS buyer_log(id INTEGER PRIMARY KEY, at TEXT, company_id INTEGER, key_id INTEGER, cmd TEXT, args TEXT, ok INTEGER, summary TEXT);
CREATE INDEX IF NOT EXISTS buyer_log_key ON buyer_log(key_id, at);
SQL);
}

/** 1行だけ読んで、読み取りを閉じる。開いたままにすると、ほかの人が書いた直後にこちらの書き込みが「database is locked」で落ちる */
function one_row(PDOStatement $st) { $r = $st->fetchAll(); return $r[0] ?? false; }
/** 値を1つだけ読む fetchColumn も、読んだら閉じる（db() で PDO に渡している） */
class KwoStatement extends PDOStatement
{
    #[ReturnTypeWillChange]
    public function fetchColumn(int $column = 0) { $v = parent::fetchColumn($column); $this->closeCursor(); return $v; }
}

/* ---------------- 決まり（買う会社）と与信（商社） ---------------- */
function buyer_rule(int $cid): array
{
    $st = db()->prepare('SELECT * FROM buyer_rules WHERE company_id=?'); $st->execute([$cid]);
    if ($r = one_row($st)) { return $r; }
    db()->prepare('INSERT OR IGNORE INTO buyer_rules(company_id) VALUES(?)')->execute([$cid]);
    $st->execute([$cid]);
    return one_row($st);
}
/** 与信の枠のうち、いま使っている額 = 商社が入れた売掛残高 ＋ 進行中（注文受付〜出荷済）の注文 */
function credit_used(int $cid, int $except_order = 0): int
{
    $st = db()->prepare("SELECT COALESCE(SUM(total),0) FROM orders WHERE company_id=? AND id<>? AND status IN ('requested','accepted','preparing','shipped')");
    $st->execute([$cid, $except_order]);
    return (int)$st->fetchColumn() + (int)buyer_rule($cid)['ar_balance'];
}
/** この額を足すと枠を超えるか。枠が決まっていない会社は超えない */
function credit_over(int $cid, int $add, int $except_order = 0): bool
{
    $lim = buyer_rule($cid)['credit_limit'];
    return $lim !== null && credit_used($cid, $except_order) + $add > (int)$lim;
}
/** 画面の注文で、枠を超えていたら止める（枠が決まっていない会社は何もしない＝前の版と同じ） */
function order_total_of(int $cid, array $lines): int
{
    $t = 0;
    foreach ($lines as $l) {
        $code = trim((string)$l[0]); $q = (float)$l[1]; if ($code === '' || $q <= 0) { continue; }
        [$pr] = price_for($cid, $code);
        if ($pr === null && isset($l[2]) && is_numeric($l[2])) { $pr = (int)$l[2]; }
        $t += (int)round((int)$pr * $q);
    }
    return $t;
}

/* ---------------- 鍵 ---------------- */
function buyer_key_new(int $cid, int $uid, string $label, string $fixed = ''): string
{
    $k = $fixed !== '' ? $fixed : 'kwob_' . bin2hex(random_bytes(24));
    db()->prepare('INSERT INTO buyer_keys(company_id,user_id,label,key_hash,created) VALUES(?,?,?,?,?)')->execute([$cid, $uid, mb_substr($label, 0, 40), hash('sha256', $k), now()]);
    return $k;   // 画面に1度だけ出す。残すのはハッシュだけ
}
/** 鍵から、会社・注文者・決まりを引く。使えないときは null */
function buyer_auth(string $key): ?array
{
    if (strlen($key) < 16) { return null; }
    $st = db()->prepare("SELECT k.id kid, k.label, k.company_id cid, k.user_id uid, c.name cname, u.name uname, u.email, r.opened, r.agreed_at
        FROM buyer_keys k JOIN companies c ON c.id=k.company_id JOIN users u ON u.id=k.user_id JOIN buyer_rules r ON r.company_id=k.company_id
        WHERE k.key_hash=? AND k.revoked IS NULL AND c.status='active' AND u.active=1 AND r.opened=1 AND r.agreed_at IS NOT NULL");
    $st->execute([hash('sha256', $key)]);
    $b = one_row($st);
    return $b ?: null;
}
function buyer_log(array $b, string $cmd, array $args, bool $ok, string $sum): void
{
    db()->prepare('INSERT INTO buyer_log(at,company_id,key_id,cmd,args,ok,summary) VALUES(?,?,?,?,?,?,?)')
        ->execute([now(), $b['cid'], $b['kid'], mb_substr($cmd, 0, 40), mb_substr((string)json_encode($args, JSON_UNESCAPED_UNICODE), 0, 2000), $ok ? 1 : 0, mb_substr($sum, 0, 300)]);
}

/* ---------------- 品番の読み違いを防ぐ ---------------- */
/** 品番の比べ方：全角→半角・大文字・空白と記号を抜く */
function code_key(?string $c): string { return (string)preg_replace('/[\s\-_\/.,()（）・]+/u', '', strtoupper(mb_convert_kana((string)$c, 'asKV'))); }
function product(string $code): ?array
{
    $st = db()->prepare('SELECT * FROM products WHERE code=?'); $st->execute([$code]);
    return one_row($st) ?: null;
}
function spec_of(?array $p): array
{
    $o = [];
    foreach (SPEC_COLS as $k => $lab) { if (!empty($p[$k])) { $o[$lab] = $p[$k]; } }
    return $o;
}
/** 似た品番。同じ数字の並び（6204 など）を持つものを近い順に、どこが違うかを添えて返す */
function similar_codes(array $p, int $max = 5): array
{
    $key = code_key($p['code']);
    if (preg_match('/\d{3,}/', $key, $m)) { $base = $m[0]; } else { $base = substr($key, 0, 4); }
    $st = db()->prepare("SELECT * FROM products WHERE active=1 AND code<>? AND code_key(code) LIKE ? LIMIT 300"); $st->execute([$p['code'], '%' . $base . '%']);
    $r = [];
    foreach ($st as $q) {
        $d = [];
        foreach (SPEC_COLS as $k => $lab) { if ((string)$p[$k] !== (string)$q[$k]) { $d[] = $lab . '：' . ($p[$k] ?: '記載なし') . ' → ' . ($q[$k] ?: '記載なし'); } }
        $r[] = ['code' => $q['code'], 'name' => $q['name'], 'diff' => $d, '_l' => levenshtein(substr($key, 0, 60), substr(code_key($q['code']), 0, 60))];
    }
    usort($r, fn($a, $b) => [$a['_l'], $a['code']] <=> [$b['_l'], $b['code']]);
    return array_map(function ($x) { unset($x['_l']); return $x; }, array_slice($r, 0, $max));
}
/** 品番がそのまま無いときの「これではありませんか」。勝手には決めない */
function guess_codes(string $code): array
{
    $k = code_key($code); if ($k === '') { return []; }
    $st = db()->prepare('SELECT code, name FROM products WHERE active=1 AND (code_key(code)=? OR code_key(code) LIKE ?) ORDER BY LENGTH(code) LIMIT 6'); $st->execute([$k, substr($k, 0, 40) . '%']);
    $r = $st->fetchAll();
    if (!$r && preg_match('/\d{3,}/', $k, $m)) { $st = db()->prepare('SELECT code, name FROM products WHERE active=1 AND code_key(code) LIKE ? ORDER BY code LIMIT 6'); $st->execute(['%' . $m[0] . '%']); $r = $st->fetchAll(); }
    return $r;
}
/** 言葉を数・英字・日本語に分けて、商品の記載にどれだけ入っているかを数える。「内径20 ゴム接触シール」のような頼み方で探せるように */
function near_parts(string $q): array
{
    $n = fn(string $s): string => strtoupper(mb_convert_kana($s, 'asKV'));
    preg_match_all('/\d+(?:\.\d+)?|[A-Z]+|[ぁ-んァ-ヶー一-龠々]+/u', $n($q), $m); $ts = array_slice(array_unique($m[0]), 0, 20); $all = []; $max = 0.0;
    foreach (db()->query('SELECT * FROM products WHERE active=1') as $r) {
        $h = $n(implode(' ', [$r['code'], $r['name'], $r['maker'], $r['dims'], $r['clearance'], $r['material'], $r['spec_note']])); preg_match_all('/\d+(?:\.\d+)?/', $h, $d); $s = 0.0;
        foreach ($ts as $t) {
            if (is_numeric($t)) { $s += in_array($t, $d[0], true) ? 2 : 0; continue; }          // 数は、そのままの数があるときだけ
            $l = mb_strlen($t); if ($l < 2) { $s += str_contains($h, $t) ? 0.3 : 0; continue; }
            $hit = 0; for ($i = 0; $i < $l - 1; $i++) { $hit += str_contains($h, mb_substr($t, $i, 2)) ? 1 : 0; }
            $s += $hit / ($l - 1);
        }
        if ($s > 0) { $all[] = [$s, $r]; $max = max($max, $s); }
    }
    $all = array_filter($all, fn($x) => $x[0] >= $max * 0.8 && $x[0] >= 1);
    usort($all, fn($a, $b) => [$b[0], $a[1]['code']] <=> [$a[0], $b[1]['code']]);
    return array_column(array_slice($all, 0, 10), 1);
}
function code_allowed(string $codes, string $code): bool
{
    $ps = array_filter(array_map('trim', preg_split('/[\r\n,、]+/u', $codes)), 'strlen');
    if (!$ps) { return true; }
    foreach ($ps as $p) { if (fnmatch(strtoupper($p), strtoupper($code), FNM_NOESCAPE)) { return true; } }
    return false;
}
/** この会社が前に注文した品番の、1回の最大の数。無ければ null（お断り・キャンセルは数えない） */
function past_max(int $cid, string $code): ?float
{
    $st = db()->prepare("SELECT MAX(l.qty) FROM order_lines l JOIN orders o ON o.id=l.order_id WHERE o.company_id=? AND l.code=? AND o.status NOT IN ('cancelled','declined')");
    $st->execute([$cid, $code]); $v = $st->fetchColumn();
    return $v === null || $v === false ? null : (float)$v;
}

/* ---------------- 見積と申し込み ---------------- */
/** 明細を、いまの価格と仕様で組み立てる。申し込めない行があれば例外 */
function buyer_lines(int $cid, array $in): array
{
    $rule = buyer_rule($cid); $out = []; $seen = [];
    if (!$in) { throw new RuntimeException('明細（lines）を1行以上入れてください'); }
    if (count($in) > 50) { throw new RuntimeException('AI からの明細は50行までです'); }
    foreach ($in as $i => $l) {
        $n = $i + 1;
        if (!is_array($l)) { throw new RuntimeException("{$n}行目の形が違います"); }
        $code = trim((string)($l['code'] ?? '')); $q = $l['qty'] ?? null;
        if ($code === '' || !is_numeric($q) || $q <= 0 || $q > 1000000) { throw new RuntimeException("{$n}行目：品番と、0より大きい数量を入れてください"); }
        $p = product($code);
        if (!$p || !$p['active']) {
            $g = guess_codes($code);
            throw new RuntimeException("{$n}行目：「{$code}」という品番は扱っていません。" . ($g ? '近い品番：' . implode('、', array_map(fn($x) => $x['code'] . '（' . $x['name'] . '）', $g)) . '。どれが正しいかを、使う人に確かめてください。' : '品番を確かめるか、商社に聞いてください。'));
        }
        if (isset($seen[$code])) { throw new RuntimeException("{$n}行目：「{$code}」が2回出てきます。1行にまとめてください"); }
        $seen[$code] = 1;
        if (!code_allowed($rule['codes'], $code)) { throw new RuntimeException("{$n}行目：「{$code}」は、御社が AI に任せている品番の範囲の外です。画面から人が注文してください"); }
        [$price, $src] = price_for($cid, $code);
        if ($price === null) { throw new RuntimeException("{$n}行目：「{$code}」は単価が決まっていません。AI は単価を入れられないので、商社に聞いてください"); }
        $asked = trim((string)($l['asked_code'] ?? ''));
        $out[] = ['code' => $code, 'name' => $p['name'], 'qty' => $q + 0, 'unit' => (string)$p['unit'], 'price' => $price, 'price_source' => PRICE_SRC[$src], 'amount' => (int)round($price * $q),
            'spec' => spec_of($p), 'similar' => similar_codes($p), 'alternatives' => array_values(array_filter(array_map('trim', explode(' ', str_replace(['、', ',', '/'], ' ', (string)$p['alt']))), 'strlen')),
            'asked_code' => $asked !== '' && $asked !== $code ? mb_substr($asked, 0, 60) : ''];
    }
    return $out;
}
function lines_total(array $ls): int { return array_sum(array_column($ls, 'amount')); }
/** 同じ中身かを比べる印（品番と数の並び） */
function lines_sig(array $ls): string { $a = array_map(fn($l) => $l['code'] . '×' . ($l['qty'] + 0), $ls); sort($a); return implode('|', $a); }

/** 人の承認が要る理由を並べる。空なら、そのまま商社に申し込める */
function buyer_reasons(int $cid, array $ls, int $self = 0): array
{
    $r = buyer_rule($cid); $t = lines_total($ls); $o = [];
    if ($r['always_ok']) { $o[] = 'AI の申し込みは、すべて人が承認する決まりです'; }
    if ($t > (int)$r['per_order']) { $o[] = '1回の上限 ' . yen($r['per_order']) . ' を超えています（' . yen($t) . '）'; }
    $st = db()->prepare("SELECT COALESCE(SUM(total),0) FROM orders WHERE company_id=? AND source='ai' AND created>=? AND status NOT IN ('cancelled','declined')"); $st->execute([$cid, date('Y-m-01 00:00:00')]);
    $m = (int)$st->fetchColumn();
    if ($m + $t > (int)$r['per_month']) { $o[] = '今月の上限 ' . yen($r['per_month']) . ' を超えます（今月 ' . yen($m) . ' ＋ 今回 ' . yen($t) . '）'; }
    foreach ($ls as $l) {
        if ($l['asked_code'] !== '') { $o[] = "「{$l['asked_code']}」の代わりに「{$l['code']}」を選んでいます。代わりの品は人が決めます"; }
        $mx = past_max($cid, $l['code']);
        if ($mx === null) { if ($r['first_ok']) { $o[] = "「{$l['code']}」は、はじめて注文する品番です"; } }
        elseif ($l['qty'] > $mx * 3) { $o[] = "「{$l['code']}」の数 {$l['qty']} は、これまでの最大 " . ($mx + 0) . ' の3倍を超えています'; }
    }
    // 二重の申し込み：同じ中身が、直近7日の注文か、承認待ちにある
    $sig = lines_sig($ls); $since = date('Y-m-d H:i:s', time() - 7 * 86400);
    $st = db()->prepare("SELECT id, no FROM orders WHERE company_id=? AND created>=? AND status NOT IN ('cancelled','declined') ORDER BY id DESC LIMIT 300"); $st->execute([$cid, $since]);
    foreach ($st->fetchAll() as $x) { if (lines_sig(order_lines((int)$x['id'])) === $sig) { $o[] = "同じ中身の注文 {$x['no']} が、この7日のうちにあります"; break; } }
    $st = db()->prepare("SELECT no, lines FROM buyer_requests WHERE company_id=? AND state='held' AND id<>?"); $st->execute([$cid, $self]);
    foreach ($st->fetchAll() as $x) { if (lines_sig(json_decode($x['lines'], true)) === $sig) { $o[] = "同じ中身の申し込み {$x['no']} が、承認待ちにあります"; break; } }
    return $o;
}
/** 申し込みと承認は1つずつ進める（同時に来ても、上限と二重の確かめがずれない） */
function buyer_locked(callable $f)
{
    $fp = fopen(dirname((string)cfg('db')) . '/buyer.lock.sqlite', 'c');   // .sqlite の名前は .htaccess と .gitignore で外に出ない
    if (!$fp || !flock($fp, LOCK_EX)) { throw new RuntimeException('混み合っています。少し待ってからもう一度送ってください'); }
    try { return $f(); } finally { flock($fp, LOCK_UN); fclose($fp); }
}
function buyer_request(int $cid, string $no): array
{
    $st = db()->prepare('SELECT * FROM buyer_requests WHERE company_id=? AND no=?'); $st->execute([$cid, $no]);
    $q = one_row($st);
    if (!$q) { throw new RuntimeException('その見積番号はありません: ' . mb_substr($no, 0, 40)); }
    return $q;
}
/** 見積のときの明細が、いまも同じ条件か（価格・仕様・扱い）。違えば例外 */
function buyer_recheck(array $q): array
{
    $old = json_decode($q['lines'], true);
    $new = buyer_lines((int)$q['company_id'], array_map(fn($l) => ['code' => $l['code'], 'qty' => $l['qty'], 'asked_code' => $l['asked_code']], $old));
    foreach ($new as $i => $l) {
        if ($l['price'] !== $old[$i]['price']) { throw new RuntimeException("「{$l['code']}」の単価が、見積のときと変わりました。見積を取り直してください"); }
        if ($l['spec'] !== $old[$i]['spec']) { throw new RuntimeException("「{$l['code']}」の仕様の記載が、見積のときと変わりました。見積を取り直してください"); }
    }
    if (credit_over((int)$q['company_id'], lines_total($new))) { throw new RuntimeException('いまは、この金額の注文を受け付けられません。商社に連絡してください'); }
    return $new;
}
/** 商社の受注に「注文受付」で入れる */
function buyer_to_order(array $q, array $ls, array $b, string $memo): array
{
    if (credit_over((int)$q['company_id'], lines_total($ls))) { throw new RuntimeException('いまは、この金額の注文を受け付けられません。商社に連絡してください'); }
    $oid = create_order((int)$q['company_id'], (int)$b['uid'], (int)$q['shipto_id'], array_map(fn($l) => [$l['code'], $l['qty']], $ls),
        (string)$q['want_date'], (string)$q['customer_po'], (string)$q['note'], 'ai', '', 'customer:' . $b['uid'], '', $memo);
    $st = db()->prepare('SELECT no, total FROM orders WHERE id=?'); $st->execute([$oid]); $o = one_row($st);
    db()->prepare("UPDATE buyer_requests SET state='ordered', order_id=? WHERE id=?")->execute([$oid, $q['id']]);
    if (cfg('admin_mail')) { send_mail((string)cfg('admin_mail'), '【WEB受注】得意先の AI からの申し込み ' . $o['no'] . '（' . $b['cname'] . '）', base_url() . 'admin.php?p=order&id=' . $oid); }
    if (!empty($b['email'])) { send_mail((string)$b['email'], '【' . cfg('site') . '】AI の申し込みを商社に送りました（' . $o['no'] . '）', "{$b['uname']} 様\n\n{$memo}\n商社が内容を確かめて「受注済」にした時点で注文が成立します。それまでは画面から取り消せます。\n" . base_url() . '?p=view&id=' . $oid); }
    return $o + ['id' => $oid];
}
/** 人（承認する人）が、承認待ちを通す・見送る */
function buyer_decide(int $cid, array $me, string $no, bool $yes, string $memo): string
{
    if (empty($me['approver'])) { throw new RuntimeException('承認できるのは「承認する人」だけです'); }
    return buyer_locked(function () use ($cid, $me, $no, $yes, $memo) {
        $q = buyer_request($cid, $no);
        if ($q['state'] !== 'held') { throw new RuntimeException('この申し込みは、もう「' . REQ_STATE[$q['state']] . '」です'); }
        $set = db()->prepare('UPDATE buyer_requests SET decided=?, decided_by=?, memo=? WHERE id=?');
        if (!$yes) {
            $set->execute([now(), $me['name'], mb_substr($memo, 0, 200), $q['id']]);
            db()->prepare("UPDATE buyer_requests SET state='rejected' WHERE id=?")->execute([$q['id']]);
            return '';
        }
        $ls = buyer_recheck($q);
        $st = db()->prepare('SELECT k.label, k.user_id uid, c.name cname, u.name uname, u.email FROM buyer_keys k JOIN companies c ON c.id=k.company_id JOIN users u ON u.id=k.user_id WHERE k.id=?'); $st->execute([$q['key_id']]);
        $b = one_row($st);
        $o = buyer_to_order($q, $ls, $b, '得意先の AI（' . $b['label'] . '）が申し込み・承認 ' . $me['name']);
        $set->execute([now(), $me['name'], mb_substr($memo, 0, 200), $q['id']]);
        return $o['no'];
    });
}

/* ---------------- AI の1回の呼び出し ---------------- */
function request_view(array $q): array
{
    $ls = json_decode($q['lines'], true);
    $o = ['quote_no' => $q['no'], 'state' => $q['state'], 'state_label' => REQ_STATE[$q['state']], 'total_ex_tax' => (int)$q['total'], 'created' => $q['created'],
        'lines' => array_map(fn($l) => ['code' => $l['code'], 'name' => $l['name'], 'qty' => $l['qty'], 'unit' => $l['unit'], 'price' => $l['price'], 'amount' => $l['amount']], $ls)];
    if ($q['reasons']) { $o['approval_reasons'] = json_decode($q['reasons'], true); }
    if ($q['memo']) { $o['approver_memo'] = $q['memo']; }
    return $o;
}
/** 戻り値は [結果, 記録に残す要約] */
function buyer_call(array $b, string $cmd, array $in): array
{
    $cid = (int)$b['cid']; $p = db(); $rule = buyer_rule($cid);
    switch ($cmd) {
        case 'parts_search':
            $q = trim((string)($in['q'] ?? '')); if ($q === '') { throw new RuntimeException('探す言葉（q）を入れてください。品番・品名・寸法・材質の一部で探せます'); }
            $w = []; $a = [];
            foreach (array_slice(preg_split('/[\s　]+/u', mb_substr($q, 0, 200)), 0, 6) as $t) {
                $k = code_key($t); $t = str_replace(['%', '_'], '', $t); if ($t === '') { continue; }
                $w[] = '(name LIKE ? OR maker LIKE ? OR dims LIKE ? OR clearance LIKE ? OR material LIKE ? OR spec_note LIKE ?' . ($k !== '' ? ' OR code_key(code) LIKE ?' : '') . ')';
                array_push($a, ...array_fill(0, 6, "%$t%")); if ($k !== '') { $a[] = "%$k%"; }
            }
            if (!$w) { throw new RuntimeException('探す言葉（q）を入れてください'); }
            $st = $p->prepare('SELECT * FROM products WHERE active=1 AND ' . implode(' AND ', $w) . ' ORDER BY code LIMIT 21'); $st->execute($a); $rows = $st->fetchAll();
            $near = !$rows; if ($near) { $rows = near_parts($q); }   // 全部の言葉に合うものが無いときは、近い順
            $more = count($rows) > 20; $rows = array_slice($rows, 0, 20);
            $o = array_map(function ($r) use ($cid, $rule) {
                [$pr, $src] = price_for($cid, $r['code']); $mx = past_max($cid, $r['code']);
                return ['code' => $r['code'], 'name' => $r['name'], 'spec' => spec_of($r), 'unit' => $r['unit'], 'price' => $pr, 'price_source' => $pr === null ? '単価は商社に確かめる' : PRICE_SRC[$src],
                    'ordered_before' => $mx !== null, 'ai_can_order' => $pr !== null && code_allowed($rule['codes'], $r['code'])];
            }, $rows);
            return [['parts' => $o, 'more' => $more, 'note' => ($near && $o ? '全部の言葉に合うものは無かったので、近い順に並べました。頼まれた条件と違うところが無いかを、寸法・すきま・材質で確かめてください。' : '') . '在庫と納期は載っていません。申し込んだあと商社が確かめます。寸法・すきま・材質のどれかが違えば別の部品です。'], "「{$q}」" . count($o) . '件' . ($near && $o ? '（近い順）' : '')];
        case 'parts_quote':
            $ls = buyer_lines($cid, array_values((array)($in['lines'] ?? [])));
            $no = 'Q' . date('ymd') . '-' . rand_code(6); $exp = date('Y-m-d H:i:s', time() + 86400);
            $p->prepare("INSERT INTO buyer_requests(no,company_id,key_id,lines,total,state,created,expires) VALUES(?,?,?,?,?,'quoted',?,?)")
              ->execute([$no, $cid, $b['kid'], json_encode($ls, JSON_UNESCAPED_UNICODE), lines_total($ls), now(), $exp]);
            return [['quote_no' => $no, 'lines' => $ls, 'total_ex_tax' => lines_total($ls), 'expires' => $exp, 'approval_reasons' => buyer_reasons($cid, $ls),
                'note' => 'まだ申し込んでいません。寸法・すきま・材質と、似た品番との違い（similar）を、使う人に見せて確かめてから parts_submit を呼んでください。見積は注文でも在庫の約束でもありません。'], $no . '（' . count($ls) . '行・' . yen(lines_total($ls)) . '）'];
        case 'parts_submit':
            return buyer_locked(function () use ($b, $cid, $p, $in) {
                $q = buyer_request($cid, trim((string)($in['quote_no'] ?? '')));
                if ($q['state'] === 'ordered' || $q['state'] === 'held') {   // 同じ見積をもう一度送っても、2件にはならない
                    return [request_view($q) + ['duplicate' => true, 'note' => 'この見積は、もう送ってあります。新しい申し込みは作っていません。'], $q['no'] . ' は送信済み（二重にしない）'];
                }
                if ($q['state'] !== 'quoted') { throw new RuntimeException('この見積は「' . REQ_STATE[$q['state']] . '」です。見積を取り直してください'); }
                if ($q['expires'] < now()) { $p->prepare("UPDATE buyer_requests SET state='expired' WHERE id=?")->execute([$q['id']]); throw new RuntimeException('見積の期限（24時間）が切れています。取り直してください'); }
                $st = $p->prepare("SELECT COUNT(*) FROM buyer_requests WHERE key_id=? AND sent>=?"); $st->execute([$b['kid'], date('Y-m-d 00:00:00')]);
                if ((int)$st->fetchColumn() >= (int)(cfg('buyer_submits_per_day') ?? 20)) { throw new RuntimeException('今日の申し込みの件数の上限に達しました。明日か、画面から注文してください'); }
                $want = trim((string)($in['want'] ?? '')); if ($want !== '' && !(preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $want, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]))) { throw new RuntimeException('希望納期は YYYY-MM-DD で入れてください'); }
                $sid = (int)($in['shipto_id'] ?? 0);
                $st = $p->prepare('SELECT id FROM shipto WHERE company_id=?' . ($sid ? ' AND id=?' : ' AND is_default=1') . ' LIMIT 1'); $st->execute($sid ? [$cid, $sid] : [$cid]);
                $sid = (int)$st->fetchColumn(); if (!$sid) { throw new RuntimeException('登録済みの出荷先を shipto_id で選んでください（parts_shipto で見られます）。新しい住所は画面から人が登録します'); }
                $ls = buyer_recheck($q); $why = buyer_reasons($cid, $ls, (int)$q['id']);
                $q = ['shipto_id' => $sid, 'want_date' => $want, 'customer_po' => mb_substr(trim((string)($in['po'] ?? '')), 0, 100), 'note' => mb_substr(trim((string)($in['note'] ?? '')), 0, 500)] + $q;
                $p->prepare('UPDATE buyer_requests SET shipto_id=?, want_date=?, customer_po=?, note=?, reasons=?, sent=?, state=? WHERE id=?')
                  ->execute([$sid, $want, $q['customer_po'], $q['note'], json_encode($why, JSON_UNESCAPED_UNICODE), now(), $why ? 'held' : 'quoted', $q['id']]);
                if ($why) {
                    $st = $p->prepare('SELECT name, email FROM users WHERE company_id=? AND approver=1 AND active=1'); $st->execute([$cid]);
                    foreach ($st as $u) { send_mail($u['email'], '【' . cfg('site') . '】AI の申し込みの承認をお願いします（' . $q['no'] . '）', "{$u['name']} 様\n\nAI（{$b['label']}）が " . yen($q['total']) . " の申し込みをしました。まだ商社には届いていません。\n・" . implode("\n・", $why) . "\n\n中身を見て決めてください。\n" . base_url() . '?p=ai_req&no=' . $q['no']); }
                    return [['quote_no' => $q['no'], 'state' => 'held', 'state_label' => REQ_STATE['held'], 'approval_reasons' => $why, 'note' => 'まだ商社には届いていません。御社の承認する人が画面で承認すると、商社に申し込みます。'], $q['no'] . ' を承認待ちに（' . count($why) . 'つの理由）'];
                }
                $o = buyer_to_order($q, $ls, $b, '得意先の AI（' . $b['label'] . '）が申し込み・決めた範囲の中');
                return [['quote_no' => $q['no'], 'state' => 'ordered', 'order_no' => $o['no'], 'total_ex_tax' => (int)$o['total'], 'note' => '商社に申し込みました。まだ注文は成立していません。商社が在庫を確かめて「受注済」にすると成立します。'], $o['no'] . ' を商社に申し込み（' . yen($o['total']) . '）'];
            });
        case 'parts_orders':
            $st = $p->prepare("SELECT * FROM buyer_requests WHERE company_id=? AND state IN ('held','rejected') ORDER BY id DESC LIMIT 20"); $st->execute([$cid]);
            $h = array_map('request_view', $st->fetchAll());
            $no = trim((string)($in['order_no'] ?? ''));
            $st = $p->prepare('SELECT * FROM orders WHERE company_id=?' . ($no !== '' ? ' AND no=?' : '') . ' ORDER BY id DESC LIMIT 20'); $st->execute($no !== '' ? [$cid, $no] : [$cid]);
            $rows = array_map(fn($o) => ['order_no' => $o['no'], 'status' => $o['status'], 'status_label' => KWO_STATUS[$o['status']], 'formed' => in_array($o['status'], ['accepted', 'preparing', 'shipped', 'done'], true),
                'created' => $o['created'], 'by' => SOURCE_LABEL[$o['source']] ?? $o['source'], 'total_ex_tax' => (int)$o['total'], 'po' => $o['customer_po'], 'shipping' => ship_text($o),
                'lines' => array_map(fn($l) => ['code' => $l['code'], 'name' => $l['name'], 'qty' => $l['qty'] + 0, 'unit' => $l['unit'], 'price' => $l['price'] === null ? null : (int)$l['price']], order_lines((int)$o['id']))], $st->fetchAll());
            if ($no !== '' && !$rows) { throw new RuntimeException('その受注番号の注文はありません'); }
            return [['orders' => $rows, 'waiting_or_rejected' => $no !== '' ? [] : $h, 'note' => 'formed が true の注文だけが成立しています。取り消しは、受注済になる前なら人が画面からできます。'], '注文 ' . count($rows) . '件'];
        case 'parts_shipto':
            $st = $p->prepare('SELECT id shipto_id, label, name, addr, is_default FROM shipto WHERE company_id=? ORDER BY is_default DESC, id'); $st->execute([$cid]); $r = $st->fetchAll();
            return [['shipto' => $r], '出荷先 ' . count($r) . 'か所'];
    }
    throw new RuntimeException('知らない操作です: ' . mb_substr($cmd, 0, 40));
}

/* ---------------- 得意先の画面 ---------------- */
function buyer_terms(): string
{
    return (string)(cfg('buyer_terms') ?: "AI が送るのは注文の申し込みです。商社が内容を確かめて「受注済」にしたときに注文が成立します。\n"
        . "この鍵を使った申し込みは、御社が決めた上限額と品番の範囲の中で、御社の申し込みとして扱います。範囲を超えるものは、御社の承認する人が承認してから商社に届きます。\n"
        . "受注済になる前なら、御社の画面から取り消せます。鍵がほかの人に渡ったかもしれないときは、すぐに鍵を止めてください。");
}
function spec_cell(array $l): string
{
    $h = [];
    foreach ($l['spec'] as $k => $v) { $h[] = '<span class="spec"><i>' . h($k) . '</i>' . h($v) . '</span>'; }
    return $h ? implode('', $h) : '<span class="src-customer">仕様の記載なし（商社に確かめてください）</span>';
}
/** 明細に、仕様と似た品番との違いを並べる（承認の画面・商社の受注の画面で同じもの） */
function buyer_lines_table(array $ls): string
{
    $h = '<div class="card tw"><table class="req"><tr class="hd"><th>品番</th><th>品名と仕様</th><th class="n">数量</th><th class="n">単価</th><th class="n">金額</th></tr>';
    foreach ($ls as $l) {
        $h .= '<tr><td><b>' . h($l['code']) . '</b></td><td>' . h($l['name']) . '<br>' . spec_cell($l)
            . ($l['asked_code'] !== '' ? '<p class="src-customer">頼まれた品番は「' . h($l['asked_code']) . '」。その代わりに選んでいます。</p>' : '');
        if ($l['similar']) {
            $h .= '<details' . (count($ls) <= 3 ? ' open' : '') . '><summary>似た品番との違い（' . count($l['similar']) . '）</summary><ul class="sim">';
            foreach ($l['similar'] as $s) { $h .= '<li><b>' . h($s['code']) . '</b> ' . h($s['name']) . ($s['diff'] ? '<br><span class="note">' . h(implode('／', $s['diff'])) . '</span>' : '') . '</li>'; }
            $h .= '</ul></details>';
        }
        $h .= '</td><td class="n" data-l="数量">' . h($l['qty']) . h($l['unit']) . '</td><td class="n" data-l="単価">' . yen($l['price']) . '<br><span class="note">' . h($l['price_source']) . '</span></td><td class="n" data-l="金額">' . yen($l['amount']) . '</td></tr>';
    }
    return $h . '<tr><th colspan="4" style="text-align:right">合計（税抜）</th><th class="n">' . yen(lines_total($ls)) . '</th></tr></table></div>';
}
const BUYER_CMD = ['parts_search' => '部品を探す', 'parts_quote' => '見積を取る', 'parts_submit' => '申し込む', 'parts_orders' => '注文を見る', 'parts_shipto' => '出荷先を見る'];
function buyer_log_table(array $rows, bool $co = false): string
{
    $h = '<div class="card tw"><table><tr><th>時刻</th>' . ($co ? '<th>取引先</th>' : '') . '<th>鍵</th><th>したこと</th><th></th><th>結果</th></tr>';
    foreach ($rows as $r) { $h .= '<tr><td>' . h($r['at']) . '</td>' . ($co ? '<td>' . h($r['cname']) . '</td>' : '') . '<td>' . h($r['label']) . '</td><td>' . h(BUYER_CMD[$r['cmd']] ?? $r['cmd']) . '</td><td>' . ($r['ok'] ? '✓' : '<span class="src-customer">✕</span>') . '</td><td>' . h($r['summary']) . '</td></tr>'; }
    return $h . ($rows ? '' : '<tr><td colspan="6" class="note">まだ記録はありません。</td></tr>') . '</table></div>';
}
function buyer_post(string $a, array $me): void
{
    $cid = (int)$me['company_id'];
    if (empty($me['approver'])) { throw new RuntimeException('AI の窓口の決まりと承認は、「承認する人」だけが変えられます'); }
    if ($me['company_status'] !== 'active') { throw new RuntimeException('会社の登録が承認されてから使えます'); }
    $r = buyer_rule($cid);
    if (!$r['opened']) { throw new RuntimeException('AI の窓口は、商社がまだ開けていません'); }
    if ($a === 'ai_agree') {
        if (empty($_POST['agree'])) { throw new RuntimeException('決まりを読んで、印を付けてください'); }
        db()->prepare('UPDATE buyer_rules SET agreed_at=?, agreed_by=? WHERE company_id=?')->execute([now(), $me['name'], $cid]);
        flash('AI の窓口を使えるようにしました。上限額を確かめてから、鍵を作ってください。'); go('./?p=ai');
    }
    if ($a === 'ai_rules') {
        $n = fn(string $k): int => max(0, min(100000000, (int)preg_replace('/\D/', '', mb_convert_kana((string)($_POST[$k] ?? ''), 'n'))));
        db()->prepare('UPDATE buyer_rules SET always_ok=?, first_ok=?, per_order=?, per_month=?, codes=? WHERE company_id=?')
          ->execute([empty($_POST['always_ok']) ? 0 : 1, empty($_POST['first_ok']) ? 0 : 1, $n('per_order'), $n('per_month'), mb_substr(trim((string)($_POST['codes'] ?? '')), 0, 4000), $cid]);
        flash('AI に任せる範囲を保存しました。'); go('./?p=ai');
    }
    if ($a === 'ai_key') {
        if (!$r['agreed_at']) { throw new RuntimeException('先に決まりを確かめてください'); }
        $lab = trim((string)($_POST['label'] ?? '')); if ($lab === '') { throw new RuntimeException('鍵の名前（どの AI で使うか）を入れてください'); }
        $_SESSION['newkey'] = buyer_key_new($cid, (int)$me['id'], $lab); go('./?p=ai');
    }
    if ($a === 'ai_revoke') {
        db()->prepare('UPDATE buyer_keys SET revoked=? WHERE id=? AND company_id=? AND revoked IS NULL')->execute([now(), (int)$_POST['id'], $cid]);
        flash('鍵を止めました。この鍵では、もう何もできません。'); go('./?p=ai');
    }
    if ($a === 'ai_decide') {
        $no = (string)($_POST['no'] ?? ''); $yes = ($_POST['to'] ?? '') === 'yes';
        $ono = buyer_decide($cid, $me, $no, $yes, trim((string)($_POST['memo'] ?? '')));
        flash($yes ? '承認しました。商社に申し込みました（' . $ono . '）。商社が受注済にすると成立します。' : '見送りにしました。商社には送っていません。'); go('./?p=ai_req&no=' . rawurlencode($no));
    }
    if ($a === 'approver') {
        $to = empty($_POST['on']) ? 0 : 1; $id = (int)$_POST['id'];
        if (!$to) { $st = db()->prepare('SELECT COUNT(*) FROM users WHERE company_id=? AND approver=1 AND active=1 AND id<>?'); $st->execute([$cid, $id]); if (!$st->fetchColumn()) { throw new RuntimeException('承認する人は、1人は残してください'); } }
        db()->prepare('UPDATE users SET approver=? WHERE id=? AND company_id=?')->execute([$to, $id, $cid]);
        flash('承認する人を変えました。'); go('./?p=members');
    }
}
function buyer_page_request(array $me, array $nav): void
{
    $cid = (int)$me['company_id'];
    try { $q = buyer_request($cid, (string)($_GET['no'] ?? '')); } catch (RuntimeException $e) { http_response_code(404); page_head('見つかりません', ['nav' => $nav]); echo '<h1>申し込みが見つかりません</h1>'; page_foot(); return; }
    $st = db()->prepare('SELECT k.label, u.name FROM buyer_keys k JOIN users u ON u.id=k.user_id WHERE k.id=?'); $st->execute([$q['key_id']]); $k = one_row($st);
    page_head('AI の申し込み ' . $q['no'] . '｜' . cfg('site'), ['nav' => $nav]);
    echo '<p><a href="./?p=ai">← AI の窓口</a></p><h1>AI の申し込み ' . h($q['no']) . ' <span class="st st-' . ($q['state'] === 'held' ? 'requested' : ($q['state'] === 'ordered' ? 'accepted' : 'done')) . '">' . h(REQ_STATE[$q['state']]) . '</span></h1>';
    if ($q['state'] === 'held') { echo '<div class="flash ng">まだ商社には届いていません。寸法・すきま・材質と数を見て、決めてください。</div>'; }
    $why = $q['reasons'] ? json_decode($q['reasons'], true) : [];
    if ($why) { echo '<div class="card"><b>承認が要る理由</b><ul style="margin:4px 0 0;padding-left:1.2em">'; foreach ($why as $w) { echo '<li>' . h($w) . '</li>'; } echo '</ul></div>'; }
    echo buyer_lines_table(json_decode($q['lines'], true));
    $sh = db()->prepare('SELECT * FROM shipto WHERE id=? AND company_id=?'); $sh->execute([(int)$q['shipto_id'], $cid]); $s = one_row($sh);
    echo '<div class="card">AI（鍵の名前） <b>' . h($k['label']) . '</b>／注文者 ' . h($k['name']) . '<br>見積 ' . h($q['created']) . '／申し込み ' . h($q['sent'] ?: '—') . '<br>出荷先 ' . h($s ? $s['name'] . '（' . $s['addr'] . '）' : '—') . '<br>希望納期 ' . h($q['want_date'] ?: '—') . '／御社の注文番号 ' . h($q['customer_po'] ?: '—')
       . '<br>AI が書いた備考 ' . h($q['note'] ?: '—') . ($q['decided'] ? '<br>決めた人 ' . h($q['decided_by']) . '（' . h($q['decided']) . '） ' . h($q['memo']) : '')
       . ($q['order_id'] ? '<br><a href="./?p=view&id=' . (int)$q['order_id'] . '">商社に入った注文を見る</a>' : '') . '</div>';
    if ($q['state'] === 'held') {
        echo empty($me['approver']) ? '<p class="note">承認できるのは「承認する人」です（会社の人の画面で決めます）。</p>'
            : '<form method="post" class="card">' . csrf_field() . '<input type="hidden" name="a" value="ai_decide"><input type="hidden" name="no" value="' . h($q['no']) . '"><label for="memo">ひとこと（任意・AI にも見える）</label><input id="memo" name="memo" maxlength="200">'
            . '<p class="row" style="margin-top:12px"><button class="btn" name="to" value="yes">承認して商社に申し込む</button><button class="btn ghost" name="to" value="no">見送る</button></p></form>';
    }
    page_foot();
}
function buyer_page(array $me, array $nav): void
{
    $cid = (int)$me['company_id']; $r = buyer_rule($cid); $ap = !empty($me['approver']); $url = base_url() . 'kwo_buyer.php';
    page_head('AI の窓口｜' . cfg('site'), ['nav' => $nav]);
    echo '<h1>AI の窓口</h1><p class="note">御社の AI が、御社の価格で部品を探し、見積を取り、注文を申し込めます。成立するのは、商社が「受注済」にしたときです。</p>';
    if (!$r['opened'] || $me['company_status'] !== 'active') { echo '<div class="card">商社がまだこの窓口を開けていません。使いたいときは、商社の担当者に伝えてください。</div>'; page_foot(); return; }
    $new = $_SESSION['newkey'] ?? ''; unset($_SESSION['newkey']);
    if ($new) {
        echo '<div class="flash ok"><b>新しい鍵です。この画面を離れると、もう出せません。</b><br><code class="key">' . h($new) . '</code><br>Claude Code なら、次の1行で使えます。<br><code class="key">claude mcp add --transport http parts ' . h($url) . ' --header "X-KWO-Key: ' . h($new) . '"</code></div>';
    }
    if (!$r['agreed_at']) {
        echo '<div class="card"><h2 style="margin-top:0">はじめに、決まりを確かめる</h2><p>' . nl2br(h(buyer_terms())) . '</p>' . ($ap ? '<form method="post">' . csrf_field() . '<input type="hidden" name="a" value="ai_agree"><label class="ck"><input type="checkbox" name="agree" value="1"> 会社として、この決まりで使います</label><p><button class="btn">AI の窓口を使う</button></p></form>' : '<p class="note">「承認する人」が確かめると使えます。</p>') . '</div>';
        page_foot(); return;
    }
    $st = db()->prepare("SELECT * FROM buyer_requests WHERE company_id=? AND state<>'quoted' AND state<>'expired' ORDER BY state='held' DESC, id DESC LIMIT 30"); $st->execute([$cid]); $rs = $st->fetchAll();
    $n = count(array_filter($rs, fn($x) => $x['state'] === 'held'));
    echo '<h2>AI の申し込み' . ($n ? '（承認待ち ' . $n . '件）' : '') . '</h2><div class="card tw"><table><tr><th>番号</th><th>申し込み</th><th>状態</th><th>中身</th><th class="n">合計（税抜）</th></tr>';
    foreach ($rs as $q) {
        $ls = json_decode($q['lines'], true);
        echo '<tr><td><a href="./?p=ai_req&no=' . h($q['no']) . '">' . h($q['no']) . '</a></td><td>' . h($q['sent']) . '</td><td><span class="st st-' . ($q['state'] === 'held' ? 'requested' : ($q['state'] === 'ordered' ? 'accepted' : 'done')) . '">' . h(REQ_STATE[$q['state']]) . '</span></td><td>' . h(implode('、', array_map(fn($l) => $l['code'] . '×' . $l['qty'], array_slice($ls, 0, 3)))) . (count($ls) > 3 ? ' ほか' : '') . '</td><td class="n">' . yen($q['total']) . '</td></tr>';
    }
    echo ($rs ? '' : '<tr><td colspan="5" class="note">まだありません。</td></tr>') . '</table></div>';
    $dis = $ap ? '' : ' disabled';
    echo '<h2>AI に任せる範囲</h2><form method="post" class="card">' . csrf_field() . '<input type="hidden" name="a" value="ai_rules"><label class="ck"><input type="checkbox" name="always_ok" value="1"' . ($r['always_ok'] ? ' checked' : '') . $dis . '> AI の申し込みは、すべて人が承認する</label>'
       . '<p class="note">外すと、下の範囲の中の申し込みは、人の承認なしで商社に届きます（それでも成立は商社が受けたとき）。</p>'
       . '<div class="grid2"><div><label for="per_order">1回の上限（円・税抜）</label><input id="per_order" name="per_order" inputmode="numeric" value="' . (int)$r['per_order'] . '"' . $dis . '></div><div><label for="per_month">1か月の上限（円・税抜）</label><input id="per_month" name="per_month" inputmode="numeric" value="' . (int)$r['per_month'] . '"' . $dis . '></div></div>'
       . '<label class="ck"><input type="checkbox" name="first_ok" value="1"' . ($r['first_ok'] ? ' checked' : '') . $dis . '> はじめて注文する品番は、人が承認する</label>'
       . '<label for="codes">AI が申し込める品番（1行に1つ。* が使えます。空ならすべて）</label><textarea id="codes" name="codes" rows="3" placeholder="6204*"' . $dis . '>' . h($r['codes']) . '</textarea>'
       . '<p class="note">上限を超えたとき・これまでの最大の3倍を超える数・同じ中身の申し込み・代わりの品番は、いつも承認待ちになります。</p>' . ($ap ? '<button class="btn">保存</button>' : '') . '</form>';
    $st = db()->prepare('SELECT k.*, u.name FROM buyer_keys k JOIN users u ON u.id=k.user_id WHERE k.company_id=? ORDER BY k.revoked IS NOT NULL, k.id DESC'); $st->execute([$cid]);
    echo '<h2>鍵</h2><div class="card tw"><table><tr><th>名前</th><th>注文者</th><th>作った日</th><th>最後に使った</th><th></th></tr>';
    foreach ($st as $k) {
        echo '<tr><td>' . h($k['label']) . '</td><td>' . h($k['name']) . '</td><td>' . h(substr($k['created'], 0, 10)) . '</td><td>' . h($k['last_used'] ?: '—') . '</td><td>' . ($k['revoked'] ? '止めた（' . h(substr($k['revoked'], 0, 10)) . '）' : ($ap ? '<form method="post" onsubmit="return confirm(\'この鍵を止めますか？\')">' . csrf_field() . '<input type="hidden" name="a" value="ai_revoke"><input type="hidden" name="id" value="' . (int)$k['id'] . '"><button class="btn ghost sm">止める</button></form>' : '使える')) . '</td></tr>';
    }
    echo '</table></div>' . ($ap ? '<form method="post" class="card row">' . csrf_field() . '<input type="hidden" name="a" value="ai_key"><input name="label" placeholder="どの AI で使うか（例：購買課の Claude）" aria-label="鍵の名前" maxlength="40" style="max-width:320px"><button class="btn ghost sm">鍵を作る</button></form>' : '');
    if (cfg('demo') && cfg('demo_set') === 'parts') { echo '<div class="card"><b>御社の AI から、このデモを試す</b><p class="note">見本の鍵 <code>' . h(DEMO_BUYER_KEY) . '</code> で、本当に動きます（データは1日で消えます）。社名や人の名前などは入れないでください。</p><code class="key">claude mcp add --transport http parts ' . h($url) . ' --header "X-KWO-Key: ' . h(DEMO_BUYER_KEY) . '"</code></div>'; }
    $st = db()->prepare('SELECT l.*, k.label FROM buyer_log l JOIN buyer_keys k ON k.id=l.key_id WHERE l.company_id=? ORDER BY l.id DESC LIMIT 50'); $st->execute([$cid]);
    echo '<h2>AI がしたことの記録</h2>' . buyer_log_table($st->fetchAll());
    page_foot();
}

/* ---------------- デモ（機械部品の商社） ---------------- */
const DEMO_BUYER_KEY = 'kwob_demo_parts_2026';
/** 品番・寸法は、深溝玉軸受などの呼び番号の付け方にならった見本。メーカー名と価格は架空 */
function seed_parts(PDO $p): void
{
    $p->exec("INSERT OR REPLACE INTO meta VALUES('seeded','" . now() . "')");
    $M = '見本ベアリング工業'; $S = '高炭素クロム軸受鋼'; $items = [];
    foreach ([['6202', '15×35×11', 420], ['6203', '17×40×12', 460], ['6204', '20×47×14', 520], ['6205', '25×52×15', 580], ['6206', '30×62×16', 760], ['6304', '20×52×15', 690]] as [$b, $d, $y]) {
        foreach ([['ZZ', '両側シールド（鉄板・非接触）', '普通', 0], ['ZZC3', '両側シールド（鉄板・非接触）', 'C3', 40], ['LLU', '両側シール（ゴム・接触）', '普通', 80], ['LLUC3', '両側シール（ゴム・接触）', 'C3', 130]] as [$s, $n, $c, $add]) {
            $items[] = [$b . $s, '深溝玉軸受 ' . $b, '個', $y + $add, $M, '内径×外径×幅 ' . $d . ' mm', $c, $S, $n, $s === 'ZZ' ? $b . 'LLU' : ''];
        }
    }
    $items[] = ['SUS6204ZZ', '深溝玉軸受 6204（ステンレス）', '個', 1980, $M, '内径×外径×幅 20×47×14 mm', '普通', 'ステンレス鋼', '両側シールド（鉄板・非接触）', ''];
    foreach ([['A', 36], ['A', 40], ['B', 40], ['B', 45]] as [$t, $l]) { $items[] = ["VB-$t-$l", "Vベルト {$t}形 {$l}インチ", '本', ($t === 'A' ? 640 : 980) + $l * 4, '見本ベルト', "呼び長さ {$l} インチ・{$t}形", '', 'クロロプレンゴム', '', '']; }
    foreach ([['TC 20 35 7', '軸径×外径×幅 20×35×7 mm', 210], ['TC 20 35 8', '軸径×外径×幅 20×35×8 mm', 220], ['TC 25 40 7', '軸径×外径×幅 25×40×7 mm', 240]] as [$c, $d, $y]) {
        $items[] = [$c, 'オイルシール TC形', '個', $y, '見本シール', $d, '', 'ニトリルゴム（NBR）', 'ばね入り・ちりよけ付き', '']; $items[] = [$c . ' FKM', 'オイルシール TC形（耐熱）', '個', $y * 5, '見本シール', $d, '', 'ふっ素ゴム（FKM）', 'ばね入り・ちりよけ付き', ''];
    }
    $items[] = ['UCP205', 'ピロー形ユニット 205', '個', 1850, $M, '軸径 25 mm', '', '鋳鉄（軸受箱）', '止めねじ式', ''];
    $items[] = ['UCF205', '角フランジ形ユニット 205', '個', 2100, $M, '軸径 25 mm', '', '鋳鉄（軸受箱）', '止めねじ式', ''];
    $items[] = ['CPL-40-14-20', 'カップリング 外径40', '個', null, '見本カップリング', '外径 40 mm・軸穴 14×20 mm', '', 'アルミ合金', '軸穴は指定加工（価格は問い合わせ）', ''];
    $st = $p->prepare('INSERT INTO products(code,name,unit,price,maker,dims,clearance,material,spec_note,alt) VALUES(?,?,?,?,?,?,?,?,?,?)');
    foreach ($items as $i) { $st->execute($i); }
    $co = $p->prepare("INSERT INTO companies(code,name,tel,status,invite_code,created,approved) VALUES(?,?,?,'active',?,?,?)");
    $us = $p->prepare('INSERT INTO users(company_id,email,pass_hash,name,verified,created,approver) VALUES(?,?,?,?,1,?,?)');
    $co->execute(['C0001', '株式会社みなと精機', '052-000-1234', 'MINATO24', now(), now()]); $cid = (int)$p->lastInsertId();
    $us->execute([$cid, 'demo@example.com', password_hash('demo2026', PASSWORD_DEFAULT), '佐藤 花子', now(), 1]); $uid = (int)$p->lastInsertId();
    foreach ([['6204ZZ', 470], ['6204ZZC3', 505], ['6205ZZ', 525], ['VB-A-40', 720]] as $x) { $p->prepare('INSERT INTO prices VALUES(?,?,?)')->execute([$cid, $x[0], $x[1]]); }
    $sh = $p->prepare('INSERT INTO shipto(company_id,label,name,zip,addr,tel,is_default) VALUES(?,?,?,?,?,?,?)');
    $sh->execute([$cid, '本社工場', '株式会社みなと精機 本社工場 保全課', '455-0000', '愛知県名古屋市港区港町1-2-3', '052-000-1234', 1]); $s1 = (int)$p->lastInsertId();
    $sh->execute([$cid, '第二工場', '株式会社みなと精機 第二工場', '455-0001', '愛知県名古屋市港区港町4-5-6', '052-000-1236', 0]);
    $co->execute(['C0002', '有限会社さくら製作所', '052-000-5678', 'SAKURA77', now(), now()]); $c2 = (int)$p->lastInsertId();
    $us->execute([$c2, 'demo2@example.com', password_hash('demo2026', PASSWORD_DEFAULT), '鈴木 一郎', now(), 1]);
    $sh->execute([$c2, '工場', '有限会社さくら製作所', '460-0008', '愛知県名古屋市中区栄9-8-7', '052-000-5678', 1]); $s2 = (int)$p->lastInsertId();
    $o = create_order($cid, $uid, $s1, [['6204ZZ', 10], ['VB-A-40', 4]], '', 'PO-0912', ''); set_status($o, 'accepted', 'admin', ''); set_status($o, 'preparing', 'admin', ''); set_status($o, 'shipped', 'admin', '', '', ['carrier' => 'ヤマト運輸']); set_status($o, 'done', 'admin', '');
    $p->prepare('UPDATE orders SET created=? WHERE id=?')->execute([date('Y-m-d H:i:s', time() - 40 * 86400), $o]);
    create_order($c2, $uid + 1, $s2, [['6206ZZ', 4]], '', '', '');
    buyer_rule($cid); buyer_rule($c2);
    $p->prepare("UPDATE buyer_rules SET opened=1, opened_at=?, agreed_at=?, agreed_by='佐藤 花子', always_ok=0, credit_limit=300000, ar_balance=42000, ar_date=? WHERE company_id=?")->execute([now(), now(), date('Y-m-d'), $cid]);
    buyer_key_new($cid, $uid, '保全課の AI（見本）', DEMO_BUYER_KEY);
    $b = buyer_auth(DEMO_BUYER_KEY);
    foreach ([['parts_search', ['q' => '6204 C3']], ['quote', [['code' => '6204ZZ', 'qty' => 10]]], ['quote', [['code' => '6204ZZC3', 'qty' => 20], ['code' => 'TC 20 35 7', 'qty' => 10]]]] as $x) {
        if ($x[0] === 'parts_search') { [$_, $s] = buyer_call($b, $x[0], $x[1]); buyer_log($b, $x[0], $x[1], true, $s); continue; }
        [$q, $s] = buyer_call($b, 'parts_quote', ['lines' => $x[1]]); buyer_log($b, 'parts_quote', ['lines' => $x[1]], true, $s);
        $ar = ['quote_no' => $q['quote_no'], 'note' => '3号機コンベヤの交換用']; [$_, $s] = buyer_call($b, 'parts_submit', $ar); buyer_log($b, 'parts_submit', $ar, true, $s);
    }
    unset($_SESSION['flash']);
}
