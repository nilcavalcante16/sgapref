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

use Exception;
use Novosga\Entity\PrioridadeInterface;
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
    ): Response {
        $unidade = $this->unidadeDoTotem();

        $servicos = array_map(
            fn (ServicoUnidadeInterface $su) => [
                'id' => $su->getServico()->getId(),
                'nome' => $su->getServico()->getNome(),
                'descricao' => $su->getServico()->getDescricao(),
                'sigla' => $su->getSigla(),
            ],
            $servicoService->servicosUnidade($unidade, ['ativo' => true]),
        );

        $prioridades = $prioridadeRepository->findAtivas();
        // Atendimento normal (peso 0) primeiro, depois as prioridades.
        usort($prioridades, fn (PrioridadeInterface $a, PrioridadeInterface $b) => $a->getPeso() <=> $b->getPeso());
        $prioridades = array_map(
            fn (PrioridadeInterface $p) => [
                'id' => $p->getId(),
                'nome' => $p->getNome(),
                'descricao' => $p->getDescricao(),
                'peso' => $p->getPeso(),
            ],
            $prioridades,
        );

        return $this->render('totem/index.html.twig', [
            'unidade' => $unidade,
            'servicos' => $servicos,
            'prioridades' => $prioridades,
            'csrfId' => self::CSRF_ID,
        ]);
    }

    #[Route('/senha', name: 'senha', methods: ['POST'])]
    public function senha(
        Request $request,
        AtendimentoServiceInterface $atendimentoService,
        ServicoServiceInterface $servicoService,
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

        // Só aceita serviços ativos nesta unidade.
        $ativos = array_map(
            fn (ServicoUnidadeInterface $su) => $su->getServico()->getId(),
            $servicoService->servicosUnidade($unidade, ['ativo' => true]),
        );
        if (!in_array($servicoId, $ativos, true)) {
            return $this->json(['success' => false, 'message' => 'Serviço indisponível.'], 400);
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
