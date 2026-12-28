<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ContractCalculationStrategy;
use App\Support\Branches;
use App\Support\CompanySettings as CS;
use App\Support\CreditScore;
use App\Support\Permissions;
use App\Support\Portfolio;
use App\Support\ProposalProvision;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Propostas de crédito com aprovação.
 *
 * Agente e gestor de crédito propõem; o gestor aprova até ao limite de Definições › Credit scoring
 * («limite_aprovacao_gestor»); acima disso só o administrador. Ninguém aprova a própria proposta,
 * excepto o administrador. Uma proposta aprovada é válida «validade_aprovacao_dias» e é a ÚNICA
 * forma de abrir um contrato (o desembolso consome-a).
 */
final class ProposalController extends Controller
{
    public const STATES = ['rascunho', 'submetida', 'devolvida', 'aprovada', 'rejeitada', 'cancelada', 'desembolsada', 'expirada', 'nao_levantada'];
    /** Estados em que o mutuário é avisado e o modelo usado. */
    public const NOTICES = ['aprovada' => 'Proposta aprovada', 'rejeitada' => 'Proposta recusada', 'nao_levantada' => 'Proposta não levantada'];

    /** Limites de montante e taxa da agência (null = sem limite). */
    public static function branchLimits(?int $branch): array
    {
        $none = ['credito_minimo' => null, 'credito_maximo' => null, 'taxa_minima' => null, 'taxa_maxima' => null];
        if (!$branch || !Schema::hasTable('cis_branches') || !Schema::hasColumn('cis_branches', 'credito_minimo')) return $none;
        $b = DB::table('cis_branches')->where('id', $branch)->first(['credito_minimo', 'credito_maximo', 'taxa_minima', 'taxa_maxima']);
        return $b ? array_map(fn ($v) => $v === null ? null : (float) $v, (array) $b) : $none;
    }

    /** Violações dos limites da agência para um montante e taxa. */
    public static function limitIssues(?int $branch, float $amount, ?float $rate): array
    {
        $l = self::branchLimits($branch);
        $f = fn ($v) => number_format((float) $v, 0, ',', ' ');
        $out = [];
        if ($l['credito_minimo'] !== null && $amount < $l['credito_minimo']) $out[] = 'Montante abaixo do mínimo da agência ('.$f($l['credito_minimo']).' MT).';
        if ($l['credito_maximo'] !== null && $amount > $l['credito_maximo']) $out[] = 'Montante acima do máximo da agência ('.$f($l['credito_maximo']).' MT).';
        if ($rate !== null && $l['taxa_minima'] !== null && $rate < $l['taxa_minima']) $out[] = 'Taxa abaixo da mínima da agência ('.(float) $l['taxa_minima'].'%).';
        if ($rate !== null && $l['taxa_maxima'] !== null && $rate > $l['taxa_maxima']) $out[] = 'Taxa acima da máxima da agência ('.(float) $l['taxa_maxima'].'%).';
        return $out;
    }

    private static function proposalBranch(?object $u): ?int
    {
        return Branches::userBranch($u) ?? (Branches::ready() ? Branches::principalId() : null);
    }
    private const TERMS = ['1 Semana', '2 Semanas', '3 Semanas', '1 Mês', '2 Meses', '3 Meses'];

    public static function ready(): bool
    {
        try {
            return Schema::hasTable('cis_credit_proposals') && Schema::hasTable('cis_credit_proposal_events');
        } catch (\Throwable) {
            return false;
        }
    }

    /** Propostas de reforço instaladas: a partir daí, o reforço de crédito exige uma proposta aprovada. */
    public static function reinforcementReady(): bool
    {
        try {
            return self::ready() && Schema::hasColumn('cis_credit_proposals', 'tipo');
        } catch (\Throwable) {
            return false;
        }
    }

    /** Propostas de alteração de termos instaladas (coluna «termos»). */
    public static function termsReady(): bool
    {
        try {
            return self::reinforcementReady() && Schema::hasColumn('cis_credit_proposals', 'termos');
        } catch (\Throwable) {
            return false;
        }
    }

    /** Dados do contrato em vigor (da proposta que o abriu), para propostas de reforço e de alteração de termos. */
    private static function originalData(Request $r, string $numero, string $label): array
    {
        $orig = DB::table('cis_credit_proposals')->whereIn('contract_number', \App\Services\ContractNumbering::aliases($numero))
            ->where(fn ($w) => $w->whereNull('tipo')->orWhere('tipo', 'novo'))->orderByDesc('id')->first();
        $keep = fn (string $k) => $r->filled($k) ? $r->input($k) : null;
        return [
            'finalidade' => $keep('finalidade') ?? mb_substr($label.' do contrato '.$numero.($orig ? ' · '.$orig->finalidade : ''), 0, 255),
            'finalidade_categoria' => $keep('finalidade_categoria') ?? ($orig->finalidade_categoria ?? null),
            'actividade' => $keep('actividade') ?? ($orig->actividade ?? null),
            'rendimento_mensal' => $keep('rendimento_mensal') ?? ($orig->rendimento_mensal ?? 0),
            'despesas_mensais' => $keep('despesas_mensais') ?? ($orig->despesas_mensais ?? 0),
            'outras_dividas_mensais' => $keep('outras_dividas_mensais') ?? ($orig->outras_dividas_mensais ?? 0),
            'garantias' => $keep('garantias') ?? ($orig->garantias ?? null),
        ];
    }

    /**
     * Alteração de termos: valida o contrato e os termos pedidos e calcula o novo plano sobre o saldo em aberto.
     * @return array{0: object, 1: array, 2: array, 3: array} [linha do contrato, saldo, termos, plano]
     */
    public static function termsPreview(Request $r): array
    {
        if (is_string($r->input('taxa'))) $r->merge(['taxa' => str_replace(',', '.', trim($r->input('taxa'))) ?: null]);
        $x = $r->validate([
            'client_id' => ['nullable', 'integer', 'min:1'], 'contrato_ref' => ['required', 'string', 'max:50'],
            'tipo_juro' => ['required', 'in:Fixo,Variável,Composto'], 'estrategia' => ['required', 'string', 'max:90'],
            'periodo_dias' => ['required', 'integer', 'in:15,30'], 'prazo' => ['required', 'in:'.implode(',', self::TERMS)],
            'modalidade' => ['required', 'in:Semanal,Mensal,Uma Parcela'], 'taxa' => ['required', 'numeric', 'gt:0', 'max:100'],
            'primeiro_vencimento' => ['nullable', 'date_format:Y-m-d'], 'juros_valor' => ['nullable', 'integer', 'min:0', 'max:16777216'],
            'perdao_juros' => ['nullable', 'numeric', 'min:0', 'max:16777216'], 'perdao_multa' => ['nullable', 'numeric', 'min:0', 'max:16777216'],
        ]);
        abort_unless(in_array($x['estrategia'], ContractCalculationStrategy::OPTIONS, true) && ContractCalculationStrategy::compatible($x['tipo_juro'], $x['estrategia']), 422,
            'O sistema de amortização não é compatível com o tipo de juro.');
        $rows = DB::connection('mysql_legacy')->table('Contractos')->whereIn('Nr do Contracto', \App\Services\ContractNumbering::aliases($x['contrato_ref']))->orderBy('Ordem')->get();
        abort_if($rows->isEmpty(), 422, 'Contrato '.$x['contrato_ref'].' não encontrado.');
        $first = $rows->first();
        abort_if(isset($x['client_id']) && (int) $x['client_id'] !== (int) $first->{'Nº de Cliente'}, 422, 'O contrato '.$x['contrato_ref'].' não pertence a este mutuário.');
        abort_if(($first->{'Estado do Contrato'} ?? '') === 'Abatido', 422, 'O contrato está abatido: não se alteram os termos.');
        $bal = \App\Support\ContractRestructure::balance($rows, now('Africa/Maputo')->toDateString());
        abort_if($bal['prestacoes'] === 0, 422, 'O contrato não tem prestações em aberto.');
        $terms = [
            'tipo_juro' => $x['tipo_juro'], 'estrategia' => $x['estrategia'], 'periodo_dias' => (int) $x['periodo_dias'], 'prazo' => $x['prazo'],
            'modalidade' => $x['modalidade'], 'taxa' => (float) $x['taxa'], 'primeiro_vencimento' => $x['primeiro_vencimento'] ?? null,
            'juros_valor' => isset($x['juros_valor']) ? (int) $x['juros_valor'] : null,
            'perdao_juros' => (float) ($x['perdao_juros'] ?? 0), 'perdao_multa' => (float) ($x['perdao_multa'] ?? 0),
        ];
        $plan = \App\Support\ContractRestructure::plan($bal, $terms, now('Africa/Maputo')->toDateString());
        return [$first, $bal, $terms, $plan];
    }

    /** POST propostas/termos/simular : novo plano sobre o saldo em aberto, sem gravar. */
    public function termsSimulate(Request $r)
    {
        Permissions::require($r->user(), ['propostas.criar', 'propostas.aprovar']);
        [$first, $bal, , $plan] = self::termsPreview($r);
        Portfolio::requireClient($r->user(), (int) $first->{'Nº de Cliente'});
        return response()->json(['contrato' => (string) $first->{'Nr do Contracto'}, 'cliente' => ['id' => (int) $first->{'Nº de Cliente'}, 'nome' => (string) $first->{'Nome do Cliente'}],
            'actual' => ['tipo_juro' => $first->{'Tipo de Juro'}, 'taxa' => $first->{'% de Juro'}, 'prazo' => $first->{'Prazo/Duração'}, 'modalidade' => $first->{'M. Pagamento'}]] + $plan)
            ->header('Cache-Control', 'no-store, private');
    }

    /** Prestação a reforçar: do mutuário, em aberto e com juro não variável. */
    private static function reinforcementTarget(int $client, string $numero, int $ordem): object
    {
        $row = DB::connection('mysql_legacy')->table('Contractos')->whereIn('Nr do Contracto', \App\Services\ContractNumbering::aliases($numero))
            ->where('Ordem', $ordem)->first();
        abort_unless($row, 422, 'Prestação do contrato não encontrada.');
        abort_unless((int) $row->{'Nº de Cliente'} === $client, 422, 'O contrato '.$numero.' não pertence a este mutuário.');
        abort_unless(in_array($row->Estado, ['Pendente', 'Pagamento Atrasado'], true), 422, 'A prestação '.$row->{'Nº da Parcela'}.' não está em aberto.');
        abort_if(str_starts_with(mb_strtolower(trim((string) $row->{'Tipo de Juro'})), 'vari'), 422, 'O reforço não se aplica a juro variável.');
        return $row;
    }

    private function needReady(): void
    {
        abort_unless(self::ready(), 503, 'Propostas de crédito ainda não activadas. Contacte o suporte técnico.');
    }

    /** Propostas que o utilizador pode ver: todas (admin), da agência, ou só as suas/dos seus mutuários (agente). */
    private function scoped(Request $r)
    {
        $u = $r->user();
        $q = DB::table('cis_credit_proposals');
        $branch = Branches::scope($u, $r->query('agencia'));
        if ($branch !== null) $q->where(fn ($w) => $w->where('branch_id', $branch)->orWhereNull('branch_id'));
        if (Portfolio::kind($u) !== null) {
            $clients = Portfolio::clients($u) ?? [];
            $q->where(fn ($w) => $w->where('created_by', $u->id)->orWhereIn('client_id', $clients ?: [0]));
        }
        return $q;
    }

    /** Proposta visível ao utilizador (dossier do crédito). */
    public function visible(Request $r, int $id): object
    {
        $this->needReady();
        return $this->find($r, $id);
    }

    private function find(Request $r, int $id): object
    {
        $p = $this->scoped($r)->where('id', $id)->first();
        abort_unless($p, 404, 'Proposta não encontrada.');
        return $p;
    }

    /** Limite de aprovação do utilizador (null = sem limite). */
    public static function approvalLimit(?object $u): ?float
    {
        if (!Permissions::can($u, 'propostas.aprovar')) return 0.0;
        if (($u->role ?? '') === 'administrador') return null;
        return CS::num('limite_aprovacao_gestor');
    }

    private static function canDecide(?object $u, object $p): array
    {
        if (!Permissions::can($u, 'propostas.aprovar')) return [false, 'Sem permissão para aprovar propostas.'];
        if ((int) $p->created_by === (int) $u->id && ($u->role ?? '') !== 'administrador') return [false, 'Não pode decidir uma proposta criada por si.'];
        $limit = self::approvalLimit($u);
        if ($limit !== null && (float) $p->montante > $limit) return [false, 'Montante acima do seu limite de aprovação ('.number_format($limit, 0, ',', ' ').' MT): decisão do administrador.'];
        return [true, null];
    }

    private static function event(int $id, string $accao, ?string $de, ?string $para, ?string $notas, int $user): void
    {
        DB::table('cis_credit_proposal_events')->insert(['proposal_id' => $id, 'accao' => $accao, 'de' => $de, 'para' => $para,
            'notas' => $notas !== null && trim($notas) !== '' ? mb_substr(trim($notas), 0, 2000) : null, 'user_id' => $user, 'created_at' => now()]);
    }

    /** Aprovadas com validade vencida passam a «expirada». */
    private static function expire(): void
    {
        $ids = DB::table('cis_credit_proposals')->where('status', 'aprovada')->where('valida_ate', '<', now('Africa/Maputo')->toDateString())->pluck('id');
        foreach ($ids as $id) {
            if (DB::table('cis_credit_proposals')->where('id', $id)->where('status', 'aprovada')->update(['status' => 'expirada', 'updated_at' => now()])) {
                self::event((int) $id, 'expirou', 'aprovada', 'expirada', 'Validade da aprovação terminou sem desembolso.', 0);
            }
        }
    }

    private static function names(array $ids): array
    {
        return DB::table('users')->whereIn('id', array_filter(array_unique($ids)) ?: [0])->pluck('name', 'id')->map(fn ($n) => (string) $n)->all();
    }

    private static function out(object $p, array $names): array
    {
        $a = $p->analise ? json_decode((string) $p->analise, true) : null;
        return [
            'id' => (int) $p->id, 'numero' => $p->numero, 'estado' => $p->status,
            'mutuario' => ['id' => (int) $p->client_id, 'nome' => $p->client_name],
            'montante' => (int) $p->montante, 'montante_aprovado' => $p->montante_aprovado !== null ? (int) $p->montante_aprovado : null,
            'tipo_juro' => $p->tipo_juro, 'estrategia' => $p->estrategia, 'periodo_dias' => (int) $p->periodo_dias, 'prazo' => $p->prazo,
            'modalidade' => $p->modalidade, 'taxa' => $p->taxa !== null ? (float) $p->taxa : null, 'taxa_aprovada' => $p->taxa_aprovada !== null ? (float) $p->taxa_aprovada : null,
            'finalidade' => $p->finalidade, 'finalidade_categoria' => $p->finalidade_categoria ?? null, 'actividade' => $p->actividade,
            'encargos' => (function () use ($p) { $cap = (int) ($p->montante_aprovado ?? $p->montante) * 100; $fee = \App\Support\CreditCharges::operationFee($cap, true);
                return ['taxa_operacao' => \App\Services\CashAccountLedger::amount($fee), 'valor_entregue' => \App\Services\CashAccountLedger::amount($cap - $fee)]; })(),
            'rendimento_mensal' => $p->rendimento_mensal, 'despesas_mensais' => $p->despesas_mensais, 'outras_dividas_mensais' => $p->outras_dividas_mensais,
            'garantias' => $p->garantias, 'observacoes' => $p->observacoes, 'analise' => $a,
            'decisao_notas' => $p->decisao_notas, 'decidido_por' => $p->decided_by ? ($names[$p->decided_by] ?? null) : null, 'decidido_em' => $p->decided_at,
            'valida_ate' => $p->valida_ate, 'contrato' => $p->contract_number,
            'criado_por' => $names[$p->created_by] ?? null, 'criado_por_id' => (int) $p->created_by, 'criado_em' => $p->created_at, 'submetido_em' => $p->submitted_at,
            'agencia' => $p->branch_id ? Branches::label((int) $p->branch_id) : null,
            'avisado' => isset(self::NOTICES[$p->status]) ? (($p->avisado_estado ?? null) === $p->status) : null,
            'tipo' => ($p->tipo ?? 'novo') ?: 'novo', 'contrato_ref' => $p->contrato_ref ?? null,
            'termos' => isset($p->termos) && $p->termos ? json_decode((string) $p->termos, true) : null,
            'prestacao_ref' => isset($p->prestacao_ref) ? (int) $p->prestacao_ref : null,
        ];
    }

    public function index(Request $r)
    {
        Permissions::require($r->user(), ['propostas.criar', 'propostas.aprovar', 'contratos.abrir']);
        if (!self::ready()) return response()->json(['instalado' => false, 'data' => [], 'contagem' => []]);
        self::expire();
        $f = $r->validate(['estado' => ['nullable', 'in:'.implode(',', self::STATES).',para_decidir,todas'], 'q' => ['nullable', 'string', 'max:100']]);
        $u = $r->user();
        $all = $this->scoped($r)->orderByDesc('id')->limit(500)->get();
        $limit = self::approvalLimit($u);
        $toDecide = $all->filter(fn ($p) => $p->status === 'submetida' && self::canDecide($u, $p)[0]);
        $list = match ($f['estado'] ?? 'todas') {
            'todas' => $all, 'para_decidir' => $toDecide, default => $all->where('status', $f['estado']),
        };
        if (($term = trim((string) ($f['q'] ?? ''))) !== '') {
            $list = $list->filter(fn ($p) => stripos($p->client_name.' '.$p->numero.' '.$p->contract_number, $term) !== false);
        }
        $names = self::names($all->pluck('created_by')->merge($all->pluck('decided_by'))->all());
        return response()->json([
            'instalado' => true,
            'data' => $list->values()->map(fn ($p) => self::out($p, $names))->all(),
            'contagem' => ['para_decidir' => $toDecide->count()] + $all->countBy('status')->all(),
            'limite_aprovacao' => $limit, 'validade_dias' => (int) CS::get('validade_aprovacao_dias'),
            'avisos_por_enviar' => Schema::hasColumn('cis_credit_proposals', 'avisado_estado')
                ? $all->filter(fn ($p) => isset(self::NOTICES[$p->status]) && ($p->avisado_estado ?? null) !== $p->status)->count() : 0,
            'limites_agencia' => self::branchLimits(self::proposalBranch($u)),
            'reforco' => self::reinforcementReady(), 'termos' => self::termsReady(),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function show(Request $r, int $id)
    {
        Permissions::require($r->user(), ['propostas.criar', 'propostas.aprovar', 'contratos.abrir']);
        $this->needReady();
        self::expire();
        $p = $this->find($r, $id);
        $ev = DB::table('cis_credit_proposal_events')->where('proposal_id', $id)->orderBy('id')->get();
        $names = self::names(array_merge([$p->created_by, $p->decided_by], $ev->pluck('user_id')->all()));
        $u = $r->user();
        [$decide, $why] = self::canDecide($u, $p);
        $mine = (int) $p->created_by === (int) $u->id || ($u->role ?? '') === 'administrador';
        $history = CreditScore::forClient((int) $p->client_id);
        $live = in_array($p->status, ['rascunho', 'devolvida'], true) ? CreditScore::analyse((array) $p, $history) : null;
        if ($live) $live['alertas'] = array_merge(self::limitIssues($p->branch_id ? (int) $p->branch_id : null, (float) $p->montante, $live['taxa'] !== null ? (float) $live['taxa'] : null), $live['alertas']);
        $accepted=$ev->last(fn ($event)=>$event->accao==='risco_aceite');
        return response()->json(self::out($p, $names) + [
            'provisao'=>in_array($p->status,['rascunho','devolvida','submetida'],true)
                ? ProposalProvision::assess($id,$history,(int)$p->montante) : null,
            'provisao_aceite'=>$accepted ? json_decode((string)$accepted->notas,true) : null,
            'limites_agencia' => self::branchLimits($p->branch_id ? (int) $p->branch_id : null),
            'aviso' => self::notice($p),
            // Alteração de termos: o novo plano com o saldo de hoje e os termos aprovados (ou pedidos).
            'termos_plano' => (($p->tipo ?? 'novo') === 'termos' && $p->contrato_ref && !in_array($p->status, ['desembolsada', 'cancelada', 'rejeitada', 'expirada'], true)) ? (function () use ($p) {
                try {
                    $rows = DB::connection('mysql_legacy')->table('Contractos')->where('Nr do Contracto', $p->contrato_ref)->orderBy('Ordem')->get();
                    $today = now('Africa/Maputo')->toDateString();
                    return \App\Support\ContractRestructure::plan(\App\Support\ContractRestructure::balance($rows, $today), \App\Support\ContractRestructure::termsOf($p), $today);
                } catch (\Throwable $e) {
                    return ['erro' => $e instanceof \Illuminate\Validation\ValidationException ? collect($e->errors())->flatten()->first() : 'Não foi possível calcular o novo plano.'];
                }
            })() : null,
            'reforco_prestacao' => (($p->tipo ?? 'novo') === 'reforco' && $p->contrato_ref) ? (function () use ($p) {
                try {
                    $row = DB::connection('mysql_legacy')->table('Contractos')->where('Nr do Contracto', $p->contrato_ref)->where('Ordem', (int) $p->prestacao_ref)
                        ->first(['Nº da Parcela', 'Capital', 'Valor a Pagar', 'Data de Cobrança', 'Estado']);
                } catch (\Throwable) { $row = null; }
                return $row ? ['parcela' => (string) $row->{'Nº da Parcela'}, 'capital' => (string) $row->Capital, 'valor_a_pagar' => (string) $row->{'Valor a Pagar'},
                    'vencimento' => substr((string) $row->{'Data de Cobrança'}, 0, 10), 'estado' => $row->Estado] : null;
            })() : null,
            'verificacao' => \App\Support\CreditDossier::checklist($p),
            'historico_mutuario' => $history,
            'analise_actual' => $live,
            'eventos' => $ev->map(fn ($e) => ['accao' => $e->accao, 'de' => $e->de, 'para' => $e->para, 'notas' => $e->accao==='risco_aceite' ? 'Classe de risco e provisão confirmadas na aprovação.' : $e->notas,
                'por' => $e->user_id ? ($names[$e->user_id] ?? '—') : 'Sistema', 'em' => $e->created_at])->all(),
            'pode' => [
                'editar' => $mine && in_array($p->status, ['rascunho', 'devolvida'], true) && Permissions::can($u, 'propostas.criar'),
                'submeter' => $mine && in_array($p->status, ['rascunho', 'devolvida'], true) && Permissions::can($u, 'propostas.criar'),
                'cancelar' => $mine && in_array($p->status, ['rascunho', 'submetida', 'devolvida', 'aprovada'], true),
                'decidir' => $p->status === 'submetida' && $decide, 'motivo_nao_decidir' => $p->status === 'submetida' && !$decide ? $why : null,
                'abrir_contrato' => $p->status === 'aprovada' && in_array($p->tipo ?? 'novo', ['novo', '', null], true) && Permissions::can($u, 'contratos.abrir'),
                'aplicar_termos' => $p->status === 'aprovada' && ($p->tipo ?? 'novo') === 'termos' && Permissions::can($u, 'contratos.alterar'),
                'reforcar' => $p->status === 'aprovada' && ($p->tipo ?? 'novo') === 'reforco' && Permissions::can($u, 'contratos.alterar'),
                'nao_levantada' => $p->status === 'aprovada' && ($mine || Permissions::can($u, 'propostas.aprovar', 'contratos.abrir')),
            ],
        ])->header('Cache-Control', 'no-store, private');
    }

    private function rules(Request $r): array
    {
        if (is_string($r->input('taxa'))) $r->merge(['taxa' => str_replace(',', '.', trim($r->input('taxa'))) ?: null]);
        // Reforço: as condições são as da prestação a reforçar (uma parcela, juro fixo); pede-se o montante e a análise.
        $reinforcement = null;
        if (self::termsReady() && $r->input('tipo') === 'termos') {
            // Alteração de termos: os termos e o montante (novo capital) vêm do cálculo sobre o saldo em aberto do contrato.
            [$first, $bal, $terms, $plan] = self::termsPreview($r);
            $numero = (string) $first->{'Nr do Contracto'};
            $reinforcement = ['tipo' => 'termos', 'contrato_ref' => $numero, 'prestacao_ref' => null, 'termos' => json_encode([
                'primeiro_vencimento' => $terms['primeiro_vencimento'], 'juros_valor' => $terms['juros_valor'],
                'perdao_juros' => $terms['perdao_juros'], 'perdao_multa' => $terms['perdao_multa'], 'saldo' => $bal,
            ], JSON_UNESCAPED_UNICODE)];
            $r->merge(['client_id' => (int) $first->{'Nº de Cliente'}, 'montante' => $plan['novo_capital']] + self::originalData($r, $numero, 'Alteração de termos'));
        } elseif (self::reinforcementReady() && $r->input('tipo') === 'reforco') {
            $x = $r->validate(['client_id' => ['nullable', 'integer', 'min:1'], 'contrato_ref' => ['required', 'string', 'max:50'], 'prestacao_ref' => ['required', 'integer', 'min:1']]);
            $owner = (int) DB::connection('mysql_legacy')->table('Contractos')->whereIn('Nr do Contracto', \App\Services\ContractNumbering::aliases($x['contrato_ref']))->value('Nº de Cliente');
            abort_unless($owner > 0, 422, 'Contrato '.$x['contrato_ref'].' não encontrado.');
            $row = self::reinforcementTarget(isset($x['client_id']) ? (int) $x['client_id'] : $owner, $x['contrato_ref'], (int) $x['prestacao_ref']);
            $reinforcement = ['tipo' => 'reforco', 'contrato_ref' => (string) $row->{'Nr do Contracto'}, 'prestacao_ref' => (int) $row->Ordem];
            // A finalidade e a situação financeira vêm do contrato em vigor (da proposta que o abriu); o pedido só traz o montante.
            $r->merge(['client_id' => $owner] + self::originalData($r, (string) $row->{'Nr do Contracto'}, 'Reforço'));
            $r->merge(['tipo_juro' => 'Fixo', 'estrategia' => ContractCalculationStrategy::FIXED_AMORTIZATION, 'periodo_dias' => 30, 'prazo' => '1 Mês',
                'modalidade' => 'Uma Parcela', 'taxa' => $r->input('taxa') ?: (is_numeric($row->{'% de Juro'}) && (float) $row->{'% de Juro'} > 0 ? (float) $row->{'% de Juro'} : null)]);
        }
        $d = $r->validate([
            'client_id' => ['required', 'integer', 'min:1'],
            'montante' => ['required', 'integer', 'min:1', 'max:16777216'],
            'tipo_juro' => ['required', 'in:Fixo,Variável,Composto'],
            'estrategia' => ['required', 'string', 'max:90'],
            'periodo_dias' => ['required', 'integer', 'in:15,30'],
            'prazo' => ['required', 'in:'.implode(',', self::TERMS)],
            'modalidade' => ['required', 'in:Semanal,Mensal,Uma Parcela'],
            'taxa' => ['nullable', 'numeric', 'gt:0', 'max:100'],
            'finalidade' => ['required', 'string', 'min:3', 'max:255'],
            'finalidade_categoria' => ['nullable', \Illuminate\Validation\Rule::in(\App\Support\CreditCharges::purposes())],
            'actividade' => ['nullable', 'string', 'max:160'],
            'rendimento_mensal' => ['required', 'numeric', 'min:0', 'max:1000000000'],
            'despesas_mensais' => ['nullable', 'numeric', 'min:0', 'max:1000000000'],
            'outras_dividas_mensais' => ['nullable', 'numeric', 'min:0', 'max:1000000000'],
            'garantias' => ['nullable', 'string', 'max:2000'],
            'observacoes' => ['nullable', 'string', 'max:2000'],
        ]);
        abort_unless(in_array($d['estrategia'], ContractCalculationStrategy::OPTIONS, true) && ContractCalculationStrategy::compatible($d['tipo_juro'], $d['estrategia']), 422,
            'O sistema de amortização não é compatível com o tipo de juro.');
        if ($d['tipo_juro'] !== 'Fixo') abort_if(empty($d['taxa']), 422, 'Indique a taxa de juro.');
        if (self::reinforcementReady()) $d += $reinforcement ?? ['tipo' => 'novo', 'contrato_ref' => null, 'prestacao_ref' => null];
        if (self::termsReady()) $d += ['termos' => null];
        else unset($d['termos']);
        $d['despesas_mensais'] ??= 0; $d['outras_dividas_mensais'] ??= 0;
        $d['taxa'] = $d['taxa'] ?? null;
        if (!\Illuminate\Support\Facades\Schema::hasColumn('cis_credit_proposals', 'finalidade_categoria')) unset($d['finalidade_categoria']);
        else $d['finalidade_categoria'] = $d['finalidade_categoria'] ?? null;
        return $d;
    }

    private function client(Request $r, int $id): object
    {
        Portfolio::requireClient($r->user(), $id);
        $c = DB::connection('mysql_legacy')->table('Clientes')->where('ID', $id)->first(['ID', 'Nome Completo', 'Cidade']);
        abort_unless($c, 422, 'Mutuário inexistente.');
        \App\Support\ClientRegistry::requireClear($id);
        return $c;
    }

    /** Prévia da análise (sem gravar). */
    public function analyse(Request $r)
    {
        Permissions::require($r->user(), ['propostas.criar', 'propostas.aprovar']);
        $d = $this->rules($r);
        $this->client($r, (int) $d['client_id']);
        $h = CreditScore::forClient((int) $d['client_id']);
        $a = CreditScore::analyse($d, $h);
        $branch = self::proposalBranch($r->user());
        $a['alertas'] = array_merge(self::limitIssues($branch, (float) $d['montante'], $a['taxa'] !== null ? (float) $a['taxa'] : null), $a['alertas']);
        return response()->json(['historico_mutuario' => $h, 'analise' => $a, 'limites_agencia' => self::branchLimits($branch)])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $r)
    {
        $u = $r->user();
        Permissions::require($u, 'propostas.criar');
        $this->needReady();
        $d = $this->rules($r);
        $c = $this->client($r, (int) $d['client_id']);
        $id = DB::transaction(function () use ($d, $c, $u) {
            $year = now('Africa/Maputo')->format('Y');
            $last = DB::table('cis_credit_proposals')->where('numero', 'like', "PROP-$year-%")->lockForUpdate()->max('numero');
            $seq = $last ? ((int) substr((string) $last, -4)) + 1 : 1;
            $id = DB::table('cis_credit_proposals')->insertGetId($d + [
                'numero' => sprintf('PROP-%s-%04d', $year, $seq), 'client_name' => mb_substr((string) $c->{'Nome Completo'}, 0, 160),
                'branch_id' => self::proposalBranch($u),
                'status' => 'rascunho', 'created_by' => $u->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            self::event($id, 'criada', null, 'rascunho', null, (int) $u->id);
            return $id;
        });
        return $this->show($r, $id)->setStatusCode(201);
    }

    public function update(Request $r, int $id)
    {
        $u = $r->user();
        Permissions::require($u, 'propostas.criar');
        $this->needReady();
        $p = $this->find($r, $id);
        abort_unless(in_array($p->status, ['rascunho', 'devolvida'], true), 409, 'Só é possível alterar propostas em rascunho ou devolvidas.');
        abort_unless((int) $p->created_by === (int) $u->id || $u->role === 'administrador', 403, 'Só quem criou a proposta a pode alterar.');
        $d = $this->rules($r);
        $c = $this->client($r, (int) $d['client_id']);
        DB::table('cis_credit_proposals')->where('id', $id)->update($d + ['client_name' => mb_substr((string) $c->{'Nome Completo'}, 0, 160), 'updated_at' => now()]);
        self::event($id, 'alterada', $p->status, $p->status, null, (int) $u->id);
        return $this->show($r, $id);
    }

    public function submit(Request $r, int $id)
    {
        $u = $r->user();
        Permissions::require($u, 'propostas.criar');
        $this->needReady();
        $p = $this->find($r, $id);
        \App\Support\ClientRegistry::requireClear((int) $p->client_id);
        abort_unless(in_array($p->status, ['rascunho', 'devolvida'], true), 409, 'A proposta já foi submetida.');
        abort_unless((int) $p->created_by === (int) $u->id || $u->role === 'administrador', 403, 'Só quem criou a proposta a pode submeter.');
        $h = CreditScore::forClient((int) $p->client_id);
        $a = CreditScore::analyse((array) $p, $h);
        abort_if($a['prestacao'] === null, 422, 'Não foi possível calcular as prestações: '.implode(' ', $a['alertas']));
        $lim = self::limitIssues($p->branch_id ? (int) $p->branch_id : null, (float) $p->montante, $a['taxa'] !== null ? (float) $a['taxa'] : null);
        abort_if($lim, 422, implode(' ', $lim));
        $n = DB::table('cis_credit_proposals')->where('id', $id)->whereIn('status', ['rascunho', 'devolvida'])
            ->update(['status' => 'submetida', 'submitted_at' => now(), 'analise' => json_encode(['calculo' => $a, 'historico' => $h], JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
        abort_unless($n === 1, 409, 'A proposta foi alterada entretanto.');
        self::event($id, 'submetida', $p->status, 'submetida', $r->input('notas'), (int) $u->id);
        return $this->show($r, $id);
    }

    public function decide(Request $r, int $id)
    {
        $u = $r->user();
        $this->needReady();
        $d = $r->validate([
            'decisao' => ['required', 'in:aprovar,rejeitar,devolver'],
            'notas' => ['nullable', 'string', 'max:2000'],
            'montante_aprovado' => ['nullable', 'integer', 'min:1'],
            'taxa_aprovada' => ['nullable', 'numeric', 'gt:0', 'max:100'],
            'risco_confirmado' => ['sometimes','accepted'],
            'risco_versao' => ['nullable','string','size:64'],
        ]);
        $p = $this->find($r, $id);
        abort_unless($p->status === 'submetida', 409, 'Só se decidem propostas submetidas.');
        if ($d['decisao'] === 'aprovar') {
            \App\Support\ClientRegistry::requireClear((int) $p->client_id);
            foreach (\App\Support\CreditDossier::guarantors((int) $p->id) as $g) {
                abort_if($g['lista_negra'] ?? false, 422, 'O avalista '.$g['nome'].' está na lista negra. Retire-o da proposta antes de aprovar.');
            }
        }
        [$ok, $why] = self::canDecide($u, $p);
        abort_unless($ok, 403, $why);
        $notes = trim((string) ($d['notas'] ?? ''));
        if ($d['decisao'] !== 'aprovar') abort_if(mb_strlen($notes) < 5, 422, $d['decisao'] === 'rejeitar' ? 'Indique o motivo da rejeição.' : 'Indique o que deve ser corrigido.');
        $provision=null;
        $upd = ['decided_by' => $u->id, 'decided_at' => now(), 'decisao_notas' => $notes ?: null, 'updated_at' => now()];
        if ($d['decisao'] === 'aprovar') {
            $amount = (int) ($d['montante_aprovado'] ?? $p->montante);
            abort_if($amount > (int) $p->montante, 422, 'O montante aprovado não pode ser superior ao pedido.');
            $limit = self::approvalLimit($u);
            abort_if($limit !== null && $amount > $limit, 403, 'Montante acima do seu limite de aprovação.');
            // Juro fixo: a taxa vem sempre da tabela de preços no desembolso.
            $rate = $p->tipo_juro === 'Fixo' ? null : ($d['taxa_aprovada'] ?? ($p->taxa !== null ? (float) $p->taxa : null));
            if ($rate !== null) abort_unless(abs($rate - round($rate)) < 0.000001, 422, 'A taxa tem de ser um número inteiro.');
            $lim = self::limitIssues($p->branch_id ? (int) $p->branch_id : null, (float) $amount, $rate);
            abort_if($lim, 422, implode(' ', $lim));
            $miss = \App\Support\CreditDossier::checklist($p, (float) $amount)['em_falta'];
            abort_if($miss, 422, 'Dossier incompleto: '.implode('; ', $miss).'.');
            CS::load(true);
            $provision=ProposalProvision::assess($id,CreditScore::forClient((int)$p->client_id),$amount);
            abort_if($provision['taxa']===null,422,'Configure a taxa de provisão desta classe em Definições › Credit scoring.');
            abort_unless(!empty($d['risco_confirmado']),422,'Confirme a revisão da classe de risco e da provisão.');
            abort_unless(hash_equals($provision['versao'],$d['risco_versao']??''),409,'A avaliação de risco mudou. Actualize a ficha e reveja a provisão.');
            $upd += ['status' => 'aprovada', 'montante_aprovado' => $amount, 'taxa_aprovada' => $rate,
                'valida_ate' => now('Africa/Maputo')->addDays(max(1, (int) CS::get('validade_aprovacao_dias')))->toDateString()];
        } else {
            $upd += ['status' => $d['decisao'] === 'rejeitar' ? 'rejeitada' : 'devolvida'];
        }
        DB::transaction(function () use ($id,$p,$upd,$d,$notes,$u,$provision) {
            $n=DB::table('cis_credit_proposals')->where('id',$id)->where('status','submetida')->update($upd);
            abort_unless($n===1,409,'A proposta foi decidida entretanto.');
            self::event($id,['aprovar'=>'aprovada','rejeitar'=>'rejeitada','devolver'=>'devolvida'][$d['decisao']],
                'submetida',$upd['status'],$notes.($d['decisao']==='aprovar' && $upd['montante_aprovado']!==(int)$p->montante
                    ? ' (montante aprovado: '.$upd['montante_aprovado'].' MT)' : ''),(int)$u->id);
            if ($provision!==null) self::event($id,'risco_aceite',null,null,
                json_encode($provision,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),(int)$u->id);
        });
        return $this->show($r, $id);
    }

    public function cancel(Request $r, int $id)
    {
        $u = $r->user();
        $this->needReady();
        $p = $this->find($r, $id);
        abort_unless(in_array($p->status, ['rascunho', 'submetida', 'devolvida', 'aprovada'], true), 409, 'Esta proposta já não pode ser cancelada.');
        abort_unless((int) $p->created_by === (int) $u->id || $u->role === 'administrador', 403, 'Só quem criou a proposta (ou o administrador) a pode cancelar.');
        $notes = trim((string) $r->input('notas', ''));
        abort_if(mb_strlen($notes) < 5, 422, 'Indique o motivo do cancelamento.');
        DB::table('cis_credit_proposals')->where('id', $id)->where('status', $p->status)->update(['status' => 'cancelada', 'updated_at' => now()]);
        self::event($id, 'cancelada', $p->status, 'cancelada', $notes, (int) $u->id);
        return $this->show($r, $id);
    }

    /** Aprovada mas o mutuário não levantou o crédito (Loandisk: «Not Taken Up»). */
    public function notTaken(Request $r, int $id)
    {
        $u = $r->user();
        $this->needReady();
        $p = $this->find($r, $id);
        abort_unless($p->status === 'aprovada', 409, 'Só uma proposta aprovada pode ficar como não levantada.');
        abort_unless((int) $p->created_by === (int) $u->id || Permissions::can($u, 'propostas.aprovar', 'contratos.abrir'), 403, 'Sem permissão.');
        $notes = trim((string) $r->input('notas', ''));
        abort_if(mb_strlen($notes) < 5, 422, 'Indique o motivo (ex.: o mutuário desistiu).');
        DB::table('cis_credit_proposals')->where('id', $id)->where('status', 'aprovada')->update(['status' => 'nao_levantada', 'updated_at' => now()]);
        self::event($id, 'nao_levantada', 'aprovada', 'nao_levantada', $notes, (int) $u->id);
        return $this->show($r, $id);
    }

    /** Aviso ao mutuário para o estado actual (aprovada / recusada / não levantada). */
    public static function notice(object $p): ?array
    {
        if (!isset(self::NOTICES[$p->status])) return null;
        $tpl = DB::table('cis_message_templates')->where('name', self::NOTICES[$p->status])->value('body');
        if ($tpl === null) return null;
        $phone = null;
        try {
            $db = DB::connection('mysql_legacy');
            if ($db->getSchemaBuilder()->hasColumn('Clientes', 'Contacto')) $phone = trim((string) $db->table('Clientes')->where('ID', $p->client_id)->value('Contacto')) ?: null;
        } catch (\Throwable) {}
        $name = trim((string) $p->client_name);
        $v = ['Primeiro Nome' => explode(' ', $name)[0] ?? $name, 'Nome Completo' => $name, 'Número da Proposta' => $p->numero,
            'Montante Aprovado' => number_format((float) ($p->montante_aprovado ?? $p->montante), 2, ',', ' '), 'Montante Pedido' => number_format((float) $p->montante, 2, ',', ' '),
            'Válida Até' => $p->valida_ate ? implode('/', array_reverse(explode('-', substr((string) $p->valida_ate, 0, 10)))) : '', 'Motivo' => (string) ($p->decisao_notas ?? '')];
        $msg = preg_replace_callback('/\{([^{}]{1,40})\}/u', fn ($m) => $v[$m[1]] ?? $m[0], $tpl);
        return ['estado' => $p->status, 'modelo' => self::NOTICES[$p->status], 'mensagem' => $msg, 'contacto' => $phone,
            'telefone' => MessageCenterController::phone($phone), 'enviado' => ($p->avisado_estado ?? null) === $p->status, 'enviado_em' => $p->avisado_em ?? null];
    }

    /** Avisos por enviar (grupo «propostas» do Centro de Mensagens). */
    public static function pendingNotices(Request $r): array
    {
        if (!self::ready() || !Schema::hasColumn('cis_credit_proposals', 'avisado_estado')) return [];
        self::expire();
        $q = (new self())->scoped($r)->whereIn('status', array_keys(self::NOTICES))
            ->where(fn ($w) => $w->whereNull('avisado_estado')->orWhereColumn('avisado_estado', '<>', 'status'))
            ->where('updated_at', '>=', now()->subDays(30));
        $out = [];
        foreach ($q->orderBy('updated_at')->get() as $p) {
            $n = self::notice($p);
            if (!$n) continue;
            $out[] = ['contrato' => $p->numero, 'cliente' => $p->client_name, 'cliente_id' => (int) $p->client_id, 'contacto' => $n['contacto'], 'telefone' => $n['telefone'],
                'contacto_alternativo' => null, 'telefone_alternativo' => null, 'situacao' => $p->status, 'regra' => $p->status,
                'regra_label' => ['aprovada' => 'Proposta aprovada', 'rejeitada' => 'Proposta recusada', 'nao_levantada' => 'Não levantada'][$p->status], 'mensagem' => $n['mensagem']];
        }
        return $out;
    }

    /** Marca o aviso como enviado (registo do Centro de Mensagens ou botão na proposta). */
    public static function markNoticed(string $numero): void
    {
        if (!self::ready() || !Schema::hasColumn('cis_credit_proposals', 'avisado_estado')) return;
        DB::table('cis_credit_proposals')->where('numero', $numero)->whereIn('status', array_keys(self::NOTICES))
            ->update(['avisado_estado' => DB::raw('status'), 'avisado_em' => now()]);
    }

    /** POST propostas/{id}/avisado : o operador enviou o aviso fora da fila (WhatsApp directo). */
    public function noticed(Request $r, int $id)
    {
        Permissions::require($r->user(), ['propostas.criar', 'propostas.aprovar', 'contratos.abrir']);
        $this->needReady();
        $p = $this->find($r, $id);
        $n = self::notice($p);
        abort_unless($n, 409, 'Não há aviso para este estado.');
        try {
            DB::table('cis_message_log')->insert(['contract_number' => $p->numero, 'client_id' => $p->client_id, 'phone' => $n['telefone'], 'channel' => 'whatsapp',
                'group' => 'propostas', 'body' => $n['mensagem'], 'sent_by' => $r->user()->id, 'created_at' => now()]);
        } catch (\Throwable) {}
        self::markNoticed($p->numero);
        return $this->show($r, $id);
    }

    /** Propostas aprovadas e válidas para abrir contrato (formulário do contrato). */
    public function approved(Request $r)
    {
        Permissions::require($r->user(), 'contratos.abrir');
        if (!self::ready()) return response()->json(['instalado' => false, 'data' => []]);
        self::expire();
        $q = $this->scoped($r)->where('status', 'aprovada');
        if (self::reinforcementReady()) $q->where(fn ($w) => $w->whereNull('tipo')->orWhere('tipo', 'novo'));
        $rows = $q->orderBy('valida_ate')->get();
        $names = self::names($rows->pluck('created_by')->merge($rows->pluck('decided_by'))->all());
        return response()->json(['instalado' => true, 'data' => $rows->map(fn ($p) => self::out($p, $names))->values()->all()])
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * Regras de abertura a partir de uma proposta (usadas na validação e no desembolso).
     * Devolve a proposta ou um erro: aprovada, válida, mesmo mutuário, montante ≤ aprovado e mesmas condições.
     */
    public static function checkForOpening(?int $id, array $d, ?object $user): object
    {
        abort_unless(self::ready(), 503, 'Propostas de crédito não instaladas.');
        abort_unless($id, 422, 'Seleccione a proposta de crédito aprovada: só se abrem contratos a partir de propostas aprovadas.');
        $p = DB::table('cis_credit_proposals')->where('id', $id)->first();
        abort_unless($p, 422, 'Proposta inexistente.');
        $branch = Branches::userBranch($user);
        abort_if($branch !== null && $p->branch_id !== null && (int) $p->branch_id !== $branch, 403, 'A proposta pertence a outra agência.');
        abort_if(($p->tipo ?? 'novo') === 'reforco', 422, 'A proposta '.$p->numero.' é de reforço: use-a em Alterações de crédito › Reforço, no contrato '.($p->contrato_ref ?? '').'.');
        abort_if(($p->tipo ?? 'novo') === 'termos', 422, 'A proposta '.$p->numero.' é de alteração de termos: aplique-a no contrato '.($p->contrato_ref ?? '').' › Alterações de crédito.');
        abort_unless($p->status === 'aprovada', 422, 'A proposta '.$p->numero.' não está aprovada (estado: '.$p->status.').');
        abort_if($p->valida_ate && $p->valida_ate < now('Africa/Maputo')->toDateString(), 422, 'A aprovação da proposta '.$p->numero.' expirou.');
        abort_unless((int) $p->client_id === (int) $d['cliente_id'], 422, 'O mutuário não corresponde ao da proposta '.$p->numero.'.');
        abort_if((int) $d['montante'] > (int) $p->montante_aprovado, 422, 'O capital não pode exceder o aprovado na proposta ('.number_format((int) $p->montante_aprovado, 0, ',', ' ').' MT).');
        foreach (['tipo_juro' => 'tipo_juro', 'estrategia_calculo' => 'estrategia', 'periodo_dias' => 'periodo_dias', 'prazo' => 'prazo', 'modalidade' => 'modalidade'] as $k => $col) {
            if (!array_key_exists($k, $d)) continue;
            abort_unless((string) $d[$k] === (string) $p->{$col}, 422, 'As condições do contrato têm de ser as aprovadas na proposta '.$p->numero.' ('.$k.').');
        }
        if ($p->taxa_aprovada !== null && isset($d['taxa_informada'])) {
            abort_unless(abs((float) $d['taxa_informada'] - (float) $p->taxa_aprovada) < 0.00001, 422, 'A taxa tem de ser a aprovada na proposta ('.(float) $p->taxa_aprovada.'%).');
        }
        return $p;
    }

    /**
     * Regras do reforço a partir de uma proposta: de reforço, aprovada, válida, do mesmo contrato e prestação,
     * e montante ≤ aprovado. Num pedido repetido (mesma chave) a proposta já foi consumida: só confirma o contrato.
     */
    public static function checkForReinforcement(int $id, string $numero, int $ordem, int $cents, ?object $user, bool $repeat = false): object
    {
        $p = DB::table('cis_credit_proposals')->where('id', $id)->first();
        abort_unless($p && ($p->tipo ?? 'novo') === 'reforco', 422, 'Seleccione uma proposta de reforço aprovada.');
        $branch = Branches::userBranch($user);
        abort_if($branch !== null && $p->branch_id !== null && (int) $p->branch_id !== $branch, 403, 'A proposta pertence a outra agência.');
        abort_unless(in_array((string) $p->contrato_ref, \App\Services\ContractNumbering::aliases($numero), true), 422,
            'A proposta '.$p->numero.' é para o contrato '.($p->contrato_ref ?? '').'.');
        if ($repeat) return $p;
        abort_unless($p->status === 'aprovada', 422, 'A proposta '.$p->numero.' não está aprovada (estado: '.$p->status.').');
        abort_if($p->valida_ate && $p->valida_ate < now('Africa/Maputo')->toDateString(), 422, 'A aprovação da proposta '.$p->numero.' expirou.');
        abort_unless((int) $p->prestacao_ref === $ordem, 422, 'A proposta '.$p->numero.' é para outra prestação deste contrato.');
        abort_if($cents > (int) $p->montante_aprovado * 100, 422, 'O reforço não pode exceder o aprovado na proposta ('.number_format((int) $p->montante_aprovado, 0, ',', ' ').' MT).');
        return $p;
    }

    /** Regras para aplicar uma alteração de termos: proposta de termos, aprovada, válida e do mesmo contrato. */
    public static function checkForTerms(int $id, string $numero, ?object $user, bool $repeat = false): object
    {
        $p = DB::table('cis_credit_proposals')->where('id', $id)->first();
        abort_unless($p && ($p->tipo ?? 'novo') === 'termos', 422, 'Seleccione uma proposta de alteração de termos aprovada.');
        $branch = Branches::userBranch($user);
        abort_if($branch !== null && $p->branch_id !== null && (int) $p->branch_id !== $branch, 403, 'A proposta pertence a outra agência.');
        abort_unless(in_array((string) $p->contrato_ref, \App\Services\ContractNumbering::aliases($numero), true), 422,
            'A proposta '.$p->numero.' é para o contrato '.($p->contrato_ref ?? '').'.');
        if ($repeat) return $p;
        abort_unless($p->status === 'aprovada', 422, 'A proposta '.$p->numero.' não está aprovada (estado: '.$p->status.').');
        abort_if($p->valida_ate && $p->valida_ate < now('Africa/Maputo')->toDateString(), 422, 'A aprovação da proposta '.$p->numero.' expirou.');
        return $p;
    }

    public static function linkTerms(int $id, string $contract, int $user): void
    {
        DB::table('cis_credit_proposals')->where('id', $id)->update(['status' => 'desembolsada', 'contract_number' => $contract, 'updated_at' => now()]);
        self::event($id, 'desembolsada', 'aprovada', 'desembolsada', 'Novos termos aplicados ao contrato '.$contract.'.', $user);
    }

    /** Propostas de alteração de termos de um contrato (para as aplicar no contrato): aprovadas e em curso. */
    public function termsProposals(Request $r)
    {
        Permissions::require($r->user(), 'contratos.alterar');
        $numero = (string) $r->validate(['contrato' => ['required', 'string', 'max:50']])['contrato'];
        if (!self::termsReady()) return response()->json(['instalado' => false, 'aprovadas' => [], 'em_curso' => []]);
        self::expire();
        $rows = DB::table('cis_credit_proposals')->where('tipo', 'termos')->whereIn('contrato_ref', \App\Services\ContractNumbering::aliases($numero))
            ->whereIn('status', ['rascunho', 'submetida', 'devolvida', 'aprovada'])->orderByDesc('id')->get();
        $names = self::names($rows->pluck('created_by')->merge($rows->pluck('decided_by'))->all());
        return response()->json([
            'instalado' => true,
            'aprovadas' => $rows->where('status', 'aprovada')->map(fn ($p) => self::out($p, $names))->values()->all(),
            'em_curso' => $rows->where('status', '<>', 'aprovada')->map(fn ($p) => ['id' => (int) $p->id, 'numero' => $p->numero, 'estado' => $p->status])->values()->all(),
        ])->header('Cache-Control', 'no-store, private');
    }

    public static function linkReinforcement(int $id, string $contract, string $amount, int $user): void
    {
        DB::table('cis_credit_proposals')->where('id', $id)->update(['status' => 'desembolsada', 'contract_number' => $contract, 'updated_at' => now()]);
        self::event($id, 'desembolsada', 'aprovada', 'desembolsada', 'Reforço de '.$amount.' MT registado no contrato '.$contract.'.', $user);
    }

    /** Propostas de reforço de um contrato (formulário do reforço): aprovadas e em curso. */
    public function reinforcements(Request $r)
    {
        Permissions::require($r->user(), 'contratos.alterar');
        $numero = (string) $r->validate(['contrato' => ['required', 'string', 'max:50']])['contrato'];
        if (!self::reinforcementReady()) return response()->json(['exige' => false, 'aprovadas' => [], 'em_curso' => []]);
        self::expire();
        $rows = DB::table('cis_credit_proposals')->where('tipo', 'reforco')->whereIn('contrato_ref', \App\Services\ContractNumbering::aliases($numero))
            ->whereIn('status', ['rascunho', 'submetida', 'devolvida', 'aprovada'])->orderByDesc('id')->get();
        $names = self::names($rows->pluck('created_by')->merge($rows->pluck('decided_by'))->all());
        return response()->json([
            'exige' => true,
            'aprovadas' => $rows->where('status', 'aprovada')->map(fn ($p) => self::out($p, $names))->values()->all(),
            'em_curso' => $rows->where('status', '<>', 'aprovada')->map(fn ($p) => ['id' => (int) $p->id, 'numero' => $p->numero, 'estado' => $p->status,
                'montante' => (int) $p->montante, 'prestacao_ref' => (int) $p->prestacao_ref])->values()->all(),
        ])->header('Cache-Control', 'no-store, private');
    }

    /** Contratos do mutuário com prestações que podem ser reforçadas (formulário da proposta de reforço). */
    public function reinforcementContracts(Request $r)
    {
        Permissions::require($r->user(), ['propostas.criar', 'propostas.aprovar']);
        $q = $r->validate(['client_id' => ['nullable', 'integer', 'min:1', 'required_without:contrato'], 'contrato' => ['nullable', 'string', 'max:50']]);
        $client = (int) ($q['client_id'] ?? 0);
        $name = null;
        if (!$client) {
            $c = DB::connection('mysql_legacy')->table('Contractos')->whereIn('Nr do Contracto', \App\Services\ContractNumbering::aliases((string) $q['contrato']))->first(['Nº de Cliente', 'Nome do Cliente']);
            abort_unless($c, 404, 'Contrato não encontrado.');
            [$client, $name] = [(int) $c->{'Nº de Cliente'}, (string) $c->{'Nome do Cliente'}];
        }
        Portfolio::requireClient($r->user(), $client);
        $rows = DB::connection('mysql_legacy')->table('Contractos')->where('Nº de Cliente', $client)
            ->whereIn('Estado', ['Pendente', 'Pagamento Atrasado'])->orderBy('Nr do Contracto')->orderBy('Ordem')
            ->get(['Nr do Contracto', 'Ordem', 'Nº da Parcela', 'Tipo de Juro', 'Capital', 'Valor a Pagar', 'Data de Cobrança', 'Estado']);
        $out = [];
        foreach ($rows as $row) {
            if (!$r->boolean('todos') && str_starts_with(mb_strtolower(trim((string) $row->{'Tipo de Juro'})), 'vari')) continue;
            $out[(string) $row->{'Nr do Contracto'}][] = ['ordem' => (int) $row->Ordem, 'parcela' => (string) $row->{'Nº da Parcela'}, 'capital' => (string) $row->Capital,
                'valor_a_pagar' => (string) $row->{'Valor a Pagar'}, 'vencimento' => substr((string) $row->{'Data de Cobrança'}, 0, 10), 'estado' => $row->Estado];
        }
        return response()->json(['instalado' => self::reinforcementReady(), 'cliente' => ['id' => $client, 'nome' => $name],
            'data' => collect($out)->map(fn ($p, $n) => ['contrato' => $n, 'prestacoes' => $p])->values()->all()])->header('Cache-Control', 'no-store, private');
    }

    /** Reserva a proposta para o desembolso (evita dois contratos com a mesma proposta). */
    public static function reserve(int $id): void
    {
        $n = DB::table('cis_credit_proposals')->where('id', $id)->where('status', 'aprovada')->update(['status' => 'desembolsada', 'updated_at' => now()]);
        abort_unless($n === 1, 409, 'A proposta já foi usada ou mudou de estado.');
    }

    public static function release(int $id): void
    {
        DB::table('cis_credit_proposals')->where('id', $id)->where('status', 'desembolsada')->whereNull('contract_number')->update(['status' => 'aprovada', 'updated_at' => now()]);
    }

    public static function link(int $id, string $contract, int $user): void
    {
        DB::table('cis_credit_proposals')->where('id', $id)->update(['status' => 'desembolsada', 'contract_number' => $contract, 'updated_at' => now()]);
        self::event($id, 'desembolsada', 'aprovada', 'desembolsada', 'Contrato '.$contract.' aberto e desembolsado.', $user);
    }
}
