# Painel de senhas na TV (PC Xubuntu) — Prefeitura de Pereira Barreto

PC `painel` (Xubuntu 26.10, X11/xfce, Wi-Fi, login automático do usuário
`prefeitura`) ligado na TV Philco pela HDMI. Abre o painel TRIBUTOS
(`https://192.168.15.130/painel/01a27a2d-9617-780e-9e2f-b890ac380494`) no Firefox
em quiosque. Vídeo (YouTube/local/misto) e voz das senhas são configurados no
admin do SGA (Painéis), não na URL.

| Arquivo | Vai para |
|---|---|
| `painel-sga` | `~/.local/bin/painel-sga` (laço que reabre o Firefox `--kiosk`) |
| `painel-sga.desktop` | `~/.config/autostart/` |
| `user.js` | `~/snap/firefox/common/painel-perfil/user.js` (som sem clique, sem avisos) |
| `painel-tela` | `~/.local/bin/painel-tela` (off: fecha o painel e desliga a saída HDMI com xrandr; on: religa) |
| `cron.txt` | reinício seg–sex 6h30 e painel desligado 17h10 |
| `instalar-root.sh` | rodar com sudo: Firefox (snap), CA do SGA (sistema e política do Firefox), login automático, sem suspensão |

Também, sem sudo: tema de cursor invisível em `~/.local/share/icons/invisivel`,
autostart de update-notifier/screensaver/light-locker etc. escondidos
(`Hidden=true` em `~/.config/autostart`), xfce4-power-manager sem apagar a tela
e xfce4-notifyd em "não perturbe".

Reabrir o navegador: `pkill -o firefox` (o laço reabre).

DPMS (`xset dpms force off`) não serve neste PC: o gerenciador de energia do Xfce religa
o monitor em segundos. Por isso o `painel-tela off` desliga a saída com `xrandr`.

Volume: saída HDMI da TV (Philco) em 80% e Firefox em 100%
(`wpctl set-volume @DEFAULT_AUDIO_SINK@ 0.80`). O WirePlumber guarda o valor em
`~/.local/state/wireplumber/default-routes`, então vale depois do reinício.
Legendas automáticas do YouTube ficam ligadas (decisão de 17/12/2026).

Vídeo atual (17/12/2026): canal da Jovem Pan News (`UCP391YRAjSOdM_bwievgaZA`)
no campo YouTube do admin. Para canal, o servidor descobre a live no ar
(`YoutubeLiveService`, rota `/painel/{id}/live`) e o painel toca pelo ID do
vídeo; o embed `live_stream?channel=` do YouTube não tocava. Sem live, toca os
vídeos locais e volta sozinho quando a live começa.
