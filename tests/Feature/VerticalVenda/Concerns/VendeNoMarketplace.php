<?php

namespace Tests\Feature\VerticalVenda\Concerns;

use App\Models\Anuncio;
use App\Models\Fazenda;
use App\Models\Kyc;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Models\Venda;
use App\Services\NegociacaoService;

/**
 * Apoio dos testes da E4-A1.03 (anular e corrigir): leva uma venda de uma fazenda até a venda que nasce no
 * Marketplace (proposta, aceite e as duas confirmações), para provar que ela não se corrige nem se anula por aqui (CV1).
 */
trait VendeNoMarketplace
{
    /** @param  array<int, int>  $animalIds */
    private function vendaDoMarketplace(int $fazendaVendedora, int $vendedor, array $animalIds, float $preco, string $chave): Venda
    {
        $titularId = Fazenda::findOrFail($fazendaVendedora)->titular_id;
        if (! Kyc::where('titular_id', $titularId)->exists()) {
            Kyc::create(['titular_id' => $titularId, 'status' => 'aprovado', 'verificado_em' => now()]);
        }

        $titularComprador = Titular::create(['documento' => uniqid('mkt'), 'tipo_documento' => 'cpf']);
        $compradora = Fazenda::create(['nome' => 'Sítio Comprador '.$chave, 'estado' => 'GO', 'titular_id' => $titularComprador->id])->id;
        Kyc::create(['titular_id' => $titularComprador->id, 'status' => 'aprovado', 'verificado_em' => now()]);
        $comprador = Usuario::create(['nome' => 'Comprador '.$chave])->id;
        Papel::create(['usuario_id' => $comprador, 'fazenda_id' => $compradora, 'papel' => 'dono']);

        $anuncio = Anuncio::create(['fazenda_id' => $fazendaVendedora, 'preco_total' => $preco + 150.00, 'status' => 'ativo', 'publicado_em' => '2026-11-01']);
        $anuncio->animais()->attach($animalIds);

        $servico = app(NegociacaoService::class);
        $negociacao = $servico->propor($comprador, $anuncio->id, $compradora, $preco, $chave)['negociacao'];
        $servico->aceitar($vendedor, $negociacao->id);
        $servico->confirmarVendedor($vendedor, $negociacao->id);
        $servico->confirmarComprador($comprador, $negociacao->id);

        return Venda::findOrFail($negociacao->fresh()->venda_id);
    }
}
