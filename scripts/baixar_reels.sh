
#!/usr/bin/env bash
set -Eeuo pipefail

API_URL="https://mgeb.lat/player_api.php"

USER="${REELS_USER:-}"
PASS="${REELS_PASS:-}"

OUT="apk/r.json"
TMP="${OUT}.tmp"

mkdir -p apk

if [[ -z "$USER" || -z "$PASS" ]]; then
    echo "ERRO: Configure REELS_USER e REELS_PASS."
    exit 1
fi

echo "Baixando catálogo de Reels..."
echo "API: $API_URL"

CURL_ARGS=(
    --silent
    --show-error
    --location
    --compressed
    --retry 3
    --retry-delay 5
    --retry-connrefused
    --connect-timeout 30
    --max-time 900
    --get
    --data-urlencode "username=${USER}"
    --data-urlencode "password=${PASS}"
    --data-urlencode "action=get_reels"
    --output "$TMP"
    --write-out "%{http_code}"
    --user-agent "Mozilla/5.0"
)

if ! HTTP_CODE=$(curl "${CURL_ARGS[@]}" "$API_URL"); then
    echo "ERRO: Não foi possível conectar à API."
    rm -f "$TMP"
    exit 1
fi

echo "Código HTTP retornado: $HTTP_CODE"

if [[ "$HTTP_CODE" != "200" ]]; then
    echo "ERRO: Falha no download (HTTP $HTTP_CODE)."
    head -c 500 "$TMP" 2>/dev/null || true
    rm -f "$TMP"
    exit 1
fi

if [[ ! -s "$TMP" ]]; then
    echo "ERRO: A API retornou um arquivo vazio."
    rm -f "$TMP"
    exit 1
fi

if ! jq -e 'type == "array"' "$TMP" >/dev/null 2>&1; then
    echo "ERRO: A resposta não é um JSON em formato de array."
    head -c 500 "$TMP"
    rm -f "$TMP"
    exit 1
fi

TOTAL=$(jq 'length' "$TMP")

if [[ "$TOTAL" -eq 0 ]]; then
    echo "AVISO: A API retornou zero Reels."
    rm -f "$TMP"
    exit 1
fi

mv "$TMP" "$OUT"

echo "================================"
echo "DOWNLOAD CONCLUÍDO!"
echo "Arquivo: $OUT"
echo "Total de Reels: $TOTAL"
echo "================================"
