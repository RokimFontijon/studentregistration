<?php

namespace Database\Seeders;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    /** Creates the first registrar if none exists, and the default deadline. */
    public function run(): void
    {
        Setting::deadlineValue();

        if (User::where('role', 'registrar')->exists()) {
            return;
        }
        $cfg = config('pup.registrar');
        $generated = empty($cfg['password']);
        $password = $cfg['password'] ?: Str::random(12);

        User::create([
            'name' => $cfg['name'],
            'email' => strtolower($cfg['email']),
            'password' => $password,
            'role' => 'registrar',
        ]);

        $this->command->info('First run: registrar account created.');
        $this->command->line('  Email:    ' . strtolower($cfg['email']));
        if ($generated) {
            $this->command->line("  Password: {$password}   (shown once; change it with: php artisan pup:create-registrar)");
        }
    }
}
