# Totem de autoatendimento (Raspberry Pi) — Prefeitura de Pereira Barreto

Configuração do totem `totem01` (Raspberry Pi 3, Raspberry Pi OS trixie, labwc,
login automático do usuário `prefeitura`). Abre `https://192.168.15.130/totem`
no Chromium em quiosque e imprime as senhas na Bematech MP-4200 TH.

| Arquivo | Vai para |
|---|---|
| `totem-sga` | `~/.local/bin/totem-sga` (Chromium `--kiosk --kiosk-printing`) |
| `totem-impressao` | `~/.local/bin/totem-impressao` (imprime a senha direto no CUPS, sem a janela do Chromium) |
| `totem-tela` | `~/.local/bin/totem-tela` (liga/desliga a tela por DPMS, `wlopm`) |
| `labwc/autostart`, `labwc/environment`, `labwc/rc.xml` | `~/.config/labwc/` (só o navegador, cursor invisível, Num Lock ligado) |
| `instalar-root.sh` | rodar com sudo: Chromium, CA do SGA, políticas, cups-browsed off, tela sem apagar |
| `cups/instalar-bematech.sh` | rodar com sudo: filtro, PPD, regra USB `/dev/bematech`, fila padrão `Bematech` |
| `cron.txt` | reinício seg–sex 6h30 e tela desligada 17h10 |

## Impressão sem janela

Mesmo com `--kiosk-printing` o Chromium mostra a pré-visualização por um
instante a cada senha (e com `--disable-print-preview` abre a janela do
sistema). Por isso o totem abre `/totem?impressora=local`: o `totem.js` baixa a
página da senha e a manda para o `totem-impressao` (`127.0.0.1:9101`), que a
desenha no mesmo leiaute do `print.html.twig`, gera um PDF e o põe na fila
padrão do CUPS. Se o serviço não responder, imprime pelo Chromium como antes.
O Chromium precisa da política `LocalNetworkAccessAllowedForUrls` (em
`instalar-root.sh`) para a página do SGA falar com o `127.0.0.1` sem perguntar.
Teste sem imprimir: `totem-impressao --png saida.png https://192.168.15.130 < senha.html`.

## Impressora

A MP-4200 TH vem em modo USB serial (CDC ACM, `/dev/ttyACM0`) e comandos ESC/POS.
O filtro `cups/pmpb-escpos` recebe o PDF que o Chromium gera do ticket
(`templates/print.html.twig`, página 80x130 mm), renderiza a 203 dpi, recorta as
margens em branco, centraliza em 576 pontos (72 mm), manda como imagem (`GS v 0`)
e corta o papel (`GS V`). Precisa de `pdftoppm` (poppler-utils) e `python3-pil`.

Teste sem o SGA: `lp -d Bematech arquivo.pdf`.

## Cuidados

- Não use `wlr-randr --output HDMI-A-1 --off` no Pi 3: a HDMI não volta sem reiniciar.
- O `cups-browsed` fica desligado para o totem não descobrir impressoras de rede.
- O usuário `totem.tributos` do SGA entra pelo "Manter conectado"; não use esse
  usuário em outro computador (o SGA permite uma sessão por usuário).
