<?php

namespace App\Support;

/**
 * Os textos das duas declarações da verificação (VF1). Moram na API e vão ao site na leitura do titular: o texto guardado no
 * envio é o que a pessoa leu. Mudar um texto é mudar texto de tela aprovado.
 */
final class DeclaracoesDaVerificacao
{
    public const USO_DO_DOCUMENTO = 'Declaro que este CPF ou CNPJ é meu ou da empresa que represento, e que posso usá-lo no Bovino.';

    public const REGULARIDADE_IBAMA = 'Declaro que o meu gado e as minhas fazendas estão regulares com o IBAMA, sem embargo ambiental ativo, e que respondo por esta informação.';
}
