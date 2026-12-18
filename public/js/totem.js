/**
 * Totem de autoatendimento — Prefeitura de Pereira Barreto.
 *
 * Fluxo: serviço -> tipo de atendimento -> senha (impressa automaticamente).
 * Para imprimir sem diálogo, abra o Chrome do totem com --kiosk --kiosk-printing.
 * Com ?impressora=local na URL (fica gravado no navegador; ?impressora=navegador
 * desfaz), a senha vai para o serviço totem-impressao do próprio totem
 * (etc/totem), sem a janela de pré-visualização do Chrome. Se o serviço não
 * responder, imprime pelo navegador.
 */
;(() => {
    'use strict'

    const raiz = document.getElementById('totem')
    const senhaUrl = raiz.dataset.senhaUrl
    const pingUrl = raiz.dataset.pingUrl
    const csrf = raiz.dataset.csrf

    // Tempos configurados em Admin → Totem (ms)
    const TEMPO_SENHA = Number(raiz.dataset.tempoSenha) || 10000      // volta ao início depois de mostrar a senha
    const TEMPO_ERRO = Number(raiz.dataset.tempoErro) || 8000
    const TEMPO_INATIVO = Number(raiz.dataset.tempoInativo) || 30000  // volta ao início se ninguém tocar
    const TEMPO_PING = 5 * 60000   // mantém a sessão viva

    const IMPRESSORA_LOCAL = 'http://127.0.0.1:9101/imprimir'
    const modoImpressao = new URLSearchParams(location.search).get('impressora')
    try {
        if (modoImpressao === 'local') {
            localStorage.setItem('totem.impressora', 'local')
        } else if (modoImpressao) {
            localStorage.removeItem('totem.impressora')
        }
    } catch (e) {}
    const impressoraLocal = (() => {
        try { return localStorage.getItem('totem.impressora') === 'local' } catch (e) { return false }
    })()

    let servicoId = null
    let ocupado = false
    let aoTeclar = null   // tratador do teclado numérico, se ligado
    let timerVolta = null

    const telas = document.querySelectorAll('.tela')
    let telaDesde = 0   // quando a tela atual apareceu (para o teclado)
    const mostra = (id, voltaEm) => {
        telaDesde = Date.now()
        telas.forEach(t => t.classList.toggle('ativa', t.id === id))
        clearTimeout(timerVolta)
        if (voltaEm) {
            timerVolta = setTimeout(inicio, voltaEm)
        }
    }

    const inicio = () => {
        servicoId = null
        ocupado = false
        mostra('tela-servicos')
    }

    const botoesPrioridade = document.querySelectorAll('.botao-prioridade')

    document.querySelectorAll('.botao-servico').forEach(b => {
        b.addEventListener('click', () => {
            servicoId = Number(b.dataset.servico)
            document.getElementById('servico-escolhido').textContent = b.dataset.nome
            if (botoesPrioridade.length === 0) {
                document.getElementById('erro-mensagem').textContent = 'Nenhum tipo de atendimento disponível.'
                mostra('tela-erro', TEMPO_ERRO)
                return
            }
            // Um só tipo de atendimento: não pergunta, emite direto.
            if (botoesPrioridade.length === 1) {
                emite(Number(botoesPrioridade[0].dataset.prioridade))
                return
            }
            mostra('tela-prioridade', TEMPO_INATIVO)
        })
    })

    document.getElementById('voltar').addEventListener('click', inicio)

    botoesPrioridade.forEach(b => {
        b.addEventListener('click', () => emite(Number(b.dataset.prioridade)))
    })

    const emite = async (prioridadeId) => {
        if (ocupado || !servicoId) {
            return
        }
        ocupado = true
        mostra('tela-aguarde')

        try {
            const resp = await fetch(senhaUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': csrf,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({ servico: servicoId, prioridade: prioridadeId }),
            })
            const dados = await resp.json().catch(() => ({}))
            if (dados.sessionStatus === 'inactive') {
                location.reload()
                return
            }
            if (!resp.ok || !dados.success) {
                throw new Error(dados.message || 'Erro ' + resp.status)
            }

            document.getElementById('senha-numero').textContent = dados.senha
            document.getElementById('senha-servico').textContent = dados.servico
            mostra('tela-senha', TEMPO_SENHA)
            imprime(dados.printUrl)
        } catch (e) {
            document.getElementById('erro-mensagem').textContent = e.message
            mostra('tela-erro', TEMPO_ERRO)
        } finally {
            ocupado = false
        }
    }

    // Teclado numérico (enquanto não há tela touch): 1–9 e 0 escolhem o botão
    // com aquele número; "−", Backspace ou Esc voltam. Funciona com o Num Lock
    // ligado ou desligado.
    if (raiz.dataset.teclado === '1') {
        // Ignora teclas logo depois de trocar de tela, para um toque duplo não
        // escolher duas coisas; na senha emitida, espera mais.
        const TRAVA = 300
        const TRAVA_APOS_SENHA = 1500

        const digito = (e) => {
            if (/^[0-9]$/.test(e.key)) {
                return e.key
            }
            const m = /^Numpad([0-9])$/.exec(e.code)
            return m ? m[1] : null
        }
        const ehVoltar = (e) => ['Escape', 'Backspace', '-'].includes(e.key) || e.code === 'NumpadSubtract'

        const aperta = (botao) => {
            botao.classList.add('pressionado')
            setTimeout(() => botao.classList.remove('pressionado'), 150)
            botao.click()
        }

        aoTeclar = (e) => {
            if (e.repeat || e.ctrlKey || e.altKey || e.metaKey) {
                return
            }
            const tela = document.querySelector('.tela.ativa')?.id
            const d = digito(e)
            if (d === null && !ehVoltar(e)) {
                return
            }
            e.preventDefault()
            const trava = tela === 'tela-senha' ? TRAVA_APOS_SENHA : TRAVA
            if (ocupado || tela === 'tela-aguarde' || Date.now() - telaDesde < trava) {
                return
            }

            if (tela === 'tela-prioridade') {
                if (ehVoltar(e)) {
                    inicio()
                    return
                }
                const botao = document.querySelector(`.botao-prioridade[data-tecla="${d}"]`)
                if (botao) {
                    aperta(botao)
                }
                return
            }

            // Tela de serviços, ou senha/erro ainda na tela: começa de novo.
            if (ehVoltar(e)) {
                inicio()
                return
            }
            const botao = document.querySelector(`.botao-servico[data-tecla="${d}"]`)
            if (botao) {
                if (tela !== 'tela-servicos') {
                    inicio()
                }
                aperta(botao)
            }
        }
        document.addEventListener('keydown', aoTeclar)
    }

    // A impressão passa o foco para o iframe; sem isto, as teclas da senha
    // seguinte iriam para ele e o totem parecia travado.
    const iframe = document.getElementById('impressao')
    const devolveFoco = () => {
        iframe.blur()
        window.focus()
    }
    const imprimeNoNavegador = (url) => {
        iframe.onload = () => {
            try {
                if (aoTeclar) {
                    iframe.contentWindow.addEventListener('keydown', aoTeclar)
                }
                iframe.contentWindow.focus()
                iframe.contentWindow.print()
            } catch (e) {
                console.error('Falha ao imprimir', e)
            }
            devolveFoco()
            setTimeout(devolveFoco, 500)
        }
        iframe.src = url
    }

    // Pelo serviço local; se ele não responder (desligado, erro), pelo navegador.
    // Se demorar demais não repete pelo navegador: ele pode ter impresso.
    const imprime = async (url) => {
        if (!impressoraLocal) {
            imprimeNoNavegador(url)
            return
        }
        let html
        try {
            const r = await fetch(url)
            if (!r.ok) {
                throw new Error('Erro ' + r.status)
            }
            html = await r.text()
        } catch (e) {
            console.error('Senha não baixou, imprimindo pelo navegador', e)
            imprimeNoNavegador(url)
            return
        }
        const controle = new AbortController()
        const limite = setTimeout(() => controle.abort(), 15000)
        try {
            const r = await fetch(IMPRESSORA_LOCAL, {
                method: 'POST',
                headers: { 'Content-Type': 'text/plain;charset=UTF-8' },
                body: html,
                signal: controle.signal,
                targetAddressSpace: 'loopback',
            })
            if (!r.ok) {
                throw new Error('Erro ' + r.status)
            }
        } catch (e) {
            if (e.name === 'AbortError') {
                console.error('Serviço de impressão não respondeu a tempo', e)
            } else {
                console.error('Serviço de impressão falhou, imprimindo pelo navegador', e)
                imprimeNoNavegador(url)
            }
        } finally {
            clearTimeout(limite)
        }
    }

    // Relógio do cabeçalho
    const relogio = document.getElementById('relogio')
    const atualizaRelogio = () => {
        relogio.textContent = new Date().toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' })
    }
    atualizaRelogio()
    setInterval(atualizaRelogio, 10000)

    // Sessão: se cair (ex.: servidor reiniciado), recarrega e cai no login.
    setInterval(async () => {
        try {
            const r = await fetch(pingUrl, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, redirect: 'manual' })
            if (r.status !== 204) {
                location.reload()
            }
        } catch (e) {
            // sem rede: tenta de novo no próximo ciclo
        }
    }, TEMPO_PING)
})()
