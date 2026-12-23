<?php

use Illuminate\Support\Facades\Schedule;

// Webhook events whose job was lost are queued again.
Schedule::command('webhooks:retry')->everyTenMinutes()->withoutOverlapping();

// Settled webhook payloads hold customer details and are deleted after payments.webhooks.keep_days.
Schedule::command('model:prune')->daily();
