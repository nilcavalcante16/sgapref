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

use App\Service\TotemConfigService;
use Exception;
use Novosga\Entity\ServicoUnidadeInterface;
use Novosga\Entity\UnidadeInterface;
use Novosga\Entity\UsuarioInterface;
use Novosga\Repository\PrioridadeRepositoryInterface;
use Novosga\Service\AtendimentoServiceInterface;
use Novosga\Service\ServicoServiceInterface;
use Novosga\Service\TicketServiceInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Totem de autoatendimento (Prefeitura de Pereira Barreto).
 *
 * Tela touch em que o próprio cidadão escolhe o serviço e a prioridade e
 * retira a senha impressa. Roda logada com um usuário dedicado ao totem, cujo
 * perfil precisa ter o módulo de triagem (novosga.triage), na unidade em que
 * o totem fica.
 */
#[Route('/totem', name: 'totem_')]
class TotemController extends AbstractController
{
    private const CSRF_ID = 'totem';

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(
        ServicoServiceInterface $servicoService,
        PrioridadeRepositoryInterface $prioridadeRepository,
        TotemConfigService $totemConfig,
    ): Response {
        $unidade = $this->unidadeDoTotem();
        $config = $totemConfig->load($unidade);

        $servicos = array_map(
            fn (ServicoUnidadeInterface $su) => [
                'id' => $su->getServico()->getId(),
                'nome' => $su->getServico()->getNome(),
                'descricao' => $su->getServico()->getDescricao(),
                'sigla' => $su->getSigla(),
            ],
            TotemConfigService::ordenarServicos($servicoService->servicosUnidade($unidade, ['ativo' => true]), $config),
        );

        return $this->render('totem/index.html.twig', [
            'unidade' => $unidade,
            'servicos' => $servicos,
            'prioridades' => TotemConfigService::prioridadesVisiveis($prioridadeRepository->findAtivas(), $config),
            'config' => $config,
            'csrfId' => self::CSRF_ID,
        ]);
    }

    #[Route('/senha', name: 'senha', methods: ['POST'])]
    public function senha(
        Request $request,
        AtendimentoServiceInterface $atendimentoService,
        ServicoServiceInterface $servicoService,
        PrioridadeRepositoryInterface $prioridadeRepository,
        TotemConfigService $totemConfig,
    ): JsonResponse {
        if (!$this->isCsrfTokenValid(self::CSRF_ID, (string) $request->headers->get('X-CSRF-Token'))) {
            return $this->json(['success' => false, 'message' => 'Requisição inválida.'], 403);
        }

        $unidade = $this->unidadeDoTotem();
        /** @var UsuarioInterface */
        $usuario = $this->getUser();
        $payload = $request->toArray();
        $servicoId = (int) ($payload['servico'] ?? 0);
        $prioridadeId = (int) ($payload['prioridade'] ?? 0);

        // Só aceita serviços ativos nesta unidade e visíveis no totem.
        $config = $totemConfig->load($unidade);
        $ativos = array_map(
            fn (ServicoUnidadeInterface $su) => $su->getServico()->getId(),
            TotemConfigService::ordenarServicos($servicoService->servicosUnidade($unidade, ['ativo' => true]), $config),
        );
        if (!in_array($servicoId, $ativos, true)) {
            return $this->json(['success' => false, 'message' => 'Serviço indisponível.'], 400);
        }
        $prioridades = array_column(
            TotemConfigService::prioridadesVisiveis($prioridadeRepository->findAtivas(), $config),
            'id',
        );
        if (!in_array($prioridadeId, $prioridades, true)) {
            return $this->json(['success' => false, 'message' => 'Tipo de atendimento indisponível.'], 400);
        }

        try {
            $atendimento = $atendimentoService->distribuiSenha($unidade, $usuario, $servicoId, $prioridadeId);
        } catch (Exception $e) {
            return $this->json(['success' => false, 'message' => $e->getMessage()], 400);
        }

        return $this->json([
            'success' => true,
            'id' => $atendimento->getId(),
            'senha' => (string) $atendimento->getSenha(),
            'servico' => $atendimento->getServico()->getNome(),
            'prioridade' => $atendimento->getPrioridade()?->getNome(),
            'printUrl' => $this->generateUrl('totem_imprimir', ['id' => $atendimento->getId()]),
        ]);
    }

    #[Route('/imprimir/{id}', name: 'imprimir', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function imprimir(
        int $id,
        AtendimentoServiceInterface $atendimentoService,
        TicketServiceInterface $ticketService,
    ): Response {
        $unidade = $this->unidadeDoTotem();
        $atendimento = $atendimentoService->getById($id);
        if (!$atendimento || $atendimento->getUnidade()->getId() !== $unidade->getId()) {
            throw $this->createNotFoundException();
        }

        return new Response($ticketService->printTicket($atendimento));
    }

    /**
     * Mantém a sessão do totem viva enquanto a tela fica parada.
     */
    #[Route('/ping', name: 'ping', methods: ['GET'])]
    public function ping(): Response
    {
        $this->unidadeDoTotem();

        return new Response('', Response::HTTP_NO_CONTENT);
    }

    private function unidadeDoTotem(): UnidadeInterface
    {
        if (!$this->isGranted('ROLE_ADMIN') && !$this->isGranted('ROLE_NOVOSGA_TRIAGE')) {
            throw $this->createAccessDeniedException('O usuário do totem precisa ter o módulo de triagem no perfil.');
        }

        /** @var UsuarioInterface */
        $usuario = $this->getUser();
        $unidade = $usuario->getLotacao()?->getUnidade();
        if (!$unidade) {
            throw $this->createAccessDeniedException('O usuário do totem não está lotado em nenhuma unidade.');
        }

        return $unidade;
    }
}
