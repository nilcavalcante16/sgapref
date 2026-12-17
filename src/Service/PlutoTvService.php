<?php

declare(strict_types=1);

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Lista de canais da Pluto TV no Brasil, para escolher no admin (SGAPref).
 *
 * A Pluto TV não tem embed nem API pública: os endereços abaixo são os que o
 * site pluto.tv usa. O servidor monta a lista de canais (guardada por algumas
 * horas; se a Pluto não responder, o admin mostra só o canal já salvo) e abre
 * a sessão do painel: o boot da Pluto só aceita CORS de localhost, então o
 * navegador da TV não consegue abri-la sozinho. O token fica preso ao IP
 * público, que é o mesmo da VM e das TVs (mesma saída de internet).
 */
class PlutoTvService
{
    public const CANAL_REGEX = '/^[0-9a-f]{24}$/';

    private const BOOT_URL = 'https://boot.pluto.tv/v4/start';
    private const CANAIS_URL = 'https://service-channels.clusters.pluto.tv/v2/guide/channels';
    private const CATEGORIAS_URL = 'https://service-channels.clusters.pluto.tv/v2/guide/categories';
    private const CACHE_OK = 6 * 3600;
    private const CACHE_FALHA = 120;
    private const USER_AGENT = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Canais agrupados por categoria, na ordem da Pluto. Vazio se a Pluto não
     * respondeu.
     *
     * @return array<string, list<array{id: string, nome: string, numero: int}>>
     */
    public function canaisPorCategoria(): array
    {
        return $this->dados()['grupos'];
    }

    /** @return array{grupos: array<string, list<array{id: string, nome: string, numero: int}>>, slugs: array<string, string>} */
    private function dados(): array
    {
        return $this->cache->get('sgapref_pluto_canais_br', function (ItemInterface $item): array {
            $dados = $this->consulta();
            $item->expiresAfter($dados['grupos'] ? self::CACHE_OK : self::CACHE_FALHA);

            return $dados;
        });
    }

    /**
     * Abre uma sessão na Pluto e devolve o endereço HLS do canal e em quantos
     * segundos renovar. null se a Pluto não respondeu.
     *
     * @return array{url: string, renovar: int}|null
     */
    public function sessao(string $canal, string $clientId): ?array
    {
        if (!preg_match(self::CANAL_REGEX, $canal)) {
            return null;
        }
        try {
            $boot = $this->boot($clientId, $canal);
        } catch (\Throwable $e) {
            $this->logger->warning('Pluto TV: falha ao abrir sessão', ['canal' => $canal, 'erro' => $e->getMessage()]);

            return null;
        }
        $stitcher = (string) ($boot['servers']['stitcher'] ?? '');
        $params = (string) ($boot['stitcherParams'] ?? '');
        $token = (string) ($boot['sessionToken'] ?? '');
        if (!str_starts_with($stitcher, 'https://') || $params === '' || $token === '') {
            $this->logger->warning('Pluto TV: sessão incompleta', ['canal' => $canal]);

            return null;
        }

        return [
            'url' => $stitcher . '/v2/stitch/hls/channel/' . $canal . '/master.m3u8?' . $params
                . '&jwt=' . rawurlencode($token) . '&masterJWTPassthrough=true',
            'renovar' => max(600, (int) ($boot['refreshInSec'] ?? 0) ?: 4 * 3600),
        ];
    }

    /** @return array<string, mixed> */
    private function boot(string $clientId, ?string $canal = null): array
    {
        $query = [
            'appName' => 'web',
            'appVersion' => '9.0.0',
            'deviceVersion' => '130.0.0',
            'deviceModel' => 'web',
            'deviceMake' => 'firefox',
            'deviceType' => 'web',
            'clientID' => $clientId,
            'clientModelNumber' => '1.0.0',
            'serverSideAds' => 'false',
        ];
        if ($canal !== null) {
            $query['channelID'] = $canal;
        }

        return $this->httpClient->request('GET', self::BOOT_URL, [
            'headers' => ['User-Agent' => self::USER_AGENT],
            'query' => $query,
            'timeout' => 10,
        ])->toArray();
    }

    /** Nome do canal, se ele estiver na lista. */
    public function nome(string $id): ?string
    {
        foreach ($this->canaisPorCategoria() as $canais) {
            foreach ($canais as $canal) {
                if ($canal['id'] === $id) {
                    return $canal['nome'];
                }
            }
        }

        return null;
    }

    /**
     * Aceita o ID do canal (24 caracteres hexadecimais) ou um link do site
     * (pluto.tv/br/live-tv/<id ou nome-do-canal>). Devolve o ID ou null.
     */
    public function parse(string $value): ?string
    {
        $value = trim($value);
        if (preg_match(self::CANAL_REGEX, $value)) {
            return $value;
        }
        if (!preg_match('#^https?://(?:www\.)?pluto\.tv/.*live-tv/([\w-]+)#i', $value, $m)) {
            return null;
        }
        if (preg_match(self::CANAL_REGEX, $m[1])) {
            return $m[1];
        }
        // link pelo nome do canal: procura o slug na lista
        $slug = strtolower($m[1]);
        foreach ($this->dados()['slugs'] as $id => $s) {
            if ($s === $slug) {
                return $id;
            }
        }

        return null;
    }

    /** @return array{grupos: array<string, list<array{id: string, nome: string, numero: int}>>, slugs: array<string, string>} */
    private function consulta(): array
    {
        try {
            $boot = $this->boot(bin2hex(random_bytes(16)));
            $token = (string) ($boot['sessionToken'] ?? '');
            if ($token === '') {
                throw new \RuntimeException('sem sessionToken');
            }
            $opcoes = [
                'headers' => ['User-Agent' => self::USER_AGENT, 'Authorization' => 'Bearer ' . $token],
                'timeout' => 15,
            ];
            $canais = $this->httpClient->request('GET', self::CANAIS_URL, $opcoes + [
                'query' => ['channelIds' => '', 'offset' => 0, 'limit' => 1000, 'sort' => 'number:asc'],
            ])->toArray()['data'] ?? [];
            $categorias = $this->httpClient->request('GET', self::CATEGORIAS_URL, $opcoes)->toArray()['data'] ?? [];
        } catch (\Throwable $e) {
            $this->logger->warning('Pluto TV: falha ao listar canais', ['erro' => $e->getMessage()]);

            return ['grupos' => [], 'slugs' => []];
        }

        $porId = [];
        $slugs = [];
        foreach ($canais as $c) {
            $id = (string) ($c['id'] ?? '');
            if (!preg_match(self::CANAL_REGEX, $id) || empty($c['name'])) {
                continue;
            }
            $porId[$id] = ['id' => $id, 'nome' => (string) $c['name'], 'numero' => (int) ($c['number'] ?? 0)];
            $slugs[$id] = strtolower((string) ($c['slug'] ?? ''));
        }

        $grupos = [];
        $usados = [];
        foreach ($categorias as $cat) {
            $lista = [];
            foreach ((array) ($cat['channelIDs'] ?? []) as $id) {
                if (isset($porId[$id])) {
                    $lista[] = $porId[$id];
                    $usados[$id] = true;
                }
            }
            if ($lista) {
                usort($lista, fn (array $a, array $b) => $a['numero'] <=> $b['numero']);
                $grupos[(string) ($cat['name'] ?? 'Outros')] = $lista;
            }
        }
        $resto = array_values(array_filter($porId, fn (array $c) => !isset($usados[$c['id']])));
        if ($resto) {
            $grupos['Outros'] = array_merge($grupos['Outros'] ?? [], $resto);
        }

        return ['grupos' => $grupos, 'slugs' => $slugs];
    }
}
