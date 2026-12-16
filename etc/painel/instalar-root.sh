#!/bin/bash
# Parte do painel (PC Xubuntu) que precisa de sudo — Prefeitura de Pereira Barreto.
set -euo pipefail
CA="$(dirname "$0")/pmpb-sga-root.crt"   # CA raiz do Caddy (copiar da VM; não versionada)

echo "1/4 Firefox (snap)..."
snap list firefox >/dev/null 2>&1 || snap install firefox

echo "2/4 CA interna do SGA (sistema e Firefox)..."
install -m644 "$CA" /usr/local/share/ca-certificates/pmpb-sga-root.crt
update-ca-certificates >/dev/null
mkdir -p /etc/firefox/policies
install -m644 "$CA" /etc/firefox/policies/pmpb-sga-root.crt
cat > /etc/firefox/policies/policies.json <<'JSON'
{
  "policies": {
    "Certificates": {
      "ImportEnterpriseRoots": true,
      "Install": ["/etc/firefox/policies/pmpb-sga-root.crt"]
    },
    "DisableTelemetry": true,
    "DisableFirefoxStudies": true,
    "DisablePocket": true,
    "DontCheckDefaultBrowser": true,
    "OverrideFirstRunPage": "",
    "OverridePostUpdatePage": "",
    "PasswordManagerEnabled": false,
    "UserMessaging": {
      "ExtensionRecommendations": false,
      "FeatureRecommendations": false,
      "UrlbarInterventions": false,
      "SkipOnboarding": true,
      "MoreFromMozilla": false
    }
  }
}
JSON

echo "3/4 Login automático (prefeitura, Xubuntu)..."
cat > /etc/lightdm/lightdm.conf.d/50-painel-autologin.conf <<'CONF'
[Seat:*]
autologin-user=prefeitura
autologin-user-timeout=0
autologin-session=xubuntu
CONF
groupadd -f autologin
gpasswd -a prefeitura autologin >/dev/null

echo "4/4 Nunca suspender..."
systemctl mask sleep.target suspend.target hibernate.target hybrid-sleep.target >/dev/null 2>&1

echo "OK: Firefox, CA, login automático e suspensão desligada."
