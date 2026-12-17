<?php

declare(strict_types=1);

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Descobre qual live está no ar num canal do YouTube (SGAPref).
 *
 * O embed "live_stream?channel=UC..." não toca no painel; pelo ID do vídeo da
 * live toca. A página /channel/UC.../live do YouTube aponta (link canonical)
 * para o vídeo que está ao vivo. Resultado guardado por alguns minutos, para
 * vários painéis não consultarem o YouTube a cada vez.
 */
class YoutubeLiveService
{
    public const CANAL_REGEX = '/^UC[\w-]{22}$/';

    private const CACHE_NO_AR = 120;
    private const CACHE_FORA_DO_AR = 60;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** ID do vídeo ao vivo no canal, ou null se não houver live no ar. */
    public function videoAoVivo(string $canal): ?string
    {
        if (!preg_match(self::CANAL_REGEX, $canal)) {
            return null;
        }

        return $this->cache->get('sgapref_yt_live_' . $canal, function (ItemInterface $item) use ($canal): ?string {
            $video = $this->consulta($canal);
            $item->expiresAfter($video ? self::CACHE_NO_AR : self::CACHE_FORA_DO_AR);

            return $video;
        });
    }

    private function consulta(string $canal): ?string
    {
        try {
            $html = $this->httpClient->request('GET', 'https://www.youtube.com/channel/' . $canal . '/live', [
                'headers' => [
                    'User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36',
                    'Accept-Language' => 'pt-BR,pt;q=0.9',
                ],
                'timeout' => 10,
            ])->getContent();
        } catch (\Throwable $e) {
            $this->logger->warning('YouTube live: falha ao consultar o canal', ['canal' => $canal, 'erro' => $e->getMessage()]);

            return null;
        }

        if (!preg_match('#<link rel="canonical" href="https://www\.youtube\.com/watch\?v=([\w-]{11})"#', $html, $m)) {
            return null;   // sem live: o canonical aponta para o canal
        }
        // A página varia: às vezes traz "isLiveNow", às vezes só "isLive" (de
        // videoDetails). Live agendada ou já encerrada não tem nenhum dos dois.
        if (!str_contains($html, '"isLiveNow":true') && !str_contains($html, '"isLive":true')) {
            return null;
        }

        return $m[1];
    }
}
