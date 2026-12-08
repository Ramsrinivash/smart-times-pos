<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sales')) {
            Schema::table('sales', function (Blueprint $table) {
                if (!Schema::hasColumn('sales', 'is_cancelled')) {
                    $table->boolean('is_cancelled')->default(false)->after('is_credit_sale')->index();
                }
                if (!Schema::hasColumn('sales', 'cancelled_at')) {
                    $table->timestamp('cancelled_at')->nullable()->after('is_cancelled');
                }
                if (!Schema::hasColumn('sales', 'cancelled_by')) {
                    $table->unsignedBigInteger('cancelled_by')->nullable()->after('cancelled_at');
                }
                if (!Schema::hasColumn('sales', 'cancel_reason')) {
                    $table->string('cancel_reason')->nullable()->after('cancelled_by');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('sales')) {
            Schema::table('sales', function (Blueprint $table) {
                $cols = array_filter(['is_cancelled', 'cancelled_at', 'cancelled_by', 'cancel_reason'], fn($c) => Schema::hasColumn('sales', $c));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
