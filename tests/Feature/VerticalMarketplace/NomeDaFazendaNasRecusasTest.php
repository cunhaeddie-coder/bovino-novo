<?php

namespace Tests\Feature\VerticalMarketplace;

use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Services\AnuncioService;
use App\Services\KycService;
use App\Services\NegociacaoService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** T55b: as recusas do Marketplace e do KYC dizem o nome da fazenda, não o número. */
class NomeDaFazendaNasRecusasTest extends TestCase
{
    use RefreshDatabase;

    private function fazenda(string $nome, bool $comTitular, Usuario $usuario): Fazenda
    {
        $fazenda = Fazenda::create(['nome' => $nome, 'estado' => 'GO']);
        if ($comTitular) {
            $titular = Titular::create(['documento' => uniqid('doc'), 'tipo_documento' => 'cpf']);
            $fazenda->titular_id = $titular->id;
            $fazenda->save();
        }
        Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $fazenda->id, 'papel' => 'dono']);

        return $fazenda;
    }

    private function mensagem(callable $acao): string
    {
        try {
            $acao();
        } catch (DomainException $e) {
            return $e->getMessage();
        }
        $this->fail('a ação devia ser recusada');
    }

    public function test_recusas_trazem_o_nome_da_fazenda_certa(): void
    {
        $usuario = Usuario::create(['nome' => 'José']);
        $semTitular = $this->fazenda('Boa Esperança', false, $usuario);
        $semKyc = $this->fazenda('Fazenda Alegria', true, $usuario);

        $anuncio = app(AnuncioService::class);
        $negociacao = app(NegociacaoService::class);
        $kyc = app(KycService::class);

        $this->assertSame(
            'Operação recusada: Fazenda Boa Esperança sem Titular vinculado — não pode publicar Anúncio.',
            $this->mensagem(fn () => $anuncio->publicar($usuario->id, $semTitular->id, 10, [], 'c1'))
        );
        $this->assertSame(
            'Operação recusada: Fazenda Alegria não tem KYC aprovado — não pode publicar Anúncio.',
            $this->mensagem(fn () => $anuncio->publicar($usuario->id, $semKyc->id, 10, [], 'c2'))
        );
        $this->assertSame(
            'Operação recusada: Fazenda Boa Esperança sem Titular vinculado — não pode propor Negociação.',
            $this->mensagem(fn () => $negociacao->propor($usuario->id, 0, $semTitular->id, 10, 'c3'))
        );
        $this->assertSame(
            'Operação recusada: Fazenda Alegria não tem KYC aprovado — não pode propor Negociação.',
            $this->mensagem(fn () => $negociacao->propor($usuario->id, 0, $semKyc->id, 10, 'c4'))
        );
        $this->assertSame(
            'Fazenda Boa Esperança sem Titular vinculado — vincule antes de submeter KYC.',
            $this->mensagem(fn () => $kyc->submeter($usuario->id, $semTitular->id))
        );
    }
}
