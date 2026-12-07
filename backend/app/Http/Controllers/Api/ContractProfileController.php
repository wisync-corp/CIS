<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ContractProfileController extends Controller
{
    // Os nomes seguintes vêm do Contractos.frm e da tabela original.
    // Algumas versões não contêm Tipo de Juro; a API não deve inventar o campo.
    // Campos confirmados pela instrução INSERT do Contractos.frm (33 campos).
    // O campo Ordem é um identificador adicional utilizado pela listagem legada.
    private const CONTRACT_FIELDS = [
        'Nr do Contracto', 'Nº', 'Nome do Cliente', 'Nº de Cliente',
        'Quantia Creditada', 'M. Pagamento', 'Prazo/Duração',
        '% de Juro', 'Tipo de Juro', 'Estratégia de Cálculo', '% de Multa',
        'Forma de Pagamento', 'Disponibilidade', 'Data de Inicio',
        'Cidade', 'Data Final', 'Codigo Cliente',
        'Estado do Contrato', 'Nº de Prestações', 'Column1', 'usuario'
    ];
    private const PAYMENT_FIELDS = [
        'Ordem', 'Nº', 'Nº da Parcela', 'Data de Cobrança',
        'Data de Pagamento', 'Capital', 'Amortização', 'Valor a Pagar',
        'Valor de Juros', 'Valor de Multa', 'Valor Pago', 'Estado',
        'Dias', 'Intervalo', 'Situação de Pagamento', 'Column1', 'Tipo de Juro', '% de Juro', '% de Multa', 'Data de Inicio'
    ];

    public function show(Request $request, string $numero)
    {
        abort_if(trim($numero) === '' || mb_strlen($numero) > 155, 422, 'Número de contrato inválido.');
        $conn = DB::connection('mysql_legacy');
        $schema = Schema::connection('mysql_legacy')->getColumnListing('Contractos');
        $available = array_fill_keys($schema, true);
        foreach (['Nr do Contracto', 'Nº da Parcela', 'Ordem'] as $required) {
            abort_unless(isset($available[$required]), 503, 'Os dados dos contratos estão incompletos. Contacte o suporte técnico.');
        }
        $columns = array_values(array_filter(array_unique(array_merge(
            self::CONTRACT_FIELDS, self::PAYMENT_FIELDS
        )), fn ($name) => isset($available[$name])));
        // Cada linha legada representa uma prestação; não somar quantias de contrato
        // repetidas nem recalcular saldo a partir de campos não reconciliados.
        $query = $conn->table('Contractos')->where('Nr do Contracto', $numero);
        $total = (clone $query)->count();
        if ($total === 0 && ($resolved = \App\Services\ContractNumbering::resolve($numero)) !== $numero) {
            // Número antigo (antes da numeração anual): abrir o contrato pelo número actual.
            $numero = $resolved;
            $query = $conn->table('Contractos')->where('Nr do Contracto', $numero);
            $total = (clone $query)->count();
        }
        abort_if($total === 0, 404, 'Contrato não encontrado.');
        abort_if($total > 500, 409, 'Contrato excede o limite de consulta segura.');
        // O Query Builder interpreta pontos dentro dos nomes das colunas como
        // separadores tabela.coluna. O legado contém literalmente "M. Pagamento".
        // As colunas vêm exclusivamente das listas constantes acima e do esquema
        // real da BD, nunca de parâmetros introduzidos pelo utilizador.
        $safeColumns = array_map(
            static fn (string $name): string => '`'.str_replace('`', '``', $name).'`',
            $columns
        );
        $rows = $query->orderBy('Nº da Parcela')->orderBy('Ordem')
            ->selectRaw(implode(', ', $safeColumns))->get();
        $first = (array)$rows->first();
        // Um contrato nunca deve juntar mutuários diferentes no mesmo número.
        if (isset($available['Nº de Cliente'])) {
            $ids = $rows->pluck('Nº de Cliente')->filter(fn ($id) => $id !== null)->unique();
            abort_if($ids->count() > 1, 409, 'Contrato com identificadores de mutuário divergentes.');
        }
        // Em contratos antigos alguns campos gerais podem variar entre parcelas.
        // Não escolher silenciosamente um valor como se fosse único.
        $divergent = [];
        foreach (self::CONTRACT_FIELDS as $field) {
            if (!isset($available[$field])) continue;
            $values = $rows->pluck($field)->map(fn ($value) => $value === null ? '__CIS_NULL__' : (string)$value)->unique();
            if ($values->count() > 1) $divergent[] = $field;
        }
        $detail = [];
        foreach (self::CONTRACT_FIELDS as $field) {
            if (array_key_exists($field, $first)) $detail[$field] = $first[$field];
        }
        $today = now('Africa/Maputo')->toDateString();
        $payments = $rows->map(function ($row) use ($today) {
            $line = (array)$row;
            $out = array_intersect_key($line, array_flip(self::PAYMENT_FIELDS));
            // Juro variável em aberto: valor de hoje (taxa × dias desde o início), igual ao Extracto e à cobrança.
            if (\App\Support\VariableInterest::isVariable($row) && in_array((string)($row->Estado ?? ''), ['Pendente', 'Pagamento Atrasado'], true)) {
                $v = \App\Support\VariableInterest::toDate($row, $today);
                $out['juros_hoje'] = number_format($v['juros'], 2, '.', '');
                $out['valor_hoje'] = number_format($v['valor'], 2, '.', '');
                $out['dias_variavel'] = $v['dias'];
            }
            return $out;
        })->values();
        // Conta da Caixa de onde saiu o desembolso (lançamento «Saídas» do contrato).
        $desembolso = null;
        try {
            if (Schema::hasColumn('Extracto', 'account_id')) {
                $out = DB::table('Extracto as e')
                    ->leftJoin('cis_cash_accounts as a', 'a.id', '=', 'e.account_id')
                    ->where('e.Contracto', $numero)->where('e.Tipo de Movimento', 'Saídas')
                    ->orderBy('e.Nr')->first(['e.Nr', 'e.Valor', 'e.Data da Operação as data', 'e.Descrição as descricao',
                        'e.account_id', 'a.code', 'a.name']);
                if ($out) {
                    $desembolso = ['nr' => (int) $out->Nr, 'valor' => $out->Valor, 'data' => $out->data,
                        'conta_id' => $out->account_id === null ? null : (int) $out->account_id,
                        'conta' => $out->code ? trim($out->code.' · '.$out->name) : null,
                        'referencia' => preg_match('/REF:(.+)$/u', (string) $out->descricao, $m) ? trim($m[1]) : null];
                }
            }
        } catch (\Throwable) {
            $desembolso = null;
        }
        // Reforços de crédito (saídas «Aumento de Crédito») e abate (histórico), para o resumo da ficha.
        $reforcos = [];
        try {
            foreach (DB::table('Extracto')->where('Contracto', $numero)->where('Tipo de Movimento', 'Saídas')
                ->where('Descrição', 'like', '%Aumento de Crédito%')->orderBy('Nr')->get(['Nr', 'Valor', 'Data da Operação as d']) as $r) {
                $reforcos[] = ['nr' => (int) $r->Nr, 'valor' => number_format((float) $r->Valor, 2, '.', ''), 'data' => substr((string) $r->d, 0, 10)];
            }
        } catch (\Throwable) {
            $reforcos = [];
        }
        $abate = null;
        try {
            if (Schema::hasTable('cis_contractos_historico')) {
                $h = DB::table('cis_contractos_historico')->where('contract_number', $numero);
                // Só o abate em vigor: o posterior à última anulação.
                $since = (clone $h)->where('operation', 'anulacao_abate')->max('id') ?? 0;
                $ab = (clone $h)->where('operation', 'abate_credito')->where('id', '>', $since)->whereNotNull('amount')->get(['amount', 'performed_at', 'reason']);
                if ($ab->isNotEmpty() && trim((string) ($detail['Estado do Contrato'] ?? '')) === 'Abatido') {
                    $rec = (clone $h)->where('operation', 'recuperacao_credito')->where('id', '>', $since)->sum('amount');
                    $abate = ['valor' => number_format((float) $ab->sum('amount'), 2, '.', ''), 'recuperado' => number_format((float) $rec, 2, '.', ''),
                        'saldo' => number_format(max(0, (float) $ab->sum('amount') - (float) $rec), 2, '.', ''),
                        'data' => substr((string) $ab->max('performed_at'), 0, 10), 'motivo' => (string) $ab->last()->reason];
                }
            }
        } catch (\Throwable) {
            $abate = null;
        }
        return response()->json([
            'contract' => $detail, 'desembolso' => $desembolso, 'reforcos' => $reforcos, 'abate' => $abate, 'installments' => $payments,
            'legacy_rows' => $rows,
            'installment_rows' => $total,
            'contract_fields_divergent' => $divergent,
            'columns_missing_in_database' => array_values(array_diff(array_unique(array_merge(self::CONTRACT_FIELDS,self::PAYMENT_FIELDS)), array_keys($available))),
            'notice' => 'Valores registados no contrato.',
        ])->header('Cache-Control', 'no-store, private');
    }
}
