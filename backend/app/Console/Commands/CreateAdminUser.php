<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Creates a panel user. The password is generated and printed once, so it
 * never ends up in the shell history.
 */
class CreateAdminUser extends Command
{
    protected $signature = 'rg:create-user
        {email : E-mail used to log in}
        {--name=Administrator : Display name}
        {--role=ADMIN : ADMIN, OPERATOR or VIEWER}';

    protected $description = 'Create a panel user with a generated password';

    public function handle(): int
    {
        $data = [
            'email' => $this->argument('email'),
            'name' => $this->option('name'),
            'role' => strtoupper((string) $this->option('role')),
        ];

        $validator = Validator::make($data, [
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'name' => ['required', 'string', 'max:255'],
            'role' => ['required', Rule::enum(UserRole::class)],
        ]);
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $password = Str::password(20, symbols: false);
        User::query()->create($data + ['password' => $password, 'is_active' => true]);

        $this->info("User {$data['email']} created with role {$data['role']}.");
        $this->line("Password (shown only now): <comment>{$password}</comment>");

        return self::SUCCESS;
    }
}
