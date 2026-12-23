<?php

namespace App\Services\Rebanho;

use App\Models\InformacaoDeIdade;
use App\Models\InformacaoIdadeAnimal;
use App\Services\Acesso;
use App\Services\Concerns\RegistraEventoDominio;
use App\Services\Travas;
use App\Support\HojeDaFazenda;
use App\Support\Rebanho\DiaDoNascimento;
use App\Support\Rebanho\IdadeDoAnimal;
use App\Support\Rebanho\MaeDoParto;
use App\Support\Rebanho\PartosDoRebanho;
use App\Support\RotuloDoAnimal;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A idade informada (DN1): "Informar a idade" de vários (`informar`) e a gravação comum (`gravar`), usada também pela compra, pela
 * troca, pelo rebanho existente e pelo "Corrigir o cadastro", dentro da transação deles. O animal nascido na fazenda nunca recebe
 * idade informada, e a idade não pode deixar uma mãe com menos de 15 meses num parto registrado.
 *
 * Ordem das travas: os animais, pela chave e em ordem de id; a fazenda por último, no evento.
 */
class InformarIdadeService
{
    use RegistraEventoDominio;

    /** @return array{reenvio_detectado: bool, informacao: InformacaoDeIdade, quantidade: int} */
    public function informar(int $usuarioId, int $fazendaId, array $animalIds, mixed $meses, string $chave): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        $ids = collect($animalIds)->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
        if ($ids === []) {
            throw new DomainException('Escolha os animais.');
        }

        if ($existente = $this->daChave($fazendaId, $chave, $ids)) {
            return ['reenvio_detectado' => true, 'informacao' => $existente, 'quantidade' => count($ids)];
        }

        $frase = 'A idade tem de ser um número inteiro de meses, de 0 a 240.';
        $meses = IdadeDoAnimal::mesesInformados($meses, $frase) ?? throw new DomainException($frase);

        $hoje = HojeDaFazenda::de($fazendaId)->data();

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $ids, $meses, $chave, $hoje) {
                $linhas = app(Travas::class)->animais($ids);

                if ($existente = $this->daChave($fazendaId, $chave, $ids)) {
                    return ['reenvio_detectado' => true, 'informacao' => $existente, 'quantidade' => count($ids)];
                }

                $daFazenda = $linhas->filter(fn ($a) => (int) $a->fazenda_id === $fazendaId && $a->status === 'ativo');
                if ($daFazenda->count() !== count($ids)) {
                    throw new DomainException('Um ou mais animais pedidos não pertencem a esta Fazenda ou já não estão ativos — nenhum efeito parcial aplicado.');
                }
                self::recusarNascidos($daFazenda->sortBy('id')->values()->all());

                $nascimento = IdadeDoAnimal::nascimentoEstimado($hoje, $meses);
                self::conferirMaes(array_fill_keys($ids, $nascimento));

                $informacao = $this->gravar($usuarioId, $fazendaId, 'informar', $hoje, $chave, array_fill_keys($ids, $meses));

                $this->registrarEvento('idade_informada', $fazendaId, $chave, [
                    'tipo' => 'idade_informada', 'informacao_id' => $informacao->id, 'animal_ids' => $ids, 'meses' => $meses,
                ], $usuarioId);

                return ['reenvio_detectado' => false, 'informacao' => $informacao, 'quantidade' => count($ids)];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && ($existente = $this->daChave($fazendaId, $chave, $ids))) {
                return ['reenvio_detectado' => true, 'informacao' => $existente, 'quantidade' => count($ids)];
            }
            throw $e;
        }
    }

    /**
     * A idade na chegada (compra, troca, rebanho existente), dentro da transação de quem chama: a operação e o evento dela, com a
     * chave do fato mais ":idade". Sem nenhuma idade informada, nada é gravado. O reenvio para antes, na chave do fato.
     *
     * @param  array<int, int>  $meses  animal => meses de idade no dia `$dia`
     */
    public function registrarNaChegada(int $usuarioId, int $fazendaId, string $origem, string $dia, string $chave, array $meses): void
    {
        if ($meses === []) {
            return;
        }

        $informacao = $this->gravar($usuarioId, $fazendaId, $origem, $dia, $chave, $meses);

        $this->registrarEvento('idade_informada', $fazendaId, $chave.':idade', [
            'tipo' => 'idade_informada', 'informacao_id' => $informacao->id, 'origem' => $origem, 'animal_ids' => array_keys($meses),
        ], $usuarioId);
    }

    /**
     * A operação e os animais dela. O evento é de quem chama. A chave já usada noutra informação de idade é recusada.
     *
     * @param  array<int, int>  $meses  animal => meses de idade no dia `$dia`
     */
    public function gravar(int $usuarioId, int $fazendaId, string $origem, string $dia, string $chave, array $meses): InformacaoDeIdade
    {
        if (InformacaoDeIdade::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->exists()) {
            throw new DomainException('A chave de reenvio já pertence a outra operação: nenhum efeito aplicado.');
        }

        $antes = IdadeDoAnimal::de(array_keys($meses), $dia);

        $informacao = InformacaoDeIdade::create([
            'fazenda_id' => $fazendaId, 'usuario_id' => $usuarioId, 'origem' => $origem, 'dia' => $dia, 'chave_idempotencia' => $chave,
        ]);

        foreach ($meses as $animalId => $idade) {
            InformacaoIdadeAnimal::create([
                'informacao_id' => $informacao->id,
                'animal_id' => $animalId,
                'nascimento_estimado' => IdadeDoAnimal::nascimentoEstimado($dia, $idade),
                'nascimento_antes' => $antes[$animalId]['dia'] ?? null,
            ]);
        }

        return $informacao;
    }

    /**
     * A idade do nascido na fazenda vem do nascimento. Com um, a frase dele; com vários, a conta.
     *
     * @param  list<object>  $animais  as linhas (`id`, `sexo`, `categoria`, `tipo_origem`, `data_entrada`)
     */
    public static function recusarNascidos(array $animais): void
    {
        $nascidos = array_values(array_filter($animais, fn ($a) => $a->tipo_origem === 'nascido_na_fazenda'));
        if ($nascidos === []) {
            return;
        }
        if (count($nascidos) > 1) {
            $n = count($nascidos);

            throw new DomainException("{$n} dos escolhidos nasceram na fazenda, e a idade deles vem do nascimento. Tire esses {$n} para continuar.");
        }

        $a = $nascidos[0];
        $dia = DiaDoNascimento::dasCrias([(int) $a->id])[(int) $a->id] ?? substr((string) $a->data_entrada, 0, 10);
        $rotulo = RotuloDoAnimal::de($a->sexo, $a->categoria, (int) $a->id);
        $quando = $dia === '' ? '' : ', em '.self::br($dia);

        throw new DomainException("A idade d{$rotulo} vem do nascimento{$quando}: não se corrige aqui.");
    }

    /**
     * Nenhuma fêmea pode ficar com menos de 15 meses num parto registrado dela, contando os partos das fazendas de onde veio por
     * transferência. A primeira (menor id, parto mais antigo) é a da frase.
     *
     * @param  array<int, string>  $nascimentos  animal => dia do nascimento (AAAA-MM-DD)
     */
    public static function conferirMaes(array $nascimentos): void
    {
        ksort($nascimentos);
        $femeas = DB::table('animais')->whereIn('id', array_keys($nascimentos))->where('sexo', 'femea')->orderBy('id')
            ->get(['id', 'sexo', 'categoria'])->keyBy('id');
        if ($femeas->isEmpty()) {
            return;
        }

        $partos = PartosDoRebanho::diasComOrigens($femeas->keys()->map(fn ($id) => (int) $id)->all());

        foreach ($femeas as $id => $femea) {
            if (! isset($partos[$id])) {
                continue;
            }
            $primeiro = $partos[$id][0];
            $meses = IdadeDoAnimal::meses($nascimentos[$id], $primeiro);
            if ($meses < MaeDoParto::IDADE_MINIMA_MESES) {
                $rotulo = RotuloDoAnimal::de($femea->sexo, $femea->categoria, (int) $id, true);
                $quantos = $meses === 1 ? '1 mês' : "{$meses} meses";

                throw new DomainException("{$rotulo} pariu em ".self::br($primeiro).". Com essa idade, ela teria {$quantos} no parto. Confira a idade.");
            }
        }
    }

    private static function br(string $dia): string
    {
        return Carbon::createFromFormat('!Y-m-d', substr($dia, 0, 10))->format('d/m/Y');
    }

    /** O reenvio: a mesma chave tem de ser um "Informar a idade" dos mesmos animais. */
    private function daChave(int $fazendaId, string $chave, array $ids): ?InformacaoDeIdade
    {
        $existente = InformacaoDeIdade::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
        if ($existente === null) {
            return null;
        }
        $dela = $existente->animais()->orderBy('animal_id')->pluck('animal_id')->map(fn ($i) => (int) $i)->all();
        if ($existente->origem !== 'informar' || $dela !== $ids) {
            throw new DomainException('A chave de reenvio já pertence a outra operação: nenhum efeito aplicado.');
        }

        return $existente;
    }
}
