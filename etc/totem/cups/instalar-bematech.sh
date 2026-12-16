#!/bin/bash
# Fila da Bematech MP-4200 TH (ESC/POS, USB serial) no totem — Prefeitura de Pereira Barreto.
set -euo pipefail
D="$(dirname "$0")"

echo "1/5 Filtro e PPD..."
install -m755 -o root -g root "$D/pmpb-escpos" /usr/lib/cups/filter/pmpb-escpos
install -Dm644 -o root -g root "$D/Bematech-MP4200TH-SGA.ppd" /usr/share/ppd/pmpb/Bematech-MP4200TH-SGA.ppd

echo "2/5 Regra USB (/dev/bematech)..."
cat > /etc/udev/rules.d/60-bematech.rules <<'RULE'
# Bematech MP-4200 TH (USB serial / CDC ACM): nome fixo e acesso do CUPS (grupo lp)
SUBSYSTEM=="tty", ATTRS{idVendor}=="0b1b", ATTRS{idProduct}=="0003", SYMLINK+="bematech", GROUP="lp", MODE="0660", ENV{ID_MM_DEVICE_IGNORE}="1"
RULE
udevadm control --reload
udevadm trigger --subsystem-match=tty --action=add
usermod -aG lp prefeitura
sleep 2
ls -la /dev/bematech

echo "3/5 Fila Bematech (padrão)..."
lpadmin -x Bematech 2>/dev/null || true
lpadmin -p Bematech -E -v "serial:/dev/bematech?baud=115200+bits=8+parity=none+flow=none" \
    -P /usr/share/ppd/pmpb/Bematech-MP4200TH-SGA.ppd \
    -D "Bematech MP-4200 TH (senhas do totem)" -L "Totem" \
    -o printer-is-shared=false -o printer-error-policy=retry-job
lpadmin -d Bematech
cupsenable Bematech; cupsaccept Bematech

echo "4/5 Chromium usa a impressora padrão do sistema..."
python3 - <<'PY'
import json
p = "/etc/chromium/policies/managed/totem.json"
d = json.load(open(p))
d["PrintPreviewUseSystemDefaultPrinter"] = True
json.dump(d, open(p, "w"), indent=2)
PY

echo "OK: fila Bematech criada e padrão."
