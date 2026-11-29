
#!/usr/bin/env bash
set -Eeuo pipefail

API_URL="https://mgeb.lat/player_api.php"
USER="${REELS_USER:-Feljo}"
PASS="${REELS_PASS:-}"

OUT="apk/r.json"
TMP="apk/r.json.tmp"

mkdir -p apk

echo "Baixando catálogo de Reels..."
echo "Servidor: https://mgeb.lat"

if [[ -z "$PASS" ]]; then
    echo "ERRO: Secret REELS_PASS não configurado."
    exit 1
fi

rm -f "$TMP"

HTTP_CODE=""

if ! HTTP_CODE=$(curl --silent --show-error --location --compressed --retry 3 --retry-delay 5 --retry-connrefused --connect-timeout 30 --max-time 900 --get --data-urlencode "username=${USER}" --data-urlencode "password=${PASS}" --data-urlencode "action=get_reels" --user-agent "Mozilla/5.0" --output "$TMP" --write-out "%{http_code}" "$API_URL"); then
    echo "ERRO: Falha na conexão com a API."
    rm -f "$TMP"
    exit 1
fi

echo "Código HTTP: $HTTP_CODE"

if [[ "$HTTP_CODE" != "200" ]]; then
    echo "ERRO: HTTP $HTTP_CODE"
    head -c 500 "$TMP" 2>/dev/null || true
    rm -f "$TMP"
    exit 1
fi

if [[ ! -s "$TMP" ]]; then
    echo "ERRO: Resposta vazia."
    rm -f "$TMP"
    exit 1
fi

if ! jq -e 'type == "array"' "$TMP" >/dev/null 2>&1; then
    echo "ERRO: Resposta não é um array JSON válido."
    head -c 500 "$TMP"
    rm -f "$TMP"
    exit 1
fi

TOTAL=$(jq 'length' "$TMP")

if [[ "$TOTAL" -eq 0 ]]; then
    echo "ERRO: A API retornou zero Reels. Catálogo anterior preservado."
    rm -f "$TMP"
    exit 1
fi

mv "$TMP" "$OUT"

echo "================================"
echo "DOWNLOAD CONCLUÍDO!"
echo "Arquivo: $OUT"
echo "Total de Reels: $TOTAL"
echo "================================"
