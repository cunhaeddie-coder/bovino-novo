<?php

namespace App\Services\Campo;

use App\Models\Animal;
use App\Models\EnvioCampo;
use App\Models\Lote;
use App\Models\Piquete;
use App\Services\Acesso;
use App\Support\Rebanho\UltimoPeso;
use DomainException;

/**
 * As leituras da tela de campo (E4-A7.05, LVQ10): a lista de animais com a lista FECHADA de campos (nenhum valor em dinheiro, VQ1), os
 * lotes e os piquetes; "Meus envios" (só os da conta, 30 dias); e, para quem opera, "A validar" e "Resolvidos". Só lê.
 */
class LeiturasDoCampo
{
    public const POR_PAGINA = 20;

    public const DIAS_DOS_MEUS_ENVIOS = 30;

    /** @return array{animais: list<array<string, mixed>>, lotes: list<array<string, mixed>>, piquetes: list<array<string, mixed>>, gerado_em: string} */
    public function animais(int $usuarioId, int $fazendaId): array
    {
        app(Acesso::class)->garantirCampo($usuarioId, $fazendaId);

        $animais = Animal::where('fazenda_id', $fazendaId)->where('status', 'ativo')->orderBy('id')
            ->get(['id', 'identificacao', 'nome', 'sexo', 'categoria', 'raca', 'lote_id', 'piquete_id']);
        $lotes = Lote::where('fazenda_id', $fazendaId)->whereNull('desfeito_em')->orderBy('nome')->orderBy('id')->get(['id', 'nome']);
        $piquetes = Piquete::where('fazenda_id', $fazendaId)->whereNull('arquivado_em')->orderBy('nome')->orderBy('id')->get(['id', 'nome']);
        $pesos = UltimoPeso::de($animais->pluck('id')->all());
        $loteDe = $lotes->keyBy('id');
        $piqueteDe = $piquetes->keyBy('id');
        $contagem = $animais->whereNotNull('lote_id')->countBy('lote_id');

        return [
            'animais' => $animais->map(fn (Animal $a) => [
                'id' => (int) $a->id,
                'identificacao' => $a->identificacao,
                'nome' => $a->nome,
                'sexo' => $a->sexo,
                'categoria' => $a->categoria,
                'raca' => $a->raca,
                'lote' => $loteDe->has($a->lote_id) ? ['id' => (int) $a->lote_id, 'nome' => $loteDe->get($a->lote_id)->nome] : null,
                'piquete' => $piqueteDe->has($a->piquete_id) ? ['id' => (int) $a->piquete_id, 'nome' => $piqueteDe->get($a->piquete_id)->nome] : null,
                'ultimo_peso' => $pesos[(int) $a->id] ?? null,
            ])->values()->all(),
            'lotes' => $lotes->filter(fn (Lote $l) => $contagem->has($l->id))->map(fn (Lote $l) => ['id' => (int) $l->id, 'nome' => $l->nome, 'animais' => (int) $contagem->get($l->id)])->values()->all(),
            'piquetes' => $piquetes->map(fn (Piquete $p) => ['id' => (int) $p->id, 'nome' => $p->nome])->values()->all(),
            'gerado_em' => now()->toIso8601String(),
        ];
    }

    /** @return array{envios: list<array<string, mixed>>} */
    public function meusEnvios(int $usuarioId, int $fazendaId): array
    {
        app(Acesso::class)->garantirCampo($usuarioId, $fazendaId);

        $desde = now()->subDays(self::DIAS_DOS_MEUS_ENVIOS);
        $envios = EnvioCampo::where('fazenda_id', $fazendaId)->where('usuario_id', $usuarioId)->where('created_at', '>=', $desde)
            ->orderByDesc('created_at')->orderByDesc('id')->get();

        return ['envios' => ApresentaEnvio::lista($envios)];
    }

    /**
     * "A validar" (`a_validar`) ou "Resolvidos" (`resolvidos`), em páginas de 20, do mais antigo (a validar) ou do mais novo (resolvidos).
     *
     * @return array{envios: list<array<string, mixed>>, pagina: int, ha_mais: bool}
     */
    public function paraValidar(int $usuarioId, int $fazendaId, string $pilula, int $pagina): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);
        if (! in_array($pilula, ['a_validar', 'resolvidos'], true)) {
            throw new DomainException('Escolha a lista: A validar ou Resolvidos.');
        }
        $pagina = max(1, $pagina);

        $consulta = EnvioCampo::where('fazenda_id', $fazendaId);
        $consulta = $pilula === 'a_validar'
            ? $consulta->where('situacao', 'a_validar')->orderBy('created_at')->orderBy('id')
            : $consulta->where('situacao', '!=', 'a_validar')->orderByDesc('resolvido_em')->orderByDesc('id');
        $linhas = $consulta->skip(($pagina - 1) * self::POR_PAGINA)->take(self::POR_PAGINA + 1)->get();

        return ['envios' => ApresentaEnvio::lista($linhas->take(self::POR_PAGINA)), 'pagina' => $pagina, 'ha_mais' => $linhas->count() > self::POR_PAGINA];
    }

    /** @return array{envio: array<string, mixed>} */
    public function envio(int $usuarioId, int $fazendaId, int $envioId): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        $envio = EnvioCampo::where('fazenda_id', $fazendaId)->where('id', $envioId)->first();
        if ($envio === null) {
            throw new DomainException('Envio não encontrado.');
        }

        return ['envio' => ApresentaEnvio::um($envio)];
    }
}
