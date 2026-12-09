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

Artisan::command('blis:demo-chapters {--remove : Delete the demo chapters and their members}', function () {
    // name, city, area, meets, lat, lng, demo members to add
    $chapters = [
        ['Andheri Chapter', 'Mumbai', 'Andheri West', 'Tuesdays, 7:30 AM', 19.1364, 72.8296, 12],
        ['Bandra Chapter', 'Mumbai', 'Bandra West', 'Thursdays, 7:00 AM', 19.0596, 72.8295, 20],
        ['Powai Chapter', 'Mumbai', 'Powai', 'Wednesdays, 8:00 AM', 19.1176, 72.9060, 19],
        ['Kothrud Chapter', 'Pune', 'Kothrud', 'Mondays, 8:00 AM', 18.5074, 73.8077, 7],
        ['Viman Nagar Chapter', 'Pune', 'Viman Nagar', 'Fridays, 7:30 AM', 18.5679, 73.9143, 0],
        ['Indiranagar Chapter', 'Bengaluru', 'Indiranagar', 'Tuesdays, 7:00 AM', 12.9784, 77.6408, 15],
        ['Koramangala Chapter', 'Bengaluru', 'Koramangala', 'Saturdays, 9:00 AM', 12.9352, 77.6245, 3],
        ['Connaught Place Chapter', 'Delhi', 'Connaught Place', 'Wednesdays, 7:30 AM', 28.6315, 77.2167, 10],
    ];

    if ($this->option('remove')) {
        $removed = 0;
        foreach ($chapters as [$name, $city]) {
            $removed += \App\Models\Chapter::where('name', $name)->where('city', $city)->delete();
        }
        $this->info("Removed {$removed} demo chapters (their members were removed with them).");
        return 0;
    }

    $first = ['Aarav', 'Priya', 'Rohan', 'Ananya', 'Vikram', 'Sneha', 'Arjun', 'Kavya', 'Rahul', 'Meera', 'Karan', 'Isha', 'Aditya', 'Pooja', 'Nikhil', 'Divya', 'Siddharth', 'Neha', 'Varun', 'Riya'];
    $last = ['Sharma', 'Patel', 'Iyer', 'Kulkarni', 'Reddy', 'Mehta', 'Nair', 'Joshi', 'Gupta', 'Desai'];
    $business = [
        ['Fresh Crust Bakery', 'Food & beverage'], ['Pixel Studio', 'Marketing & media'], ['Sharma Realty', 'Real estate'],
        ['Glow Salon', 'Beauty & fashion'], ['TechNest Solutions', 'Technology & IT'], ['Urban Threads', 'Retail & e-commerce'],
        ['Keystone Accounting', 'Finance & insurance'], ['BrightPath Tutors', 'Education & coaching'],
        ['FitLife Studio', 'Health & wellness'], ['BuildRight Contractors', 'Home services'],
    ];

    $created = 0;
    $added = 0;
    foreach ($chapters as $i => [$name, $city, $area, $meets, $lat, $lng, $memberCount]) {
        $chapter = \App\Models\Chapter::firstOrCreate(
            ['name' => $name, 'city' => $city],
            ['area' => $area, 'meets' => $meets, 'latitude' => $lat, 'longitude' => $lng]
        );
        $created += $chapter->wasRecentlyCreated ? 1 : 0;

        $target = min($memberCount, \App\Models\Chapter::CAPACITY);
        for ($n = $chapter->members()->count(); $n < $target; $n++) {
            $k = $i * 20 + $n;
            [$businessName, $businessType] = $business[$k % count($business)];
            // Demo numbers use a fixed +9100000 prefix so they never collide with real people.
            $chapter->members()->firstOrCreate(
                ['phone' => sprintf('+9100000%05d', $k)],
                [
                    'name' => $first[$k % count($first)].' '.$last[($k * 7) % count($last)],
                    'age' => 24 + ($k * 3) % 35,
                    'business_name' => $businessName,
                    'business_type' => $businessType,
                ]
            );
            $added++;
        }

        // Six weeks of meetings and some referrals, only the first time round.
        $seats = $chapter->members()->orderBy('id')->get()->values();

        // First three seats form the leadership team, unless one is already set.
        if ($seats->count() >= 3 && ! $chapter->members()->whereNotNull('leadership_role')->exists()) {
            foreach (array_keys(\App\Models\ChapterMember::LEADERSHIP_ROLES) as $r => $role) {
                $seats[$r]->update(['leadership_role' => $role]);
            }
        }

        if ($seats->count() < 2 || $chapter->meetings()->exists()) {
            continue;
        }
        // Demo members "joined" before the first demo meeting.
        $chapter->members()->update(['created_at' => now()->subWeeks(8)]);
        for ($w = 1; $w <= 6; $w++) {
            $meeting = $chapter->meetings()->create(['held_on' => now()->subWeeks($w)->toDateString()]);
            foreach ($seats as $s => $seat) {
                $roll = ($s * 7 + $w * 3 + $i) % 23;
                $status = $roll < 2 ? 'absent' : ($roll === 2 ? 'late' : ($roll === 3 ? 'substitute' : 'present'));
                $meeting->attendances()->create(['chapter_member_id' => $seat->id, 'status' => $status]);
            }
        }
        $contacts = ['Mr Shah', 'Mrs Rao', 'Dr Menon', 'Ms Kapoor', 'Mr Fernandes', 'Mrs Bose', 'Mr Khan', 'Ms Pillai'];
        $howMany = intdiv($seats->count(), 2) + 1;
        for ($r = 0; $r < $howMany; $r++) {
            $status = ['won', 'open', 'won', 'lost', 'open'][$r % 5];
            $from = $seats[$r % $seats->count()];
            $to = $seats[($r * 3 + 1) % $seats->count()];
            if ($to->id === $from->id) {
                $to = $seats[($r + 1) % $seats->count()];
            }
            $givenAt = now()->subDays(4 + $r * 4);
            $referral = $chapter->referrals()->create([
                'from_member_id' => $from->id,
                'to_member_id' => $to->id,
                'contact_name' => $contacts[($r + $i) % count($contacts)],
                'details' => 'Looking for '.strtolower($to->business_type).' help.',
                'status' => $status,
                'business_value' => $status === 'won' ? 5000 * (($r * 7 + $i) % 15 + 1) : null,
                'closed_at' => $status === 'open' ? null : $givenAt->copy()->addDays(3),
            ]);
            $referral->forceFill(['created_at' => $givenAt, 'updated_at' => $givenAt])->save();
        }
    }

    $this->info("Demo data ready: {$created} new chapters, {$added} new members.");
    $this->line('Run `php artisan blis:demo-chapters --remove` to delete it again.');
})->purpose('Add demo chapters and members for testing (use --remove to delete them)');

use Illuminate\Support\Facades\Schedule;
use App\Jobs\ProcessRedisClicks;

Schedule::job(new ProcessRedisClicks)->everyFiveMinutes();
