<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Gestão dos arquivos da pasta de vídeos locais do painel — Prefeitura de
 * Pereira Barreto: listar, receber upload em pedaços, renomear, remover e
 * reordenar (prefixo numérico "01-", "02-"...).
 *
 * Na produção a pasta é /opt/novosga/videos da VM, montada em
 * public/videos. Todo nome passa por nomeValido(): sem barras, sem começar
 * com ponto e com extensão de vídeo, então nada sai da pasta.
 */
class PainelVideoArquivosService
{
    /** Uploads em andamento ficam como arquivo oculto (não aparecem no painel). */
    private const PREFIXO_UPLOAD = '.upload-';
    /** Upload abandonado é apagado depois disso. */
    private const UPLOAD_EXPIRA = 24 * 3600;
    /** Abaixo do post_max_size (8M) do PHP. */
    public const TAMANHO_PEDACO = 4 * 1024 * 1024;
    public const NOME_MAX = 120;

    public function __construct(
        #[Autowire('%kernel.project_dir%/public/videos')]
        private readonly string $videosDir,
    ) {
    }

    public function pasta(): string
    {
        return $this->videosDir;
    }

    public function gravavel(): bool
    {
        return is_dir($this->videosDir) && is_writable($this->videosDir);
    }

    /**
     * @return list<array{nome: string, tamanho: int, modificado: int, url: string}>
     */
    public function listar(): array
    {
        $this->limparUploadsAbandonados();
        if (!is_dir($this->videosDir)) {
            return [];
        }

        $videos = [];
        foreach (scandir($this->videosDir) ?: [] as $nome) {
            if (!$this->nomeValido($nome)) {
                continue;
            }
            $path = $this->caminho($nome);
            if (!is_file($path)) {
                continue;
            }
            $videos[] = [
                'nome' => $nome,
                'tamanho' => (int) filesize($path),
                'modificado' => (int) filemtime($path),
                'url' => 'videos/' . rawurlencode($nome),
            ];
        }
        usort($videos, fn (array $a, array $b) => strnatcasecmp($a['nome'], $b['nome']));

        return $videos;
    }

    /**
     * @return array{livre: int, total: int}
     */
    public function disco(): array
    {
        $dir = is_dir($this->videosDir) ? $this->videosDir : dirname($this->videosDir);

        return [
            'livre' => (int) (@disk_free_space($dir) ?: 0),
            'total' => (int) (@disk_total_space($dir) ?: 0),
        ];
    }

    /**
     * Nome aceito na pasta: sem caminho, sem começar com ponto, só
     * caracteres comuns e extensão de vídeo.
     */
    public function nomeValido(string $nome): bool
    {
        if ($nome === '' || $nome[0] === '.' || mb_strlen($nome) > self::NOME_MAX) {
            return false;
        }
        if (!preg_match('/^[\p{L}\p{N} ._()\-]+$/u', $nome)) {
            return false;
        }
        $ext = strtolower(pathinfo($nome, PATHINFO_EXTENSION));

        return in_array($ext, PainelVideoService::EXTENSOES_LOCAIS, true);
    }

    /**
     * Limpa o nome vindo do usuário (ou do arquivo enviado): tira caminho,
     * troca caracteres estranhos por "-" e garante a extensão.
     *
     * @param string|null $extensao extensão a manter quando o nome vem sem ela
     */
    public function limparNome(string $nome, ?string $extensao = null): string
    {
        $nome = trim(str_replace('\\', '/', $nome));
        $nome = basename($nome);
        $nome = (string) preg_replace('/[^\p{L}\p{N} ._()\-]+/u', '-', $nome);
        $nome = (string) preg_replace('/-{2,}/', '-', $nome);
        $nome = ltrim($nome, '. ');

        $ext = strtolower(pathinfo($nome, PATHINFO_EXTENSION));
        if (!in_array($ext, PainelVideoService::EXTENSOES_LOCAIS, true) && $extensao !== null) {
            $nome .= '.' . $extensao;
            $ext = $extensao;
        }
        $base = pathinfo($nome, PATHINFO_FILENAME);
        $max = self::NOME_MAX - mb_strlen($ext) - 1;
        if (mb_strlen($base) > $max) {
            $base = rtrim(mb_substr($base, 0, $max));
        }

        return trim($base) === '' ? '' : $base . '.' . $ext;
    }

    /**
     * Recebe um pedaço do upload. Os pedaços chegam em ordem; $offset é onde
     * o pedaço começa e precisa bater com o que já foi gravado.
     *
     * @return string|null nome final do arquivo quando $ultimo, senão null
     */
    public function receberPedaco(string $uploadId, string $nomeOriginal, int $offset, string $dados, bool $ultimo): ?string
    {
        if (!preg_match('/^[a-f0-9]{16,64}$/', $uploadId)) {
            throw new \InvalidArgumentException('Identificador de envio inválido.');
        }
        $nome = $this->limparNome($nomeOriginal);
        if (!$this->nomeValido($nome)) {
            throw new \InvalidArgumentException('Formato não aceito. Use: ' . implode(', ', PainelVideoService::EXTENSOES_LOCAIS) . '.');
        }
        if (!$this->gravavel()) {
            throw new \RuntimeException('A pasta de vídeos não aceita gravação no servidor.');
        }

        $parcial = $this->caminho(self::PREFIXO_UPLOAD . $uploadId . '.part');
        clearstatcache(true, $parcial);
        $atual = is_file($parcial) ? (int) filesize($parcial) : 0;
        if ($offset !== $atual) {
            throw new \RuntimeException(sprintf('Pedaço fora de ordem (esperado %d, recebido %d).', $atual, $offset));
        }
        if (strlen($dados) > self::TAMANHO_PEDACO) {
            throw new \InvalidArgumentException('Pedaço maior que o permitido.');
        }
        $disco = $this->disco();
        if ($disco['livre'] > 0 && strlen($dados) > $disco['livre'] - 512 * 1024 * 1024) {
            throw new \RuntimeException('Pouco espaço livre no servidor.');
        }

        if (@file_put_contents($parcial, $dados, FILE_APPEND | LOCK_EX) === false) {
            throw new \RuntimeException('Não foi possível gravar o arquivo no servidor.');
        }
        if (!$ultimo) {
            return null;
        }

        $final = $this->nomeLivre($nome);
        if (!@rename($parcial, $this->caminho($final))) {
            @unlink($parcial);
            throw new \RuntimeException('Não foi possível concluir o envio.');
        }
        @chmod($this->caminho($final), 0664);

        return $final;
    }

    /** Cancela um envio em andamento. */
    public function cancelarUpload(string $uploadId): void
    {
        if (preg_match('/^[a-f0-9]{16,64}$/', $uploadId)) {
            @unlink($this->caminho(self::PREFIXO_UPLOAD . $uploadId . '.part'));
        }
    }

    /**
     * @return string nome final
     */
    public function renomear(string $nome, string $novo): string
    {
        $this->exigirExistente($nome);
        $ext = strtolower(pathinfo($nome, PATHINFO_EXTENSION));
        $novo = $this->limparNome($novo, $ext);
        if (!$this->nomeValido($novo)) {
            throw new \InvalidArgumentException('Nome inválido.');
        }
        if ($novo === $nome) {
            return $nome;
        }
        // só muda maiúsculas/minúsculas: o nome "ocupado" é o próprio arquivo
        if (strcasecmp($novo, $nome) !== 0 && file_exists($this->caminho($novo))) {
            throw new \InvalidArgumentException('Já existe um vídeo com esse nome.');
        }
        if (!@rename($this->caminho($nome), $this->caminho($novo))) {
            throw new \RuntimeException('Não foi possível renomear.');
        }

        return $novo;
    }

    public function remover(string $nome): void
    {
        $this->exigirExistente($nome);
        if (!@unlink($this->caminho($nome))) {
            throw new \RuntimeException('Não foi possível remover.');
        }
    }

    /**
     * Grava a ordem renomeando com prefixo "01-", "02-"... (o painel toca em
     * ordem de nome). Tira o prefixo numérico antigo antes. Renomeia em duas
     * etapas para não colidir com nomes que trocam de posição.
     *
     * @param list<string> $nomes todos os vídeos, na ordem desejada
     * @return list<string> nomes finais, na mesma ordem
     */
    public function ordenar(array $nomes): array
    {
        $atuais = array_column($this->listar(), 'nome');
        $nomes = array_values(array_unique($nomes));
        sort($atuais);
        $conferir = $nomes;
        sort($conferir);
        if ($conferir !== $atuais) {
            throw new \InvalidArgumentException('A lista mudou enquanto você ordenava. Recarregue a página.');
        }

        $digitos = max(2, strlen((string) count($nomes)));
        $finais = [];
        foreach ($nomes as $i => $nome) {
            $sem = (string) preg_replace('/^\d+[\s._-]+/', '', $nome);
            $finais[] = $this->limparNome(str_pad((string) ($i + 1), $digitos, '0', STR_PAD_LEFT) . '-' . $sem);
        }
        if (count(array_unique(array_map('mb_strtolower', $finais))) !== count($finais)) {
            throw new \InvalidArgumentException('Dois vídeos ficariam com o mesmo nome. Renomeie um deles antes.');
        }

        $temporarios = [];
        foreach ($nomes as $i => $nome) {
            if ($nome === $finais[$i]) {
                continue;
            }
            $tmp = '.ordem-' . bin2hex(random_bytes(6)) . '-' . $i;
            if (!@rename($this->caminho($nome), $this->caminho($tmp))) {
                // desfaz o que já foi movido
                foreach ($temporarios as $j => $t) {
                    @rename($this->caminho($t), $this->caminho($nomes[$j]));
                }
                throw new \RuntimeException('Não foi possível reordenar.');
            }
            $temporarios[$i] = $tmp;
        }
        foreach ($temporarios as $i => $tmp) {
            @rename($this->caminho($tmp), $this->caminho($finais[$i]));
        }

        return $finais;
    }

    private function exigirExistente(string $nome): void
    {
        if (!$this->nomeValido($nome) || !is_file($this->caminho($nome))) {
            throw new \InvalidArgumentException('Vídeo não encontrado.');
        }
    }

    /** "nome.mp4", ou "nome (2).mp4" se já existir. */
    private function nomeLivre(string $nome): string
    {
        if (!file_exists($this->caminho($nome))) {
            return $nome;
        }
        $base = pathinfo($nome, PATHINFO_FILENAME);
        $ext = pathinfo($nome, PATHINFO_EXTENSION);
        for ($i = 2; $i < 1000; $i++) {
            $tentativa = $this->limparNome(sprintf('%s (%d).%s', $base, $i, $ext));
            if (!file_exists($this->caminho($tentativa))) {
                return $tentativa;
            }
        }
        throw new \RuntimeException('Não foi possível escolher um nome para o arquivo.');
    }

    private function limparUploadsAbandonados(): void
    {
        foreach (glob($this->caminho(self::PREFIXO_UPLOAD . '*.part')) ?: [] as $parcial) {
            if (filemtime($parcial) < time() - self::UPLOAD_EXPIRA) {
                @unlink($parcial);
            }
        }
    }

    private function caminho(string $nome): string
    {
        return $this->videosDir . '/' . $nome;
    }
}
