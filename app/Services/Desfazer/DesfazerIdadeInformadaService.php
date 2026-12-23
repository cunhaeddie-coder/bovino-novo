<?php

namespace App\Services\Desfazer;

use App\Exceptions\FazendaNaoEncontrada;
use App\Models\Desfazer;
use App\Models\InformacaoDeIdade;
use App\Services\Acesso;
use App\Services\Concerns\RegistraEventoDominio;
use App\Services\Rebanho\InformarIdadeService;
use App\Services\Travas;
use App\Support\HojeDaFazenda;
use App\Support\Rebanho\IdadeDoAnimal;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Desfazer um "Informar a idade" (DN1, FT5): o desfazer é um fato novo, e os animais voltam para a idade de antes (a informação
 * anterior) ou ficam sem idade. Só o "Informar a idade" se desfaz: a idade da chegada e a da correção se corrigem de novo.
 * Recusa quando a idade que volta deixaria uma mãe com menos de 15 meses num parto registrado. Vale também para quem herdou a
 * idade: os destinos das transferências desses animais (o destino com idade própria mais nova fica com a dele).
 *
 * Ordem das travas: a informação, depois os animais dela e os descendentes por transferência, juntos, em ordem de id.
 */
class DesfazerIdadeInformadaService
{
    use RegistraEventoDominio;

    public const FRASE_OUTRA_FAZENDA = 'Esta idade não se desfaz: um animal que foi para outra fazenda tem um parto que depende dela.';

    /** @return array{reenvio_detectado: bool, desfazer: Desfazer} */
    public function desfazer(int $usuarioId, int $fazendaId, int $informacaoId, string $chave, ?string $motivo = null): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = $this->pelaChave($fazendaId, $chave, $informacaoId)) {
            return ['reenvio_detectado' => true, 'desfazer' => $existente];
        }

        $hoje = HojeDaFazenda::de($fazendaId);

        $animalIds = DB::table('informacao_idade_animais')->where('informacao_id', $informacaoId)->orderBy('animal_id')
            ->pluck('animal_id')->map(fn ($id) => (int) $id)->all();
        // Lidos fora da transação, para travar tudo de uma vez (como os `animalIds`).
        $comDescendentes = $this->comDescendentes($animalIds);

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $informacaoId, $chave, $motivo, $hoje, $animalIds, $comDescendentes) {
                $informacao = InformacaoDeIdade::where('id', $informacaoId)->where('fazenda_id', $fazendaId)->lockForUpdate()->first();
                if (! $informacao) {
                    throw new FazendaNaoEncontrada;
                }

                app(Travas::class)->animais($comDescendentes);
                // Uma transferência gravada entre a leitura e a trava criou destinos novos, de id maior: a ordem continua.
                $todos = $this->comDescendentes($animalIds);
                if ($novos = array_diff($todos, $comDescendentes)) {
                    app(Travas::class)->animais($novos);
                }

                if ($jaDesfeita = Desfazer::where('tipo', InformacaoDeIdade::TIPO_DESFAZER)->where('registro_id', $informacao->id)->first()) {
                    throw new DomainException('Esta idade já foi desfeita em '.Carbon::createFromFormat('!Y-m-d', $hoje->diaDe($jaDesfeita->created_at))->format('d/m/Y').'.');
                }
                if ($informacao->origem !== 'informar') {
                    throw new DomainException('Só se desfaz a idade lançada em "Informar a idade".');
                }

                $desfazer = Desfazer::create([
                    'fazenda_id' => $fazendaId,
                    'tipo' => InformacaoDeIdade::TIPO_DESFAZER,
                    'registro_id' => $informacao->id,
                    'ocorrencia' => 1,
                    'usuario_id' => $usuarioId,
                    'motivo' => $motivo !== null && trim($motivo) !== '' ? $motivo : null,
                    'detalhe' => ['animal_ids' => $animalIds],
                    'chave_idempotencia' => $chave,
                ]);

                // Com o desfazer gravado, a leitura já dá a idade que volta: a recusa da mãe desfaz a transação inteira.
                $voltam = array_filter(IdadeDoAnimal::de($todos, $hoje->data()));
                $dias = array_map(fn (array $i) => $i['dia'], $voltam);
                $daqui = array_flip($animalIds);
                InformarIdadeService::conferirMaes(array_intersect_key($dias, $daqui));
                try {
                    InformarIdadeService::conferirMaes(array_diff_key($dias, $daqui));
                } catch (DomainException) {
                    // O animal é de outra fazenda, que a pessoa pode não ver: nem o número nem o dia do parto dele.
                    throw new DomainException(self::FRASE_OUTRA_FAZENDA);
                }

                $this->registrarEvento('idade_desfeita', $fazendaId, $chave, [
                    'tipo' => 'idade_desfeita', 'informacao_id' => $informacao->id, 'desfazer_id' => $desfazer->id, 'animal_ids' => $animalIds,
                ], $usuarioId);

                return ['reenvio_detectado' => false, 'desfazer' => $desfazer];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && ($existente = $this->pelaChave($fazendaId, $chave, $informacaoId))) {
                return ['reenvio_detectado' => true, 'desfazer' => $existente];
            }
            throw $e;
        }
    }

    /**
     * Os animais e os destinos das transferências deles, por nível (origem para destino), uma consulta por nível.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function comDescendentes(array $ids): array
    {
        $todos = array_fill_keys($ids, true);
        $atuais = $ids;
        for ($nivel = 0; $atuais !== [] && $nivel < 50; $nivel++) {
            $proximos = [];
            foreach (array_chunk($atuais, 1000) as $parte) {
                foreach (DB::table('transferencia_animal')->whereIn('animal_origem_id', $parte)->pluck('animal_destino_id') as $destino) {
                    if (! isset($todos[(int) $destino])) {
                        $todos[(int) $destino] = true;
                        $proximos[] = (int) $destino;
                    }
                }
            }
            $atuais = $proximos;
        }

        return array_keys($todos);
    }

    private function pelaChave(int $fazendaId, string $chave, int $informacaoId): ?Desfazer
    {
        $existente = Desfazer::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
        if ($existente && ($existente->tipo !== InformacaoDeIdade::TIPO_DESFAZER || (int) $existente->registro_id !== $informacaoId)) {
            throw new DomainException('A chave de reenvio já pertence a outro desfazer: nenhum efeito aplicado.');
        }

        return $existente;
    }
}
