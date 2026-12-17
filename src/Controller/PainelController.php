<?php

declare(strict_types=1);

/*
 * This file is part of the NovoSGA project.
 *
 * (c) Rogerio Lino <rogeriolino@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Controller;

use App\Entity\Painel;
use App\Entity\PainelSenha;
use App\Service\PainelVideoService;
use App\Service\PainelVozService;
use App\Service\PlutoTvService;
use App\Service\YoutubeLiveService;
use Doctrine\ORM\EntityManagerInterface;
use Novosga\Entity\PainelServicoInterface;
use Novosga\Entity\ServicoInterface;
use Novosga\Service\PainelServiceInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * PainelController
 *
 * @author Rogerio Lino <rogeriolino@gmail.com>
 */
#[Route('/painel', name: 'painel_')]
class PainelController extends AbstractController
{
    #[Route('/{publicId:painel}', name: 'show', methods: ['GET'])]
    public function show(
        Painel $painel,
        ParameterBagInterface $params,
        PainelServiceInterface $painelService,
        PainelVideoService $videoService,
        PainelVozService $vozService,
    ): Response {

        return $this->render('painel/show.html.twig', [
            'voz' => $vozService->load($painel),
            'painel' => $painel,
            'mercureUrl' => $params->get('mercure_url'),
            'settings' => $painelService->loadSettings($painel),
            'video' => $videoService->load($painel),
            'videosLocais' => $videoService->playlistLocal(),
        ]);
    }

    /**
     * Configuração de vídeo do painel (config null se nunca configurada no
     * admin) e a lista de vídeos locais. O painel consulta periodicamente e se
     * recarrega quando uma das duas muda.
     */
    #[Route('/{publicId:painel}/video', name: 'video', methods: ['GET'])]
    public function video(
        Painel $painel,
        PainelVideoService $videoService,
        PainelVozService $vozService,
    ): Response {
        $response = $this->json([
            'config' => $videoService->load($painel),
            'locais' => $videoService->playlistLocal(),
            'voz' => $vozService->load($painel),
        ]);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /**
     * Sessão da Pluto TV para o canal configurado neste painel: { url, renovar }
     * ou 502 se a Pluto não respondeu. O navegador não consegue abri-la
     * sozinho (o boot da Pluto só aceita CORS de localhost).
     */
    #[Route('/{publicId:painel}/pluto', name: 'pluto', methods: ['GET'])]
    public function pluto(
        Painel $painel,
        PainelVideoService $videoService,
        PlutoTvService $plutoService,
    ): Response {
        $config = $videoService->load($painel);
        $canal = ($config['fonte'] ?? null) === PainelVideoService::FONTE_PLUTO ? ($config['pluto'] ?? '') : '';
        if ($canal === '') {
            throw $this->createNotFoundException();
        }
        // um "aparelho" fixo por painel, como o site faz com cada navegador
        $clientId = substr(hash('sha256', 'sgapref-pluto-' . $painel->getPublicId()), 0, 32);
        $sessao = $plutoService->sessao($canal, $clientId);

        $response = $sessao
            ? $this->json($sessao)
            : $this->json(['erro' => 'Pluto TV não respondeu'], Response::HTTP_BAD_GATEWAY);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /**
     * Live no ar num canal do YouTube ({ video: id | null }). Só para o canal
     * configurado no vídeo do painel, para a rota não virar consulta aberta.
     */
    #[Route('/{publicId:painel}/live', name: 'live', methods: ['GET'])]
    public function live(
        Painel $painel,
        Request $request,
        PainelVideoService $videoService,
        YoutubeLiveService $liveService,
    ): Response {
        $canal = (string) $request->query->get('canal', '');
        $config = $videoService->load($painel);
        $permitidos = [];
        foreach ([$config['youtube'] ?? '', $config['reserva'] ?? ''] as $link) {
            $src = PainelVideoService::parseYouTube((string) $link);
            if (($src['tipo'] ?? null) === 'channel') {
                $permitidos[] = $src['id'];
            }
        }
        $video = in_array($canal, $permitidos, true) ? $liveService->videoAoVivo($canal) : null;

        $response = $this->json(['canal' => $canal, 'video' => $video]);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /**
     * Áudio (WAV) com a leitura de uma senha chamada neste painel. Só para
     * senhas da unidade do painel e com a voz ligada no admin.
     */
    #[Route('/{publicId:painel}/voz/{id}', name: 'voz', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function voz(
        Painel $painel,
        int $id,
        EntityManagerInterface $em,
        PainelVozService $vozService,
    ): Response {
        $config = $vozService->load($painel);
        $senha = $em->find(PainelSenha::class, $id);
        if (!$config || !$config['ativo'] || !$senha || $senha->getUnidade()?->getId() !== $painel->getUnidade()?->getId()) {
            throw $this->createNotFoundException();
        }

        $arquivo = $vozService->audio(PainelVozService::texto($senha));
        if ($arquivo === null) {
            return new Response('Serviço de voz indisponível', Response::HTTP_SERVICE_UNAVAILABLE, [
                'Cache-Control' => 'no-store',
            ]);
        }

        $response = new BinaryFileResponse($arquivo, 200, ['Content-Type' => 'audio/wav']);
        $response->setPublic();
        $response->setMaxAge(86400);

        return $response;
    }

    #[Route('/{publicId:painel}/data', name: 'data', methods: ['GET'])]
    public function data(
        Painel $painel,
        EntityManagerInterface $em,
    ): Response {
        $servicos = $painel
            ->getServicos()
            ->map(fn (PainelServicoInterface $ps) => $ps->getServico())
            ->map(fn (ServicoInterface $s) => $s->getId())
            ->toArray();

        $senhas = $em
            ->createQueryBuilder()
            ->select(['e', 's'])
            ->from(PainelSenha::class, 'e')
            ->join('e.servico', 's')
            ->where('e.unidade = :unidade')
            ->andWhere('s.id IN (:servicos)')
            ->orderBy('e.id', 'DESC')
            ->setParameter('unidade', $painel->getUnidade())
            ->setParameter('servicos', $servicos)
            ->setMaxResults(10)
            ->getQuery()
            ->getResult();

        // Rota pública (TV, sem login): não expõe dados pessoais do cliente.
        // A API autenticada (/api/unidades/{id}/painel) continua com eles.
        $publico = array_map(function (PainelSenha $senha): array {
            $dados = $senha->jsonSerialize();
            unset($dados['nomeCliente'], $dados['documentoCliente']);

            return $dados;
        }, $senhas);

        return $this->json($publico);
    }
}
