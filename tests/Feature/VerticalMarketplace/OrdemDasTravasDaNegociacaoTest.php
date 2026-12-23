<?php

namespace Tests\Feature\VerticalMarketplace;

use App\Models\Animal;
use App\Models\Anuncio;
use App\Models\Fazenda;
use App\Models\Fornecedor;
use App\Models\Kyc;
use App\Models\Negociacao;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Services\NegociacaoService;
use App\Services\Travas;
use DomainException;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Feature\VerticalMovimentoPastagem\Concerns\TravasQueAnotam;
use Tests\TestCase;

/**
 * DQ13-R: no propor, o titular de quem compra vem antes do anúncio.
 * DA23, decisão 4: a ordem das travas da negociação. Na conclusão (2ª confirmação):
 * anúncio, negociação, as outras negociações abertas do anúncio, animais, fornecedor-ponte
 * e fazendas (em ordem de id), e só então as gravações; o fornecedor-ponte nasce antes da
 * transação. Aceitar, recusar e cancelar travam anúncio e negociação antes de qualquer
 * leitura comum; propor trava o anúncio (compartilhada) antes do insert. O deadlock em si
 * se prova no MySQL (T44h); aqui a ordem fica fixada pelo SQL.
 */
class OrdemDasTravasDaNegociacaoTest extends TestCase
{
    use RefreshDatabase;

    private const SEQUENCIA_DA_CONCLUSAO = ['anuncio', 'negociacao', 'negociacoesAbertasDoAnuncio', 'animais', 'fornecedor', 'fazendas'];

    private int $baixa;

    private int $vendedora;

    private int $compradora;

    private int $alta;

    private int $joao;

    private int $maria;

    private int $paulo;

    private int $rita;

    private Anuncio $anuncio;

    private Negociacao $daCompradora;

    /** @var array<int, int> */
    private array $animais = [];

    protected function setUp(): void
    {
        parent::setUp();
        // O id de `baixa` fica abaixo do da vendedora e da compradora; o de `alta`, acima.
        $this->baixa = $this->fazenda('Fazenda Baixa');
        $this->vendedora = $this->fazenda('Fazenda Vendedora');
        $this->compradora = $this->fazenda('Sítio Comprador');
        $this->alta = $this->fazenda('Chácara Alta');
        $this->joao = $this->dono('João', $this->vendedora);
        $this->maria = $this->dono('Maria', $this->compradora);
        $this->paulo = $this->dono('Paulo', $this->baixa);
        $this->rita = $this->dono('Rita', $this->alta);
    }

    private function fazenda(string $nome): int
    {
        $id = Fazenda::create(['nome' => $nome, 'estado' => 'MT'])->id;
        $titular = Titular::create(['documento' => uniqid('doc'), 'tipo_documento' => 'cpf']);
        Fazenda::where('id', $id)->update(['titular_id' => $titular->id]);
        Kyc::create(['titular_id' => $titular->id, 'status' => 'aprovado', 'verificado_em' => now()]);

        return $id;
    }

    private function dono(string $nome, int $fazenda): int
    {
        $usuario = Usuario::create(['nome' => $nome])->id;
        Papel::create(['usuario_id' => $usuario, 'fazenda_id' => $fazenda, 'papel' => 'dono']);

        return $usuario;
    }

    /** Um anúncio com 2 animais da vendedora e três propostas de preços diferentes; a da compradora aceita. */
    private function anunciarComTresPropostas(string $marca, float $precoDoAnuncio = 45210.35): void
    {
        $a1 = Animal::create(['fazenda_id' => $this->vendedora, 'lote_id' => null, 'custo_aquisicao' => 1234.56, 'status' => 'ativo', 'sexo' => 'macho']);
        $a2 = Animal::create(['fazenda_id' => $this->vendedora, 'lote_id' => null, 'custo_aquisicao' => 777.77, 'status' => 'ativo', 'sexo' => 'femea']);
        $this->animais = [$a1->id, $a2->id];
        $this->anuncio = Anuncio::create(['fazenda_id' => $this->vendedora, 'preco_total' => $precoDoAnuncio, 'status' => 'ativo', 'publicado_em' => '2026-11-01']);
        $this->anuncio->animais()->attach($this->animais);

        $servico = app(NegociacaoService::class);
        $this->daCompradora = $servico->propor($this->maria, $this->anuncio->id, $this->compradora, 43750.00, "{$marca}-c")['negociacao'];
        $servico->propor($this->paulo, $this->anuncio->id, $this->baixa, 41300.00, "{$marca}-b");
        $servico->propor($this->rita, $this->anuncio->id, $this->alta, 38900.00, "{$marca}-a");
        $servico->aceitar($this->joao, $this->daCompradora->id);
    }

    private function espiar(): TravasQueAnotam
    {
        $espia = new TravasQueAnotam;
        $this->app->instance(Travas::class, $espia);
        $base = DB::transactionLevel();
        // A lista corre sem parar; "BEGIN" marca a abertura da transação da ação (a do teste é a `$base`).
        Event::listen(TransactionBeginning::class, function ($evento) use ($espia, $base) {
            if ($evento->connection->transactionLevel() === $base + 1) {
                $espia->lista[] = 'BEGIN';
            }
        });
        DB::listen(function ($consulta) use ($espia) {
            if (! $espia->dentro) {
                $espia->lista[] = strtolower($consulta->sql).'|'.json_encode($consulta->bindings);
            }
        });

        return $espia;
    }

    /** @return array{0: array<int, string>, 1: array<int, string>} o que veio antes do BEGIN e a transação da ação (sem o fim dela) */
    private function partes(TravasQueAnotam $espia): array
    {
        $lista = array_values(array_filter($espia->lista, fn ($i) => $i !== 'fim'));
        // A transação da ação é a última abertura antes da primeira trava (o `firstOrCreate` do fornecedor-ponte
        // também abre uma, mas termina antes).
        $primeiraTrava = null;
        foreach ($lista as $i => $item) {
            if (str_starts_with($item, 'trava:')) {
                $primeiraTrava = $i;
                break;
            }
        }
        $this->assertNotNull($primeiraTrava, 'a ação travou algo: '.implode(' > ', $lista));
        $aberturas = array_keys(array_filter(array_slice($lista, 0, $primeiraTrava, true), fn ($i) => $i === 'BEGIN'));
        $begin = $aberturas === [] ? false : end($aberturas);
        $this->assertNotFalse($begin, 'a ação abriu a transação');
        $dentro = array_slice($lista, $begin + 1);

        return [array_slice($lista, 0, $begin), $dentro];
    }

    private function ehGravacao(string $item): bool
    {
        return (bool) preg_match('/^(insert into|update|delete from) /', $item);
    }

    /** @return array<int, string> os nomes das travas, na ordem */
    private function travas(TravasQueAnotam $espia): array
    {
        return array_map(fn ($c) => $c[0], $espia->chamadas);
    }

    private function assertSemTravaDepoisDaPrimeiraGravacao(array $dentro, array $fazendasTravadas): void
    {
        $primeira = null;
        foreach ($dentro as $i => $item) {
            if ($this->ehGravacao($item)) {
                $primeira = $i;
                break;
            }
        }
        $this->assertNotNull($primeira, 'a transação gravou algo');
        foreach (array_slice($dentro, $primeira) as $item) {
            $this->assertStringStartsNotWith('trava:', $item, 'nenhuma trava depois da primeira gravação: '.implode(' > ', $dentro));
            // Leitura de fazenda (a própria tabela) fora das travadas.
            if (preg_match('/^select (?!exists)[^(]*from "fazendas"\|(.*)$/', $item, $m)) {
                $ids = array_filter((array) json_decode($m[1], true), 'is_int');
                $this->assertSame([], array_values(array_diff($ids, $fazendasTravadas)), 'select em fazendas fora das travadas: '.$item);
            }
        }
    }

    private function confirmarOsDoisLados(string $ultimo): TravasQueAnotam
    {
        $servico = app(NegociacaoService::class);
        $id = $this->daCompradora->id;
        if ($ultimo === 'comprador') {
            $servico->confirmarVendedor($this->joao, $id);
        } else {
            $servico->confirmarComprador($this->maria, $id);
        }
        $espia = $this->espiar();
        if ($ultimo === 'comprador') {
            $servico->confirmarComprador($this->maria, $id);
        } else {
            $servico->confirmarVendedor($this->joao, $id);
        }

        return $espia;
    }

    private function fazendasEmOrdem(): array
    {
        $ids = [$this->baixa, $this->vendedora, $this->compradora, $this->alta];
        sort($ids);

        return $ids;
    }

    // ---- a confirmação que conclui -----------------------------------------------------

    public function test_conclusao_com_o_comprador_por_ultimo_trava_na_ordem_da_da23(): void
    {
        $this->anunciarComTresPropostas('ordem-1');
        $this->assertLessThan($this->vendedora, $this->baixa);
        $this->assertGreaterThan($this->compradora, $this->alta);

        $espia = $this->confirmarOsDoisLados('comprador');

        $this->assertSame('concluida', $this->daCompradora->fresh()->status);
        $this->assertSame(self::SEQUENCIA_DA_CONCLUSAO, $this->travas($espia));
        $this->assertSame([$this->fazendasEmOrdem()], $espia->chamadas[5][1], 'as quatro fazendas, em ordem de id');
        [, $dentro] = $this->partes($espia);
        $this->assertSemTravaDepoisDaPrimeiraGravacao($dentro, $this->fazendasEmOrdem());
        $this->assertSame(['cancelada', 'cancelada'], Negociacao::where('anuncio_id', $this->anuncio->id)->where('id', '!=', $this->daCompradora->id)->orderBy('id')->pluck('status')->all());
    }

    public function test_conclusao_com_o_vendedor_por_ultimo_trava_na_ordem_da_da23(): void
    {
        $this->anunciarComTresPropostas('ordem-2');

        $espia = $this->confirmarOsDoisLados('vendedor');

        $this->assertSame('concluida', $this->daCompradora->fresh()->status);
        $this->assertSame(self::SEQUENCIA_DA_CONCLUSAO, $this->travas($espia));
        $this->assertSame([$this->fazendasEmOrdem()], $espia->chamadas[5][1]);
        [, $dentro] = $this->partes($espia);
        $this->assertSemTravaDepoisDaPrimeiraGravacao($dentro, $this->fazendasEmOrdem());
    }

    public function test_as_travas_da_conclusao_vem_antes_de_qualquer_gravacao(): void
    {
        $this->anunciarComTresPropostas('ordem-3');

        $espia = $this->confirmarOsDoisLados('comprador');

        [, $dentro] = $this->partes($espia);
        $ultimaTrava = null;
        $primeiraGravacao = null;
        foreach ($dentro as $i => $item) {
            if (str_starts_with($item, 'trava:fazendas')) {
                $ultimaTrava = $i;
            }
            if ($primeiraGravacao === null && $this->ehGravacao($item)) {
                $primeiraGravacao = $i;
            }
        }
        $this->assertNotNull($ultimaTrava);
        $this->assertLessThan($primeiraGravacao, $ultimaTrava, 'a última trava vem antes da 1ª gravação: '.implode(' > ', $dentro));
    }

    public function test_a_trava_das_outras_negociacoes_forca_o_indice_e_nao_filtra_o_id(): void
    {
        $this->anunciarComTresPropostas('indice-1');
        $sqls = [];
        DB::listen(function ($consulta) use (&$sqls) {
            $sqls[] = strtolower($consulta->sql);
        });

        $espia = $this->confirmarOsDoisLados('comprador');

        // A consulta da trava: as negociações do anúncio por status, em ordem de id.
        $trava = array_values(array_filter($sqls, fn ($sql) => str_contains($sql, 'from "negociacoes"') && str_contains($sql, '"anuncio_id" = ?') && str_contains($sql, 'order by "id"')));
        $this->assertCount(1, $trava, 'uma consulta de trava das outras negociações: '.implode(' > ', $sqls));
        $this->assertStringContainsString('indexed by negociacoes_anuncio_id_id_index', $trava[0], 'o índice (anuncio_id, id) é forçado');
        $this->assertStringNotContainsString('!=', $trava[0], 'o id da própria negociação não filtra no SQL');
        $this->assertStringNotContainsString('<>', $trava[0]);
        $this->assertStringContainsString('"status" in', $trava[0]);

        // A que está sendo concluída fica de fora da lista das canceladas.
        $this->assertSame('concluida', $this->daCompradora->fresh()->status);
        $this->assertSame(['cancelada', 'cancelada'], Negociacao::where('anuncio_id', $this->anuncio->id)->where('id', '!=', $this->daCompradora->id)->orderBy('id')->pluck('status')->all());
        $this->assertSame(self::SEQUENCIA_DA_CONCLUSAO, $this->travas($espia));
    }

    // ---- o fornecedor-ponte --------------------------------------------------------------

    public function test_o_fornecedor_ponte_nasce_antes_da_transacao_e_a_segunda_conclusao_nao_cria_outro(): void
    {
        $this->anunciarComTresPropostas('ponte-1');
        $this->assertSame(0, Fornecedor::where('fazenda_id', $this->vendedora)->count());
        $servico = app(NegociacaoService::class);
        $espia = $this->espiar();

        $servico->confirmarVendedor($this->joao, $this->daCompradora->id);

        [$antes] = $this->partes($espia);
        $insertAntes = array_filter($antes, fn ($i) => str_starts_with($i, 'insert into "fornecedores"'));
        $this->assertCount(1, $insertAntes, 'o insert do fornecedor-ponte vem antes da transação: '.implode(' > ', $antes));

        $espia->lista = [];
        $espia->chamadas = [];
        $servico->confirmarComprador($this->maria, $this->daCompradora->id);

        [, $dentro] = $this->partes($espia);
        $this->assertSame('concluida', $this->daCompradora->fresh()->status);
        $this->assertSame([], array_values(array_filter($espia->lista, fn ($i) => str_starts_with($i, 'insert into "fornecedores"'))));
        $ponte = Fornecedor::where('fazenda_id', $this->vendedora)->firstOrFail();
        $this->assertSame([$ponte->id], $espia->chamadas[4][1], 'a trava do fornecedor é a do fornecedor-ponte');

        // Segunda conclusão entre as mesmas fazendas: o mesmo fornecedor, nenhum insert novo.
        $this->anunciarComTresPropostas('ponte-2', 30210.45);
        $espia2 = $this->confirmarOsDoisLados('vendedor');

        $this->assertSame('concluida', $this->daCompradora->fresh()->status);
        $this->assertSame(1, Fornecedor::where('fazenda_id', $this->vendedora)->count());
        $this->assertSame([], array_values(array_filter($espia2->lista, fn ($i) => str_starts_with($i, 'insert into "fornecedores"'))));
    }

    // ---- o ramo do cancelamento ------------------------------------------------------------

    public function test_conclusao_cancelada_porque_os_animais_sairam_tambem_nao_trava_depois_de_gravar(): void
    {
        $this->anunciarComTresPropostas('saiu-1');
        $servico = app(NegociacaoService::class);
        $servico->confirmarVendedor($this->joao, $this->daCompradora->id);
        Animal::whereKey($this->animais[0])->update(['status' => 'vendido']);
        $espia = $this->espiar();

        $r = $servico->confirmarComprador($this->maria, $this->daCompradora->id);

        $this->assertTrue($r['cancelada']);
        $this->assertSame('cancelada', $this->daCompradora->fresh()->status);
        $this->assertSame(self::SEQUENCIA_DA_CONCLUSAO, $this->travas($espia));
        [, $dentro] = $this->partes($espia);
        $this->assertSemTravaDepoisDaPrimeiraGravacao($dentro, $this->fazendasEmOrdem());
    }

    // ---- aceitar, recusar, cancelar, e a 1ª confirmação ----------------------------------------

    /** @param array<int, string> $dentro */
    private function assertAnuncioENegociacaoPrimeiro(array $dentro): void
    {
        $this->assertSame(['trava:anuncio', 'trava:negociacao'], array_slice($dentro, 0, 2), 'travas antes de qualquer leitura comum: '.implode(' > ', $dentro));
    }

    public function test_aceitar_trava_anuncio_e_negociacao_antes_de_qualquer_leitura(): void
    {
        $this->anunciarComTresPropostas('aceita-1');
        $outra = Negociacao::where('anuncio_id', $this->anuncio->id)->where('fazenda_compradora_id', $this->baixa)->firstOrFail();
        $espia = $this->espiar();

        app(NegociacaoService::class)->aceitar($this->joao, $outra->id);

        $this->assertSame('aceita', $outra->fresh()->status);
        [, $dentro] = $this->partes($espia);
        $this->assertAnuncioENegociacaoPrimeiro($dentro);
        $this->assertSame(['anuncio', 'negociacao'], $this->travas($espia));
    }

    public function test_recusar_trava_anuncio_e_negociacao_antes_de_qualquer_leitura(): void
    {
        $this->anunciarComTresPropostas('recusa-1');
        $outra = Negociacao::where('anuncio_id', $this->anuncio->id)->where('fazenda_compradora_id', $this->alta)->firstOrFail();
        $espia = $this->espiar();

        app(NegociacaoService::class)->recusar($this->joao, $outra->id);

        $this->assertSame('recusada', $outra->fresh()->status);
        [, $dentro] = $this->partes($espia);
        $this->assertAnuncioENegociacaoPrimeiro($dentro);
    }

    public function test_cancelar_trava_anuncio_e_negociacao_antes_de_qualquer_leitura(): void
    {
        $this->anunciarComTresPropostas('cancela-1');
        $espia = $this->espiar();

        app(NegociacaoService::class)->cancelar($this->maria, $this->daCompradora->id, 'desisti');

        $this->assertSame('cancelada', $this->daCompradora->fresh()->status);
        [, $dentro] = $this->partes($espia);
        $this->assertAnuncioENegociacaoPrimeiro($dentro);
    }

    public function test_primeira_confirmacao_trava_anuncio_e_negociacao_antes_de_qualquer_leitura(): void
    {
        $this->anunciarComTresPropostas('primeira-1');
        $espia = $this->espiar();

        app(NegociacaoService::class)->confirmarVendedor($this->joao, $this->daCompradora->id);

        [, $dentro] = $this->partes($espia);
        $this->assertAnuncioENegociacaoPrimeiro($dentro);
        $this->assertSame(['anuncio', 'negociacao'], $this->travas($espia), 'a 1ª confirmação não conclui: sem as outras travas');
    }

    // ---- propor ---------------------------------------------------------------------------------

    public function test_propor_trava_o_titular_e_o_anuncio_compartilhadas_antes_do_insert(): void
    {
        $this->anunciarComTresPropostas('propor-1');
        $novo = $this->fazenda('Estância Nova');
        $quem = $this->dono('Tiago', $novo);
        $espia = $this->espiar();

        $r = app(NegociacaoService::class)->propor($quem, $this->anuncio->id, $novo, 40111.25, 'propor-nova');

        $this->assertFalse($r['reenvio_detectado']);
        $titular = Fazenda::findOrFail($novo)->titular_id;
        $this->assertSame([['titular', [$titular, true]], ['anuncio', [$this->anuncio->id, true]]], $espia->chamadas);
        [, $dentro] = $this->partes($espia);
        $this->assertSame(['trava:titular', 'trava:anuncio'], array_slice($dentro, 0, 2), 'as duas travas antes de qualquer leitura');
        $insert = null;
        foreach ($dentro as $i => $item) {
            if (str_starts_with($item, 'insert into "negociacoes"')) {
                $insert = $i;
            }
        }
        $this->assertNotNull($insert, 'o insert da proposta está na transação: '.implode(' > ', $dentro));
        $this->assertGreaterThan(0, $insert);
        // A conferência `disponiveis()` vem sob a trava, antes do insert.
        $leituraDoAnuncio = array_filter(array_slice($dentro, 0, $insert), fn ($i) => str_starts_with($i, 'select') && str_contains($i, 'from "anuncios"'));
        $this->assertNotEmpty($leituraDoAnuncio, 'o anúncio é conferido sob a trava: '.implode(' > ', $dentro));
    }

    public function test_propor_num_anuncio_ja_vendido_continua_recusado_com_a_mesma_frase(): void
    {
        $this->anunciarComTresPropostas('propor-2');
        $this->anuncio->update(['status' => 'vendido', 'encerrado_em' => now()]);
        $novo = $this->fazenda('Estância Tardia');
        $quem = $this->dono('Joana', $novo);

        try {
            app(NegociacaoService::class)->propor($quem, $this->anuncio->id, $novo, 40222.15, 'propor-tardia');
            $this->fail('esperava a recusa');
        } catch (DomainException $e) {
            $this->assertSame("Anúncio #{$this->anuncio->id} não encontrado ou não está mais disponível.", $e->getMessage());
        }
        $this->assertSame(0, Negociacao::where('chave_idempotencia', 'propor-tardia')->count());
    }
}
