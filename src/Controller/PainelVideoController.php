<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\PainelVideoService;
use App\Service\PainelVozService;
use App\Service\PlutoTvService;
use Novosga\Entity\PainelInterface;
use Novosga\Entity\UsuarioInterface;
use Novosga\Service\PainelServiceInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Tela de configuração do vídeo (YouTube, vídeos locais, misto ou Pluto TV) do painel — Prefeitura de Pereira
 * Barreto. Fica sob /novosga.panel, então o AccessListener já exige o módulo
 * Painel (ou admin), como as demais telas do módulo.
 */
#[Route('/novosga.panel/{id}/video', name: 'pmpb_painel_video', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
class PainelVideoController extends AbstractController
{
    public function __invoke(
        Request $request,
        PainelServiceInterface $painelService,
        PainelVideoService $videoService,
        PainelVozService $vozService,
        PlutoTvService $plutoService,
        int $id,
    ): Response {
        /** @var UsuarioInterface */
        $usuario = $this->getUser();
        $unidade = $usuario->getLotacao()?->getUnidade();

        /** @var PainelInterface|null */
        $painel = $painelService->getById($id);
        if (!$painel || !$unidade || $painel->getUnidade()?->getId() !== $unidade->getId()) {
            throw $this->createNotFoundException();
        }

        $saved = $videoService->load($painel);
        $config = $saved ?? PainelVideoService::normalize([]);
        $errors = [];
        $locais = $videoService->listLocal();
        $voz = $vozService->load($painel) ?? PainelVozService::normalize([]);
        $plutoLink = '';

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('painel-video-' . $id, (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }

            // canal da Pluto: o link colado vale mais que a lista
            $plutoLink = trim((string) $request->request->get('pluto_link', ''));
            $pluto = $plutoLink !== ''
                ? (string) $plutoService->parse($plutoLink)
                : (string) $request->request->get('pluto', '');
            $plutoNome = $pluto === $config['pluto'] ? $config['pluto_nome'] : '';

            $config = PainelVideoService::normalize([
                'ativo' => $request->request->getBoolean('ativo'),
                'fonte' => (string) $request->request->get('fonte', PainelVideoService::FONTE_YOUTUBE),
                'misto_minutos' => (int) $request->request->get('misto_minutos', PainelVideoService::MISTO_MINUTOS_PADRAO),
                'misto_videos' => (int) $request->request->get('misto_videos', PainelVideoService::MISTO_VIDEOS_PADRAO),
                'youtube' => (string) $request->request->get('youtube', ''),
                'reserva' => (string) $request->request->get('reserva', ''),
                'pluto' => $pluto,
                'pluto_nome' => $plutoService->nome($pluto) ?? $plutoNome,
                'pluto_youtube' => $request->request->getBoolean('pluto_youtube'),
                'pluto_misto' => $request->request->getBoolean('pluto_misto'),
                'tempo' => (int) $request->request->get('tempo', PainelVideoService::TEMPO_PADRAO),
                'som' => $request->request->getBoolean('som'),
            ]);

            $voz = PainelVozService::normalize([
                'ativo' => $request->request->getBoolean('voz_ativo'),
                'repetir' => $request->request->getBoolean('voz_repetir'),
            ]);

            $usaYoutube = PainelVideoService::usaYoutube($config);
            foreach (['youtube' => 'Vídeo principal', 'reserva' => 'Reserva'] as $campo => $nome) {
                $valor = $config[$campo];
                if ($valor === '') {
                    if ($campo === 'youtube' && $config['ativo'] && $usaYoutube) {
                        $errors[$campo] = 'Informe o link do YouTube para esta fonte.';
                    }
                    continue;
                }
                if (PainelVideoService::isHandleLink($valor)) {
                    $errors[$campo] = $nome . ': link de canal por @nome não funciona no painel. '
                        . 'Use o ID do canal (começa com UC), em "Compartilhar canal → Copiar ID do canal".';
                } elseif (!PainelVideoService::parseYouTube($valor)) {
                    $errors[$campo] = $nome . ': link do YouTube não reconhecido.';
                }
            }

            if ($plutoLink !== '' && $config['pluto'] === '') {
                $errors['pluto'] = 'Link da Pluto TV não reconhecido. Use o link do canal (pluto.tv/br/live-tv/…) ou escolha na lista.';
            } elseif ($config['ativo'] && $config['fonte'] === PainelVideoService::FONTE_PLUTO && $config['pluto'] === '') {
                $errors['pluto'] = 'Escolha o canal da Pluto TV.';
            }

            if ($config['ativo'] && PainelVideoService::usaLocal($config) && !$locais) {
                $errors['fonte'] = 'Não há vídeos na pasta de vídeos locais. Copie os arquivos para ela antes de usar esta fonte.';
            }

            if (!$errors) {
                $videoService->save($painel, $config);
                $vozService->save($painel, $voz);
                $this->addFlash('success', 'Configuração salva. Os painéis abertos se atualizam em até 1 minuto.');

                return $this->redirectToRoute('pmpb_painel_video', ['id' => $id]);
            }
        }

        $tipos = [
            'list' => 'Playlist',
            'video' => 'Vídeo ou transmissão ao vivo',
            'channel' => 'Canal (mostra a live que estiver no ar)',
        ];
        $detectado = [];
        foreach (['youtube', 'reserva'] as $campo) {
            $parsed = PainelVideoService::parseYouTube($config[$campo]);
            $detectado[$campo] = $parsed ? $tipos[$parsed['tipo']] : null;
        }

        return $this->render('painel/video.html.twig', [
            'painel' => $painel,
            'config' => $config,
            'saved' => $saved !== null,
            'errors' => $errors,
            'detectado' => $detectado,
            'tempoMin' => PainelVideoService::TEMPO_MIN,
            'tempoMax' => PainelVideoService::TEMPO_MAX,
            'locais' => $locais,
            'limites' => [
                'mistoMinutosMin' => PainelVideoService::MISTO_MINUTOS_MIN,
                'mistoMinutosMax' => PainelVideoService::MISTO_MINUTOS_MAX,
                'mistoVideosMin' => PainelVideoService::MISTO_VIDEOS_MIN,
                'mistoVideosMax' => PainelVideoService::MISTO_VIDEOS_MAX,
            ],
            'extensoes' => PainelVideoService::EXTENSOES_LOCAIS,
            'voz' => $voz,
            'vozDisponivel' => $vozService->disponivel(),
            'plutoCanais' => $plutoService->canaisPorCategoria(),
            'plutoNaLista' => $config['pluto'] !== '' && $plutoService->nome($config['pluto']) !== null,
            'plutoLink' => $plutoLink,
        ]);
    }
}
