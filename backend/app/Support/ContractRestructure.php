<?php

namespace App\Support;

use App\Services\ContractCalculationStrategy;
use App\Services\LegacyContractPricing;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Alteração de termos (reestruturação) de um contrato, a partir de uma proposta aprovada.
 *
 * O que falta pagar (capital + juros + multa das prestações em aberto, juro variável à data), menos o
 * perdão de juros e de multa aprovado, passa a ser o capital de um novo plano com os termos da
 * proposta (tipo de juro, sistema, período, prazo, periodicidade e taxa). O primeiro vencimento pode
 * ser escolhido; os seguintes mantêm o intervalo da periodicidade. O valor total de juros pode ser
 * fixado na proposta (substitui o calculado pela taxa).
 */
final class ContractRestructure
{
    public const OPEN = ['Pendente', 'Pagamento Atrasado'];

    /** Saldo em aberto do contrato (MT, 2 casas). */
    public static function balance(Collection $rows, string $today): array
    {
        $cap = $jur = $mul = 0.0;
        $n = 0;
        foreach ($rows as $r) {
            if (!in_array($r->Estado, self::OPEN, true)) continue;
            $n++;
            if (isset($r->{'Tipo de Juro'}) && VariableInterest::isVariable($r)) {
                $t = VariableInterest::toDate($r, $today);
                [$due, $j] = [(float) $t['valor'], (float) $t['juros']];
            } else {
                $due = (float) $r->{'Valor a Pagar'};
                $j = (float) ($r->{'Valor de Juros'} ?? 0);
            }
            $j = max(0.0, min($j, $due));
            $cap += max(0.0, $due - $j);
            $jur += $j;
            $mul += max(0.0, (float) ($r->{'Valor de Multa'} ?? 0));
        }
        return ['prestacoes' => $n, 'capital' => round($cap, 2), 'juros' => round($jur, 2), 'multa' => round($mul, 2), 'total' => round($cap + $jur + $mul, 2)];
    }

    /**
     * Novo plano. $t: tipo_juro, estrategia, periodo_dias, prazo, modalidade, taxa, primeiro_vencimento (opcional),
     * juros_valor (opcional), perdao_juros, perdao_multa. $start: data de início do novo plano (data da alteração).
     */
    public static function plan(array $bal, array $t, string $start): array
    {
        $pj = round((float) ($t['perdao_juros'] ?? 0), 2);
        $pm = round((float) ($t['perdao_multa'] ?? 0), 2);
        if ($pj < 0 || $pj > $bal['juros'] + 0.001) self::fail('perdao_juros', 'O perdão de juros não pode exceder os juros em dívida ('.self::mt($bal['juros']).' MT).');
        if ($pm < 0 || $pm > $bal['multa'] + 0.001) self::fail('perdao_multa', 'O perdão de multa não pode exceder a multa em dívida ('.self::mt($bal['multa']).' MT).');
        $base = round($bal['total'] - $pj - $pm, 2);
        if ($base <= 0) self::fail('perdao_juros', 'Depois dos perdões não fica saldo para reestruturar.');
        $principal = LegacyContractPricing::upwards($base);
        $prazo = (string) $t['prazo'];
        $weekly = preg_match('/^([123]) Semanas?$/u', $prazo) === 1;
        $months = $weekly ? 0 : (int) explode(' ', $prazo)[0];
        $plan = LegacyContractPricing::plan((float) $principal, (float) $t['taxa'], (string) $t['tipo_juro'], (string) $t['modalidade'],
            $months, $start, $t['estrategia'] ?? null, $prazo, (int) ($t['periodo_dias'] ?? 30));
        $rows = $plan['prestacoes'];

        // Valor total de juros fixado na proposta: substitui o calculado, repartido por igual (arredondado para cima; a última fecha).
        $fixed = isset($t['juros_valor']) && $t['juros_valor'] !== null && $t['juros_valor'] !== '';
        if ($fixed) {
            if ((string) $t['tipo_juro'] === 'Variável') self::fail('juros_valor', 'No juro variável os juros contam por dia; não se fixa um valor total.');
            $total = (int) $t['juros_valor'];
            if ($total < 0 || $total > 16777216) self::fail('juros_valor', 'Valor de juros inválido.');
            $k = count($rows);
            $per = LegacyContractPricing::upwards($total / $k);
            $used = 0;
            foreach ($rows as $i => $r) {
                $j = $i === $k - 1 ? $total - $used : min($per, $total - $used);
                $used += $j;
                $rows[$i]['juros'] = $j;
                $rows[$i]['pagar'] = $r['amortizacao'] + $j;
            }
        }

        // Primeiro vencimento escolhido: os seguintes mantêm o intervalo (semanal: 7 dias; mensal: 1 mês).
        if (!empty($t['primeiro_vencimento'])) {
            $first = CarbonImmutable::createFromFormat('!Y-m-d', (string) $t['primeiro_vencimento']);
            if (!$first || $first->format('Y-m-d') !== $t['primeiro_vencimento']) self::fail('primeiro_vencimento', 'Data do primeiro vencimento inválida.');
            if ($first->format('Y-m-d') <= $start) self::fail('primeiro_vencimento', 'O primeiro vencimento tem de ser depois de '.self::dmy($start).'.');
            if ($first->format('Y-m-d') > CarbonImmutable::parse($start)->addYear()->format('Y-m-d')) self::fail('primeiro_vencimento', 'O primeiro vencimento não pode passar de um ano.');
            foreach ($rows as $i => $r) {
                $rows[$i]['vencimento'] = ($t['modalidade'] === 'Semanal' ? $first->addDays(7 * $i) : $first->addMonthsNoOverflow($i))->format('Y-m-d');
            }
        }
        $juros = array_sum(array_column($rows, 'juros'));
        return [
            'saldo' => $bal, 'perdao_juros' => $pj, 'perdao_multa' => $pm, 'novo_capital' => $principal,
            'data_inicio' => $start, 'data_final' => end($rows)['vencimento'], 'prestacoes' => array_values($rows),
            'total_juros' => $juros, 'total_pagar' => $principal + $juros, 'juros_fixados' => $fixed,
            'estrategia_calculo' => $plan['estrategia_calculo'], 'modalidade' => $plan['modalidade'], 'prazo' => $plan['prazo'],
        ];
    }

    /** Termos guardados na proposta (JSON) + colunas da proposta → parâmetros do plano. */
    public static function termsOf(object $p): array
    {
        $x = json_decode((string) ($p->termos ?? ''), true) ?: [];
        return [
            'tipo_juro' => $p->tipo_juro, 'estrategia' => $p->estrategia ?: ContractCalculationStrategy::supportedFor((string) $p->tipo_juro),
            'periodo_dias' => (int) $p->periodo_dias, 'prazo' => $p->prazo, 'modalidade' => $p->modalidade,
            'taxa' => $p->taxa_aprovada !== null ? (float) $p->taxa_aprovada : (float) $p->taxa,
            'primeiro_vencimento' => $x['primeiro_vencimento'] ?? null, 'juros_valor' => $x['juros_valor'] ?? null,
            'perdao_juros' => (float) ($x['perdao_juros'] ?? 0), 'perdao_multa' => (float) ($x['perdao_multa'] ?? 0),
        ];
    }

    private static function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    private static function mt(float $v): string
    {
        return number_format($v, 2, ',', ' ');
    }

    private static function dmy(string $d): string
    {
        return implode('/', array_reverse(explode('-', substr($d, 0, 10))));
    }
}
