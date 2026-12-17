<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\User;
use App\Models\UserProfile;
use App\Support\Audit;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** The only way the very first Superadmin comes into existence (there is no public staff registration). */
class CreateSuperadmin extends Command
{
    protected $signature = 'prms:create-superadmin {email : Sign-in e-mail (the one-time code is sent here)} {--name= : Full name} {--phone= : Mobile number with country code}';

    protected $description = 'Create a Superadmin account. Sign-in is by one-time code, so no password is set.';

    public function handle(): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('Enter a valid e-mail address.');

            return self::FAILURE;
        }
        if (User::where('email', $email)->exists()) {
            $this->error('An account with that e-mail already exists. Ask an existing Superadmin to grant the role in People → Users.');

            return self::FAILURE;
        }
        $phone = $this->option('phone') ? preg_replace('/[\s\-()]/', '', (string) $this->option('phone')) : null;
        if ($phone && (! preg_match('/^\+[1-9]\d{7,14}$/', $phone) || User::where('phone', $phone)->exists())) {
            $this->error('The phone number must be in international format (+971…) and not used by another account.');

            return self::FAILURE;
        }
        $name = trim((string) ($this->option('name') ?: $this->ask('Full name')));
        if (mb_strlen($name) < 3) {
            $this->error('Enter the full name (at least 3 characters).');

            return self::FAILURE;
        }
        if (User::role(Role::Superadmin->value)->exists() && ! $this->confirm('A Superadmin already exists. Create another one?', false)) {
            return self::SUCCESS;
        }

        $user = DB::transaction(function () use ($email, $phone, $name) {
            $u = User::create(['name' => $name, 'email' => $email, 'phone' => $phone, 'status' => 'active', 'notification_preference' => 'email']);
            $u->assignRole(Role::Superadmin->value);
            UserProfile::create(['user_id' => $u->id]);
            Audit::log('user.created_by_console', $u, null, ['role' => Role::Superadmin->value]);

            return $u;
        });
        $this->info("Superadmin created: {$user->name} <{$user->email}>. Sign in at /login, choose “Superadmin”, and use the one-time code sent to that e-mail.");

        return self::SUCCESS;
    }
}
