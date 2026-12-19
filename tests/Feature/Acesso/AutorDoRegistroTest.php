<?php

namespace Tests\Feature\Acesso;

use App\Models\Animal;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Fornecedor;
use App\Models\Insumo;
use App\Models\Lote;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\Campo\EnvioDoCampoService;
use App\Services\Campo\ValidacaoService;
use App\Services\CompraInsumoService;
use App\Services\CompraService;
use App\Services\ConfiguracaoPlataformaService;
use App\Services\Desfazer\DesfazerCancelamentoGtaService;
use App\Services\Desfazer\DesfazerCancelamentoSeparacaoService;
use App\Services\Desfazer\DesfazerConclusaoGtaService;
use App\Services\Desfazer\DesfazerContratacaoFreteService;
use App\Services\FuncionarioService;
use App\Services\GtaService;
use App\Services\MotoristaService;
use App\Services\OrdemFreteService;
use App\Services\Pastagem\MovimentoPastagemService;
use App\Services\PesagemService;
use App\Services\PiqueteService;
use App\Services\PropostaFreteService;
use App\Services\SeparacaoVendaService;
use App\Services\VendaService;
use Closure;
use DomainException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * DA13 (item 4, T34): todo evento novo grava a pessoa que registrou, e onde o fato já guarda a pessoa a coluna do evento é a
 * mesma da coluna do fato. As ações são feitas por um GERENTE, que a DA12 deixa operar: assim o teste não confunde "a dona
 * registrou" com "alguém registrou". Valores diferentes entre si (R3).
 */
class AutorDoRegistroTest extends TestCase
{
    use RefreshDatabase;

    private int $fazenda;

    private Usuario $dona;

    private Usuario $gerente;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Boa Vista', 'estado' => 'GO'])->id;
        $this->dona = Usuario::create(['nome' => 'Ana Dona', 'email' => 'ana@autor.test']);
        $this->gerente = Usuario::create(['nome' => 'Beto Gerente', 'email' => 'beto@autor.test']);
        Papel::create(['usuario_id' => $this->dona->id, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        Papel::create(['usuario_id' => $this->gerente->id, 'fazenda_id' => $this->fazenda, 'papel' => 'gerente']);
        $this->token = $this->gerente->createToken('teste')->plainTextToken;
    }

    // --- apoio

    /** O pedido do gerente, com a fazenda; o GET leva tudo na consulta. */
    private function pedir(string $metodo, string $uri, array $corpo = [])
    {
        $dados = ['fazenda_id' => $this->fazenda] + $corpo;
        $pedido = $this->withToken($this->token);

        return $metodo === 'GET' ? $pedido->getJson($uri.'?'.http_build_query($dados)) : $pedido->json($metodo, $uri, $dados);
    }

    private function eventosDepoisDe(int $marca): Collection
    {
        return EventoDominio::where('id', '>', $marca)->orderBy('id')->get();
    }

    private function marca(): int
    {
        return (int) EventoDominio::max('id');
    }

    /**
     * Roda a ação e confere que ela gravou ao menos um evento e que TODOS os eventos novos trazem a pessoa.
     * Se `$tipo` vem, um dos eventos novos é desse tipo.
     */
    private function gravaOAutor(Closure $acao, Usuario $pessoa, ?string $tipo = null): Collection
    {
        $marca = $this->marca();
        $acao();
        $novos = $this->eventosDepoisDe($marca);

        $this->assertNotEmpty($novos, 'a ação devia gravar um evento');
        if ($tipo !== null) {
            $this->assertContains($tipo, $novos->pluck('tipo')->all(), "a ação devia gravar o evento {$tipo}");
        }
        foreach ($novos as $evento) {
            $this->assertSame($pessoa->id, $evento->usuario_id, "o evento {$evento->tipo} devia trazer a pessoa que registrou");
        }

        return $novos;
    }

    /** A linha do fato guarda a mesma pessoa que o evento. */
    private function fatoComAPessoa(string $tabela, string $chave, Usuario $pessoa, string $coluna = 'usuario_id'): void
    {
        $linha = DB::table($tabela)->where('fazenda_id', $this->fazenda)->where('chave_idempotencia', $chave)->first();
        $this->assertNotNull($linha, "{$tabela}: o fato de chave {$chave} devia existir");
        $this->assertSame($pessoa->id, (int) $linha->{$coluna}, "{$tabela}.{$coluna}");
    }

    private function fornecedor(string $nome = 'Fazenda Marília'): Fornecedor
    {
        return Fornecedor::create(['nome' => $nome, 'fazenda_dona_id' => $this->fazenda]);
    }

    private function animal(float $custo, array $extra = []): Animal
    {
        return Animal::create($extra + [
            'fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo',
            'sexo' => 'macho', 'categoria' => 'adulto',
        ]);
    }

    private function loteComAnimais(string $nome, float $custo): Lote
    {
        $lote = Lote::create(['fazenda_id' => $this->fazenda, 'nome' => $nome]);
        foreach ([0, 1] as $i) {
            $this->animal($custo + $i * 17, ['lote_id' => $lote->id]);
        }

        return $lote;
    }

    private function piquete(string $nome): int
    {
        return (int) app(PiqueteService::class)->criar($this->dona->id, $this->fazenda, ['nome' => $nome], 'autor-piquete-'.md5($nome))['piquete']['id'];
    }

    // --- os eventos das etapas 1 e 2

    public function test_compra_venda_correcao_e_fornecedor_gravam_a_pessoa(): void
    {
        $fornecedor = $this->fornecedor();

        $this->gravaOAutor(fn () => $this->pedir('POST', '/api/fornecedores', ['nome' => 'Agropecuária Rio Claro', 'telefone' => '65999990011', 'chave_idempotencia' => 'autor-fornecedor'])->assertSuccessful(), $this->gerente, 'fornecedor_cadastrado');
        $this->gravaOAutor(fn () => $this->pedir('POST', '/api/compras', [
            'fornecedor_id' => $fornecedor->id, 'valores_por_animal' => [4100.00, 6350.00], 'data_compra' => '2026-10-02', 'chave_idempotencia' => 'autor-compra',
        ])->assertSuccessful(), $this->gerente, 'compra_concluida');

        $vendido = $this->animal(1210.00);
        $this->gravaOAutor(fn () => $this->pedir('POST', '/api/vendas', [
            'animal_ids' => [$vendido->id], 'valor_bruto' => 2760.00, 'data_venda' => '2026-10-05 10:00:00', 'chave_idempotencia' => 'autor-venda',
        ])->assertSuccessful(), $this->gerente, 'venda_concluida');

        $a = $this->animal(1300.00);
        $b = $this->animal(1380.00);
        $venda = app(VendaService::class)->registrar($this->dona->id, $this->fazenda, [$a->id, $b->id], 4480.00, '2026-09-22 09:00:00', 'autor-venda-original')['venda'];
        $this->gravaOAutor(fn () => $this->pedir('POST', "/api/vendas/{$venda->id}/corrigir", [
            'novos_animal_ids' => [$a->id], 'novo_valor_bruto' => 2915.50, 'chave_idempotencia' => 'autor-venda-corrigida',
        ])->assertSuccessful(), $this->gerente, 'venda_corrigida');
    }

    public function test_rebanho_existente_lote_saude_pesagem_e_gta_gravam_a_pessoa(): void
    {
        $this->gravaOAutor(fn () => $this->pedir('POST', '/api/patrimonio-inicial', [
            'data_referencia' => '2026-10-04',
            'grupos' => [['quantidade' => 3, 'sexo' => 'femea', 'categoria' => 'adulto', 'valor_por_cabeca' => '3150.00']],
            'chave_idempotencia' => 'autor-patrimonio',
        ])->assertSuccessful(), $this->gerente, 'patrimonio_inicial_registrado');

        $a = $this->animal(2100.00);
        $b = $this->animal(2200.00);
        $this->gravaOAutor(fn () => $this->pedir('POST', '/api/lotes', ['nome' => 'Lote do autor', 'animal_ids' => [$a->id, $b->id], 'chave_idempotencia' => 'autor-lote'])->assertSuccessful(), $this->gerente);

        $vacina = Insumo::create(['fazenda_id' => $this->fazenda, 'nome' => 'Vacina do autor', 'quantidade' => 100]);
        $tratado = $this->animal(2750.00);
        $this->gravaOAutor(fn () => $this->pedir('POST', '/api/eventos-saude', [
            'animal_ids' => [$tratado->id], 'insumo_id' => $vacina->id, 'quantidade' => 3, 'descricao' => 'Vacinação do autor',
            'data_aplicacao' => '2026-09-14 08:00:00', 'chave_idempotencia' => 'autor-saude',
        ])->assertSuccessful(), $this->gerente, 'evento_saude_registrado');

        $pesado = $this->animal(2900.00);
        $this->gravaOAutor(
            fn () => app(PesagemService::class)->registrar($this->gerente->id, $this->fazenda, $pesado->id, 312.5, '2026-09-15 08:00:00', 'autor-pesagem'),
            $this->gerente,
            'pesagem_registrada',
        );

        // O GTA só grava evento ao concluir (e a venda que ele gera grava o seu).
        $paraGta = $this->animal(3050.00);
        $gta = app(GtaService::class)->registrar($this->dona->id, $this->fazenda, [$paraGta->id], 'Frigorífico do Autor', 1, 8400.00, '2026-09-30 10:00:00', 'autor-gta')['gta'];
        $this->gravaOAutor(fn () => app(GtaService::class)->concluir($this->gerente->id, $gta->id), $this->gerente, 'gta_concluida');
    }

    public function test_a_separacao_e_a_gta_do_pacote_cinco_gravam_a_pessoa_quando_quem_faz_e_um_gerente(): void
    {
        $g = $this->gerente->id;
        $sepService = app(SeparacaoVendaService::class);
        $gtaService = app(GtaService::class);
        $novo = fn (float $custo): int => $this->animal($custo)->id;

        $separacao = null;
        $this->gravaOAutor(function () use (&$separacao, $sepService, $g, $novo) {
            $separacao = $sepService->registrar($g, $this->fazenda, [$novo(2110.00), $novo(2225.00)], 9300.00, '2026-09-20 00:00:00', 'autor-sep', 'Maria Souza')['separacao'];
        }, $this->gerente, 'separacao_venda_registrada');
        // A leitura mostra o nome de quem separou ("Separadas em ... por Bruno"): o evento da separação leva o gerente.
        $this->assertSame('Beto Gerente', $this->pedir('GET', "/api/separacoes-venda/{$separacao->id}")->assertOk()->json('separacao.separada_por'));
        $this->gravaOAutor(fn () => $sepService->concluir($g, $separacao->id, '2026-09-25', [$separacao->animal_ids[0]], 4400.50, 'autor-sep-concluir'), $this->gerente, 'separacao_venda_concluida');

        $cancelavel = $sepService->registrar($g, $this->fazenda, [$novo(2330.00)], 4100.00, '2026-09-20 00:00:00', 'autor-sep-2')['separacao'];
        $this->gravaOAutor(fn () => $sepService->cancelar($g, $cancelavel->id, 'O comprador desistiu', 'autor-sep-cancelar'), $this->gerente, 'separacao_venda_cancelada');
        $this->gravaOAutor(fn () => app(DesfazerCancelamentoSeparacaoService::class)->desfazer($g, $cancelavel->id, 'autor-sep-desfazer'), $this->gerente, 'separacao_cancelamento_desfeito');

        $gta = null;
        $this->gravaOAutor(function () use (&$gta, $gtaService, $cancelavel, $g) {
            $gta = $gtaService->registrar($g, $this->fazenda, $cancelavel->fresh()->animal_ids, 'Frigorífico do Autor', 1, 4300.00, '2026-09-26 00:00:00', 'autor-gta-sep', $cancelavel->id)['gta'];
        }, $this->gerente, 'gta_emitida');
        $this->assertContains('separacao_venda_virou_gta', EventoDominio::where('chave_idempotencia', 'like', 'autor-gta-sep%')->pluck('tipo')->all());
        $this->gravaOAutor(fn () => $gtaService->concluir($g, $gta->id, '2026-09-27'), $this->gerente, 'gta_concluida');
        $this->gravaOAutor(fn () => app(DesfazerConclusaoGtaService::class)->desfazer($g, $gta->id, 'autor-gta-desfazer'), $this->gerente, 'gta_conclusao_desfeita');

        $this->gravaOAutor(fn () => $gtaService->cancelar($g, $gta->id, 'Emitida em duplicidade', 'autor-gta-cancelar'), $this->gerente, 'gta_cancelada');
        $this->gravaOAutor(fn () => app(DesfazerCancelamentoGtaService::class)->desfazer($g, $gta->id, 'autor-gta-desfazer-canc'), $this->gerente, 'gta_cancelamento_desfeito');

        foreach (['desfazeres' => 3] as $tabela => $quantidade) {
            $this->assertSame($quantidade, DB::table($tabela)->where('usuario_id', $g)->count(), "{$tabela}: as 3 linhas do desfazer levam a pessoa");
        }
    }

    public function test_o_que_veio_da_etapa_dois_grava_a_pessoa_quando_quem_faz_e_um_gerente(): void
    {
        // Pastagem: criar e arquivar piquete, mover e desfazer o movimento.
        $criado = null;
        $this->gravaOAutor(function () use (&$criado) {
            $criado = (int) $this->pedir('POST', '/api/piquetes', ['nome' => 'Piquete do autor', 'chave_idempotencia' => 'autor-piq-criar'])->assertSuccessful()->json('piquete.id');
        }, $this->gerente, 'piquete_cadastrado');
        $this->gravaOAutor(fn () => $this->pedir('POST', "/api/piquetes/{$criado}/arquivar", ['chave_idempotencia' => 'autor-piq-arquivar'])->assertSuccessful(), $this->gerente);

        $lote = $this->loteComAnimais('Lote para mover', 1800.00);
        $destino = $this->piquete('Destino do autor');
        $movimento = null;
        $this->gravaOAutor(function () use ($lote, $destino, &$movimento) {
            $movimento = (int) $this->pedir('POST', '/api/pastagem/movimentos', [
                'data' => '2026-09-03', 'chave_idempotencia' => 'autor-mover',
                'selecao' => ['tipo' => 'lote', 'lote_id' => $lote->id, 'de_piquete_id' => null, 'de_sem_piquete' => false],
                'destinos' => [['piquete_id' => $destino]],
            ])->assertSuccessful()->json('movimento.id');
        }, $this->gerente, 'animais_movidos');
        $this->gravaOAutor(fn () => $this->pedir('POST', "/api/pastagem/movimentos/{$movimento}/desfazer", ['chave_idempotencia' => 'autor-mover-desfazer'])->assertSuccessful(), $this->gerente, 'movimento_pastagem_desfeito');

        // Configurações.
        $this->gravaOAutor(fn () => $this->pedir('PUT', '/api/configuracoes/pastagem', ['unidade_area' => 'alqueire_paulista', 'chave_idempotencia' => 'autor-config'])->assertSuccessful(), $this->gerente, 'configuracao_fazenda_alterada');

        // Desfazer a compra de insumo e informar a unidade do insumo.
        app(CompraInsumoService::class)->registrar($this->dona->id, $this->fazenda, $this->fornecedor()->id, [
            ['insumo_novo' => ['nome' => 'Ração do autor', 'unidade' => 'saco'], 'quantidade' => 12, 'valor_unitario' => 27.80],
        ], '2026-09-12', 'autor-compra-insumo');
        $compra = (int) DB::table('compras_insumo')->where('fazenda_id', $this->fazenda)->where('chave_idempotencia', 'autor-compra-insumo')->value('id');
        $this->gravaOAutor(fn () => $this->pedir('POST', "/api/compras-insumo/{$compra}/desfazer", ['chave_idempotencia' => 'autor-desfazer-insumo'])->assertSuccessful(), $this->gerente, 'compra_insumo_desfeita');

        $semUnidade = Insumo::create(['fazenda_id' => $this->fazenda, 'nome' => 'Sal sem unidade', 'quantidade' => 0, 'valor_referencia' => 0, 'unidade' => null]);
        $this->gravaOAutor(fn () => $this->pedir('POST', "/api/insumos/{$semUnidade->id}/unidade", ['unidade' => 'saco'])->assertSuccessful(), $this->gerente, 'insumo_unidade_informada');

        // Nome e função do animal.
        $animal = $this->animal(3300.00);
        $this->gravaOAutor(fn () => $this->pedir('POST', "/api/animais/{$animal->id}/nome", ['nome' => 'Faísca', 'chave_idempotencia' => 'autor-nome'])->assertSuccessful(), $this->gerente);
        $this->gravaOAutor(fn () => $this->pedir('POST', "/api/animais/{$animal->id}/funcao-reprodutiva", ['funcao' => 'rufiao', 'chave_idempotencia' => 'autor-funcao'])->assertSuccessful(), $this->gerente);
    }

    // --- a coluna do evento é a do fato

    public function test_onde_o_fato_guarda_a_pessoa_a_coluna_do_evento_e_a_mesma(): void
    {
        $this->gravaOAutor(fn () => $this->pedir('POST', '/api/piquetes', ['nome' => 'Piquete do histórico', 'chave_idempotencia' => 'fato-piquete'])->assertSuccessful(), $this->gerente);
        $this->fatoComAPessoa('piquete_historico', 'fato-piquete', $this->gerente);

        $this->gravaOAutor(fn () => $this->pedir('PUT', '/api/configuracoes/pastagem', ['unidade_area' => 'hectare', 'chave_idempotencia' => 'fato-config'])->assertSuccessful(), $this->gerente);
        $this->fatoComAPessoa('configuracao_fazenda_historico', 'fato-config', $this->gerente);

        $a = $this->animal(2500.00);
        $b = $this->animal(2610.00);
        $this->gravaOAutor(fn () => $this->pedir('POST', '/api/lotes', ['nome' => 'Lote do fato', 'animal_ids' => [$a->id, $b->id], 'chave_idempotencia' => 'fato-lote'])->assertSuccessful(), $this->gerente);
        $this->fatoComAPessoa('lote_historico', 'fato-lote', $this->gerente);

        $this->gravaOAutor(fn () => $this->pedir('POST', "/api/animais/{$a->id}/nome", ['nome' => 'Estrela', 'chave_idempotencia' => 'fato-nome'])->assertSuccessful(), $this->gerente);
        $this->fatoComAPessoa('animal_cadastro_historico', 'fato-nome', $this->gerente);

        $this->gravaOAutor(fn () => $this->pedir('POST', '/api/patrimonio-inicial', [
            'data_referencia' => '2026-10-04', 'grupos' => [['quantidade' => 2, 'sexo' => 'macho', 'categoria' => 'adulto', 'valor_por_cabeca' => '4040.00']],
            'chave_idempotencia' => 'fato-patrimonio',
        ])->assertSuccessful(), $this->gerente);
        $this->fatoComAPessoa('entradas_patrimonio_inicial', 'fato-patrimonio', $this->gerente);

        app(CompraInsumoService::class)->registrar($this->dona->id, $this->fazenda, $this->fornecedor()->id, [
            ['insumo_novo' => ['nome' => 'Sal do fato', 'unidade' => 'saco'], 'quantidade' => 9, 'valor_unitario' => 33.10],
        ], '2026-09-12', 'fato-compra-insumo');
        $compra = (int) DB::table('compras_insumo')->where('fazenda_id', $this->fazenda)->where('chave_idempotencia', 'fato-compra-insumo')->value('id');
        $this->gravaOAutor(fn () => $this->pedir('POST', "/api/compras-insumo/{$compra}/desfazer", ['chave_idempotencia' => 'fato-desfazer-insumo'])->assertSuccessful(), $this->gerente);
        $this->fatoComAPessoa('compras_insumo_desfeitas', 'fato-desfazer-insumo', $this->gerente);

        $lote = $this->loteComAnimais('Lote para o movimento', 1950.00);
        $destino = $this->piquete('Destino do fato');
        $movimento = null;
        $this->gravaOAutor(function () use ($lote, $destino, &$movimento) {
            $movimento = (int) $this->pedir('POST', '/api/pastagem/movimentos', [
                'data' => '2026-09-03', 'chave_idempotencia' => 'fato-mover',
                'selecao' => ['tipo' => 'lote', 'lote_id' => $lote->id, 'de_piquete_id' => null, 'de_sem_piquete' => false],
                'destinos' => [['piquete_id' => $destino]],
            ])->assertSuccessful()->json('movimento.id');
        }, $this->gerente);
        $this->fatoComAPessoa('movimentos_pastagem', 'fato-mover', $this->gerente);
        $this->gravaOAutor(fn () => $this->pedir('POST', "/api/pastagem/movimentos/{$movimento}/desfazer", ['chave_idempotencia' => 'fato-mover-desfazer'])->assertSuccessful(), $this->gerente);
        $this->assertSame($this->gerente->id, (int) DB::table('movimentos_pastagem')->where('id', $movimento)->value('desfeito_por'), 'movimentos_pastagem.desfeito_por');
    }

    // --- a leitura do autor

    public function test_o_detalhe_da_compra_traz_quem_registrou_como_texto(): void
    {
        $fornecedor = $this->fornecedor();
        $compra = (int) $this->pedir('POST', '/api/compras', [
            'fornecedor_id' => $fornecedor->id, 'valores_por_animal' => [3900.00, 4725.00], 'data_compra' => '2026-10-02', 'chave_idempotencia' => 'leitura-compra',
        ])->assertSuccessful()->json('compra.id');

        $detalhe = $this->pedir('GET', "/api/compras/{$compra}")->assertSuccessful();

        $this->assertSame('Beto Gerente', $detalhe->json('registrado_por'));
    }

    public function test_o_detalhe_da_venda_traz_quem_registrou_e_na_venda_corrigida_quem_corrigiu(): void
    {
        $a = $this->animal(1300.00);
        $b = $this->animal(1380.00);
        $original = app(VendaService::class)->registrar($this->dona->id, $this->fazenda, [$a->id, $b->id], 4480.00, '2026-09-22 09:00:00', 'leitura-venda')['venda'];

        $this->assertSame('Ana Dona', $this->pedir('GET', "/api/vendas/{$original->id}")->assertSuccessful()->json('registrado_por'));

        $corrigida = (int) $this->pedir('POST', "/api/vendas/{$original->id}/corrigir", [
            'novos_animal_ids' => [$a->id], 'novo_valor_bruto' => 2915.50, 'chave_idempotencia' => 'leitura-venda-corrigida',
        ])->assertSuccessful()->json('venda.id');

        $this->assertSame('Beto Gerente', $this->pedir('GET', "/api/vendas/{$corrigida}")->assertSuccessful()->json('registrado_por'), 'na venda corrigida, quem corrigiu');
    }

    public function test_evento_antigo_sem_pessoa_da_null_e_nunca_um_objeto(): void
    {
        $fornecedor = $this->fornecedor();
        $compra = (int) $this->pedir('POST', '/api/compras', [
            'fornecedor_id' => $fornecedor->id, 'valores_por_animal' => [3100.00, 4800.00], 'data_compra' => '2026-10-02', 'chave_idempotencia' => 'antigo-compra',
        ])->assertSuccessful()->json('compra.id');
        EventoDominio::where('fazenda_id', $this->fazenda)->where('chave_idempotencia', 'antigo-compra:evento')->update(['usuario_id' => null]);

        $detalhe = $this->pedir('GET', "/api/compras/{$compra}")->assertSuccessful();

        $this->assertArrayHasKey('registrado_por', $detalhe->json());
        $this->assertNull($detalhe->json('registrado_por'));
    }

    public function test_a_linha_do_incendio_no_historico_do_piquete_traz_quem_registrou_e_o_antigo_da_null(): void
    {
        $piquete = $this->piquete('Piquete queimado');
        $this->pedir('POST', '/api/incendios', ['piquete_id' => $piquete, 'data_incendio' => '2026-08-20', 'chave_idempotencia' => 'incendio-novo'])->assertSuccessful();

        $incendio = fn () => collect($this->pedir('GET', "/api/piquetes/{$piquete}")->assertSuccessful()->json('piquete.historico'))->firstWhere('tipo', 'incendio');

        $this->assertSame('Beto Gerente', $incendio()['usuario']);

        // O incêndio antigo, sem pessoa no evento, continua `null` (F7).
        EventoDominio::where('fazenda_id', $this->fazenda)->where('chave_idempotencia', 'incendio-novo:evento')->update(['usuario_id' => null]);
        $this->assertNull($incendio()['usuario']);
    }

    // --- a fazenda apagada

    public function test_registrar_numa_fazenda_apagada_nao_deixa_efeito_nenhum_nem_no_mover(): void
    {
        $lote = $this->loteComAnimais('Lote parado', 2050.00);
        $destino = $this->piquete('Destino que nao recebe');
        $fornecedor = $this->fornecedor();
        Fazenda::findOrFail($this->fazenda)->forceFill(['apagada_em' => now()])->save();

        $antes = $this->contagens();
        $this->pedir('POST', '/api/compras', [
            'fornecedor_id' => $fornecedor->id, 'valores_por_animal' => [5000.00], 'data_compra' => '2026-10-02', 'chave_idempotencia' => 'apagada-compra',
        ])->assertStatus(422);
        $this->pedir('POST', '/api/pastagem/movimentos', [
            'data' => '2026-09-03', 'chave_idempotencia' => 'apagada-mover',
            'selecao' => ['tipo' => 'lote', 'lote_id' => $lote->id, 'de_piquete_id' => null, 'de_sem_piquete' => false],
            'destinos' => [['piquete_id' => $destino]],
        ])->assertStatus(422);

        $this->assertSame($antes, $this->contagens());
        $this->assertSame(0, Animal::where('lote_id', $lote->id)->whereNotNull('piquete_id')->count(), 'nenhum animal mudou de piquete');
    }

    /** A fazenda é apagada no meio da ação, depois do acesso conferido: o evento recusa e a transação inteira volta (DA13). */
    public function test_fazenda_apagada_no_meio_da_compra_volta_a_transacao_inteira(): void
    {
        $fornecedor = $this->fornecedor();
        $antes = $this->contagens();

        $recusou = false;
        $this->apagarNaPrimeiraGravacaoEm('compras', function () use ($fornecedor, &$recusou) {
            try {
                app(CompraService::class)->registrar($this->gerente->id, $this->fazenda, $fornecedor->id, [4400.00, 5150.00], '2026-10-02', 'meio-compra');
            } catch (DomainException) {
                $recusou = true;
            }
        });

        $this->assertTrue($recusou, 'o evento devia recusar a fazenda apagada');

        $this->assertSame($antes, $this->contagens(), 'nenhum registro da compra ficou');
    }

    public function test_fazenda_apagada_no_meio_do_mover_nao_muda_nenhum_animal_de_piquete(): void
    {
        $lote = $this->loteComAnimais('Lote do meio', 2150.00);
        $destino = $this->piquete('Destino do meio');
        $antes = $this->contagens();

        $recusou = false;
        $this->apagarNaPrimeiraGravacaoEm('movimentos_pastagem', function () use ($lote, $destino, &$recusou) {
            try {
                app(MovimentoPastagemService::class)->mover($this->gerente->id, $this->fazenda, [
                    'data' => '2026-09-03', 'chave_idempotencia' => 'meio-mover',
                    'selecao' => ['tipo' => 'lote', 'lote_id' => $lote->id, 'de_piquete_id' => null, 'de_sem_piquete' => false],
                    'destinos' => [['piquete_id' => $destino]],
                ]);
            } catch (DomainException) {
                $recusou = true;
            }
        });

        $this->assertTrue($recusou, 'o evento devia recusar a fazenda apagada');

        $this->assertSame(0, Animal::where('lote_id', $lote->id)->whereNotNull('piquete_id')->count(), 'nenhum animal mudou de piquete');
        $this->assertSame($antes, $this->contagens());
    }

    /** @return array<string,int> */
    private function contagens(): array
    {
        return [
            'eventos' => EventoDominio::count(),
            'compras' => DB::table('compras')->count(),
            'animais' => Animal::count(),
            'animais_em_piquete' => Animal::whereNotNull('piquete_id')->count(),
            'movimentos' => DB::table('movimentos_pastagem')->count(),
        ];
    }

    /**
     * Marca a fazenda como apagada logo depois do primeiro INSERT na tabela, como se outra pessoa a apagasse naquele
     * instante. A marca usa a mesma conexão (o sqlite em memória não tem outra) e por isso volta junto com a transação
     * recusada: o teste confere que a marca foi feita pelo $apagou, e não lendo a fazenda depois.
     */
    private function apagarNaPrimeiraGravacaoEm(string $tabela, Closure $acao): void
    {
        $apagou = false;
        DB::listen(function ($consulta) use ($tabela, &$apagou) {
            if (! $apagou && stripos($consulta->sql, 'insert into "'.$tabela.'"') === 0) {
                $apagou = true;
                DB::table('fazendas')->where('id', $this->fazenda)->update(['apagada_em' => now()]);
            }
        });
        $acao();
        $this->assertTrue($apagou, "a ação devia gravar em {$tabela}");
    }

    // --- o frete do pacote 6 e a contratação de funcionário

    public function test_o_frete_do_pacote_seis_grava_a_pessoa_do_gerente_e_o_lance_a_do_motorista(): void
    {
        $g = $this->gerente->id;
        app(ConfiguracaoPlataformaService::class)->definirComissaoFrete(Usuario::create(['nome' => 'Admin do Frete', 'eh_administrador' => true])->id, 10.0);
        $conta = Usuario::create(['nome' => 'Carlos Frota', 'email' => 'carlos@autor.test']);
        $conta->forceFill(['email_confirmado_em' => now()])->save();
        $m = app(MotoristaService::class)->cadastrar($conta->id, [
            'documento' => '52998224725', 'cnh' => '12345678901', 'placa' => 'ABC1D23', 'telefone' => '67991234567', 'cidade' => 'Campo Grande', 'uf' => 'MS',
        ]);
        app(MotoristaService::class)->aprovar($m->id);
        $pedido = ['origem_cidade' => 'Corguinho', 'origem_uf' => 'MS', 'destino_cidade' => 'Campo Grande', 'destino_uf' => 'MS', 'cabecas' => 38, 'sexo' => 'macho',
            'categoria' => 'adulto', 'data_desejada' => now()->addDays(8)->format('Y-m-d'), 'embarque' => 'Curral da MS-080', 'telefone_contato' => '67998123456'];
        $ordens = app(OrdemFreteService::class);
        $lances = app(PropostaFreteService::class);

        $ordem = null;
        $this->gravaOAutor(function () use (&$ordem, $ordens, $g, $pedido) {
            $ordem = $ordens->solicitar($g, $this->fazenda, 'autor-frete', $pedido)['ordem_frete'];
        }, $this->gerente, 'ordem_frete_solicitada');

        // O lance é do motorista, não da fazenda: o evento leva a conta dele.
        $lance = null;
        $this->gravaOAutor(function () use (&$lance, $lances, $conta, $ordem) {
            $lance = $lances->darLance($conta->id, $ordem->id, 5480.00, 'autor-lance')['proposta'];
        }, $conta, 'lance_frete_dado');
        $this->gravaOAutor(fn () => $lances->retirar($conta->id, $lance->id), $conta, 'lance_frete_retirado');

        $segundo = $lances->darLance($conta->id, $ordem->id, 5120.00, 'autor-lance-2')['proposta'];
        $this->gravaOAutor(fn () => $lances->aceitarProposta($g, $ordem->id, $segundo->id, '2027-01-20'), $this->gerente, 'ordem_frete_aceita');
        $this->gravaOAutor(fn () => app(DesfazerContratacaoFreteService::class)->desfazer($g, $this->fazenda, $ordem->id, 'autor-frete-desfazer', 'O caminhão quebrou'), $this->gerente, 'ordem_frete_contratacao_desfeita');
        $this->assertSame(1, DB::table('desfazeres')->where('usuario_id', $g)->where('tipo', 'frete_contratacao')->count());

        $outra = $ordens->solicitar($g, $this->fazenda, 'autor-frete-2', $pedido)['ordem_frete'];
        $this->gravaOAutor(fn () => $ordens->cancelar($g, $outra->id), $this->gerente, 'ordem_frete_cancelada');
    }

    public function test_a_contratacao_do_funcionario_grava_o_dia_e_a_pessoa_que_contratou_e_a_que_desligou(): void
    {
        $servico = app(FuncionarioService::class);

        $funcionario = null;
        $this->gravaOAutor(function () use (&$funcionario, $servico) {
            $funcionario = $servico->contratar($this->gerente->id, $this->fazenda, 'Joaquim Peão', 'Peão', 2310.00, '2026-09-10 08:00:00', 'autor-func')['funcionario'];
        }, $this->gerente);
        $this->assertSame('2026-09-10 00:00:00', $funcionario->fresh()->data_contratacao->format('Y-m-d H:i:s'));

        $this->gravaOAutor(fn () => $servico->desligar($this->dona->id, $funcionario->id, '2026-09-20'), $this->dona);
        $linha = collect($this->pedir('GET', '/api/funcionarios')->assertOk()->json('funcionarios'))->firstWhere('id', $funcionario->id);
        $this->assertSame('Beto Gerente', $linha['registrado_por']);
        $this->assertSame(['em' => '2026-09-20', 'por' => 'Ana Dona'], $linha['desligado']);
    }

    public function test_o_envio_do_campo_grava_o_vaqueiro_no_recebimento_e_o_gerente_em_cada_resolucao(): void
    {
        $vaqueiro = Usuario::create(['nome' => 'José Pereira', 'email' => 'jose@autor.test']);
        Papel::create(['usuario_id' => $vaqueiro->id, 'fazenda_id' => $this->fazenda, 'papel' => 'vaqueiro']);
        $campo = app(EnvioDoCampoService::class);
        $validacao = app(ValidacaoService::class);
        $a = $this->animal(3141.00);

        $pesagem = null;
        $this->gravaOAutor(function () use (&$pesagem, $campo, $vaqueiro, $a) {
            $pesagem = $campo->receber($vaqueiro->id, $this->fazenda, [
                'tipo' => 'pesagem', 'chave_idempotencia' => 'autor-campo-pesagem', 'dia' => '2026-09-10', 'pesagens' => [['animal_id' => $a->id, 'peso' => 377.5]],
            ])['envio'];
        }, $vaqueiro, 'envio_recebido');
        $relato = null;
        $this->gravaOAutor(function () use (&$relato, $campo, $vaqueiro) {
            $relato = $campo->receber($vaqueiro->id, $this->fazenda, [
                'tipo' => 'ocorrencia', 'chave_idempotencia' => 'autor-campo-relato', 'dia' => '2026-09-10', 'alvo_tipo' => 'outro', 'texto' => 'Cerca caída',
            ])['envio'];
        }, $vaqueiro, 'envio_recebido');

        // A sessão e a pesagem ficam com quem pesou (o vaqueiro); a validação, com o gerente, que validou.
        $marca = $this->marca();
        $validacao->validar($this->gerente->id, $this->fazenda, $pesagem->id);
        $novos = $this->eventosDepoisDe($marca)->groupBy('tipo');
        $this->assertSame([$this->gerente->id], $novos['envio_validado']->pluck('usuario_id')->all(), 'a validação é de quem validou');
        $this->assertSame([$vaqueiro->id], $novos['pesagem_registrada']->pluck('usuario_id')->all(), 'o evento da pesagem é de quem pesou');
        $this->assertSame($vaqueiro->id, (int) DB::table('sessoes_pesagem')->value('usuario_id'));
        $this->assertSame($this->gerente->id, (int) DB::table('sessoes_pesagem')->value('validado_por'));

        $this->gravaOAutor(fn () => $validacao->guardarComoRelato($this->gerente->id, $this->fazenda, $relato->id), $this->gerente, 'envio_relato');
        $this->gravaOAutor(fn () => $validacao->voltarParaAValidar($this->gerente->id, $this->fazenda, $relato->id), $this->gerente, 'envio_reaberto');
        $this->gravaOAutor(fn () => $validacao->descartar($this->gerente->id, $this->fazenda, $relato->id, 'Já consertada'), $this->gerente, 'envio_descartado');
    }
}
