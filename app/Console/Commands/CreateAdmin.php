<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * iacman:create-admin: the first account is made at the terminal, since the panel has no
 * registration. Also resets the password of an existing account (--reset), the only way back in
 * when it is lost: there is no mail and no reset page.
 *
 * The password is never an argument or an option, which any user of the machine reads in `ps`.
 * It comes from IACMAN_ADMIN_PASSWORD, from the file named by IACMAN_ADMIN_PASSWORD_FILE
 * (a Docker or Kubernetes secret), or from a hidden prompt, asked twice. It is neither printed
 * nor logged.
 */
class CreateAdmin extends Command
{
    public const MINIMUM_LENGTH = 12;

    public const PASSWORD_VARIABLE = 'IACMAN_ADMIN_PASSWORD';

    protected $signature = 'iacman:create-admin
        {email : Email address of the account}
        {--name= : Display name (default: the part of the address before the @)}
        {--reset : Set a new password on the existing account instead of creating it}';

    protected $description = 'Create an administrator account, or reset its password with --reset';

    public function handle(): int
    {
        $email = Str::lower(trim((string) $this->argument('email')));

        if (Validator::make(['email' => $email], ['email' => ['required', 'email:strict', 'max:255']])->fails()) {
            $this->error(__('users.command.invalid_email'));

            return self::FAILURE;
        }

        $user = User::where('email', $email)->first();

        if ($this->option('reset') && $user === null) {
            $this->error(__('users.command.unknown', ['email' => $email]));

            return self::FAILURE;
        }
        if (! $this->option('reset') && $user !== null) {
            $this->error(__('users.command.exists', ['email' => $email]));

            return self::FAILURE;
        }

        try {
            $password = $this->password();
        } catch (\RuntimeException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        if (mb_strlen($password) < self::MINIMUM_LENGTH) {
            $this->error(__('users.command.too_short', ['length' => self::MINIMUM_LENGTH]));

            return self::FAILURE;
        }

        if ($user === null) {
            $user = new User(['name' => (string) ($this->option('name') ?: Str::before($email, '@')), 'email' => $email, 'password' => $password]);
            $user->email_verified_at = now();
            $user->save();
            $this->info(__('users.command.created', ['email' => $email]));

            return self::SUCCESS;
        }

        // A new remember token ends the sessions kept by the "remember me" cookie.
        $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
        $this->info(__('users.command.reset', ['email' => $email]));

        return self::SUCCESS;
    }

    /** @throws \RuntimeException with a message that never contains the password */
    private function password(): string
    {
        $direct = Env::get(self::PASSWORD_VARIABLE);
        $file = Env::get(self::PASSWORD_VARIABLE.'_FILE');
        $direct = is_string($direct) && $direct !== '' ? $direct : null;
        $file = is_string($file) && $file !== '' ? $file : null;

        if ($direct !== null && $file !== null) {
            throw new \RuntimeException(__('users.command.both_sources', ['variable' => self::PASSWORD_VARIABLE, 'file' => self::PASSWORD_VARIABLE.'_FILE']));
        }
        if ($direct !== null) {
            return $direct;
        }
        if ($file !== null) {
            $content = is_file($file) && is_readable($file) ? file_get_contents($file) : false;

            if ($content === false || rtrim($content, "\r\n") === '') {
                throw new \RuntimeException(__('users.command.file_unreadable', ['file' => self::PASSWORD_VARIABLE.'_FILE']));
            }

            return rtrim($content, "\r\n");
        }
        if (! $this->input->isInteractive()) {
            throw new \RuntimeException(__('users.command.no_password', ['variable' => self::PASSWORD_VARIABLE, 'file' => self::PASSWORD_VARIABLE.'_FILE']));
        }

        $password = (string) $this->secret(__('users.command.prompt'));

        if ($password !== (string) $this->secret(__('users.command.confirm'))) {
            throw new \RuntimeException(__('users.command.mismatch'));
        }

        return $password;
    }
}
