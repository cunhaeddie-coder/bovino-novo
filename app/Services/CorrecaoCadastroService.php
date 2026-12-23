<?php

namespace App\Services;

use App\Exceptions\FazendaNaoEncontrada;
use App\Models\Animal;
use App\Services\Concerns\AlteraCadastroDoAnimal;
use App\Services\Rebanho\InformarIdadeService;
use App\Support\GruposDeAnimais;
use App\Support\HojeDaFazenda;
use App\Support\Rebanho\DiaDoNascimento;
use App\Support\Rebanho\IdadeDoAnimal;
use App\Support\Rebanho\Identificacao;
use App\Support\Rebanho\IntervaloEntrePartos;
use App\Support\Rebanho\MaeDoParto;
use App\Support\RotuloDoAnimal;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * "Corrigir o cadastro" na ficha (E4-A2.09, RB6, desenho 9, LC2.27 a LC2.30): o sexo, a raça, a mãe e a identificação de um animal
 * que está no rebanho, cada correção na trilha do cadastro (`animal_cadastro_historico`) com o valor de antes, quem, quando e o
 * motivo, e o evento `cadastro_do_animal_corrigido` (INV-010). A correção não tem desfazer (corrige-se de novo) e não segura o
 * desfazer de nada (DE5).
 *
 *  - O corpo leva só os campos que mudam; o campo igual ao gravado não é correção (nada é gravado e a resposta diz `alterado: false`).
 *  - A categoria, a finalidade, o custo, o status, o nome e o lote não se corrigem aqui.
 *  - O sexo é recusado pelo primeiro fato que depende dele (a prenhez, o cio, o parto, as marcas de futuro touro e de rufião),
 *    pela data e na ordem fixa; a frase diz qual.
 *  - A mãe é fêmea da fazenda, não desfeita (vendida ou morta vale), nunca o próprio animal nem uma descendente dele.
 *  - A idade (`idade_hoje_meses`, DN1) é a de hoje, em meses: o nascido na fazenda não a recebe; grava também a informação de
 *    idade (origem `correcao`), e a trilha leva `idade_meses` com o antes (nulo sem idade) e o depois.
 *  - A identificação não se repete entre os animais ativos da fazenda (`Identificacao`); o UNIQUE do banco só pega o que escapar.
 *
 * Ordem das travas: o animal e a mãe, pela chave e em ordem de id; a fazenda por último, no evento.
 */
class CorrecaoCadastroService
{
    use AlteraCadastroDoAnimal;

    /** Os campos que se corrigem, na ordem em que a trilha os grava. */
    public const CAMPOS = ['sexo', 'raca', 'mae_id', 'identificacao'];

    public const MOTIVO_MAXIMO = 500;

    /**
     * @param  array<string, mixed>  $campos  só os que mudam (`mae_id` nulo tira a mãe; `identificacao` vazia vale nula)
     * @return array{reenvio_detectado: bool, alterado: bool}
     */
    public function corrigir(int $usuarioId, int $fazendaId, int $animalId, array $campos, ?string $motivo, string $chaveIdempotencia): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);
        $this->garantirChave($chaveIdempotencia);

        if ($this->daChave($fazendaId, $chaveIdempotencia, $animalId)) {
            return ['reenvio_detectado' => true, 'alterado' => true];
        }

        $pedido = $this->pedido($campos);
        $motivo = $this->motivoGravado($motivo);

        $hoje = HojeDaFazenda::de($fazendaId)->data();

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $animalId, $pedido, $motivo, $chaveIdempotencia, $hoje) {
                $maeId = $pedido['mae_id'] ?? null;
                $linhas = app(Travas::class)->animais(array_filter([$animalId, $maeId]))->keyBy('id');

                $linha = $linhas->get($animalId);
                if ($linha === null || (int) $linha->fazenda_id !== $fazendaId) {
                    // Animal de outra fazenda e animal que não existe dão a mesma resposta.
                    throw new FazendaNaoEncontrada;
                }
                if ($linha->status !== 'ativo') {
                    throw new DomainException("O nº {$linha->id} não está no rebanho.");
                }

                $antes = [];
                $depois = [];
                foreach (self::CAMPOS as $campo) {
                    if (array_key_exists($campo, $pedido) && $pedido[$campo] !== $this->atual($linha, $campo)) {
                        $antes[$campo] = $this->atual($linha, $campo);
                        $depois[$campo] = $pedido[$campo];
                    }
                }
                $idade = $pedido['idade_hoje_meses'] ?? null;
                if ($idade !== null) {
                    InformarIdadeService::recusarNascidos([$linha]);
                    $atual = IdadeDoAnimal::de([$animalId], $hoje)[$animalId]['meses'] ?? null;
                    if ($atual === $idade) {
                        $idade = null;
                    } else {
                        $antes['idade_meses'] = $atual;
                        $depois['idade_meses'] = $idade;
                    }
                }
                if ($depois === []) {
                    // Concorrente que ganhou a trava com a mesma chave: reenvio, não "nada mudou".
                    return ['reenvio_detectado' => $this->daChave($fazendaId, $chaveIdempotencia, $animalId), 'alterado' => false];
                }

                if (array_key_exists('sexo', $depois)) {
                    $this->conferirSexo($linha, $fazendaId);
                }
                if (array_key_exists('mae_id', $depois) && $depois['mae_id'] !== null) {
                    $this->conferirMae($linha, $linhas->get($depois['mae_id']), $fazendaId);
                }
                if (array_key_exists('identificacao', $depois) && $depois['identificacao'] !== null) {
                    Identificacao::conferirLivre($fazendaId, $depois['identificacao'], $animalId);
                }

                $animal = Animal::hydrate([(array) $linha])->first();
                $animal->update(array_diff_key($depois, ['idade_meses' => null]));
                $informacao = null;
                if ($idade !== null) {
                    InformarIdadeService::conferirMaes([$animalId => IdadeDoAnimal::nascimentoEstimado($hoje, $idade)]);
                    $informacao = app(InformarIdadeService::class)->gravar($usuarioId, $fazendaId, 'correcao', $hoje, $chaveIdempotencia, [$animalId => $idade]);
                }
                $historico = $this->gravarCorrecao($usuarioId, $animal, $antes, $depois, $motivo, $chaveIdempotencia);

                $this->registrarEvento('cadastro_do_animal_corrigido', $fazendaId, $chaveIdempotencia, [
                    'tipo' => 'cadastro_do_animal_corrigido', 'animal_id' => $animalId, 'historico_id' => $historico->id,
                    'antes' => $antes, 'depois' => $depois,
                ] + ($informacao === null ? [] : ['informacao_id' => $informacao->id]), $usuarioId);

                return ['reenvio_detectado' => false, 'alterado' => true];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000') {
                if ($this->daChave($fazendaId, $chaveIdempotencia, $animalId)) {
                    return ['reenvio_detectado' => true, 'alterado' => true];
                }
                // O UNIQUE do brinco pegou o que a conferência não viu: a mesma frase.
                if (($pedido['identificacao'] ?? null) !== null) {
                    Identificacao::conferirLivre($fazendaId, $pedido['identificacao'], $animalId);
                }
            }
            throw $e;
        }
    }

    /** O reenvio: a trilha de mesma chave tem de ser uma correção deste animal, senão a chave é de outra operação. */
    private function daChave(int $fazendaId, string $chave, int $animalId): bool
    {
        $historico = $this->historicoDaChave($fazendaId, $chave);
        if ($historico === null) {
            return false;
        }
        $item = ($historico->alteracoes ?? [])[0] ?? [];
        if (($item['acao'] ?? 'completar') !== 'corrigir' || (int) ($item['animal_id'] ?? 0) !== $animalId) {
            throw new DomainException('A chave de reenvio já pertence a outra operação: nenhum efeito aplicado.');
        }

        return true;
    }

    /**
     * O corpo, sem tocar no banco: só os quatro campos, cada um no formato que se grava.
     *
     * @param  array<string, mixed>  $campos
     * @return array<string, mixed>
     */
    private function pedido(array $campos): array
    {
        if (array_diff(array_keys($campos), [...self::CAMPOS, 'idade_hoje_meses']) !== []) {
            throw new DomainException('Por aqui se corrigem só o sexo, a raça, a mãe e a identificação.');
        }

        $pedido = [];
        if (array_key_exists('idade_hoje_meses', $campos)) {
            $idade = IdadeDoAnimal::mesesInformados($campos['idade_hoje_meses'], 'A idade tem de ser um número inteiro de meses, de 0 a 240.');
            if ($idade !== null) {
                $pedido['idade_hoje_meses'] = $idade;
            }
        }
        if (array_key_exists('sexo', $campos)) {
            if (! in_array($campos['sexo'], [Animal::SEXO_MACHO, Animal::SEXO_FEMEA], true)) {
                throw new DomainException('Escolha o sexo.');
            }
            $pedido['sexo'] = $campos['sexo'];
        }
        if (array_key_exists('raca', $campos)) {
            $pedido['raca'] = GruposDeAnimais::raca($campos['raca'], 'A raça');
        }
        if (array_key_exists('mae_id', $campos)) {
            $mae = $campos['mae_id'];
            if (is_string($mae) && preg_match('/^[0-9]+$/', $mae)) {
                $mae = (int) $mae;
            }
            if ($mae !== null && (! is_int($mae) || $mae < 1)) {
                throw new DomainException('A mãe escolhida não pertence a esta fazenda.');
            }
            $pedido['mae_id'] = $mae;
        }
        if (array_key_exists('identificacao', $campos)) {
            $pedido['identificacao'] = Identificacao::normalizar($campos['identificacao']);
        }

        return $pedido;
    }

    private function motivoGravado(?string $motivo): ?string
    {
        $motivo = $motivo === null ? null : trim($motivo);
        if ($motivo === null || $motivo === '') {
            return null;
        }
        if (mb_strlen($motivo) > self::MOTIVO_MAXIMO) {
            throw new DomainException('O motivo tem no máximo '.self::MOTIVO_MAXIMO.' letras e números.');
        }

        return $motivo;
    }

    private function atual(object $linha, string $campo): mixed
    {
        return match ($campo) {
            'mae_id' => $linha->mae_id === null ? null : (int) $linha->mae_id,
            default => $linha->{$campo},
        };
    }

    /**
     * LC2.28 e LC2.39: o sexo não se corrige quando um fato depende dele. O primeiro, pela data e, no mesmo dia, pela ordem fixa (a
     * prenhez, o cio da vaca, o cio do rufião, o parto, o protocolo); a marca de futuro touro ou de rufião não tem data e fica por último.
     * Os fatos que vieram com o animal na transferência (a origem, e a origem da origem) contam, na fazenda deles: a frase diz qual.
     */
    private function conferirSexo(object $linha, int $fazendaId): void
    {
        $id = (int) $linha->id;
        $rotulo = RotuloDoAnimal::de($linha->sexo, $linha->categoria, $id);
        $fatos = $this->fatosDoSexo($id, $fazendaId, '');

        // A cadeia de transferências não desfeitas (o caminho da ficha): cada animal de origem, na fazenda dele.
        $visitados = [$id => true];
        $atual = $id;
        while ($elo = $this->transferenciaQueTrouxe($atual)) {
            $origem = DB::table('animais')->where('id', $elo->animal_origem_id)->first(['id', 'fazenda_id']);
            if ($origem === null || isset($visitados[(int) $origem->id])) {
                break;
            }
            $visitados[(int) $origem->id] = true;
            $nomeDaFazenda = (string) DB::table('fazendas')->where('id', $origem->fazenda_id)->value('nome');
            $fatos = array_merge($fatos, $this->fatosDoSexo((int) $origem->id, (int) $origem->fazenda_id, " na {$nomeDaFazenda}"));
            $atual = (int) $origem->id;
        }

        if ($fatos !== []) {
            usort($fatos, fn (array $a, array $b) => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);

            throw new DomainException("O sexo não se corrige: {$rotulo} {$fatos[0][3]}.");
        }

        if ($linha->funcao_reprodutiva !== null) {
            $marca = $linha->funcao_reprodutiva === Animal::FUNCAO_TOURO
                ? 'futuro touro'
                : ($linha->categoria === 'jovem' ? 'futuro rufião' : 'rufião');

            throw new DomainException("O sexo não se corrige: {$rotulo} tem a marca de {$marca}. Tire a marca antes.");
        }
    }

    /** A transferência (não desfeita) que trouxe o animal: o animal de origem. */
    private function transferenciaQueTrouxe(int $animalId): ?object
    {
        return DB::table('transferencia_animal')->join('transferencias_fazenda', 'transferencias_fazenda.id', '=', 'transferencia_animal.transferencia_id')
            ->where('transferencia_animal.animal_destino_id', $animalId)
            ->whereNotExists(fn ($d) => $d->select(DB::raw(1))->from('desfazeres')->whereColumn('desfazeres.registro_id', 'transferencias_fazenda.id')->where('desfazeres.tipo', 'transferencia'))
            ->first(['transferencia_animal.animal_origem_id']);
    }

    /**
     * Os fatos de um animal, na fazenda dele, que seguram o sexo: `[dia, ordem, id, frase]`. `$naFazenda` (" na Fazenda X") entra
     * antes do " em {dia}" e no fim do "é mãe d…" (LC2.39, o molde do desenho 8); vazio para o animal da fazenda de agora.
     *
     * @return list<array{0: string, 1: int, 2: int, 3: string}>
     */
    private function fatosDoSexo(int $id, int $fazendaId, string $naFazenda): array
    {
        $fatos = [];

        foreach (DB::table('confirmacoes_prenhez')->where('fazenda_id', $fazendaId)->where('vaca_id', $id)->whereNotExists(fn ($d) => $d->select(DB::raw(1))->from('desfazeres')->whereColumn('desfazeres.registro_id', 'confirmacoes_prenhez.id')->where('desfazeres.tipo', 'confirmacao_prenhez'))->orderBy('data_confirmacao')->orderBy('id')->get(['id', 'resultado', 'data_confirmacao']) as $c) {
            $dia = $this->br($c->data_confirmacao);
            $fatos[] = [substr((string) $c->data_confirmacao, 0, 10), 0, (int) $c->id, $c->resultado === 'positivo' ? "tem uma prenhez confirmada{$naFazenda} em {$dia}" : "teve a prenhez conferida{$naFazenda} em {$dia}"];
        }
        foreach (DB::table('marcacoes_cio')->where('fazenda_id', $fazendaId)->where('vaca_id', $id)->whereNotExists(fn ($d) => $d->select(DB::raw(1))->from('desfazeres')->whereColumn('desfazeres.registro_id', 'marcacoes_cio.id')->where('desfazeres.tipo', 'marcacao_cio'))->orderBy('data_marcacao')->orderBy('id')->get(['id', 'data_marcacao']) as $m) {
            $fatos[] = [substr((string) $m->data_marcacao, 0, 10), 1, (int) $m->id, "teve cio marcado{$naFazenda} em ".$this->br($m->data_marcacao)];
        }
        foreach (DB::table('marcacoes_cio')->where('fazenda_id', $fazendaId)->where('rufiao_id', $id)->whereNotExists(fn ($d) => $d->select(DB::raw(1))->from('desfazeres')->whereColumn('desfazeres.registro_id', 'marcacoes_cio.id')->where('desfazeres.tipo', 'marcacao_cio'))->orderBy('data_marcacao')->orderBy('id')->get(['id', 'data_marcacao']) as $m) {
            $fatos[] = [substr((string) $m->data_marcacao, 0, 10), 2, (int) $m->id, "foi o rufião de um cio{$naFazenda} em ".$this->br($m->data_marcacao)];
        }
        // O parto: a cria (de qualquer origem) não desfeita e o nascimento com ela (o nascido morto não tem animal).
        $crias = DB::table('animais')->where('fazenda_id', $fazendaId)->where('mae_id', $id)->where('status', '!=', 'desfeito')->orderBy('id')->get(['id', 'sexo', 'categoria', 'tipo_origem', 'data_entrada']);
        // O dia do parto é o da raiz da cadeia de transferências (DPA3), nunca o `data_entrada` da cria que chegou por transferência.
        $diasDaRaiz = DiaDoNascimento::dasCrias($crias->where('tipo_origem', 'nascido_na_fazenda')->pluck('id')->map(fn ($c) => (int) $c)->all());
        foreach ($crias as $cria) {
            $diaDoParto = $diasDaRaiz[(int) $cria->id] ?? null;
            $dia = $cria->tipo_origem === 'nascido_na_fazenda'
                ? ($diaDoParto ?? '')
                : ($cria->data_entrada === null ? '' : substr((string) $cria->data_entrada, 0, 10));
            $frase = $cria->tipo_origem === 'nascido_na_fazenda' && $diaDoParto !== null
                ? "teve um parto{$naFazenda} em ".$this->br($diaDoParto)
                : 'é mãe d'.RotuloDoAnimal::de($cria->sexo, $cria->categoria, (int) $cria->id).($naFazenda === '' ? '' : ",{$naFazenda}");
            $fatos[] = [$dia, 3, (int) $cria->id, $frase];
        }
        $nascimentos = DB::table('nascimentos')->where('fazenda_id', $fazendaId)->where('mae_id', $id)->where('mortos', '>', 0)
            ->whereNotExists(fn ($d) => $d->select(DB::raw(1))->from('desfazeres')->whereColumn('desfazeres.registro_id', 'nascimentos.id')->where('desfazeres.tipo', 'nascimento'))
            ->orderBy('data_nascimento')->orderBy('id')->get(['id', 'data_nascimento']);
        foreach ($nascimentos as $n) {
            $fatos[] = [substr((string) $n->data_nascimento, 0, 10), 3, (int) $n->id, "teve um parto{$naFazenda} em ".$this->br($n->data_nascimento)];
        }
        // O protocolo reprodutivo (E4-A2.10, LC2.37): o animal que tem ou teve protocolo (o desfeito não conta; o interrompido por uma saída conta).
        foreach (DB::table('protocolos_reprodutivos')->where('fazenda_id', $fazendaId)->whereNotExists(fn ($d) => $d->select(DB::raw(1))->from('desfazeres')->whereColumn('desfazeres.registro_id', 'protocolos_reprodutivos.id')->where('desfazeres.tipo', 'protocolo_reprodutivo'))->orderBy('data_inicio')->orderBy('id')->get(['id', 'animal_ids', 'data_inicio']) as $p) {
            if (in_array($id, array_map('intval', json_decode((string) $p->animal_ids, true) ?: []), true)) {
                $fatos[] = [substr((string) $p->data_inicio, 0, 10), 4, (int) $p->id, "entrou num protocolo{$naFazenda} em ".$this->br($p->data_inicio)];
            }
        }

        return $fatos;
    }

    /**
     * LC2.29: a mãe é fêmea da fazenda e não desfeita (em qualquer status), nunca o próprio animal nem uma descendente dele.
     * A de outra fazenda e a inexistente recebem a mesma resposta.
     */
    private function conferirMae(object $linha, ?object $mae, int $fazendaId): void
    {
        if ($mae !== null && (int) $linha->id === (int) $mae->id) {
            throw new DomainException('Um animal não pode ser a mãe dele mesmo.');
        }
        if ($mae === null || (int) $mae->fazenda_id !== $fazendaId || $mae->status === 'desfeito') {
            throw new DomainException('A mãe escolhida não pertence a esta fazenda.');
        }
        // O dia do parto: só o animal nascido na fazenda tem parto.
        $dia = $linha->tipo_origem === 'nascido_na_fazenda' ? (DiaDoNascimento::dasCrias([(int) $linha->id])[(int) $linha->id] ?? null) : null;
        MaeDoParto::conferir($mae, $dia);

        // Descendente dele (filha, neta, bisneta…): sobe a cadeia da mãe escolhida até achar o animal.
        $visitados = [];
        $atual = $mae;
        while ($atual->mae_id !== null && ! isset($visitados[(int) $atual->id])) {
            $visitados[(int) $atual->id] = true;
            if ((int) $atual->mae_id === (int) $linha->id) {
                throw new DomainException(RotuloDoAnimal::de($mae->sexo, $mae->categoria, (int) $mae->id, true).' é cria d'.RotuloDoAnimal::de($linha->sexo, $linha->categoria, (int) $linha->id).' e não pode ser a mãe dela.');
            }
            $atual = DB::table('animais')->where('id', $atual->mae_id)->first(['id', 'mae_id']);
            if ($atual === null) {
                break;
            }
        }

        // O intervalo (DPA6, P1 = A): só o animal nascido na fazenda tem parto; só recusa o parto de 1 a 239 dias (F1 sem a F2).
        if ($dia !== null) {
            IntervaloEntrePartos::conferir($fazendaId, $mae, $dia, false);
        }
    }

    private function br(mixed $data): string
    {
        return Carbon::createFromFormat('!Y-m-d', substr((string) $data, 0, 10))->format('d/m/Y');
    }
}
