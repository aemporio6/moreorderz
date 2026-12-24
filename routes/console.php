<?php

use Illuminate\Support\Facades\Schedule;

// The server runs `php artisan schedule:run` every minute (one cron line).
// Live 27-11: a job the server stopped kept its overlap lock for 24 hours (Laravel's default) – each lock now ends after about two of its intervals.
Schedule::command('mo:events')->everyMinute()->withoutOverlapping(10);
Schedule::command('mo:nightly')->dailyAt('02:30')->withoutOverlapping(720);
// temporary file retention at 02:30 company time (R-G_CORE-75; COMPANY_TIMEZONE, default Europe/London)
Schedule::command('mo:cleanup-temp')->dailyAt('02:30')->timezone((function () { try { return (string) (\App\Services\Settings::get('COMPANY_TIMEZONE', 0, 'Europe/London') ?: 'Europe/London'); } catch (\Throwable $e) { return 'Europe/London'; } })())->withoutOverlapping(720);
// messages are sent by the task worker inside mo:events (R-G_CORE-35 dispatch step); mo:send-messages stays for a manual run
Schedule::command('mo:pull')->hourlyAt(17)->withoutOverlapping(120);
Schedule::command('mo:reindex --missing --recent=2')->hourlyAt(37)->withoutOverlapping(60);      // owner 09-12 23:23: search finds what was made or changed today, within the hour
Schedule::command('mo:finance-hourly')->hourly()->withoutOverlapping(120);      // R-FIN-32: minute 0, lock + run log (JobLog)
Schedule::command('mo:finance-nightly')->dailyAt('00:30')->withoutOverlapping(720);      // R-FIN-32: stock snapshot (R-FIN-51)
Schedule::command('mo:finance-monthly')->monthlyOn(1, '08:00')->withoutOverlapping(720);      // R-FIN-32 / 50: partner monthly summaries
Schedule::call(function () { try { \App\Services\MailIntake::pull(); } catch (\Throwable $e) { report($e); } })->name('mail-pull')->everyFifteenMinutes()->withoutOverlapping(30);      // owner 19-12: the company mailbox, read only
Schedule::command('mo:src-alerts')->everyFifteenMinutes()->withoutOverlapping(30);
Schedule::command('mo:dispatch-watch')->everyFifteenMinutes()->withoutOverlapping(30);
Schedule::command('mo:backup')->dailyAt('03:15')->withoutOverlapping(720);      // MR-0095 daily backup, 14 daily + 12 monthly kept
Schedule::command('mo:backup --drive')->dailyAt('04:30')->withoutOverlapping(240);      // Phase 10.4 the copy to Google Drive tried again
Schedule::command('mo:backup --if-asked')->everyMinute()->withoutOverlapping(120);      // Phase 10.3 "Back up now" on the Backups screen
Schedule::command('mo:backup --drill')->monthlyOn(2, '04:00')->withoutOverlapping(720);      // MR-0095 monthly restore drill
Schedule::command('mo:fx-live')->cron('20 6,15,17 * * 1-5')->withoutOverlapping(30);      // owner 27-11 09:33: live exchange rates (ECB publishes about 16:00 CET)
Schedule::command('mo:bank-holidays')->monthlyOn(2, '05:20')->withoutOverlapping(30);      // MR-1434: UK bank holidays from gov.uk into the working-day calendar
Schedule::command('mo:logos')->dailyAt('05:40')->withoutOverlapping(120);      // owner 27-11 09:26: logos – missing ones daily, each refreshed monthly
Schedule::command('mo:fx-history')->dailyAt('06:50')->withoutOverlapping(120);      // owner 10-12 06:25: every old day's rate filled from the ECB history (never overwrites), then POs and batches locked to their own day
Schedule::command('mo:fx-history --lock-only')->hourlyAt(47)->withoutOverlapping(30);      // a new PO or batch takes its own day's rate within the hour
Schedule::call(function () { foreach (\Illuminate\Support\Facades\DB::table('t_enterprise')->where('f_active', 1)->pluck('id') as $e) try { \App\Services\PartnerCourier::fromStored((int) $e); } catch (\Throwable $x) { report($x); } })->name('courier-mails')->dailyAt('04:40')->withoutOverlapping(30);      // owner 23-12: the courier account keeps itself from the mail
Schedule::call(function () { try { \App\Services\AccessGrants::sweep(); } catch (\Throwable $e) { report($e); } })->name('access-grants-end')->everyFiveMinutes()->withoutOverlapping(10);      // owner 19-12 19:38: access for a while ends by its time (it stops counting at the minute; this writes it down and tells the person)
Schedule::call(function () { try { \App\Services\WebPush::run(); } catch (\Throwable $e) { report($e); } })->name('web-push')->everyMinute()->withoutOverlapping(5);      // Rule 0 19-12: free phone notifications from the bell
Schedule::call(function () { try { \App\Services\StockSend::runAll(); } catch (\Throwable $e) { report($e); } })->name('stock-send')->everyTwoMinutes()->withoutOverlapping(10);      // owner 24-12: stock to the marketplaces (every shop starts OFF)
