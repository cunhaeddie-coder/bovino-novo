<?php

namespace App\Services;

use App\Exceptions\FazendaNaoEncontrada;
use App\Models\Convite;
use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\DocumentoBrasileiro;
use App\Support\Genero;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * A equipe da fazenda (DA14, item 5): listar, tirar, tornar produtor e sair. Só o dono lista, tira e torna; dono ou gerente sai.
 * Toda ação que grava começa a transação com a trava exclusiva da fazenda (a primeira consulta) e confere o `Acesso` de novo depois
 * dela; a ordem é fazenda, papéis, convites. O papel encerrado nunca se apaga: o acesso acaba na próxima requisição da pessoa.
 * O código do papel continua `dono`; o que a pessoa lê vem do `Genero` (PR1 a PR3).
 */
class EquipeService
{
    use RegistraEventoDominio;

    public function __construct(private readonly FazendaService $fazendas) {}

    /**
     * O documento da equipe (DA14). O titular vai inteiro ao dono (P6).
     *
     * @return array<string, mixed>
     */
    public function listar(int $usuarioId, int $fazendaId): array
    {
        app(Acesso::class)->garantirDono($usuarioId, $fazendaId);

        $fazenda = Fazenda::with('titular')->findOrFail($fazendaId);
        $motivo = $this->fazendas->motivoDeNaoPoderApagar($fazendaId, $usuarioId);

        $pessoas = Papel::ativos()->where('fazenda_id', $fazendaId)->with('usuario')->orderBy('id')->get()
            ->map(fn (Papel $papel) => [
                'papel_id' => $papel->id,
                'nome' => $papel->usuario->nome,
                'email' => $papel->usuario->email,
                'papel' => $papel->papel,
                'genero' => $papel->usuario->genero,
                'desde' => $papel->created_at?->toIso8601String(),
                'voce' => $papel->usuario_id === $usuarioId,
            ])->values()->all();

        $convites = Convite::pendentes()->where('fazenda_id', $fazendaId)->orderBy('id')->get()
            ->map(fn (Convite $convite) => self::apresentarConvite($convite))->values()->all();

        return [
            'fazenda' => [
                'id' => $fazenda->id,
                'nome' => $fazenda->nome,
                'estado' => $fazenda->estado,
                'fuso' => $fazenda->fuso,
                'titular' => $fazenda->titular === null ? null : [
                    'id' => $fazenda->titular->id,
                    'nome' => $fazenda->titular->nome,
                    'tipo' => $fazenda->titular->tipo_documento,
                    'documento' => DocumentoBrasileiro::formatar($fazenda->titular->documento),
                ],
                'pode_apagar' => $motivo === null,
                'motivo_nao_pode_apagar' => $motivo,
            ],
            'pessoas' => $pessoas,
            'convites' => $convites,
        ];
    }

    /** O convite como a lista e as respostas o mostram (sem o token, que só existe no e-mail). */
    public static function apresentarConvite(Convite $convite): array
    {
        return [
            'id' => $convite->id,
            'nome' => $convite->nome,
            'email' => $convite->email,
            'papel' => $convite->papel,
            'enviado_em' => ($convite->reenviado_em ?? $convite->created_at)?->toIso8601String(),
            'expira_em' => $convite->expira_em->toIso8601String(),
            'vencido' => $convite->vencido(),
        ];
    }

    /** Tirar o gerente (PR1: um produtor não tira outro). Ninguém se tira: quem quer ir embora sai. */
    public function tirar(int $usuarioId, int $fazendaId, int $papelId): void
    {
        app(Acesso::class)->garantirDono($usuarioId, $fazendaId);

        DB::transaction(function () use ($usuarioId, $fazendaId, $papelId) {
            $this->travarDoDono($usuarioId, $fazendaId);
            $alvo = $this->papelAtivoDaFazenda($fazendaId, $papelId);

            if ($alvo->usuario_id === $usuarioId) {
                throw new DomainException('Para sair, use "Sair desta fazenda".');
            }
            if ($alvo->papel === 'dono') {
                $produtor = Genero::mencaoGeral('dono');

                throw new DomainException("Um {$produtor} não tira outro {$produtor}.");
            }

            $alvo->update(['ativo' => null, 'encerrado_em' => now(), 'encerrado_por_id' => $usuarioId, 'motivo_encerramento' => 'tirado']);

            $this->registrarEvento('membro_tirado', $fazendaId, "papel-{$alvo->id}-tirado", [
                'tipo' => 'membro_tirado', 'papel_id' => $alvo->id, 'usuario_id' => $alvo->usuario_id, 'papel' => $alvo->papel,
            ], $usuarioId);
        }, 3);
    }

    /** Tornar produtor o gerente: o papel de gerente se encerra com `papel_alterado` e nasce o de dono. Ninguém muda o próprio. */
    public function tornarDono(int $usuarioId, int $fazendaId, int $papelId): void
    {
        app(Acesso::class)->garantirDono($usuarioId, $fazendaId);

        // AL8: a conta de quem é promovido se trava antes da fazenda (a ordem de sempre: conta, fazenda). Quem é só se sabe lendo o papel,
        // então a leitura vem antes da transação e se repete sob as travas; se mudou nesse meio tempo, a recusa é a uniforme (INV-029).
        $alvoId = $this->papelAtivoDaFazenda($fazendaId, $papelId)->usuario_id;

        DB::transaction(function () use ($usuarioId, $fazendaId, $papelId, $alvoId) {
            app(Travas::class)->conta($alvoId);
            $this->travarDoDono($usuarioId, $fazendaId);
            $antigo = $this->papelAtivoDaFazenda($fazendaId, $papelId);
            if ($antigo->usuario_id !== $alvoId) {
                throw new FazendaNaoEncontrada;
            }

            if ($antigo->usuario_id === $usuarioId) {
                throw new DomainException('Ninguém muda o próprio papel.');
            }
            if ($antigo->papel === 'vaqueiro') {
                $produtor = Genero::mencaoGeral('dono');

                throw new DomainException("Só o gerente se torna {$produtor} por aqui.");
            }
            if ($antigo->papel !== 'gerente') {
                $produtor = Genero::mencaoGeral('dono');

                throw new DomainException("Esta pessoa já tem o papel de {$produtor}.");
            }

            // AL8: quem é gerente de outra fazenda não vira dono desta. A frase não diz de qual fazenda (INV-029): o dono que promove
            // não pode saber onde a pessoa trabalha. A segunda frase diz o caminho (GB7, escolha do produtor em 14/12/2026).
            if ($this->fazendas->fazendaOndeEGerente($antigo->usuario_id, $fazendaId) !== null) {
                $produtor = Genero::mencaoGeral('dono');

                throw new DomainException("Não dá para tornar esta pessoa {$produtor} por aqui. Para ser {$produtor}, ela precisa de uma conta com outro e-mail.");
            }

            $antigo->update(['ativo' => null, 'encerrado_em' => now(), 'encerrado_por_id' => $usuarioId, 'motivo_encerramento' => 'papel_alterado']);
            $novo = Papel::create([
                'usuario_id' => $antigo->usuario_id, 'fazenda_id' => $fazendaId, 'papel' => 'dono', 'concedido_por_id' => $usuarioId,
            ]);

            $this->registrarEvento('papel_alterado', $fazendaId, "papel-{$antigo->id}-alterado", [
                'tipo' => 'papel_alterado', 'usuario_id' => $antigo->usuario_id, 'papel_id_antigo' => $antigo->id, 'papel_id_novo' => $novo->id,
                'de' => 'gerente', 'para' => 'dono',
            ], $usuarioId);
        }, 3);
    }

    /**
     * Sair da fazenda (dono, gerente ou vaqueiro). O último dono ativo não sai: a frase da PR2, pelo gênero de quem pede. O acesso acaba na
     * próxima requisição da pessoa.
     */
    public function sair(int $usuarioId, int $fazendaId): void
    {
        app(Acesso::class)->garantirCampo($usuarioId, $fazendaId);

        DB::transaction(function () use ($usuarioId, $fazendaId) {
            $fazenda = app(Travas::class)->fazendaExclusiva($fazendaId);
            if ($fazenda === null || $fazenda->apagada_em !== null) {
                throw new FazendaNaoEncontrada;
            }
            app(Acesso::class)->garantirCampo($usuarioId, $fazendaId);

            $meu = Papel::ativos()->where('fazenda_id', $fazendaId)->where('usuario_id', $usuarioId)->firstOrFail();

            if ($meu->papel === 'dono' && ! Papel::ativos()->where('fazenda_id', $fazendaId)->where('papel', 'dono')->where('usuario_id', '!=', $usuarioId)->exists()) {
                $unico = Genero::unico('dono', Usuario::whereKey($usuarioId)->value('genero'));
                $produtor = Genero::mencaoGeral('dono');

                throw new DomainException("Você é {$unico} desta fazenda. Passe o papel de {$produtor} a outra pessoa antes de sair, ou apague a fazenda se ela estiver vazia.");
            }

            $meu->update(['ativo' => null, 'encerrado_em' => now(), 'encerrado_por_id' => $usuarioId, 'motivo_encerramento' => 'saiu']);

            $this->registrarEvento('membro_saiu', $fazendaId, "papel-{$meu->id}-saiu", [
                'tipo' => 'membro_saiu', 'papel_id' => $meu->id, 'usuario_id' => $usuarioId, 'papel' => $meu->papel,
            ], $usuarioId);
        }, 3);
    }

    /** A primeira consulta da transação: a fazenda, exclusiva. Depois dela, o `Acesso` de novo (DA14). */
    private function travarDoDono(int $usuarioId, int $fazendaId): void
    {
        $fazenda = app(Travas::class)->fazendaExclusiva($fazendaId);
        if ($fazenda === null || $fazenda->apagada_em !== null) {
            throw new FazendaNaoEncontrada;
        }
        app(Acesso::class)->garantirDono($usuarioId, $fazendaId);
    }

    /** O papel ativo da fazenda; o que não existe, é de outra fazenda ou já se encerrou recebe a recusa uniforme (INV-029). */
    private function papelAtivoDaFazenda(int $fazendaId, int $papelId): Papel
    {
        return Papel::ativos()->where('fazenda_id', $fazendaId)->where('id', $papelId)->first() ?? throw new FazendaNaoEncontrada;
    }
}
