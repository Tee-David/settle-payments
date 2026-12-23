<?php

use Illuminate\Support\Facades\Schedule;

// Webhook events whose job was lost are queued again.
Schedule::command('webhooks:retry')->everyTenMinutes()->withoutOverlapping();

// Paid checkouts whose webhook never arrived are found by asking the provider directly.
Schedule::command('payments:reconcile')->everyFifteenMinutes()->withoutOverlapping();

// The ledger is added up from the start and checked against invoices and payments.
Schedule::command('ledger:check')->dailyAt('02:00');

// Settled webhook payloads hold customer details and are deleted after payments.webhooks.keep_days.
Schedule::command('model:prune')->daily();
