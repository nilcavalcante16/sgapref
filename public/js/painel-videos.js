/* global Vue, bootstrap */
/*
 * Gestão dos vídeos locais do painel (Prefeitura de Pereira Barreto):
 * lista, envio em pedaços com progresso, prévia, renomear, remover e
 * ordem de exibição (arrastar ou setas; salva renomeando com 01-, 02-...).
 */
(function () {
    'use strict';

    const el = document.getElementById('videos-app');
    if (!el) {
        return;
    }
    const cfg = el.dataset;
    const PEDACO = parseInt(cfg.pedaco, 10) || 4 * 1024 * 1024;
    const TENTATIVAS = 3;
    let seq = 0;

    function idAleatorio() {
        const bytes = new Uint8Array(16);
        window.crypto.getRandomValues(bytes);
        return Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
    }

    new Vue({
        el,

        data: {
            videos: [],
            ordemOriginal: [],
            disco: { livre: 0, total: 0 },
            gravavel: false,
            carregando: true,
            ocupado: false,
            extensoes: JSON.parse(cfg.extensoes || '[]'),
            envios: [],
            enviando: false,
            arrastandoArquivo: false,
            arrastando: null,
            editando: null,
            novoNome: '',
            assistindo: null,
            removendo: null,
            avisos: [],
        },

        computed: {
            totalVideos() {
                return this.videos.reduce((s, v) => s + v.tamanho, 0);
            },
            duracaoTotal() {
                if (!this.videos.length) {
                    return '—';
                }
                const faltando = this.videos.some((v) => v.duracao == null && !v.defeito);
                const total = this.videos.reduce((s, v) => s + (v.duracao || 0), 0);
                return (faltando ? '≥ ' : '') + this.relogio(total);
            },
            usoDisco() {
                const d = this.disco;
                return d.total ? Math.round((1 - d.livre / d.total) * 100) : 0;
            },
            ordemAlterada() {
                return this.videos.map((v) => v.nome).join('\n') !== this.ordemOriginal.join('\n');
            },
            enviosConcluidos() {
                return this.envios.some((e) => ['ok', 'erro', 'cancelado'].includes(e.estado));
            },
        },

        methods: {
            /* ── utilitários ─────────────────────────────────── */
            url(v) {
                return cfg.baseUrl + v.url;
            },
            tamanho(bytes) {
                if (!bytes) return '0 MB';
                const u = ['B', 'KB', 'MB', 'GB', 'TB'];
                let i = 0;
                let n = bytes;
                while (n >= 1024 && i < u.length - 1) {
                    n /= 1024;
                    i++;
                }
                return n.toLocaleString('pt-BR', { maximumFractionDigits: i >= 3 ? 1 : 0 }) + ' ' + u[i];
            },
            relogio(seg) {
                seg = Math.round(seg || 0);
                const h = Math.floor(seg / 3600);
                const m = Math.floor((seg % 3600) / 60);
                const s = seg % 60;
                const p = (n) => String(n).padStart(2, '0');
                return h ? h + ':' + p(m) + ':' + p(s) : m + ':' + p(s);
            },
            data(ts) {
                return new Date(ts * 1000).toLocaleString('pt-BR', { dateStyle: 'short', timeStyle: 'short' });
            },
            avisar(texto, erro) {
                const t = { id: ++seq, texto, erro: !!erro };
                this.avisos.push(t);
                setTimeout(() => this.fecharAviso(t), erro ? 8000 : 4000);
            },
            fecharAviso(t) {
                this.avisos = this.avisos.filter((x) => x !== t);
            },

            async post(url, corpo) {
                const r = await fetch(url, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': cfg.csrf },
                    body: JSON.stringify(corpo),
                });
                const json = await r.json().catch(() => ({}));
                if (!r.ok) {
                    throw new Error(json.erro || ('Erro ' + r.status));
                }
                return json;
            },

            /* ── lista ───────────────────────────────────────── */
            async carregar() {
                try {
                    const r = await fetch(cfg.listaUrl, { cache: 'no-store' });
                    if (!r.ok) throw new Error('Erro ' + r.status);
                    const dados = await r.json();
                    // mantém duração/resolução já lidas
                    const antes = {};
                    this.videos.forEach((v) => { antes[v.nome + '|' + v.tamanho] = v; });
                    this.videos = dados.videos.map((v) => {
                        const a = antes[v.nome + '|' + v.tamanho];
                        return Object.assign({ duracao: null, largura: null, altura: null, defeito: false }, a ? {
                            duracao: a.duracao, largura: a.largura, altura: a.altura, defeito: a.defeito,
                        } : {}, v);
                    });
                    this.ordemOriginal = this.videos.map((v) => v.nome);
                    this.disco = dados.disco;
                    this.gravavel = dados.gravavel;
                } catch (e) {
                    this.avisar('Não foi possível carregar a lista: ' + e.message, true);
                } finally {
                    this.carregando = false;
                }
            },
            metadados(v, ev) {
                const video = ev.target;
                v.duracao = isFinite(video.duration) ? video.duration : null;
                v.largura = video.videoWidth || null;
                v.altura = video.videoHeight || null;
            },

            /* ── envio ───────────────────────────────────────── */
            escolherArquivos(ev) {
                this.adicionarArquivos(ev.target.files);
                ev.target.value = '';
            },
            soltarArquivos(ev) {
                this.arrastandoArquivo = false;
                this.adicionarArquivos(ev.dataTransfer.files);
            },
            adicionarArquivos(lista) {
                Array.from(lista || []).forEach((arquivo) => {
                    const ext = (arquivo.name.split('.').pop() || '').toLowerCase();
                    const envio = {
                        id: idAleatorio(), arquivo, enviado: 0, progresso: 0, estado: 'fila',
                        erro: null, nomeFinal: null, inicio: null, cancelar: false,
                    };
                    if (!this.extensoes.includes(ext)) {
                        envio.estado = 'erro';
                        envio.erro = 'Formato não aceito (' + (ext || 'sem extensão') + '). Use: ' + this.extensoes.join(', ') + '.';
                    } else if (arquivo.size > this.disco.livre - 512 * 1024 * 1024) {
                        envio.estado = 'erro';
                        envio.erro = 'Não há espaço livre suficiente no servidor.';
                    }
                    this.envios.push(envio);
                });
                this.processarFila();
            },
            async processarFila() {
                if (this.enviando) return;
                this.enviando = true;
                let enviouAlgum = false;
                try {
                    let proximo;
                    while ((proximo = this.envios.find((e) => e.estado === 'fila'))) {
                        await this.enviar(proximo);
                        enviouAlgum = enviouAlgum || proximo.estado === 'ok';
                    }
                } finally {
                    this.enviando = false;
                }
                if (enviouAlgum) {
                    await this.carregar();
                }
            },
            async enviar(envio) {
                envio.estado = 'enviando';
                envio.inicio = Date.now();
                const arquivo = envio.arquivo;
                try {
                    while (envio.enviado < arquivo.size || arquivo.size === 0) {
                        if (envio.cancelar) throw new Error('cancelado');
                        const fim = Math.min(envio.enviado + PEDACO, arquivo.size);
                        const ultimo = fim >= arquivo.size;
                        const q = new URLSearchParams({
                            id: envio.id, nome: arquivo.name, offset: String(envio.enviado), ultimo: ultimo ? '1' : '0',
                        });
                        const json = await this.enviarPedaco(cfg.uploadUrl + '?' + q, arquivo.slice(envio.enviado, fim));
                        envio.enviado = fim;
                        envio.progresso = arquivo.size ? Math.round((fim / arquivo.size) * 100) : 100;
                        if (ultimo) {
                            envio.nomeFinal = json.nome;
                            break;
                        }
                    }
                    envio.estado = 'ok';
                    this.avisar('Enviado: ' + envio.nomeFinal);
                } catch (e) {
                    if (e.message === 'cancelado') {
                        envio.estado = 'cancelado';
                    } else {
                        envio.estado = 'erro';
                        envio.erro = e.message;
                    }
                    this.post(cfg.cancelarUrl, { id: envio.id }).catch(() => {});
                }
            },
            async enviarPedaco(url, blob) {
                let ultimoErro;
                for (let t = 1; t <= TENTATIVAS; t++) {
                    try {
                        const r = await fetch(url, {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/octet-stream', 'X-CSRF-Token': cfg.csrf },
                            body: blob,
                        });
                        const json = await r.json().catch(() => ({}));
                        if (r.ok) return json;
                        // erro de validação não adianta repetir
                        if (r.status < 500) throw Object.assign(new Error(json.erro || ('Erro ' + r.status)), { final: true });
                        ultimoErro = new Error(json.erro || ('Erro ' + r.status));
                    } catch (e) {
                        if (e.final) throw e;
                        ultimoErro = e;
                    }
                    await new Promise((ok) => setTimeout(ok, 1000 * t));
                }
                throw ultimoErro;
            },
            cancelarEnvio(envio) {
                if (envio.estado === 'fila') {
                    envio.estado = 'cancelado';
                } else {
                    envio.cancelar = true;
                }
            },
            limparEnvios() {
                this.envios = this.envios.filter((e) => !['ok', 'erro', 'cancelado'].includes(e.estado));
            },
            descricaoEnvio(e) {
                const total = this.tamanho(e.arquivo.size);
                if (e.estado === 'fila') return 'na fila · ' + total;
                if (e.estado === 'ok') return total;
                if (e.estado === 'cancelado') return 'cancelado';
                if (e.estado === 'erro') return 'falhou';
                const seg = (Date.now() - e.inicio) / 1000;
                const taxa = seg > 0 ? e.enviado / seg : 0;
                const resta = taxa > 0 ? (e.arquivo.size - e.enviado) / taxa : 0;
                return e.progresso + '% de ' + total + (taxa ? ' · ' + this.tamanho(taxa) + '/s · falta ' + this.relogio(resta) : '');
            },

            /* ── ordem ───────────────────────────────────────── */
            mover(i, dir) {
                const j = i + dir;
                const lista = this.videos.slice();
                [lista[i], lista[j]] = [lista[j], lista[i]];
                this.videos = lista;
            },
            arrastarInicio(i, ev) {
                this.arrastando = i;
                ev.dataTransfer.effectAllowed = 'move';
                ev.dataTransfer.setData('text/plain', String(i));
            },
            arrastarSobre(i) {
                if (this.arrastando === null || this.arrastando === i) return;
                const lista = this.videos.slice();
                const [item] = lista.splice(this.arrastando, 1);
                lista.splice(i, 0, item);
                this.videos = lista;
                this.arrastando = i;
            },
            arrastarFim() {
                this.arrastando = null;
            },
            desfazerOrdem() {
                const pos = {};
                this.ordemOriginal.forEach((n, i) => { pos[n] = i; });
                this.videos = this.videos.slice().sort((a, b) => pos[a.nome] - pos[b.nome]);
            },
            async salvarOrdem() {
                this.ocupado = true;
                try {
                    await this.post(cfg.ordenarUrl, { nomes: this.videos.map((v) => v.nome) });
                    this.avisar('Ordem salva.');
                } catch (e) {
                    this.avisar(e.message, true);
                } finally {
                    this.ocupado = false;
                    await this.carregar();
                }
            },

            /* ── renomear / remover / assistir ───────────────── */
            editar(v) {
                this.editando = v.nome;
                this.novoNome = v.nome.replace(/\.[^.]+$/, '');
                this.$nextTick(() => {
                    const campo = Array.isArray(this.$refs.campoNome) ? this.$refs.campoNome[0] : this.$refs.campoNome;
                    if (campo) { campo.focus(); campo.select(); }
                });
            },
            async salvarNome(v) {
                this.ocupado = true;
                try {
                    const r = await this.post(cfg.renomearUrl, { nome: v.nome, novo: this.novoNome });
                    this.editando = null;
                    this.avisar('Renomeado para ' + r.nome);
                } catch (e) {
                    this.avisar(e.message, true);
                } finally {
                    this.ocupado = false;
                    await this.carregar();
                }
            },
            confirmarRemover(v) {
                this.removendo = v;
                bootstrap.Modal.getOrCreateInstance(this.$refs.modalRemover).show();
            },
            async remover() {
                const v = this.removendo;
                this.ocupado = true;
                try {
                    await this.post(cfg.removerUrl, { nome: v.nome });
                    bootstrap.Modal.getOrCreateInstance(this.$refs.modalRemover).hide();
                    this.avisar('Removido: ' + v.nome);
                } catch (e) {
                    this.avisar(e.message, true);
                } finally {
                    this.ocupado = false;
                    await this.carregar();
                }
            },
            assistir(v) {
                this.assistindo = v;
                bootstrap.Modal.getOrCreateInstance(this.$refs.modalVideo).show();
            },
        },

        mounted() {
            this.carregar();
            this.$refs.modalVideo.addEventListener('hidden.bs.modal', () => { this.assistindo = null; });
            // aviso ao sair no meio de um envio
            window.addEventListener('beforeunload', (ev) => {
                if (this.envios.some((e) => e.estado === 'enviando' || e.estado === 'fila')) {
                    ev.preventDefault();
                    ev.returnValue = '';
                }
            });
            // atualiza a taxa/tempo restante dos envios
            setInterval(() => {
                if (this.enviando) this.$forceUpdate();
            }, 1000);
        },
    });
}());
