<?php

declare(strict_types=1);

namespace App\Service;

use Novosga\Entity\PainelInterface;
use Novosga\Repository\PainelMetadataRepositoryInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Configuração do modo vídeo de cada painel — Prefeitura de Pereira Barreto.
 * Fica nos metadados do painel (paineis_metadata), fora das configurações do
 * módulo novosga/panel-bundle.
 *
 * Fontes: YouTube, vídeos locais (pasta public/videos, que na produção é a
 * pasta /opt/novosga/videos da VM), misto (YouTube com vídeos locais
 * intercalados) ou um canal da Pluto TV.
 *
 * Enquanto nunca foi salva, o painel continua aceitando os parâmetros da URL
 * (?youtube=, ?reserva=, ?tempo=, ?som=1). Depois de salva, vale a do admin.
 */
class PainelVideoService
{
    private const NAMESPACE = 'sgapref.panel';
    private const NAME = 'video';

    public const TEMPO_PADRAO = 10;
    public const TEMPO_MIN = 3;
    public const TEMPO_MAX = 60;

    public const FONTE_YOUTUBE = 'youtube';
    public const FONTE_LOCAL = 'local';
    public const FONTE_MISTO = 'misto';
    public const FONTE_PLUTO = 'pluto';
    public const FONTES = [self::FONTE_YOUTUBE, self::FONTE_LOCAL, self::FONTE_MISTO, self::FONTE_PLUTO];

    /** Misto: minutos de YouTube entre um bloco de vídeos locais e outro. */
    public const MISTO_MINUTOS_PADRAO = 10;
    public const MISTO_MINUTOS_MIN = 1;
    public const MISTO_MINUTOS_MAX = 180;
    /** Misto: quantos vídeos locais tocam em cada bloco. */
    public const MISTO_VIDEOS_PADRAO = 1;
    public const MISTO_VIDEOS_MIN = 1;
    public const MISTO_VIDEOS_MAX = 50;

    /** Formatos que o navegador toca sem plugin. */
    public const EXTENSOES_LOCAIS = ['mp4', 'm4v', 'webm', 'ogv'];

    public function __construct(
        private readonly PainelMetadataRepositoryInterface $metadataRepository,
        #[Autowire('%kernel.project_dir%/public/videos')]
        private readonly string $videosDir,
    ) {
    }

    /**
     * @return array{ativo: bool, fonte: string, youtube: string, reserva: string, pluto: string, pluto_nome: string, pluto_youtube: bool, pluto_misto: bool, tempo: int, som: bool, misto_minutos: int, misto_videos: int}|null
     *         null quando nunca foi configurado no admin
     */
    public function load(PainelInterface $painel): ?array
    {
        $meta = $this->metadataRepository->get($painel, self::NAMESPACE, self::NAME);
        $value = $meta?->getValue();
        if (!is_array($value)) {
            return null;
        }

        return self::normalize($value);
    }

    /**
     * @param array<string,mixed> $config
     */
    public function save(PainelInterface $painel, array $config): void
    {
        $this->metadataRepository->set($painel, self::NAMESPACE, self::NAME, self::normalize($config));
    }

    /**
     * Configuração salva antes de existir "fonte" vale como YouTube.
     *
     * @param array<string,mixed> $value
     * @return array{ativo: bool, fonte: string, youtube: string, reserva: string, pluto: string, pluto_nome: string, pluto_youtube: bool, pluto_misto: bool, tempo: int, som: bool, misto_minutos: int, misto_videos: int}
     */
    public static function normalize(array $value): array
    {
        $tempo = (int) ($value['tempo'] ?? self::TEMPO_PADRAO);
        $fonte = (string) ($value['fonte'] ?? self::FONTE_YOUTUBE);
        $minutos = (int) ($value['misto_minutos'] ?? self::MISTO_MINUTOS_PADRAO);
        $videos = (int) ($value['misto_videos'] ?? self::MISTO_VIDEOS_PADRAO);
        $pluto = trim((string) ($value['pluto'] ?? ''));
        if (!preg_match(PlutoTvService::CANAL_REGEX, $pluto)) {
            $pluto = '';
        }

        return [
            'ativo' => (bool) ($value['ativo'] ?? false),
            'fonte' => in_array($fonte, self::FONTES, true) ? $fonte : self::FONTE_YOUTUBE,
            'youtube' => trim((string) ($value['youtube'] ?? '')),
            'reserva' => trim((string) ($value['reserva'] ?? '')),
            'pluto' => $pluto,
            'pluto_nome' => $pluto !== '' ? trim((string) ($value['pluto_nome'] ?? '')) : '',
            // Pluto: se ela não abrir, o YouTube do campo "youtube"; e vídeos locais intercalados
            'pluto_youtube' => (bool) ($value['pluto_youtube'] ?? true),
            'pluto_misto' => (bool) ($value['pluto_misto'] ?? true),
            'tempo' => max(self::TEMPO_MIN, min(self::TEMPO_MAX, $tempo ?: self::TEMPO_PADRAO)),
            'som' => (bool) ($value['som'] ?? false),
            'misto_minutos' => max(self::MISTO_MINUTOS_MIN, min(self::MISTO_MINUTOS_MAX, $minutos ?: self::MISTO_MINUTOS_PADRAO)),
            'misto_videos' => max(self::MISTO_VIDEOS_MIN, min(self::MISTO_VIDEOS_MAX, $videos ?: self::MISTO_VIDEOS_PADRAO)),
        ];
    }

    /**
     * Vídeos da pasta local, em ordem natural de nome (01-..., 02-...).
     * Só arquivos comuns com extensão de vídeo; ocultos são ignorados.
     *
     * @return list<array{nome: string, tamanho: int}>
     */
    public function listLocal(): array
    {
        if (!is_dir($this->videosDir)) {
            return [];
        }
        $files = @scandir($this->videosDir);
        if ($files === false) {
            return [];
        }

        $videos = [];
        foreach ($files as $nome) {
            if ($nome === '' || $nome[0] === '.') {
                continue;
            }
            $ext = strtolower(pathinfo($nome, PATHINFO_EXTENSION));
            if (!in_array($ext, self::EXTENSOES_LOCAIS, true)) {
                continue;
            }
            $path = $this->videosDir . '/' . $nome;
            if (!is_file($path)) {
                continue;
            }
            $videos[] = ['nome' => $nome, 'tamanho' => (int) filesize($path)];
        }
        usort($videos, fn (array $a, array $b) => strnatcasecmp($a['nome'], $b['nome']));

        return $videos;
    }

    /**
     * Lista para o painel: só o nome e o caminho relativo (videos/<nome>).
     *
     * @return list<array{nome: string, caminho: string}>
     */
    public function playlistLocal(): array
    {
        return array_map(fn (array $v) => [
            'nome' => $v['nome'],
            'caminho' => 'videos/' . rawurlencode($v['nome']),
        ], $this->listLocal());
    }

    /** Fonte usa YouTube (youtube ou misto; na Pluto, como reserva). */
    public static function usaYoutube(array $config): bool
    {
        return in_array($config['fonte'] ?? self::FONTE_YOUTUBE, [self::FONTE_YOUTUBE, self::FONTE_MISTO], true);
    }

    /** Pluto com o YouTube como reserva (só se o campo do YouTube estiver preenchido). */
    public static function plutoComYoutube(array $config): bool
    {
        return ($config['fonte'] ?? null) === self::FONTE_PLUTO
            && ($config['pluto_youtube'] ?? true)
            && trim((string) ($config['youtube'] ?? '')) !== '';
    }

    /** Fonte usa vídeos locais (local ou misto). */
    public static function usaLocal(array $config): bool
    {
        return in_array($config['fonte'] ?? self::FONTE_YOUTUBE, [self::FONTE_LOCAL, self::FONTE_MISTO], true);
    }

    /**
     * Mesma interpretação do public/js/painel.js (parseYouTube): aceita link
     * de playlist, vídeo, live, youtu.be, /embed/, /shorts/, /channel/UC...,
     * ou só o ID. Usado para validar o que é digitado no admin.
     *
     * @return array{tipo: 'list'|'video'|'channel', id: string}|null
     */
    public static function parseYouTube(string $value): ?array
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        if (preg_match('#^https?://#i', $value)) {
            $parts = parse_url($value);
            if ($parts === false) {
                return null;
            }
            parse_str($parts['query'] ?? '', $query);
            $path = $parts['path'] ?? '/';

            if (!empty($query['channel']) && is_string($query['channel'])) {
                return ['tipo' => 'channel', 'id' => $query['channel']];
            }
            if (!empty($query['list']) && is_string($query['list'])) {
                return ['tipo' => 'list', 'id' => $query['list']];
            }
            if (!empty($query['v']) && is_string($query['v'])) {
                return ['tipo' => 'video', 'id' => $query['v']];
            }
            if (preg_match('#^/channel/(UC[\w-]{22})#', $path, $m)) {
                return ['tipo' => 'channel', 'id' => $m[1]];
            }
            if (preg_match('#(?:/embed/|/shorts/|/live/|^/)([\w-]{11})(?:$|[/?])#', $path, $m)) {
                return ['tipo' => 'video', 'id' => $m[1]];
            }

            return null;
        }

        if (preg_match('/^UC[\w-]{22}$/', $value)) {
            return ['tipo' => 'channel', 'id' => $value];
        }
        if (preg_match('/^[\w-]{11}$/', $value)) {
            return ['tipo' => 'video', 'id' => $value];
        }
        if (preg_match('/^[\w-]{12,}$/', $value)) {
            return ['tipo' => 'list', 'id' => $value];
        }

        return null;
    }

    /** Link de canal por @nome não pode ser usado em embed. */
    public static function isHandleLink(string $value): bool
    {
        return (bool) preg_match('#^https?://[^/]*youtube\.com/(@|c/|user/)#i', trim($value));
    }
}
