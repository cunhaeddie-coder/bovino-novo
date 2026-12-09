<?php

namespace App\Services;

use App\Models\AceiteTermos;
use App\Models\Usuario;
use App\Support\TextoDosTermos;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Termos e o porteiro dos termos (DA8, item 3). A versão atual vem de `config('bovino.termos.versao')`. O aceite guarda
 * a versão, o sha256 de cada texto, o endereço e o navegador, e o fato vai para o histórico da conta. Repetir não duplica.
 */
class TermosService
{
    public const MENSAGEM_VERSAO = 'Os termos mudaram. Leia a versão atual.';

    public function __construct(private readonly HistoricoDaConta $historico) {}

    public function versaoAtual(): string
    {
        return (string) config('bovino.termos.versao');
    }

    /** @return array<string, mixed> */
    public function ler(): array
    {
        $versao = $this->versaoAtual();

        return [
            'versao' => $versao,
            'publicado_em' => (string) config('bovino.termos.publicado_em'),
            'homologacao' => str_contains($versao, 'homologacao'),
            'termos' => TextoDosTermos::ler($versao, TextoDosTermos::TERMOS),
            'privacidade' => TextoDosTermos::ler($versao, TextoDosTermos::PRIVACIDADE),
        ];
    }

    /** A conta ainda não aceitou a versão atual (conta sem aceite nenhum também está pendente). */
    public function pendente(Usuario $conta): bool
    {
        return ! AceiteTermos::where('usuario_id', $conta->id)->where('versao', $this->versaoAtual())->exists();
    }

    /** @return AceiteTermos o aceite da versão atual (o que já existia, se a conta repetiu) */
    public function aceitar(Usuario $conta, ?string $versao): AceiteTermos
    {
        if ($versao !== $this->versaoAtual()) {
            throw new DomainException(self::MENSAGEM_VERSAO);
        }

        return DB::transaction(function () use ($conta) {
            // A linha da conta põe os aceites da mesma conta em fila: sem ela, 3 ou mais aceites ao mesmo tempo davam deadlock (1213) no lockForUpdate do catch da UNIQUE.
            Usuario::lockForUpdate()->findOrFail($conta->id);

            return $this->gravarAceite($conta);
        });
    }

    /**
     * Grava o aceite da versão atual e o evento `termos_aceitos`, se ainda não houver. Chamar dentro da transação da
     * ação (o cadastro grava junto com a conta). A UNIQUE (conta, versão) segura dois aceites ao mesmo tempo.
     */
    public function gravarAceite(Usuario $conta): AceiteTermos
    {
        $versao = $this->versaoAtual();
        $existente = AceiteTermos::where('usuario_id', $conta->id)->where('versao', $versao)->first();
        if ($existente !== null) {
            return $existente;
        }

        $requisicao = request();
        try {
            // Savepoint: a UNIQUE violada não pode derrubar a transação de quem chamou.
            $aceite = DB::transaction(fn () => AceiteTermos::create([
                'usuario_id' => $conta->id,
                'versao' => $versao,
                'hash_termos' => TextoDosTermos::hash($versao, TextoDosTermos::TERMOS),
                'hash_privacidade' => TextoDosTermos::hash($versao, TextoDosTermos::PRIVACIDADE),
                'aceito_em' => now(),
                'ip' => $requisicao?->ip(),
                'user_agent' => $requisicao?->userAgent() === null ? null : mb_substr($requisicao->userAgent(), 0, 255),
            ]));
        } catch (QueryException $erro) {
            if ($erro->getCode() === '23000') {
                // Com trava: a leitura sem trava, numa transação já aberta, lê a foto de antes do outro aceite gravar (MySQL, REPEATABLE READ).
                return AceiteTermos::where('usuario_id', $conta->id)->where('versao', $versao)->lockForUpdate()->firstOrFail();
            }
            throw $erro;
        }

        $this->historico->registrar($conta, $conta, 'termos_aceitos', ['versao' => $versao]);

        return $aceite;
    }
}
