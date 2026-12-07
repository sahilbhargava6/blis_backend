<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('blis:make-admin {phone} {--name=Admin}', function (string $phone) {
    $phone = \App\Models\ChapterMember::normalizePhone($phone);
    if (strlen(ltrim($phone, '+')) < 7) {
        $this->error('Please give a valid phone number, e.g. +919876543210');
        return 1;
    }

    $user = \App\Models\User::firstOrCreate(
        ['phone' => $phone],
        ['name' => $this->option('name'), 'role' => 'admin']
    );
    $user->forceFill(['role' => 'admin'])->save();
    \App\Models\Wallet::firstOrCreate(['user_id' => $user->id], ['balance' => 0, 'pending_balance' => 0]);

    $this->info("{$user->name} ({$phone}) is now an admin. Sign in at /login with this number.");
})->purpose('Create an admin account for a phone number, or promote an existing user');

use Illuminate\Support\Facades\Schedule;
use App\Jobs\ProcessRedisClicks;

Schedule::job(new ProcessRedisClicks)->everyFiveMinutes();
