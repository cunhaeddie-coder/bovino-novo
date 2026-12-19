<?php

namespace Tests\Feature\VerticalVenda;

use App\Models\Animal;
use App\Models\Compra;
use App\Models\Fazenda;
use App\Models\FormaPagamento;
use App\Models\Fornecedor;
use App\Models\Kyc;
use App\Models\ObrigacaoFinanceira;
use App\Models\Papel;
use App\Models\Titular;
use App\Services\AnuncioService;
use App\Services\AuthService;
use App\Services\FormaPagamentoService;
use App\Services\GtaService;
use App\Services\NegociacaoService;
use App\Services\SeparacaoVendaService;
use App\Services\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\PreparaRebanhoDoPacote2;
use Tests\TestCase;

/**
 * Etapa 4, pacote 5 (E4-A5.01, LSV6): a conferência dos animais reservados mora no núcleo da venda. A Nova venda, o pagamento com animal e
 * a confirmação do Marketplace recusam o animal separado e o da GTA emitida, com as frases do desenho 14 e da FGT1; a conclusão da própria
 * separação e a da própria GTA passam; a cancelada solta os animais.
 */
class ReservaNaVendaTest extends TestCase
{
    use PreparaRebanhoDoPacote2, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
    }

    private function novilha(float $custo = 2000): int
    {
        return $this->animal(['sexo' => 'femea', 'categoria' => 'jovem', 'custo_aquisicao' => $custo])->id;
    }

    private function boi(float $custo = 2600): int
    {
        return $this->animal(['sexo' => 'macho', 'categoria' => 'adulto', 'custo_aquisicao' => $custo])->id;
    }

    private function separar(array $ids, string $chave = 'sep-1', float $valor = 8200.00): int
    {
        return app(SeparacaoVendaService::class)->registrar($this->bruno, $this->fazenda, $ids, $valor, $this->dia(-6).' 00:00:00', $chave)['separacao']->id;
    }

    private function emitir(array $ids, string $chave = 'gta-1', float $valor = 9100.00): int
    {
        return app(GtaService::class)->registrar($this->bruno, $this->fazenda, $ids, 'Frigorífico Pantanal', count($ids), $valor, $this->dia(-4).' 00:00:00', $chave)['gta']->id;
    }

    private function vender(array $ids, string $chave = 'venda-x'): array
    {
        return app(VendaService::class)->registrar($this->bruno, $this->fazenda, $ids, 4400.00, $this->hoje().' 08:00:00', $chave);
    }

    public function test_a_nova_venda_recusa_o_animal_separado_e_o_da_gta_emitida_sem_efeito(): void
    {
        $nov = $this->novilha();
        $boi = $this->boi();
        $livre = $this->boi(2750);
        $this->separar([$nov]);
        $this->emitir([$boi]);
        $antes = $this->retrato();

        $this->recusado(fn () => $this->vender([$nov], 'v1'), "A novilha nº {$nov} está separada para venda desde ".$this->br($this->dia(-6)).'.');
        $this->recusado(fn () => $this->vender([$boi], 'v2'), "O boi nº {$boi} está na GTA de ".$this->br($this->dia(-4)).' para Frigorífico Pantanal.');
        $this->recusado(fn () => $this->vender([$livre, $boi, $nov], 'v3'), "A novilha nº {$nov} está separada para venda desde ".$this->br($this->dia(-6)).'.');
        $this->assertSame($antes, $this->retrato());

        // O controle: o animal livre vende.
        $this->vender([$livre], 'v4');
        $this->assertSame('vendido', Animal::findOrFail($livre)->status);
    }

    public function test_a_conclusao_da_propria_separacao_e_da_propria_gta_passam_pela_conferencia(): void
    {
        $nov = [$this->novilha(2000), $this->novilha(2150)];
        $bois = [$this->boi(2600), $this->boi(2725)];
        $sep = $this->separar($nov);
        $gta = $this->emitir($bois);

        app(SeparacaoVendaService::class)->concluir($this->bruno, $sep, $this->dia(-1), $nov, 8000.00, 'c-sep');
        app(GtaService::class)->concluir($this->bruno, $gta, $this->dia(-1), 'c-gta');

        $this->assertSame(4, Animal::whereIn('id', array_merge($nov, $bois))->where('status', 'vendido')->count());
    }

    public function test_a_separacao_cancelada_e_a_gta_cancelada_soltam_os_animais_para_a_venda(): void
    {
        $nov = $this->novilha();
        $boi = $this->boi();
        $sep = $this->separar([$nov]);
        $gta = $this->emitir([$boi]);
        $this->recusado(fn () => $this->vender([$nov], 'antes-1'));
        $this->recusado(fn () => $this->vender([$boi], 'antes-2'));

        app(SeparacaoVendaService::class)->cancelar($this->bruno, $sep, 'O comprador desistiu', 'canc-sep');
        app(GtaService::class)->cancelar($this->bruno, $gta, 'duplicada', 'canc-gta');

        $this->vender([$nov], 'depois-1');
        $this->vender([$boi], 'depois-2');
        $this->assertSame(2, Animal::whereIn('id', [$nov, $boi])->where('status', 'vendido')->count());
    }

    public function test_o_pagamento_com_animal_recusa_o_animal_separado(): void
    {
        $nov = $this->novilha(2300);
        $this->separar([$nov]);
        $compra = Compra::create([
            'fazenda_id' => $this->fazenda, 'fornecedor_id' => Fornecedor::create(['nome' => 'Marília '.uniqid()])->id,
            'chave_idempotencia' => 'compra-pag', 'data_compra' => $this->dia(-30), 'valor_total' => 5300.00,
        ]);
        $obrigacao = ObrigacaoFinanceira::create(['fazenda_id' => $this->fazenda, 'compra_id' => $compra->id, 'direcao' => 'a_pagar', 'valor' => 5300.00]);
        $forma = FormaPagamento::create([
            'obrigacao_financeira_id' => $obrigacao->id, 'nome' => '3ª parcela', 'unidade' => 'dinheiro', 'valor' => 5300.00,
            'data' => $this->dia(-30), 'vencimento' => $this->dia(2),
        ]);

        $this->recusado(
            fn () => app(FormaPagamentoService::class)->liquidar($this->bruno, $forma->id, $nov, null, 'especie', 4100.00, 'dinheiro', null, $this->hoje()),
            "A novilha nº {$nov} está separada para venda desde ".$this->br($this->dia(-6)).'.',
        );
        $this->assertNull($forma->fresh()->pago_em);
        $this->assertSame('ativo', Animal::findOrFail($nov)->status);
    }

    public function test_a_confirmacao_do_marketplace_recusa_o_animal_separado_depois_do_anuncio(): void
    {
        $outra = Fazenda::create(['nome' => 'Fazenda Compradora'])->id;
        $dono = app(AuthService::class)->registrar('Comprador', 'comprador@fazenda.com', null, 'senha123');
        Papel::create(['usuario_id' => $dono->id, 'fazenda_id' => $outra, 'papel' => 'dono']);
        foreach ([$this->fazenda, $outra] as $fazenda) {
            $titular = Titular::create(['documento' => '11144477735'.$fazenda, 'tipo_documento' => 'cpf'])->id;
            Fazenda::where('id', $fazenda)->update(['titular_id' => $titular]);
            Kyc::updateOrCreate(['titular_id' => $titular], ['status' => 'aprovado', 'verificado_em' => now()]);
        }
        $boi = $this->boi(2400);
        $anuncio = app(AnuncioService::class)->publicar($this->bruno, $this->fazenda, 7300.00, [$boi], 'anuncio-1')['anuncio']->id;
        $negociacao = app(NegociacaoService::class)->propor($dono->id, $anuncio, $outra, 7100.00, 'neg-1')['negociacao']->id;
        app(NegociacaoService::class)->aceitar($this->bruno, $negociacao);

        // Depois do anúncio, o animal entra na GTA: a 2ª confirmação, que fecha a venda, recusa.
        $this->emitir([$boi]);
        app(NegociacaoService::class)->confirmarVendedor($this->bruno, $negociacao);
        $this->recusado(
            fn () => app(NegociacaoService::class)->confirmarComprador($dono->id, $negociacao),
            "O boi nº {$boi} está na GTA de ".$this->br($this->dia(-4)).' para Frigorífico Pantanal.',
        );
        $this->assertSame('ativo', Animal::findOrFail($boi)->status);
    }
}
