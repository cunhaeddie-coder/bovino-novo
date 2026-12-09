<?php

namespace App\Support;

/**
 * Monta o link do site que vai no e-mail: FRONTEND_URL + caminho + "#t=" + token.
 * O token vai no fragmento (#), que o navegador não manda a nenhum servidor:
 * não fica em log da Cloudflare nem do nginx. O site lê o fragmento e manda o token num POST.
 */
class LinkDoSite
{
    public static function para(string $caminho, string $token): string
    {
        return self::pagina($caminho).'#t='.$token;
    }

    /** O endereço de uma página do site, sem token (o botão "Esqueci minha senha" do aviso de senha trocada). */
    public static function pagina(string $caminho): string
    {
        $base = rtrim((string) (config('app.frontend_url') ?: env('FRONTEND_URL', config('bovino.frontend_url'))), '/');

        return $base.'/'.ltrim($caminho, '/');
    }
}
