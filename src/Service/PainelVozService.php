<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\PainelSenha;
use Novosga\Entity\PainelInterface;
use Novosga\Repository\PainelMetadataRepositoryInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Leitura da senha em voz alta no painel — Prefeitura de Pereira Barreto.
 *
 * A frase ("Senha á, doze. Guichê, um.") é sintetizada pelo serviço Piper
 * (container próprio, docker/piper, só na rede interna) e guardada em cache
 * por texto, então a mesma chamada sai na hora da segunda vez em diante.
 * A configuração (ligada, repetir) fica nos metadados do painel.
 */
class PainelVozService
{
    private const NAMESPACE = 'sgapref.panel';
    private const NAME = 'voz';

    /** Um pouco mais devagar que o normal, para entender bem no salão. */
    private const LENGTH_SCALE = 1.1;
    private const TIMEOUT = 8.0;

    /** Nome das letras, para não serem lidas como palavra ("A" virar artigo). */
    private const LETRAS = [
        'A' => 'á', 'B' => 'bê', 'C' => 'cê', 'D' => 'dê', 'E' => 'é', 'F' => 'éfe',
        'G' => 'gê', 'H' => 'agá', 'I' => 'í', 'J' => 'jóta', 'K' => 'cá', 'L' => 'éle',
        'M' => 'ême', 'N' => 'ene', 'O' => 'ó', 'P' => 'pê', 'Q' => 'quê', 'R' => 'érre',
        'S' => 'ésse', 'T' => 'tê', 'U' => 'ú', 'V' => 'vê', 'W' => 'dáblio', 'X' => 'xis',
        'Y' => 'ípsilon', 'Z' => 'zê',
    ];

    public function __construct(
        private readonly PainelMetadataRepositoryInterface $metadataRepository,
        private readonly HttpClientInterface $httpClient,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(default::PAINEL_VOZ_URL)%')]
        private readonly ?string $piperUrl,
        #[Autowire('%kernel.cache_dir%/painel-voz')]
        private readonly string $cacheDir,
    ) {
    }

    /**
     * @return array{ativo: bool, repetir: bool}|null null quando nunca foi configurada
     */
    public function load(PainelInterface $painel): ?array
    {
        $value = $this->metadataRepository->get($painel, self::NAMESPACE, self::NAME)?->getValue();

        return is_array($value) ? self::normalize($value) : null;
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
     * @return array{ativo: bool, repetir: bool}
     */
    public static function normalize(array $value): array
    {
        return [
            'ativo' => (bool) ($value['ativo'] ?? false),
            'repetir' => (bool) ($value['repetir'] ?? false),
        ];
    }

    /** O serviço de voz está configurado neste servidor. */
    public function disponivel(): bool
    {
        return (string) $this->piperUrl !== '';
    }

    /** Frase lida na chamada: "Senha á, doze. Guichê, um." */
    public static function texto(PainelSenha $senha): string
    {
        $sigla = '';
        foreach (mb_str_split(mb_strtoupper(trim((string) $senha->getSiglaSenha()))) as $c) {
            $sigla .= ' ' . (self::LETRAS[$c] ?? $c);
        }
        $local = trim((string) $senha->getLocal()) ?: 'Guichê';

        return sprintf(
            'Senha%s, %d. %s, %d.',
            $sigla,
            (int) $senha->getNumeroSenha(),
            $local,
            (int) $senha->getNumeroLocal(),
        );
    }

    /**
     * Caminho do WAV com a frase, gerando no Piper se ainda não estiver em
     * cache. Null se o serviço de voz não estiver disponível.
     */
    public function audio(string $texto): ?string
    {
        if (!$this->disponivel()) {
            return null;
        }

        $arquivo = $this->cacheDir . '/' . sha1(self::LENGTH_SCALE . '|' . $texto) . '.wav';
        if (is_file($arquivo)) {
            return $arquivo;
        }

        try {
            $response = $this->httpClient->request('POST', rtrim((string) $this->piperUrl, '/') . '/synthesize', [
                'json' => ['text' => $texto, 'length_scale' => self::LENGTH_SCALE],
                'timeout' => self::TIMEOUT,
            ]);
            $wav = $response->getContent();
        } catch (\Throwable $e) {
            $this->logger->warning('Voz do painel: falha no Piper', ['erro' => $e->getMessage()]);

            return null;
        }

        if (!str_starts_with($wav, 'RIFF')) {
            $this->logger->warning('Voz do painel: resposta do Piper não é WAV');

            return null;
        }

        if (!is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0775, true);
        }
        // grava em arquivo temporário e renomeia: duas TVs pedindo juntas não leem arquivo pela metade
        $tmp = $arquivo . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $wav) === false || !@rename($tmp, $arquivo)) {
            @unlink($tmp);
            $this->logger->warning('Voz do painel: não foi possível gravar o cache', ['dir' => $this->cacheDir]);

            return null;
        }

        return $arquivo;
    }
}
