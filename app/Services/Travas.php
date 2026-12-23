<?php

namespace App\Services;

use App\Models\Anuncio;
use App\Models\Convite;
use App\Models\EnvioCampo;
use App\Models\Fazenda;
use App\Models\Fornecedor;
use App\Models\Lote;
use App\Models\MovimentoPastagem;
use App\Models\Negociacao;
use App\Models\Papel;
use App\Models\Piquete;
use App\Models\ResponsavelFiscal;
use App\Models\SessaoPesagem;
use App\Models\Titular;
use App\Models\Usuario;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * As travas de linha da Pastagem, num lugar só (DAp15, regra 1).
 *
 * Trava só pela chave: `animais`, `piquetes` e o movimento por `whereIn('id', …)` /
 * `where('id', …)`, em ordem de id, sem outro filtro na consulta. Fazenda, status,
 * lote e piquete se conferem em PHP, nas linhas travadas, que vêm atuais. Travar
 * por um índice que tem coluna que outra ação muda segurando a PRIMARY (`status`,
 * `piquete_id`) inverte a ordem de trava (deadlock M1 da PG16).
 *
 * A ordem de uso, em toda ação: lote, animais, movimento, piquetes, o Responsável Fiscal (a taxa da venda, DQ10) e, por último, a
 * trava compartilhada da fazenda, que o `RegistraEventoDominio` pega ao gravar o evento (DA13);
 * nenhuma leitura comum antes da última trava (a foto do REPEATABLE READ nasce depois de todas).
 * Depois da primeira gravação que aponta para a fazenda, ou do primeiro `registrarEvento`, nenhuma trava nova
 * (DAp15, DA13, DA23). O motivo: a chave estrangeira para `fazendas` já pega a trava compartilhada da linha dela
 * na primeira gravação (M11 do `run_pastagem.php`).
 *
 * A negociação (DA23, decisão 4): anúncio, negociação, as outras negociações abertas do anúncio, animais, fornecedor,
 * o Responsável Fiscal da vendedora (DQ10) e, por último, as fazendas (compartilhada, em ordem de id), tudo antes da primeira
 * gravação. A trava das outras
 * negociações é por índice forçado (`anuncio_id`, `id`), e só vale porque roda sob a trava do anúncio, que todo escritor de
 * negociação do anúncio pega antes. Por isso o índice é forçado (o plano não fica por conta do otimizador). Sobra uma
 * trava de intervalo no primeiro registro depois do anúncio: ela só briga com inserção nesse intervalo.
 *
 * Invariante que segura a DA14: quem trava a fazenda de forma exclusiva (a ação do item 5) trava depois só papéis e
 * convites, e nenhuma gravação trava papel nem convite (o `Acesso` lê sem trava). Assim, quem segura uma fazenda
 * nunca pede outra coisa.
 *
 * As travas da etapa 4 (DE5, DE6, DE9, DE10, DE11), na mesma ordem de sempre (lote, animais, movimento, piquetes, a trava
 * compartilhada da fazenda por último):
 *  - os animais nos serviços de fato (saúde, leite, protocolo, cio, prenhez, pesagem, a mãe do nascimento): travam as linhas
 *    pelo `animais()` e conferem sob a trava a `PresencaNoRebanho` (a data) e, no desfazer, o `FatoQueSegura`; assim o desfazer
 *    e o fato se enfileiram;
 *  - as saídas (venda, morte, transferência, E4-A1.10b): os animais pelo `animais()` (só pela chave, em ordem de id; a fazenda e o
 *    `status` se conferem em PHP, sem filtro de `status` na consulta, o risco M1), e a `PresencaNoRebanho::conferirSaida` (a chegada
 *    e os fatos com data depois do dia) sob a trava, antes de mudar qualquer linha. Na venda, a troca da negociação passa pelo mesmo
 *    caminho (`registrarSemAcesso`), e a volta do `corrigir` também trava pelo `animais()`. O fato que grava depois da saída trava
 *    os mesmos animais primeiro e vê `status` e `data_saida`; a saída que grava depois vê o fato. Os dois se enfileiram na linha do animal;
 *  - o desfazer da compra: a compra primeiro, depois os animais dela em ordem de id (lidos fora da transação para saber quais
 *    são, nota D3), depois as parcelas em ordem de id;
 *  - o desfazer do arrendamento (PA9): o contrato, os ids das obrigações (lidos já com o contrato travado: o
 *    `arrendamentos:completar-parcelas` cria parcelas sob a mesma trava), as obrigações em ordem
 *    de id, as formas delas em ordem de id (lidas sob a trava das obrigações, para pegar a "Diferença" criada pelo `editar`); só então as leituras comuns (`desfazeres`, `encerramentos_arrendamento`);
 *  - o encerramento do arrendamento (PA10): o contrato, os ids das obrigações das parcelas (lidos já com o contrato travado), as
 *    obrigações em ordem de id, as formas delas em ordem de id (lidas sob a trava das obrigações); só então as leituras comuns. O
 *    desfazer do encerramento: o contrato, o encerramento, as obrigações das formas de `forma_pagamento_ids` em ordem de id e essas
 *    formas em ordem de id. A parcela cancelada que volta (`cancelada_em = null`) só nasce aqui, com as travas do contrato e da
 *    parcela; o `liquidar` trava a obrigação e a forma e confere o `cancelada_em` sob a trava (DE9);
 *  - a parcela, no `liquidar` e no desfazer do pagamento: a linha da parcela por id, e o estado (paga, cancelada, número do
 *    pagamento) se confere sob a trava, nas linhas que vêm atuais; o anular da venda trava a versão e as parcelas dela.
 * A verificação do titular (DQ13-R, ponto 1): conta (compartilhada), titular, anúncios em ordem de id, negociações, fazendas
 * (compartilhadas, em ordem de id), papéis (compartilhados). A linha do titular é a trava da verificação: quem a muda ou muda o
 * documento (enviar, corrigir, suspender, reativar e o `vincular`) a trava de forma exclusiva; quem depende dela (publicar e
 * propor), de forma compartilhada, como primeira trava, antes de ler o `kycs` (ninguém trava o `kycs`). A conta vem primeiro
 * porque o "Criar a fazenda" trava a conta e depois o titular. As fazendas do titular se travam só pela chave: os números vêm de
 * uma leitura comum depois do titular, e o `titular_id`, o `apagada_em` e o papel se conferem nas linhas travadas.
 *
 * Nenhuma trava nova depois do primeiro `registrarEvento` (DA13). Só este arquivo chama `lockForUpdate`: o teste TravasSoNaAjudaTest garante.
 */
class Travas
{
    /**
     * A trava da taxa da venda (DQ10), do lado de quem vende: compartilhada, na linha do Responsável Fiscal. Sem a linha, o MySQL
     * trava o intervalo dela, e quem grava a primeira taxa espera a venda para inseri-la.
     */
    public function responsavelFiscal(int $fazendaId): void
    {
        ResponsavelFiscal::where('fazenda_id', $fazendaId)->sharedLock()->first();
    }

    /** A mesma linha, do lado de quem muda a taxa: exclusiva. Nula se a fazenda ainda não tem. */
    public function responsavelFiscalParaMudar(int $fazendaId): ?ResponsavelFiscal
    {
        return ResponsavelFiscal::where('fazenda_id', $fazendaId)->lockForUpdate()->first();
    }

    /** O lote da fazenda (a consulta do `travarLote` de sempre); nulo se não é dela. */
    public function lote(int $fazendaId, int $loteId): ?Lote
    {
        return Lote::where('fazenda_id', $fazendaId)->where('id', $loteId)->lockForUpdate()->first();
    }

    /**
     * Os lotes, só pela chave, em ordem de id (E4-A4.05, LP14): o dividir, o juntar e o desfazer das duas operações.
     * A fazenda e o `desfeito_em` se conferem em PHP, nas linhas travadas. Id que não existe não vem.
     *
     * @param  array<int, int>  $ids
     * @return Collection<int, Lote>
     */
    public function lotes(array $ids): Collection
    {
        $ids = $this->ids($ids);

        return $ids === [] ? collect() : Lote::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    /**
     * Os ids de todos os animais que apontam para o lote, em qualquer situação, travados
     * (D3 dos acertos). Só com o lote já travado: o `lote_id` só muda sob a trava do lote.
     *
     * @return array<int, int>
     */
    public function idsDoLote(int $loteId): array
    {
        return DB::table('animais')->where('lote_id', $loteId)->orderBy('id')->lockForUpdate()
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Os animais, só pela chave, em ordem de id. Linhas inteiras (com `fazenda_id`, `lote_id`,
     * `status` e `piquete_id`) para a conferência em PHP. Id que não existe simplesmente não vem.
     *
     * @param  array<int, int>  $ids
     * @return Collection<int, object>
     */
    public function animais(array $ids): Collection
    {
        $ids = $this->ids($ids);

        return $ids === [] ? collect() : DB::table('animais')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
    }

    /**
     * Os piquetes, só pela chave, em ordem de id, por id. A fazenda se confere em PHP.
     *
     * @param  array<int, int>  $ids
     * @return Collection<int, Piquete>
     */
    public function piquetes(array $ids): Collection
    {
        $ids = $this->ids($ids);

        return $ids === [] ? collect() : Piquete::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    /** O movimento, só pela chave; a fazenda se confere em PHP. */
    public function movimento(int $id): ?MovimentoPastagem
    {
        return MovimentoPastagem::where('id', $id)->lockForUpdate()->first();
    }

    /** O anúncio, só pela chave: exclusiva, ou compartilhada para o propor (a negociação só precisa que ele não mude). */
    public function anuncio(int $id, bool $compartilhada = false): ?Anuncio
    {
        $consulta = Anuncio::where('id', $id);

        return ($compartilhada ? $consulta->sharedLock() : $consulta->lockForUpdate())->first();
    }

    /**
     * Os anúncios, só pela chave, em ordem de id, exclusivas: a suspensão trava todos de uma vez, antes das negociações (DQ13-R).
     * O estado se confere em PHP, nas linhas travadas.
     *
     * @param  array<int, int>  $ids
     * @return Collection<int, Anuncio>
     */
    public function anuncios(array $ids): Collection
    {
        $ids = $this->ids($ids);

        return $ids === [] ? collect() : Anuncio::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    /** A negociação, só pela chave (exclusiva). */
    public function negociacao(int $id): ?Negociacao
    {
        return Negociacao::where('id', $id)->lockForUpdate()->first();
    }

    /**
     * As outras negociações abertas (proposta ou aceita) do anúncio, em ordem de id, exclusivas. A única trava por
     * índice: só com a trava do anúncio já em mãos. O índice (anuncio_id, id) é forçado e o `id` da própria negociação
     * não filtra no SQL (sai no PHP, e a trava dela já é desta transação): com `id !=` e `order by id` o MySQL
     * varria o PRIMARY e travava linhas de outros anúncios (1213 no O5, 11/12/2026).
     *
     * @return Collection<int, Negociacao>
     */
    public function negociacoesAbertasDoAnuncio(int $anuncioId, int $exceto): Collection
    {
        return Negociacao::where('anuncio_id', $anuncioId)
            ->forceIndex('negociacoes_anuncio_id_id_index')
            ->whereIn('status', ['proposta', 'aceita'])
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->reject(fn (Negociacao $negociacao) => (int) $negociacao->id === $exceto)
            ->values();
    }

    /**
     * A fazenda, só pela chave, exclusiva: a primeira consulta de toda ação de equipe ou de dados da fazenda (DA14).
     * Quem registra algo na fazenda pega a compartilhada (a chave estrangeira, DA13) e fica na fila atrás desta.
     * Depois dela só se trava papel e convite; nenhuma gravação trava os dois.
     */
    public function fazendaExclusiva(int $id): ?Fazenda
    {
        return Fazenda::where('id', $id)->lockForUpdate()->first();
    }

    /**
     * A conta (a linha de `usuarios`, exclusiva), AL8: a criação de fazenda e o aceite de convite de gerente se enfileiram por ela.
     * Vem antes de qualquer fazenda na transação (quem a tem pede fazendas depois, nunca o contrário): sem volta, sem deadlock.
     */
    public function conta(int $id): void
    {
        Usuario::where('id', $id)->lockForUpdate()->first();
    }

    /** A conta em trava compartilhada (DQ13-R): a primeira trava de quem mexe no titular, sem brigar com quem só grava evento com ela. */
    public function contaCompartilhada(int $id): void
    {
        Usuario::where('id', $id)->sharedLock()->first();
    }

    /** O titular, só pela chave: exclusiva para quem muda a verificação ou o documento, compartilhada para quem depende dela (DQ13-R). */
    public function titular(int $id, bool $compartilhada = false): ?Titular
    {
        $consulta = Titular::where('id', $id);

        return ($compartilhada ? $consulta->sharedLock() : $consulta->lockForUpdate())->first();
    }

    /** O convite, só pela chave (exclusiva), depois da fazenda: a ordem é fazenda, papéis, convites (DA14). */
    public function convite(int $id): ?Convite
    {
        return Convite::where('id', $id)->lockForUpdate()->first();
    }

    /**
     * A sessão de pesagem, só pela chave (exclusiva), depois dos animais dela (LP37): o desfazer da sessão e o desfazer da compra que a
     * leva junto travam na mesma ordem, primeiro os animais e depois esta linha. A fazenda se confere em PHP.
     */
    public function sessaoPesagem(int $id): ?SessaoPesagem
    {
        return SessaoPesagem::where('id', $id)->lockForUpdate()->first();
    }

    /**
     * O envio do campo, só pela chave (exclusiva), antes dos animais em todo caminho (LVQ12): a validação, o "Lançar como…", a volta
     * para "A validar" e o desfazer do fato que veio de um envio. No desfazer da pesagem, depois da sessão. A fazenda e a situação se
     * conferem em PHP, na linha travada.
     */
    public function envio(int $id): ?EnvioCampo
    {
        return EnvioCampo::where('id', $id)->lockForUpdate()->first();
    }

    /** A fazenda, só pela chave, compartilhada: o recebimento do envio pega antes do papel, na ordem do `tirar` (fazenda, papel). */
    public function fazendaCompartilhada(int $id): ?Fazenda
    {
        return Fazenda::where('id', $id)->sharedLock()->first();
    }

    /**
     * O papel ativo da conta na fazenda, lido sob trava compartilhada (LVQ6): o `tirar` e o `sair` gravam a mesma linha, e assim a corrida
     * entre o envio e a saída dá "entra antes" ou "recusado", nunca "entra depois".
     *
     * @param  array<int, string>  $papeis
     */
    public function papelAtivoCompartilhado(int $usuarioId, int $fazendaId, array $papeis): bool
    {
        return Papel::where('usuario_id', $usuarioId)->where('fazenda_id', $fazendaId)->where('ativo', true)->whereIn('papel', $papeis)->sharedLock()->exists();
    }

    /** O fornecedor, só pela chave (compartilhada, DA3). */
    public function fornecedor(int $id): ?Fornecedor
    {
        return Fornecedor::where('id', $id)->sharedLock()->first();
    }

    /**
     * As fazendas, só pela chave, compartilhada, em ordem de id (a mesma ordem em toda ação que cruza fazendas).
     *
     * @param  array<int, int>  $ids
     * @return Collection<int, Fazenda>
     */
    public function fazendas(array $ids): Collection
    {
        $ids = $this->ids($ids);

        return $ids === [] ? collect() : Fazenda::whereIn('id', $ids)->orderBy('id')->sharedLock()->get();
    }

    /** @return array<int, int> ids únicos, inteiros, em ordem */
    private function ids(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);

        return $ids;
    }
}
