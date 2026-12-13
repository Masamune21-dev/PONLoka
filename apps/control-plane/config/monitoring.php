<?php

return ['ws_port' => env('OLT_WS_PORT', 8182), 'olt_key' => storage_path('app/private/olt.key'), 'los_confirmations' => (int) env('LOS_CONFIRMATIONS', 2)];
