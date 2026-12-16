<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Repository\UnidadeRepository;
use App\Service\TotemConfigService;
use Novosga\Entity\PrioridadeInterface;
use Novosga\Entity\ServicoUnidadeInterface;
use Novosga\Entity\UnidadeInterface;
use Novosga\Repository\PrioridadeRepositoryInterface;
use Novosga\Service\ServicoServiceInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Admin → Totem: o que o totem de autoatendimento de cada unidade mostra —
 * Prefeitura de Pereira Barreto. Fica sob /admin (exige ROLE_ADMIN).
 */
#[Route('/admin/totem', name: 'admin_totem_')]
class TotemController extends AbstractController
{
    private const CSRF_ID = 'admin-totem';

    public function __construct(
        private readonly TotemConfigService $config,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/', name: 'index', methods: ['GET', 'POST'])]
    public function index(
        Request $request,
        UnidadeRepository $unidadeRepository,
        ServicoServiceInterface $servicoService,
        PrioridadeRepositoryInterface $prioridadeRepository,
    ): Response {
        $unidades = array_values(array_filter(
            $unidadeRepository->findAll(),
            fn (UnidadeInterface $u) => $u->getDeletedAt() === null,
        ));
        if (!$unidades) {
            return $this->render('admin/totem/index.html.twig', ['tab' => 'totem', 'unidades' => [], 'unidade' => null]);
        }

        $unidadeId = $request->query->getInt('unidade');
        $unidade = null;
        foreach ($unidades as $u) {
            if ($u->getId() === $unidadeId) {
                $unidade = $u;
            }
        }
        $unidade ??= $this->getUser()?->getLotacao()?->getUnidade();
        $unidade = in_array($unidade, $unidades, true) ? $unidade : $unidades[0];

        $config = $this->config->load($unidade);
        $servicosUnidade = $servicoService->servicosUnidade($unidade);
        $prioridades = $prioridadeRepository->findAtivas();

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid(self::CSRF_ID, (string) $request->request->get('_token'))) {
                $this->addFlash('error', 'Sessão expirada. Tente de novo.');
            } else {
                $this->salvar($request, $unidade, $servicosUnidade, $prioridades);
                $this->addFlash('success', 'Configuração do totem salva.');
            }

            return $this->redirectToRoute('admin_totem_index', ['unidade' => $unidade->getId()]);
        }

        $servicos = array_map(
            fn (ServicoUnidadeInterface $su) => [
                'id' => $su->getServico()->getId(),
                'nome' => $su->getServico()->getNome(),
                'sigla' => $su->getSigla(),
                'ativo' => $su->isAtivo(),
                'visivel' => !in_array($su->getServico()->getId(), $config['servicos_ocultos'], true),
            ],
            TotemConfigService::ordenarServicos($servicosUnidade, $config, true),
        );

        usort($prioridades, fn (PrioridadeInterface $a, PrioridadeInterface $b) => $a->getPeso() <=> $b->getPeso());
        $listaPrioridades = array_map(
            fn (PrioridadeInterface $p) => [
                'id' => $p->getId(),
                'nomeCadastro' => $p->getNome(),
                'peso' => $p->getPeso(),
                'padrao' => TotemConfigService::prioridadePadrao($p),
                'oculta' => $config['prioridades'][$p->getId()]['oculta'] ?? false,
                'nome' => $config['prioridades'][$p->getId()]['nome'] ?? '',
                'descricao' => $config['prioridades'][$p->getId()]['descricao'] ?? '',
            ],
            $prioridades,
        );

        $visiveis = array_filter($servicos, fn (array $s) => $s['ativo'] && $s['visivel']);

        return $this->render('admin/totem/index.html.twig', [
            'tab' => 'totem',
            'unidades' => $unidades,
            'unidade' => $unidade,
            'config' => $config,
            'servicos' => $servicos,
            'prioridades' => $listaPrioridades,
            'totalServicosVisiveis' => count($visiveis),
            'totalPrioridadesVisiveis' => count(array_filter($listaPrioridades, fn (array $p) => !$p['oculta'])),
            'textosPadrao' => TotemConfigService::TEXTOS,
            'tempos' => [
                'inativo' => TotemConfigService::TEMPO_INATIVO,
                'senha' => TotemConfigService::TEMPO_SENHA,
                'erro' => TotemConfigService::TEMPO_ERRO,
            ],
            'textoMax' => TotemConfigService::TEXTO_MAX,
            'csrfId' => self::CSRF_ID,
        ]);
    }

    /**
     * @param ServicoUnidadeInterface[] $servicosUnidade
     * @param PrioridadeInterface[]     $prioridades
     */
    private function salvar(Request $request, UnidadeInterface $unidade, array $servicosUnidade, array $prioridades): void
    {
        $dados = $request->request->all();
        $idsServicos = array_map(fn (ServicoUnidadeInterface $su) => $su->getServico()->getId(), $servicosUnidade);

        // Só serviços desta unidade; a ordem vem dos campos ocultos da lista.
        $ordem = array_values(array_intersect(array_map('intval', (array) ($dados['ordem'] ?? [])), $idsServicos));
        $visiveis = array_map('intval', (array) ($dados['visivel'] ?? []));
        $ocultos = array_values(array_diff($idsServicos, $visiveis));

        $cfgPrioridades = [];
        $enviadas = (array) ($dados['prioridade'] ?? []);
        foreach ($prioridades as $p) {
            $d = (array) ($enviadas[$p->getId()] ?? []);
            $cfgPrioridades[$p->getId()] = [
                'oculta' => empty($d['visivel']),
                'nome' => (string) ($d['nome'] ?? ''),
                'descricao' => (string) ($d['descricao'] ?? ''),
            ];
        }

        $this->config->save($unidade, [
            'servicos_ordem' => $ordem,
            'servicos_ocultos' => $ocultos,
            'prioridades' => $cfgPrioridades,
            'textos' => (array) ($dados['textos'] ?? []),
            'tempo_inativo' => $dados['tempo_inativo'] ?? 0,
            'tempo_senha' => $dados['tempo_senha'] ?? 0,
            'tempo_erro' => $dados['tempo_erro'] ?? 0,
            'teclado' => !empty($dados['teclado']),
        ]);

        $this->logger->info(sprintf(
            'Totem: %s salvou a configuração da unidade %s',
            $this->getUser()?->getUserIdentifier() ?? '?',
            $unidade->getNome(),
        ));
    }
}
