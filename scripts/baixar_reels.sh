
#!/usr/bin/env bash
set -Eeuo pipefail

# CONFIGURAÇÃO DA API
API_URL="https://mgeb.lat/player_api.php"
USER="Feljo"
PASS="22109f3c5de3aa6c"

OUT="apk/r.json"
TMP="apk/r.json.tmp"

mkdir -p apk

echo "Baixando catálogo de Reels..."
echo "Servidor: https://mgeb.lat"

rm -f "$TMP"

HTTP_CODE=$(curl \
    --silent \
    --show-error \
    --location \
    --compressed \
    --retry 3 \
    --retry-delay 5 \
    --connect-timeout 30 \
    --max-time 900 \
    --get \
    --data-urlencode "username=$USER" \
    --data-urlencode "password=$PASS" \
    --data-urlencode "action=get_reels" \
    --user-agent "Mozilla/5.0" \
    --output "$TMP" \
    --write-out "%{http_code}" \
    "$API_URL") || {
        echo "ERRO: Falha na conexão com a API."
        rm -f "$TMP"
        exit 1
    }

echo "Código HTTP: $HTTP_CODE"

if [[ "$HTTP_CODE" != "200" ]]; then
    echo "ERRO HTTP: $HTTP_CODE"
    head -c 500 "$TMP" 2>/dev/null || true
    rm -f "$TMP"
    exit 1
fi

if ! jq -e 'type == "array"' "$TMP" >/dev/null 2>&1; then
    echo "ERRO: JSON inválido ou formato inesperado."
    head -c 500 "$TMP"
    rm -f "$TMP"
    exit 1
fi

TOTAL=$(jq 'length' "$TMP")

if [[ "$TOTAL" -eq 0 ]]; then
    echo "ERRO: Nenhum Reel encontrado."
    rm -f "$TMP"
    exit 1
fi

mv "$TMP" "$OUT"

echo "================================"
echo "DOWNLOAD CONCLUÍDO!"
echo "Arquivo: $OUT"
echo "Total de Reels: $TOTAL"
echo "================================"
