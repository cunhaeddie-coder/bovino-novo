<?php

namespace Tests\Feature\VerticalArrendamento;

use App\Models\Arrendamento;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\FormaPagamento;
use App\Models\Fornecedor;
use App\Models\ObrigacaoFinanceira;
use App\Models\Papel;
use App\Models\ParcelaArrendamento;
use App\Models\Usuario;
use App\Services\Arrendamento\EncerramentoArrendamentoService;
use App\Services\Desfazer\DesfazerEncerramentoArrendamentoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** E4-A3.08 (PA13, PAc10): o comando que completa o contrato antigo da homologação. */
class CompletarParcelasTest extends TestCase
{
    use RefreshDatabase;

    private int $fazenda;

    private int $registrador;

    private int $fornecedor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Alegria'])->id;
        $this->registrador = Usuario::create(['nome' => 'José'])->id;
        Papel::create(['usuario_id' => $this->registrador, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->fornecedor = Fornecedor::create(['nome' => 'Zé da Terra'])->id;
    }

    /** Um contrato do jeito antigo: valor_parcela nulo, só a parcela 1 gravada (com o vencimento estourado de então). */
    private function contratoAntigo(string $chave, string $total, int $numero, string $inicio = '2026-01-31'): Arrendamento
    {
        $arr = Arrendamento::create([
            'fazenda_id' => $this->fazenda, 'fornecedor_id' => $this->fornecedor, 'valor_total' => $total,
            'periodicidade' => 'mensal', 'data_inicio' => $inicio, 'data_fim' => '2030-01-01',
            'chave_idempotencia' => $chave, 'numero_parcelas' => $numero,
        ]);
        $parcela = ParcelaArrendamento::create(['fazenda_id' => $this->fazenda, 'arrendamento_id' => $arr->id, 'numero_parcela' => 1, 'valor' => '33.34', 'data_geracao' => now()]);
        $obrigacao = ObrigacaoFinanceira::create(['fazenda_id' => $this->fazenda, 'parcela_arrendamento_id' => $parcela->id, 'direcao' => 'a_pagar', 'valor' => '33.34']);
        FormaPagamento::create(['obrigacao_financeira_id' => $obrigacao->id, 'nome' => 'Parcela 1', 'unidade' => 'dinheiro', 'valor' => '33.34', 'data' => '2026-01-31', 'vencimento' => '2026-03-03', 'pago_em' => null]);
        EventoDominio::create([
            'tipo' => 'arrendamento_registrado', 'fazenda_id' => $this->fazenda, 'chave_idempotencia' => $chave.':evento',
            'payload' => ['tipo' => 'arrendamento_registrado', 'arrendamento_id' => $arr->id], 'status_consequencia' => 'pendente', 'usuario_id' => $this->registrador,
        ]);

        return $arr;
    }

    private function formas(Arrendamento $arr)
    {
        return FormaPagamento::query()
            ->join('obrigacoes_financeiras', 'obrigacoes_financeiras.id', '=', 'formas_pagamento.obrigacao_financeira_id')
            ->join('parcelas_arrendamento', 'parcelas_arrendamento.id', '=', 'obrigacoes_financeiras.parcela_arrendamento_id')
            ->where('parcelas_arrendamento.arrendamento_id', $arr->id)
            ->orderBy('parcelas_arrendamento.numero_parcela')
            ->select('formas_pagamento.*')->get();
    }

    public function test_sem_aplicar_so_lista_e_nao_grava(): void
    {
        $arr = $this->contratoAntigo('antigo-1', '100.01', 4);

        $this->artisan('arrendamentos:completar-parcelas')
            ->expectsOutputToContain('Contrato '.$arr->id)
            ->expectsOutputToContain('Nada foi gravado')
            ->assertExitCode(0);

        $this->assertSame(1, ParcelaArrendamento::where('arrendamento_id', $arr->id)->count());
        $this->assertSame(0, EventoDominio::where('tipo', 'parcela_arrendamento_gerada')->count());
    }

    public function test_aplicar_completa_com_a_divisao_antiga_ao_centavo_e_o_vencimento_sem_estouro(): void
    {
        // 100,01 em 3 parcelas: 33,34 + 33,34 + 33,33 (a última fica com o resto).
        $arr = $this->contratoAntigo('antigo-2', '100.01', 3);
        $outro = $this->contratoAntigo('antigo-3', '250.00', 4, '2026-01-31');

        $this->artisan('arrendamentos:completar-parcelas', ['--aplicar' => true])
            ->expectsOutputToContain('5 parcela(s) criada(s) em 2 contrato(s)')
            ->assertExitCode(0);

        $formas = $this->formas($arr);
        $this->assertSame(['Parcela 1', 'Parcela 2 de 3', 'Parcela 3 de 3'], $formas->pluck('nome')->all());
        $this->assertSame(['33.34', '33.34', '33.33'], $formas->pluck('valor')->all());
        // A parcela já gravada não muda (o vencimento estourado fica); as novas saem sem estouro.
        $this->assertSame(['2026-03-03', '2026-03-31', '2026-04-30'], $formas->map(fn ($f) => $f->vencimento->toDateString())->all());

        // Outro contrato, de valor diferente: 250,00 / 4 = 62,50 cada, sem se misturar com o primeiro.
        $this->assertSame(['33.34', '62.50', '62.50', '62.50'], $this->formas($outro)->pluck('valor')->all());

        $eventos = EventoDominio::where('tipo', 'parcela_arrendamento_gerada')->where('payload->arrendamento_id', $arr->id)->orderBy('id')->get();
        $this->assertSame([2, 3], $eventos->map(fn ($e) => $e->payload['numero_parcela'])->all());
        $this->assertSame([$this->registrador, $this->registrador], $eventos->pluck('usuario_id')->all());
    }

    public function test_rodar_duas_vezes_nao_muda_nada(): void
    {
        $arr = $this->contratoAntigo('antigo-4', '100.01', 3);
        $this->artisan('arrendamentos:completar-parcelas', ['--aplicar' => true])->assertExitCode(0);
        $antes = [ParcelaArrendamento::count(), FormaPagamento::count(), ObrigacaoFinanceira::count(), EventoDominio::count()];

        $this->artisan('arrendamentos:completar-parcelas', ['--aplicar' => true])
            ->expectsOutputToContain('Nenhum contrato')
            ->assertExitCode(0);

        $this->assertSame($antes, [ParcelaArrendamento::count(), FormaPagamento::count(), ObrigacaoFinanceira::count(), EventoDominio::count()]);
        $this->assertSame(3, ParcelaArrendamento::where('arrendamento_id', $arr->id)->count());
    }

    public function test_contrato_desfeito_e_contrato_novo_ficam_de_fora(): void
    {
        $desfeito = $this->contratoAntigo('antigo-5', '100.01', 3);
        // Direto na tabela: o tipo `arrendamento` entra na lista do `Desfazer` na tarefa do desfazer do contrato (E4-A3.06).
        DB::table('desfazeres')->insert(['fazenda_id' => $this->fazenda, 'tipo' => 'arrendamento', 'registro_id' => $desfeito->id, 'usuario_id' => $this->registrador, 'chave_idempotencia' => 'desfeito-1', 'created_at' => now()]);
        $novo = $this->contratoAntigo('novo-1', '100.01', 3);
        Arrendamento::whereKey($novo->id)->toBase()->update(['valor_parcela' => '33.34']);

        $this->artisan('arrendamentos:completar-parcelas', ['--aplicar' => true])
            ->expectsOutputToContain('Nenhum contrato')
            ->assertExitCode(0);

        $this->assertSame(1, ParcelaArrendamento::where('arrendamento_id', $desfeito->id)->count());
        $this->assertSame(1, ParcelaArrendamento::where('arrendamento_id', $novo->id)->count());
    }

    private function encerrar(Arrendamento $arr, string $data, string $chave): int
    {
        return app(EncerramentoArrendamentoService::class)
            ->encerrar($this->registrador, $this->fazenda, $arr->id, $data, 'acordo', null, $chave)['encerramento']->id;
    }

    public function test_contrato_encerrado_so_ganha_as_parcelas_que_vencem_ate_o_dia_do_encerramento(): void
    {
        // 210,07 em 6: 35,01 cada, a última 35,02. Vencimentos: 2 em 31/03, 3 em 30/04, 4 em 31/05...
        $arr = $this->contratoAntigo('antigo-enc-1', '210.07', 6);
        $this->encerrar($arr, '2026-04-10', 'enc-completar-1');

        $this->artisan('arrendamentos:completar-parcelas')
            ->expectsOutputToContain('encerrado em 2026-04-10: só as que vencem até esse dia')
            ->assertExitCode(0);
        $this->artisan('arrendamentos:completar-parcelas', ['--aplicar' => true])
            ->expectsOutputToContain('1 parcela(s) criada(s) em 1 contrato(s)')
            ->assertExitCode(0);

        $formas = $this->formas($arr);
        $this->assertSame(['Parcela 1', 'Parcela 2 de 6'], $formas->pluck('nome')->all());
        $this->assertSame(['2026-03-03', '2026-03-31'], $formas->map(fn ($f) => $f->vencimento->toDateString())->all());
        $this->assertSame('35.01', $formas[1]->valor);
        $this->assertNull($formas[1]->cancelada_em);
        $this->assertSame(2, ParcelaArrendamento::where('arrendamento_id', $arr->id)->count());

        // Rodar de novo: nada a fazer, nenhuma parcela depois do dia.
        $this->artisan('arrendamentos:completar-parcelas', ['--aplicar' => true])->expectsOutputToContain('Nenhum contrato')->assertExitCode(0);
    }

    public function test_encerramento_desfeito_volta_a_completar_tudo(): void
    {
        $arr = $this->contratoAntigo('antigo-enc-2', '210.07', 6);
        $encerramento = $this->encerrar($arr, '2026-04-10', 'enc-completar-2');
        app(DesfazerEncerramentoArrendamentoService::class)->desfazer($this->registrador, $this->fazenda, $encerramento, 'desf-completar-2');

        $this->artisan('arrendamentos:completar-parcelas', ['--aplicar' => true])
            ->expectsOutputToContain('5 parcela(s) criada(s) em 1 contrato(s)')
            ->assertExitCode(0);

        $formas = $this->formas($arr);
        $this->assertCount(6, $formas);
        $this->assertSame('35.02', $formas[5]->valor);
        $this->assertSame('2026-07-31', $formas[5]->vencimento->toDateString());
        $this->assertNull($formas[5]->cancelada_em);
    }
}
