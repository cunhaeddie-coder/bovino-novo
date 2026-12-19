<?php

namespace App\Services\Desfazer;

use App\Exceptions\FazendaNaoEncontrada;
use App\Models\Desfazer;
use App\Models\SessaoPesagem;
use App\Services\Acesso;
use App\Services\Campo\EnvioDoCampoService;
use App\Services\Campo\ValidacaoService;
use App\Services\Concerns\RegistraEventoDominio;
use App\Services\Travas;
use App\Support\HojeDaFazenda;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * E4-A4.04 (DE17, LP6): desfazer a sessão de pesagem inteira. A sessão e as pesagens não mudam (INV-026): o desfazer é um fato novo,
 * a linha em `desfazeres` (tipo `sessao_pesagem`) e o evento `pesagem_desfeita`, na mesma transação. Nada segura a pesagem de ser
 * desfeita (DE17); depois dela, a pesagem some do `FatoQueSegura`, do último peso, do ganho por dia e (marcada) fica na lista e na ficha.
 * A sessão de chegada de uma compra também se desfaz por aqui, ou junto com a compra (`DesfazerCompraService`, LP7).
 *
 * Ordem das travas (LP37, a mesma do desfazer da compra): os animais da sessão em ordem de id (lidos fora da transação: as pesagens de
 * uma sessão não mudam), depois a linha da sessão; só então a releitura comum de `desfazeres`. O "hoje" da fazenda nasce antes.
 */
class DesfazerPesagemService
{
    use RegistraEventoDominio;

    /** @return array{reenvio_detectado: bool, desfazer: Desfazer, sessao: SessaoPesagem} */
    public function desfazer(int $usuarioId, int $fazendaId, int $sessaoId, string $chave, ?string $motivo = null): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = $this->pelaChave($fazendaId, $chave, $sessaoId)) {
            return ['reenvio_detectado' => true, 'desfazer' => $existente, 'sessao' => SessaoPesagem::findOrFail($existente->registro_id)];
        }

        $hoje = HojeDaFazenda::de($fazendaId);

        $animalIds = DB::table('pesagens')->where('sessao_pesagem_id', $sessaoId)->where('fazenda_id', $fazendaId)
            ->orderBy('animal_id')->pluck('animal_id')->map(fn ($id) => (int) $id)->unique()->values()->all();

        // O envio do campo que deu origem à sessão (LVQ9), lido aqui para ser a primeira trava (LVQ12).
        $envioId = EnvioDoCampoService::envioDoFato($fazendaId, 'sessao_pesagem', $sessaoId);

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $sessaoId, $chave, $motivo, $hoje, $animalIds, $envioId) {
                $envio = app(EnvioDoCampoService::class)->travarDoFato($envioId, 'sessao_pesagem', $sessaoId);
                $travas = app(Travas::class);
                $travas->animais($animalIds);

                $sessao = $travas->sessaoPesagem($sessaoId);
                if (! $sessao || (int) $sessao->fazenda_id !== $fazendaId) {
                    throw new FazendaNaoEncontrada;
                }

                // Releitura comum, depois das travas: quem perdeu a corrida vê o desfazer do outro.
                if ($existente = $this->pelaChave($fazendaId, $chave, $sessaoId)) {
                    return ['reenvio_detectado' => true, 'desfazer' => $existente, 'sessao' => $sessao];
                }
                if ($jaDesfeita = Desfazer::where('tipo', 'sessao_pesagem')->where('registro_id', $sessao->id)->first()) {
                    throw new DomainException('Esta pesagem já foi desfeita em '.Carbon::createFromFormat('!Y-m-d', $hoje->diaDe($jaDesfeita->created_at))->format('d/m/Y').'.');
                }

                $desfazer = $this->gravar($sessao, $animalIds, $usuarioId, $chave, $motivo);
                app(ValidacaoService::class)->devolver($envio, $usuarioId, 'fato_desfeito');

                return ['reenvio_detectado' => false, 'desfazer' => $desfazer, 'sessao' => $sessao];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && ($existente = $this->pelaChave($fazendaId, $chave, $sessaoId))) {
                return ['reenvio_detectado' => true, 'desfazer' => $existente, 'sessao' => SessaoPesagem::findOrFail($existente->registro_id)];
            }
            throw $e;
        }
    }

    /**
     * A linha do desfazer e o evento da sessão, dentro da transação de quem chama, com a sessão e os animais já travados. É o que o
     * desfazer da compra usa para levar a chegada junto (LP7), com a chave `{chave}:pesagem`.
     *
     * @param  list<int>  $animalIds
     */
    public function gravar(SessaoPesagem $sessao, array $animalIds, int $usuarioId, string $chave, ?string $motivo): Desfazer
    {
        $detalhe = [
            'animal_ids' => $animalIds, 'dia' => $sessao->data->format('Y-m-d'), 'modo' => $sessao->modo,
            'lote_id' => $sessao->lote_id === null ? null : (int) $sessao->lote_id, 'compra_id' => $sessao->compra_id === null ? null : (int) $sessao->compra_id,
        ];

        $desfazer = Desfazer::create([
            'fazenda_id' => $sessao->fazenda_id,
            'tipo' => 'sessao_pesagem',
            'registro_id' => $sessao->id,
            'ocorrencia' => 1,
            'usuario_id' => $usuarioId,
            'motivo' => $motivo !== null && trim($motivo) !== '' ? $motivo : null,
            'detalhe' => $detalhe,
            'chave_idempotencia' => $chave,
        ]);

        $this->registrarEvento('pesagem_desfeita', (int) $sessao->fazenda_id, $chave, [
            'tipo' => 'pesagem_desfeita', 'sessao_id' => $sessao->id, 'desfazer_id' => $desfazer->id, 'fazenda_id' => (int) $sessao->fazenda_id,
            'modo' => $sessao->modo, 'dia' => $detalhe['dia'], 'animal_ids' => $animalIds,
        ], $usuarioId);

        return $desfazer;
    }

    private function pelaChave(int $fazendaId, string $chave, int $sessaoId): ?Desfazer
    {
        $existente = Desfazer::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
        if ($existente && ($existente->tipo !== 'sessao_pesagem' || (int) $existente->registro_id !== $sessaoId)) {
            throw new DomainException('A chave de reenvio já pertence a outro desfazer: nenhum efeito aplicado.');
        }

        return $existente;
    }
}
