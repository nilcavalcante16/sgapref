<?php

declare(strict_types=1);

namespace App\Twig;

use App\Service\PainelVideoService;
use Novosga\Entity\PainelInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * painel_video(painel): configuração de vídeo salva no admin, ou null.
 * Usado nas telas do módulo Painel sobrescritas em templates/bundles.
 */
class PainelVideoExtension extends AbstractExtension
{
    public function __construct(
        private readonly PainelVideoService $videoService,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('painel_video', $this->painelVideo(...)),
        ];
    }

    /**
     * @return array{ativo: bool, fonte: string, youtube: string, reserva: string, pluto: string, pluto_nome: string, pluto_youtube: bool, pluto_misto: bool, tempo: int, som: bool, misto_minutos: int, misto_videos: int}|null
     */
    public function painelVideo(PainelInterface $painel): ?array
    {
        return $painel->getId() ? $this->videoService->load($painel) : null;
    }
}
