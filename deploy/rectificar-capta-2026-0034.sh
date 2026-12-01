#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
mode="preview"
actor=""
if [[ $# -eq 2 && "$1" == "--aplicar" && "$2" =~ ^[1-9][0-9]*$ ]]; then
  mode="apply"
  actor="$2"
elif [[ $# -ne 0 ]]; then
  echo 'Utilização: bash deploy/rectificar-capta-2026-0034.sh [--aplicar ID_ADMINISTRADOR]' >&2
  exit 2
fi
sudo docker compose --env-file deploy/.env -f deploy/mysql-only.yaml -f deploy/compose.preview.yaml \
  exec -T -e CIS_RECTIFICACAO_MODE="$mode" -e CIS_RECTIFICACAO_ACTOR="$actor" api-preview php <<'PHP'
<?php

use App\Models\User;
use App\Services\ContractHistory;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$number = 'CAPTA-2026-0034';
$apply = getenv('CIS_RECTIFICACAO_MODE') === 'apply';
$cents = static fn ($amount): int => (int) round((float) $amount * 100);
$require = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

try {
    $actor = $apply ? User::find((int) getenv('CIS_RECTIFICACAO_ACTOR')) : null;
    $require(!$apply || ($actor && $actor->active && $actor->role === 'administrador'),
        'Indique o ID de um administrador activo.');
    $db = DB::connection('mysql_contract_writer');
    $db->transaction(function () use ($db, $number, $apply, $actor, $require, $cents): void {
        $rows = $db->table('Contractos')->where('Nr do Contracto', $number)->orderBy('Ordem')->lockForUpdate()->get();
        $require($rows->count() === 3, 'O contrato deve ter exactamente três prestações.');
        $rows = $rows->keyBy('Ordem');
        foreach ([836 => 1, 843 => 2, 862 => 3] as $order => $installment) {
            $require(isset($rows[$order]) && (int) $rows[$order]->{'Nº da Parcela'} === $installment,
                'As referências das prestações não correspondem ao extracto conferido.');
        }

        $movements = $db->table('Extracto')->where('Contracto', $number)->orderBy('Nr')->get();
        $expected = [
            1397 => ['2026-09-17', 300000],
            1410 => ['2026-10-02', 160000],
            1436 => ['2026-10-19', 300000],
            1452 => ['2026-11-09', 250000],
        ];
        $require($movements->count() === count($expected), 'Há movimentos diferentes dos quatro esperados.');
        foreach ($movements as $movement) {
            $require(($expected[$movement->Nr] ?? null) === [
                substr((string) $movement->{'Data da Operação'}, 0, 10), $cents($movement->Valor),
            ], 'Os movimentos actuais não correspondem ao extracto conferido.');
        }

        $changes = [
            843 => ['Capital' => 5000, 'Amortização' => 5000, '% de Juro' => 25,
                'Valor de Juros' => '1250.00', 'Valor a Pagar' => '6250.00'],
            862 => ['Capital' => 3750, 'Amortização' => 3750, '% de Juro' => 5,
                'Valor de Juros' => '187.50', 'Valor a Pagar' => '3937.50', 'Valor Pago' => '0.00'],
        ];
        $matches = static function (object $row, array $values) use ($cents): bool {
            foreach ($values as $column => $value) {
                if (!isset($row->{$column}) || $cents($row->{$column}) !== $cents($value)) {
                    return false;
                }
            }
            return true;
        };
        $operationKeys = [
            843 => '62f523fc-83a0-462e-9dc8-89318a2a0843',
            862 => '62f523fc-83a0-462e-9dc8-89318a2a0862',
        ];
        $history = $db->table('cis_contractos_historico')->where('contract_number', $number)
            ->whereIn('operation_key', array_values($operationKeys))->count();
        if ($history > 0) {
            $require($history === 2 && $matches($rows[843], $changes[843]) && $matches($rows[862], $changes[862]),
                'A rectificação consta do histórico, mas os saldos actuais são diferentes. Confira o contrato.');
            echo "Rectificação já aplicada. Saldo final: 3.937,50 MT.\n";
            return;
        }
        $checks = [
            836 => ['Valor Pago' => [1600], 'Valor de Juros' => [600]],
            843 => ['Capital' => [3500], 'Valor Pago' => [2500], 'Valor de Juros' => [875],
                'Valor a Pagar' => [4375, 2500], 'Valor de Multa' => [0]],
            862 => ['Valor de Juros' => [468.75], 'Valor a Pagar' => [2343.75],
                'Valor Pago' => [0, 2343.75], 'Valor de Multa' => [0]],
        ];
        $differences = [];
        foreach ($checks as $order => $fields) {
            foreach ($fields as $field => $allowed) {
                $actual = $rows[$order]->{$field};
                if (!in_array($cents($actual), array_map($cents, $allowed), true)) {
                    $differences[] = "OP-$order | $field | actual: ".($actual ?? 'NULL')
                        .' | esperado: '.implode(' ou ', $allowed);
                }
            }
        }
        $last = $rows[862];
        if (trim((string) ($last->{'Estratégia de Cálculo'} ?? '')) !== '') {
            $differences[] = 'OP-862 | Estratégia de Cálculo | actual: '.$last->{'Estratégia de Cálculo'}
                .' | a cobrança exige conferência da precisão dos cêntimos para esta estratégia';
        }
        if (str_starts_with(mb_strtolower(trim((string) $last->{'Tipo de Juro'})), 'vari')) {
            $differences[] = 'OP-862 | Tipo de Juro | actual: '.$last->{'Tipo de Juro'}
                .' | a cobrança recalcula os juros pela data neste regime';
        }
        if (!empty($last->{'Data de Pagamento'})) {
            $differences[] = 'OP-862 | Data de Pagamento | actual: '.$last->{'Data de Pagamento'}.' | esperado: vazio';
        }
        if (substr((string) $last->{'Data de Cobrança'}, 0, 10) !== '2026-12-09') {
            $differences[] = 'OP-862 | Data de Cobrança | actual: '.$last->{'Data de Cobrança'}.' | esperado: 2026-12-09';
        }
        $require(!$differences, "Alteração cancelada. Diferenças encontradas:\n".implode("\n", $differences));

        echo "P2: 5.000,00 MT de capital + 25% de juros = 6.250,00 MT; pagamento registado de 2.500,00 MT.\n";
        echo "P3: 3.750,00 MT + 5% de juros (187,50 MT) = 3.937,50 MT.\n";
        if (!$apply) {
            echo "Prévia concluída. Para aplicar, repita com --aplicar ID_ADMINISTRADOR.\n";
            return;
        }
        foreach ($changes as $order => $values) {
            $query = $db->table('Contractos')->where('Nr do Contracto', $number)->where('Ordem', $order);
            $require($query->update($values) === 1, 'A actualização não afectou exactamente uma prestação.');
            $after = $query->first();
            $require($after && $matches($after, $values), 'Os valores gravados diferem dos valores calculados.');
            ContractHistory::record($db, [
                'contract_number' => $number, 'installment_ordem' => $order,
                'installment_number' => (int) $after->{'Nº da Parcela'},
                'operation' => 'rectificacao_saldo', 'operation_key' => $operationKeys[$order],
                'before' => $rows[$order], 'after' => $after, 'performed_by' => $actor->id,
                'evidence_reference' => 'OP-1436 / OP-1452',
                'reason' => 'Rectificação do reforço e do saldo após o pagamento de 2.500,00 MT. Juros de 25% na P2 e 5% na P3.',
            ]);
        }
    }, 3);
    if ($apply) {
        echo "Conferência concluída. As prestações foram gravadas com histórico de rectificação.\n";
    }
} catch (Throwable $error) {
    file_put_contents('php://stderr', $error->getMessage().PHP_EOL);
    exit(1);
}
PHP
