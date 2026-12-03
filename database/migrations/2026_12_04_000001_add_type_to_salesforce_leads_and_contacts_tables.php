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
        if (Schema::hasTable('salesforce_leads') && !Schema::hasColumn('salesforce_leads', 'type')) {
            Schema::table('salesforce_leads', function (Blueprint $table) {
                $table->string('type')->nullable()->default(null);
            });
        }

        if (Schema::hasTable('salesforce_contacts') && !Schema::hasColumn('salesforce_contacts', 'type')) {
            Schema::table('salesforce_contacts', function (Blueprint $table) {
                $table->string('type')->nullable()->default(null);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('salesforce_leads') && Schema::hasColumn('salesforce_leads', 'type')) {
            Schema::table('salesforce_leads', function (Blueprint $table) {
                $table->dropColumn('type');
            });
        }

        if (Schema::hasTable('salesforce_contacts') && Schema::hasColumn('salesforce_contacts', 'type')) {
            Schema::table('salesforce_contacts', function (Blueprint $table) {
                $table->dropColumn('type');
            });
        }
    }
};
