<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\AbreSessaoDoSite;
use App\Http\Controllers\Controller;
use App\Models\Motorista;
use App\Services\Acesso;
use App\Services\AuthService;
use App\Services\TermosService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Thin wrapper — nenhuma regra de domínio aqui (SCHEMA-CONTRATO-
 * AUTENTICACAO.md §5). Toda decisão real mora em AuthService.
 */
class AuthController extends Controller
{
    use AbreSessaoDoSite;

    public function __construct(private readonly AuthService $auth, private readonly TermosService $termos) {}

    public function login(Request $request)
    {
        $dados = $request->validate([
            'identificador' => ['required', 'string'],
            'senha' => ['required', 'string'],
        ]);

        $usuario = $this->auth->login($dados['identificador'], $dados['senha']);

        // DA11 (A12): sem token. A chave de acesso é o cookie de sessão
        // httpOnly; só o endereço do site (SANCTUM_STATEFUL_DOMAINS) tem sessão.
        if ($recusa = $this->recusaDeOrigem($request)) {
            return $recusa;
        }

        $this->abrirSessao($request, $usuario);

        return response()->json(['usuario' => $usuario->carregarPapeisAtivos()]);
    }

    /** Só planta o cookie XSRF-TOKEN (o middleware do Sanctum faz isso); o site chama antes do login. */
    public function csrf()
    {
        return response()->noContent();
    }

    public function logout(Request $request)
    {
        $this->auth->logout($request->user());

        if ($request->hasSession()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json(['sucesso' => true]);
    }

    public function eu(Request $request, Acesso $acesso)
    {
        return response()->json([
            'usuario' => $request->user()->carregarPapeisAtivos(),
            // DA11: as fazendas da pessoa, para o seletor do site (papel ativo, fazenda não apagada).
            'fazendas' => $acesso->fazendasDe($request->user()->id),
            // DE15: a conta de motorista (sem fazenda): o site a manda para `/motorista`, e não para `/criar-fazenda`.
            'motorista' => ($motorista = Motorista::where('usuario_id', $request->user()->id)->first()) === null ? null : [
                'status' => $motorista->status,
                'motivo_reprovacao' => $motorista->status === 'reprovado' ? $motorista->motivo_reprovacao : null,
            ],
            // DA8: o site manda a pessoa para o aceite quando a versão atual ainda não foi aceita.
            'termos_pendentes' => $this->termos->pendente($request->user()),
        ]);
    }
}
