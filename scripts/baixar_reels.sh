#!/usr/bin/env bash
set -euo pipefail

# Endpoint de reels. Pode ser substituído pelos Secrets do GitHub.
BASE="${XTREAM_BASE:-https://mgeb.lat}"
USER="${XTREAM_USER:-Feljo}"
PASS="${XTREAM_PASS:-22109f3c5de3aa6c}"

OUT="apk/r.json"
TMP="${OUT}.tmp"

mkdir -p apk
echo "Baixando catálogo de reels de ${BASE}..."

HTTP_CODE=$(curl -sSL --compressed \\
  --retry 3 --retry-delay 5 --retry-connrefused \\
  --connect-timeout 30 --max-time 900 \\
  -H "User-Agent: Mozilla/5.0 (Linux; Android 10) AppleWebKit/537.36 Chrome/120.0.0.0 Mobile Safari/537.36" \\
  -H "Accept: application/json, text/plain, */*" \\
  -G --data-urlencode "username=${USER}" \\
     --data-urlencode "password=${PASS}" \\
     --data-urlencode "action=get_reels" \\
  -w "%{http_code}" \\
  "${BASE%/}/player_api.php" \\
  -o "$TMP" || true)

echo "Código HTTP retornado: ${HTTP_CODE}"

if [ "$HTTP_CODE" != "200" ]; then
  echo "ERRO: Falha no download (HTTP ${HTTP_CODE})."
  head -c 300 "$TMP" 2>/dev/null || true
  rm -f "$TMP"
  exit 1
fi

if [ ! -s "$TMP" ] || ! jq -e 'type == "array" and length > 0' "$TMP" >/dev/null 2>&1; then
  echo "ERRO: JSON de reels inválido ou vazio."
  head -c 300 "$TMP" 2>/dev/null || true
  rm -f "$TMP"
  exit 1
fi

TOTAL=$(jq 'length' "$TMP")
mv "$TMP" "$OUT"
echo "SUCESSO: ${OUT} atualizado (${TOTAL} reels)."
