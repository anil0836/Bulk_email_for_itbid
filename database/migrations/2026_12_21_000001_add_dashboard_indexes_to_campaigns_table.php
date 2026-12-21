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
        if (Schema::hasTable('campaigns')) {
            Schema::table('campaigns', function (Blueprint $table) {
                $table->index('created_at', 'campaigns_created_at_index');
                $table->index(['status', 'scheduled_at'], 'campaigns_status_scheduled_at_index');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('campaigns')) {
            Schema::table('campaigns', function (Blueprint $table) {
                $table->dropIndex('campaigns_created_at_index');
                $table->dropIndex('campaigns_status_scheduled_at_index');
            });
        }
    }
};
