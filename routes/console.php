<?php

use Illuminate\Support\Facades\Schedule;

// Amazon searchOrders allows about one call every 3 minutes (0.0056 requests/s, burst 20).
Schedule::command('channels:poll-amazon')->everyThreeMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('channels:reconcile')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('horizon:snapshot')->everyFiveMinutes();
