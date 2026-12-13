<?php

namespace Tests\Feature\VerticalDesfazer;

use App\Models\Fazenda;
use App\Models\Usuario;
use App\Services\AuthService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * Etapa 4, pacote 1 (E4-A1.05, DE14): as quatro migrações do pacote sobem, descem e sobem,
 * sem perder dado das tabelas antigas, e o down() que não cabe PARA com uma frase e não
 * apaga nada. Molde: `VerticalCompraInsumo/MigracaoUnidadeECompraDesfeitaTest`.
 */
class MigracaoDesfazerTest extends TestCase
{
    use RefreshDatabase;

    private const ARQUIVOS = [
        'desfazeres' => '2026_12_15_100001_desfazeres.php',
        'pagamento' => '2026_12_15_100002_pagamento_desfeito_e_parcela_cancelada.php',
        'entrada' => '2026_12_15_100003_entrada_no_rebanho.php',
        'protocolo' => '2026_12_15_100004_protocolo_interrompido_e_venda_anulada.php',
    ];

    private ?Usuario $usuario = null;

    private function migracao(string $nome): Migration
    {
        return require __DIR__.'/../../../database/migrations/'.self::ARQUIVOS[$nome];
    }

    private function fazenda(string $nome = 'Fazenda Boa Vista', string $estado = 'MT'): Fazenda
    {
        return Fazenda::create(['nome' => $nome, 'estado' => $estado]);
    }

    private function usuario(): Usuario
    {
        return $this->usuario ??= app(AuthService::class)->registrar('Marta', 'marta@fazenda.com', null, 'senha123');
    }

    private function indice(string $tabela, string $nome): ?array
    {
        foreach (Schema::getIndexes($tabela) as $indice) {
            if ($indice['name'] === $nome) {
                return $indice;
            }
        }

        return null;
    }

    private function animal(Fazenda $fazenda, string $status = 'ativo', float $custo = 100): int
    {
        return DB::table('animais')->insertGetId([
            'fazenda_id' => $fazenda->id, 'status' => $status, 'custo_aquisicao' => $custo,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function compra(Fazenda $fazenda, string $dia, string $chave, float $valor = 900): int
    {
        $fornecedor = DB::table('fornecedores')->insertGetId([
            'nome' => 'Fornecedor '.$chave, 'fazenda_dona_id' => $fazenda->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('compras')->insertGetId([
            'fazenda_id' => $fazenda->id, 'fornecedor_id' => $fornecedor, 'chave_idempotencia' => $chave,
            'data_compra' => $dia.' 14:30:00', 'valor_total' => $valor, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function obrigacao(Fazenda $fazenda, int $compraId, float $valor = 900): int
    {
        return DB::table('obrigacoes_financeiras')->insertGetId([
            'fazenda_id' => $fazenda->id, 'compra_id' => $compraId, 'direcao' => 'a_pagar', 'valor' => $valor,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function parcela(int $obrigacaoId, ?string $pagoEm, float $valor, array $extra = []): int
    {
        return DB::table('formas_pagamento')->insertGetId(array_merge([
            'obrigacao_financeira_id' => $obrigacaoId, 'nome' => 'Parcela', 'unidade' => 'reais', 'valor' => $valor,
            'data' => '2026-11-01', 'vencimento' => '2026-12-01', 'pago_em' => $pagoEm,
            'meio_liquidacao' => $pagoEm ? 'pix' : null, 'valor_liquidado_reais' => $pagoEm ? $valor : null,
            'created_at' => now(), 'updated_at' => now(),
        ], $extra));
    }

    /** Desce as quatro, na ordem inversa, para gravar dado como era antes do pacote. */
    private function descerTodas(): void
    {
        // O SQLite refaz a tabela para soltar a chave estrangeira e recusa o `drop table` da
        // obrigação com parcelas apontando para ela; o MySQL só solta a chave. A conferência
        // das chaves fica para o fim da transação.
        DB::statement('PRAGMA defer_foreign_keys = ON');

        foreach (['protocolo', 'entrada', 'pagamento', 'desfazeres'] as $nome) {
            $this->migracao($nome)->down();
        }
    }

    private function subirTodas(): void
    {
        foreach (['desfazeres', 'pagamento', 'entrada', 'protocolo'] as $nome) {
            $this->migracao($nome)->up();
        }
    }

    private function recusaDescer(string $nome, string $trecho): void
    {
        try {
            $this->migracao($nome)->down();
            $this->fail('o down() devia parar');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($trecho, $e->getMessage());
        }
    }

    public function test_sobe_com_tabela_colunas_e_indices(): void
    {
        foreach (['id', 'fazenda_id', 'tipo', 'registro_id', 'ocorrencia', 'usuario_id', 'motivo', 'detalhe', 'chave_idempotencia', 'created_at'] as $coluna) {
            $this->assertTrue(Schema::hasColumn('desfazeres', $coluna), $coluna);
        }
        $this->assertFalse(Schema::hasColumn('desfazeres', 'updated_at'));
        $this->assertTrue(Schema::hasColumn('obrigacoes_financeiras', 'desfazer_id'));

        $umaVez = $this->indice('desfazeres', 'desfazeres_tipo_registro_id_ocorrencia_unique');
        $this->assertNotNull($umaVez);
        $this->assertTrue($umaVez['unique']);
        $this->assertSame(['tipo', 'registro_id', 'ocorrencia'], $umaVez['columns']);

        $reenvio = $this->indice('desfazeres', 'desfazeres_fazenda_id_chave_idempotencia_unique');
        $this->assertNotNull($reenvio);
        $this->assertTrue($reenvio['unique']);
        $this->assertSame(['fazenda_id', 'chave_idempotencia'], $reenvio['columns']);

        $this->assertTrue(Schema::hasColumns('formas_pagamento', ['numero_pagamento', 'cancelada_em', 'diferenca_do_pagamento']));
        // LC9: o UNIQUE da diferença é o composto; o simples não existe mais.
        $diferenca = $this->indice('formas_pagamento', 'formas_pagamento_diferenca_pagamento_unique');
        $this->assertNotNull($diferenca);
        $this->assertTrue($diferenca['unique']);
        $this->assertSame(['diferenca_de_forma_pagamento_id', 'diferenca_do_pagamento'], $diferenca['columns']);
        $this->assertNull($this->indice('formas_pagamento', 'formas_pagamento_diferenca_de_forma_pagamento_id_unique'));
        $this->assertTrue(Schema::hasColumn('animais', 'data_entrada'));
        $this->assertTrue(Schema::hasColumns('etapas_protocolo', ['nao_feita_em', 'saida_tipo', 'saida_id']));
        $this->assertTrue(Schema::hasColumn('protocolos_reprodutivos', 'interrompido_em'));
        $this->assertTrue(Schema::hasColumn('vendas', 'anulacao'));
        $this->assertNotNull($this->indice('etapas_protocolo', 'etapas_protocolo_saida_index'));
    }

    public function test_o_banco_recusa_desfazer_duas_vezes_o_mesmo_registro_e_a_mesma_chave(): void
    {
        $fazenda = $this->fazenda();
        $linha = fn (string $tipo, int $registro, int $ocorrencia, string $chave) => DB::table('desfazeres')->insert([
            'fazenda_id' => $fazenda->id, 'tipo' => $tipo, 'registro_id' => $registro, 'ocorrencia' => $ocorrencia,
            'usuario_id' => $this->usuario()->id, 'chave_idempotencia' => $chave, 'created_at' => now(),
        ]);

        $linha('pagamento', 7, 1, 'k1');
        $linha('pagamento', 7, 2, 'k2'); // outro pagamento da mesma parcela cabe
        $linha('compra', 7, 1, 'k3');    // outro tipo com o mesmo id cabe
        $this->assertSame(3, DB::table('desfazeres')->count());

        try {
            $linha('pagamento', 7, 1, 'k4');
            $this->fail('o mesmo pagamento não se desfaz duas vezes');
        } catch (QueryException) {
        }

        $this->expectException(QueryException::class);
        $linha('compra', 8, 1, 'k1');
    }

    public function test_desce_sobe_e_desce_de_novo_sem_perder_obrigacao_parcela_animal_nem_venda(): void
    {
        $fazenda = $this->fazenda();
        $compra = $this->compra($fazenda, '2026-11-20', 'c-1');
        $obrigacao = $this->obrigacao($fazenda, $compra);
        $paga = $this->parcela($obrigacao, '2026-11-25', 300);
        $pendente = $this->parcela($obrigacao, null, 600);
        $animal = $this->animal($fazenda);

        $this->descerTodas();
        $this->assertFalse(Schema::hasTable('desfazeres'));
        $this->assertFalse(Schema::hasColumn('obrigacoes_financeiras', 'desfazer_id'));
        $this->assertFalse(Schema::hasColumn('formas_pagamento', 'numero_pagamento'));
        $this->assertFalse(Schema::hasColumn('formas_pagamento', 'cancelada_em'));
        $this->assertFalse(Schema::hasColumn('formas_pagamento', 'diferenca_do_pagamento'));
        $this->assertNotNull($this->indice('formas_pagamento', 'formas_pagamento_diferenca_de_forma_pagamento_id_unique'), 'o UNIQUE simples volta');
        $this->assertNull($this->indice('formas_pagamento', 'formas_pagamento_diferenca_pagamento_unique'));
        $this->assertFalse(Schema::hasColumn('animais', 'data_entrada'));
        $this->assertFalse(Schema::hasColumn('etapas_protocolo', 'saida_tipo'));
        $this->assertFalse(Schema::hasColumn('protocolos_reprodutivos', 'interrompido_em'));
        $this->assertFalse(Schema::hasColumn('vendas', 'anulacao'));
        $this->assertNull($this->indice('etapas_protocolo', 'etapas_protocolo_saida_index'));
        $this->assertSame(1, DB::table('obrigacoes_financeiras')->count());
        $this->assertSame(2, DB::table('formas_pagamento')->count());
        $this->assertSame(1, DB::table('animais')->count());

        $this->subirTodas();
        $this->assertTrue(Schema::hasTable('desfazeres'));
        $this->assertSame(0, DB::table('desfazeres')->count());
        $this->assertNull(DB::table('obrigacoes_financeiras')->value('desfazer_id'));
        $this->assertSame(1, (int) DB::table('formas_pagamento')->where('id', $paga)->value('numero_pagamento'));
        $this->assertSame(0, (int) DB::table('formas_pagamento')->where('id', $pendente)->value('numero_pagamento'));
        $this->assertNull(DB::table('formas_pagamento')->where('id', $paga)->value('cancelada_em'));
        $this->assertNull(DB::table('animais')->where('id', $animal)->value('data_entrada'), 'animal sem compra, nascimento nem transferência fica sem limite (FD2)');

        $this->descerTodas();
        $this->subirTodas();
        $this->assertTrue(Schema::hasTable('desfazeres'));
        $this->assertNotNull($this->indice('desfazeres', 'desfazeres_tipo_registro_id_ocorrencia_unique'));
        $this->assertSame(2, DB::table('formas_pagamento')->count());
        $this->assertSame(1, (int) DB::table('formas_pagamento')->where('id', $paga)->value('numero_pagamento'));
    }

    public function test_numero_do_pagamento_sobe_1_nas_pagas_e_0_nas_pendentes_com_valores_diferentes(): void
    {
        $fazenda = $this->fazenda();
        $obrigacao = $this->obrigacao($fazenda, $this->compra($fazenda, '2026-11-20', 'c-1'), 1000);
        $this->migracao('pagamento')->down();

        $paga1 = $this->parcela($obrigacao, '2026-11-25', 125.50);
        $paga2 = $this->parcela($obrigacao, '2026-11-26', 310.75);
        $aberta = $this->parcela($obrigacao, null, 563.75);

        $this->migracao('pagamento')->up();

        $this->assertSame([1, 1, 0], [
            (int) DB::table('formas_pagamento')->where('id', $paga1)->value('numero_pagamento'),
            (int) DB::table('formas_pagamento')->where('id', $paga2)->value('numero_pagamento'),
            (int) DB::table('formas_pagamento')->where('id', $aberta)->value('numero_pagamento'),
        ]);
        $this->assertSame('310.75', number_format((float) DB::table('formas_pagamento')->where('id', $paga2)->value('valor'), 2, '.', ''), 'o valor não muda');
        $this->assertSame('2026-11-26', DB::table('formas_pagamento')->where('id', $paga2)->value('pago_em'));
    }

    public function test_down_do_pagamento_para_com_parcela_paga_mais_de_uma_vez_ou_cancelada_e_nao_apaga_nada(): void
    {
        $fazenda = $this->fazenda();
        $obrigacao = $this->obrigacao($fazenda, $this->compra($fazenda, '2026-11-20', 'c-1'));
        $this->parcela($obrigacao, '2026-11-25', 300, ['numero_pagamento' => 1]);

        // Controle negativo: paga uma vez só cabe, o down() desce.
        DB::statement('PRAGMA defer_foreign_keys = ON');
        $this->migracao('pagamento')->down();
        $this->assertFalse(Schema::hasColumn('formas_pagamento', 'numero_pagamento'));
        $this->migracao('pagamento')->up();

        // Paga, desfeita e agora pendente (numero 1, sem pago_em): o próximo seria o 2º pagamento.
        $desfeita = $this->parcela($obrigacao, null, 200, ['numero_pagamento' => 1]);
        $this->recusaDescer('pagamento', '1 parcela');
        $this->assertTrue(Schema::hasColumn('formas_pagamento', 'numero_pagamento'));
        DB::table('formas_pagamento')->where('id', $desfeita)->update(['numero_pagamento' => 0]);

        // Paga duas vezes (paga de novo depois de desfeita).
        $duas = $this->parcela($obrigacao, '2026-12-03', 150, ['numero_pagamento' => 2]);
        $this->recusaDescer('pagamento', 'mais de uma vez');
        $this->assertTrue(Schema::hasColumn('formas_pagamento', 'numero_pagamento'));
        DB::table('formas_pagamento')->where('id', $duas)->update(['numero_pagamento' => 1]);

        // Cancelada.
        $cancelada = $this->parcela($obrigacao, null, 90, ['cancelada_em' => '2026-12-04 10:00:00']);
        $this->recusaDescer('pagamento', 'cancelada');
        $this->assertTrue(Schema::hasColumn('formas_pagamento', 'cancelada_em'));
        $this->assertSame(4, DB::table('formas_pagamento')->count(), 'parar não apaga nada');

        DB::table('formas_pagamento')->where('id', $cancelada)->update(['cancelada_em' => null]);
        $this->migracao('pagamento')->down();
        $this->assertFalse(Schema::hasColumn('formas_pagamento', 'cancelada_em'));
        $this->assertSame(4, DB::table('formas_pagamento')->count());
    }

    public function test_data_de_entrada_vem_da_compra_do_nascimento_e_da_transferencia_e_fica_nula_sem_origem(): void
    {
        $origem = $this->fazenda('Origem', 'MT');   // America/Cuiaba, UTC-4
        $destino = $this->fazenda('Destino', 'SP');
        $this->migracao('entrada')->down();

        $comCompra = $this->animal($origem);
        $comDuasVersoes = $this->animal($origem);
        $semCompra = $this->animal($origem);
        $nascido = $this->animal($origem, 'ativo', 0);
        $doInicial = $this->animal($origem);
        $animalOrigem = $this->animal($origem);
        $animalDestino = $this->animal($destino);

        $compra = $this->compra($origem, '2026-11-10', 'c-1');
        $compraNova = $this->compra($origem, '2026-11-12', 'c-2');
        DB::table('compra_itens')->insert([
            ['compra_id' => $compra, 'animal_id' => $comCompra, 'valor' => 400, 'created_at' => now(), 'updated_at' => now()],
            ['compra_id' => $compra, 'animal_id' => $comDuasVersoes, 'valor' => 500, 'created_at' => now(), 'updated_at' => now()],
            ['compra_id' => $compraNova, 'animal_id' => $comDuasVersoes, 'valor' => 510, 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('nascimentos')->insert([
            'fazenda_id' => $origem->id, 'animal_ids' => json_encode([$nascido]), 'data_nascimento' => '2026-10-03 06:00:00',
            'chave_idempotencia' => 'n-1', 'created_at' => now(), 'updated_at' => now(),
        ]);

        // 02/12 03:30 UTC é 01/12 23:30 em Cuiabá (UTC-4, a origem) e 02/12 00:30 em São Paulo (UTC-3, o
        // destino): a chegada vale pelo dia do destino, 02/12 (DAr13), como o serviço grava daqui em diante.
        $transferencia = DB::table('transferencias_fazenda')->insertGetId([
            'fazenda_origem_id' => $origem->id, 'fazenda_destino_id' => $destino->id, 'chave_idempotencia' => 't-1',
            'data_transferencia' => '2026-12-02 03:30:00', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('transferencia_animal')->insert([
            'transferencia_id' => $transferencia, 'animal_origem_id' => $animalOrigem, 'animal_destino_id' => $animalDestino,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->migracao('entrada')->up();

        $dia = fn (int $id) => DB::table('animais')->where('id', $id)->value('data_entrada');
        $this->assertSame('2026-11-10', $dia($comCompra));
        $this->assertSame('2026-11-12', $dia($comDuasVersoes), 'a versão mais recente da compra');
        $this->assertNull($dia($semCompra));
        $this->assertSame('2026-10-03', $dia($nascido));
        $this->assertNull($dia($doInicial));
        $this->assertNull($dia($animalOrigem), 'o da origem saiu: não ganha entrada');
        $this->assertSame('2026-12-02', $dia($animalDestino), 'o dia do destino, não o da origem (01/12)');
    }

    public function test_down_da_entrada_para_com_animal_desfeito_e_desce_com_animal_com_e_sem_compra(): void
    {
        $fazenda = $this->fazenda();
        $comCompra = $this->animal($fazenda);
        $semCompra = $this->animal($fazenda);
        DB::table('animais')->where('id', $comCompra)->update(['data_entrada' => '2026-11-10']);

        $desfeito = $this->animal($fazenda, 'desfeito');
        $this->recusaDescer('entrada', '1 animal');
        $this->assertTrue(Schema::hasColumn('animais', 'data_entrada'));
        $this->assertSame('2026-11-10', DB::table('animais')->where('id', $comCompra)->value('data_entrada'), 'parar não apaga nada');

        DB::table('animais')->where('id', $desfeito)->update(['status' => 'ativo']);
        $this->migracao('entrada')->down();
        $this->assertFalse(Schema::hasColumn('animais', 'data_entrada'));
        $this->assertSame(3, DB::table('animais')->count());
        $this->assertSame(['ativo', 'ativo', 'ativo'], DB::table('animais')->orderBy('id')->pluck('status')->all());
        $this->assertNotNull($semCompra);
    }

    public function test_down_do_protocolo_para_com_venda_anulada_etapa_fechada_ou_protocolo_interrompido_e_desce_sem_eles(): void
    {
        $fazenda = $this->fazenda();
        $protocolo = DB::table('protocolos_reprodutivos')->insertGetId([
            'fazenda_id' => $fazenda->id, 'animal_ids' => json_encode([1]), 'data_inicio' => '2026-12-01 00:00:00',
            'status' => 'em_andamento', 'chave_idempotencia' => 'p-1', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $etapa = DB::table('etapas_protocolo')->insertGetId([
            'fazenda_id' => $fazenda->id, 'protocolo_reprodutivo_id' => $protocolo, 'tipo' => 'iatf',
            'data_prevista' => '2026-12-09 00:00:00', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $venda = DB::table('vendas')->insertGetId([
            'fazenda_id' => $fazenda->id, 'chave_idempotencia' => 'v-1', 'animal_ids' => json_encode([]),
            'valor_bruto' => 0, 'cpv' => 0, 'deducao_fiscal' => 0, 'fiscal_e_premissa' => true, 'receita_liquida' => 0,
            'anulacao' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->recusaDescer('protocolo', '1 venda');
        $this->assertTrue(Schema::hasColumn('vendas', 'anulacao'));
        DB::table('vendas')->where('id', $venda)->update(['anulacao' => false]);

        // LC30: a etapa fechada por uma saída parece aberta sem a coluna, e se faria num animal que saiu.
        DB::table('etapas_protocolo')->where('id', $etapa)->update(['nao_feita_em' => '2026-12-05', 'saida_tipo' => 'venda', 'saida_id' => 42]);
        $this->recusaDescer('protocolo', '1 etapa');
        $this->assertTrue(Schema::hasColumn('etapas_protocolo', 'nao_feita_em'));
        $this->assertSame('2026-12-05', DB::table('etapas_protocolo')->where('id', $etapa)->value('nao_feita_em'), 'parar não apaga nada');
        DB::table('etapas_protocolo')->where('id', $etapa)->update(['nao_feita_em' => null, 'saida_tipo' => null, 'saida_id' => null]);

        // O protocolo interrompido também segura, mesmo sem etapa fechada.
        DB::table('protocolos_reprodutivos')->where('id', $protocolo)->update(['interrompido_em' => '2026-12-05']);
        $this->recusaDescer('protocolo', '1 protocolo');
        $this->assertTrue(Schema::hasColumn('protocolos_reprodutivos', 'interrompido_em'));
        $this->assertSame('2026-12-05', DB::table('protocolos_reprodutivos')->where('id', $protocolo)->value('interrompido_em'));
        DB::table('protocolos_reprodutivos')->where('id', $protocolo)->update(['interrompido_em' => null]);

        // Controle negativo: sem venda anulada, etapa fechada nem protocolo interrompido, desce, sem apagar nada.
        $this->migracao('protocolo')->down();
        $this->assertFalse(Schema::hasColumn('vendas', 'anulacao'));
        $this->assertFalse(Schema::hasColumn('etapas_protocolo', 'saida_tipo'));
        $this->assertFalse(Schema::hasColumn('protocolos_reprodutivos', 'interrompido_em'));
        $this->assertNull($this->indice('etapas_protocolo', 'etapas_protocolo_saida_index'));
        $this->assertSame(1, DB::table('etapas_protocolo')->count());
        $this->assertSame(1, DB::table('protocolos_reprodutivos')->count());
        $this->assertSame(1, DB::table('vendas')->count());

        $this->migracao('protocolo')->up();
        $this->assertNull(DB::table('etapas_protocolo')->where('id', $etapa)->value('nao_feita_em'), 'volta vazia depois de descer');
        $this->assertSame(0, (int) DB::table('vendas')->where('id', $venda)->value('anulacao'));
    }

    public function test_down_dos_desfazeres_para_com_linha_registrada_ou_obrigacao_com_desfazer_e_nao_apaga_nada(): void
    {
        $fazenda = $this->fazenda();
        $obrigacao = $this->obrigacao($fazenda, $this->compra($fazenda, '2026-11-20', 'c-1'));
        $desfazer = DB::table('desfazeres')->insertGetId([
            'fazenda_id' => $fazenda->id, 'tipo' => 'compra', 'registro_id' => 1, 'usuario_id' => $this->usuario()->id,
            'chave_idempotencia' => 'd-1', 'created_at' => now(),
        ]);

        // LC30: descer apagaria o registro de um desfazer cujo efeito ficou.
        $this->recusaDescer('desfazeres', '1 desfazer');
        $this->assertTrue(Schema::hasTable('desfazeres'));
        $this->assertSame(1, DB::table('desfazeres')->count(), 'parar não apaga nada');

        // A obrigação que nasceu de um desfazer também segura, mesmo que a tabela esteja vazia.
        $recebimento = DB::table('obrigacoes_financeiras')->insertGetId([
            'fazenda_id' => $fazenda->id, 'desfazer_id' => $desfazer, 'direcao' => 'a_receber', 'valor' => 450,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        // Só para isolar a segunda parada: o SQLite deixa a conferência da chave para o fim da transação.
        DB::statement('PRAGMA defer_foreign_keys = ON');
        DB::table('desfazeres')->delete();
        $this->recusaDescer('desfazeres', '1 obrigação');
        $this->assertTrue(Schema::hasColumn('obrigacoes_financeiras', 'desfazer_id'));
        $this->assertSame($desfazer, (int) DB::table('obrigacoes_financeiras')->where('id', $recebimento)->value('desfazer_id'));

        // Controle negativo: sem desfazer nenhum, desce (a chave cai antes da tabela) e a obrigação fica.
        DB::table('obrigacoes_financeiras')->where('id', $recebimento)->delete();
        $this->migracao('desfazeres')->down();
        $this->assertFalse(Schema::hasTable('desfazeres'));
        $this->assertFalse(Schema::hasColumn('obrigacoes_financeiras', 'desfazer_id'));
        $this->assertSame(1, DB::table('obrigacoes_financeiras')->count(), 'descer não apaga a obrigação');

        $this->migracao('desfazeres')->up();
        $this->assertNull(DB::table('obrigacoes_financeiras')->where('id', $obrigacao)->value('desfazer_id'));
    }

    public function test_o_unique_da_diferenca_e_composto_com_o_numero_do_pagamento_e_a_migracao_poe_1_nas_que_existem(): void
    {
        $fazenda = $this->fazenda();
        $obrigacao = $this->obrigacao($fazenda, $this->compra($fazenda, '2026-11-20', 'c-1'), 1000);
        $this->migracao('pagamento')->down();
        $origem = $this->parcela($obrigacao, '2026-11-25', 400);
        $diferenca = $this->parcela($obrigacao, null, 120, ['diferenca_de_forma_pagamento_id' => $origem]);
        $this->migracao('pagamento')->up();

        $this->assertSame(1, (int) DB::table('formas_pagamento')->where('id', $diferenca)->value('diferenca_do_pagamento'));
        $this->assertNull(DB::table('formas_pagamento')->where('id', $origem)->value('diferenca_do_pagamento'));

        // O pagamento 2 da mesma parcela pode ter a sua diferença (o composto) ...
        $this->parcela($obrigacao, null, 75, ['diferenca_de_forma_pagamento_id' => $origem, 'diferenca_do_pagamento' => 2]);
        $this->assertSame(3, DB::table('formas_pagamento')->count());

        // ... mas o mesmo pagamento não tem duas.
        $this->expectException(QueryException::class);
        $this->parcela($obrigacao, null, 33, ['diferenca_de_forma_pagamento_id' => $origem, 'diferenca_do_pagamento' => 2]);
    }

    public function test_down_do_pagamento_para_com_diferenca_de_pagamento_depois_do_1o_e_devolve_o_unique_simples(): void
    {
        $fazenda = $this->fazenda();
        $obrigacao = $this->obrigacao($fazenda, $this->compra($fazenda, '2026-11-20', 'c-1'), 1000);
        $origem = $this->parcela($obrigacao, '2026-11-25', 400, ['numero_pagamento' => 1]);
        $segunda = $this->parcela($obrigacao, null, 75, ['diferenca_de_forma_pagamento_id' => $origem, 'diferenca_do_pagamento' => 2]);

        $this->recusaDescer('pagamento', 'diferença');
        $this->assertTrue(Schema::hasColumn('formas_pagamento', 'diferenca_do_pagamento'));
        $this->assertSame(2, DB::table('formas_pagamento')->count(), 'parar não apaga nada');

        // Controle negativo: só com a diferença do pagamento 1, desce e o UNIQUE simples volta.
        DB::table('formas_pagamento')->where('id', $segunda)->update(['diferenca_do_pagamento' => 1]);
        $this->migracao('pagamento')->down();
        $this->assertNotNull($this->indice('formas_pagamento', 'formas_pagamento_diferenca_de_forma_pagamento_id_unique'));
        $this->assertNull($this->indice('formas_pagamento', 'formas_pagamento_diferenca_pagamento_unique'));
        $this->assertSame(2, DB::table('formas_pagamento')->count());
        $this->assertSame($origem, (int) DB::table('formas_pagamento')->where('id', $segunda)->value('diferenca_de_forma_pagamento_id'));
    }
}
