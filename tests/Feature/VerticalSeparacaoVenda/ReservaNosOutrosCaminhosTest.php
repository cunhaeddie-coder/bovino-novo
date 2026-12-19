<?php

namespace Tests\Feature\VerticalSeparacaoVenda;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\Kyc;
use App\Models\Papel;
use App\Models\SeparacaoVenda;
use App\Models\Titular;
use App\Services\AnuncioService;
use App\Services\GtaService;
use App\Services\MorteService;
use App\Services\SeparacaoVendaService;
use App\Services\TransferenciaFazendaService;
use App\Services\TrocaAnimaisService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\PreparaRebanhoDoPacote2;
use Tests\TestCase;

/**
 * Etapa 4, pacote 5 (E4-A5.08, SV2 = A): a troca, a transferência e o anúncio do Marketplace recusam o animal separado para venda ou
 * na GTA emitida, com a frase de sempre; a morte e o sumiço entram sempre. O pagamento com animal e a confirmação do Marketplace estão
 * em `VerticalVenda/ReservaNaVendaTest` (passam pelo núcleo da venda).
 */
class ReservaNosOutrosCaminhosTest extends TestCase
{
    use PreparaRebanhoDoPacote2, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
    }

    private function novilha(float $custo = 2100): int
    {
        return $this->animal(['sexo' => 'femea', 'categoria' => 'jovem', 'custo_aquisicao' => $custo])->id;
    }

    private function separar(array $ids): void
    {
        app(SeparacaoVendaService::class)->registrar($this->bruno, $this->fazenda, $ids, 6300.00, $this->dia(-6).' 00:00:00', 'sep-1');
    }

    private function emitir(array $ids): void
    {
        app(GtaService::class)->registrar($this->bruno, $this->fazenda, $ids, 'Frigorífico Pantanal', count($ids), 7700.00, $this->dia(-4).' 00:00:00', 'gta-1');
    }

    private function trocar(int $id, string $chave): array
    {
        return app(TrocaAnimaisService::class)->trocar($this->bruno, $this->fazenda, 'João Batista', null, [$id],
            [['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'adulto', 'raca' => 'Nelore']], 3875.50, $this->dia(-1), $chave);
    }

    private function transferir(int $id, string $chave): array
    {
        $titular = Titular::firstOrCreate(['documento' => '55666777000188'], ['tipo_documento' => 'cnpj']);
        Fazenda::where('id', $this->fazenda)->update(['titular_id' => $titular->id]);
        $destino = Fazenda::firstWhere('nome', 'Fazenda Santa Luzia') ?? Fazenda::create(['nome' => 'Fazenda Santa Luzia', 'titular_id' => $titular->id]);
        Papel::firstOrCreate(['usuario_id' => $this->bruno, 'fazenda_id' => $destino->id], ['papel' => 'dono']);

        return app(TransferenciaFazendaService::class)->transferir($this->bruno, $this->fazenda, $destino->id, [$id], $chave, $this->dia(-1));
    }

    private function anunciar(int $id, string $chave): array
    {
        $titular = Titular::firstOrCreate(['documento' => '55666777000188'], ['tipo_documento' => 'cnpj']);
        Fazenda::where('id', $this->fazenda)->update(['titular_id' => $titular->id]);
        Kyc::updateOrCreate(['titular_id' => $titular->id], ['status' => 'aprovado', 'verificado_em' => now()]);

        return app(AnuncioService::class)->publicar($this->bruno, $this->fazenda, 3900.00, [$id], $chave);
    }

    public function test_a_troca_a_transferencia_e_o_anuncio_recusam_o_animal_separado(): void
    {
        $sep = $this->novilha();
        $this->separar([$sep]);
        $frase = "A novilha nº {$sep} está separada para venda desde ".$this->br($this->dia(-6)).'.';
        $antes = $this->retrato();

        $this->recusado(fn () => $this->trocar($sep, 't-1'), $frase);
        $this->recusado(fn () => $this->transferir($sep, 'tr-1'), $frase);
        $this->recusado(fn () => $this->anunciar($sep, 'a-1'), $frase);
        $this->assertSame($antes, $this->retrato());
        $this->assertSame('ativo', Animal::findOrFail($sep)->status);
    }

    public function test_a_troca_a_transferencia_e_o_anuncio_recusam_o_animal_da_gta_emitida(): void
    {
        $boi = $this->animal(['sexo' => 'macho', 'categoria' => 'adulto', 'custo_aquisicao' => 2800])->id;
        $this->emitir([$boi]);
        $frase = "O boi nº {$boi} está na GTA de ".$this->br($this->dia(-4)).' para Frigorífico Pantanal.';

        $this->recusado(fn () => $this->trocar($boi, 't-2'), $frase);
        $this->recusado(fn () => $this->transferir($boi, 'tr-2'), $frase);
        $this->recusado(fn () => $this->anunciar($boi, 'a-2'), $frase);
    }

    public function test_o_animal_livre_e_o_de_separacao_cancelada_seguem_pelos_tres_caminhos(): void
    {
        $livre = $this->novilha(2200);
        $cancelada = $this->novilha(2300);
        $outro = $this->novilha(2400);
        $this->separar([$cancelada]);
        $sep = SeparacaoVenda::firstOrFail();
        app(SeparacaoVendaService::class)->cancelar($this->bruno, $sep->id, 'desistiu', 'canc-1');

        $this->anunciar($livre, 'a-3');
        $this->transferir($cancelada, 'tr-3');
        $this->trocar($outro, 't-3');

        $this->assertSame('transferido', Animal::findOrFail($cancelada)->status);
        $this->assertSame('trocado', Animal::findOrFail($outro)->status);
    }

    public function test_a_morte_e_o_sumico_entram_sempre_mesmo_com_o_animal_separado_ou_na_gta(): void
    {
        $sep = $this->novilha(2100);
        $boi = $this->animal(['sexo' => 'macho', 'categoria' => 'adulto', 'custo_aquisicao' => 2800])->id;
        $this->separar([$sep]);
        $this->emitir([$boi]);

        app(MorteService::class)->registrar($this->bruno, $this->fazenda, [$sep], 'raio', $this->dia(-2).' 09:00:00', 'morte-sep');
        app(MorteService::class)->registrar($this->bruno, $this->fazenda, [$boi], 'desaparecido', $this->dia(-2).' 09:00:00', 'sumico-gta', 'sumico');

        $this->assertSame('morto', Animal::findOrFail($sep)->status);
        $this->assertSame('sumido', Animal::findOrFail($boi)->status);
    }
}
