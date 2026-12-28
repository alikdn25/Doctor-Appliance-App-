<?php

use App\Support\Backups\BackupManager;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// The App review action log is kept 90 days (deleting old rows only; no analysis runs on a schedule).
Schedule::command('usage:prune')->dailyAt('04:41')->withoutOverlapping();

// Square access tokens last 30 days; keep every connected company's token fresh.
Schedule::command('payments:refresh-square-tokens')->dailyAt('03:17')->withoutOverlapping();

// Customer messages (SPEC §7.7, §8).
Schedule::command('messages:deliver-due')->everyMinute()->withoutOverlapping();
Schedule::command('messages:send-visit-reminders')->hourlyAt(2)->withoutOverlapping();
Schedule::command('estimates:send-followups')->hourlyAt(7)->withoutOverlapping();
Schedule::command('sms:sync-registrations')->dailyAt('06:23');
// Auto replies after their delay and reminders about unanswered texts (owner's task of November 18).
Schedule::command('sms:sweep')->everyMinute()->withoutOverlapping();
// "Send a review request?" 2 hours after an invoice is paid (never sent by itself).
Schedule::command('jobs:correction-alerts')->everyMinute()->withoutOverlapping();
Schedule::command('invoices:paid-followup')->everyFiveMinutes()->withoutOverlapping();
// The one Google review reminder a day after a job was paid, when no review link was clicked (owner's task of November 25).
Schedule::command('reviews:send-reminders')->everyFiveMinutes()->withoutOverlapping();

// Technicians are reminded before visits with a strict arrival time.
Schedule::command('visits:strict-arrival-reminders')->everyFiveMinutes()->withoutOverlapping();

// Task reminders ("+ → Task"): push and email to the one the task is for.
Schedule::command('tasks:send-reminders')->everyMinute()->withoutOverlapping();
// To Do: undone tasks move to today, repeating tasks make the next one, "Buy at" tasks follow the parts to order.
Schedule::command('tasks:roll')->everyFifteenMinutes()->withoutOverlapping();

// Data protection (docs/RESTORE.md): the database every hour, uploaded files every day, both encrypted in external
// storage; a check after each run alerts the platform owner when the newest backup is missing or too old.
// Nothing runs until the storage keys and the encryption key are in .env.
Schedule::command('backup:run')->hourlyAt(5)->withoutOverlapping(55)->when(fn () => BackupManager::configured());
Schedule::command('backup:run --files --reason=daily')->dailyAt('03:35')->withoutOverlapping(180)->when(fn () => BackupManager::configured());
Schedule::command('backup:check --quiet-ok')->hourlyAt(50)->when(fn () => BackupManager::configured());

// Watchdog: at 7:00 company time, alert the Owner when customers, jobs or invoices suddenly drop.
Schedule::command('ops:watchdog')->hourlyAt(0)->withoutOverlapping();
Schedule::command('tax-reserve:remind')->hourlyAt(12)->withoutOverlapping();

// Owner's task of November 18: the morning summary (each person's time) and the day's route as a mileage draft (20:00).
// Every minute, so each arrives at its exact time (owner's task of November 19).
Schedule::command('summary:morning')->everyMinute()->withoutOverlapping();
Schedule::command('summary:morning-sms')->everyMinute()->withoutOverlapping();
// Buttons on push notifications: "Later" brings the notification back an hour later.
Schedule::command('push:resend')->everyMinute()->withoutOverlapping();
// The nightly copy of customers and next week's jobs to the company's Google Drive (03:00 company time).
Schedule::command('backup:drive')->everyFiveMinutes()->withoutOverlapping(30);
Schedule::command('mileage:day-routes')->hourlyAt(20)->withoutOverlapping();
