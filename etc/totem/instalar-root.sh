#!/bin/bash
# Parte do totem (Raspberry) que precisa de sudo — Prefeitura de Pereira Barreto.
set -euo pipefail
export DEBIAN_FRONTEND=noninteractive
CA="$(dirname "$0")/pmpb-sga-root.crt"   # CA raiz do Caddy (copiar da VM; não versionada)

echo "1/5 Instalando Chromium e certutil (demora uns minutos)..."
apt-get update -qq
apt-get install -y -qq chromium libnss3-tools >/dev/null

echo "2/5 CA interna do SGA (sistema e Chromium)..."
install -m644 "$CA" /usr/local/share/ca-certificates/pmpb-sga-root.crt
update-ca-certificates >/dev/null
sudo -u prefeitura mkdir -p /home/prefeitura/.pki/nssdb
[ -f /home/prefeitura/.pki/nssdb/cert9.db ] || sudo -u prefeitura certutil -d sql:/home/prefeitura/.pki/nssdb -N --empty-password
sudo -u prefeitura certutil -d sql:/home/prefeitura/.pki/nssdb -D -n "PMPB SGA Root" 2>/dev/null || true
sudo -u prefeitura certutil -d sql:/home/prefeitura/.pki/nssdb -A -t "C,," -n "PMPB SGA Root" -i "$CA"

echo "3/5 Políticas do Chromium..."
mkdir -p /etc/chromium/policies/managed
cat > /etc/chromium/policies/managed/totem.json <<'JSON'
{
  "TranslateEnabled": false,
  "PasswordManagerEnabled": false,
  "AutofillAddressEnabled": false,
  "AutofillCreditCardEnabled": false,
  "BrowserSignin": 0,
  "SyncDisabled": true,
  "MetricsReportingEnabled": false,
  "DefaultBrowserSettingEnabled": false,
  "PromotionalTabsEnabled": false,
  "BackgroundModeEnabled": false,
  "PromptForDownloadLocation": false,
  "PrintHeaderFooter": false,
  "LocalNetworkAccessAllowedForUrls": ["https://192.168.15.130", "https://filavirtual.pereirabarreto.sp.gov.br"]
}
JSON

echo "4/5 Impressoras de rede fora (cups-browsed)..."
systemctl disable --now cups-browsed >/dev/null 2>&1 || true
for p in $(lpstat -e 2>/dev/null); do lpadmin -x "$p" || true; done

echo "5/5 Tela sem apagar..."
raspi-config nonint do_blanking 1

echo "OK: Chromium, CA, políticas, cups-browsed desligado e tela sem apagar."
