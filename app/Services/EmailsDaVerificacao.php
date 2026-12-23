<?php

namespace App\Services;

use App\Mail\VerificacaoSuspensa;
use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\SuspensaoDeVerificacao;
use App\Support\MotivoDaSuspensao;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * O e-mail da suspensão (SV1). Sempre chamado DEPOIS do commit, e nunca desfaz o fato: o e-mail que falha só deixa uma linha
 * no registro, como no `EmailsDoFrete`.
 */
class EmailsDaVerificacao
{
    public function suspensa(SuspensaoDeVerificacao $suspensao): void
    {
        try {
            $mail = new VerificacaoSuspensa($suspensao->titular_id, (string) $suspensao->titular->nome, MotivoDaSuspensao::texto($suspensao->motivo));
            $destinos = $this->quemRecebe($suspensao);
        } catch (Throwable $erro) {
            Log::warning('Falha ao montar o e-mail VerificacaoSuspensa: '.$erro->getMessage());

            return;
        }

        foreach ($destinos as $destino) {
            try {
                Mail::to($destino)->send(clone $mail);
            } catch (Throwable $erro) {
                Log::warning('Falha ao enviar o e-mail VerificacaoSuspensa: '.$erro->getMessage());
            }
        }
    }

    /**
     * VP1 = A: quem fez o envio. SQ3 = A: se já não é dono de nenhuma fazenda do titular, os donos de hoje, um por pessoa.
     *
     * @return list<string>
     */
    private function quemRecebe(SuspensaoDeVerificacao $suspensao): array
    {
        $donos = Papel::ativos()->where('papel', 'dono')
            ->whereIn('fazenda_id', Fazenda::naoApagadas()->where('titular_id', $suspensao->titular_id)->select('id'))
            ->with('usuario')->get()->unique('usuario_id');

        $quemEnviou = $donos->firstWhere('usuario_id', $suspensao->envio->usuario_id);

        return ($quemEnviou !== null ? collect([$quemEnviou]) : $donos)
            ->map(fn (Papel $p) => $p->usuario?->email)->filter()->unique()->values()->all();
    }
}
