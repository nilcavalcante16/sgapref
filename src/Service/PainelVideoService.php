<?php

declare(strict_types=1);

namespace App\Service;

use Novosga\Entity\PainelInterface;
use Novosga\Repository\PainelMetadataRepositoryInterface;

/**
 * Configuração do modo vídeo (YouTube) de cada painel — Prefeitura de
 * Pereira Barreto. Fica nos metadados do painel (paineis_metadata), fora das
 * configurações do módulo novosga/panel-bundle.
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

    public function __construct(
        private readonly PainelMetadataRepositoryInterface $metadataRepository,
    ) {
    }

    /**
     * @return array{ativo: bool, youtube: string, reserva: string, tempo: int, som: bool}|null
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
     * @param array<string,mixed> $value
     * @return array{ativo: bool, youtube: string, reserva: string, tempo: int, som: bool}
     */
    public static function normalize(array $value): array
    {
        $tempo = (int) ($value['tempo'] ?? self::TEMPO_PADRAO);

        return [
            'ativo' => (bool) ($value['ativo'] ?? false),
            'youtube' => trim((string) ($value['youtube'] ?? '')),
            'reserva' => trim((string) ($value['reserva'] ?? '')),
            'tempo' => max(self::TEMPO_MIN, min(self::TEMPO_MAX, $tempo ?: self::TEMPO_PADRAO)),
            'som' => (bool) ($value['som'] ?? false),
        ];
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
