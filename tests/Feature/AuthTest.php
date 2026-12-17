<?php

namespace Tests\Feature;

use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'a-long-enough-password';

    private ?string $file = null;

    protected function tearDown(): void
    {
        unset($_SERVER['IACMAN_ADMIN_PASSWORD'], $_SERVER['IACMAN_ADMIN_PASSWORD_FILE']);

        if ($this->file !== null && is_file($this->file)) {
            unlink($this->file);
        }

        parent::tearDown();
    }

    private function withEnvPassword(string $password): void
    {
        $_SERVER['IACMAN_ADMIN_PASSWORD'] = $password;
    }

    public function test_the_first_account_is_made_with_a_hidden_password_asked_twice(): void
    {
        $this->artisan('iacman:create-admin', ['email' => 'Admin@Example.com', '--name' => 'Ada'])
            ->expectsQuestion(__('users.command.prompt'), self::PASSWORD)
            ->expectsQuestion(__('users.command.confirm'), self::PASSWORD)
            ->expectsOutput('Account admin@example.com created.')
            ->doesntExpectOutputToContain(self::PASSWORD)
            ->assertSuccessful();

        $user = User::firstOrFail();
        $this->assertSame(['Ada', 'admin@example.com'], [$user->name, $user->email]);
        $this->assertTrue(Hash::check(self::PASSWORD, $user->password));
        $this->assertNotSame(self::PASSWORD, $user->password);
        $this->assertNotNull($user->email_verified_at);
    }

    public function test_the_password_is_never_an_argument_nor_an_option(): void
    {
        $definition = Artisan::all()['iacman:create-admin']->getDefinition();

        $this->assertSame(['email'], array_keys($definition->getArguments()));
        $this->assertFalse($definition->hasOption('password'));
        $this->assertTrue($definition->hasOption('reset'));
    }

    public function test_the_name_defaults_to_the_start_of_the_address(): void
    {
        $this->withEnvPassword(self::PASSWORD);

        $this->artisan('iacman:create-admin', ['email' => 'ops@example.com'])->assertSuccessful();

        $this->assertSame('ops', User::firstOrFail()->name);
    }

    public function test_a_password_shorter_than_twelve_characters_is_refused(): void
    {
        $this->artisan('iacman:create-admin', ['email' => 'admin@example.com'])
            ->expectsQuestion(__('users.command.prompt'), 'short-pass1')
            ->expectsQuestion(__('users.command.confirm'), 'short-pass1')
            ->expectsOutputToContain('at least 12 characters')
            ->doesntExpectOutputToContain('short-pass1')
            ->assertFailed();

        $this->assertSame(0, User::count());
    }

    public function test_twelve_characters_are_enough(): void
    {
        $this->withEnvPassword('twelve-chars');

        $this->artisan('iacman:create-admin', ['email' => 'admin@example.com'])->assertSuccessful();

        $this->assertSame(1, User::count());
    }

    public function test_two_different_answers_create_nothing(): void
    {
        $this->artisan('iacman:create-admin', ['email' => 'admin@example.com'])
            ->expectsQuestion(__('users.command.prompt'), self::PASSWORD)
            ->expectsQuestion(__('users.command.confirm'), self::PASSWORD.'x')
            ->expectsOutputToContain('The two passwords differ.')
            ->assertFailed();

        $this->assertSame(0, User::count());
    }

    public function test_the_password_can_come_from_the_environment(): void
    {
        $this->withEnvPassword(self::PASSWORD);

        $this->artisan('iacman:create-admin', ['email' => 'admin@example.com'])
            ->doesntExpectOutputToContain(self::PASSWORD)
            ->assertSuccessful();

        $this->assertTrue(Hash::check(self::PASSWORD, User::firstOrFail()->password));
    }

    public function test_the_password_can_come_from_a_file_and_its_final_newline_is_dropped(): void
    {
        $this->file = tempnam(sys_get_temp_dir(), 'pw');
        file_put_contents($this->file, self::PASSWORD."\n");
        $_SERVER['IACMAN_ADMIN_PASSWORD_FILE'] = $this->file;

        $this->artisan('iacman:create-admin', ['email' => 'admin@example.com'])->assertSuccessful();

        $this->assertTrue(Hash::check(self::PASSWORD, User::firstOrFail()->password));
    }

    public function test_a_missing_empty_or_doubled_source_is_refused_without_naming_the_password(): void
    {
        $_SERVER['IACMAN_ADMIN_PASSWORD_FILE'] = '/does/not/exist';
        $this->artisan('iacman:create-admin', ['email' => 'admin@example.com'])
            ->expectsOutputToContain('IACMAN_ADMIN_PASSWORD_FILE is missing, unreadable or empty')
            ->assertFailed();

        $this->file = tempnam(sys_get_temp_dir(), 'pw');
        $_SERVER['IACMAN_ADMIN_PASSWORD_FILE'] = $this->file;
        $this->artisan('iacman:create-admin', ['email' => 'admin@example.com'])->assertFailed();

        $_SERVER['IACMAN_ADMIN_PASSWORD'] = self::PASSWORD;
        $this->artisan('iacman:create-admin', ['email' => 'admin@example.com'])
            ->expectsOutputToContain('both set')
            ->doesntExpectOutputToContain(self::PASSWORD)
            ->assertFailed();

        $this->assertSame(0, User::count());
    }

    public function test_without_a_terminal_and_without_a_source_the_command_does_not_wait(): void
    {
        $code = Artisan::call('iacman:create-admin', ['email' => 'admin@example.com', '--no-interaction' => true]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('No password', Artisan::output());
        $this->assertSame(0, User::count());
    }

    public function test_an_existing_account_is_left_alone_without_reset(): void
    {
        $user = User::factory()->create(['email' => 'admin@example.com']);
        $hash = $user->password;
        $this->withEnvPassword(self::PASSWORD);

        $this->artisan('iacman:create-admin', ['email' => 'admin@example.com'])
            ->expectsOutputToContain('already exists')
            ->assertFailed();

        $this->assertSame($hash, $user->refresh()->password);
    }

    public function test_reset_sets_a_new_password_and_ends_the_remembered_sessions(): void
    {
        $user = User::factory()->create(['email' => 'admin@example.com']);
        $token = $user->remember_token;
        $this->withEnvPassword(self::PASSWORD);

        $this->artisan('iacman:create-admin', ['email' => 'admin@example.com', '--reset' => true])
            ->expectsOutput('New password set for admin@example.com.')
            ->doesntExpectOutputToContain(self::PASSWORD)
            ->assertSuccessful();

        $user->refresh();
        $this->assertTrue(Hash::check(self::PASSWORD, $user->password));
        $this->assertNotSame($token, $user->remember_token);
        $this->assertSame(1, User::count());
    }

    public function test_reset_of_an_unknown_account_fails(): void
    {
        $this->withEnvPassword(self::PASSWORD);

        $this->artisan('iacman:create-admin', ['email' => 'nobody@example.com', '--reset' => true])
            ->expectsOutputToContain('No account has the address nobody@example.com.')
            ->assertFailed();

        $this->assertSame(0, User::count());
    }

    public function test_an_invalid_address_is_refused(): void
    {
        $this->withEnvPassword(self::PASSWORD);

        $this->artisan('iacman:create-admin', ['email' => 'not-an-address'])->assertFailed();

        $this->assertSame(0, User::count());
    }

    public function test_the_panel_has_no_registration_and_no_password_reset(): void
    {
        $uris = collect(Route::getRoutes()->getRoutes())->map(fn ($route) => $route->uri())->all();

        foreach ($uris as $uri) {
            $this->assertDoesNotMatchRegularExpression('/register|password-reset|forgot|reset-password/i', $uri);
        }
        $this->assertContains('admin/login', $uris);
        $this->assertFalse(Filament::getPanel('admin')->hasRegistration());
        $this->assertFalse(Filament::getPanel('admin')->hasPasswordReset());
    }

    public function test_an_anonymous_visitor_is_sent_to_the_login(): void
    {
        $this->get('/admin')->assertRedirect(route('filament.admin.auth.login'));
        $this->get('/admin/users')->assertRedirect(route('filament.admin.auth.login'));
        $this->get('/admin/resources')->assertRedirect(route('filament.admin.auth.login'));
    }

    public function test_the_right_password_signs_in(): void
    {
        $user = User::factory()->create(['email' => 'admin@example.com']);

        Livewire::test(Login::class)
            ->fillForm(['email' => $user->email, 'password' => 'password'])
            ->call('authenticate');

        $this->assertAuthenticatedAs($user);
    }

    public function test_the_login_is_rate_limited(): void
    {
        $user = User::factory()->create(['email' => 'admin@example.com']);

        $login = Livewire::test(Login::class);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $login->fillForm(['email' => $user->email, 'password' => 'wrong-password'])->call('authenticate');
            $this->assertGuest();
        }

        // Past the limit, even the right password is refused.
        $login->fillForm(['email' => $user->email, 'password' => 'password'])->call('authenticate');

        $this->assertGuest();
    }

    public function test_the_password_and_the_remember_token_are_hidden(): void
    {
        $user = User::factory()->create();

        $this->assertArrayNotHasKey('password', $user->toArray());
        $this->assertArrayNotHasKey('remember_token', $user->toArray());
        $this->assertStringNotContainsString('password', $user->toJson());
        $this->assertStringNotContainsString('remember_token', $user->toJson());
    }

    public function test_the_users_list_search_and_labels(): void
    {
        $admin = User::factory()->create(['name' => 'Ada Admin']);
        $other = User::factory()->create(['name' => 'Needle Person', 'email' => 'needle@example.com']);
        $this->actingAs($admin);

        Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$admin, $other])
            ->assertSee(__('users.you'))
            ->searchTable('needle')
            ->assertCanSeeTableRecords([$other])
            ->assertCanNotSeeTableRecords([$admin]);

        $this->assertSame(['name', 'email'], UserResource::getGloballySearchableAttributes());

        foreach (['en', 'fr', 'es'] as $locale) {
            app()->setLocale($locale);
            $this->assertNotSame('users.navigation', UserResource::getNavigationLabel());
        }
    }

    public function test_an_account_is_created_from_the_panel_with_a_hashed_password(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(CreateUser::class)
            ->fillForm(['name' => 'Grace', 'email' => 'grace@example.com', 'password' => self::PASSWORD, 'locale' => 'fr'])
            ->call('create')
            ->assertHasNoFormErrors();

        $user = User::where('email', 'grace@example.com')->firstOrFail();
        $this->assertTrue(Hash::check(self::PASSWORD, $user->password));
        $this->assertSame('fr', $user->locale);
        $this->assertNotNull($user->email_verified_at);
    }

    public function test_the_default_language_chip_stores_no_choice(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(CreateUser::class)
            ->assertFormSet(['locale' => 'auto'])
            ->fillForm(['name' => 'Grace', 'email' => 'grace@example.com', 'password' => self::PASSWORD])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertNull(User::where('email', 'grace@example.com')->firstOrFail()->locale);
    }

    public function test_the_form_asks_for_twelve_characters_and_a_unique_address(): void
    {
        $existing = User::factory()->create(['email' => 'taken@example.com']);
        $this->actingAs($existing);

        Livewire::test(CreateUser::class)
            ->fillForm(['name' => 'Grace', 'email' => 'taken@example.com', 'password' => 'short'])
            ->call('create')
            ->assertHasFormErrors(['email' => 'unique', 'password' => 'min']);

        Livewire::test(CreateUser::class)
            ->fillForm(['name' => 'Grace', 'email' => 'grace@example.com', 'password' => ''])
            ->call('create')
            ->assertHasFormErrors(['password' => 'required']);
    }

    public function test_an_empty_password_keeps_the_current_one_and_a_new_one_replaces_it(): void
    {
        $admin = User::factory()->create();
        $user = User::factory()->create(['name' => 'Before']);
        $hash = $user->password;
        $this->actingAs($admin);

        Livewire::test(EditUser::class, ['record' => $user->getKey()])
            ->assertFormSet(['password' => null])
            ->fillForm(['name' => 'After', 'password' => ''])
            ->call('save')
            ->assertHasNoFormErrors();

        $user->refresh();
        $this->assertSame('After', $user->name);
        $this->assertSame($hash, $user->password);

        Livewire::test(EditUser::class, ['record' => $user->getKey()])
            ->fillForm(['password' => self::PASSWORD])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue(Hash::check(self::PASSWORD, $user->refresh()->password));
    }

    public function test_nobody_deletes_their_own_account_but_anybody_else_can_be_deleted(): void
    {
        $admin = User::factory()->create();
        $other = User::factory()->create();
        $this->actingAs($admin);

        $this->assertFalse(UserResource::canDelete($admin));
        $this->assertTrue(UserResource::canDelete($other));

        Livewire::test(EditUser::class, ['record' => $admin->getKey()])
            ->assertActionHidden(DeleteAction::class);

        Livewire::test(EditUser::class, ['record' => $other->getKey()])
            ->assertActionVisible(DeleteAction::class)
            ->callAction(DeleteAction::class);

        $this->assertModelMissing($other);
        $this->assertModelExists($admin);
    }
}
