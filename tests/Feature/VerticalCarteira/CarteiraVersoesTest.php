<?php

namespace Tests\Feature\VerticalCarteira;

use App\Models\Animal;
use App\Models\Conta;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Lancamento;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Services\OutboxService;
use App\Services\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Achado A7 (conferência de 30/11/2026), sondas S4/S4c: venda corrigida duas
 * vezes (R$ 137,40 → R$ 98,15 → R$ 152,90). Os eventos de pagamento das três
 * versões, processados em qualquer ordem, deixam a Carteira no valor da
 * versão atual; reprocessar não duplica. Em SQLite a trava não existe: aqui
 * se prova a regra em sequência; a corrida real é a prova da T28 (MySQL).
 */
class CarteiraVersoesTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{0: int[]}> posições dos eventos (0 = venda, 1 = 1ª correção, 2 = 2ª) */
    public static function ordens(): array
    {
        return [
            '0-1-2' => [[0, 1, 2]],
            '0-2-1' => [[0, 2, 1]],
            '1-0-2' => [[1, 0, 2]],
            '1-2-0' => [[1, 2, 0]],
            '2-0-1' => [[2, 0, 1]],
            '2-1-0' => [[2, 1, 0]],
        ];
    }

    /** @param int[] $ordem */
    #[DataProvider('ordens')]
    public function test_tres_versoes_em_qualquer_ordem_fecham_no_valor_atual_e_reprocessar_nao_duplica(array $ordem): void
    {
        $eventos = $this->venderECorrigirDuasVezes();
        $outbox = app(OutboxService::class);

        foreach ($ordem as $posicao) {
            $outbox->processar($eventos[$posicao]->fresh());
        }
        $this->assertEqualsWithDelta(152.90, $this->saldoDaCarteira(), 0.001);

        foreach ($ordem as $posicao) {
            $outbox->processar($eventos[$posicao]->fresh());
        }
        $this->assertEqualsWithDelta(152.90, $this->saldoDaCarteira(), 0.001, 'reprocessar_nao_duplica');
    }

    public function test_varredura_unica_fecha_no_valor_atual(): void
    {
        $this->venderECorrigirDuasVezes();

        app(OutboxService::class)->processarPendentes();
        app(OutboxService::class)->processarPendentes();

        $this->assertEqualsWithDelta(152.90, $this->saldoDaCarteira(), 0.001);
    }

    public function test_primeira_venda_de_um_titular_cria_uma_so_conta_bovino_mesmo_reprocessando(): void
    {
        $eventos = $this->venderECorrigirDuasVezes();
        $outbox = app(OutboxService::class);

        // Regressão do ataque CC: a Conta Bovino nasce uma vez só, antes da
        // transação da diferença (em MySQL a corrida é a prova da T28).
        foreach (array_merge($eventos, $eventos) as $evento) {
            $outbox->processar($evento->fresh());
        }

        $this->assertSame(1, Conta::where('tipo', 'bovino')->count());
        $this->assertSame(1, Lancamento::distinct('conta_id')->count('conta_id'));
    }

    /** @return EventoDominio[] os eventos de pagamento das três versões, na ordem das versões */
    private function venderECorrigirDuasVezes(): array
    {
        $titular = Titular::create(['documento' => '11222333000181', 'tipo_documento' => 'cnpj']);
        $fazenda = Fazenda::create(['nome' => 'Fazenda Alegria', 'titular_id' => $titular->id])->id;
        $usuario = Usuario::create(['nome' => 'José'])->id;
        Papel::create(['usuario_id' => $usuario, 'fazenda_id' => $fazenda, 'papel' => 'dono']);
        $animal = Animal::create(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => 50, 'status' => 'ativo'])->id;

        $vendas = app(VendaService::class);
        $original = $vendas->registrar($usuario, $fazenda, [$animal], 137.40, '2026-11-01 00:00:00', 'versoes-venda')['venda'];
        $primeira = $vendas->corrigir($usuario, $original->id, [$animal], 98.15, 'versoes-c1')['correcao'];
        $vendas->corrigir($usuario, $primeira->id, [$animal], 152.90, 'versoes-c2');

        $eventos = EventoDominio::where('tipo', 'forma_pagamento_liquidada')->orderBy('id')->get()->all();
        $this->assertCount(3, $eventos);

        return $eventos;
    }

    private function saldoDaCarteira(): float
    {
        return (float) Lancamento::get()->sum(fn (Lancamento $l) => $l->tipo === 'entrada' ? (float) $l->valor : -(float) $l->valor);
    }
}
