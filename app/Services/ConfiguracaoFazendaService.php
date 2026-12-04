<?php

namespace App\Services;

use App\Models\ConfiguracaoFazenda;
use App\Models\ConfiguracaoFazendaHistorico;
use App\Models\Piquete;
use App\Models\TipoPastagem;
use App\Models\Usuario;
use App\Services\Concerns\RegistraEventoDominio;
use Carbon\Carbon;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Configurações da fazenda (DAp4): a unidade de área, a capacidade, como cada
 * categoria conta e os tipos de pastagem. Cada gravação muda um assunto só e
 * grava uma linha de histórico (a chave de idempotência mora nela) e um
 * evento, na mesma transação. Gravar sem mudança não cria linha nem evento.
 */
class ConfiguracaoFazendaService
{
    use RegistraEventoDominio;

    private const CAMPOS_UNIDADE = ['unidade_area', 'unidade_area_nome', 'unidade_area_hectares'];

    private const CAMPOS_CAPACIDADE = ['capacidade_estacao', 'meses_seca'];

    private const CAMPOS_CATEGORIAS = ['conta_bezerro', 'conta_jovem'];

    /** @return array{pastagem: array<string, mixed>, tipos_pastagem: array<int, array<string, mixed>>, faltam: array<int, string>} */
    public function ler(int $usuarioId, int $fazendaId): array
    {
        $this->garantirRelacaoComFazenda($usuarioId, $fazendaId);

        $tipos = TipoPastagem::where('fazenda_id', $fazendaId)->orderBy('nome')->orderBy('id')->get()
            ->map(fn (TipoPastagem $t) => $this->apresentarTipo($t))->values()->all();

        return $this->estado($fazendaId) + ['tipos_pastagem' => $tipos];
    }

    /** @return array<int, array<string, mixed>> */
    public function historico(int $usuarioId, int $fazendaId): array
    {
        $this->garantirRelacaoComFazenda($usuarioId, $fazendaId);

        $linhas = ConfiguracaoFazendaHistorico::with('usuario:id,nome')
            ->where('fazenda_id', $fazendaId)->orderByDesc('id')->get();

        $ids = $linhas->where('assunto', 'tipo_pastagem')
            ->map(fn ($h) => $h->alteracoes['tipo_pastagem_id'] ?? null)->filter()->unique()->all();
        $tipos = TipoPastagem::where('fazenda_id', $fazendaId)->whereIn('id', $ids)->get()->keyBy('id');

        return $linhas->map(function (ConfiguracaoFazendaHistorico $h) use ($tipos) {
            $tipo = $h->assunto === 'tipo_pastagem' ? $tipos->get($h->alteracoes['tipo_pastagem_id'] ?? 0) : null;

            return [
                'id' => $h->id,
                'assunto' => $h->assunto,
                'alteracoes' => $h->alteracoes,
                'usuario' => $h->usuario?->nome,
                'em' => $this->iso($h->created_at),
                'tipo_pastagem' => $tipo ? ['id' => $tipo->id, 'nome' => $tipo->nome] : null,
            ];
        })->values()->all();
    }

    /**
     * @param  array<string, mixed>  $campos
     * @return array{reenvio_detectado: bool, pastagem: array<string, mixed>, faltam: array<int, string>}
     */
    public function gravarPastagem(int $usuarioId, int $fazendaId, array $campos, string $chave): array
    {
        $this->garantirRelacaoComFazenda($usuarioId, $fazendaId);
        $this->garantirChave($chave);

        if ($this->historicoDaChave($fazendaId, $chave)) {
            return ['reenvio_detectado' => true] + $this->estado($fazendaId);
        }

        [$assunto, $novos] = $this->interpretar($campos);

        try {
            DB::transaction(function () use ($usuarioId, $fazendaId, $chave, $assunto, $novos) {
                $linha = ConfiguracaoFazenda::where('fazenda_id', $fazendaId)->lockForUpdate()->first();
                $antes = $this->valores($linha);

                $alteracoes = [];
                foreach ($novos as $campo => $depois) {
                    if (! $this->iguais($antes[$campo], $depois)) {
                        $alteracoes[$campo] = [$antes[$campo], $depois];
                    }
                }
                if ($alteracoes === []) {
                    return;
                }

                $linha ??= new ConfiguracaoFazenda(['fazenda_id' => $fazendaId]);
                $linha->fill(array_map(fn ($par) => $par[1], $alteracoes))->save();

                ConfiguracaoFazendaHistorico::create([
                    'fazenda_id' => $fazendaId, 'usuario_id' => $usuarioId, 'assunto' => $assunto,
                    'alteracoes' => $alteracoes, 'chave_idempotencia' => $chave,
                ]);
                $this->registrarEvento('configuracao_fazenda_alterada', $fazendaId, $chave, [
                    'tipo' => 'configuracao_fazenda_alterada', 'fazenda_id' => $fazendaId,
                    'assunto' => $assunto, 'alteracoes' => $alteracoes,
                ]);
            });
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e) && $this->historicoDaChave($fazendaId, $chave)) {
                return ['reenvio_detectado' => true] + $this->estado($fazendaId);
            }
            throw $e;
        }

        return ['reenvio_detectado' => false] + $this->estado($fazendaId);
    }

    /** @return array{reenvio_detectado: bool, tipo: array<string, mixed>} */
    public function criarTipo(int $usuarioId, int $fazendaId, string $nome, string $chave): array
    {
        $this->garantirRelacaoComFazenda($usuarioId, $fazendaId);
        $this->garantirChave($chave);

        if ($h = $this->historicoDaChave($fazendaId, $chave)) {
            return ['reenvio_detectado' => true, 'tipo' => $this->apresentarTipo($this->tipoDaFazenda($fazendaId, (int) ($h->alteracoes['tipo_pastagem_id'] ?? 0)))];
        }

        $nome = $this->normalizarNome($nome);

        try {
            $tipo = DB::transaction(function () use ($usuarioId, $fazendaId, $chave, $nome) {
                $this->garantirNomeLivre($fazendaId, $nome, null);
                $tipo = TipoPastagem::create(['fazenda_id' => $fazendaId, 'nome' => $nome]);

                $this->gravarHistoricoDoTipo($usuarioId, $fazendaId, $chave, ['tipo_pastagem_id' => $tipo->id, 'nome' => [null, $nome]]);
                $this->registrarEvento('tipo_pastagem_criado', $fazendaId, $chave, [
                    'tipo' => 'tipo_pastagem_criado', 'fazenda_id' => $fazendaId, 'tipo_pastagem_id' => $tipo->id, 'nome' => $nome,
                ]);

                return $tipo;
            });
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                if ($h = $this->historicoDaChave($fazendaId, $chave)) {
                    return ['reenvio_detectado' => true, 'tipo' => $this->apresentarTipo($this->tipoDaFazenda($fazendaId, (int) ($h->alteracoes['tipo_pastagem_id'] ?? 0)))];
                }
                throw new DomainException('Já existe um tipo com este nome.');
            }
            throw $e;
        }

        return ['reenvio_detectado' => false, 'tipo' => $this->apresentarTipo($tipo)];
    }

    /** @return array{reenvio_detectado: bool, tipo: array<string, mixed>} */
    public function renomearTipo(int $usuarioId, int $fazendaId, int $tipoId, string $nome, string $chave): array
    {
        $this->garantirRelacaoComFazenda($usuarioId, $fazendaId);
        $this->garantirChave($chave);

        if ($this->historicoDaChave($fazendaId, $chave)) {
            return ['reenvio_detectado' => true, 'tipo' => $this->apresentarTipo($this->tipoDaFazenda($fazendaId, $tipoId))];
        }

        $nome = $this->normalizarNome($nome);

        return $this->agirNoTipo($fazendaId, $tipoId, $chave, function (TipoPastagem $tipo) use ($usuarioId, $fazendaId, $chave, $nome) {
            if ($tipo->nome === $nome) {
                return;
            }
            $this->garantirNomeLivre($fazendaId, $nome, $tipo->id);
            $antes = $tipo->nome;
            $tipo->forceFill(['nome' => $nome])->save();

            $this->gravarHistoricoDoTipo($usuarioId, $fazendaId, $chave, ['tipo_pastagem_id' => $tipo->id, 'nome' => [$antes, $nome]]);
            $this->registrarEvento('tipo_pastagem_renomeado', $fazendaId, $chave, [
                'tipo' => 'tipo_pastagem_renomeado', 'fazenda_id' => $fazendaId, 'tipo_pastagem_id' => $tipo->id, 'antes' => $antes, 'depois' => $nome,
            ]);
        });
    }

    /** @return array{reenvio_detectado: bool, tipo: array<string, mixed>} */
    public function arquivarTipo(int $usuarioId, int $fazendaId, int $tipoId, string $chave): array
    {
        return $this->mudarArquivamento($usuarioId, $fazendaId, $tipoId, $chave, true);
    }

    /** @return array{reenvio_detectado: bool, tipo: array<string, mixed>} */
    public function reativarTipo(int $usuarioId, int $fazendaId, int $tipoId, string $chave): array
    {
        return $this->mudarArquivamento($usuarioId, $fazendaId, $tipoId, $chave, false);
    }

    private function mudarArquivamento(int $usuarioId, int $fazendaId, int $tipoId, string $chave, bool $arquivar): array
    {
        $this->garantirRelacaoComFazenda($usuarioId, $fazendaId);
        $this->garantirChave($chave);

        if ($this->historicoDaChave($fazendaId, $chave)) {
            return ['reenvio_detectado' => true, 'tipo' => $this->apresentarTipo($this->tipoDaFazenda($fazendaId, $tipoId))];
        }

        return $this->agirNoTipo($fazendaId, $tipoId, $chave, function (TipoPastagem $tipo) use ($usuarioId, $fazendaId, $chave, $arquivar) {
            if ($arquivar && $tipo->arquivado_em !== null) {
                throw new DomainException('Este tipo já está arquivado.');
            }
            if (! $arquivar && $tipo->arquivado_em === null) {
                throw new DomainException('Este tipo não está arquivado.');
            }
            $tipo->forceFill(['arquivado_em' => $arquivar ? now() : null])->save();

            $this->gravarHistoricoDoTipo($usuarioId, $fazendaId, $chave, ['tipo_pastagem_id' => $tipo->id, 'arquivado' => [! $arquivar, $arquivar]]);
            $evento = $arquivar ? 'tipo_pastagem_arquivado' : 'tipo_pastagem_reativado';
            $this->registrarEvento($evento, $fazendaId, $chave, [
                'tipo' => $evento, 'fazenda_id' => $fazendaId, 'tipo_pastagem_id' => $tipo->id,
            ]);
        });
    }

    /**
     * Roda a ação sobre o tipo travado, na transação.
     *
     * @param  callable(TipoPastagem): void  $acao
     * @return array{reenvio_detectado: bool, tipo: array<string, mixed>}
     */
    private function agirNoTipo(int $fazendaId, int $tipoId, string $chave, callable $acao): array
    {
        try {
            DB::transaction(function () use ($fazendaId, $tipoId, $acao) {
                $tipo = TipoPastagem::where('id', $tipoId)->where('fazenda_id', $fazendaId)->lockForUpdate()->first();
                if (! $tipo) {
                    throw new DomainException('Tipo de pastagem não encontrado.');
                }
                $acao($tipo);
            });
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                if ($this->historicoDaChave($fazendaId, $chave)) {
                    return ['reenvio_detectado' => true, 'tipo' => $this->apresentarTipo($this->tipoDaFazenda($fazendaId, $tipoId))];
                }
                throw new DomainException('Já existe um tipo com este nome.');
            }
            throw $e;
        }

        return ['reenvio_detectado' => false, 'tipo' => $this->apresentarTipo($this->tipoDaFazenda($fazendaId, $tipoId))];
    }

    /**
     * Descobre o assunto e valida os campos dele. Devolve os valores novos como
     * serão gravados.
     *
     * @param  array<string, mixed>  $campos
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function interpretar(array $campos): array
    {
        $assuntos = [];
        foreach (['unidade_area' => self::CAMPOS_UNIDADE, 'capacidade' => self::CAMPOS_CAPACIDADE, 'categorias' => self::CAMPOS_CATEGORIAS] as $assunto => $nomes) {
            if (array_intersect($nomes, array_keys($campos)) !== []) {
                $assuntos[] = $assunto;
            }
        }
        if (count($assuntos) > 1) {
            throw new DomainException('Mande um assunto por vez.');
        }
        if ($assuntos === []) {
            throw new DomainException('Informe o que mudar.');
        }

        return [$assuntos[0], match ($assuntos[0]) {
            'unidade_area' => $this->validarUnidade($campos),
            'capacidade' => $this->validarCapacidade($campos),
            default => $this->validarCategorias($campos),
        }];
    }

    /** @return array<string, mixed> */
    private function validarUnidade(array $campos): array
    {
        $unidade = $campos['unidade_area'] ?? null;
        if (! is_string($unidade) || ! in_array($unidade, ConfiguracaoFazenda::UNIDADES_AREA, true)) {
            throw new DomainException('Escolha uma unidade da lista.');
        }
        if ($unidade !== 'outra') {
            return ['unidade_area' => $unidade, 'unidade_area_nome' => null, 'unidade_area_hectares' => null];
        }

        $mensagem = 'Informe o nome da unidade e quantos hectares ela tem.';
        $nome = $campos['unidade_area_nome'] ?? null;
        $nome = is_string($nome) ? trim($nome) : '';
        $hectares = $campos['unidade_area_hectares'] ?? null;
        if ($nome === '' || mb_strlen($nome) > 40 || ! is_numeric($hectares) || is_bool($hectares)) {
            throw new DomainException($mensagem);
        }
        $hectares = (float) $hectares;
        if ($hectares <= 0 || $hectares > 9999.9999 || abs($hectares * 10000 - round($hectares * 10000)) > 1e-6) {
            throw new DomainException($mensagem);
        }

        return ['unidade_area' => 'outra', 'unidade_area_nome' => $nome, 'unidade_area_hectares' => round($hectares, 4)];
    }

    /** @return array<string, mixed> */
    private function validarCapacidade(array $campos): array
    {
        $estacao = $campos['capacidade_estacao'] ?? null;
        if (! is_string($estacao) || ! in_array($estacao, ConfiguracaoFazenda::CAPACIDADES, true)) {
            throw new DomainException('Escolha a média do ano ou águas e seca.');
        }
        if ($estacao === 'media_ano') {
            return ['capacidade_estacao' => 'media_ano', 'meses_seca' => null];
        }

        $mensagem = 'Marque de 1 a 11 meses de seca.';
        $meses = $campos['meses_seca'] ?? null;
        if (! is_array($meses) || ! array_is_list($meses) || count($meses) < 1 || count($meses) > 11) {
            throw new DomainException($mensagem);
        }
        $limpos = [];
        foreach ($meses as $mes) {
            if (is_string($mes) && ctype_digit($mes)) {
                $mes = (int) $mes;
            }
            if (! is_int($mes) || $mes < 1 || $mes > 12) {
                throw new DomainException($mensagem);
            }
            $limpos[] = $mes;
        }
        if (count($limpos) !== count(array_unique($limpos))) {
            throw new DomainException($mensagem);
        }
        sort($limpos);

        return ['capacidade_estacao' => 'aguas_seca', 'meses_seca' => $limpos];
    }

    /** @return array<string, mixed> */
    private function validarCategorias(array $campos): array
    {
        $novos = [];
        foreach (self::CAMPOS_CATEGORIAS as $campo) {
            if (! array_key_exists($campo, $campos)) {
                continue;
            }
            $valor = $campos[$campo];
            if (! is_numeric($valor) || is_bool($valor)) {
                throw new DomainException('Use um número de 0 a 1, como 0,5.');
            }
            $valor = (float) $valor;
            if ($valor < 0 || $valor > 1 || abs($valor * 100 - round($valor * 100)) > 1e-6) {
                throw new DomainException('Use um número de 0 a 1, como 0,5.');
            }
            $novos[$campo] = round($valor, 2);
        }

        return $novos;
    }

    /** @return array<string, mixed> */
    private function valores(?ConfiguracaoFazenda $linha): array
    {
        $numero = fn ($v) => $v === null ? null : (float) $v;

        return [
            'unidade_area' => $linha?->unidade_area,
            'unidade_area_nome' => $linha?->unidade_area_nome,
            'unidade_area_hectares' => $numero($linha?->unidade_area_hectares),
            'capacidade_estacao' => $linha?->capacidade_estacao,
            'meses_seca' => $linha?->meses_seca ?: null,
            'conta_bezerro' => $numero($linha?->conta_bezerro),
            'conta_jovem' => $numero($linha?->conta_jovem),
        ];
    }

    private function iguais(mixed $a, mixed $b): bool
    {
        if (is_float($a) || is_float($b)) {
            return $a !== null && $b !== null && abs((float) $a - (float) $b) < 1e-9;
        }

        return $a === $b;
    }

    /** @return array{pastagem: array<string, mixed>, faltam: array<int, string>} */
    private function estado(int $fazendaId): array
    {
        $v = $this->valores(ConfiguracaoFazenda::where('fazenda_id', $fazendaId)->first());

        $faltam = [];
        if ($v['unidade_area'] === null) {
            $faltam[] = 'unidade_area';
        }
        if ($v['capacidade_estacao'] === null) {
            $faltam[] = 'capacidade';
        }
        if ($v['conta_bezerro'] === null || $v['conta_jovem'] === null) {
            $faltam[] = 'categorias';
        }

        $v['meses_seca'] = $v['meses_seca'] ?? [];

        return ['pastagem' => $v, 'faltam' => $faltam];
    }

    /** @return array<string, mixed> */
    private function apresentarTipo(TipoPastagem $tipo): array
    {
        return [
            'id' => $tipo->id,
            'nome' => $tipo->nome,
            'arquivado' => $tipo->arquivado_em !== null,
            'piquetes' => Piquete::where('tipo_pastagem_id', $tipo->id)->whereNull('arquivado_em')->count(),
        ];
    }

    private function tipoDaFazenda(int $fazendaId, int $tipoId): TipoPastagem
    {
        $tipo = TipoPastagem::where('id', $tipoId)->where('fazenda_id', $fazendaId)->first();
        if (! $tipo) {
            throw new DomainException('Tipo de pastagem não encontrado.');
        }

        return $tipo;
    }

    private function normalizarNome(string $nome): string
    {
        $nome = trim($nome);
        if ($nome === '') {
            throw new DomainException('Informe o nome.');
        }
        if (mb_strlen($nome) > 60) {
            throw new DomainException('O nome do tipo vai até 60 letras.');
        }

        return $nome;
    }

    private function garantirNomeLivre(int $fazendaId, string $nome, ?int $ignorarId): void
    {
        $consulta = TipoPastagem::where('fazenda_id', $fazendaId)->where('nome', $nome);
        if ($ignorarId !== null) {
            $consulta->where('id', '!=', $ignorarId);
        }
        if ($consulta->exists()) {
            throw new DomainException('Já existe um tipo com este nome.');
        }
    }

    private function gravarHistoricoDoTipo(int $usuarioId, int $fazendaId, string $chave, array $alteracoes): void
    {
        ConfiguracaoFazendaHistorico::create([
            'fazenda_id' => $fazendaId, 'usuario_id' => $usuarioId, 'assunto' => 'tipo_pastagem',
            'alteracoes' => $alteracoes, 'chave_idempotencia' => $chave,
        ]);
    }

    private function historicoDaChave(int $fazendaId, string $chave): ?ConfiguracaoFazendaHistorico
    {
        return ConfiguracaoFazendaHistorico::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
    }

    private function iso(?Carbon $momento): ?string
    {
        return $momento?->copy()->utc()->format('Y-m-d\TH:i:s\Z');
    }

    private function garantirChave(string $chave): void
    {
        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }
    }

    private function garantirRelacaoComFazenda(int $usuarioId, int $fazendaId): void
    {
        $usuario = Usuario::findOrFail($usuarioId);
        if (! $usuario->temRelacaoComFazenda($fazendaId)) {
            throw new DomainException("Operação recusada: usuário {$usuarioId} sem relação com a Fazenda {$fazendaId}.");
        }
    }

    private function violacaoDeUnicidade(QueryException $e): bool
    {
        return $e->getCode() === '23000';
    }
}
