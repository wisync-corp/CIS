<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Propostas de ALTERAÇÃO DE TERMOS (reestruturação): guarda os termos pedidos que não cabem nas colunas
 * da proposta (primeiro vencimento, valor de juros fixado, perdão de juros e de multa, saldo na data).
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('cis_credit_proposals')) return;
        if (!Schema::hasColumn('cis_credit_proposals', 'termos')) {
            Schema::table('cis_credit_proposals', fn (Blueprint $t) => $t->text('termos')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('cis_credit_proposals') && Schema::hasColumn('cis_credit_proposals', 'termos')) {
            Schema::table('cis_credit_proposals', fn (Blueprint $t) => $t->dropColumn('termos'));
        }
    }
};
