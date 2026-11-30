<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Tipos de contrato de trabalho (Definições de RH › Tipos de contrato).
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('cis_rh_contract_types')) return;
        Schema::create('cis_rh_contract_types', function (Blueprint $table) {
            $table->id();
            $table->string('name',60)->unique();
            $table->string('duration',40);
            $table->string('regime',10);
            $table->unsignedSmallInteger('trial_days')->nullable();
            $table->boolean('active')->default(true);
            $table->string('reason',255);
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('cis_rh_contract_types');
    }
};
