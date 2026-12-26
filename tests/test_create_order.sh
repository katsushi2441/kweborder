#!/bin/bash
# 外から注文を入れる窓口（create_order）と代理入力の画面の試験（2026-12-27）。
# 手元の php -S で、見本のデータの入った写しを動かして確かめる。本番のデータには触らない。
#   bash tests/test_create_order.sh [ポート]
set -euo pipefail
ROOT=$(cd "$(dirname "$0")/.." && pwd)
PORT=${1:-}
if [ -z "$PORT" ]; then L=$(ss -ltn); for p in $(seq 18300 18499); do grep -q ":$p " <<<"$L" || { PORT=$p; break; }; done; fi
W=$(mktemp -d); trap 'kill $PID 2>/dev/null || true; rm -rf "$W"' EXIT
cp -r "$ROOT/public/." "$W/"
cat > "$W/kwo_config.php" <<'PHP'
<?php return ['site'=>'Kurage Web Order','seller'=>'試験商事','admin_user'=>'admin','admin_hash'=>'','admin_pass'=>'testpass',
 'mail_from'=>'o@example.invalid','admin_mail'=>'a@example.invalid','demo'=>true,'public_url'=>'http://127.0.0.1/',
 'api_token'=>'t0ken-for-local-test-only','api_readonly'=>false,'proxy_initial'=>'requested','proxy_require_name'=>true];
PHP
php -S 127.0.0.1:$PORT -t "$W" >/dev/null 2>&1 & PID=$!
sleep 2
N=0; ok(){ if eval "$1"; then N=$((N+1)); else echo "NG: $2"; exit 1; fi; }
api(){ curl -s -H 'Content-Type: application/json' -H 'X-KWO-Token: t0ken-for-local-test-only' -d "$1" http://127.0.0.1:$PORT/kwo_api.php; }
grep -q "Kurage Web Order" <<<"$(curl -sL http://127.0.0.1:$PORT/index.php)" || { echo "NG: 127.0.0.1:$PORT が自分の試験のサーバーではない"; exit 1; }    # 初回で見本のデータが入る

R=$(api '{"cmd":"create_order","args":{"company":"C0001","lines":[{"code":"A-101","qty":3},{"code":"ZZ-999","qty":1,"price":1200}],"po":"FAX-77","source":"fax","entered_by":"山田"},"agent":"test"}')
ok '[[ "$R" == *"\"status\":\"requested\""* ]]' "注文受付で登録される: $R"
ok '[[ "$R" == *"\"price_needs_check\":true"* ]]' "マスタに無い品番は単価要確認: $R"
NO=$(echo "$R" | php -r '$j=json_decode(stream_get_contents(STDIN),true); echo $j["result"]["no"] ?? $j["no"] ?? "";')
ok '[ -n "$NO" ]' "受注番号が返る: $R"
O=$(api "{\"cmd\":\"order\",\"args\":{\"no\":\"$NO\"}}")
ok '[[ "$O" == *"1920"* ]]' "得意先別の価格 640×3 が使われる: $O"
ok '[[ "$O" == *"AI が登録（FAX）・入力 山田"* ]]' "記録に経路と入力した人: $O"
ok '[[ "$O" == *"本社倉庫"* ]]' "出荷先が空なら既定の出荷先: $O"
R=$(api '{"cmd":"create_order","args":{"company":"NOPE","lines":[{"code":"A-101","qty":1}]}}')
ok '[[ "$R" == *"取引先コードが見つかりません"* ]]' "知らない取引先は断る: $R"
R=$(api '{"cmd":"create_order","args":{"company":"C0001","lines":[]}}')
ok '[[ "$R" == *"1行以上"* ]]' "明細が無いと断る: $R"
R=$(curl -s -H 'Content-Type: application/json' -H 'X-KWO-Token: wrong' -d '{"cmd":"create_order","args":{}}' http://127.0.0.1:$PORT/kwo_api.php)
ok '[[ "$R" != *"requested"* ]]' "合言葉が違えば登録できない: $R"

# 読むだけの設定では作れない
sed -i "s/'api_readonly'=>false/'api_readonly'=>true/" "$W/kwo_config.php"
sleep 3   # php の opcache が設定ファイルを読み直すまで待つ
R=$(api '{"cmd":"create_order","args":{"company":"C0001","lines":[{"code":"A-101","qty":1}]}}')
ok '[[ "$R" == *"読むだけ"* ]]' "api_readonly では断る: $R"

# 代理入力の画面: 入力した人の欄・初めの状態が注文受付
C=$W/c.txt
T=$(curl -s -c $C -b $C http://127.0.0.1:$PORT/admin.php | grep -o 'name="csrf" value="[^"]*' | cut -d'"' -f4)
curl -s -c $C -b $C -o /dev/null -d "csrf=$T&a=login&user=admin&pass=testpass" http://127.0.0.1:$PORT/admin.php
H=$(curl -s -b $C "http://127.0.0.1:$PORT/admin.php?p=new&c=1")
ok '[[ "$H" == *"入力した人（必須）"* ]]' "入力した人の欄が出る"
ok '[[ "$H" == *"<select id=\"initial\" name=\"initial\"><option value=\"requested\">"* ]]' "初めの選択が注文受付"
T=$(echo "$H" | grep -o 'name="csrf" value="[^"]*' | head -1 | cut -d'"' -f4)
S=$(curl -s -b $C -o /dev/null -w '%{redirect_url}' -d "csrf=$T&a=proxy_order&company=1&code[]=A-101&qty[]=2&price[]=&shipto=1&source=tel&user=0&want=&po=&note=&initial=requested&entered_by=" http://127.0.0.1:$PORT/admin.php)
H=$(curl -s -b $C "http://127.0.0.1:$PORT/admin.php?p=new&c=1")
ok '[[ "$H" == *"入力した人の名前を入れてください"* ]]' "必須のとき名前が無いと登録しない"
T=$(echo "$H" | grep -o 'name="csrf" value="[^"]*' | head -1 | cut -d'"' -f4)
S=$(curl -s -b $C -o /dev/null -w '%{redirect_url}' -d "csrf=$T&a=proxy_order&company=1&code[]=A-101&qty[]=2&price[]=&shipto=1&source=tel&user=0&want=&po=&note=&initial=requested&entered_by=%E4%BD%90%E8%97%A4" http://127.0.0.1:$PORT/admin.php)
H=$(curl -s -b $C "$S")
ok '[[ "$H" == *"商社が代理入力（電話）・入力 佐藤"* ]]' "代理入力の記録に入力した人: $S"
echo "OK（$N 件）"
