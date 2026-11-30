<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('cis_rh_departments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('cis_branches');
            $table->string('name', 120);
            $table->foreignId('created_by')->constrained('users');
            $table->timestamps();
            $table->unique(['branch_id', 'name']);
        });
        Schema::create('cis_rh_employee_sequence', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedInteger('next_number');
        });
        DB::table('cis_rh_employee_sequence')->insert(['id' => 1, 'next_number' => 1]);
        Schema::table('cis_rh_employees', function (Blueprint $table) {
            $table->foreignId('branch_id')->nullable()->constrained('cis_branches');
            $table->foreignId('department_id')->nullable()->constrained('cis_rh_departments');
        });
    }

    public function down(): void
    {
        Schema::table('cis_rh_employees', function (Blueprint $table) {
            $table->dropConstrainedForeignId('department_id');
            $table->dropConstrainedForeignId('branch_id');
        });
        Schema::dropIfExists('cis_rh_employee_sequence');
        Schema::dropIfExists('cis_rh_departments');
    }
};
