<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('loans', function (Blueprint $table) {
            $table->date('loan_date')->nullable()->after('status');
        });

        // Prêts existants : date du prêt = date de décaissement, sinon date de saisie
        DB::table('loans')->whereNull('loan_date')->update([
            'loan_date' => DB::raw('DATE(COALESCE(disbursement_date, created_at))'),
        ]);
    }

    public function down(): void
    {
        Schema::table('loans', function (Blueprint $table) {
            $table->dropColumn('loan_date');
        });
    }
};
