<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * DA8 (etapa 3): lê o markdown versionado dos termos em blocos, para o site desenhar sem HTML vindo da API.
 * `# ` é o título do texto, `## ` vira um bloco `titulo`, `- ` vira um bloco `item` e o resto vira `paragrafo`.
 * Os textos ficam em `resources/termos/<versão>/`; trocar a versão é um deploy (`config('bovino.termos.versao')`).
 */
class TextoDosTermos
{
    public const TERMOS = 'termos-de-uso.md';

    public const PRIVACIDADE = 'politica-de-privacidade.md';

    /** O caminho de um dos dois arquivos da versão. */
    public static function caminho(string $versao, string $arquivo): string
    {
        return resource_path('termos/'.$versao.'/'.$arquivo);
    }

    /** O sha256 do arquivo, como o aceite o guarda (a prova do que a pessoa leu). */
    public static function hash(string $versao, string $arquivo): string
    {
        $caminho = self::caminho($versao, $arquivo);
        $hash = is_file($caminho) ? hash_file('sha256', $caminho) : false;

        return $hash !== false ? $hash : throw new RuntimeException("Texto dos termos não encontrado: {$versao}/{$arquivo}.");
    }

    /**
     * A marca `{email_suporte}` vira o endereço configurado só ao mostrar; o hash do aceite é o do arquivo
     * (com a marca), então trocar o endereço não pede aceite novo.
     */
    private static function trocarMarcas(string $conteudo): string
    {
        if (! str_contains($conteudo, '{email_suporte}')) {
            return $conteudo;
        }

        $email = config('bovino.email.suporte');
        if (! is_string($email) || trim($email) === '') {
            Log::warning('O endereço do suporte (BOVINO_EMAIL_SUPORTE) não está configurado: os termos mostram o aviso no lugar.');
            $email = '(endereço do suporte ainda não configurado)';
        }

        return str_replace('{email_suporte}', trim($email), $conteudo);
    }

    /** @return array{titulo: string, blocos: list<array{tipo: string, texto: string}>} */
    public static function ler(string $versao, string $arquivo): array
    {
        $caminho = self::caminho($versao, $arquivo);
        $conteudo = is_file($caminho) ? file_get_contents($caminho) : false;
        if ($conteudo === false) {
            throw new RuntimeException("Texto dos termos não encontrado: {$versao}/{$arquivo}.");
        }

        $conteudo = self::trocarMarcas($conteudo);

        $titulo = '';
        $blocos = [];
        $paragrafo = [];
        $fechar = function () use (&$paragrafo, &$blocos) {
            if ($paragrafo !== []) {
                $blocos[] = ['tipo' => 'paragrafo', 'texto' => implode(' ', $paragrafo)];
                $paragrafo = [];
            }
        };

        foreach (preg_split('/\R/u', $conteudo) as $linha) {
            $linha = trim($linha);
            if ($linha === '') {
                $fechar();
            } elseif (str_starts_with($linha, '## ')) {
                $fechar();
                $blocos[] = ['tipo' => 'titulo', 'texto' => trim(substr($linha, 3))];
            } elseif (str_starts_with($linha, '# ')) {
                $fechar();
                $titulo = trim(substr($linha, 2));
            } elseif (str_starts_with($linha, '- ')) {
                $fechar();
                $blocos[] = ['tipo' => 'item', 'texto' => trim(substr($linha, 2))];
            } else {
                $paragrafo[] = $linha;
            }
        }
        $fechar();

        return ['titulo' => $titulo, 'blocos' => $blocos];
    }
}
