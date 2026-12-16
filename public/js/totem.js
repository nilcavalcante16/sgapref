/**
 * Totem de autoatendimento — Prefeitura de Pereira Barreto.
 *
 * Fluxo: serviço -> tipo de atendimento -> senha (impressa automaticamente).
 * Para imprimir sem diálogo, abra o Chrome do totem com --kiosk --kiosk-printing.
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

    let servicoId = null
    let ocupado = false
    let timerVolta = null

    const telas = document.querySelectorAll('.tela')
    const mostra = (id, voltaEm) => {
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

    const iframe = document.getElementById('impressao')
    const imprime = (url) => {
        iframe.onload = () => {
            try {
                iframe.contentWindow.focus()
                iframe.contentWindow.print()
            } catch (e) {
                console.error('Falha ao imprimir', e)
            }
        }
        iframe.src = url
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
