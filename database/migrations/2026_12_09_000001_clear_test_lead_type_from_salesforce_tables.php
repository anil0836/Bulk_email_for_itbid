<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        foreach (['salesforce_leads', 'salesforce_contacts'] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'lead_type')) {
                DB::table($table)
                    ->whereNotNull('lead_type')
                    ->whereRaw("LOWER(TRIM(lead_type)) = 'test'")
                    ->update(['lead_type' => null]);
            }
        }

        try {
            foreach ([
                'local_crm_lead_picklists_metadata_v4',
                'local_crm_contact_picklists_metadata_v4',
                'local_crm_lead_picklists_metadata_v5',
                'local_crm_contact_picklists_metadata_v5',
            ] as $key) {
                Cache::forget($key);
            }
        } catch (\Throwable) {
            // Ignore cache cleanup failures if cache table/store is unavailable during migration.
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // One-way data cleanup: original per-row 'Test'/'test' casing is not restored.
    }
};
