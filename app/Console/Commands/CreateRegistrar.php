<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CreateRegistrar extends Command
{
    protected $signature = 'pup:create-registrar {email?} {name?} {password?}';
    protected $description = 'Create a registrar account, or reset the password if the email already belongs to a registrar';

    public function handle(): int
    {
        $email = strtolower($this->argument('email') ?: $this->ask('Registrar email'));
        $name = $this->argument('name') ?: $this->ask('Full name');
        $password = $this->argument('password') ?: $this->secret('Password (min 8 characters)');

        if (!preg_match('/^[^\s@]+@[^\s@]+\.[^\s@]+$/', $email)) {
            $this->error('Enter a valid email address.');
            return self::FAILURE;
        }
        if (mb_strlen($name) < 3) {
            $this->error('Enter the registrar’s full name.');
            return self::FAILURE;
        }
        if (mb_strlen($password) < 8) {
            $this->error('Use a password of at least 8 characters.');
            return self::FAILURE;
        }

        $existing = User::where('email', $email)->first();
        if ($existing && $existing->role !== 'registrar') {
            $this->error('That email belongs to a student account.');
            return self::FAILURE;
        }

        if ($existing) {
            $existing->update(['name' => $name, 'password' => $password]);
            // Log the account out everywhere (only when sessions are stored in the database).
            if (Schema::hasTable('sessions') && Schema::hasColumn('sessions', 'user_id')) {
                DB::table('sessions')->where('user_id', $existing->id)->delete();
            }
            $this->info("Updated registrar {$email}.");
        } else {
            User::create(['name' => $name, 'email' => $email, 'password' => $password, 'role' => 'registrar']);
            $this->info("Created registrar {$email}.");
        }
        return self::SUCCESS;
    }
}
