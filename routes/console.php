<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('profiles:schedule')->everyMinute()->withoutOverlapping(10)->onOneServer();
Schedule::command('horizon:snapshot')->everyFiveMinutes();
