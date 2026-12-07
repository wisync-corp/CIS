<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Propostas de REFORÇO de crédito: o reforço de uma prestação só é registado a partir de uma proposta
 * aprovada (tipo «reforco»), ligada ao contrato e à prestação a reforçar.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('cis_credit_proposals')) return;
        Schema::table('cis_credit_proposals', function (Blueprint $t) {
            if (!Schema::hasColumn('cis_credit_proposals', 'tipo')) $t->string('tipo', 12)->default('novo')->index();
            if (!Schema::hasColumn('cis_credit_proposals', 'contrato_ref')) $t->string('contrato_ref', 50)->nullable()->index();
            if (!Schema::hasColumn('cis_credit_proposals', 'prestacao_ref')) $t->unsignedInteger('prestacao_ref')->nullable();
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('cis_credit_proposals')) return;
        Schema::table('cis_credit_proposals', function (Blueprint $t) {
            foreach (['tipo', 'contrato_ref', 'prestacao_ref'] as $c) if (Schema::hasColumn('cis_credit_proposals', $c)) $t->dropColumn($c);
        });
    }
};
