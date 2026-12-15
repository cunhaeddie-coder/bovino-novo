<?php

namespace Tests\Feature\Invariantes;

use App\Models\Animal;
use App\Models\Desfazer;
use App\Models\EtapaProtocolo;
use App\Models\Fazenda;
use App\Models\Fornecedor;
use App\Models\Insumo;
use App\Models\Kyc;
use App\Models\Morte;
use App\Models\MovimentoPastagem;
use App\Models\Papel;
use App\Models\Piquete;
use App\Models\ProtocoloReprodutivo;
use App\Models\Titular;
use App\Models\TransferenciaFazenda;
use App\Models\Usuario;
use App\Models\Venda;
use App\Services\CompraService;
use App\Services\ConfirmacaoPrenhezService;
use App\Services\Desfazer\DesfazerEventoSaudeService;
use App\Services\EventoSaudeService;
use App\Services\MarcacaoCioService;
use App\Services\MorteService;
use App\Services\NascimentoService;
use App\Services\Pastagem\MovimentoPastagemService;
use App\Services\PesagemService;
use App\Services\ProducaoLeiteiraService;
use App\Services\ProtocoloReprodutivoService;
use App\Services\TransferenciaFazendaService;
use App\Services\VendaService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * E4-A1.10b: a INV-072 do lado da SAÍDA. A venda, a morte e a transferência conferem o dia da saída,
 * sob a trava dos animais, e recusam sem efeito:
 *  - o dia antes da chegada (FD2): "A novilha nº N chegou à fazenda em 03/12/2026. A data não pode ser antes disso.";
 *  - o dia antes de um fato já lançado, pela frase derivada: "A vaca nº N foi pesada em 08/12/2026. A data não pode
 *    ser antes disso." (o verbo é o do fato; saúde, leite, pesagem, cio, prenhez, protocolo, etapa feita, mãe do
 *    nascimento e movimento de pastagem).
 * O fato no mesmo dia da saída passa; o fato desfeito não segura. O movimento de pastagem também recusa o dia antes
 * da chegada. O "hoje" é 10/12/2026. Valores e animais diferentes entre si (R3).
 */
class SaidaPelaDataTest extends TestCase
{
    use RefreshDatabase;

    private const SAIDA = '2026-12-05';

    private const FATO = '2026-12-08';

    private int $fazenda;

    private int $jose;

    private int $insumo;

    private int $contador = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-10 15:00:00', 'UTC'));

        $titular = Titular::create(['documento' => uniqid('doc'), 'tipo_documento' => 'cpf']);
        Kyc::create(['titular_id' => $titular->id, 'status' => 'aprovado', 'verificado_em' => now()]);
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Alegria', 'titular_id' => $titular->id])->id;
        $this->jose = Usuario::create(['nome' => 'José'])->id;
        Papel::create(['usuario_id' => $this->jose, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->insumo = Insumo::create(['fazenda_id' => $this->fazenda, 'nome' => 'Vacina Aftosa', 'quantidade' => 100])->id;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, array{string, string}> o lugar do fato e a frase dele (o `%d` é o id da vaca) */
    public static function osFatos(): array
    {
        return [
            'saúde' => ['saude', 'A vaca nº %d tomou Vacina aftosa em 08/12/2026. A data não pode ser antes disso.'],
            'pesagem' => ['pesagem', 'A vaca nº %d foi pesada em 08/12/2026. A data não pode ser antes disso.'],
            'cio' => ['cio', 'A vaca nº %d teve cio marcado em 08/12/2026. A data não pode ser antes disso.'],
            'prenhez' => ['prenhez', 'A vaca nº %d teve a prenhez conferida em 08/12/2026. A data não pode ser antes disso.'],
            'leite' => ['leite', 'A vaca nº %d teve leite lançado em 08/12/2026. A data não pode ser antes disso.'],
            'começo do protocolo' => ['protocolo', 'A vaca nº %d entrou num protocolo em 08/12/2026. A data não pode ser antes disso.'],
            'etapa feita' => ['etapa', 'A vaca nº %d teve uma etapa do protocolo feita em 08/12/2026. A data não pode ser antes disso.'],
            'mãe do nascimento' => ['mae', 'A vaca nº %d teve um parto em 08/12/2026. A data não pode ser antes disso.'],
            'movimento de pastagem' => ['movimento', 'A vaca nº %d foi movida em 08/12/2026. A data não pode ser antes disso.'],
        ];
    }

    /** @return array<string, array{string, string, string}> cada fato com cada saída */
    public static function osFatosEAsSaidas(): array
    {
        $casos = [];
        foreach (self::osFatos() as $nome => [$lugar, $frase]) {
            $casos["{$nome} / venda"] = [$lugar, $frase, 'venda'];
            $casos["{$nome} / morte"] = [$lugar, $frase, 'morte'];
        }

        return $casos;
    }

    private function chave(string $prefixo = 'k'): string
    {
        return $prefixo.'-'.(++$this->contador).'-'.uniqid();
    }

    private function vaca(float $custo): Animal
    {
        return Animal::create([
            'fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo',
            'sexo' => 'femea', 'categoria' => 'adulto',
        ]);
    }

    /** A novilha que chegou pela compra de 03/12/2026 (o `data_entrada` nasce na compra, DE6). */
    private function novilhaComprada(float $valor): Animal
    {
        $compra = app(CompraService::class)->registrar(
            $this->jose, $this->fazenda, Fornecedor::create(['nome' => 'Vendedor '.uniqid()])->id,
            [['valor' => $valor, 'sexo' => 'femea', 'categoria' => 'jovem']], '2026-12-03 09:00:00', $this->chave('compra')
        );

        return $compra['animais'][0];
    }

    private function rufiao(): Animal
    {
        return Animal::firstOrCreate(
            ['fazenda_id' => $this->fazenda, 'nome' => 'Faísca'],
            ['lote_id' => null, 'custo_aquisicao' => 8420, 'status' => 'ativo', 'sexo' => 'macho', 'categoria' => 'reprodutor']
        );
    }

    private function piquete(): int
    {
        return Piquete::create(['fazenda_id' => $this->fazenda, 'nome' => 'Açude '.uniqid(), 'dias_descanso' => 30])->id;
    }

    private function mover(Animal $animal, string $dia): MovimentoPastagem
    {
        $chave = $this->chave('mov');
        app(MovimentoPastagemService::class)->mover($this->jose, $this->fazenda, [
            'data' => $dia, 'chave_idempotencia' => $chave,
            'selecao' => ['tipo' => 'animais', 'animal_ids' => [$animal->id]], 'destinos' => [['piquete_id' => $this->piquete()]],
        ]);

        return MovimentoPastagem::where('chave_idempotencia', $chave)->sole();
    }

    private function vender(array $animais, float $valor, string $dia = self::SAIDA): void
    {
        app(VendaService::class)->registrar($this->jose, $this->fazenda, array_map(fn (Animal $a) => $a->id, $animais), $valor, "{$dia} 10:00:00", $this->chave('venda'));
    }

    private function morrer(array $animais, string $dia = self::SAIDA): void
    {
        app(MorteService::class)->registrar($this->jose, $this->fazenda, array_map(fn (Animal $a) => $a->id, $animais), 'raio', "{$dia} 09:00:00", $this->chave('morte'));
    }

    private function sair(array $animais, string $porQue, string $dia = self::SAIDA): void
    {
        $porQue === 'venda' ? $this->vender($animais, 4310.0 + $animais[0]->id, $dia) : $this->morrer($animais, $dia);
    }

    /** O fato do lugar, no dia dado, no animal dado. */
    private function fato(string $lugar, Animal $animal, string $dia): void
    {
        match ($lugar) {
            'saude' => app(EventoSaudeService::class)->registrar(
                $this->jose, $this->fazenda, [$animal->id], $this->insumo, 7.5, 'Vacina aftosa', "{$dia} 08:00:00", $this->chave('saude')
            ),
            'leite' => app(ProducaoLeiteiraService::class)->registrar(
                $this->jose, $this->fazenda, $animal->id, "{$dia} 06:00:00", 18.5, 6.25, $this->chave('leite')
            ),
            'protocolo' => app(ProtocoloReprodutivoService::class)->iniciar($this->jose, $this->fazenda, [$animal->id], "{$dia} 08:00:00", $this->chave('prot')),
            'etapa' => $this->cumprirEtapa($animal, $dia),
            'cio' => app(MarcacaoCioService::class)->registrar(
                $this->jose, $this->fazenda, $animal->id, $this->rufiao()->id, "{$dia} 06:00:00", $this->chave('cio')
            ),
            'prenhez' => app(ConfirmacaoPrenhezService::class)->registrar(
                $this->jose, $this->fazenda, $animal->id, 'positivo', 'toque', "{$dia} 09:00:00", $this->chave('prenhez')
            ),
            'pesagem' => app(PesagemService::class)->registrar(
                $this->jose, $this->fazenda, $animal->id, 312.5, "{$dia} 08:00:00", $this->chave('pesagem')
            ),
            'mae' => app(NascimentoService::class)->registrar(
                $this->jose, $this->fazenda, [['mae_id' => $animal->id, 'sexo' => 'macho', 'peso_nascimento' => 31.5]], "{$dia} 07:00:00", $this->chave('nasc')
            ),
            'movimento' => $this->mover($animal, $dia),
        };
    }

    /** O protocolo montado direto no banco, com início em 2018, e só a etapa de prostaglandina feita no dia dado. */
    private function cumprirEtapa(Animal $animal, string $dia): void
    {
        $protocolo = ProtocoloReprodutivo::create([
            'fazenda_id' => $this->fazenda, 'animal_ids' => [$animal->id], 'data_inicio' => '2018-01-01 08:00:00',
            'status' => 'em_andamento', 'chave_idempotencia' => $this->chave('prot'),
        ]);
        EtapaProtocolo::create(['fazenda_id' => $this->fazenda, 'protocolo_reprodutivo_id' => $protocolo->id, 'tipo' => 'implante', 'data_prevista' => '2018-01-01', 'data_realizada' => '2018-01-01 08:00:00']);
        EtapaProtocolo::create(['fazenda_id' => $this->fazenda, 'protocolo_reprodutivo_id' => $protocolo->id, 'tipo' => 'prostaglandina', 'data_prevista' => '2018-01-08']);
        EtapaProtocolo::create(['fazenda_id' => $this->fazenda, 'protocolo_reprodutivo_id' => $protocolo->id, 'tipo' => 'retirada_ia', 'data_prevista' => '2018-01-10']);

        app(ProtocoloReprodutivoService::class)->cumprirEtapa($this->jose, $protocolo->id, 'prostaglandina', "{$dia} 00:00:00");
    }

    private function semSaida(Animal ...$animais): void
    {
        foreach ($animais as $animal) {
            $depois = $animal->fresh();
            $this->assertSame('ativo', $depois->status, "o animal {$animal->id} continua ativo");
            $this->assertNull($depois->data_saida);
        }
        $this->assertSame(0, Venda::count(), 'nenhuma venda');
        $this->assertSame(0, Morte::count(), 'nenhuma morte');
    }

    private function recusaSaida(string $porQue, array $animais, string $dia, string $frase): void
    {
        try {
            $this->sair($animais, $porQue, $dia);
            $this->fail('A saída devia ter sido recusada.');
        } catch (DomainException $e) {
            $this->assertSame($frase, $e->getMessage());
        }
        $this->semSaida(...$animais);
    }

    // ---- FD2: antes da chegada --------------------------------------------------

    public function test_a_venda_antes_da_chegada_e_recusada_com_a_frase_da_fd2(): void
    {
        $novilha = $this->novilhaComprada(3820.0);

        $this->recusaSaida('venda', [$novilha], '2026-12-01', "A novilha nº {$novilha->id} chegou à fazenda em 03/12/2026. A data não pode ser antes disso.");
    }

    public function test_a_morte_antes_da_chegada_e_recusada_com_a_frase_da_fd2(): void
    {
        $novilha = $this->novilhaComprada(2975.0);

        $this->recusaSaida('morte', [$novilha], '2026-12-02', "A novilha nº {$novilha->id} chegou à fazenda em 03/12/2026. A data não pode ser antes disso.");
    }

    public function test_a_saida_no_dia_da_chegada_e_depois_dela_passa(): void
    {
        $novilha = $this->novilhaComprada(3160.0);
        $outra = $this->novilhaComprada(2710.0);

        $this->sair([$novilha], 'venda', '2026-12-03');
        $this->sair([$outra], 'morte', '2026-12-04');

        $this->assertSame('vendido', $novilha->fresh()->status);
        $this->assertSame('morto', $outra->fresh()->status);
    }

    public function test_o_animal_sem_data_de_entrada_nao_tem_limite_de_chegada(): void
    {
        $vaca = $this->vaca(2450.0);

        $this->sair([$vaca], 'venda', '2020-01-15');

        $this->assertSame('vendido', $vaca->fresh()->status);
    }

    public function test_a_transferencia_antes_da_chegada_e_recusada_com_a_frase_da_fd2(): void
    {
        $titular = Titular::create(['documento' => uniqid('doc'), 'tipo_documento' => 'cnpj']);
        Fazenda::where('id', $this->fazenda)->update(['titular_id' => $titular->id]);
        $destino = Fazenda::create(['nome' => 'Fazenda Destino', 'titular_id' => $titular->id])->id;
        Papel::create(['usuario_id' => $this->jose, 'fazenda_id' => $destino, 'papel' => 'dono']);
        $vaca = $this->vaca(2980.0);
        // Chegou depois do dia de hoje (10/12): o único jeito de a transferência de hoje cair antes da chegada.
        Animal::where('id', $vaca->id)->update(['data_entrada' => '2026-12-20']);

        try {
            app(TransferenciaFazendaService::class)->transferir($this->jose, $this->fazenda, $destino, [$vaca->id], $this->chave('transf'));
            $this->fail('A transferência devia ter sido recusada.');
        } catch (DomainException $e) {
            $this->assertSame("A vaca nº {$vaca->id} chegou à fazenda em 20/12/2026. A data não pode ser antes disso.", $e->getMessage());
        }

        $this->assertSame('ativo', $vaca->fresh()->status);
        $this->assertSame(0, TransferenciaFazenda::count());
        $this->assertSame(0, Animal::where('fazenda_id', $destino)->count(), 'nenhum animal nasceu no destino');
    }

    public function test_a_transferencia_de_hoje_passa_depois_da_chegada(): void
    {
        $titular = Titular::create(['documento' => uniqid('doc'), 'tipo_documento' => 'cnpj']);
        Fazenda::where('id', $this->fazenda)->update(['titular_id' => $titular->id]);
        $destino = Fazenda::create(['nome' => 'Fazenda Destino', 'titular_id' => $titular->id])->id;
        Papel::create(['usuario_id' => $this->jose, 'fazenda_id' => $destino, 'papel' => 'dono']);
        $vaca = $this->vaca(3205.0);
        Animal::where('id', $vaca->id)->update(['data_entrada' => '2026-12-09']);

        $feita = app(TransferenciaFazendaService::class)->transferir($this->jose, $this->fazenda, $destino, [$vaca->id], $this->chave('transf'));

        $this->assertFalse($feita['reenvio_detectado']);
        $this->assertSame('transferido', $vaca->fresh()->status);
    }

    // ---- o fato com data depois do dia da saída ---------------------------------

    #[DataProvider('osFatosEAsSaidas')]
    public function test_a_saida_antes_de_um_fato_ja_lancado_e_recusada_sem_efeito(string $lugar, string $frase, string $porQue): void
    {
        $vaca = $this->vaca(2750.0 + strlen($lugar));
        $this->fato($lugar, $vaca, self::FATO);

        $this->recusaSaida($porQue, [$vaca], self::SAIDA, sprintf($frase, $vaca->id));
    }

    /** @return array<string, array{string, string, string}> o fato que se desfaz (pacote 2b, DE21) e tabela dele, com cada saída */
    public static function osFatosDesfeitosEAsSaidas(): array
    {
        $casos = [];
        foreach ([
            'cio' => ['cio', 'marcacao_cio', 'marcacoes_cio'], 'prenhez' => ['prenhez', 'confirmacao_prenhez', 'confirmacoes_prenhez'],
            'leite' => ['leite', 'producao_leiteira', 'producoes_leiteiras'], 'começo do protocolo' => ['protocolo', 'protocolo_reprodutivo', 'protocolos_reprodutivos'],
            'etapa feita' => ['etapa', 'protocolo_reprodutivo', 'protocolos_reprodutivos'],
        ] as $nome => $dados) {
            $casos["{$nome} desfeito / venda"] = [...$dados, 'venda'];
            $casos["{$nome} desfeito / morte"] = [...$dados, 'morte'];
        }

        return $casos;
    }

    /** DE21 (INV-072): o fato desfeito deixa de limitar a data da saída. O controle é o mesmo fato sem o desfazer: recusa. */
    #[DataProvider('osFatosDesfeitosEAsSaidas')]
    public function test_o_fato_desfeito_nao_limita_a_data_da_saida(string $lugar, string $tipo, string $tabela, string $porQue): void
    {
        $controle = $this->vaca(2810.0 + strlen($lugar));
        $this->fato($lugar, $controle, self::FATO);
        try {
            $this->sair([$controle], $porQue, self::SAIDA);
            $this->fail('o fato sem desfazer devia limitar a data');
        } catch (DomainException $e) {
            $this->assertStringContainsString('A data não pode ser antes disso.', $e->getMessage());
        }

        $vaca = $this->vaca(3190.0 + strlen($lugar));
        $this->fato($lugar, $vaca, self::FATO);
        Desfazer::create([
            'fazenda_id' => $this->fazenda, 'tipo' => $tipo, 'registro_id' => (int) DB::table($tabela)->max('id'), 'ocorrencia' => 1,
            'usuario_id' => $this->jose, 'chave_idempotencia' => $this->chave('desfeito'),
        ]);

        $this->sair([$vaca], $porQue, self::SAIDA);

        $this->assertNotSame('ativo', $vaca->fresh()->status);
    }

    /** DE21, achado de passagem: o rufião do cio recebe a frase do rufião, e não a da vaca. */
    public function test_a_saida_do_rufiao_antes_do_cio_diz_que_foi_o_rufiao(): void
    {
        $vaca = $this->vaca(3290.0);
        $rufiao = $this->rufiao();
        app(MarcacaoCioService::class)->registrar($this->jose, $this->fazenda, $vaca->id, $rufiao->id, self::FATO.' 06:00:00', $this->chave('cio'));

        $this->recusaSaida('venda', [$rufiao], self::SAIDA, "O touro nº {$rufiao->id} foi o rufião de um cio em 08/12/2026. A data não pode ser antes disso.");
    }

    #[DataProvider('osFatosEAsSaidas')]
    public function test_a_saida_no_mesmo_dia_do_fato_passa(string $lugar, string $frase, string $porQue): void
    {
        $vaca = $this->vaca(3105.0 + strlen($lugar));
        $this->fato($lugar, $vaca, self::SAIDA);

        $this->sair([$vaca], $porQue, self::SAIDA);

        $this->assertSame($porQue === 'venda' ? 'vendido' : 'morto', $vaca->fresh()->status);
    }

    #[DataProvider('osFatosEAsSaidas')]
    public function test_a_saida_depois_do_fato_passa(string $lugar, string $frase, string $porQue): void
    {
        $vaca = $this->vaca(2890.0 + strlen($lugar));
        $this->fato($lugar, $vaca, '2026-12-02');

        $this->sair([$vaca], $porQue, self::SAIDA);

        $this->assertSame($porQue === 'venda' ? 'vendido' : 'morto', $vaca->fresh()->status);
    }

    public function test_a_saida_de_varios_recusa_pelo_animal_com_fato_e_nenhum_sai(): void
    {
        $limpa = $this->vaca(2210.0);
        $comPesagem = $this->vaca(2655.0);
        $this->fato('pesagem', $comPesagem, self::FATO);

        $this->recusaSaida('venda', [$limpa, $comPesagem], self::SAIDA, "A vaca nº {$comPesagem->id} foi pesada em 08/12/2026. A data não pode ser antes disso.");
        $this->recusaSaida('morte', [$limpa, $comPesagem], self::SAIDA, "A vaca nº {$comPesagem->id} foi pesada em 08/12/2026. A data não pode ser antes disso.");
    }

    public function test_o_fato_de_outro_animal_nao_segura_a_saida(): void
    {
        $vendida = $this->vaca(2330.0);
        $outra = $this->vaca(2470.0);
        $this->fato('pesagem', $outra, self::FATO);

        $this->sair([$vendida], 'venda', self::SAIDA);

        $this->assertSame('vendido', $vendida->fresh()->status);
    }

    public function test_o_fato_desfeito_nao_segura_a_saida(): void
    {
        $vaca = $this->vaca(2995.0);
        $evento = app(EventoSaudeService::class)->registrar(
            $this->jose, $this->fazenda, [$vaca->id], $this->insumo, 4.25, 'Vacina aftosa', self::FATO.' 08:00:00', $this->chave('saude')
        )['evento'];
        app(DesfazerEventoSaudeService::class)->desfazer($this->jose, $this->fazenda, $evento->id, $this->chave('desfaz'));

        $this->sair([$vaca], 'venda', self::SAIDA);

        $this->assertSame('vendido', $vaca->fresh()->status);
    }

    public function test_o_movimento_desfeito_nao_segura_a_saida(): void
    {
        $vaca = $this->vaca(2585.0);
        $movimento = $this->mover($vaca, self::FATO);
        app(MovimentoPastagemService::class)->desfazer($this->jose, $this->fazenda, $movimento->id, $this->chave('desfaz-mov'));

        $this->sair([$vaca], 'morte', self::SAIDA);

        $this->assertSame('morto', $vaca->fresh()->status);
    }

    // ---- o movimento de pastagem -------------------------------------------------

    public function test_o_movimento_antes_da_chegada_e_recusado_com_a_frase_da_fd2(): void
    {
        $novilha = $this->novilhaComprada(3340.0);
        $chave = $this->chave('mov');

        try {
            app(MovimentoPastagemService::class)->mover($this->jose, $this->fazenda, [
                'data' => '2026-12-01', 'chave_idempotencia' => $chave,
                'selecao' => ['tipo' => 'animais', 'animal_ids' => [$novilha->id]], 'destinos' => [['piquete_id' => $this->piquete()]],
            ]);
            $this->fail('O movimento devia ter sido recusado.');
        } catch (DomainException $e) {
            $this->assertSame("A novilha nº {$novilha->id} chegou à fazenda em 03/12/2026. A data não pode ser antes disso.", $e->getMessage());
        }

        $this->assertSame(0, MovimentoPastagem::count());
        $this->assertNull($novilha->fresh()->piquete_id);
    }

    public function test_o_movimento_no_dia_da_chegada_passa(): void
    {
        $novilha = $this->novilhaComprada(2810.0);

        $movimento = $this->mover($novilha, '2026-12-03');

        $this->assertSame($movimento->id, MovimentoPastagem::sole()->id);
        $this->assertNotNull($novilha->fresh()->piquete_id);
    }
}
