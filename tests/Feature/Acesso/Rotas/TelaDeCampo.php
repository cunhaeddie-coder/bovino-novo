<?php

use App\Models\Animal;
use App\Models\EnvioCampo;
use App\Models\EnvioFoto;
use App\Models\Usuario;
use App\Services\Campo\EnvioDoCampoService;
use App\Services\Campo\ValidacaoService;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Acesso\Cenario;

/*
 * Linhas deste grupo do teste de todas as rotas (formato em Leituras.php): a tela de campo (pacote 7, LVQ3). As linhas 'campo' passam para
 * dono, gerente e vaqueiro; as de validação são 'operar'. Os tipos de registro daqui começam com 'tc_', e cada rota que muda um envio leva o
 * seu próprio (a validação de um não gasta o que o descarte de outro precisa).
 */

$animal = fn (Cenario $c, float $custo): Animal => Animal::create([
    'fazenda_id' => $c->fazendaDaDona, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo', 'sexo' => 'macho', 'categoria' => 'adulto',
]);

// O envio de ocorrência da dona (dia e texto próprios, para nenhuma linha repetir valor).
$ocorrencia = fn (Cenario $c, string $nome, string $texto): int => (int) app(EnvioDoCampoService::class)->receber($c->donaId, $c->fazendaDaDona, [
    'tipo' => 'ocorrencia', 'chave_idempotencia' => $c->chave("tc-{$nome}"), 'dia' => '2026-09-23', 'alvo_tipo' => 'outro', 'texto' => $texto,
])['envio']->id;

$pesagem = fn (Cenario $c, string $nome, float $custo, float $peso): int => (int) app(EnvioDoCampoService::class)->receber($c->donaId, $c->fazendaDaDona, [
    'tipo' => 'pesagem', 'chave_idempotencia' => $c->chave("tc-{$nome}"), 'dia' => '2026-09-23',
    'pesagens' => [['animal_id' => $animal($c, $custo)->id, 'peso' => $peso]],
])['envio']->id;

$linha = fn (string $metodo, string $caminho, string|array|null $tipo, Closure $pedido, string $acesso, ?bool $corpo = null, array $ids = [], string $fazenda = 'corpo'): array => [
    'ids_no_corpo' => $ids,
    'metodo' => $metodo,
    'caminho' => $caminho,
    'fazenda' => $fazenda,
    'tipo' => $tipo,
    'pedido' => $pedido,
    'pendente' => null,
    'acesso' => $acesso,
] + ($corpo === null ? [] : ['registro_no_corpo' => $corpo]);

return [
    'registros' => [
        'tc_animal_alvo' => fn (Cenario $c): int => $animal($c, 4110.00)->id,
        // O envio com uma foto, do vaqueiro (ele só lê a foto do próprio envio); a foto vai para o disco falso.
        'tc_envio_com_foto' => function (Cenario $c): int {
            Storage::fake('campo');
            $vaqueiro = (int) Usuario::where('email', 'vaqueiro@elenco-rotas.test')->value('id') ?: $c->donaId;
            $envio = EnvioCampo::create([
                'fazenda_id' => $c->fazendaDaDona, 'usuario_id' => $vaqueiro, 'tipo' => 'ocorrencia', 'chave_idempotencia' => $c->chave('tc-com-foto'),
                'dia' => '2026-09-22', 'conteudo' => ['texto' => 'Cerca caída no pasto da sede'], 'alvo_tipo' => 'outro', 'texto' => 'Cerca caída no pasto da sede',
                'situacao' => 'a_validar', 'rodada' => 1,
            ]);
            $caminho = "{$c->fazendaDaDona}/{$envio->id}/1.jpg";
            Storage::disk('campo')->put($caminho, 'conteudo-da-foto');
            EnvioFoto::create(['envio_id' => $envio->id, 'ordem' => 1, 'caminho' => $caminho, 'bytes' => 16, 'tipo' => 'jpeg']);

            return (int) $envio->id;
        },
        'tc_foto_ordem' => fn (Cenario $c): int => 1,
        'tc_envio_ver' => fn (Cenario $c): int => $ocorrencia($c, 'ver', 'Bebedouro seco no piquete do fundo'),
        'tc_envio_validar' => fn (Cenario $c): int => $pesagem($c, 'validar', 4220.00, 351.75),
        'tc_envio_relato' => fn (Cenario $c): int => $ocorrencia($c, 'relato', 'Vaca nova no curral, sem brinco'),
        'tc_envio_juntar' => fn (Cenario $c): int => $ocorrencia($c, 'juntar', 'Porteira da frente quebrada'),
        'tc_envio_destino' => fn (Cenario $c): int => $ocorrencia($c, 'destino', 'Porteira da frente com a corrente solta'),
        'tc_envio_descartar' => fn (Cenario $c): int => $ocorrencia($c, 'descartar', 'Barulho estranho na bomba'),
        'tc_envio_voltar' => function (Cenario $c) use ($ocorrencia): int {
            $envio = $ocorrencia($c, 'voltar', 'Cocho do lote dos garrotes vazio');
            app(ValidacaoService::class)->guardarComoRelato($c->donaId, $c->fazendaDaDona, $envio);

            return $envio;
        },
    ],
    'a_preencher' => [],
    'linhas' => [
        $linha('GET', 'api/campo/animais', null, fn (Cenario $c): array => [], 'campo', fazenda: 'query'),
        $linha('GET', 'api/campo/envios', null, fn (Cenario $c): array => [], 'campo', fazenda: 'query'),
        $linha('POST', 'api/campo/envios', null, fn (Cenario $c): array => [
            'tipo' => 'ocorrencia', 'chave_idempotencia' => $c->chave('tc-envio-novo'), 'dia' => '2026-09-21', 'terminado_em' => '2026-09-21 16:40:00',
            'alvo_tipo' => 'animal', 'alvo_id' => $c->registro('tc_animal_alvo'), 'texto' => 'Mancando da pata de trás',
        ], 'campo', true, ['alvo_id' => 'tc_animal_alvo']),
        $linha('GET', 'api/campo/envios/{envio}/fotos/{ordem}', ['tc_envio_com_foto', 'tc_foto_ordem'], fn (Cenario $c): array => [], 'campo', fazenda: 'query'),
        $linha('GET', 'api/validar', null, fn (Cenario $c): array => ['pilula' => 'a_validar'], 'operar', fazenda: 'query'),
        $linha('GET', 'api/validar/{envio}', 'tc_envio_ver', fn (Cenario $c): array => [], 'operar', fazenda: 'query'),
        $linha('POST', 'api/validar/{envio}/validar', 'tc_envio_validar', fn (Cenario $c): array => [], 'operar'),
        $linha('POST', 'api/validar/{envio}/relato', 'tc_envio_relato', fn (Cenario $c): array => [], 'operar'),
        $linha('POST', 'api/validar/{envio}/juntar', 'tc_envio_juntar', fn (Cenario $c): array => [
            'destino_id' => $c->registro('tc_envio_destino'),
        ], 'operar', null, ['destino_id' => 'tc_envio_destino']),
        $linha('POST', 'api/validar/{envio}/descartar', 'tc_envio_descartar', fn (Cenario $c): array => ['motivo' => 'Já foi consertado ontem'], 'operar'),
        $linha('POST', 'api/validar/{envio}/voltar', 'tc_envio_voltar', fn (Cenario $c): array => [], 'operar'),
    ],
];
