<?php

namespace Tests\Feature\Jornadas;

use App\Exceptions\FazendaNaoEncontrada;
use App\Mail\ContratacaoDesfeita;
use App\Mail\Convite;
use App\Mail\MotoristaAprovado;
use App\Mail\MotoristaContratado;
use App\Mail\NovoLanceNoFrete;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Jornadas\Apoio\Efeitos;
use Tests\Feature\Jornadas\Apoio\MontaElenco;
use Tests\TestCase;

/**
 * J4c (DE20), a equipe de campo e o frete: do banco vazio, Ana (dona) convida José como vaqueiro e Bruno trabalha como gerente; José manda o que viu no curral
 * pela tela de campo (a pesagem e as ocorrências, com fotos), Bruno e Ana validam; Ana tira José; Marcos se cadastra como motorista, é aprovado pelo comando, dá
 * lances no frete de Ana e é contratado. Só caminhos de uso: as pessoas e a fazenda nascem como em `MontaElenco`, e tudo o mais é rota HTTP com a sessão do
 * login. Cada passo confere TODAS as tabelas, os eventos de domínio, os e-mails e as fotos guardadas (`Efeitos`); valores, pesos e nomes diferentes em tudo (R3).
 *
 * O elenco: Ana Ribeiro (dona, CPF 529.982.247-25), "Fazenda Boa Esperança" (MS); Bruno Costa (gerente); José Pereira (vaqueiro); Marcos Lima (motorista, sem
 * fazenda). O rebanho existente (3 vacas de R$ 4.280,00, 2 novilhas de R$ 3.140,00 e 1 touro de R$ 6.350,00) nasce pelo patrimônio inicial. O "hoje" é
 * 14/12/2026 (`Carbon::setTestNow`); os `Mail::fake` e `Storage::fake('campo')` guardam e-mails e fotos.
 *
 * Diferenças entre a DE20 e o código (o teste segue o código e diz aqui):
 *  - Passo 7: "Ana tira José" é a rota da equipe (`/equipe/{papel}/tirar`). O "envio seguinte é recusado" é a recusa uniforme da fazenda, a mesma de quem nunca
 *    teve acesso (`Fazenda não encontrada.`), e vale para o envio novo e para o guardado no aparelho (a mesma chave, reenviada).
 *  - Passo 8: o cadastro do motorista usa a conta comum (cadastro, link do e-mail, login), a aprovação é o comando `motoristas:aprovar` (socorro da agência, DE15),
 *    e o e-mail "Seu cadastro de motorista foi aprovado" vai ao motorista.
 *  - Passo 9: o desfazer da contratação só vale com a conta do frete ainda não paga; o do primeiro frete, com a parcela paga, é recusado com o fato.
 *
 * Passo da DE20 (a frase) -> passo do teste e asserção:
 *
 * | Passo | Frase | Passo no teste | Asserção |
 * |---|---|---|---|
 * | 1 | Ana convida José como vaqueiro; ele aceita criando a senha | 1.1, 1.2 | +1 convite e `Convite` ao José; +1 usuário, +1 aceite, +1 papel `vaqueiro` concedido por Ana; `membro_entrou` |
 * | 2 | José lê `GET /api/campo/animais` (sem nenhum campo de valor) e recebe a recusa uniforme, sem efeito, em Vendas, Carteira, equipe e Painel | 2.1, 2.2 | a lista fechada de campos, nenhum valor; as 4 recusas com a frase de `Fazenda não encontrada.`, sem rastro |
 * | 3 | José envia uma pesagem de 3 animais (chave U1) e a envia de novo: um envio. Envia uma ocorrência com 2 fotos | 3.1 a 3.3 | +1 envio a validar e `envio_recebido`; o reenvio sem rastro; +1 envio, +2 fotos, os 2 arquivos guardados |
 * | 4 | Bruno valida a pesagem tirando um peso: uma sessão com 2 pesagens, de José e validada por Bruno | 4 | +1 sessão, +2 pesagens; `envio_validado`; `usuario_id` José e `validado_por` Bruno; o peso tirado fora |
 * | 5 | Ana lança a ocorrência como evento de saúde: o envio fica `lancado`, ligado ao evento | 5 | +1 evento de saúde, +1 consumo; `envio_lancado`; `fato_tipo` `evento_saude` com o id do evento |
 * | 6 | Outra ocorrência é juntada; outra é descartada com o motivo, que José vê | 6.1, 6.2 | `envio_juntado`; `envio_descartado`; a leitura de José com o motivo |
 * | 7 (19/12) | Bruno desfaz a pesagem validada, e o envio volta para "A validar" (rodada 2); valida de novo com mais um peso tirado | 7.1, 7.2 | `envio_reaberto`; a rodada 2; a segunda sessão com 1 pesagem e a chave `pesagem-2` |
 * | 7 (19/12) | Ana guarda um "cocho vazio" como relato do lote, e o relato aparece no histórico do lote | 7.3 | `envio_relato`; o relato no histórico do lote, com José e Ana |
 * | 7 (19/12) | O descarte do passo 6 volta para "A validar" e é descartado de novo | 7.4 | `envio_reaberto`, rodada 2, depois `envio_descartado` |
 * | 8 | Ana tira José. O envio seguinte é recusado; os antigos continuam com o nome dele | 8 | o papel encerrado; `membro_saiu`; a recusa uniforme no envio novo e no guardado; os envios antigos com `José Pereira` |
 * | 9 | Marcos se cadastra como motorista e é aprovado pelo comando (e-mail) | 9.1, 9.2 | +1 motorista pendente; o comando e o `MotoristaAprovado` ao Marcos |
 * | 9 | Ana pede o frete; Marcos o vê sem o nome da fazenda e dá o lance (e-mail à fazenda). Retira, dá outro | 9.3 a 9.5 | +1 pedido; a leitura do motorista sem nome, documento nem telefone da fazenda; `NovoLanceNoFrete` à Ana; o lance retirado e o novo |
 * | 9 | Ana contrata (e-mail com os dados da fazenda). Cancelar depois disso é recusado | 9.6, 9.7 | a conta a pagar e a comissão; `MotoristaContratado` ao Marcos; o cancelar recusado com a frase da API |
 * | 10 | Ana pede um segundo frete, contrata o lance de Marcos e desfaz a contratação antes de pagar: o pedido, a parcela e a comissão ficam cancelados, e Marcos recebe o e-mail | 10.1 a 10.3 | `ordem_frete_contratacao_desfeita`; `ContratacaoDesfeita` ao Marcos; a parcela e a comissão com `cancelada_em` |
 * | 10 | Ana paga a parcela do primeiro frete, e o desfazer dele é recusado com o fato; cada passo deixa o evento com quem fez | 10.4, 10.5 | `forma_pagamento_liquidada`; a frase da recusa, sem rastro; o autor de cada evento |
 */
class J4cCampoEFreteTest extends TestCase
{
    use MontaElenco;
    use RefreshDatabase;

    private const ANA = 'ana.ribeiro@boaesperanca.test';

    private const BRUNO = 'bruno.costa@boaesperanca.test';

    private const JOSE = 'jose.pereira@boaesperanca.test';

    private const MARCOS = 'marcos.lima@fretesdoplanalto.test';

    private function d(mixed $v): string
    {
        return number_format((float) $v, 2, '.', '');
    }

    private function autorDoEvento(string $tipo): int
    {
        return (int) DB::table('eventos_dominio')->where('tipo', $tipo)->orderByDesc('id')->value('usuario_id');
    }

    /** @param  TestResponse  $resposta */
    private function recusaDeFazenda($resposta, string $quem = ''): void
    {
        $resposta->assertStatus(422);
        $this->assertSame(['mensagem' => FazendaNaoEncontrada::MENSAGEM, 'codigo' => FazendaNaoEncontrada::CODIGO], $resposta->json(), $quem);
    }

    private function foto(string $nome): UploadedFile
    {
        return UploadedFile::fake()->image($nome, 120, 90)->size(40);
    }

    public function test_j4c_do_banco_vazio_ate_o_campo_e_o_frete(): void
    {
        Carbon::setTestNow('2026-12-14 09:00:00');
        Storage::fake('campo');
        Efeitos::guardandoArquivosEm('campo');

        try {
            $this->jornada();
        } finally {
            Efeitos::semArquivos();
        }
    }

    private function jornada(): void
    {
        // ---- 0 o banco está vazio e o elenco: Ana, dona; Bruno, gerente; José, vaqueiro; o rebanho existente ------------
        foreach (['usuarios', 'fazendas', 'animais', 'envios_campo', 'envio_fotos', 'sessoes_pesagem', 'eventos_dominio', 'motoristas', 'ordens_frete', 'propostas_frete', 'comissoes_plataforma', 'formas_pagamento'] as $tabela) {
            $this->assertSame(0, DB::table($tabela)->count(), "{$tabela} deve começar vazia");
        }
        $this->elencoDoProdutor('Ana Ribeiro', self::ANA, 'Fazenda Boa Esperança', 'MS', '52998224725', 'feminino');
        $boa = $this->fazendaId;
        $ana = $this->donoId;
        $sessaoAna = $this->sessaoAtual();
        $bruno = $this->convidarEAceitar($boa, 'Bruno Costa', self::BRUNO, 'gerente');
        $sessaoBruno = $this->sessaoAtual();
        $this->usarSessao($sessaoAna);
        $this->acao('/api/patrimonio-inicial', [
            'data_referencia' => '2026-03-01', 'chave_idempotencia' => 'j4c-rebanho',
            'grupos' => [
                ['quantidade' => 3, 'sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Nelore', 'valor_por_cabeca' => '4280.00'],
                ['quantidade' => 2, 'sexo' => 'femea', 'categoria' => 'jovem', 'raca' => 'Nelore', 'valor_por_cabeca' => '3140.00'],
                ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'adulto', 'raca' => 'Brahman', 'valor_por_cabeca' => '6350.00'],
            ],
        ])->assertCreated();
        [$vacaA, $vacaB, $vacaC, $novilhaA, $novilhaB, $touro] = DB::table('animais')->orderBy('id')->pluck('id')->map(fn ($i) => (int) $i)->all();
        $this->acao('/api/lotes', ['nome' => 'Novilhas', 'animal_ids' => [$novilhaA, $novilhaB], 'chave_idempotencia' => 'j4c-lote'])->assertCreated();
        $lote = (int) DB::table('lotes')->where('nome', 'Novilhas')->value('id');
        $this->acao('/api/piquetes', ['nome' => 'Piquete Sede', 'dias_descanso' => 30, 'chave_idempotencia' => 'j4c-piquete'])->assertCreated();

        // ---- 1 Ana convida José como vaqueiro; ele aceita criando a senha ----------------------------------------------------------
        Efeitos::de(fn () => $this->chamar('POST', "/api/fazendas/{$boa}/convites", [
            'nome' => 'José Pereira', 'email' => self::JOSE, 'papel' => 'vaqueiro', 'chave_idempotencia' => 'j4c-convite-jose',
        ])->assertCreated()->assertJsonPath('email_enviado', true))
            ->exatamente(['convites' => 1], ['convite_enviado'], '1.1 Ana convida José como vaqueiro', [], ['Convite > '.self::JOSE], []);
        $this->usarSessao([]);
        $aceite = Efeitos::de(fn () => $this->chamar('POST', '/api/convites/aceitar-criando-conta', [
            'token' => $this->tokenDoEmail(Convite::class, self::JOSE), 'nome' => 'José Pereira', 'genero' => 'masculino', 'senha' => self::SENHA, 'senha_confirmacao' => self::SENHA,
            'termos_versao' => config('bovino.termos.versao'),
        ])->assertCreated());
        $aceite->exatamente(['aceites_termos' => 1, 'papeis' => 1, 'usuarios' => 1], ['membro_entrou'], '1.2 José aceita criando a senha', ['conta_criada', 'termos_aceitos', 'email_confirmado'], [], []);
        $jose = (int) DB::table('usuarios')->where('email', self::JOSE)->value('id');
        $papelDeJose = DB::table('papeis')->where('usuario_id', $jose)->sole();
        $this->assertSame([$boa, 'vaqueiro', $ana], [(int) $papelDeJose->fazenda_id, $papelDeJose->papel, (int) $papelDeJose->concedido_por_id]);
        $this->assertSame($jose, $this->autorDoEvento('membro_entrou'));
        $this->usarSessao($this->sessaoDe($aceite->retorno));
        $sessaoJose = $this->sessaoAtual();

        // ---- 2 José lê os animais, sem nenhum valor, e recebe a recusa uniforme no que é de quem opera -----------------------------
        $leitura = Efeitos::de(fn () => $this->ler('/api/campo/animais')->assertOk());
        $leitura->nadaNovo('2.1 José lê a lista de animais do campo');
        $campo = $leitura->retorno->json();
        $this->assertCount(6, $campo['animais']);
        foreach ($campo['animais'] as $animal) {
            $chaves = array_keys($animal);
            sort($chaves);
            $this->assertSame(['categoria', 'id', 'identificacao', 'lote', 'nome', 'piquete', 'raca', 'sexo', 'ultimo_peso'], $chaves, 'a lista fechada dos campos');
        }
        $this->assertDoesNotMatchRegularExpression('/custo|valor|preco|preço|4280|3140|6350/u', $leitura->retorno->getContent(), 'nenhum valor em dinheiro na lista do campo');
        $this->assertSame([['id' => $lote, 'nome' => 'Novilhas', 'animais' => 2]], $campo['lotes']);
        $recusas = Efeitos::de(fn () => [
            'Vendas' => $this->ler('/api/vendas'),
            'Carteira (pagos e recebidos)' => $this->ler('/api/pagos-e-recebidos'),
            'equipe' => $this->chamar('GET', "/api/fazendas/{$boa}/equipe"),
            'Painel' => $this->ler('/api/painel'),
            'A validar' => $this->ler('/api/validar'),
        ]);
        $recusas->nadaNovo('2.2 as recusas a José');
        foreach ($recusas->retorno as $onde => $resposta) {
            $this->recusaDeFazenda($resposta, "José em {$onde}");
        }

        // ---- 3 José envia uma pesagem de 3 animais e a envia de novo; depois uma ocorrência com 2 fotos --------------------------------
        $pesagem = fn () => $this->chamar('POST', '/api/campo/envios', [
            'fazenda_id' => $boa, 'tipo' => 'pesagem', 'chave_idempotencia' => 'j4c-u1', 'dia' => '2026-12-13', 'terminado_em' => '2026-12-13 07:15:00',
            'pesagens' => [['animal_id' => $novilhaA, 'peso' => 312.5], ['animal_id' => $novilhaB, 'peso' => 287.25], ['animal_id' => $touro, 'peso' => 641.75]],
        ]);
        $enviada = Efeitos::de(fn () => $pesagem()->assertCreated()->assertJsonPath('reenvio_detectado', false)->assertJsonPath('envio.situacao', 'a_validar'));
        $enviada->exatamente(['envios_campo' => 1], ['envio_recebido'], '3.1 a pesagem de 3 animais', [], [], []);
        $envioPesagem = (int) DB::table('envios_campo')->where('chave_idempotencia', 'j4c-u1')->value('id');
        $this->assertSame($jose, $this->autorDoEvento('envio_recebido'), 'o autor do envio é José');
        Efeitos::de(fn () => $pesagem()->assertOk()->assertJsonPath('reenvio_detectado', true))->nadaNovo('3.2 o reenvio vale um só');
        $this->assertSame(1, DB::table('envios_campo')->count());
        $ocorrencia = fn (string $chave, array $troca = [], array $fotos = []) => $this->chamarComArquivos('/api/campo/envios', $troca + [
            'fazenda_id' => $boa, 'tipo' => 'ocorrencia', 'chave_idempotencia' => $chave, 'dia' => '2026-12-13', 'terminado_em' => '2026-12-13 17:05:00',
            'alvo_tipo' => 'outro', 'texto' => 'A cerca do pasto da sede caiu', 'fotos' => $fotos,
        ]);
        $cerca = Efeitos::de(fn () => $ocorrencia('j4c-u2', [], [$this->foto('cerca-1.jpg'), $this->foto('cerca-2.jpg')])->assertCreated());
        $envioCerca = (int) DB::table('envios_campo')->where('chave_idempotencia', 'j4c-u2')->value('id');
        $cerca->exatamente(['envio_fotos' => 2, 'envios_campo' => 1], ['envio_recebido'], '3.3 a ocorrência com 2 fotos', [], [], ["campo:{$boa}/{$envioCerca}/1.jpg", "campo:{$boa}/{$envioCerca}/2.jpg"]);
        $this->assertSame(2, DB::table('envio_fotos')->where('envio_id', $envioCerca)->count());
        // As outras ocorrências do dia: o animal mancando, a cerca de novo, o boi na estrada e o cocho vazio do lote.
        Efeitos::de(fn () => $ocorrencia('j4c-u3', ['alvo_tipo' => 'animal', 'alvo_id' => $vacaA, 'texto' => 'A vaca está mancando da pata de trás'])->assertCreated())
            ->exatamente(['envios_campo' => 1], ['envio_recebido'], '3.4 o animal mancando', [], [], []);
        Efeitos::de(fn () => $ocorrencia('j4c-u4', ['texto' => 'A cerca do pasto da sede, caída de novo'])->assertCreated())
            ->exatamente(['envios_campo' => 1], ['envio_recebido'], '3.5 a cerca de novo', [], [], []);
        Efeitos::de(fn () => $ocorrencia('j4c-u5', ['texto' => 'Boi solto na estrada'])->assertCreated())
            ->exatamente(['envios_campo' => 1], ['envio_recebido'], '3.6 o boi na estrada', [], [], []);
        Efeitos::de(fn () => $ocorrencia('j4c-u6', ['alvo_tipo' => 'lote', 'alvo_id' => $lote, 'texto' => 'Cocho vazio'])->assertCreated())
            ->exatamente(['envios_campo' => 1], ['envio_recebido'], '3.7 o cocho do lote vazio', [], [], []);
        [$envioMancando, $envioCercaDeNovo, $envioBoi, $envioCocho] = array_map(fn ($c) => (int) DB::table('envios_campo')->where('chave_idempotencia', $c)->value('id'), ['j4c-u3', 'j4c-u4', 'j4c-u5', 'j4c-u6']);
        $meus = $this->ler('/api/campo/envios')->assertOk()->json('envios');
        $this->assertCount(6, $meus, 'José vê só os envios dele');
        $this->assertSame(['a_validar'], array_values(array_unique(array_column($meus, 'situacao'))));

        // ---- 4 Bruno valida a pesagem tirando um peso ---------------------------------------------------------------------------------
        $this->usarSessao($sessaoBruno);
        $validada = Efeitos::de(fn () => $this->chamar('POST', "/api/validar/{$envioPesagem}/validar", ['fazenda_id' => $boa, 'tirar' => [$touro]])->assertOk()->assertJsonPath('envio.situacao', 'validado'));
        $validada->exatamente(['pesagens' => 2, 'sessoes_pesagem' => 1], ['pesagem_registrada', 'pesagem_registrada', 'envio_validado'], '4 Bruno valida a pesagem tirando o peso do touro', [], [], []);
        $sessao = DB::table('sessoes_pesagem')->sole();
        $this->assertSame([$jose, $bruno, 'curral', "envio-{$envioPesagem}:pesagem-1"], [(int) $sessao->usuario_id, (int) $sessao->validado_por, $sessao->modo, $sessao->chave_idempotencia], 'a sessão é de José e foi validada por Bruno');
        $this->assertSame([$novilhaA, $novilhaB], DB::table('pesagens')->orderBy('animal_id')->pluck('animal_id')->map(fn ($i) => (int) $i)->all(), 'o peso do touro ficou fora');
        $this->assertSame(['312.50', '287.25'], DB::table('pesagens')->orderBy('animal_id')->pluck('peso')->map(fn ($v) => $this->d($v))->all());
        $this->assertSame($bruno, $this->autorDoEvento('envio_validado'));
        $this->assertSame([$touro], $validada->retorno->json('envio.tirados'));
        $sessaoDaPesagem = $this->ultimaSessaoDePesagem();

        // ---- 5 Ana lança a ocorrência do animal como evento de saúde ------------------------------------------------------------------
        $this->usarSessao($sessaoAna);
        $this->acao('/api/fornecedores', ['nome' => 'Casa Agropecuária Planalto', 'chave_idempotencia' => 'j4c-forn'])->assertCreated();
        $fornecedor = (int) DB::table('fornecedores')->value('id');
        $this->acao('/api/compras-insumo', [
            'fornecedor_id' => $fornecedor, 'data_compra' => '2026-12-10 10:00:00', 'chave_idempotencia' => 'j4c-vacina',
            'itens' => [['insumo_novo' => ['nome' => 'Vermífugo', 'unidade' => 'dose'], 'quantidade' => 40, 'valor_unitario' => 7.35]],
        ])->assertCreated();
        $vermifugo = (int) DB::table('insumos')->value('id');
        $saude = Efeitos::de(fn () => $this->acao('/api/eventos-saude', [
            'animal_ids' => [$vacaA], 'insumo_id' => $vermifugo, 'quantidade' => 3, 'descricao' => 'Casco tratado e vermifugada', 'data_aplicacao' => '2026-12-14 08:00:00',
            'chave_idempotencia' => 'j4c-saude', 'envio_id' => $envioMancando,
        ])->assertCreated());
        $saude->exatamente(['consumos_insumo' => 1, 'eventos_saude' => 1], ['consumo_insumo_registrado', 'evento_saude_registrado', 'envio_lancado'], '5 Ana lança a ocorrência como evento de saúde', [], [], []);
        $eventoSaude = (int) DB::table('eventos_saude')->value('id');
        $linha = DB::table('envios_campo')->find($envioMancando);
        $this->assertSame(['lancado', 'evento_saude', $eventoSaude, $ana], [$linha->situacao, $linha->fato_tipo, (int) $linha->fato_id, (int) $linha->resolvido_por]);
        $this->assertSame($ana, $this->autorDoEvento('envio_lancado'));

        // ---- 6 outra ocorrência é juntada; outra é descartada com o motivo, que José vê --------------------------------------------------
        $this->usarSessao($sessaoBruno);
        $juntada = Efeitos::de(fn () => $this->chamar('POST', "/api/validar/{$envioCercaDeNovo}/juntar", ['fazenda_id' => $boa, 'destino_id' => $envioCerca])->assertOk()->assertJsonPath('envio.situacao', 'juntado'));
        $juntada->exatamente([], ['envio_juntado'], '6.1 a cerca de novo é juntada à primeira', [], [], []);
        $this->assertSame($envioCerca, (int) DB::table('envios_campo')->where('id', $envioCercaDeNovo)->value('juntado_a_id'));
        $descartada = Efeitos::de(fn () => $this->chamar('POST', "/api/validar/{$envioBoi}/descartar", ['fazenda_id' => $boa, 'motivo' => 'O boi já foi recolhido pelo vizinho'])->assertOk()->assertJsonPath('envio.situacao', 'descartado'));
        $descartada->exatamente([], ['envio_descartado'], '6.2 o boi na estrada é descartado com o motivo', [], [], []);
        $this->assertSame($bruno, $this->autorDoEvento('envio_descartado'));
        $this->usarSessao($sessaoJose);
        $doBoi = collect($this->ler('/api/campo/envios')->assertOk()->json('envios'))->firstWhere('id', $envioBoi);
        $this->assertSame(['descartado', 'O boi já foi recolhido pelo vizinho'], [$doBoi['situacao'], $doBoi['motivo_descarte']], 'José vê o motivo do descarte');

        // ---- 7 (pacote 7, lacunas) a pesagem validada por engano volta para "A validar"; o relato; o descarte que volta --------------------
        $this->usarSessao($sessaoBruno);
        $desfeita = Efeitos::de(fn () => $this->desfazer('pesagens', $sessaoDaPesagem, 'j4c-desfaz-pesagem')->assertCreated());
        $desfeita->exatamente(['desfazeres' => 1], ['pesagem_desfeita', 'envio_reaberto'], '7.1 Bruno desfaz a pesagem validada', [], [], []);
        $reaberto = DB::table('envios_campo')->find($envioPesagem);
        $this->assertSame(['a_validar', 2, null, null], [$reaberto->situacao, (int) $reaberto->rodada, $reaberto->resolvido_por, $reaberto->fato_tipo], 'o envio volta para "A validar", na rodada 2');
        $this->assertSame($bruno, $this->autorDoEvento('envio_reaberto'));
        $revalidada = Efeitos::de(fn () => $this->chamar('POST', "/api/validar/{$envioPesagem}/validar", ['fazenda_id' => $boa, 'tirar' => [$touro, $novilhaB]])->assertOk());
        $revalidada->exatamente(['pesagens' => 1, 'sessoes_pesagem' => 1], ['pesagem_registrada', 'envio_validado'], '7.2 Bruno valida de novo, com mais um peso tirado', [], [], []);
        $this->assertSame("envio-{$envioPesagem}:pesagem-2", DB::table('sessoes_pesagem')->orderByDesc('id')->value('chave_idempotencia'), 'a nova rodada grava outra sessão');
        $this->assertSame([$novilhaA], DB::table('pesagens')->whereIn('sessao_pesagem_id', [$this->ultimaSessaoDePesagem()])->pluck('animal_id')->map(fn ($i) => (int) $i)->all());
        $this->usarSessao($sessaoAna);
        $relato = Efeitos::de(fn () => $this->chamar('POST', "/api/validar/{$envioCocho}/relato", ['fazenda_id' => $boa])->assertOk()->assertJsonPath('envio.situacao', 'relato'));
        $relato->exatamente([], ['envio_relato'], '7.3 Ana guarda o "cocho vazio" como relato do lote', [], [], []);
        $doLote = collect($this->ler("/api/lotes/{$lote}")->assertOk()->json('lote.historico'))->firstWhere('tipo', 'relato');
        $this->assertSame(['Cocho vazio', 'José Pereira', 'Ana Ribeiro'], [$doLote['texto'], $doLote['relato_de'], $doLote['guardado_por']], 'o relato aparece no histórico do lote');
        $voltou = Efeitos::de(fn () => $this->chamar('POST', "/api/validar/{$envioBoi}/voltar", ['fazenda_id' => $boa])->assertOk()->assertJsonPath('envio.situacao', 'a_validar'));
        $voltou->exatamente([], ['envio_reaberto'], '7.4 o descarte volta para "A validar"', [], [], []);
        $this->assertSame([null, 2], [DB::table('envios_campo')->where('id', $envioBoi)->value('motivo_descarte'), (int) DB::table('envios_campo')->where('id', $envioBoi)->value('rodada')]);
        Efeitos::de(fn () => $this->chamar('POST', "/api/validar/{$envioBoi}/descartar", ['fazenda_id' => $boa, 'motivo' => 'Foi engano: o boi é do vizinho'])->assertOk())
            ->exatamente([], ['envio_descartado'], '7.4 e é descartado de novo', [], [], []);

        // ---- 8 Ana tira José: o envio seguinte é recusado; os antigos continuam com o nome dele -------------------------------------------
        $tirado = Efeitos::de(fn () => $this->chamar('POST', "/api/fazendas/{$boa}/equipe/{$papelDeJose->id}/tirar")->assertOk());
        $tirado->exatamente([], ['membro_tirado'], '8.1 Ana tira José da equipe', [], [], []);
        $this->assertSame($ana, $this->autorDoEvento('membro_tirado'));
        $this->usarSessao($sessaoJose);
        $novoEnvio = Efeitos::de(fn () => $ocorrencia('j4c-u7', ['texto' => 'Poço sem água'])->assertStatus(422));
        $novoEnvio->nadaNovo('8.2 o envio seguinte de José é recusado');
        $this->recusaDeFazenda($novoEnvio->retorno, 'o envio novo');
        $guardado = Efeitos::de(fn () => $pesagem()->assertStatus(422));
        $guardado->nadaNovo('8.3 o envio guardado no aparelho de José também');
        $this->recusaDeFazenda($guardado->retorno, 'o envio guardado');
        $this->usarSessao($sessaoAna);
        $antigos = collect($this->ler('/api/validar', ['pilula' => 'resolvidos'])->assertOk()->json('envios'));
        $this->assertSame(['José Pereira'], $antigos->pluck('usuario.nome')->unique()->values()->all(), 'os envios antigos continuam com o nome dele');
        $this->assertSame($jose, (int) DB::table('envios_campo')->where('id', $envioPesagem)->value('usuario_id'));

        // ---- 9 Marcos se cadastra como motorista e é aprovado pelo comando; Ana pede o frete e ele dá o lance ----------------------------
        $dadosDoMotorista = ['documento' => '39053344705', 'cnh' => '04512398760', 'placa' => 'QRS4T56', 'telefone' => '(67) 99871-2345', 'cidade' => 'Campo Grande', 'uf' => 'MS'];
        $cadastro = Efeitos::de(fn () => $this->cadastrarMotorista('Marcos Lima', self::MARCOS, $dadosDoMotorista));
        $cadastro->exatamente(['aceites_termos' => 1, 'links_da_conta' => 1, 'motoristas' => 1, 'usuarios' => 1], [], '9.1 Marcos se cadastra como motorista', ['conta_criada', 'termos_aceitos', 'email_confirmado', 'motorista_cadastrado'], ['ConfirmeSeuEmail > '.self::MARCOS], []);
        $sessaoMarcos = $this->sessaoAtual();
        $aprovado = Efeitos::de(fn () => $this->aprovarMotoristaPeloComando(self::MARCOS));
        $aprovado->exatamente([], [], '9.2 a equipe aprova pelo comando', ['motorista_aprovado'], ['MotoristaAprovado > '.self::MARCOS], []);
        $this->usarSessao($sessaoAna);
        $pedidoDoFrete = fn (string $chave, int $cabecas, string $destino) => $this->acao('/api/ordens-frete', [
            'chave_idempotencia' => $chave, 'origem_cidade' => 'Corguinho', 'origem_uf' => 'MS', 'destino_cidade' => 'Campo Grande', 'destino_uf' => 'MS',
            'destino_nome' => $destino, 'cabecas' => $cabecas, 'sexo' => 'macho', 'categoria' => 'adulto', 'data_desejada' => '2026-12-22',
            'embarque' => 'Curral da MS-080, km 32', 'telefone_contato' => '(67) 99812-3456', 'observacao' => 'Embarque às 5h',
        ]);
        $pedido1 = Efeitos::de(fn () => $pedidoDoFrete('j4c-frete-1', 38, 'Frigorífico Pantanal')->assertCreated());
        $pedido1->exatamente(['ordens_frete' => 1], ['ordem_frete_solicitada'], '9.3 Ana pede o frete', [], [], []);
        $frete1 = (int) DB::table('ordens_frete')->value('id');
        $this->usarSessao($sessaoMarcos);
        $abertos = $this->chamar('GET', '/api/motorista/fretes-abertos')->assertOk();
        $this->assertSame([$frete1], array_column($abertos->json('fretes_abertos'), 'id'));
        $this->assertDoesNotMatchRegularExpression('/Boa Esperança|Ana Ribeiro|99812-3456|52998224725|Curral da MS-080/u', $abertos->getContent(), 'o motorista vê o frete sem o nome, o telefone nem o endereço da fazenda');
        $lance = fn (string $chave, float $valor) => $this->chamar('POST', "/api/motorista/fretes-abertos/{$frete1}/lances", ['valor' => $valor, 'chave_idempotencia' => $chave]);
        Efeitos::de(fn () => $lance('j4c-lance-1', 5480.00)->assertCreated())
            ->exatamente(['propostas_frete' => 1], ['lance_frete_dado'], '9.4 Marcos dá o lance de R$ 5.480,00', [], ['NovoLanceNoFrete > '.self::ANA], []);
        $lance1 = (int) DB::table('propostas_frete')->value('id');
        Efeitos::de(fn () => $this->chamar('POST', "/api/motorista/lances/{$lance1}/retirar")->assertOk())
            ->exatamente([], ['lance_frete_retirado'], '9.5 Marcos retira o lance', [], [], []);
        Efeitos::de(fn () => $lance('j4c-lance-2', 5320.50)->assertCreated())
            ->exatamente(['propostas_frete' => 1], ['lance_frete_dado'], '9.5 e dá outro, de R$ 5.320,50', [], ['NovoLanceNoFrete > '.self::ANA], []);
        $lance2 = (int) DB::table('propostas_frete')->orderByDesc('id')->value('id');
        $this->usarSessao($sessaoAna);
        $contratou = Efeitos::de(fn () => $this->chamar('POST', "/api/ordens-frete/{$frete1}/aceitar-proposta", ['proposta_id' => $lance2, 'vencimento' => '2026-12-28'])->assertOk());
        $contratou->exatamente(['comissoes_plataforma' => 1, 'formas_pagamento' => 1, 'obrigacoes_financeiras' => 1], ['ordem_frete_aceita'], '9.6 Ana contrata o lance de R$ 5.320,50', [], ['MotoristaContratado > '.self::MARCOS], []);
        $cancelar = Efeitos::de(fn () => $this->chamar('POST', "/api/ordens-frete/{$frete1}/cancelar", ['fazenda_id' => $boa])->assertStatus(422));
        $cancelar->nadaNovo('9.7 cancelar depois de contratar é recusado');
        $this->assertSame('Este pedido já tem motorista contratado e não se cancela. Se o frete não vai acontecer, use "Desfazer a contratação".', $cancelar->retorno->json('mensagem'));
        $this->assertSame('aceita', DB::table('ordens_frete')->where('id', $frete1)->value('status'));
        $this->assertSame($ana, $this->autorDoEvento('ordem_frete_aceita'));

        // ---- 10 o segundo frete é contratado e a contratação se desfaz; o primeiro, com a parcela paga, não ----------------------------
        Efeitos::de(fn () => $pedidoDoFrete('j4c-frete-2', 22, 'Frigorífico Rio Verde')->assertCreated())
            ->exatamente(['ordens_frete' => 1], ['ordem_frete_solicitada'], '10.1 Ana pede o segundo frete', [], [], []);
        $frete2 = (int) DB::table('ordens_frete')->orderByDesc('id')->value('id');
        $this->usarSessao($sessaoMarcos);
        Efeitos::de(fn () => $this->chamar('POST', "/api/motorista/fretes-abertos/{$frete2}/lances", ['valor' => 4870.25, 'chave_idempotencia' => 'j4c-lance-3'])->assertCreated())
            ->exatamente(['propostas_frete' => 1], ['lance_frete_dado'], '10.2 Marcos dá o lance de R$ 4.870,25', [], ['NovoLanceNoFrete > '.self::ANA], []);
        $lance3 = (int) DB::table('propostas_frete')->orderByDesc('id')->value('id');
        $this->usarSessao($sessaoAna);
        Efeitos::de(fn () => $this->chamar('POST', "/api/ordens-frete/{$frete2}/aceitar-proposta", ['proposta_id' => $lance3, 'vencimento' => '2026-12-30'])->assertOk())
            ->exatamente(['comissoes_plataforma' => 1, 'formas_pagamento' => 1, 'obrigacoes_financeiras' => 1], ['ordem_frete_aceita'], '10.3 Ana contrata o segundo frete', [], ['MotoristaContratado > '.self::MARCOS], []);
        $desfazer = fn (int $frete, string $chave) => $this->acao("/api/ordens-frete/{$frete}/desfazer-contratacao", ['chave_idempotencia' => $chave, 'motivo' => 'O caminhão do Marcos quebrou']);
        $desfeito = Efeitos::de(fn () => $desfazer($frete2, 'j4c-desfaz-frete-2')->assertCreated());
        $desfeito->exatamente(['desfazeres' => 1], ['ordem_frete_contratacao_desfeita'], '10.4 Ana desfaz a contratação do segundo frete', [], ['ContratacaoDesfeita > '.self::MARCOS], []);
        $this->assertSame('cancelada', DB::table('ordens_frete')->where('id', $frete2)->value('status'), 'o pedido fica "contratação desfeita"');
        $this->assertNotNull(DB::table('formas_pagamento')->where('nome', "Frete #{$frete2}")->value('cancelada_em'), 'a parcela do frete fica cancelada');
        $this->assertNotNull(DB::table('comissoes_plataforma')->where('ordem_frete_id', $frete2)->value('cancelada_em'), 'a comissão fica cancelada');
        $this->assertNull(DB::table('comissoes_plataforma')->where('ordem_frete_id', $frete1)->value('cancelada_em'));
        $this->assertSame($ana, $this->autorDoEvento('ordem_frete_contratacao_desfeita'));
        $parcela1 = (int) DB::table('formas_pagamento')->where('nome', "Frete #{$frete1}")->value('id');
        $this->assertEquals(5320.50, (float) DB::table('formas_pagamento')->where('id', $parcela1)->value('valor'));
        Efeitos::de(fn () => $this->chamar('POST', "/api/formas-pagamento/{$parcela1}/liquidar", ['pago_em' => '2026-12-14'])->assertOk())
            ->exatamente([], ['forma_pagamento_liquidada'], '10.5 Ana paga a parcela do primeiro frete', [], [], []);
        $this->assertSame($ana, $this->autorDoEvento('forma_pagamento_liquidada'));
        $recusa = Efeitos::de(fn () => $desfazer($frete1, 'j4c-desfaz-frete-1')->assertStatus(422));
        $recusa->nadaNovo('10.6 o desfazer do primeiro frete, com a parcela paga, é recusado');
        $this->assertSame('Não dá para desfazer: a conta deste frete foi paga em 14/12/2026. Desfaça o pagamento antes.', $recusa->retorno->json('mensagem'));
    }
}
