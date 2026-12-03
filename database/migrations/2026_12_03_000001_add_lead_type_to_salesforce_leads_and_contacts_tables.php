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
        if (Schema::hasTable('salesforce_leads')) {
            Schema::table('salesforce_leads', function (Blueprint $table) {
                if (!Schema::hasColumn('salesforce_leads', 'lead_type')) {
                    $table->string('lead_type', 100)->nullable()->after('Deal_Category__c')->index();
                }
            });
        }

        if (Schema::hasTable('salesforce_contacts')) {
            Schema::table('salesforce_contacts', function (Blueprint $table) {
                if (!Schema::hasColumn('salesforce_contacts', 'lead_type')) {
                    $table->string('lead_type', 100)->nullable()->after('Deal_Category__c')->index();
                }
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('salesforce_leads')) {
            Schema::table('salesforce_leads', function (Blueprint $table) {
                if (Schema::hasColumn('salesforce_leads', 'lead_type')) {
                    $table->dropIndex(['lead_type']);
                    $table->dropColumn('lead_type');
                }
            });
        }

        if (Schema::hasTable('salesforce_contacts')) {
            Schema::table('salesforce_contacts', function (Blueprint $table) {
                if (Schema::hasColumn('salesforce_contacts', 'lead_type')) {
                    $table->dropIndex(['lead_type']);
                    $table->dropColumn('lead_type');
                }
            });
        }
    }
};
