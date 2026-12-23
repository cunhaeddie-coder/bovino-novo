<?php

namespace Tests\Feature\VerticalFazenda;

use App\Models\Convite;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Fornecedor;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Services\ConfiguracaoFiscalService;
use App\Support\Genero;
use App\Support\TabelasDaFazenda;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Jornadas\Apoio\Efeitos;
use Tests\Feature\VerticalEquipe\Apoio\ApoioDaEquipe;
use Tests\TestCase;

/**
 * DA15 (item 5, T47): apagar a fazenda vazia. Só o dono, com o nome digitado; "vazia" é nenhuma linha nas tabelas de
 * `TabelasDaFazenda::REGISTROS` e nenhuma outra pessoa na equipe. A fazenda fica no banco como apagada, o papel se encerra, os
 * convites pendentes se cancelam, o evento `fazenda_apagada` guarda o titular, e o documento volta a servir. Valores diferentes (R3).
 */
class ApagarFazendaTest extends TestCase
{
    use ApoioDaEquipe, RefreshDatabase;

    private const COM_REGISTROS = 'Esta fazenda já tem registros e não pode ser apagada.';

    private Usuario $ana;

    private Usuario $beto;

    private Fazenda $fazenda;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 12:00:00');
        Mail::fake();
        $this->ana = $this->gente('Ana Ribeiro', 'ana.ribeiro@exemplo.test', Genero::FEMININO);
        $this->beto = $this->gente('Beto Lima', 'beto.lima@exemplo.test', Genero::MASCULINO);
        $this->fazenda = $this->fazendaDaDona($this->ana);
    }

    private function apagar(?Fazenda $fazenda = null, array $corpo = ['nome_confirmacao' => 'Fazenda Boa Esperança'])
    {
        return $this->postJson('/api/fazendas/'.($fazenda ?? $this->fazenda)->id.'/apagar', $corpo);
    }

    private function intacta(): void
    {
        $fazenda = $this->fazenda->fresh();
        $this->assertNull($fazenda->apagada_em);
        $this->assertNotNull($fazenda->titular_id);
        $this->assertTrue($fazenda->ativo);
        $this->assertTrue($this->ana->papeis()->sole()->ativo);
    }

    // --- quem pode e o nome

    public function test_so_o_dono_apaga(): void
    {
        $this->papelDe($this->beto, $this->fazenda, 'gerente');
        $fora = $this->gente('Fabio Souza', 'fabio.souza@exemplo.test');
        $this->fazendaDaDona($fora, 'Fazenda de Fora', 'MT', '11144477735');

        foreach (['o gerente' => $this->beto, 'a pessoa de fora' => $fora] as $quem => $pessoa) {
            $efeitos = Efeitos::de(fn () => $this->como($pessoa)->apagar());
            $efeitos->nadaNovo("apagar por {$quem}");
            $this->assertRecusaUniforme($efeitos->retorno, $quem);
        }
        $this->intacta();
    }

    public function test_o_nome_digitado_errado_recusa(): void
    {
        $this->como($this->ana);

        foreach (['outro nome' => ['nome_confirmacao' => 'Fazenda Boa Vista'], 'vazio' => ['nome_confirmacao' => ''], 'sem o campo' => []] as $caso => $corpo) {
            $efeitos = Efeitos::de(fn () => $this->apagar(corpo: $corpo));
            $efeitos->nadaNovo("nome {$caso}");
            $efeitos->retorno->assertStatus(422)->assertJsonPath('mensagem', 'Digite o nome da fazenda para confirmar.');
        }
        $this->intacta();
    }

    // --- apagar a vazia

    public function test_a_vazia_e_apagada_com_todos_os_efeitos_e_some_do_eu(): void
    {
        $titular = $this->fazenda->titular_id;
        $this->como($this->ana)->getJson('/api/auth/eu')->assertOk()->assertJsonPath('fazendas.0.id', $this->fazenda->id);

        $efeitos = Efeitos::de(fn () => $this->apagar());
        $efeitos->exatamente([], ['fazenda_apagada'], 'apagar a fazenda vazia');
        $efeitos->retorno->assertOk();

        $fazenda = $this->fazenda->fresh();
        $this->assertSame('2026-12-10 12:00:00', $fazenda->apagada_em->format('Y-m-d H:i:s'));
        $this->assertSame($this->ana->id, (int) $fazenda->apagada_por_id);
        $this->assertNull($fazenda->titular_id, 'a fazenda apagada não segura mais o documento');
        $this->assertFalse($fazenda->ativo);
        $this->assertSame(1, Titular::where('id', $titular)->count(), 'o titular continua no banco');

        $papel = $this->ana->papeis()->sole();
        $this->assertNull($papel->ativo);
        $this->assertSame('fazenda_apagada', $papel->motivo_encerramento);
        $this->assertSame($this->ana->id, $papel->encerrado_por_id);
        $this->assertSame('2026-12-10 12:00:00', $papel->encerrado_em->format('Y-m-d H:i:s'));

        $evento = EventoDominio::where('tipo', 'fazenda_apagada')->sole();
        $this->assertSame([$this->fazenda->id, $this->ana->id], [$evento->fazenda_id, $evento->usuario_id]);
        $this->assertSame($titular, $evento->payload['titular_id'], 'o evento guarda qual era o titular');
        $this->assertSame([$papel->id], $evento->payload['papel_ids'], 'o evento guarda os papéis que se encerraram');

        $eu = $this->getJson('/api/auth/eu')->assertOk();
        $this->assertSame([], $eu->json('fazendas'), 'a fazenda apagada some do eu');
        $this->assertSame([], $eu->json('usuario.papeis'));
    }

    // --- o que impede

    public function test_com_um_registro_recusa(): void
    {
        Fornecedor::create(['nome' => 'Agropecuária Rio Claro', 'fazenda_dona_id' => $this->fazenda->id]);

        $efeitos = Efeitos::de(fn () => $this->como($this->ana)->apagar());
        $efeitos->nadaNovo('apagar com fornecedor');
        $efeitos->retorno->assertStatus(422)->assertJsonPath('mensagem', self::COM_REGISTROS);
        $this->intacta();
    }

    public function test_um_registro_em_cada_tabela_da_lista_recusa_uma_tabela_de_cada_vez(): void
    {
        $this->como($this->ana);
        $this->assertGreaterThan(20, count(TabelasDaFazenda::REGISTROS), 'a lista dos registros quase não tem tabela');

        // Sem checar as chaves estrangeiras: a linha mínima só precisa da coluna de fazenda, e o teste desfaz tudo no fim.
        $this->soltarAsChavesEstrangeiras();

        try {
            $conferidas = 0;
            foreach (TabelasDaFazenda::REGISTROS as $tabela => $colunas) {
                foreach ($colunas as $coluna) {
                    $id = DB::table($tabela)->insertGetId($this->linhaMinima($tabela, $coluna, $this->fazenda->id));

                    $efeitos = Efeitos::de(fn () => $this->apagar());
                    $efeitos->nadaNovo("{$tabela}.{$coluna} com uma linha");
                    $efeitos->retorno->assertStatus(422)->assertJsonPath('mensagem', self::COM_REGISTROS);
                    $this->assertNull($this->fazenda->fresh()->apagada_em, "{$tabela}.{$coluna}: a fazenda não pode ser apagada");

                    DB::table($tabela)->where($this->chaveDe($tabela), $id)->delete();
                    $conferidas++;
                }
            }

            $this->assertGreaterThanOrEqual(count(TabelasDaFazenda::REGISTROS), $conferidas);
            // Controle: sem nenhuma linha de registro, a mesma fazenda é apagada.
            $this->apagar()->assertOk();
        } finally {
            $this->religarAsChavesEstrangeiras();
        }
    }

    /** Informar o imposto é ajuste: cria a taxa e o Responsável Fiscal, e nenhum dos dois segura a fazenda vazia. */
    public function test_a_fazenda_que_so_informou_a_taxa_da_venda_se_apaga(): void
    {
        app(ConfiguracaoFiscalService::class)->definirTaxa($this->ana->id, $this->fazenda->id, 0.015, '2026-12-01', 'vendedor', 'taxa-1');
        $this->assertSame(1, DB::table('responsavel_fiscal')->where('fazenda_id', $this->fazenda->id)->count());

        $this->como($this->ana)->apagar()->assertOk();
        $this->assertNotNull($this->fazenda->fresh()->apagada_em);
    }

    public function test_a_fazenda_com_so_conversa_de_suporte_sugestao_e_configuracao_se_apaga(): void
    {
        $this->como($this->ana);
        $this->soltarAsChavesEstrangeiras();

        try {
            foreach (['conversas_suporte', 'sugestoes', 'configuracoes_fazenda'] as $tabela) {
                $this->assertArrayNotHasKey($tabela, TabelasDaFazenda::REGISTROS);
                DB::table($tabela)->insert($this->linhaMinima($tabela, 'fazenda_id', $this->fazenda->id));
            }

            $this->apagar()->assertOk();
            $this->assertNotNull($this->fazenda->fresh()->apagada_em);
        } finally {
            $this->religarAsChavesEstrangeiras();
        }
    }

    private function soltarAsChavesEstrangeiras(): void
    {
        DB::getDriverName() === 'sqlite' ? DB::statement('PRAGMA defer_foreign_keys = ON') : DB::statement('SET FOREIGN_KEY_CHECKS=0');
    }

    private function religarAsChavesEstrangeiras(): void
    {
        DB::getDriverName() === 'sqlite' ? DB::statement('PRAGMA defer_foreign_keys = OFF') : DB::statement('SET FOREIGN_KEY_CHECKS=1');
    }

    /** A coluna da chave da tabela (quase todas têm `id`; as sem `id` usam a primeira coluna). */
    private function chaveDe(string $tabela): string
    {
        return Schema::hasColumn($tabela, 'id') ? 'id' : Schema::getColumnListing($tabela)[0];
    }

    /** @return array<string,mixed> uma linha só com o que é obrigatório e a coluna da fazenda */
    private function linhaMinima(string $tabela, string $colunaDaFazenda, int $fazendaId): array
    {
        $linha = [];
        foreach (Schema::getColumns($tabela) as $coluna) {
            $nome = $coluna['name'];
            if ($nome === $colunaDaFazenda) {
                $linha[$nome] = $fazendaId;
            } elseif ($coluna['auto_increment'] || $coluna['nullable'] || $coluna['default'] !== null) {
                continue;
            } elseif (preg_match('/^(fazenda_id|fazenda_.+_id|.+_fazenda_id)$/', $nome)) {
                $linha[$nome] = $fazendaId;
            } else {
                $linha[$nome] = $this->valorDoTipo($tabela, $coluna);
            }
        }

        return $linha;
    }

    /** @param  array<string,mixed>  $coluna */
    private function valorDoTipo(string $tabela, array $coluna): mixed
    {
        $tipo = strtolower((string) $coluna['type_name']);
        $nome = $coluna['name'];

        if (preg_match('/^enum\\((.+)\\)$/i', (string) $coluna['type'], $enum)) {
            return trim(explode(',', $enum[1])[0], "'\"");
        }
        if (DB::getDriverName() === 'sqlite') {
            $sql = (string) DB::table('sqlite_master')->where('name', $tabela)->value('sql');
            if (preg_match('/"'.preg_quote($nome, '/').'"[^,]*?check \("'.preg_quote($nome, '/').'" in \(\'([^\']+)\'/i', $sql, $valor)) {
                return $valor[1];
            }
        }

        return match (true) {
            str_contains($tipo, 'json') => '[]',
            str_contains($tipo, 'datetime'), str_contains($tipo, 'timestamp') => '2026-12-05 10:00:00',
            $tipo === 'date' => '2026-12-05',
            $tipo === 'time' => '10:00:00',
            str_contains($tipo, 'int'), str_contains($tipo, 'bool') => 1,
            str_contains($tipo, 'decimal'), str_contains($tipo, 'float'), str_contains($tipo, 'double'), str_contains($tipo, 'numeric') => 1.5,
            default => 'x',
        };
    }

    public function test_com_outra_pessoa_na_equipe_recusa_e_sem_ela_apaga(): void
    {
        $papelDeBeto = $this->papelDe($this->beto, $this->fazenda, 'gerente');

        $efeitos = Efeitos::de(fn () => $this->como($this->ana)->apagar());
        $efeitos->nadaNovo('apagar com outra pessoa');
        $efeitos->retorno->assertStatus(422)->assertJsonPath('mensagem', 'Tire as outras pessoas da equipe antes de apagar.');
        $this->intacta();

        $this->encerrar($papelDeBeto);
        $this->apagar()->assertOk();
        $this->assertNotNull($this->fazenda->fresh()->apagada_em);
    }

    // --- os convites

    public function test_os_convites_pendentes_sao_cancelados_e_os_outros_ficam_como_estavam(): void
    {
        $pendenteA = $this->conviteGravado($this->fazenda, $this->ana, 'carla.dias@exemplo.test', $this->tokenNovo(), ['nome' => 'Carla Dias']);
        $pendenteB = $this->conviteGravado($this->fazenda, $this->ana, 'diego.melo@exemplo.test', $this->tokenNovo(), ['nome' => 'Diego Melo', 'papel' => 'dono']);
        $cancelado = $this->conviteGravado($this->fazenda, $this->ana, 'elisa.prado@exemplo.test', $this->tokenNovo(), ['situacao' => 'cancelado', 'cancelado_por_id' => $this->ana->id, 'cancelado_em' => '2026-12-01 08:00:00']);
        $aceito = $this->conviteGravado($this->fazenda, $this->ana, 'fabio.lins@exemplo.test', $this->tokenNovo(), ['situacao' => 'aceito', 'aceito_por_id' => $this->beto->id, 'aceito_em' => '2026-12-02 09:00:00']);

        $efeitos = Efeitos::de(fn () => $this->como($this->ana)->apagar());
        $efeitos->exatamente([], ['convite_cancelado', 'convite_cancelado', 'fazenda_apagada'], 'apagar com convites pendentes');
        $efeitos->retorno->assertOk();

        foreach ([$pendenteA, $pendenteB] as $convite) {
            $convite->refresh();
            $this->assertSame('cancelado', $convite->situacao);
            $this->assertSame($this->ana->id, $convite->cancelado_por_id);
            $this->assertSame('2026-12-10 12:00:00', $convite->cancelado_em->format('Y-m-d H:i:s'));
        }
        $this->assertSame('2026-12-01 08:00:00', $cancelado->fresh()->cancelado_em->format('Y-m-d H:i:s'), 'o que já estava cancelado não muda');
        $this->assertSame(['aceito', $this->beto->id], [$aceito->fresh()->situacao, $aceito->fresh()->aceito_por_id]);
        $this->assertSame(0, Convite::where('situacao', 'pendente')->count());

        $cancelados = EventoDominio::where('tipo', 'convite_cancelado')->orderBy('id')->get();
        $this->assertEqualsCanonicalizing([$pendenteA->id, $pendenteB->id], $cancelados->map(fn ($e) => $e->payload['convite_id'] ?? null)->all(), 'um evento por convite cancelado');
        foreach ($cancelados as $evento) {
            $this->assertSame('fazenda_apagada', $evento->payload['motivo']);
            $this->assertSame([$this->fazenda->id, $this->ana->id], [$evento->fazenda_id, $evento->usuario_id]);
        }
        $apagada = EventoDominio::where('tipo', 'fazenda_apagada')->sole();
        $this->assertGreaterThan($cancelados->max('id'), $apagada->id, 'os convites se cancelam antes do fazenda_apagada');
        $this->assertSame([$this->ana->papeis()->sole()->id], $apagada->payload['papel_ids']);
        $this->assertArrayHasKey('titular_id', $apagada->payload);
    }

    public function test_o_link_de_um_convite_da_fazenda_apagada_nao_abre(): void
    {
        $token = $this->tokenNovo();
        $this->conviteGravado($this->fazenda, $this->ana, 'carla.dias@exemplo.test', $token, ['nome' => 'Carla Dias']);
        $this->como($this->ana)->apagar()->assertOk();

        $this->postJson('/api/convites/consultar', ['token' => $token])->assertStatus(422)->assertJsonPath('mensagem', self::MENSAGEM_DO_CONVITE_INVALIDO);
    }

    // --- depois de apagada

    public function test_depois_de_apagada_gravar_e_ler_recebem_a_recusa_uniforme(): void
    {
        $this->como($this->ana)->apagar()->assertOk();
        $id = $this->fazenda->id;

        $pedidos = [
            'ler fornecedores' => fn () => $this->getJson("/api/fornecedores?fazenda_id={$id}"),
            'gravar fornecedor' => fn () => $this->postJson('/api/fornecedores', ['fazenda_id' => $id, 'nome' => 'Sal e Cia', 'chave_idempotencia' => 'depois-de-apagar']),
            'ler a equipe' => fn () => $this->getJson("/api/fazendas/{$id}/equipe"),
            'convidar' => fn () => $this->postJson("/api/fazendas/{$id}/convites", ['nome' => 'Carla Dias', 'email' => 'carla.dias@exemplo.test', 'papel' => 'gerente', 'chave_idempotencia' => 'convite-depois']),
            'editar' => fn () => $this->putJson("/api/fazendas/{$id}", ['nome' => 'Fazenda Renomeada', 'estado' => 'GO']),
            'apagar de novo' => fn () => $this->apagar(),
            'sair' => fn () => $this->postJson("/api/fazendas/{$id}/sair"),
        ];

        foreach ($pedidos as $nome => $pedido) {
            $efeitos = Efeitos::de($pedido);
            $efeitos->nadaNovo($nome);
            $this->assertRecusaUniforme($efeitos->retorno, $nome);
        }
    }

    public function test_o_documento_volta_a_servir_para_outra_fazenda(): void
    {
        $davi = $this->gente('Davi Rocha', 'davi.rocha@exemplo.test', Genero::MASCULINO);
        $nova = fn (string $chave) => $this->como($davi)->postJson('/api/fazendas', [
            'nome' => 'Fazenda do Davi', 'estado' => 'MS', 'documento' => '529.982.247-25', 'chave_idempotencia' => $chave,
        ]);

        // Controle: com a fazenda viva, o documento é de outra conta e a nova fazenda é recusada.
        $nova('davi-antes')->assertStatus(422);
        $this->assertSame(0, Fazenda::where('nome', 'Fazenda do Davi')->count());

        $this->como($this->ana)->apagar()->assertOk();

        $resposta = $nova('davi-depois')->assertCreated();
        $criada = Fazenda::findOrFail($resposta->json('fazenda.id'));
        $this->assertSame('52998224725', $criada->titular->documento);
        $this->assertSame(1, Titular::where('documento', '52998224725')->count(), 'o mesmo titular serve de novo');
    }
}
