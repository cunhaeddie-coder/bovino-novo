<?php

/**
 * Configuração própria do Bovino (etapa 3: e-mail, links, entrar, senha, termos e Cloudflare).
 * Nada de endereço ou chave fixos no código: tudo vem do ambiente.
 */
return [

    // Endereço do site (links dos e-mails). Em produção, o do próprio site.
    'frontend_url' => (string) env('FRONTEND_URL', 'http://localhost:3000'),

    'email' => [
        // Antes do assunto de todo e-mail. Na homologação: "[Homologação] ".
        'prefixo_assunto' => (string) env('BOVINO_EMAIL_PREFIXO_ASSUNTO', ''),
        // Endereço que recebe pedidos de exclusão e aparece no "fale com o suporte" (P5).
        'suporte' => env('BOVINO_EMAIL_SUPORTE'),
    ],

    // Validade dos links, em horas (P7; convite 7 dias, F5).
    'links' => [
        'confirmar_email_horas' => (int) env('BOVINO_LINK_CONFIRMAR_EMAIL_HORAS', 48),
        'nova_senha_horas' => (int) env('BOVINO_LINK_NOVA_SENHA_HORAS', 1),
        'troca_email_horas' => (int) env('BOVINO_LINK_TROCA_EMAIL_HORAS', 24),
        'convite_horas' => (int) env('BOVINO_LINK_CONVITE_HORAS', 168),
    ],

    'entrar' => [
        // Trava por e-mail (DA5): 10 senhas erradas, 15 minutos.
        'trava_tentativas' => (int) env('BOVINO_ENTRAR_TRAVA_TENTATIVAS', 10),
        'trava_minutos' => (int) env('BOVINO_ENTRAR_TRAVA_MINUTOS', 15),
    ],

    'conta' => [
        // Senha atual errada na Minha conta (DA5): 5 tentativas a cada 15 minutos, por conta.
        'senha_atual_tentativas' => (int) env('BOVINO_CONTA_SENHA_ATUAL_TENTATIVAS', 5),
        'senha_atual_minutos' => (int) env('BOVINO_CONTA_SENHA_ATUAL_MINUTOS', 15),
    ],

    'fazenda' => [
        // Criar fazenda (DA5): 5 por dia por conta. Só conta a que nasce, não o reenvio nem a recusa.
        'criar_por_dia' => (int) env('BOVINO_FAZENDA_CRIAR_POR_DIA', 5),
    ],

    'senha' => [
        'minimo' => 8,
        // Consulta o serviço de senhas vazadas. Desligado no phpunit.xml e nos testes de tela.
        'conferir_vazamento' => (bool) env('BOVINO_SENHA_CONFERIR_VAZAMENTO', true),
    ],

    'termos' => [
        'versao' => env('BOVINO_TERMOS_VERSAO', '2026-12-homologacao'),
        // Dia em que esta versão foi publicada (a tela mostra "Versão X, de DD/MM/AAAA").
        'publicado_em' => env('BOVINO_TERMOS_PUBLICADO_EM', '2026-12-02'),
    ],

    'cloudflare' => [
        // Mesma lista do cloudflare-allow.conf do servidor: se a Cloudflare mudar, mudar nos dois.
        'faixas' => [
            '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
            '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
            '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
            '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
            '2a06:98c0::/29', '2c0f:f248::/32',
        ],
    ],

];
