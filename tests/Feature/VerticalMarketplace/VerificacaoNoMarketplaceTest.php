<?php

namespace Tests\Feature\VerticalMarketplace;

use App\Models\Animal;
use App\Models\Anuncio;
use App\Models\Fazenda;
use App\Models\Kyc;
use App\Models\Negociacao;
use App\Models\Papel;
use App\Models\Titular;
use App\Services\AnuncioService;
use App\Services\NegociacaoService;
use App\Services\Travas;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalConfiguracoes\Concerns\PreparaConfiguracoes;
use Tests\Feature\VerticalMovimentoPastagem\Concerns\TravasQueAnotam;
use Tests\TestCase;

/** E5-A3.12 (DQ13-R, ponto 1): a verificação se confere dentro da transação do publicar e do propor, sob a trava do titular. */
class VerificacaoNoMarketplaceTest extends TestCase
{
    use PreparaConfiguracoes {
        setUp as prepararFazendas;
    }
    use RefreshDatabase;

    private const SUSPENSA = 'A verificação deste titular está suspensa. Fale com o suporte.';

    private Titular $titularVendedor;

    private Titular $titularComprador;

    private Anuncio $anuncio;

    protected function setUp(): void
    {
        $this->prepararFazendas();
        $this->titularVendedor = $this->titular('12345678909', $this->fazenda);
        $this->titularComprador = $this->titular('11144477735', $this->outraFazenda);
        $this->anuncio = $this->publicar(62500, 'anuncio-1')['anuncio'];
    }

    private function titular(string $documento, int $fazenda): Titular
    {
        $titular = Titular::create(['documento' => $documento, 'tipo_documento' => 'cpf']);
        Fazenda::whereKey($fazenda)->update(['titular_id' => $titular->id]);
        Kyc::create(['titular_id' => $titular->id, 'status' => 'aprovado', 'verificado_em' => now()]);

        return $titular;
    }

    private function publicar(float $preco, string $chave): array
    {
        $animal = Animal::create(['fazenda_id' => $this->fazenda, 'custo_aquisicao' => 1234.56, 'status' => 'ativo', 'sexo' => 'macho']);

        return app(AnuncioService::class)->publicar($this->usuario, $this->fazenda, $preco, [$animal->id], $chave);
    }

    private function propor(float $preco, string $chave): array
    {
        return app(NegociacaoService::class)->propor($this->outroUsuario, $this->anuncio->id, $this->outraFazenda, $preco, $chave);
    }

    private function recusa(callable $acao): string
    {
        try {
            $acao();
        } catch (DomainException $e) {
            return $e->getMessage();
        }
        $this->fail('a ação devia ser recusada');
    }

    private function deixar(Titular $titular, string $status): void
    {
        Kyc::where('titular_id', $titular->id)->update(['status' => $status]);
    }

    public function test_a_fazenda_suspensa_nao_publica_nem_propoe(): void
    {
        $this->deixar($this->titularVendedor, 'suspenso');
        $this->deixar($this->titularComprador, 'suspenso');

        $this->assertSame(self::SUSPENSA, $this->recusa(fn () => $this->publicar(45000, 'anuncio-2')));
        $this->assertSame(self::SUSPENSA, $this->recusa(fn () => $this->propor(58000, 'proposta-1')));
        $this->assertSame([1, 0], [Anuncio::count(), Negociacao::count()]);
    }

    public function test_a_nao_enviada_e_a_sem_titular_recebem_as_recusas_de_hoje(): void
    {
        $this->deixar($this->titularVendedor, 'nao_enviada');
        $this->deixar($this->titularComprador, 'nao_enviada');

        $this->assertSame('Operação recusada: Fazenda Boa Esperança não tem KYC aprovado — não pode publicar Anúncio.', $this->recusa(fn () => $this->publicar(45000, 'anuncio-2')));
        $this->assertSame('Operação recusada: Fazenda Sítio Rio Claro não tem KYC aprovado — não pode propor Negociação.', $this->recusa(fn () => $this->propor(58000, 'proposta-1')));

        Fazenda::whereKey([$this->fazenda, $this->outraFazenda])->update(['titular_id' => null]);

        $this->assertSame('Operação recusada: Fazenda Boa Esperança sem Titular vinculado — não pode publicar Anúncio.', $this->recusa(fn () => $this->publicar(45000, 'anuncio-3')));
        $this->assertSame('Operação recusada: Fazenda Sítio Rio Claro sem Titular vinculado — não pode propor Negociação.', $this->recusa(fn () => $this->propor(58000, 'proposta-2')));
        $this->assertSame([1, 0], [Anuncio::count(), Negociacao::count()]);
    }

    public function test_no_publicar_a_trava_do_titular_vem_antes_da_leitura_da_verificacao_e_da_gravacao(): void
    {
        $espia = new TravasQueAnotam;
        $this->app->instance(Travas::class, $espia);
        DB::listen(function ($consulta) use ($espia) {
            if (! $espia->dentro) {
                $espia->lista[] = strtolower($consulta->sql);
            }
        });

        $this->publicar(45000, 'anuncio-2');

        $this->assertSame([['titular', [$this->titularVendedor->id, true]]], $espia->chamadas);
        $trava = array_search('trava:titular', $espia->lista, true);
        $antes = array_slice($espia->lista, 0, $trava);
        $depois = array_slice($espia->lista, $trava);
        $this->assertSame([], array_values(array_filter($antes, fn ($sql) => str_contains($sql, '"kycs"') || str_starts_with($sql, 'insert into "anuncios"'))));
        $leitura = array_key_first(array_filter($depois, fn ($sql) => str_contains($sql, '"kycs"')));
        $gravacao = array_key_first(array_filter($depois, fn ($sql) => str_starts_with($sql, 'insert into "anuncios"')));
        $this->assertNotNull($leitura);
        $this->assertNotNull($gravacao);
        $this->assertLessThan($gravacao, $leitura);
    }

    public function test_no_propor_vem_o_titular_de_quem_compra_e_o_anuncio_antes_da_verificacao(): void
    {
        $espia = new TravasQueAnotam;
        $this->app->instance(Travas::class, $espia);
        DB::listen(function ($consulta) use ($espia) {
            if (! $espia->dentro) {
                $espia->lista[] = strtolower($consulta->sql);
            }
        });

        $this->propor(58000, 'proposta-1');

        $this->assertSame([['titular', [$this->titularComprador->id, true]], ['anuncio', [$this->anuncio->id, true]]], $espia->chamadas);
        $trava = array_search('trava:titular', $espia->lista, true);
        $this->assertSame(['trava:titular', 'fim', 'trava:anuncio', 'fim'], array_slice($espia->lista, $trava, 4));
        $this->assertSame([], array_values(array_filter(array_slice($espia->lista, 0, $trava), fn ($sql) => str_contains($sql, '"kycs"'))));
    }

    public function test_aceitar_confirmar_recusar_e_cancelar_nao_travam_o_titular(): void
    {
        $um = $this->propor(58000, 'proposta-1')['negociacao'];
        $dois = $this->propor(55300, 'proposta-2')['negociacao'];
        $tres = $this->propor(51200, 'proposta-3')['negociacao'];
        $espia = new TravasQueAnotam;
        $this->app->instance(Travas::class, $espia);
        $servico = app(NegociacaoService::class);

        $servico->aceitar($this->usuario, $um->id);
        $servico->confirmarVendedor($this->usuario, $um->id);
        $servico->recusar($this->usuario, $dois->id);
        $servico->cancelar($this->outroUsuario, $tres->id, 'desisti');

        $this->assertSame(array_merge(...array_fill(0, 4, ['anuncio', 'negociacao'])), array_column($espia->chamadas, 0));
    }

    public function test_a_lista_da_propria_fazenda_traz_a_situacao_para_o_dono_e_o_gerente(): void
    {
        Papel::create(['usuario_id' => $this->outroUsuario, 'fazenda_id' => $this->fazenda, 'papel' => 'gerente']);

        foreach (['aprovado' => 'aprovada', 'suspenso' => 'suspensa', 'nao_enviada' => 'nao_enviada'] as $status => $situacao) {
            $this->deixar($this->titularVendedor, $status);
            foreach ([$this->token, $this->outroToken] as $token) {
                $resposta = $this->como($token)->getJson('/api/anuncios?fazenda_id='.$this->fazenda)->assertOk();
                $this->assertSame($situacao, $resposta->json('verificacao'));
                $this->assertSame(['anuncios', 'verificacao'], array_keys($resposta->json()));
                $this->assertStringNotContainsString('12345678909', $resposta->getContent());
                $this->assertStringNotContainsString('motivo', $resposta->getContent());
            }
        }

        $vitrine = $this->como($this->token)->getJson('/api/anuncios')->assertOk();
        $this->assertSame(['anuncios'], array_keys($vitrine->json()));
        $this->assertStringNotContainsString('verificacao', $vitrine->getContent());
    }
}
