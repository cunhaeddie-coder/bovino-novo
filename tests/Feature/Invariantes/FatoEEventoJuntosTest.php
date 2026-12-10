<?php

namespace Tests\Feature\Invariantes;

use App\Models\Animal;
use App\Models\Arrendamento;
use App\Models\CompraInsumoDesfeita;
use App\Models\ConfiguracaoFazendaHistorico;
use App\Models\ConfirmacaoPrenhez;
use App\Models\ConversaSuporte;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Fornecedor;
use App\Models\Funcionario;
use App\Models\Incendio;
use App\Models\Lote;
use App\Models\MarcacaoCio;
use App\Models\MovimentoPastagem;
use App\Models\Papel;
use App\Models\Pesagem;
use App\Models\Piquete;
use App\Models\ProducaoLeiteira;
use App\Models\Sugestao;
use App\Models\Usuario;
use App\Services\ArrendamentoService;
use App\Services\CompraInsumoService;
use App\Services\ConfiguracaoFazendaService;
use App\Services\ConfirmacaoPrenhezService;
use App\Services\ConversaSuporteService;
use App\Services\DesfazerCompraInsumoService;
use App\Services\FuncionarioService;
use App\Services\IncendioService;
use App\Services\MarcacaoCioService;
use App\Services\Pastagem\MovimentoPastagemService;
use App\Services\PesagemService;
use App\Services\PiqueteService;
use App\Services\ProducaoLeiteiraService;
use App\Services\SugestaoService;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Throwable;

/**
 * C20 (item 4, T36): o fato e o evento de domínio são gravados juntos. Se o evento falha (aqui, a chave do evento já está
 * ocupada na fazenda), o fato não fica gravado. Hoje vários serviços criam o fato e depois o evento sem uma transação
 * em volta: o fato fica. Os quatro casos do fim da lista (Pastagem, piquete, Configurações e desfazer a compra de insumo)
 * já gravam os dois juntos e ficam como guarda.
 *
 * O serviço pode recusar com uma exceção ou tratar a colisão como reenvio; o que o teste confere é só o que importa:
 * depois da chamada, o fato não existe.
 */
class FatoEEventoJuntosTest extends TestCase
{
    use RefreshDatabase;

    private int $fazenda;

    private int $usuario;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Boa Vista', 'estado' => 'GO'])->id;
        $this->usuario = Usuario::create(['nome' => 'Ana Dona', 'email' => 'ana@juntos.test'])->id;
        Papel::create(['usuario_id' => $this->usuario, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
    }

    private function animal(float $custo, array $extra = []): Animal
    {
        return Animal::create($extra + [
            'fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo',
            'sexo' => 'macho', 'categoria' => 'adulto',
        ]);
    }

    /** Ocupa a chave do evento do fato, para o INSERT do evento falhar. */
    private function ocuparEvento(string $chaveDoEvento): void
    {
        EventoDominio::create([
            'tipo' => 'chave_ocupada', 'fazenda_id' => $this->fazenda, 'chave_idempotencia' => $chaveDoEvento,
            'payload' => [], 'status_consequencia' => 'processado',
        ]);
    }

    /**
     * @return array{0: string, 1: Closure(): mixed, 2: Closure(): bool} a chave do evento, a ação e a pergunta "o fato ficou?"
     */
    private function caso(string $nome): array
    {
        $dono = $this->usuario;
        $fazenda = $this->fazenda;

        return match ($nome) {
            'funcionario_contratar' => ['funcionario-1:evento',
                fn () => app(FuncionarioService::class)->contratar($dono, $fazenda, 'Eddie Vaqueiro', 'vaqueiro', 3150.00, '2026-01-01 08:00:00', 'funcionario-1'),
                fn () => Funcionario::where('chave_idempotencia', 'funcionario-1')->exists()],
            'arrendamento_registrar' => ['arrendamento-1:evento',
                function () use ($dono, $fazenda) {
                    $fornecedor = Fornecedor::create(['nome' => 'Arrendador Santa Luzia', 'fazenda_dona_id' => $fazenda]);

                    return app(ArrendamentoService::class)->registrar($dono, $fazenda, $fornecedor->id, 12480.00, 'mensal', '2026-01-01', '2026-12-31', 'arrendamento-1');
                },
                fn () => Arrendamento::where('chave_idempotencia', 'arrendamento-1')->exists()],
            'leite' => ['leite-1:evento',
                fn () => app(ProducaoLeiteiraService::class)->registrar($dono, $fazenda, $this->animal(3000.00, ['sexo' => 'femea'])->id, '2026-09-15', 38.5, 21.25, 'leite-1'),
                fn () => ProducaoLeiteira::where('chave_idempotencia', 'leite-1')->exists()],
            'pesagem' => ['pesagem-1:evento',
                fn () => app(PesagemService::class)->registrar($dono, $fazenda, $this->animal(2750.00)->id, 312.5, '2026-09-15 08:00:00', 'pesagem-1'),
                fn () => Pesagem::where('chave_idempotencia', 'pesagem-1')->exists()],
            'incendio' => ['incendio-1:evento',
                fn () => app(IncendioService::class)->registrar($dono, $fazenda, Piquete::create(['fazenda_id' => $fazenda, 'nome' => 'Piquete queimado'])->id, '2026-08-20', 'incendio-1'),
                fn () => Incendio::where('chave_idempotencia', 'incendio-1')->exists()],
            'cio' => ['cio-1:evento',
                fn () => app(MarcacaoCioService::class)->registrar(
                    $dono, $fazenda, $this->animal(3100.00, ['sexo' => 'femea'])->id, $this->animal(6100.00, ['categoria' => 'reprodutor'])->id, '2026-09-13', 'cio-1',
                ),
                fn () => MarcacaoCio::where('chave_idempotencia', 'cio-1')->exists()],
            'prenhez' => ['prenhez-1:evento',
                fn () => app(ConfirmacaoPrenhezService::class)->registrar($dono, $fazenda, $this->animal(3200.00, ['sexo' => 'femea'])->id, 'positivo', 'ultrassom', '2026-09-12', 'prenhez-1'),
                fn () => ConfirmacaoPrenhez::where('chave_idempotencia', 'prenhez-1')->exists()],
            'sugestao' => ['sugestao-1:evento',
                fn () => app(SugestaoService::class)->criar($dono, $fazenda, 'Gostaria de ver o saldo por piquete.', 'sugestao-1'),
                fn () => Sugestao::where('chave_idempotencia', 'sugestao-1')->exists()],
            'suporte' => ['suporte-1:evento',
                fn () => app(ConversaSuporteService::class)->abrir($dono, $fazenda, 'Não consegui lançar a compra de ontem.', 'suporte-1'),
                fn () => ConversaSuporte::where('chave_idempotencia', 'suporte-1')->exists()],

            // Guarda: estes já gravam o fato e o evento na mesma transação (conferido em a41deab). Devem continuar passando.
            'pastagem_mover' => ['mover-1:evento',
                function () use ($dono, $fazenda) {
                    $lote = Lote::create(['fazenda_id' => $fazenda, 'nome' => 'Lote do movimento']);
                    $this->animal(1800.00, ['lote_id' => $lote->id]);
                    $this->animal(1817.00, ['lote_id' => $lote->id]);
                    $destino = (int) app(PiqueteService::class)->criar($dono, $fazenda, ['nome' => 'Destino do movimento'], 'piquete-destino')['piquete']['id'];

                    return app(MovimentoPastagemService::class)->mover($dono, $fazenda, [
                        'data' => '2026-09-03', 'chave_idempotencia' => 'mover-1',
                        'selecao' => ['tipo' => 'lote', 'lote_id' => $lote->id, 'de_piquete_id' => null, 'de_sem_piquete' => false],
                        'destinos' => [['piquete_id' => $destino]],
                    ]);
                },
                fn () => MovimentoPastagem::where('chave_idempotencia', 'mover-1')->exists() || Animal::where('fazenda_id', $fazenda)->whereNotNull('piquete_id')->exists()],
            'piquete_criar' => ['piquete-1:evento',
                fn () => app(PiqueteService::class)->criar($dono, $fazenda, ['nome' => 'Piquete do teste', 'tamanho' => 9.5], 'piquete-1'),
                fn () => Piquete::where('fazenda_id', $fazenda)->where('nome', 'Piquete do teste')->exists()],
            'configuracoes_gravar' => ['config-1:evento',
                fn () => app(ConfiguracaoFazendaService::class)->gravarPastagem($dono, $fazenda, ['unidade_area' => 'alqueire_paulista'], 'config-1'),
                fn () => ConfiguracaoFazendaHistorico::where('chave_idempotencia', 'config-1')->exists()],
            'desfazer_compra_de_insumo' => ['desfazer-insumo-1:evento',
                function () use ($dono, $fazenda) {
                    $fornecedor = Fornecedor::create(['nome' => 'Casa do Sal', 'fazenda_dona_id' => $fazenda]);
                    app(CompraInsumoService::class)->registrar($dono, $fazenda, $fornecedor->id, [
                        ['insumo_novo' => ['nome' => 'Ração do teste', 'unidade' => 'saco'], 'quantidade' => 12, 'valor_unitario' => 27.80],
                    ], '2026-09-12', 'compra-insumo-1');
                    $compra = (int) DB::table('compras_insumo')->where('fazenda_id', $fazenda)->where('chave_idempotencia', 'compra-insumo-1')->value('id');

                    return app(DesfazerCompraInsumoService::class)->desfazer($dono, $fazenda, $compra, 'desfazer-insumo-1');
                },
                fn () => CompraInsumoDesfeita::where('chave_idempotencia', 'desfazer-insumo-1')->exists()],
        };
    }

    /** @return array<string, array{0: string}> */
    public static function acoesQueGravamFatoEEvento(): array
    {
        return [
            'funcionário contratar' => ['funcionario_contratar'],
            'arrendamento registrar' => ['arrendamento_registrar'],
            'leite' => ['leite'],
            'pesagem' => ['pesagem'],
            'incêndio' => ['incendio'],
            'cio' => ['cio'],
            'prenhez' => ['prenhez'],
            'sugestão' => ['sugestao'],
            'suporte' => ['suporte'],
            'guarda: mover na Pastagem' => ['pastagem_mover'],
            'guarda: criar piquete' => ['piquete_criar'],
            'guarda: gravar nas Configurações' => ['configuracoes_gravar'],
            'guarda: desfazer a compra de insumo' => ['desfazer_compra_de_insumo'],
        ];
    }

    #[DataProvider('acoesQueGravamFatoEEvento')]
    public function test_falha_ao_gravar_o_evento_nao_deixa_o_fato_gravado(string $nome): void
    {
        [$chaveDoEvento, $acao, $fatoFicou] = $this->caso($nome);

        $this->ocuparEvento($chaveDoEvento);

        try {
            $acao();
        } catch (Throwable) {
            // recusar com exceção ou tratar a colisão como reenvio: tanto faz, o fato é o que se confere.
        }

        $this->assertFalse($fatoFicou(), "{$nome}: o evento falhou e o fato ficou gravado sozinho");
        $this->assertSame(
            1,
            EventoDominio::where('fazenda_id', $this->fazenda)->where('chave_idempotencia', $chaveDoEvento)->count(),
            "{$nome}: só o evento ocupado de antes existe na chave",
        );
    }
}
