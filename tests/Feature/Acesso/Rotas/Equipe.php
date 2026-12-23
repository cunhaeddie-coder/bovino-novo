<?php

use App\Models\Convite;
use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use Tests\Feature\Acesso\Cenario;

/*
 * Linhas das rotas da equipe, do convite com login e de apagar, editar e sair da fazenda (DA14 e DA15, item 5, T52).
 * O formato é o de `Rotas/Leituras.php`, com um campo a mais: `'fazenda' => 'caminho'`, quando o `{fazenda}` está no caminho e o
 * pedido não leva `fazenda_id`. O teste põe no `{fazenda}` a fazenda de cada passo, e os outros `{x}` seguem pelo 'tipo'.
 *
 * `'fazenda_do_registro' => '<tipo>'` (só nas linhas de 'caminho'): a linha muda a própria fazenda (editar, apagar e sair), então usa uma
 * fazenda nova da dona, feita pelo construtor desse tipo, e as outras linhas não sentem:
 *  - editar: o gerente do `Cenario` entra nela e é recusado; a dona passa;
 *  - sair: o gerente entra nela e é ele quem passa (sai dela);
 *  - apagar: ela nasce vazia e só com a dona (com o gerente, a dona seria recusada com "Tire as outras pessoas da equipe antes de
 *    apagar."): o gerente é de outra fazenda, e quem prova o gerente recusado no apagar é o `ApagarFazendaTest` ("só o dono").
 * O `{papel}` do tirar e do tornar dono é de uma pessoa própria de cada linha, nunca o gerente do `Cenario`, e o `{convite}`, de um
 * convite próprio de cada linha.
 */

$fazendaNova = function (Cenario $c, string $nome, bool $comGerente): int {
    $fazenda = Fazenda::create(['nome' => $nome, 'estado' => 'GO'])->id;
    Papel::create(['usuario_id' => $c->donaId, 'fazenda_id' => $fazenda, 'papel' => 'dono']);
    if ($comGerente) {
        Papel::create(['usuario_id' => $c->gerenteId, 'fazenda_id' => $fazenda, 'papel' => 'gerente']);
    }

    return $fazenda;
};

$gerenteDaFazendaDaDona = function (Cenario $c, string $nome): int {
    $pessoa = Usuario::create(['nome' => $nome])->id;

    return Papel::create(['usuario_id' => $pessoa, 'fazenda_id' => $c->fazendaDaDona, 'papel' => 'gerente'])->id;
};

$conviteDaDona = fn (Cenario $c, string $email, string $nome): int => Convite::create([
    'fazenda_id' => $c->fazendaDaDona, 'email' => $email, 'nome' => $nome, 'papel' => 'gerente', 'convidado_por_id' => $c->donaId,
    'token_hash' => hash('sha256', $email), 'expira_em' => now()->addDays(7),
])->id;

$linha = fn (string $metodo, string $caminho, array $mais = []): array => $mais + [
    'ids_no_corpo' => [],
    'metodo' => $metodo,
    'caminho' => $caminho,
    'fazenda' => 'caminho',
    'tipo' => null,
    'pedido' => fn (Cenario $c): array => [],
    'pendente' => null,
    'acesso' => 'dono',
];

return [
    'registros' => [
        // TIT2: um titular próprio, sem verificação aprovada (o da fazenda da dona pode ganhar uma nas linhas de negócio).
        'titular_para_corrigir' => function (Cenario $c): int {
            $titular = Titular::create(['documento' => '31415926590', 'tipo_documento' => 'cpf'])->id;
            $fazenda = Fazenda::create(['nome' => 'Fazenda do Titular para Corrigir', 'estado' => 'GO', 'titular_id' => $titular])->id;
            Papel::create(['usuario_id' => $c->donaId, 'fazenda_id' => $fazenda, 'papel' => 'dono']);

            return $titular;
        },
        // VF1: outro titular, sem verificação, com o dígito certo.
        'titular_para_verificar' => function (Cenario $c): int {
            $titular = Titular::create(['documento' => '27182818205', 'tipo_documento' => 'cpf'])->id;
            $fazenda = Fazenda::create(['nome' => 'Fazenda do Titular para Verificar', 'estado' => 'GO', 'titular_id' => $titular])->id;
            Papel::create(['usuario_id' => $c->donaId, 'fazenda_id' => $fazenda, 'papel' => 'dono']);

            return $titular;
        },
        'fazenda_para_editar' => fn (Cenario $c): int => $fazendaNova($c, 'Fazenda para Editar', true),
        'fazenda_para_sair' => fn (Cenario $c): int => $fazendaNova($c, 'Fazenda para Sair', true),
        'fazenda_para_apagar' => fn (Cenario $c): int => $fazendaNova($c, 'Fazenda para Apagar', false),
        'papel_para_tirar' => fn (Cenario $c): int => $gerenteDaFazendaDaDona($c, 'Gerente para Tirar'),
        'papel_para_tornar' => fn (Cenario $c): int => $gerenteDaFazendaDaDona($c, 'Gerente para Tornar Produtor'),
        'convite_para_reenviar' => fn (Cenario $c): int => $conviteDaDona($c, 'reenviar.elenco@exemplo.test', 'Pessoa para Reenviar'),
        'convite_para_cancelar' => fn (Cenario $c): int => $conviteDaDona($c, 'cancelar.elenco@exemplo.test', 'Pessoa para Cancelar'),
    ],
    'linhas' => [
        $linha('GET', 'api/fazendas/{fazenda}/equipe'),
        $linha('PUT', 'api/fazendas/{fazenda}', [
            'fazenda_do_registro' => 'fazenda_para_editar',
            'pedido' => fn (Cenario $c): array => ['nome' => 'Fazenda Editada pelo Elenco', 'estado' => 'MS'],
        ]),
        $linha('POST', 'api/fazendas/{fazenda}/apagar', [
            'fazenda_do_registro' => 'fazenda_para_apagar',
            'pedido' => fn (Cenario $c): array => ['nome_confirmacao' => Fazenda::findOrFail($c->registro('fazenda_para_apagar'))->nome],
        ]),
        $linha('POST', 'api/fazendas/{fazenda}/convites', [
            'pedido' => fn (Cenario $c): array => [
                'nome' => 'Pessoa Convidada', 'email' => 'convidada.elenco@exemplo.test', 'papel' => 'gerente', 'chave_idempotencia' => $c->chave('convite'),
            ],
        ]),
        $linha('POST', 'api/fazendas/{fazenda}/convites/{convite}/reenviar', ['tipo' => 'convite_para_reenviar']),
        $linha('POST', 'api/fazendas/{fazenda}/convites/{convite}/cancelar', ['tipo' => 'convite_para_cancelar']),
        $linha('POST', 'api/fazendas/{fazenda}/equipe/{papel}/tirar', ['tipo' => 'papel_para_tirar']),
        $linha('POST', 'api/fazendas/{fazenda}/equipe/{papel}/tornar-dono', ['tipo' => 'papel_para_tornar']),
        $linha('POST', 'api/fazendas/{fazenda}/sair', ['acesso' => 'operar', 'fazenda_do_registro' => 'fazenda_para_sair']),
        $linha('POST', 'api/titulares/{titular}/corrigir-documento', [
            'fazenda' => 'corpo',
            'tipo' => 'titular_para_corrigir',
            'pedido' => fn (Cenario $c): array => ['documento' => '11.222.333/0001-81', 'chave_idempotencia' => $c->chave('titular')],
        ]),
        $linha('POST', 'api/titulares/{titular}/verificacao', [
            'fazenda' => 'corpo',
            'tipo' => 'titular_para_verificar',
            'pedido' => fn (Cenario $c): array => [
                'nome' => 'Titular do Elenco', 'declara_uso_do_documento' => true, 'declara_regularidade_ibama' => true,
                'chave_idempotencia' => $c->chave('verificacao'),
            ],
        ]),
    ],
];
