<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Reporting Display Timezone & Historical Reset State
    |--------------------------------------------------------------------------
    |
    | Establishes the reporting boundary timestamp (captured in Asia/Kolkata
    | and stored alongside its exact UTC equivalent) when historical email
    | transactional data was cleanly reset.
    |
    */
    'display_timezone' => env('REPORTING_DISPLAY_TIMEZONE', 'Asia/Kolkata'),
    'reset_at_ist' => env('REPORTING_RESET_AT_IST'),
    'reset_at_utc' => env('REPORTING_RESET_AT_UTC'),
    'state_file' => storage_path('app/reporting_reset.json'),
];
