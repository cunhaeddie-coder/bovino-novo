<?php

namespace App\Services\Campo;

use App\Models\EnvioCampo;
use App\Models\Lote;
use App\Models\Usuario;
use App\Services\Acesso;
use App\Services\Concerns\RegistraEventoDominio;
use App\Services\PesagemService;
use App\Services\Travas;
use App\Support\HojeDaFazenda;
use App\Support\Rebanho\PresencaNoRebanho;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A validação do que a tela de campo manda (DE16, LVQ7 a LVQ9, VC4): quem opera (dono e gerente) valida a pesagem (com "Tirar esta"),
 * guarda a ocorrência como relato, junta com outra, descarta com motivo, ou devolve a "A validar". O "Lançar como…" não passa por aqui:
 * é o próprio serviço do fato, com `envio_id` (`EnvioDoCampoService::travarParaLancar`).
 *
 * Toda ação: `garantirOperar` (a recusa uniforme), o "hoje" antes da transação, e dentro dela o envio é a PRIMEIRA trava (antes dos
 * animais, LVQ12); a situação se confere na linha travada. O que outra pessoa resolveu antes recusa, com quem e quando (FRC1).
 * Os eventos levam a rodada na chave (`envio-{id}:validado-{rodada}`): depois da volta para "A validar" a nova resolução tem chave nova.
 */
class ValidacaoService
{
    use RegistraEventoDominio;

    private const PALAVRA = ['validado' => 'validado', 'lancado' => 'lançado', 'relato' => 'guardado como relato', 'juntado' => 'juntado', 'descartado' => 'descartado'];

    /** O envio tem de estar "A validar": senão a frase diz o que aconteceu, quem e quando (FRC1). */
    public static function conferirAValidar(EnvioCampo $envio, HojeDaFazenda $hoje): void
    {
        if ($envio->situacao === 'a_validar') {
            return;
        }
        $nome = Usuario::whereKey($envio->resolvido_por)->value('nome') ?? 'quem opera';
        $dia = Carbon::createFromFormat('!Y-m-d', $hoje->diaDe($envio->resolvido_em ?? $envio->updated_at))->format('d/m/Y');

        throw new DomainException('Este envio já foi '.(self::PALAVRA[$envio->situacao] ?? $envio->situacao)." por {$nome} em {$dia}.");
    }

    /**
     * @param  list<int>  $tirar  os animais da pesagem que não entram (o "Tirar esta")
     * @return array{envio: EnvioCampo, sessao: array{id: int}}
     */
    public function validar(int $usuarioId, int $fazendaId, int $envioId, array $tirar = []): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);
        $hoje = HojeDaFazenda::de($fazendaId);
        $tirar = array_values(array_unique(array_map('intval', $tirar)));

        return DB::transaction(function () use ($usuarioId, $fazendaId, $envioId, $tirar, $hoje) {
            $envio = $this->travar($fazendaId, $envioId);
            self::conferirAValidar($envio, $hoje);
            if ($envio->tipo !== 'pesagem') {
                throw new DomainException('Este envio é uma ocorrência: lance como um registro, guarde como relato, junte ou descarte.');
            }

            $pesagens = collect($envio->conteudo['pesagens'] ?? []);
            $daPesagem = $pesagens->pluck('animal_id')->map(fn ($i) => (int) $i)->all();
            if (array_diff($tirar, $daPesagem) !== []) {
                throw new DomainException('Só se tira da pesagem um animal que está nela.');
            }
            $ficam = $pesagens->reject(fn ($p) => in_array((int) $p['animal_id'], $tirar, true))->values();
            if ($ficam->isEmpty()) {
                throw new DomainException('Todos os pesos foram tirados. Para não validar nenhum, descarte a pesagem.');
            }

            $dia = $envio->dia->format('Y-m-d');
            $linhas = app(Travas::class)->animais($ficam->pluck('animal_id')->all());
            if ($linhas->count() !== $ficam->pluck('animal_id')->unique()->count() || $linhas->contains(fn ($a) => (int) $a->fazenda_id !== $fazendaId)) {
                throw new DomainException('Um ou mais animais pedidos não pertencem a esta Fazenda.');
            }
            foreach ($linhas as $linha) {
                try {
                    PresencaNoRebanho::conferir([$linha], $dia);
                } catch (DomainException $e) {
                    throw new DomainException($e->getMessage().' Tire este peso para validar o resto.');
                }
            }

            // O lote é só o rótulo: o desfeito entre o envio e a validação entra sem lote (não recusa).
            $loteId = $envio->conteudo['lote_id'] ?? null;
            if ($loteId !== null && ! Lote::where('fazenda_id', $fazendaId)->where('id', $loteId)->whereNull('desfeito_em')->exists()) {
                $loteId = null;
            }

            $hora = $envio->terminado_em !== null ? $envio->terminado_em->format('H:i:s') : substr($hoje->agora(), 11);
            $sessao = app(PesagemService::class)->gravarValidada(
                (int) $envio->usuario_id, $usuarioId, $fazendaId, "envio-{$envio->id}:pesagem-{$envio->rodada}", $loteId, $dia, "{$dia} {$hora}",
                $ficam->map(fn ($p) => ['animal_id' => (int) $p['animal_id'], 'peso' => (float) $p['peso']])->all(),
            );

            $this->resolver($envio, 'validado', $usuarioId, ['fato_tipo' => 'sessao_pesagem', 'fato_id' => $sessao->id], ['sessao_pesagem_id' => $sessao->id, 'tirados' => $tirar]);

            return ['envio' => $envio->fresh(), 'sessao' => ['id' => (int) $sessao->id]];
        });
    }

    public function guardarComoRelato(int $usuarioId, int $fazendaId, int $envioId): EnvioCampo
    {
        return $this->acao($usuarioId, $fazendaId, $envioId, function (EnvioCampo $envio) use ($usuarioId) {
            $this->soOcorrencia($envio);
            $this->resolver($envio, 'relato', $usuarioId, [], ['alvo_tipo' => $envio->alvo_tipo, 'alvo_id' => $envio->alvo_id]);
        });
    }

    public function juntar(int $usuarioId, int $fazendaId, int $envioId, mixed $destinoId): EnvioCampo
    {
        return $this->acao($usuarioId, $fazendaId, $envioId, function (EnvioCampo $envio) use ($usuarioId, $fazendaId, $destinoId) {
            $this->soOcorrencia($envio);
            if (! is_numeric($destinoId) || (int) $destinoId <= 0) {
                throw new DomainException('Escolha a ocorrência igual.');
            }
            if ((int) $destinoId === (int) $envio->id) {
                throw new DomainException('Uma ocorrência não se junta com ela mesma.');
            }
            // O destino só se lê (nenhuma trava a mais): quem o juntou a outra no meio da corrida volta a ser lido na volta do cliente.
            $destino = EnvioCampo::where('fazenda_id', $fazendaId)->where('id', (int) $destinoId)->where('tipo', 'ocorrencia')->first();
            if ($destino === null) {
                throw new DomainException('Escolha a ocorrência igual.');
            }
            if ($destino->situacao === 'juntado') {
                throw new DomainException('Esta ocorrência já foi juntada com outra.');
            }
            $this->resolver($envio, 'juntado', $usuarioId, ['juntado_a_id' => $destino->id], ['juntado_a_id' => $destino->id]);
        });
    }

    public function descartar(int $usuarioId, int $fazendaId, int $envioId, mixed $motivo): EnvioCampo
    {
        return $this->acao($usuarioId, $fazendaId, $envioId, function (EnvioCampo $envio) use ($usuarioId, $motivo) {
            $motivo = trim((string) $motivo);
            if ($motivo === '') {
                throw new DomainException('Informe o motivo.');
            }
            if (mb_strlen($motivo) > 200) {
                throw new DomainException('O motivo tem até 200 letras.');
            }
            $this->resolver($envio, 'descartado', $usuarioId, ['motivo_descarte' => $motivo], ['motivo' => $motivo]);
        });
    }

    /** "Voltar para A validar" (VC4): o relato, o juntado e o descartado. A pesagem validada e o fato lançado voltam pelo desfazer do fato. */
    public function voltarParaAValidar(int $usuarioId, int $fazendaId, int $envioId): EnvioCampo
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        return DB::transaction(function () use ($usuarioId, $fazendaId, $envioId) {
            $envio = $this->travar($fazendaId, $envioId);
            if ($envio->situacao === 'a_validar') {
                throw new DomainException('Este envio ainda espera validação.');
            }
            if (in_array($envio->situacao, ['validado', 'lancado'], true)) {
                throw new DomainException('Para devolver este envio, desfaça o registro que nasceu dele.');
            }
            $this->devolver($envio, $usuarioId, 'voltou_manual');

            return $envio->fresh();
        });
    }

    /**
     * A volta de um envio a "A validar" na mesma transação do desfazer do fato (LVQ9): a rodada soma 1 e a ligação com o fato se solta.
     * O envio já vem travado por quem chama (a primeira trava). Sem envio, não faz nada.
     */
    public function devolver(?EnvioCampo $envio, int $usuarioId, string $motivo): void
    {
        if ($envio === null) {
            return;
        }
        $rodada = (int) $envio->rodada;
        $antes = ['situacao' => $envio->situacao, 'fato_tipo' => $envio->fato_tipo, 'fato_id' => $envio->fato_id];
        $envio->update([
            'situacao' => 'a_validar', 'rodada' => $rodada + 1, 'resolvido_por' => null, 'resolvido_em' => null,
            'motivo_descarte' => null, 'juntado_a_id' => null, 'fato_tipo' => null, 'fato_id' => null,
        ]);
        $this->registrarEvento('envio_reaberto', (int) $envio->fazenda_id, "envio-{$envio->id}:reaberto-{$rodada}", [
            'tipo' => 'envio_reaberto', 'envio_id' => $envio->id, 'rodada' => $rodada + 1, 'motivo' => $motivo, 'antes' => $antes,
        ], $usuarioId);
    }

    // ---- por dentro -----------------------------------------------------------------------------

    /** @param  \Closure(EnvioCampo): void  $faz */
    private function acao(int $usuarioId, int $fazendaId, int $envioId, \Closure $faz): EnvioCampo
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);
        $hoje = HojeDaFazenda::de($fazendaId);

        return DB::transaction(function () use ($fazendaId, $envioId, $faz, $hoje) {
            $envio = $this->travar($fazendaId, $envioId);
            self::conferirAValidar($envio, $hoje);
            $faz($envio);

            return $envio->fresh();
        });
    }

    private function travar(int $fazendaId, int $envioId): EnvioCampo
    {
        $envio = app(Travas::class)->envio($envioId);
        if ($envio === null || (int) $envio->fazenda_id !== $fazendaId) {
            throw new DomainException('Envio não encontrado.');
        }

        return $envio;
    }

    private function soOcorrencia(EnvioCampo $envio): void
    {
        if ($envio->tipo !== 'ocorrencia') {
            throw new DomainException('Este envio é uma pesagem: valide ou descarte.');
        }
    }

    /** @param array<string, mixed> $campos @param array<string, mixed> $payload */
    private function resolver(EnvioCampo $envio, string $situacao, int $usuarioId, array $campos, array $payload): void
    {
        $envio->update($campos + ['situacao' => $situacao, 'resolvido_por' => $usuarioId, 'resolvido_em' => now()]);

        $tipo = ['validado' => 'envio_validado', 'relato' => 'envio_relato', 'juntado' => 'envio_juntado', 'descartado' => 'envio_descartado'][$situacao];
        $this->registrarEvento($tipo, (int) $envio->fazenda_id, "envio-{$envio->id}:{$situacao}-{$envio->rodada}", [
            'tipo' => $tipo, 'envio_id' => $envio->id, 'rodada' => (int) $envio->rodada, 'envio_tipo' => $envio->tipo,
        ] + $payload, $usuarioId);
    }
}
