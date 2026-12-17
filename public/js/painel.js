/* global Vue */
(function () {
    'use strict';

    const RECONNECT_DELAY = 5000;
    const SSE_MAX_RETRIES = 3;
    const POLL_INTERVAL = 8000;
    const SSE_RETRY_FROM_POLL = 60000;
    const MAX_HISTORY = 9;
    // Modo vídeo: configurado no admin (Painéis → vídeo) ou, enquanto não
    // houver configuração salva lá, pela URL:
    //   ?fonte=youtube|local|misto|pluto&youtube=<playlist, vídeo, live ou canal>
    //   &reserva=<playlist ou vídeo>&pluto=<ID do canal>&tempo=<seg>&som=1
    // Fontes: YouTube; vídeos locais (pasta do servidor, sem internet);
    // misto (YouTube com blocos de vídeos locais intercalados); ou um canal
    // da Pluto TV (HLS tocado com hls.js), com fila Pluto → YouTube (o link do
    // campo youtube) → vídeos locais e os locais intercalados, se ligado. Com
    // vídeos locais na pasta, eles também cobrem o YouTube/Pluto quando falham.
    // De quanto em quanto tempo confere se a configuração do admin mudou
    const VIDEO_CONFIG_CHECK = 60 * 1000;
    const VIDEO_API_TIMEOUT = 20000;
    const VIDEO_MAX_ERRORS = 5;
    const VIDEO_RETRY_RELOAD = 5 * 60 * 1000;
    // sem tocar (carregando/travado/offline) por mais que isso = fonte com problema
    const VIDEO_STALL_TIMEOUT = 45000;
    const VIDEO_WATCHDOG_INTERVAL = 5000;
    // na reserva, de quanto em quanto tempo verifica se a live voltou
    const LIVE_PROBE_INTERVAL = 3 * 60 * 1000;
    const LIVE_PROBE_TIMEOUT = 40000;
    // volume da live (com som) enquanto a senha está na tela
    const LIVE_DUCK_VOLUME = 15;
    // Voz: espera o sinal sonoro, pausa entre leituras, limite por áudio, fila
    const VOZ_ATRASO = 900;
    const VOZ_PAUSA_REPETICAO = 700;
    const VOZ_TIMEOUT = 15000;
    const VOZ_MAX_FILA = 3;
    // Pluto TV: sessão (aberta pelo servidor) e vídeo parado sem avançar = travado
    const PLUTO_BOOT_TIMEOUT = 20000;
    const PLUTO_FROZEN = 20000;
    const PLUTO_MAX_RECOVERIES = 3;

    /**
     * Interpreta os parâmetros ?youtube= / ?reserva= : aceita link do YouTube
     * (playlist, vídeo, live, youtu.be, /embed/, /shorts/, /channel/UC...)
     * ou só o ID da playlist, do vídeo ou do canal (UC...).
     * Devolve { list } | { video } | { channel } ou null.
     */
    function parseYouTube(value) {
        value = (value || '').trim();
        if (!value) {
            return null;
        }
        try {
            const url = new URL(value);
            const channelParam = url.searchParams.get('channel');
            if (channelParam) {
                return { channel: channelParam };
            }
            const list = url.searchParams.get('list');
            if (list) {
                return { list };
            }
            const v = url.searchParams.get('v');
            if (v) {
                return { video: v };
            }
            const ch = url.pathname.match(/^\/channel\/(UC[\w-]{22})/);
            if (ch) {
                return { channel: ch[1] };
            }
            if (/^\/@/.test(url.pathname) || /^\/(c|user)\//.test(url.pathname)) {
                console.warn('[painel] link de canal por @nome não funciona; use o ID do canal (UC...)');
                return null;
            }
            const m = url.pathname.match(/(?:\/embed\/|\/shorts\/|\/live\/|^\/)([\w-]{11})(?:$|[/?])/);
            if (m) {
                return { video: m[1] };
            }
            return null;
        } catch (e) {
            // não é URL: é um ID
        }
        if (/^UC[\w-]{22}$/.test(value)) {
            return { channel: value };
        }
        if (/^[\w-]{11}$/.test(value)) {
            return { video: value };
        }
        if (/^[\w-]{12,}$/.test(value)) {
            return { list: value };
        }
        return null;
    }

    let eventSource = null;
    let sseRetries = 0;

    new Vue({
        el: '#app',

        data: {
            publicId: null,
            featured: null,
            history: [],
            initialized: false,
            isFlash: false,
            ticketEnter: false,
            clockTime: '00:00:00',
            clockDate: '',
            videoMode: false,
            showTicket: true,
        },

        computed: {
            featuredTitle() {
                return this.featured ? this.featured.senha : '---';
            },
            featuredSubtitle() {
                if (!this.featured) {
                    return '';
                }
                return this.featured.local + ' ' + this.padNum(this.featured.numeroLocal, 2);
            },
            featuredDescription() {
                return this.featured ? (this.featured.prioridade || '') : '';
            },
            featuredIsPriority() {
                return this.featured ? (this.featured.peso || 0) > 0 : false;
            },
            // No modo vídeo a senha atual some da tela depois do aviso,
            // então ela passa a ser o primeiro item do histórico.
            sidebarHistory() {
                if (this.videoMode && this.featured) {
                    return [this.featured, ...this.history].slice(0, MAX_HISTORY);
                }
                return this.history;
            },
        },

        methods: {
            padNum(n, len) {
                return String(n || 0).padStart(len, '0');
            },

            updateClock() {
                var now = new Date();
                var p = (n) => { return String(n).padStart(2, '0'); };
                this.clockTime = p(now.getHours()) + ':' + p(now.getMinutes()) + ':' + p(now.getSeconds());
                this.clockDate = now.toLocaleDateString('pt-BR', {
                    weekday: 'long', day: '2-digit', month: 'long', year: 'numeric',
                });
            },

            startPanel({ baseUrl, publicId, unidadeId, mercureUrl }) {
                this.baseUrl = baseUrl;
                this.publicId = publicId;
                this.unidadeId = unidadeId;
                this.mercureUrl = mercureUrl;
                this.connectSSE();
                this.fetchData();
            },

            fetchData() {
                fetch(this.baseUrl + '/data')
                    .then((r) => {
                        if (!r.ok) throw new Error('HTTP ' + r.status);
                        return r.json();
                    })
                    .then((data) => {
                        if (!this.initialized) {
                            // First load: dedupe the full server response and seed history.
                            var deduped = this.dedupe(data);
                            var next = deduped.length ? deduped[0] : null;
                            this.featured = next;
                            this.history = deduped.slice(1, MAX_HISTORY + 1);
                            this.initialized = true;
                            if (next) {
                                this.triggerEffects();
                            }
                        } else {
                            // Subsequent loads: collect every record newer than the current
                            // featured — multiple calls may have happened during the interval.
                            var newRecords = this.featured
                                ? data.filter((t) => t.id > this.featured.id)
                                : data;

                            if (newRecords.length > 0) {
                                // Data arrives newest-first; process oldest-first so that
                                // featured ends up as the most recent call.
                                newRecords.slice().reverse().forEach((record) => {
                                    if (this.featured && this.dedupeKey(record) !== this.dedupeKey(this.featured)) {
                                        this.history = this.prependToHistory(this.featured, this.history);
                                    }
                                    this.featured = record;
                                    this.speakTicket(record);
                                });
                                this.triggerEffects();
                                this.announceTicket();
                            }
                        }
                    })
                    .catch((e) => {
                        console.warn('[painel] fetchData:', e.message);
                    });
            },

            dedupeKey(t) {
                return [
                    t.siglaSenha,
                    t.numeroSenha,
                    t.local,
                    t.numeroLocal,
                    t.servico ? t.servico.id : '',
                ].join('|');
            },

            /**
             * Removes duplicate entries from a list of records.
             * Since data arrives ordered by id DESC, the first occurrence of
             * each key is the most recent call — duplicates are later rows.
             */
            dedupe(records) {
                const seen = new Set();
                return records.filter((t) => {
                    const key = this.dedupeKey(t);
                    if (seen.has(key)) return false;
                    seen.add(key);
                    return true;
                });
            },

            /**
             * Prepends a record to history, removing any existing entry with
             * the same dedup key so the same ticket never appears twice.
             */
            prependToHistory(record, history) {
                const key = this.dedupeKey(record);
                return [record, ...history.filter((t) => this.dedupeKey(t) !== key)]
                    .slice(0, MAX_HISTORY);
            },

            triggerEffects() {
                // Scan-line flash
                this.isFlash = false;
                this.$nextTick(() => {
                    this.isFlash = true;
                    setTimeout(() => { this.isFlash = false; }, 700);
                });
                // Ticket enter animation
                this.ticketEnter = false;
                this.$nextTick(() => {
                    this.ticketEnter = true;
                    setTimeout(() => { this.ticketEnter = false; }, 500);
                });
                // Alert sound
                this.playAlert();
            },

            playAlert() {
                try {
                    const AudioCtx = window.AudioContext || window.webkitAudioContext;
                    if (!AudioCtx) {
                        return;
                    }

                    const ctx = new AudioCtx();
                    // Two-tone chime: high note → lower note
                    const tones = [
                        { freq: 880, start: 0,    dur: 0.18, gain: 0.45 },
                        { freq: 660, start: 0.2,  dur: 0.28, gain: 0.35 },
                    ];

                    let plays = 0;
                    tones.forEach((t) => {
                        var osc  = ctx.createOscillator();
                        var env  = ctx.createGain();
                        var now  = ctx.currentTime;

                        osc.type = 'sine';
                        osc.frequency.setValueAtTime(t.freq, now + t.start);

                        // Attack → sustain → release envelope
                        env.gain.setValueAtTime(0, now + t.start);
                        env.gain.linearRampToValueAtTime(t.gain, now + t.start + 0.02);
                        env.gain.setValueAtTime(t.gain, now + t.start + t.dur - 0.06);
                        env.gain.linearRampToValueAtTime(0, now + t.start + t.dur);

                        osc.connect(env);
                        env.connect(ctx.destination);
                        osc.start(now + t.start);
                        osc.stop(now + t.start + t.dur);

                        osc.onended = () => {
                            osc.disconnect();
                            env.disconnect();
                            plays++;
                            if (plays >= tones.length) {
                                ctx.close();
                            }
                        };
                    });
                } catch (e) {
                    console.warn('[painel] playAlert:', e.message);
                }
            },

            /* ── Voz ────────────────────────────────────────────── */

            /**
             * Põe a senha na fila de leitura. O áudio vem do servidor
             * (/painel/<id>/voz/<senha>), gerado pelo Piper. Chamadas que
             * chegam juntas são lidas em sequência (no máximo as 3 últimas).
             */
            speakTicket(record) {
                const voz = this.parseJson(this.$el.dataset.voz);
                const base = this.$el.dataset.vozUrl;
                if (!voz || !voz.ativo || !base || !record || !record.id) {
                    return;
                }
                this._vozQueue = (this._vozQueue || []).concat([{ url: base + record.id, vezes: voz.repetir ? 2 : 1 }]).slice(-VOZ_MAX_FILA);
                if (!this._vozTocando) {
                    this._vozTocando = true;
                    // espera o sinal sonoro terminar
                    setTimeout(() => this.nextVoice(), VOZ_ATRASO);
                }
            },

            nextVoice() {
                const item = (this._vozQueue || []).shift();
                if (!item) {
                    this._vozTocando = false;
                    return;
                }
                let restantes = item.vezes;
                const tocar = () => {
                    const audio = new Audio(item.url);
                    audio.volume = 1;
                    let terminou = false;
                    const fim = () => {
                        if (terminou) return;
                        terminou = true;
                        clearTimeout(limite);
                        restantes--;
                        if (restantes > 0) {
                            setTimeout(tocar, VOZ_PAUSA_REPETICAO);
                        } else {
                            setTimeout(() => this.nextVoice(), VOZ_PAUSA_REPETICAO);
                        }
                    };
                    // nunca deixa a fila presa por um áudio que não carrega
                    const limite = setTimeout(() => {
                        console.warn('[painel] voz: tempo esgotado');
                        audio.pause();
                        restantes = 0;
                        fim();
                    }, VOZ_TIMEOUT);
                    audio.addEventListener('ended', fim);
                    audio.addEventListener('error', () => {
                        console.warn('[painel] voz: áudio indisponível', item.url);
                        restantes = 0;
                        fim();
                    });
                    const p = audio.play();
                    if (p && p.catch) {
                        p.catch((e) => {
                            console.warn('[painel] voz não tocou:', e.message);
                            restantes = 0;
                            fim();
                        });
                    }
                };
                tocar();
            },

            /* ── Modo vídeo ─────────────────────────────────────── */

            /** Configuração do admin (data-video) ou, se nunca salva, a da URL. */
            videoConfig() {
                const admin = this.parseJson(this.$el.dataset.video);
                if (admin) {
                    return admin.ativo ? admin : null;
                }
                const params = new URLSearchParams(window.location.search);
                return {
                    fonte: params.get('fonte') || 'youtube',
                    youtube: params.get('youtube'),
                    reserva: params.get('reserva'),
                    pluto: params.get('pluto'),
                    tempo: parseInt(params.get('tempo'), 10),
                    som: params.get('som') === '1',
                };
            },

            /** Vídeos da pasta local: [{ nome, url }]. */
            localPlaylist() {
                const list = this.parseJson(this.$el.dataset.videosLocais);
                const base = this.$el.dataset.videosBase || '/';
                if (!Array.isArray(list)) {
                    return [];
                }
                return list.map((v) => ({ nome: v.nome, url: base + v.caminho }));
            },

            parseJson(text) {
                try {
                    return JSON.parse(text || 'null');
                } catch (e) {
                    return null;
                }
            },

            /**
             * Recarrega o painel quando a configuração de vídeo muda no admin
             * ou quando a pasta de vídeos locais muda.
             */
            watchVideoConfig() {
                const url = this.$el.dataset.videoUrl;
                if (!url) {
                    return;
                }
                const current = JSON.stringify({
                    config: this.parseJson(this.$el.dataset.video),
                    locais: this.parseJson(this.$el.dataset.videosLocais) || [],
                    voz: this.parseJson(this.$el.dataset.voz),
                });
                setInterval(() => {
                    fetch(url, { cache: 'no-store' })
                        .then((r) => {
                            if (!r.ok) throw new Error('HTTP ' + r.status);
                            return r.json();
                        })
                        .then((cfg) => {
                            if (JSON.stringify(cfg) !== current) {
                                console.info('[painel] configuração de vídeo mudou, recarregando');
                                window.location.reload();
                            }
                        })
                        .catch((e) => console.warn('[painel] config vídeo:', e.message));
                }, VIDEO_CONFIG_CHECK);
            },

            startVideo() {
                this.watchVideoConfig();
                const cfg = this.videoConfig();
                if (!cfg) {
                    return;
                }
                let fonte = ['youtube', 'local', 'misto', 'pluto'].includes(cfg.fonte) ? cfg.fonte : 'youtube';
                this.localVideos = this.localPlaylist();
                const local = this.localVideos.length ? { local: true } : null;
                let primary = null;
                if (fonte === 'pluto') {
                    primary = /^[0-9a-f]{24}$/.test(cfg.pluto || '') ? { pluto: cfg.pluto } : null;
                } else if (fonte !== 'local') {
                    primary = parseYouTube(cfg.youtube);
                }
                if (fonte !== 'local' && !primary) {
                    // misto sem link do YouTube (ou Pluto sem canal) vira só local
                    fonte = 'local';
                }
                if (fonte === 'local' && !local) {
                    return;
                }
                this.videoFonte = fonte;

                const tempo = parseInt(cfg.tempo, 10);
                this.ticketSeconds = tempo > 0 ? tempo : 10;
                this.videoMuted = !cfg.som;
                this.sources = {
                    primary,
                    // Pluto: a reserva é o YouTube configurado (fila Pluto → YouTube → locais)
                    reserve: !primary ? null
                        : primary.pluto ? (cfg.pluto_youtube !== false ? parseYouTube(cfg.youtube) : null)
                        : parseYouTube(cfg.reserva),
                    local,
                };
                this.currentSource = null;
                this.isLive = false;
                // Pluto é ao vivo: na reserva, o painel confere se ela voltou
                this.primaryIsLive = !!(primary && (primary.channel || primary.pluto));
                this.localIndex = 0;
                // até quando o YouTube fica de lado depois de falhar (cobrindo com os locais)
                this.youtubeDownUntil = 0;
                const minutos = parseInt(cfg.misto_minutos, 10);
                const porVez = parseInt(cfg.misto_videos, 10);
                const intercala = fonte === 'misto' || (fonte === 'pluto' && cfg.pluto_misto !== false);
                this.mixMinutes = intercala && local ? (minutos > 0 ? minutos : 10) : 0;
                this.mixBlock = porVez > 0 ? porVez : 1;

                this.videoMode = true;
                this.showTicket = false;
                this._watchdog = setInterval(() => this.videoWatchdog(), VIDEO_WATCHDOG_INTERVAL);

                if (fonte === 'local') {
                    // não depende de internet: nem carrega a API do YouTube
                    this.playSource('local');
                    return;
                }
                if (fonte === 'pluto') {
                    this.playSource('primary');
                    return;
                }

                this._videoApiTimer = setTimeout(() => {
                    if (!window.YT || !window.YT.Player) {
                        this.currentSource = 'primary';
                        this.sourceFailed('API do YouTube não carregou');
                    }
                }, VIDEO_API_TIMEOUT);

                const ready = () => {
                    clearTimeout(this._videoApiTimer);
                    // sem internet a API pode chegar depois que os locais já assumiram
                    if (this.currentSource === null) {
                        this.playSource('primary');
                    }
                };
                if (window.YT && window.YT.Player) {
                    ready();
                    return;
                }
                const previous = window.onYouTubeIframeAPIReady;
                window.onYouTubeIframeAPIReady = () => {
                    if (previous) previous();
                    ready();
                };
                const tag = document.createElement('script');
                tag.src = 'https://www.youtube.com/iframe_api';
                tag.onerror = () => {
                    clearTimeout(this._videoApiTimer);
                    this.currentSource = 'primary';
                    this.sourceFailed('falha ao baixar a API do YouTube');
                };
                document.head.appendChild(tag);
            },

            /** Cria um player do YouTube para a fonte dada dentro de `container`. */
            buildPlayer(src, container, muted, events) {
                const el = document.createElement('div');
                container.appendChild(el);

                const playerVars = {
                    autoplay: 1,
                    mute: muted ? 1 : 0,
                    controls: 0,
                    disablekb: 1,
                    fs: 0,
                    iv_load_policy: 3,
                    rel: 0,
                    playsinline: 1,
                    origin: window.location.origin,
                };
                let videoId;
                if (src.channel && src.video) {
                    // live do canal, já descoberta pelo servidor (resolveChannel)
                    videoId = src.video;
                } else if (src.channel) {
                    // reserva: o embed live_stream?channel= do YouTube
                    videoId = 'live_stream';
                    playerVars.channel = src.channel;
                } else if (src.list) {
                    playerVars.listType = 'playlist';
                    playerVars.list = src.list;
                    playerVars.loop = 1;
                } else {
                    videoId = src.video;
                    // loop de vídeo único exige playlist = o próprio vídeo
                    playerVars.loop = 1;
                    playerVars.playlist = src.video;
                }

                const options = {
                    width: '100%',
                    height: '100%',
                    host: 'https://www.youtube-nocookie.com',
                    playerVars,
                    events,
                };
                // playlist: sem videoId (a API recusa videoId vazio/undefined)
                if (videoId) {
                    options.videoId = videoId;
                }
                return new window.YT.Player(el, options);
            },

            /** Live = canal, ou vídeo que o YouTube marca como ao vivo. */
            detectLive(src, player) {
                if (src.channel) {
                    return true;
                }
                try {
                    const data = player.getVideoData();
                    return !!(data && data.isLive);
                } catch (e) {
                    return false;
                }
            },

            destroyPlayer(player) {
                try {
                    if (player) player.destroy();
                } catch (e) { /* ignora */ }
            },

            /** Troca o player principal para a fonte 'primary', 'reserve' ou 'local'. */
            playSource(which) {
                const src = this.sources[which];
                this.destroyPlayer(this.player);
                this.player = null;
                this.$refs.video.innerHTML = '';
                clearTimeout(this._mixTimer);
                this.currentSource = which;
                this.isLive = false;
                this.videoErrors = 0;
                this.lastVideoOkAt = Date.now();
                console.info('[painel] vídeo:', which, src);

                if (src && src.local) {
                    this.playLocal();
                    return;
                }
                if (this.mixMinutes) {
                    // misto: depois de N minutos de YouTube/Pluto, um bloco de vídeos locais
                    this._mixTimer = setTimeout(() => this.mixToLocal(), this.mixMinutes * 60 * 1000);
                }
                if (src && src.pluto) {
                    this.startPluto(which, src);
                    return;
                }
                if (!window.YT || !window.YT.Player) {
                    // fonte Pluto: a API do YouTube só é baixada quando a reserva entra
                    this.loadYouTubeApi()
                        .then(() => {
                            if (this.currentSource === which && !this.player) this.playYouTubeSource(which, src);
                        })
                        .catch((e) => {
                            if (this.currentSource === which && !this.player) this.sourceFailed(e.message);
                        });
                    return;
                }
                this.playYouTubeSource(which, src);
            },

            /** Baixa a API do YouTube uma vez (para quando ela não veio no início). */
            loadYouTubeApi() {
                if (window.YT && window.YT.Player) {
                    return Promise.resolve();
                }
                if (!this._ytPromise) {
                    this._ytPromise = new Promise((resolve, reject) => {
                        const falhou = (msg) => {
                            clearTimeout(timer);
                            this._ytPromise = null;
                            reject(new Error(msg));
                        };
                        const timer = setTimeout(() => falhou('API do YouTube não carregou'), VIDEO_API_TIMEOUT);
                        const previous = window.onYouTubeIframeAPIReady;
                        window.onYouTubeIframeAPIReady = () => {
                            if (previous) previous();
                            clearTimeout(timer);
                            resolve();
                        };
                        const tag = document.createElement('script');
                        tag.src = 'https://www.youtube.com/iframe_api';
                        tag.onerror = () => {
                            tag.remove();
                            falhou('falha ao baixar a API do YouTube');
                        };
                        document.head.appendChild(tag);
                    });
                }
                return this._ytPromise;
            },

            /** YouTube (vídeo, playlist ou canal) com a API já carregada. */
            playYouTubeSource(which, src) {
                if (src.channel) {
                    this.resolveChannel(src).then((live) => {
                        if (this.currentSource !== which || this.player) return;
                        if (live.semServidor) {
                            // sem resposta do servidor: tenta o embed do canal
                            this.startYouTube(which, { channel: src.channel });
                        } else if (!live.video) {
                            this.sourceFailed('canal sem transmissão ao vivo');
                        } else {
                            this.startYouTube(which, live);
                        }
                    });
                    return;
                }
                this.startYouTube(which, src);
            },

            /**
             * Canal do YouTube: pergunta ao servidor qual live está no ar e
             * devolve a fonte com o vídeo dela ({ channel, video }). O embed
             * live_stream?channel= falhava no painel; pelo ID do vídeo toca.
             * Se o servidor não responder, tenta o embed do canal mesmo.
             */
            resolveChannel(src) {
                const base = this.$el.dataset.liveUrl;
                if (!base) {
                    return Promise.resolve({ channel: src.channel, video: null, semServidor: true });
                }
                return fetch(base + '?canal=' + encodeURIComponent(src.channel), { cache: 'no-store' })
                    .then((r) => {
                        if (!r.ok) throw new Error('HTTP ' + r.status);
                        return r.json();
                    })
                    .then((d) => ({ channel: src.channel, video: d.video || null }))
                    .catch((e) => {
                        console.warn('[painel] live do canal:', e.message);
                        return { channel: src.channel, video: null, semServidor: true };
                    });
            },

            /** Monta o player do YouTube para a fonte (vídeo, playlist ou live). */
            startYouTube(which, src) {
                let player = null;
                const events = {
                    onReady: () => {
                        if (this.player !== player) return;
                        if (this.videoMuted) {
                            player.mute();
                        } else {
                            player.unMute();
                            player.setVolume(this.showTicket ? LIVE_DUCK_VOLUME : 100);
                        }
                        player.playVideo();
                    },
                    onStateChange: (e) => {
                        if (this.player !== player) return;
                        const S = window.YT.PlayerState;
                        if (e.data === S.PLAYING) {
                            this.videoErrors = 0;
                            this.lastVideoOkAt = Date.now();
                            this.isLive = this.detectLive(src, player);
                            if (which === 'primary' && this.isLive) {
                                this.primaryIsLive = true;
                            }
                            // vídeo gravado fica pausado enquanto a senha aparece; live não
                            if (this.showTicket && !this.isLive) {
                                player.pauseVideo();
                            }
                        } else if (e.data === S.ENDED) {
                            if (this.isLive || src.channel) {
                                this.sourceFailed('transmissão encerrada');
                            } else if (src.list) {
                                // garante o recomeço da playlist
                                player.playVideoAt(0);
                            }
                        }
                    },
                    onError: (e) => {
                        if (this.player !== player) return;
                        this.videoErrors++;
                        console.warn('[painel] YouTube erro', e.data, '(', this.videoErrors, ')');
                        if (src.list && this.videoErrors < VIDEO_MAX_ERRORS) {
                            // vídeo removido/privado/sem permissão de incorporar: pula
                            setTimeout(() => player.nextVideo(), 1000);
                        } else {
                            this.sourceFailed('erro ' + e.data + ' no player');
                        }
                    },
                };
                try {
                    player = this.buildPlayer(src, this.$refs.video, this.videoMuted, events);
                } catch (e) {
                    // sem isso a tela fica preta: não há player para o watchdog vigiar
                    console.error('[painel] não foi possível criar o player:', e.message);
                    setTimeout(() => this.sourceFailed('falha ao criar o player: ' + e.message), 0);
                    return;
                }
                this.player = player;
            },

            /* ── Pluto TV ──────────────────────────────────────── */

            /** Carrega o hls.js (public/js/hls.min.js) uma vez. */
            loadHls() {
                if (window.Hls) {
                    return Promise.resolve();
                }
                if (!this._hlsPromise) {
                    this._hlsPromise = new Promise((resolve, reject) => {
                        const tag = document.createElement('script');
                        tag.src = this.$el.dataset.hlsSrc;
                        tag.onload = () => resolve();
                        tag.onerror = () => {
                            this._hlsPromise = null;
                            tag.remove();
                            reject(new Error('hls.js não carregou'));
                        };
                        document.head.appendChild(tag);
                    });
                }
                return this._hlsPromise;
            },

            /**
             * Pede ao servidor uma sessão da Pluto TV para o canal do painel
             * (o boot da Pluto recusa CORS de páginas que não sejam localhost)
             * e devolve o endereço HLS e a validade da sessão.
             */
            plutoBoot() {
                const url = this.$el.dataset.plutoUrl;
                if (!url) {
                    return Promise.reject(new Error('painel sem rota da Pluto'));
                }
                const ctrl = window.AbortController ? new AbortController() : null;
                const timer = setTimeout(() => ctrl && ctrl.abort(), PLUTO_BOOT_TIMEOUT);
                return fetch(url, { cache: 'no-store', signal: ctrl ? ctrl.signal : undefined })
                    .then((r) => {
                        if (!r.ok) throw new Error('sessão HTTP ' + r.status);
                        return r.json();
                    })
                    .then((d) => {
                        if (!d.url) throw new Error('sessão sem endereço do canal');
                        return { url: d.url, refreshSec: parseInt(d.renovar, 10) || 4 * 3600 };
                    })
                    .finally(() => clearTimeout(timer));
            },

            /** Carrega o hls.js, abre a sessão e toca o canal. */
            startPluto(which, src) {
                Promise.all([this.loadHls(), this.plutoBoot()])
                    .then(([, sessao]) => {
                        if (this.currentSource !== which || this.player) return;
                        this.playPluto(which, sessao);
                    })
                    .catch((e) => {
                        if (this.currentSource !== which || this.player) return;
                        this.sourceFailed('Pluto TV: ' + (e.name === 'AbortError' ? 'sessão não respondeu' : e.message));
                    });
            },

            /**
             * Player HLS (<video> + hls.js) com a mesma interface do player
             * local. Canal da Pluto é ao vivo: segue tocando durante a senha.
             */
            playPluto(which, sessao) {
                const Hls = window.Hls;
                const video = document.createElement('video');
                video.muted = true;
                video.playsInline = true;
                video.setAttribute('playsinline', '');
                this.$refs.video.appendChild(video);

                let state = 3;
                let lastTime = -1;
                let lastAdvance = Date.now();
                let recoveries = 0;
                let hls = null;

                const player = {
                    pluto: true,
                    getPlayerState: () => {
                        if (state === 1 && !video.paused) {
                            // tocando mas a imagem não anda: travou
                            if (video.currentTime !== lastTime) {
                                lastTime = video.currentTime;
                                lastAdvance = Date.now();
                            } else if (Date.now() - lastAdvance > PLUTO_FROZEN) {
                                return 3;
                            }
                        }
                        return state;
                    },
                    playVideo: () => {
                        const p = video.play();
                        if (p && p.catch) {
                            p.catch((e) => console.warn('[painel] Pluto TV não tocou:', e.message));
                        }
                    },
                    pauseVideo: () => video.pause(),
                    setVolume: (v) => { video.volume = Math.max(0, Math.min(1, v / 100)); },
                    mute: () => { video.muted = true; },
                    unMute: () => { video.muted = false; },
                    destroy: () => {
                        clearTimeout(this._plutoRefresh);
                        try {
                            if (hls) hls.destroy();
                        } catch (e) { /* ignora */ }
                        video.pause();
                        video.removeAttribute('src');
                        video.load();
                        video.remove();
                    },
                };
                this.player = player;
                this.isLive = true;
                const isCurrent = () => this.player === player;

                const iniciar = () => {
                    if (!isCurrent()) return;
                    if (this.videoMuted) {
                        video.muted = true;
                    } else {
                        video.muted = false;
                        video.volume = this.showTicket ? LIVE_DUCK_VOLUME / 100 : 1;
                    }
                    player.playVideo();
                };

                video.addEventListener('playing', () => {
                    if (!isCurrent()) return;
                    state = 1;
                    recoveries = 0;
                    lastAdvance = Date.now();
                    this.lastVideoOkAt = Date.now();
                });
                video.addEventListener('pause', () => {
                    if (isCurrent()) state = 2;
                });
                video.addEventListener('waiting', () => {
                    if (isCurrent()) state = 3;
                });

                if (Hls && Hls.isSupported()) {
                    hls = new Hls({ liveSyncDurationCount: 3, backBufferLength: 30 });
                    hls.on(Hls.Events.MANIFEST_PARSED, iniciar);
                    hls.on(Hls.Events.ERROR, (ev, d) => {
                        if (!isCurrent() || !d.fatal) return;
                        console.warn('[painel] Pluto TV erro:', d.type, d.details);
                        if (recoveries < PLUTO_MAX_RECOVERIES && d.type === Hls.ErrorTypes.MEDIA_ERROR) {
                            recoveries++;
                            hls.recoverMediaError();
                        } else if (recoveries < PLUTO_MAX_RECOVERIES && d.type === Hls.ErrorTypes.NETWORK_ERROR
                            && d.details !== Hls.ErrorDetails.MANIFEST_LOAD_ERROR) {
                            recoveries++;
                            setTimeout(() => { if (isCurrent()) hls.startLoad(); }, 3000);
                        } else {
                            this.sourceFailed('Pluto TV: ' + d.details);
                        }
                    });
                    hls.loadSource(sessao.url);
                    hls.attachMedia(video);
                } else if (video.canPlayType('application/vnd.apple.mpegurl')) {
                    video.src = sessao.url;
                    video.addEventListener('loadedmetadata', iniciar, { once: true });
                    video.addEventListener('error', () => {
                        if (isCurrent()) this.sourceFailed('Pluto TV: erro no vídeo');
                    });
                } else {
                    setTimeout(() => this.sourceFailed('navegador sem suporte a HLS'), 0);
                    return;
                }

                // a sessão da Pluto vence: renova antes (fora da hora da senha)
                const renovar = () => {
                    if (!isCurrent()) return;
                    if (this.showTicket) {
                        this._plutoRefresh = setTimeout(renovar, 5000);
                        return;
                    }
                    console.info('[painel] Pluto TV: renovando a sessão');
                    this.playSource(which);
                };
                this._plutoRefresh = setTimeout(renovar, Math.max(600, sessao.refreshSec - 300) * 1000);
            },

            /** Misto: hora do bloco de vídeos locais (espera a senha sair da tela). */
            mixToLocal() {
                if (!this.videoMode || this.currentSource === 'local') {
                    return;
                }
                if (this.showTicket) {
                    this._mixTimer = setTimeout(() => this.mixToLocal(), 2000);
                    return;
                }
                this.playSource('local');
            },

            /**
             * Player de vídeo local (<video>) com a mesma interface usada do
             * player do YouTube: playVideo, pauseVideo, setVolume, mute,
             * unMute, getPlayerState (1 tocando, 2 pausado, 3 carregando,
             * 0 terminou, -1 sem vídeo) e destroy.
             */
            playLocal() {
                const video = document.createElement('video');
                video.muted = this.videoMuted;
                video.playsInline = true;
                video.preload = 'auto';
                video.setAttribute('playsinline', '');
                this.$refs.video.appendChild(video);

                let state = -1;
                const player = {
                    local: true,
                    getPlayerState: () => state,
                    playVideo: () => {
                        const p = video.play();
                        if (p && p.catch) {
                            p.catch((e) => console.warn('[painel] vídeo local não tocou:', e.message));
                        }
                    },
                    pauseVideo: () => video.pause(),
                    setVolume: (v) => { video.volume = Math.max(0, Math.min(1, v / 100)); },
                    mute: () => { video.muted = true; },
                    unMute: () => { video.muted = false; },
                    destroy: () => {
                        video.pause();
                        video.removeAttribute('src');
                        video.load();
                        video.remove();
                    },
                };
                this.player = player;
                this.localPlayed = 0;
                this.localErrors = 0;

                const isCurrent = () => this.player === player;
                video.addEventListener('playing', () => {
                    if (!isCurrent()) return;
                    state = 1;
                    this.localErrors = 0;
                    this.lastVideoOkAt = Date.now();
                    // vídeo fica pausado enquanto a senha aparece
                    if (this.showTicket) {
                        video.pause();
                    }
                });
                video.addEventListener('pause', () => {
                    if (isCurrent() && !video.ended) state = 2;
                });
                video.addEventListener('waiting', () => {
                    if (isCurrent()) state = 3;
                });
                video.addEventListener('ended', () => {
                    if (!isCurrent()) return;
                    state = 0;
                    this.localPlayed++;
                    this.localNext(player);
                });
                video.addEventListener('error', () => {
                    if (!isCurrent()) return;
                    const item = this.localVideos[this.localIndex];
                    this.localErrors++;
                    console.warn('[painel] vídeo local com erro:', item && item.nome, video.error && video.error.code);
                    if (this.localErrors >= this.localVideos.length) {
                        this.sourceFailed('nenhum vídeo local tocou');
                        return;
                    }
                    setTimeout(() => {
                        if (isCurrent()) this.localNext(player);
                    }, 1000);
                });

                player.load = (index) => {
                    this.localIndex = index % this.localVideos.length;
                    const item = this.localVideos[this.localIndex];
                    console.info('[painel] vídeo local:', item.nome);
                    state = 3;
                    this.lastVideoOkAt = Date.now();
                    video.src = item.url;
                    if (this.videoMuted) {
                        video.muted = true;
                    } else {
                        video.muted = false;
                        video.volume = 1;
                    }
                    if (!this.showTicket) {
                        player.playVideo();
                    }
                };
                player.load(this.localIndex);
            },

            /**
             * Fim (ou defeito) de um vídeo local: segue para o próximo, ou
             * devolve a tela ao YouTube — no misto, depois do bloco; quando os
             * locais só cobriam uma falha do YouTube, depois do tempo de espera.
             */
            localNext(player) {
                const next = this.localIndex + 1;
                const coberturaOuMisto = this.videoFonte !== 'local' && this.sources.primary;
                // sem intercalar, os locais só cobrem a falha: volta após cada vídeo
                const blocoAcabou = !this.mixMinutes || this.localPlayed >= this.mixBlock;
                if (coberturaOuMisto && blocoAcabou && Date.now() >= this.youtubeDownUntil) {
                    this.localIndex = next % this.localVideos.length;
                    if (!this.sources.primary.pluto && (!window.YT || !window.YT.Player)) {
                        // (na Pluto a API do YouTube é baixada quando precisar)
                        // a API do YouTube não carregou antes: recarrega para tentar de novo
                        window.location.reload();
                        return;
                    }
                    this.playSource('primary');
                    return;
                }
                player.load(next);
            },

            /**
             * A fonte atual não toca (erro, live encerrada, travada). Vai para a
             * reserva, se houver, e fica vigiando a volta da live; senão, para
             * os vídeos locais, se houver; senão, volta ao painel clássico.
             */
            sourceFailed(reason) {
                console.warn('[painel] vídeo (' + this.currentSource + ') parou:', reason);
                if (this.currentSource === 'primary' && this.sources.reserve) {
                    this.playSource('reserve');
                    if (this.primaryIsLive) {
                        this.scheduleLiveProbe();
                    }
                    return;
                }
                if (this.currentSource !== 'local' && this.sources.local) {
                    // YouTube fora: os locais cobrem e o YouTube é tentado de novo depois
                    this.youtubeDownUntil = Date.now() + VIDEO_RETRY_RELOAD;
                    this.playSource('local');
                    return;
                }
                this.videoFallback(reason);
            },

            /** Detecta player travado (carregando, offline, live sem sinal). */
            videoWatchdog() {
                const player = this.player;
                if (!this.videoMode || !player || !player.getPlayerState) {
                    return;
                }
                const state = player.getPlayerState();
                // 1 = tocando, 2 = pausado (por nós, durante a senha)
                if (state === 1 || state === 2) {
                    this.lastVideoOkAt = Date.now();
                } else if (Date.now() - this.lastVideoOkAt > VIDEO_STALL_TIMEOUT) {
                    this.sourceFailed('sem reproduzir há ' + Math.round(VIDEO_STALL_TIMEOUT / 1000) + 's (estado ' + state + ')');
                }
            },

            scheduleLiveProbe() {
                clearTimeout(this._probeTimer);
                this._probeTimer = setTimeout(() => this.probeLive(), LIVE_PROBE_INTERVAL);
            },

            /**
             * Enquanto toca a reserva, testa a live num player escondido e mudo;
             * se ela estiver no ar, volta para a live.
             */
            probeLive() {
                if (!this.videoMode || this.currentSource !== 'reserve') {
                    return;
                }
                const primary = this.sources.primary;
                if (primary.pluto) {
                    // Pluto: sessão nova e o canal responde = voltou
                    this.plutoBoot()
                        .then((sessao) => fetch(sessao.url, { cache: 'no-store' }))
                        .then((r) => {
                            if (!r.ok) throw new Error('HTTP ' + r.status);
                            if (!this.videoMode || this.currentSource !== 'reserve') return;
                            console.info('[painel] Pluto TV voltou');
                            this.playSource('primary');
                        })
                        .catch((e) => {
                            console.info('[painel] Pluto TV ainda fora:', e.message);
                            this.scheduleLiveProbe();
                        });
                    return;
                }
                if (primary.channel) {
                    this.resolveChannel(primary).then((live) => {
                        if (!this.videoMode || this.currentSource !== 'reserve') return;
                        if (live.video) {
                            // o servidor viu a live no ar: volta para ela
                            console.info('[painel] live voltou ao ar');
                            this.playSource('primary');
                        } else {
                            this.scheduleLiveProbe();
                        }
                    });
                    return;
                }
                const src = primary;
                const box = document.createElement('div');
                box.style.cssText = 'position:fixed;left:-10000px;top:0;width:320px;height:180px;';
                document.body.appendChild(box);

                let done = false;
                let probe = null;
                const finish = (ok) => {
                    if (done) return;
                    done = true;
                    clearTimeout(timer);
                    this.destroyPlayer(probe);
                    box.remove();
                    if (ok && this.videoMode && this.currentSource === 'reserve') {
                        console.info('[painel] live voltou ao ar');
                        this.playSource('primary');
                    } else {
                        this.scheduleLiveProbe();
                    }
                };
                const timer = setTimeout(() => finish(false), LIVE_PROBE_TIMEOUT);

                try {
                    probe = this.buildPlayer(src, box, true, {
                    onReady: () => { probe.mute(); probe.playVideo(); },
                    onStateChange: (e) => {
                        if (e.data === window.YT.PlayerState.PLAYING) {
                            finish(this.detectLive(src, probe));
                        }
                    },
                    onError: () => finish(false),
                    });
                } catch (e) {
                    finish(false);
                }
            },

            /** Sem internet/vídeo: volta ao painel clássico e tenta de novo mais tarde. */
            videoFallback(reason) {
                if (!this.videoMode) {
                    return;
                }
                console.warn('[painel] modo vídeo desativado:', reason);
                clearTimeout(this._videoApiTimer);
                clearTimeout(this._ticketTimer);
                clearTimeout(this._probeTimer);
                clearTimeout(this._mixTimer);
                clearInterval(this._watchdog);
                this.videoMode = false;
                this.showTicket = true;
                this.destroyPlayer(this.player);
                this.player = null;
                setTimeout(() => window.location.reload(), VIDEO_RETRY_RELOAD);
            },

            /**
             * Mostra a senha chamada por alguns segundos e volta ao vídeo.
             * Vídeo gravado pausa e continua de onde parou; live segue rodando
             * por baixo (com o volume baixo, se tiver som) para não atrasar.
             */
            announceTicket() {
                if (!this.videoMode) {
                    return;
                }
                this.showTicket = true;
                const player = this.player;
                if (player && player.pauseVideo) {
                    if (!this.isLive) {
                        player.pauseVideo();
                    } else if (!this.videoMuted) {
                        player.setVolume(LIVE_DUCK_VOLUME);
                    }
                }
                clearTimeout(this._ticketTimer);
                const voltarAoVideo = () => {
                    // a senha fica na tela enquanto a voz ainda está falando
                    if (this._vozTocando) {
                        this._ticketTimer = setTimeout(voltarAoVideo, 1000);
                        return;
                    }
                    this.showTicket = false;
                    const p = this.player;
                    if (p && p.playVideo) {
                        if (!this.videoMuted) {
                            p.setVolume(100);
                        }
                        p.playVideo();
                    }
                };
                this._ticketTimer = setTimeout(voltarAoVideo, this.ticketSeconds * 1000);
            },

            connectSSE() {
                this.disconnectSSE();

                if (!this.mercureUrl) {
                    console.warn('[painel] mercureUrl not configured, falling back to polling');
                    this._startPolling();
                    return;
                }

                try {
                    // mercureUrl costuma vir relativo (/.well-known/mercure)
                    const url = new URL(this.mercureUrl, window.location.href);
                    url.searchParams.append('topic', '/unidades/' + this.unidadeId + '/painel');
                    url.searchParams.append('topic', '/paineis');
                    eventSource = new EventSource(url.toString());
                    eventSource.onopen = () => {
                        sseRetries = 0;
                    };
                    eventSource.onmessage = () => {
                        sseRetries = 0;
                        this.fetchData();
                    };
                    eventSource.onerror = () => {
                        sseRetries++;
                        if (sseRetries >= SSE_MAX_RETRIES) {
                            console.warn('[painel] SSE failed after', sseRetries, 'attempts, falling back to polling');
                            this.disconnectSSE();
                            this._startPolling();
                        } else {
                            console.warn('[painel] SSE error (attempt', sseRetries, '), reconnecting in', RECONNECT_DELAY, 'ms');
                            this.disconnectSSE();
                            this._reconnectTimer = setTimeout(() => { this.connectSSE(); }, RECONNECT_DELAY);
                        }
                    };
                } catch (e) {
                    console.warn('[painel] EventSource error:', e.message);
                    this._startPolling();
                }
            },

            _startPolling() {
                this.fetchData();
                this._pollInterval = setInterval(() => { this.fetchData(); }, POLL_INTERVAL);
                // Periodically attempt SSE reconnect from polling mode
                this._sseRetryTimer = setTimeout(() => {
                    if (this._pollInterval) {
                        console.info('[painel] Retrying SSE from polling mode');
                        sseRetries = 0;
                        this.connectSSE();
                    }
                }, SSE_RETRY_FROM_POLL);
            },

            disconnectSSE() {
                if (eventSource) { 
                    eventSource.close();
                    eventSource = null;
                }
                if (this._pollInterval) { clearInterval(this._pollInterval); this._pollInterval = null; }
                if (this._reconnectTimer) { clearTimeout(this._reconnectTimer); this._reconnectTimer = null; }
                if (this._sseRetryTimer) { clearTimeout(this._sseRetryTimer); this._sseRetryTimer = null; }
            },
        },

        mounted() {
            this.updateClock();
            setInterval(() => { this.updateClock(); }, 1000);

            this.startPanel({...this.$el.dataset});
            this.startVideo();
        },

        beforeDestroy() {
            this.disconnectSSE();
        },
    });
}());
