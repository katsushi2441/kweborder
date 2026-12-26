<?php
/**
 * Kurage Web Order — AI（MCP）からの窓口（JSON API・2026-12-03）。
 *
 * 手元の PC の kwo_mcp.php（MCP のブリッジ）が、ここを HTTPS で呼ぶ。
 * 合言葉は kwo_config.php の api_token。空なら窓口は閉じている（404 を返す）。
 * 呼び方: POST kwo_api.php  ヘッダ X-KWO-Token: <api_token>  本文 JSON {"cmd":"orders","args":{...},"agent":"Claude"}
 * できること（ai_call）: orders・order・set_status・set_ship・create_order（注文受付で登録・2026-12-27）・companies・products。注文を消す・金額や明細を変える操作は無い。
 * 呼び出しは成否にかかわらず ai_log に残る（管理画面の「AIの操作記録」）。
 */
declare(strict_types=1);
require __DIR__ . '/kwo_lib.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

function api_out(int $code, array $body): void { http_response_code($code); echo json_encode($body, JSON_UNESCAPED_UNICODE); exit; }

$tok = (string)cfg('api_token');
if ($tok === '') { api_out(404, ['ok' => false, 'error' => 'AI の窓口は閉じています（kwo_config.php の api_token が空）']); }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { api_out(405, ['ok' => false, 'error' => 'POST で呼んでください']); }
$sent = (string)($_SERVER['HTTP_X_KWO_TOKEN'] ?? '');
if (too_many('api')) { api_out(429, ['ok' => false, 'error' => '合言葉の間違いが続いたため、15分ほど止めています']); }
if ($sent === '' || !hash_equals($tok, $sent)) { fail('api'); api_out(401, ['ok' => false, 'error' => '合言葉（トークン）が違います']); }

$in = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($in)) { api_out(400, ['ok' => false, 'error' => '本文は JSON で送ってください']); }
$cmd = (string)($in['cmd'] ?? '');
$args = is_array($in['args'] ?? null) ? $in['args'] : [];
$agent = trim((string)($in['agent'] ?? 'AI')) ?: 'AI';
try {
    [$res, $sum] = ai_call($cmd, $args);
    ai_log($agent, $cmd, $args, true, $sum);
    api_out(200, ['ok' => true, 'result' => $res]);
} catch (Throwable $e) {
    $msg = $e instanceof RuntimeException ? $e->getMessage() : '処理できませんでした';
    ai_log($agent, $cmd, $args, false, $msg);
    api_out(400, ['ok' => false, 'error' => $msg]);
}
