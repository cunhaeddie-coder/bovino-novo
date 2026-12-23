<?php

namespace App\Services;

use App\Models\ConfiguracaoFazenda;
use App\Models\ConfiguracaoFazendaHistorico;
use App\Models\Piquete;
use App\Models\TipoPastagem;
use App\Models\ValorDesmamaRaca;
use App\Services\Concerns\RegistraEventoDominio;
use App\Services\Pastagem\LotacaoDoPiquete;
use App\Support\Fiscal\TaxaDaVenda;
use App\Support\HojeDaFazenda;
use App\Support\Raca;
use App\Support\Rebanho\DiasDeGestacao;
use Carbon\Carbon;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Configurações da fazenda (DAp4, DQ18): a unidade de área, o tamanho e o valor
 * da propriedade, a capacidade, como cada categoria conta, as idades do rebanho,
 * os dias até a inseminação, o valor de desmama e os tipos de pastagem. Cada gravação muda um assunto só e
 * grava uma linha de histórico (a chave de idempotência mora nela) e um
 * evento, na mesma transação. Gravar sem mudança não cria linha nem evento.
 */
class ConfiguracaoFazendaService
{
    use RegistraEventoDominio;

    private const CAMPOS_UNIDADE = ['unidade_area', 'unidade_area_nome', 'unidade_area_hectares'];

    private const CAMPOS_CAPACIDADE = ['capacidade_estacao', 'meses_seca'];

    private const CAMPOS_CATEGORIAS = ['conta_bezerro', 'conta_jovem'];

    private const CAMPOS_PROPORCAO = ['conta_bezerro_animais', 'conta_bezerro_cabecas', 'conta_jovem_animais', 'conta_jovem_cabecas'];

    private const CAMPOS_AREA = ['area_total' => 'area_total_ha', 'area_pasto' => 'area_pasto_ha', 'area_outras' => 'area_outras_ha'];

    private const CAMPOS_IDADES = ['desmama_de_meses', 'desmama_ate_meses', 'boi_aos_meses'];

    private const FRASE_AREA = 'Informe uma área maior que zero, com até duas casas.';

    private const FRASE_SEM_UNIDADE = 'Escolha primeiro a unidade de área.';

    private const FRASE_VALOR_PROPRIEDADE = 'Valor maior que zero, com até 2 casas.';

    private const FRASE_MES = 'Informe o mês e o ano da avaliação.';

    private const FRASE_MES_FUTURO = 'A avaliação não pode ser de um mês que ainda não chegou.';

    private const FRASE_MESES = 'Use um número inteiro de meses, de 1 a 60.';

    private const FRASE_FAIXA = 'O começo da desmama tem de ser antes do fim.';

    private const FRASE_DIAS = 'Use um número inteiro de dias, de 1 a 180.';

    private const FRASE_PROPORCAO = 'Use números inteiros, de 1 a 99.';

    private const FRASE_DESMAMA = 'Informe um valor maior que zero, com até duas casas, ou deixe vazio.';

    private const FRASE_RACA = 'Informe a raça.';

    private const CAMPOS_DESMAMA = ['valor_desmama_macho', 'valor_desmama_femea'];

    /** @return array{pastagem: array<string, mixed>, tipos_pastagem: array<int, array<string, mixed>>, faltam: array<int, string>} */
    public function ler(int $usuarioId, int $fazendaId): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        $tipos = TipoPastagem::where('fazenda_id', $fazendaId)->orderBy('nome')->orderBy('id')->get()
            ->map(fn (TipoPastagem $t) => $this->apresentarTipo($t))->values()->all();

        return $this->estado($fazendaId) + ['tipos_pastagem' => $tipos];
    }

    /** @return array<int, array<string, mixed>> */
    public function historico(int $usuarioId, int $fazendaId): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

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
        $resposta = fn () => array_intersect_key($this->estado($fazendaId), ['pastagem' => 1, 'faltam' => 1]);

        return $this->gravar($usuarioId, $fazendaId, $chave, $resposta, function () use ($campos) {
            [$assunto, $novos] = $this->interpretar($campos);

            return [$assunto, fn (array $antes) => $assunto === 'categorias' ? $this->mudancasDasCategorias($antes, $novos) : $this->mudancas($antes, $novos)];
        });
    }

    /**
     * O valor de desmama (RB2, LC2.11, VD3): `valor_desmama_macho` e `valor_desmama_femea` ("Outras raças"), positivos ou nulos, com
     * duas casas; `racas`, as linhas por raça (sem `id` é linha nova, com `id` muda a linha); `racas_tiradas`, os ids que saem. O
     * assunto do histórico e do evento é `desmama`.
     *
     * @param  array<string, mixed>  $campos
     * @return array{reenvio_detectado: bool, pastagem: array<string, mixed>, faltam: array<int, string>, desmama: array<string, mixed>}
     */
    public function gravarDesmama(int $usuarioId, int $fazendaId, array $campos, string $chave): array
    {
        $resposta = fn () => array_intersect_key($this->estado($fazendaId), ['pastagem' => 1, 'faltam' => 1, 'desmama' => 1]);

        return $this->gravar($usuarioId, $fazendaId, $chave, $resposta, function () use ($fazendaId, $campos) {
            $temRacas = array_key_exists('racas', $campos) || array_key_exists('racas_tiradas', $campos);
            if (! $temRacas && array_intersect(self::CAMPOS_DESMAMA, array_keys($campos)) === []) {
                throw new DomainException('Informe o que mudar.');
            }
            $novos = $this->validarDesmama($campos);
            $linhas = $this->validarRacas($campos['racas'] ?? []);
            $tiradas = $this->validarTiradas($campos['racas_tiradas'] ?? []);

            return ['desmama', function (array $antes) use ($fazendaId, $novos, $linhas, $tiradas) {
                [$colunas, $alteracoes] = $this->mudancas($antes, $novos);
                if ($mudancaDasRacas = $this->aplicarRacas($fazendaId, $linhas, $tiradas)) {
                    $alteracoes['racas'] = $mudancaDasRacas;
                }

                return [$colunas, $alteracoes];
            }];
        });
    }

    /**
     * O tamanho (FT2, TA1): `area_total`, `area_pasto` e `area_outras`, na unidade da fazenda (nulo apaga), guardados em hectares.
     *
     * @param  array<string, mixed>  $campos
     * @return array<string, mixed>
     */
    public function gravarTamanho(int $usuarioId, int $fazendaId, array $campos, string $chave): array
    {
        return $this->gravar($usuarioId, $fazendaId, $chave, fn () => $this->estado($fazendaId), function () use ($campos) {
            $digitadas = [];
            foreach (self::CAMPOS_AREA as $campo => $coluna) {
                if (array_key_exists($campo, $campos)) {
                    $digitadas[$coluna] = $this->numeroOuNulo($campos[$campo], 9999999.99, self::FRASE_AREA);
                }
            }
            if ($digitadas === []) {
                throw new DomainException('Informe o que mudar.');
            }

            return ['tamanho', function (array $antes) use ($digitadas) {
                [$fator, $unidade] = $this->unidade($antes);
                $novos = array_map(fn (?float $v) => $v === null ? null : round($v * $fator, 6), $digitadas);
                $depois = array_merge($antes, $novos);
                $soma = (float) $depois['area_pasto_ha'] + (float) $depois['area_outras_ha'];
                if ($depois['area_total_ha'] !== null && $soma - $depois['area_total_ha'] > 1e-6) {
                    throw new DomainException('O pasto e as outras áreas somam '.$this->porExtenso($soma / $fator).' '.$unidade
                        .', mais que o total de '.$this->porExtenso($depois['area_total_ha'] / $fator).' '.$unidade.'.');
                }

                return $this->mudancas($antes, $novos);
            }];
        });
    }

    /**
     * O valor da propriedade (FT3): `valor` e `mes` ("AAAA-MM"), os dois juntos; os dois vazios apagam.
     *
     * @param  array<string, mixed>  $campos
     * @return array<string, mixed>
     */
    public function gravarValorDaPropriedade(int $usuarioId, int $fazendaId, array $campos, string $chave): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);
        // Antes da transação (DAr13).
        $mesDeHoje = substr(HojeDaFazenda::de($fazendaId)->data(), 0, 7);

        return $this->gravar($usuarioId, $fazendaId, $chave, fn () => $this->estado($fazendaId), function () use ($campos, $mesDeHoje) {
            if (! array_key_exists('valor', $campos) && ! array_key_exists('mes', $campos)) {
                throw new DomainException('Informe o que mudar.');
            }
            $valor = $this->numeroOuNulo($campos['valor'] ?? null, 999999999999.99, self::FRASE_VALOR_PROPRIEDADE);
            $mes = $campos['mes'] ?? null;
            $mes = $mes === '' ? null : $mes;
            if ($mes !== null && (! is_string($mes) || preg_match('/^(19|20)\d{2}-(0[1-9]|1[0-2])$/D', $mes) !== 1)) {
                throw new DomainException(self::FRASE_MES);
            }
            if ($valor !== null && $mes === null) {
                throw new DomainException(self::FRASE_MES);
            }
            if ($valor === null && $mes !== null) {
                throw new DomainException(self::FRASE_VALOR_PROPRIEDADE);
            }
            if ($mes !== null && $mes > $mesDeHoje) {
                throw new DomainException(self::FRASE_MES_FUTURO);
            }

            return ['valor_propriedade', fn (array $antes) => $this->mudancas($antes, ['valor_propriedade' => $valor, 'valor_propriedade_mes' => $mes])];
        });
    }

    /**
     * As idades do rebanho (FDI1): a faixa da desmama e a idade do boi, em meses de 1 a 60.
     *
     * @param  array<string, mixed>  $campos
     * @return array<string, mixed>
     */
    public function gravarIdades(int $usuarioId, int $fazendaId, array $campos, string $chave): array
    {
        return $this->gravar($usuarioId, $fazendaId, $chave, fn () => $this->estado($fazendaId), function () use ($campos) {
            $novos = [];
            foreach (self::CAMPOS_IDADES as $campo) {
                if (array_key_exists($campo, $campos)) {
                    $novos[$campo] = $this->inteiro($campos[$campo], 1, 60, self::FRASE_MESES);
                }
            }
            if ($novos === []) {
                throw new DomainException('Informe o que mudar.');
            }

            return ['idades', function (array $antes) use ($novos) {
                $depois = array_merge($antes, $novos);
                if ($depois['desmama_de_meses'] >= $depois['desmama_ate_meses']) {
                    throw new DomainException(self::FRASE_FAIXA);
                }

                return $this->mudancas($antes, $novos);
            }];
        });
    }

    /**
     * Os dias entre o parto e a inseminação (PA8, TA2): de 1 a 180.
     *
     * @param  array<string, mixed>  $campos
     * @return array<string, mixed>
     */
    public function gravarInseminacao(int $usuarioId, int $fazendaId, array $campos, string $chave): array
    {
        return $this->gravar($usuarioId, $fazendaId, $chave, fn () => $this->estado($fazendaId), function () use ($campos) {
            $dias = $this->inteiro($campos['dias_ate_inseminar'] ?? null, 1, 180, self::FRASE_DIAS);

            return ['inseminacao', fn (array $antes) => $this->mudancas($antes, ['dias_ate_inseminar' => $dias])];
        });
    }

    /**
     * Uma gravação de um assunto: o acesso, o reenvio pela chave e, na transação, a linha travada, o histórico e o evento.
     *
     * @param  callable(): array<string, mixed>  $resposta  o que a rota devolve, lido depois de gravar
     * @param  callable(): array{0: string, 1: callable(array<string, mixed>): array{0: array<string, mixed>, 1: array<string, mixed>}}  $interpretar  o assunto e, a partir do que valia antes, [as colunas a gravar, as alterações do histórico]
     * @return array<string, mixed>
     */
    private function gravar(int $usuarioId, int $fazendaId, string $chave, callable $resposta, callable $interpretar): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);
        $this->garantirChave($chave);

        if ($this->historicoDaChave($fazendaId, $chave)) {
            return ['reenvio_detectado' => true] + $resposta();
        }

        [$assunto, $calcular] = $interpretar();

        try {
            DB::transaction(function () use ($usuarioId, $fazendaId, $chave, $assunto, $calcular) {
                $linha = ConfiguracaoFazenda::where('fazenda_id', $fazendaId)->lockForUpdate()->first();
                [$colunas, $alteracoes] = $calcular($this->valores($linha));
                if ($colunas !== []) {
                    $linha ??= new ConfiguracaoFazenda(['fazenda_id' => $fazendaId]);
                    $linha->fill($colunas)->save();
                }
                if ($alteracoes === []) {
                    return;
                }

                ConfiguracaoFazendaHistorico::create([
                    'fazenda_id' => $fazendaId, 'usuario_id' => $usuarioId, 'assunto' => $assunto,
                    'alteracoes' => $alteracoes, 'chave_idempotencia' => $chave,
                ]);
                $this->registrarEvento('configuracao_fazenda_alterada', $fazendaId, $chave, [
                    'tipo' => 'configuracao_fazenda_alterada', 'fazenda_id' => $fazendaId,
                    'assunto' => $assunto, 'alteracoes' => $alteracoes,
                ], $usuarioId);
                // Sem a linha (das configurações ou da raça), duas gravações juntas podem dar impasse (1213): repete. Nada daqui
                // vem de fora da transação além do que foi pedido: a linha, as raças e o "antes" são lidos de novo.
            }, 3);
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e) && $this->historicoDaChave($fazendaId, $chave)) {
                return ['reenvio_detectado' => true] + $resposta();
            }
            throw $e;
        }

        return ['reenvio_detectado' => false] + $resposta();
    }

    /**
     * @param  array<string, mixed>  $antes
     * @param  array<string, mixed>  $novos
     * @return array{0: array<string, mixed>, 1: array<string, array{0: mixed, 1: mixed}>} as colunas que mudam e o antes e o depois de cada uma
     */
    private function mudancas(array $antes, array $novos): array
    {
        $colunas = [];
        $alteracoes = [];
        foreach ($novos as $campo => $depois) {
            if (! $this->iguais($antes[$campo], $depois)) {
                $colunas[$campo] = $depois;
                $alteracoes[$campo] = [$antes[$campo], $depois];
            }
        }

        return [$colunas, $alteracoes];
    }

    /**
     * Como cada categoria conta. A forma C ("tantos animais no lugar de tantos adultos") grava a proporção e o decimal derivado; as
     * faixas valem só quando a proporção daquela categoria muda, para o valor convertido fora delas continuar aceito. O decimal
     * sozinho (a forma de antes) continua valendo e grava a proporção dele.
     *
     * @param  array<string, mixed>  $antes
     * @param  array<string, mixed>  $novos  `conta_*_animais` e `conta_*_cabecas` como vieram, ou o decimal
     * @return array{0: array<string, mixed>, 1: array<string, array{0: mixed, 1: mixed}>}
     */
    private function mudancasDasCategorias(array $antes, array $novos): array
    {
        $colunas = [];
        $alteracoes = [];
        foreach (['bezerro' => 'bezerro', 'jovem' => 'garrote'] as $categoria => $nome) {
            [$decimal, $animais, $cabecas] = ["conta_{$categoria}", "conta_{$categoria}_animais", "conta_{$categoria}_cabecas"];

            if (array_key_exists($animais, $novos) || array_key_exists($cabecas, $novos)) {
                $a = $this->inteiroLido($novos[$animais] ?? null);
                $c = $this->inteiroLido($novos[$cabecas] ?? null);
                if ($a !== null && $c !== null && $a === $antes[$animais] && $c === $antes[$cabecas]) {
                    continue;
                }
                if ($a === null || $c === null || $a < 1 || $a > 99 || $c < 1 || $c > 99) {
                    throw new DomainException(self::FRASE_PROPORCAO);
                }
                if ($c > $a) {
                    throw new DomainException("Um {$nome} não pode contar mais que um adulto.");
                }
                foreach ([$animais => $a, $cabecas => $c] as $campo => $valor) {
                    $colunas[$campo] = $valor;
                    $alteracoes[$campo] = [$antes[$campo], $valor];
                }
                $derivado = round($c / $a, 2);
                if (! $this->iguais($antes[$decimal], $derivado)) {
                    $colunas[$decimal] = $derivado;
                    $alteracoes[$decimal] = [$antes[$decimal], $derivado];
                }
            } elseif (array_key_exists($decimal, $novos) && ! $this->iguais($antes[$decimal], $novos[$decimal])) {
                [$colunas[$animais], $colunas[$cabecas]] = ConfiguracaoFazenda::proporcaoDoDecimal($novos[$decimal]);
                $colunas[$decimal] = $novos[$decimal];
                $alteracoes[$decimal] = [$antes[$decimal], $novos[$decimal]];
            }
        }

        return [$colunas, $alteracoes];
    }

    /**
     * As linhas por raça, dentro da transação: tira, muda e cria. A raça repetida (sem diferença de maiúscula e acento) é recusada;
     * o `UNIQUE` do banco segura as duas gravações ao mesmo tempo.
     *
     * @param  list<array{id: ?int, raca: string, valor_macho?: ?float, valor_femea?: ?float}>  $linhas
     * @param  list<int>  $tiradas
     * @return ?array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>} a lista de antes e a de depois; nulo sem mudança
     */
    private function aplicarRacas(int $fazendaId, array $linhas, array $tiradas): ?array
    {
        if ($linhas === [] && $tiradas === []) {
            return null;
        }
        $antes = $this->racasDaFazenda($fazendaId);
        $atuais = ValorDesmamaRaca::where('fazenda_id', $fazendaId)->lockForUpdate()->get()->keyBy('id');

        foreach ($tiradas as $id) {
            $linha = $atuais->pull($id) ?? throw new DomainException(self::FRASE_RACA);
            $linha->delete();
        }

        foreach ($linhas as $nova) {
            $linha = $nova['id'] === null ? new ValorDesmamaRaca(['fazenda_id' => $fazendaId])
                : ($atuais->get($nova['id']) ?? throw new DomainException(self::FRASE_RACA));
            $normalizada = Raca::normalizar($nova['raca']);
            $igual = $atuais->first(fn (ValorDesmamaRaca $o) => $o->raca_normalizada === $normalizada && $o->id !== $linha->id);
            $repetida = fn (string $raca) => new DomainException("A raça {$raca} já tem uma linha.");
            if ($igual !== null) {
                throw $repetida($igual->raca);
            }
            $linha->fill(['raca' => $nova['raca'], 'raca_normalizada' => $normalizada] + array_diff_key($nova, ['id' => 1]));
            try {
                $linha->save();
            } catch (QueryException $e) {
                if ($this->violacaoDeUnicidade($e)) {
                    throw $repetida($nova['raca']);
                }
                throw $e;
            }
            $atuais->put($linha->id, $linha);
        }

        $depois = $this->racasDaFazenda($fazendaId);

        return $antes === $depois ? null : [$antes, $depois];
    }

    /** @return list<array{id: int, raca: string, valor_macho: ?float, valor_femea: ?float}> */
    private function racasDaFazenda(int $fazendaId): array
    {
        return ValorDesmamaRaca::where('fazenda_id', $fazendaId)->orderBy('raca_normalizada')->get()
            ->map(fn (ValorDesmamaRaca $l) => [
                'id' => $l->id,
                'raca' => $l->raca,
                'valor_macho' => $l->valor_macho === null ? null : (float) $l->valor_macho,
                'valor_femea' => $l->valor_femea === null ? null : (float) $l->valor_femea,
            ])->values()->all();
    }

    /** @return array{reenvio_detectado: bool, tipo: array<string, mixed>} */
    public function criarTipo(int $usuarioId, int $fazendaId, string $nome, string $chave): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);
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
                ], $usuarioId);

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
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);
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
            ], $usuarioId);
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
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);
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
            ], $usuarioId);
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
        foreach (['unidade_area' => self::CAMPOS_UNIDADE, 'capacidade' => self::CAMPOS_CAPACIDADE, 'categorias' => [...self::CAMPOS_CATEGORIAS, ...self::CAMPOS_PROPORCAO]] as $assunto => $nomes) {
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
    private function validarDesmama(array $campos): array
    {
        $novos = [];
        foreach (self::CAMPOS_DESMAMA as $campo) {
            if (array_key_exists($campo, $campos)) {
                $novos[$campo] = $this->numeroOuNulo($campos[$campo], 999999999999.99, self::FRASE_DESMAMA);
            }
        }

        return $novos;
    }

    /** @return list<array<string, mixed>> */
    private function validarRacas(mixed $linhas): array
    {
        if (! is_array($linhas)) {
            throw new DomainException(self::FRASE_RACA);
        }

        return array_values(array_map(function (mixed $linha) {
            $raca = is_array($linha) && is_string($linha['raca'] ?? null) ? trim($linha['raca']) : '';
            if ($raca === '' || mb_strlen($raca) > 255) {
                throw new DomainException(self::FRASE_RACA);
            }
            $id = $linha['id'] ?? null;
            $nova = ['id' => $id === null ? null : $this->inteiro($id, 1, PHP_INT_MAX, self::FRASE_RACA), 'raca' => $raca];
            foreach (['valor_macho', 'valor_femea'] as $campo) {
                if (array_key_exists($campo, $linha)) {
                    $nova[$campo] = $this->numeroOuNulo($linha[$campo], 999999999999.99, self::FRASE_DESMAMA);
                }
            }

            return $nova;
        }, $linhas));
    }

    /** @return list<int> */
    private function validarTiradas(mixed $ids): array
    {
        if (! is_array($ids)) {
            throw new DomainException(self::FRASE_RACA);
        }

        return array_values(array_unique(array_map(fn (mixed $id) => $this->inteiro($id, 1, PHP_INT_MAX, self::FRASE_RACA), $ids)));
    }

    private function numeroOuNulo(mixed $valor, float $maximo, string $frase): ?float
    {
        if ($valor === null || $valor === '') {
            return null;
        }
        if (! is_numeric($valor) || is_bool($valor)) {
            throw new DomainException($frase);
        }
        $valor = (float) $valor;
        if ($valor <= 0 || $valor > $maximo || abs($valor * 100 - round($valor * 100)) > 1e-6) {
            throw new DomainException($frase);
        }

        return round($valor, 2);
    }

    private function inteiroLido(mixed $valor): ?int
    {
        if (is_int($valor)) {
            return $valor;
        }

        return is_string($valor) && ctype_digit($valor) && strlen($valor) < 10 ? (int) $valor : null;
    }

    private function inteiro(mixed $valor, int $minimo, int $maximo, string $frase): int
    {
        $valor = $this->inteiroLido($valor);
        if ($valor === null || $valor < $minimo || $valor > $maximo) {
            throw new DomainException($frase);
        }

        return $valor;
    }

    /**
     * Como cada categoria conta, como veio: a proporção (conferida contra a linha, na transação) ou o decimal de 0 a 1.
     *
     * @return array<string, mixed>
     */
    private function validarCategorias(array $campos): array
    {
        $novos = array_intersect_key($campos, array_flip(self::CAMPOS_PROPORCAO));
        foreach (self::CAMPOS_CATEGORIAS as $campo) {
            if (! array_key_exists($campo, $campos) || array_key_exists("{$campo}_animais", $novos) || array_key_exists("{$campo}_cabecas", $novos)) {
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

    /**
     * A linha como é lida; sem linha, o que a fazenda nova lê (as idades preenchidas, o resto em branco).
     *
     * @return array<string, mixed>
     */
    private function valores(?ConfiguracaoFazenda $linha): array
    {
        $linha ??= new ConfiguracaoFazenda;
        $numero = fn ($v) => $v === null ? null : (float) $v;

        return [
            'unidade_area' => $linha->unidade_area,
            'unidade_area_nome' => $linha->unidade_area_nome,
            'unidade_area_hectares' => $numero($linha->unidade_area_hectares),
            'capacidade_estacao' => $linha->capacidade_estacao,
            'meses_seca' => $linha->meses_seca ?: null,
            'conta_bezerro' => $numero($linha->conta_bezerro),
            'conta_jovem' => $numero($linha->conta_jovem),
            'conta_bezerro_animais' => $linha->conta_bezerro_animais,
            'conta_bezerro_cabecas' => $linha->conta_bezerro_cabecas,
            'conta_jovem_animais' => $linha->conta_jovem_animais,
            'conta_jovem_cabecas' => $linha->conta_jovem_cabecas,
            'valor_desmama_macho' => $numero($linha->valor_desmama_macho),
            'valor_desmama_femea' => $numero($linha->valor_desmama_femea),
            'area_total_ha' => $numero($linha->area_total_ha),
            'area_pasto_ha' => $numero($linha->area_pasto_ha),
            'area_outras_ha' => $numero($linha->area_outras_ha),
            'valor_propriedade' => $numero($linha->valor_propriedade),
            'valor_propriedade_mes' => $linha->valor_propriedade_mes,
            'desmama_de_meses' => $linha->desmama_de_meses,
            'desmama_ate_meses' => $linha->desmama_ate_meses,
            'boi_aos_meses' => $linha->boi_aos_meses,
            'dias_ate_inseminar' => $linha->dias_ate_inseminar,
        ];
    }

    /**
     * Quantos hectares tem a unidade da fazenda e como ela se chama na frase. Sem a unidade, o tamanho não se digita (INV-070).
     *
     * @param  array<string, mixed>  $v
     * @return array{float, string}
     */
    private function unidade(array $v): array
    {
        return match ($v['unidade_area']) {
            null => throw new DomainException(self::FRASE_SEM_UNIDADE),
            'outra' => [(float) $v['unidade_area_hectares'], (string) $v['unidade_area_nome']],
            'hectare' => [1.0, 'ha'],
            default => [PiqueteService::HECTARES_POR_UNIDADE[$v['unidade_area']], 'alqueires'],
        };
    }

    /** O número como a frase o escreve: "1.250", "12,5". */
    private function porExtenso(float $numero): string
    {
        $texto = number_format($numero, 2, ',', '.');

        return rtrim(rtrim($texto, '0'), ',');
    }

    private function iguais(mixed $a, mixed $b): bool
    {
        if (is_float($a) || is_float($b)) {
            return $a !== null && $b !== null && abs((float) $a - (float) $b) < 1e-9;
        }

        return $a === $b;
    }

    /**
     * A leitura inteira das Configurações, fora os tipos de pastagem.
     *
     * @return array<string, mixed>
     */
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
        $pastagem = array_intersect_key($v, array_flip([...self::CAMPOS_UNIDADE, ...self::CAMPOS_CAPACIDADE, ...self::CAMPOS_CATEGORIAS, ...self::CAMPOS_PROPORCAO]));

        $medias = $this->mediaDasVendas($fazendaId);
        // IM1 (DQ10): a taxa em vigor hoje, do histórico; a `taxa_venda_animal` do Responsável Fiscal não é mais lida.
        $taxa = TaxaDaVenda::em($fazendaId, HojeDaFazenda::de($fazendaId)->data())?->taxa;

        return [
            'pastagem' => $pastagem,
            'faltam' => $faltam,
            'desmama' => [
                'valor_macho' => $v['valor_desmama_macho'], 'valor_femea' => $v['valor_desmama_femea'],
                'media_vendas_macho' => $medias['']['macho'] ?? null, 'media_vendas_femea' => $medias['']['femea'] ?? null,
                'racas' => array_map(function (array $linha) use ($medias) {
                    $raca = Raca::normalizar($linha['raca']);

                    return $linha + ['media_vendas_macho' => $medias[$raca]['macho'] ?? null, 'media_vendas_femea' => $medias[$raca]['femea'] ?? null];
                }, $this->racasDaFazenda($fazendaId)),
            ],
            'tamanho' => $this->tamanho($fazendaId, $v),
            'valor_da_propriedade' => ['valor' => $v['valor_propriedade'], 'mes' => $v['valor_propriedade_mes']],
            'idades' => array_intersect_key($v, array_flip(self::CAMPOS_IDADES)),
            'inseminacao' => ['dias_ate_inseminar' => $v['dias_ate_inseminar']],
            'gestacao' => [
                'zebuinas' => DiasDeGestacao::ZEBUINAS, 'taurinas' => DiasDeGestacao::TAURINAS,
                'cruzadas' => DiasDeGestacao::CRUZADAS, 'outras' => DiasDeGestacao::OUTRAS,
            ],
            'taxa_da_venda' => ['taxa' => $taxa === null ? null : (float) $taxa],
        ];
    }

    /**
     * O tamanho na unidade da fazenda e em hectares, e a lotação da fazenda inteira: o rebanho ativo em cabeças adultas dividido
     * pela área de pasto, por hectare. Sem a área de pasto, ou sem como contar bezerro ou garrote, a lotação é nula.
     *
     * @param  array<string, mixed>  $v
     * @return array<string, mixed>
     */
    private function tamanho(int $fazendaId, array $v): array
    {
        $fator = $v['unidade_area'] === null ? null : $this->unidade($v)[0];
        $naUnidade = fn (?float $ha) => $ha === null || $fator === null ? null : round($ha / $fator, 2);

        $porCategoria = DB::table('animais')->where('fazenda_id', $fazendaId)->where('status', 'ativo')
            ->whereIn('categoria', ['adulto', 'reprodutor', 'bezerro', 'jovem'])
            ->selectRaw('categoria, COUNT(*) as qtd')->groupBy('categoria')->pluck('qtd', 'categoria')->all();
        $cabecas = LotacaoDoPiquete::cabecasAdultas($porCategoria, $v);

        [$total, $pasto, $outras] = [$v['area_total_ha'], $v['area_pasto_ha'], $v['area_outras_ha']];
        $falta = $total === null || ($pasto === null && $outras === null) ? null : max(0.0, $total - (float) $pasto - (float) $outras);

        $faltam = [];
        if ($v['unidade_area'] === null) {
            $faltam[] = 'unidade_area';
        }
        if ($pasto === null) {
            $faltam[] = 'area_pasto';
        }
        if ($cabecas === null) {
            $faltam[] = 'categorias';
        }

        return [
            'area_total' => $naUnidade($total), 'area_pasto' => $naUnidade($pasto), 'area_outras' => $naUnidade($outras),
            'area_total_ha' => $total, 'area_pasto_ha' => $pasto, 'area_outras_ha' => $outras,
            'falta_para_o_total' => $naUnidade($falta),
            'cabecas_adultas' => $cabecas,
            'lotacao_por_ha' => $cabecas === null || $pasto === null ? null : round($cabecas / $pasto, 2),
            'faltam' => $faltam,
        ];
    }

    /**
     * A média das vendas de garrotes e novilhas (LC2.11, INV-017), ao lado do valor de desmama: por sexo, a soma dos valores sobre a
     * soma das cabeças das vendas da fazenda cujos animais são todos `jovem` daquele sexo, nos últimos 12 meses até o hoje da
     * fazenda, na versão atual (fora a anulada e a desfeita). Arredondada ao centavo; nula sem venda.
     *
     * A chave vazia é a média de todas as raças; as outras, a de cada raça (a venda em que todos são daquele sexo e daquela raça).
     *
     * @return array<string, array<string, float>> raça normalizada => sexo => média
     */
    private function mediaDasVendas(int $fazendaId): array
    {
        $hoje = HojeDaFazenda::de($fazendaId);
        $inicio = $hoje->dia()->subMonths(12)->format('Y-m-d').' 00:00:00';
        $fim = $hoje->dia()->addDay()->format('Y-m-d').' 00:00:00';

        $vendas = DB::table('vendas')->where('fazenda_id', $fazendaId)->where('anulacao', false)
            ->where('data_venda', '>=', $inicio)->where('data_venda', '<', $fim)
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('vendas as c')->whereColumn('c.venda_original_id', 'vendas.id'))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('desfazeres')->whereColumn('desfazeres.registro_id', 'vendas.id')->where('desfazeres.tipo', 'venda'))
            ->get(['id', 'valor_bruto'])->keyBy('id');

        $soma = [];
        $cabecas = [];
        if ($vendas->isNotEmpty()) {
            $animais = DB::table('venda_animal')->join('animais', 'animais.id', '=', 'venda_animal.animal_id')
                ->whereIn('venda_animal.venda_id', $vendas->keys()->all())
                ->get(['venda_animal.venda_id as venda', 'animais.sexo', 'animais.categoria', 'animais.raca'])->groupBy('venda');
            foreach ($animais as $vendaId => $lista) {
                $sexos = $lista->map(fn ($a) => $a->categoria === 'jovem' ? $a->sexo : null)->unique()->values()->all();
                if (count($sexos) !== 1 || ! in_array($sexos[0], ['macho', 'femea'], true)) {
                    continue;
                }
                $racas = $lista->map(fn ($a) => Raca::normalizar($a->raca))->unique()->values()->all();
                foreach (count($racas) === 1 && $racas[0] !== '' ? ['', $racas[0]] : [''] as $raca) {
                    $soma[$raca][$sexos[0]] = ($soma[$raca][$sexos[0]] ?? 0) + (float) $vendas[$vendaId]->valor_bruto;
                    $cabecas[$raca][$sexos[0]] = ($cabecas[$raca][$sexos[0]] ?? 0) + $lista->count();
                }
            }
        }

        $medias = [];
        foreach ($cabecas as $raca => $porSexo) {
            foreach ($porSexo as $sexo => $quantas) {
                $medias[$raca][$sexo] = round($soma[$raca][$sexo] / $quantas, 2);
            }
        }

        return $medias;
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
            throw new DomainException('Use até 60 letras no nome.');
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

    private function violacaoDeUnicidade(QueryException $e): bool
    {
        return $e->getCode() === '23000';
    }
}
