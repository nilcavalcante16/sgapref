<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\PainelVideoArquivosService;
use App\Service\PainelVideoService;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Gestão dos vídeos locais do painel — Prefeitura de Pereira Barreto.
 * Fica sob /novosga.panel, então o AccessListener já exige o módulo Painel
 * (ou admin). As ações respondem JSON e exigem o token CSRF no cabeçalho
 * X-CSRF-Token.
 */
#[Route('/novosga.panel/videos', name: 'pmpb_painel_videos_')]
class PainelVideosLocaisController extends AbstractController
{
    private const CSRF_ID = 'painel-videos';

    public function __construct(
        private readonly PainelVideoArquivosService $arquivos,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('painel/videos.html.twig', [
            'extensoes' => PainelVideoService::EXTENSOES_LOCAIS,
            'pedaco' => PainelVideoArquivosService::TAMANHO_PEDACO,
            'gravavel' => $this->arquivos->gravavel(),
            'csrfId' => self::CSRF_ID,
        ]);
    }

    #[Route('/lista', name: 'lista', methods: ['GET'])]
    public function lista(): JsonResponse
    {
        $response = $this->json([
            'videos' => $this->arquivos->listar(),
            'disco' => $this->arquivos->disco(),
            'gravavel' => $this->arquivos->gravavel(),
        ]);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /**
     * Um pedaço do upload, no corpo da requisição (application/octet-stream).
     * Query: id (do envio), nome, offset, ultimo=1 no último pedaço.
     */
    #[Route('/upload', name: 'upload', methods: ['POST'])]
    public function upload(Request $request): JsonResponse
    {
        return $this->acao($request, function () use ($request) {
            $final = $this->arquivos->receberPedaco(
                (string) $request->query->get('id', ''),
                (string) $request->query->get('nome', ''),
                $request->query->getInt('offset'),
                (string) $request->getContent(),
                $request->query->getBoolean('ultimo'),
            );
            if ($final !== null) {
                $this->registrar('enviou', $final);
            }

            return ['nome' => $final];
        });
    }

    #[Route('/upload/cancelar', name: 'upload_cancelar', methods: ['POST'])]
    public function cancelarUpload(Request $request): JsonResponse
    {
        return $this->acao($request, function () use ($request) {
            $this->arquivos->cancelarUpload((string) $this->dados($request)['id']);

            return [];
        });
    }

    #[Route('/renomear', name: 'renomear', methods: ['POST'])]
    public function renomear(Request $request): JsonResponse
    {
        return $this->acao($request, function () use ($request) {
            $dados = $this->dados($request);
            $nome = (string) ($dados['nome'] ?? '');
            $final = $this->arquivos->renomear($nome, (string) ($dados['novo'] ?? ''));
            $this->registrar('renomeou', $nome . ' → ' . $final);

            return ['nome' => $final];
        });
    }

    #[Route('/remover', name: 'remover', methods: ['POST'])]
    public function remover(Request $request): JsonResponse
    {
        return $this->acao($request, function () use ($request) {
            $nome = (string) ($this->dados($request)['nome'] ?? '');
            $this->arquivos->remover($nome);
            $this->registrar('removeu', $nome);

            return [];
        });
    }

    #[Route('/ordenar', name: 'ordenar', methods: ['POST'])]
    public function ordenar(Request $request): JsonResponse
    {
        return $this->acao($request, function () use ($request) {
            $nomes = $this->dados($request)['nomes'] ?? null;
            if (!is_array($nomes)) {
                throw new \InvalidArgumentException('Lista inválida.');
            }
            $finais = $this->arquivos->ordenar(array_map('strval', array_values($nomes)));
            $this->registrar('reordenou', implode(', ', $finais));

            return ['nomes' => $finais];
        });
    }

    /**
     * Confere o CSRF e transforma erros de validação em 400 e falhas do
     * servidor em 500, sempre com { erro: "mensagem" }.
     */
    private function acao(Request $request, callable $fn): JsonResponse
    {
        if (!$this->isCsrfTokenValid(self::CSRF_ID, (string) $request->headers->get('X-CSRF-Token'))) {
            return $this->json(['erro' => 'Sessão expirada. Recarregue a página.'], Response::HTTP_FORBIDDEN);
        }
        try {
            return $this->json($fn());
        } catch (\InvalidArgumentException $e) {
            return $this->json(['erro' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        } catch (\RuntimeException $e) {
            $this->logger->warning('Vídeos do painel: ' . $e->getMessage());

            return $this->json(['erro' => $e->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /** @return array<string,mixed> */
    private function dados(Request $request): array
    {
        $dados = json_decode((string) $request->getContent(), true);

        return is_array($dados) ? $dados : [];
    }

    private function registrar(string $acao, string $detalhe): void
    {
        $this->logger->info(sprintf('Vídeos do painel: %s %s %s', $this->getUser()?->getUserIdentifier() ?? '?', $acao, $detalhe));
    }
}
