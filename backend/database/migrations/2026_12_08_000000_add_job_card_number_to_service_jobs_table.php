<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('service_jobs') && !Schema::hasColumn('service_jobs', 'job_card_number')) {
            Schema::table('service_jobs', function (Blueprint $table) {
                $table->string('job_card_number', 50)->nullable()->after('id')->index();
            });

            DB::table('service_jobs')->whereNull('job_card_number')->update([
                'job_card_number' => DB::raw('id')
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('service_jobs') && Schema::hasColumn('service_jobs', 'job_card_number')) {
            Schema::table('service_jobs', function (Blueprint $table) {
                $table->dropColumn('job_card_number');
            });
        }
    }
};
