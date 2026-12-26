<?php
/**
 * Kurage Web Order — MCP サーバー（手元の PC に置くブリッジ・1ファイル・依存ライブラリなし・2026-12-03）。
 *
 * サーバーに置いた Kurage Web Order の kwo_api.php を、HTTPS 越しに Claude Code / Claude Desktop / Codex などの AI につなぐ。
 * 手元の PC に受注のデータベースを置く必要はない。範囲の判定はサーバー側（kwo_lib.php の ai_call）が行う。
 *
 * サーバー側の準備: kwo_config.php に合言葉を入れる（空なら窓口は閉じている）
 *   'api_token' => '（推測されない長い文字列。php -r "echo bin2hex(random_bytes(32));" で作る）',
 *   読むだけにしたいときは 'api_readonly' => true
 *
 * 手元の PC での登録（Claude Code）:
 *   claude mcp add kweborder \
 *     -e KWO_URL=https://example.co.jp/order/kwo_api.php \
 *     -e KWO_TOKEN=（サーバーに入れた合言葉） \
 *     -- php /path/to/kwo_mcp.php
 *
 * Claude Desktop（claude_desktop_config.json）:
 *   {"mcpServers":{"kweborder":{"command":"php","args":["/path/to/kwo_mcp.php"],
 *     "env":{"KWO_URL":"https://example.co.jp/order/kwo_api.php","KWO_TOKEN":"..."}}}}
 *
 * 手元でも書き込みを止めたいとき: KWO_MCP_READONLY=1（状態を進める・出荷の情報を入れる道具を出さない）
 * AI の名前を記録に残したいとき: KWO_AGENT=Claude（既定は「AI」）
 *
 * プロトコル: MCP stdio transport（JSON-RPC 2.0・1行1メッセージ）。
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$URL = getenv('KWO_URL') ?: '';
$TOKEN = getenv('KWO_TOKEN') ?: '';
$READONLY = getenv('KWO_MCP_READONLY') === '1';
$AGENT = getenv('KWO_AGENT') ?: 'AI';

if ($URL === '' || $TOKEN === '') {
    fwrite(STDERR, "KWO_URL と KWO_TOKEN を環境変数で渡してください。\n例: claude mcp add kweborder -e KWO_URL=https://example.co.jp/order/kwo_api.php -e KWO_TOKEN=xxxx -- php " . __FILE__ . "\n");
    exit(1);
}
if (stripos($URL, 'https://') !== 0 && stripos($URL, 'http://127.0.0.1') !== 0 && stripos($URL, 'http://localhost') !== 0) {
    fwrite(STDERR, "KWO_URL は https:// で指定してください（合言葉が平文で流れるため）。\n");
    exit(1);
}

function kwo_api(string $cmd, array $args): array
{
    $ch = curl_init($GLOBALS['URL']);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['cmd' => $cmd, 'args' => $args, 'agent' => $GLOBALS['AGENT']], JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-KWO-Token: ' . $GLOBALS['TOKEN']],
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_FOLLOWLOCATION => false,
    ]);
    $body = curl_exec($ch); $err = curl_error($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($body === false) { return [false, 'サーバーにつながりません: ' . $err]; }
    $j = json_decode((string)$body, true);
    if (!is_array($j)) { return [false, 'API の応答が JSON ではありません（HTTP ' . $code . '）。KWO_URL が kwo_api.php を指しているか確かめてください。']; }
    if (empty($j['ok'])) { return [false, (string)($j['error'] ?? 'エラー（HTTP ' . $code . '）')]; }
    return [true, json_encode($j['result'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)];
}

$S = fn(array $props, array $req = []) => ['type' => 'object', 'properties' => $props ?: new stdClass(), 'required' => $req];
$str = fn(string $d) => ['type' => 'string', 'description' => $d];
$STATUS = 'requested（注文受付）・accepted（受注済）・preparing（出荷手配中）・shipped（出荷済）・done（完了）・cancelled（キャンセル）・declined（お断り）';
$TOOLS = [
    ['name' => 'kwo_orders', 'description' => '受注を探す。新しい順。状態・取引先・期間・番号で絞れる。状態ごとの件数も返す。朝はまず status=requested（注文受付）を見るとよい。',
     'inputSchema' => $S(['status' => $str('状態（任意）: ' . $STATUS), 'company' => $str('取引先名の一部か取引先コード（任意）'), 'from' => $str('注文日のはじめ YYYY-MM-DD（任意）'),
                          'to' => $str('注文日のおわり YYYY-MM-DD（任意）'), 'q' => $str('受注番号・得意先の注文番号・出荷先名の一部（任意）'), 'limit' => ['type' => 'integer', 'description' => '件数の上限（既定50・最大200）']])],
    ['name' => 'kwo_order', 'description' => '受注番号で1件の注文を見る。明細・単価の出どころ・出荷先・状態の記録・次に進められる状態（next）を返す。customer_entered_price が true なら取引先が単価を入れた行があるので、受注済にする前に人に確かめること。',
     'inputSchema' => $S(['no' => $str('受注番号（例 261203-AB12C）')], ['no'])],
    ['name' => 'kwo_companies', 'description' => '取引先の一覧（コード・名前・状態・注文数）。', 'inputSchema' => $S([])],
    ['name' => 'kwo_products', 'description' => '商品（品番・品名・単位・標準単価）を探す。', 'inputSchema' => $S(['q' => $str('品番か品名の一部（任意）')])],
];
$WRITE = [
    ['name' => 'kwo_set_status', 'description' => '注文の状態を進める。進められる先は kwo_order の next のとおり（注文受付→受注済・お断り・キャンセル、受注済→出荷手配中・キャンセル、出荷手配中→出荷済・キャンセル、出荷済→完了）。取引先にメールが届くので、実行する前に必ず利用者に確かめること。',
     'inputSchema' => $S(['no' => $str('受注番号'), 'to' => $str('進める先: ' . $STATUS), 'memo' => $str('記録に残すメモ（任意・取引先にも見える）'),
                          'ship_date' => $str('出荷予定日 YYYY-MM-DD（任意）'), 'carrier' => $str('運送会社（任意）'), 'tracking' => $str('送り状番号（任意）')], ['no', 'to'])],
    ['name' => 'kwo_set_ship', 'description' => '状態を変えずに、出荷予定日・運送会社・送り状番号を入れる（受注済から）。メールは送らない。空の項目は変えない。',
     'inputSchema' => $S(['no' => $str('受注番号'), 'ship_date' => $str('出荷予定日 YYYY-MM-DD（任意）'), 'carrier' => $str('運送会社（任意）'), 'tracking' => $str('送り状番号（任意）')], ['no'])],
    ['name' => 'kwo_create_order', 'description' => 'FAX や電話で届いた注文を、取引先コードと明細から「注文受付」の状態で登録する（受注済にはしない。受けるかは人が kwo_set_status で決める）。単価は得意先別の価格→標準単価の順で決まり、無い品番だけ price を使う。price_needs_check が true なら単価を人に確かめること。取引先にメールは届かない。',
     'inputSchema' => $S(['company' => $str('取引先コード（管理画面の「取引先」で付けたコード）'),
                          'lines' => ['type' => 'array', 'description' => '明細 [{"code":"品番","qty":数量,"price":単価（任意）}]', 'items' => ['type' => 'object']],
                          'ship_to' => $str('出荷先（任意）。空なら取引先の既定の出荷先。書くなら1行目に宛名、続けて〒・住所・TEL'),
                          'want' => $str('希望納期 YYYY-MM-DD（任意）'), 'po' => $str('得意先の注文番号（任意）'), 'note' => $str('備考（任意）'),
                          'source' => $str('届いた方法: fax・tel・mail・other（既定 fax）'), 'entered_by' => $str('確かめて登録した人の名前（任意・記録に残る）')], ['company', 'lines'])],
];
if (!$READONLY) { $TOOLS = array_merge($TOOLS, $WRITE); }
$MAP = ['kwo_orders' => 'orders', 'kwo_order' => 'order', 'kwo_companies' => 'companies', 'kwo_products' => 'products', 'kwo_set_status' => 'set_status', 'kwo_set_ship' => 'set_ship', 'kwo_create_order' => 'create_order'];

function reply($id, array $result): void { fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], JSON_UNESCAPED_UNICODE) . "\n"); fflush(STDOUT); }
function reply_err($id, int $code, string $msg): void { fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $msg]], JSON_UNESCAPED_UNICODE) . "\n"); fflush(STDOUT); }

while (($line = fgets(STDIN)) !== false) {
    $line = trim($line);
    if ($line === '') { continue; }
    $m = json_decode($line, true);
    if (!is_array($m)) { reply_err(null, -32700, 'Parse error'); continue; }
    $id = $m['id'] ?? null;
    $method = (string)($m['method'] ?? '');
    if ($id === null) { continue; }   // 通知（notifications/initialized など）には返事をしない
    switch ($method) {
        case 'initialize':
            reply($id, ['protocolVersion' => (string)($m['params']['protocolVersion'] ?? '2025-06-18'), 'capabilities' => ['tools' => new stdClass()],
                'serverInfo' => ['name' => 'kweborder', 'version' => '1.0.0'],
                'instructions' => 'Kurage Web Order（BtoB の WEB 受注）の受注を探し、見て、状態を進める窓口です。注文を消す・金額や明細を変えることはできません。状態を進めると取引先にメールが届くので、実行前に利用者に確かめてください。操作はすべてサーバーの「AIの操作記録」に残ります。']);
            break;
        case 'ping': reply($id, []); break;
        case 'tools/list': reply($id, ['tools' => $TOOLS]); break;
        case 'tools/call':
            $name = (string)($m['params']['name'] ?? '');
            $args = (array)($m['params']['arguments'] ?? []);
            if (!isset($MAP[$name]) || ($READONLY && in_array($name, ['kwo_set_status', 'kwo_set_ship', 'kwo_create_order'], true))) {
                reply($id, ['content' => [['type' => 'text', 'text' => 'この道具は使えません: ' . $name]], 'isError' => true]); break;
            }
            [$ok, $text] = kwo_api($MAP[$name], $args);
            reply($id, ['content' => [['type' => 'text', 'text' => $text]], 'isError' => !$ok]);
            break;
        default: reply_err($id, -32601, 'Method not found: ' . $method);
    }
}
