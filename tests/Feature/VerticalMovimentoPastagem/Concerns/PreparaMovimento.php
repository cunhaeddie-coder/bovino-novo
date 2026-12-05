<?php

namespace Tests\Feature\VerticalMovimentoPastagem\Concerns;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\Kyc;
use App\Models\Lote;
use App\Models\Papel;
use App\Models\Piquete;
use App\Models\Titular;
use App\Models\Usuario;
use App\Services\AuthService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Preparo comum dos testes do movimento da pastagem (DAp7, PG04).
 *
 * O "hoje" de todos os testes é 05/12/2026. O lugar do animal, o movimento e
 * as tabelas do movimento são lidos do banco com `DB::table`, pelos nomes da
 * DAp3 (`animais.piquete_id`, `movimentos_pastagem`, `movimento_pastagem_destinos`,
 * `movimento_pastagem_animais`).
 */
trait PreparaMovimento
{
    private int $fazenda;

    private int $dono;

    private string $token;

    private function prepararFazenda(string $nome = 'Fazenda Boa Esperança', string $email = 'marcos@boaesperanca.com'): void
    {
        Carbon::setTestNow('2026-12-05 10:00:00');
        [$this->fazenda, $this->dono, $this->token] = $this->fazendaComDono($nome, $email);
    }

    /** @return array{0:int,1:int,2:string} fazenda, usuário, token */
    private function fazendaComDono(string $nome, string $email): array
    {
        $titular = Titular::create(['documento' => uniqid('doc'), 'tipo_documento' => 'cpf']);
        Kyc::create(['titular_id' => $titular->id, 'status' => 'aprovado', 'verificado_em' => now()]);
        $fazenda = Fazenda::create(['nome' => $nome, 'estado' => 'MT', 'titular_id' => $titular->id])->id;
        $usuario = app(AuthService::class)->registrar('Dono '.$nome, $email, null, 'senha123');
        Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $fazenda, 'papel' => 'dono']);
        $token = Usuario::where('email', $email)->firstOrFail()->createToken('teste')->plainTextToken;

        return [$fazenda, $usuario->id, $token];
    }

    private function como(string $token): self
    {
        app('auth')->forgetGuards();

        return $this->withHeader('Authorization', "Bearer {$token}");
    }

    // ---- fixtures --------------------------------------------------------------

    private function animal(array $extra = [], ?int $fazenda = null): int
    {
        static $seq = 0;
        $seq++;

        return Animal::create(array_merge([
            'fazenda_id' => $fazenda ?? $this->fazenda, 'lote_id' => null, 'status' => 'ativo',
            'custo_aquisicao' => 1500 + $seq * 7, 'categoria' => 'adulto', 'sexo' => 'macho',
        ], $extra))->id;
    }

    /** @return int[] ids em ordem crescente */
    private function animais(int $quantidade, array $extra = [], ?int $fazenda = null): array
    {
        return array_map(fn () => $this->animal($extra, $fazenda), range(1, $quantidade));
    }

    /** @return array{0:int,1:int[]} lote, ids dos animais */
    private function loteCom(int $quantidade, string $nome = 'Garrotes', array $extra = [], ?int $fazenda = null): array
    {
        $fazenda ??= $this->fazenda;
        $lote = Lote::create(['fazenda_id' => $fazenda, 'nome' => $nome])->id;
        $ids = $this->animais($quantidade, array_merge(['lote_id' => $lote], $extra), $fazenda);

        return [$lote, $ids];
    }

    private function piquete(string $nome, ?int $prazo = 30, ?int $fazenda = null): int
    {
        return Piquete::create(['fazenda_id' => $fazenda ?? $this->fazenda, 'nome' => $nome, 'dias_descanso' => $prazo])->id;
    }

    /** Põe os animais no piquete sem passar pelo movimento (o lugar de antes). */
    private function noPiquete(array $animalIds, ?int $piquete): void
    {
        DB::table('animais')->whereIn('id', $animalIds)->update(['piquete_id' => $piquete]);
    }

    /** Arquiva ou reativa o piquete pela rota (o jeito que a pessoa faz). */
    private function arquivamento(int $piquete, string $acao, string $chave)
    {
        return $this->como($this->token)->postJson("/api/piquetes/{$piquete}/{$acao}", [
            'fazenda_id' => $this->fazenda, 'chave_idempotencia' => $chave,
        ]);
    }

    private function piqueteDe(int $animal): ?int
    {
        $valor = DB::table('animais')->where('id', $animal)->value('piquete_id');

        return $valor === null ? null : (int) $valor;
    }

    // ---- as chamadas -----------------------------------------------------------

    /** @param  array{tipo:string}  $selecao */
    private function corpo(array $selecao, array $destinos, ?string $data = null, ?string $chave = null, array $extra = [], ?int $fazenda = null): array
    {
        return array_merge([
            'fazenda_id' => $fazenda ?? $this->fazenda,
            'data' => $data ?? '2026-12-05',
            'chave_idempotencia' => $chave ?? 'mov-'.uniqid(),
            'selecao' => $selecao,
            'destinos' => $destinos,
        ], $extra);
    }

    private function mover(array $selecao, array $destinos, ?string $data = null, ?string $chave = null, array $extra = [], ?string $token = null, ?int $fazenda = null)
    {
        return $this->como($token ?? $this->token)->postJson('/api/pastagem/movimentos', $this->corpo($selecao, $destinos, $data, $chave, $extra, $fazenda));
    }

    private function previa(array $selecao, array $destinos, ?string $data = null, ?string $chave = null, array $extra = [], ?string $token = null, ?int $fazenda = null)
    {
        return $this->como($token ?? $this->token)->postJson('/api/pastagem/movimentos/previa', $this->corpo($selecao, $destinos, $data, $chave, $extra, $fazenda));
    }

    private function desfazer(int $movimento, string $chave, ?string $token = null, ?int $fazenda = null)
    {
        return $this->como($token ?? $this->token)->postJson("/api/pastagem/movimentos/{$movimento}/desfazer", [
            'fazenda_id' => $fazenda ?? $this->fazenda, 'chave_idempotencia' => $chave,
        ]);
    }

    private function selecaoLote(int $lote, ?int $dePiquete = null, bool $deSemPiquete = false): array
    {
        return ['tipo' => 'lote', 'lote_id' => $lote, 'de_piquete_id' => $dePiquete, 'de_sem_piquete' => $deSemPiquete];
    }

    private function selecaoAnimais(array $ids): array
    {
        return ['tipo' => 'animais', 'animal_ids' => array_values($ids)];
    }

    /** Move o lote inteiro para um piquete e confere o 201. Devolve o id do movimento. */
    private function moverLoteEm(int $lote, int $piquete, string $data, ?int $dePiquete = null): int
    {
        $r = $this->mover($this->selecaoLote($lote, $dePiquete), [['piquete_id' => $piquete]], $data)->assertCreated();

        return (int) $r->json('movimento.id');
    }

    private function moverAnimaisEm(array $ids, int $piquete, string $data): int
    {
        $r = $this->mover($this->selecaoAnimais($ids), [['piquete_id' => $piquete]], $data)->assertCreated();

        return (int) $r->json('movimento.id');
    }

    /** Confere o 422 e a frase exata da mensagem (a da DAp7). */
    private function assertRecusa($resposta, string $frase): void
    {
        $resposta->assertStatus(422);
        $this->assertSame($frase, $resposta->json('mensagem'));
    }

    /** Linha das configurações da fazenda (a conta das categorias e a estação), gravada direto. */
    private function configurarFazenda(array $campos): void
    {
        DB::table('configuracoes_fazenda')->updateOrInsert(
            ['fazenda_id' => $this->fazenda],
            $campos + ['created_at' => now(), 'updated_at' => now()]
        );
    }

    /** Põe a situação à mão direto no piquete (o estado de antes). */
    private function situacaoAMao(int $piquete, string $codigo, string $desde): void
    {
        DB::table('piquetes')->where('id', $piquete)->update(['situacao_manual' => $codigo, 'situacao_manual_desde' => $desde]);
    }

    /** @return array<int,object> as linhas do histórico do piquete de um tipo, em ordem, com `alteracoes` já decodificado */
    private function historicoDoPiquete(int $piquete, string $tipo): array
    {
        return DB::table('piquete_historico')->where('piquete_id', $piquete)->where('tipo', $tipo)->orderBy('id')->get()
            ->map(function ($linha) {
                $linha->alteracoes = json_decode($linha->alteracoes, true);

                return $linha;
            })->all();
    }

    // ---- o que ficou gravado -----------------------------------------------------

    private function dia(mixed $valor): ?string
    {
        return $valor === null ? null : Carbon::parse($valor)->toDateString();
    }

    private function totalDeMovimentos(): int
    {
        return DB::table('movimentos_pastagem')->count();
    }

    /** @return array<int,int|null> animal_id => piquete_origem_id, por animal */
    private function origensDo(int $movimento): array
    {
        $linhas = DB::table('movimento_pastagem_animais')->where('movimento_id', $movimento)->orderBy('animal_id')->get();

        return $linhas->mapWithKeys(fn ($l) => [(int) $l->animal_id => $l->piquete_origem_id === null ? null : (int) $l->piquete_origem_id])->all();
    }

    /** @return int[] ids dos animais que o movimento levou para o piquete, em ordem */
    private function animaisLevadosPara(int $movimento, int $piquete): array
    {
        return DB::table('movimento_pastagem_animais as a')
            ->join('movimento_pastagem_destinos as d', 'd.id', '=', 'a.destino_id')
            ->where('a.movimento_id', $movimento)->where('d.piquete_id', $piquete)
            ->orderBy('a.animal_id')->pluck('a.animal_id')->map(fn ($id) => (int) $id)->all();
    }

    private function destinoDo(int $movimento, int $piquete): ?object
    {
        return DB::table('movimento_pastagem_destinos')->where('movimento_id', $movimento)->where('piquete_id', $piquete)->first();
    }

    private function eventos(string $tipo): int
    {
        return DB::table('eventos_dominio')->where('fazenda_id', $this->fazenda)->where('tipo', $tipo)->count();
    }
}
