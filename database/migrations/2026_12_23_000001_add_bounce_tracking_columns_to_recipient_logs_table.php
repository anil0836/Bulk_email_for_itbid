<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('recipient_logs', function (Blueprint $table) {
            if (!Schema::hasColumn('recipient_logs', 'bounce_type')) {
                $table->string('bounce_type', 20)->nullable()->after('delivery_status')->index();
            }
            if (!Schema::hasColumn('recipient_logs', 'bounced_at')) {
                $table->timestamp('bounced_at')->nullable()->after('bounce_type');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('recipient_logs', function (Blueprint $table) {
            if (Schema::hasColumn('recipient_logs', 'bounced_at')) {
                $table->dropColumn('bounced_at');
            }
            if (Schema::hasColumn('recipient_logs', 'bounce_type')) {
                $table->dropIndex(['bounce_type']);
                $table->dropColumn('bounce_type');
            }
        });
    }
};
