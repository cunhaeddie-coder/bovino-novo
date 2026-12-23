<?php

namespace App\Services;

use App\Models\Fazenda;
use App\Models\Notificacao;
use App\Models\Papel;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Os avisos do sino (AVI1, DQ7). Quem recebe é decidido na criação: uma linha por pessoa, com o texto pronto. A
 * `chave_do_aviso` (o fato e a pessoa) é única no banco: o mesmo fato reprocessado não cria outro aviso. A lista é da
 * pessoa, não da fazenda, e o aviso ao administrador (INV-066, sem `usuario_id`) nunca entra nela.
 */
class Avisos
{
    public const POR_PAGINA = 20;

    /** AS1: o visto há mais de 90 dias sai da lista pela leitura; nada é apagado. O não visto nunca sai. */
    public const DIAS_DO_VISTO_NA_LISTA = 90;

    /**
     * Um aviso para cada pessoa da lista. `$fato` identifica o que aconteceu (ex.: `verificacao-suspensa-7`).
     *
     * @param  array<int, int>  $usuarioIds
     * @return int quantos avisos nasceram agora
     */
    public function criar(array $usuarioIds, string $fato, string $tipo, string $mensagem, string $link, ?int $fazendaId = null): int
    {
        $criados = 0;
        foreach (array_unique($usuarioIds) as $usuarioId) {
            try {
                Notificacao::create([
                    'usuario_id' => $usuarioId,
                    'para_administrador' => false,
                    'tipo' => $tipo,
                    'mensagem' => $mensagem,
                    'link' => $link,
                    'fazenda_id' => $fazendaId,
                    'chave_do_aviso' => "{$fato}:u{$usuarioId}",
                ]);
                $criados++;
            } catch (UniqueConstraintViolationException) {
                // O fato foi reprocessado: o aviso desta pessoa já existe.
            }
        }

        return $criados;
    }

    /** O Marketplace: o dono e o gerente ativos da fazenda que precisa agir (nunca o vaqueiro). */
    public function aosQueOperam(int $fazendaId, string $fato, string $tipo, string $mensagem, string $link): int
    {
        $pessoas = Papel::ativos()
            ->where('fazenda_id', $fazendaId)
            ->whereIn('papel', Papel::QUEM_OPERA)
            ->whereIn('fazenda_id', Fazenda::naoApagadas()->select('id'))
            ->pluck('usuario_id')->all();

        return $this->criar($pessoas, $fato, $tipo, $mensagem, $link, $fazendaId);
    }

    /** A verificação: os donos ativos das fazendas do titular, um aviso por pessoa; o aviso é do titular, sem fazenda. */
    public function aosDonosDoTitular(int $titularId, string $fato, string $tipo, string $mensagem, string $link): int
    {
        $pessoas = Papel::ativos()
            ->where('papel', 'dono')
            ->whereIn('fazenda_id', Fazenda::naoApagadas()->where('titular_id', $titularId)->select('id'))
            ->pluck('usuario_id')->all();

        return $this->criar($pessoas, $fato, $tipo, $mensagem, $link);
    }

    /**
     * Do mais novo ao mais antigo, de 20 em 20. A página seguinte pede o que é anterior ao último id recebido: um aviso
     * que chega no meio não repete nem empurra nada.
     *
     * @return array{avisos: array<int, array<string, mixed>>, nao_vistos: int, proximo: ?int}
     */
    public function lista(int $usuarioId, ?int $antesDe = null): array
    {
        $limite = now()->subDays(self::DIAS_DO_VISTO_NA_LISTA);

        $linhas = $this->daPessoa($usuarioId)
            ->where(fn ($q) => $q->whereNull('lida_em')->orWhere('lida_em', '>=', $limite))
            ->when($antesDe !== null, fn ($q) => $q->where('id', '<', $antesDe))
            ->with('fazenda:id,nome')
            ->orderByDesc('id')
            ->limit(self::POR_PAGINA + 1)
            ->get();

        $pagina = $linhas->take(self::POR_PAGINA);

        return [
            'avisos' => $pagina->map(fn (Notificacao $aviso) => [
                'id' => $aviso->id,
                'tipo' => $aviso->tipo,
                'mensagem' => $aviso->mensagem,
                'link' => $aviso->link,
                'fazenda_id' => $aviso->fazenda_id,
                'fazenda_nome' => $aviso->fazenda?->nome,
                'criado_em' => $aviso->created_at->toIso8601String(),
                'visto_em' => $aviso->lida_em?->toIso8601String(),
            ])->values()->all(),
            'nao_vistos' => $this->naoVistos($usuarioId),
            'proximo' => $linhas->count() > self::POR_PAGINA ? $pagina->last()->id : null,
        ];
    }

    public function marcarTodosVistos(int $usuarioId): void
    {
        $this->daPessoa($usuarioId)->whereNull('lida_em')->update(['lida_em' => now()]);
    }

    /** @return bool `false` se o aviso não é da pessoa (ou não existe). O que já foi visto guarda o primeiro instante. */
    public function marcarVisto(int $usuarioId, int $avisoId): bool
    {
        if (! $this->daPessoa($usuarioId)->whereKey($avisoId)->exists()) {
            return false;
        }

        $this->daPessoa($usuarioId)->whereKey($avisoId)->whereNull('lida_em')->update(['lida_em' => now()]);

        return true;
    }

    public function naoVistos(int $usuarioId): int
    {
        return $this->daPessoa($usuarioId)->whereNull('lida_em')->count();
    }

    private function daPessoa(int $usuarioId)
    {
        return Notificacao::query()->where('usuario_id', $usuarioId)->where('para_administrador', false);
    }
}
