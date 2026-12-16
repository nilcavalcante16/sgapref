<?php

declare(strict_types=1);

namespace App\Service;

use Novosga\Entity\PrioridadeInterface;
use Novosga\Entity\ServicoUnidadeInterface;
use Novosga\Entity\UnidadeInterface;
use Novosga\Repository\UnidadeMetadataRepositoryInterface;

/**
 * Configuração do totem de autoatendimento de cada unidade — Prefeitura de
 * Pereira Barreto. Fica nos metadados da unidade (unidades_metadata).
 *
 * Enquanto nunca foi salva, o totem mostra todos os serviços ativos da unidade
 * (em ordem alfabética), todas as prioridades ativas e os textos padrão.
 */
class TotemConfigService
{
    private const NAMESPACE = 'sgapref.totem';
    private const NAME = 'config';

    public const TEMPO_INATIVO = [10, 30, 300];   // mín, padrão, máx (segundos)
    public const TEMPO_SENHA = [3, 10, 60];
    public const TEMPO_ERRO = [3, 8, 60];

    public const TEXTOS = [
        'cabecalho' => 'Prefeitura de Pereira Barreto',
        'titulo_servicos' => 'Toque no serviço desejado',
        'titulo_prioridade' => 'Tipo de atendimento',
        'instrucao_senha' => 'Retire o papel impresso e aguarde a chamada no painel.',
        'mensagem_erro' => 'Procure um atendente.',
    ];
    public const TEXTO_MAX = 200;

    public const PRIORIDADE_NORMAL = ['nome' => 'Normal', 'descricao' => 'Atendimento geral'];
    public const PRIORIDADE_PREFERENCIAL = [
        'nome' => 'Preferencial',
        'descricao' => 'Idosos (60+), gestantes, lactantes, pessoas com deficiência, autistas ou com criança de colo',
    ];

    public function __construct(
        private readonly UnidadeMetadataRepositoryInterface $metadataRepository,
    ) {
    }

    /**
     * @return array{
     *     servicos_ordem: list<int>, servicos_ocultos: list<int>,
     *     prioridades: array<int, array{oculta: bool, nome: string, descricao: string}>,
     *     textos: array<string, string>,
     *     tempo_inativo: int, tempo_senha: int, tempo_erro: int, teclado: bool
     * }
     */
    public function load(UnidadeInterface $unidade): array
    {
        $value = $this->metadataRepository->get($unidade, self::NAMESPACE, self::NAME)?->getValue();

        return self::normalize(is_array($value) ? $value : []);
    }

    /** @param array<string,mixed> $config */
    public function save(UnidadeInterface $unidade, array $config): void
    {
        $this->metadataRepository->set($unidade, self::NAMESPACE, self::NAME, self::normalize($config));
    }

    /**
     * Serviços que o totem mostra, na ordem configurada. Os que não estão na
     * ordem salva (ex.: ativados depois) vêm no fim, em ordem alfabética.
     *
     * @param ServicoUnidadeInterface[] $servicosUnidade
     * @return list<ServicoUnidadeInterface>
     */
    public static function ordenarServicos(array $servicosUnidade, array $config, bool $incluirOcultos = false): array
    {
        $posicao = array_flip($config['servicos_ordem']);
        $lista = array_values(array_filter(
            $servicosUnidade,
            fn (ServicoUnidadeInterface $su) => $incluirOcultos
                || !in_array($su->getServico()->getId(), $config['servicos_ocultos'], true),
        ));
        $nomes = array_map(fn (ServicoUnidadeInterface $su) => $su->getServico()->getNome(), $lista);
        $indices = array_keys($lista);
        usort($indices, function (int $a, int $b) use ($lista, $posicao, $nomes) {
            $pa = $posicao[$lista[$a]->getServico()->getId()] ?? PHP_INT_MAX;
            $pb = $posicao[$lista[$b]->getServico()->getId()] ?? PHP_INT_MAX;

            return [$pa, mb_strtolower($nomes[$a])] <=> [$pb, mb_strtolower($nomes[$b])];
        });

        return array_map(fn (int $i) => $lista[$i], $indices);
    }

    /**
     * Prioridades visíveis no totem, por peso, com nome e descrição já
     * resolvidos (personalizados ou padrão).
     *
     * @param PrioridadeInterface[] $prioridades
     * @return list<array{id: int, nome: string, descricao: string, peso: int, preferencial: bool}>
     */
    public static function prioridadesVisiveis(array $prioridades, array $config): array
    {
        usort($prioridades, fn (PrioridadeInterface $a, PrioridadeInterface $b) => $a->getPeso() <=> $b->getPeso());
        $lista = [];
        foreach ($prioridades as $p) {
            $cfg = $config['prioridades'][$p->getId()] ?? null;
            if ($cfg['oculta'] ?? false) {
                continue;
            }
            $padrao = self::prioridadePadrao($p);
            $lista[] = [
                'id' => $p->getId(),
                'nome' => ($cfg['nome'] ?? '') !== '' ? $cfg['nome'] : $padrao['nome'],
                'descricao' => ($cfg['descricao'] ?? '') !== '' ? $cfg['descricao'] : $padrao['descricao'],
                'peso' => $p->getPeso(),
                'preferencial' => $p->getPeso() > 0,
            ];
        }

        return $lista;
    }

    /** @return array{nome: string, descricao: string} */
    public static function prioridadePadrao(PrioridadeInterface $p): array
    {
        return $p->getPeso() > 0 ? self::PRIORIDADE_PREFERENCIAL : self::PRIORIDADE_NORMAL;
    }

    /** @param array<string,mixed> $value */
    public static function normalize(array $value): array
    {
        $ids = fn ($v) => is_array($v)
            ? array_values(array_unique(array_filter(array_map('intval', $v), fn (int $id) => $id > 0)))
            : [];
        $texto = fn ($v) => mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $v) ?? ''), 0, self::TEXTO_MAX);
        $tempo = function ($v, array $limites): int {
            $n = (int) $v;

            return $n > 0 ? max($limites[0], min($limites[2], $n)) : $limites[1];
        };

        $prioridades = [];
        foreach ((is_array($value['prioridades'] ?? null) ? $value['prioridades'] : []) as $id => $p) {
            if ((int) $id <= 0 || !is_array($p)) {
                continue;
            }
            $prioridades[(int) $id] = [
                'oculta' => (bool) ($p['oculta'] ?? false),
                'nome' => $texto($p['nome'] ?? ''),
                'descricao' => $texto($p['descricao'] ?? ''),
            ];
        }

        $textos = [];
        $salvos = is_array($value['textos'] ?? null) ? $value['textos'] : [];
        foreach (self::TEXTOS as $chave => $padrao) {
            $t = $texto($salvos[$chave] ?? '');
            $textos[$chave] = $t !== '' ? $t : $padrao;
        }

        return [
            'servicos_ordem' => $ids($value['servicos_ordem'] ?? []),
            'servicos_ocultos' => $ids($value['servicos_ocultos'] ?? []),
            'prioridades' => $prioridades,
            'textos' => $textos,
            'tempo_inativo' => $tempo($value['tempo_inativo'] ?? 0, self::TEMPO_INATIVO),
            'tempo_senha' => $tempo($value['tempo_senha'] ?? 0, self::TEMPO_SENHA),
            'tempo_erro' => $tempo($value['tempo_erro'] ?? 0, self::TEMPO_ERRO),
            // Números nos botões e escolha pelo teclado numérico (1–9 e 0 = 10º).
            'teclado' => (bool) ($value['teclado'] ?? true),
        ];
    }
}
