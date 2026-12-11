<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('service_jobs')) {
            Schema::table('service_jobs', function (Blueprint $table) {
                if (!Schema::hasColumn('service_jobs', 'is_deleted')) {
                    $table->boolean('is_deleted')->default(false)->after('billing_invoice_id')->index();
                }
                if (!Schema::hasColumn('service_jobs', 'deleted_at')) {
                    $table->timestamp('deleted_at')->nullable()->after('is_deleted');
                }
                if (!Schema::hasColumn('service_jobs', 'deleted_by')) {
                    $table->unsignedBigInteger('deleted_by')->nullable()->after('deleted_at');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('service_jobs')) {
            Schema::table('service_jobs', function (Blueprint $table) {
                $cols = array_filter(['is_deleted', 'deleted_at', 'deleted_by'], fn($c) => Schema::hasColumn('service_jobs', $c));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
