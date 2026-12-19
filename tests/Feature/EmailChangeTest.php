<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\VerifyEmailChange;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class EmailChangeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('user_id')->nullable();
            $table->string('email')->nullable()->unique();
            $table->string('password');
            $table->boolean('has_password')->nullable();
            $table->string('phone')->nullable()->unique();
            $table->string('type')->default('buyer');
            $table->string('status')->default('active');
            $table->boolean('is_active')->default(true);
            $table->string('social_id')->nullable();
            $table->string('social_provider')->nullable();
            $table->text('address')->nullable();
            $table->string('city')->nullable();
            $table->string('township')->nullable();
            $table->string('state')->nullable();
            $table->string('country')->nullable();
            $table->string('postal_code')->nullable();
            $table->date('date_of_birth')->nullable();
            $table->string('profile_photo')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('verification_code', 6)->nullable();
            $table->timestamp('verification_code_expires_at')->nullable();
            $table->timestamp('deletion_requested_at')->nullable();
            $table->json('notification_preferences')->nullable();
            $table->string('remember_token')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        $migration = require database_path(
            'migrations/2026_12_19_000001_add_email_change_fields_to_users_table.php'
        );
        $migration->up();

        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
        });

        Schema::create('model_has_roles', function (Blueprint $table): void {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });

        Schema::create('personal_access_tokens', function (Blueprint $table): void {
            $table->id();
            $table->morphs('tokenable');
            $table->string('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('personal_access_tokens');
        Schema::dropIfExists('model_has_roles');
        Schema::dropIfExists('roles');
        Schema::dropIfExists('users');

        parent::tearDown();
    }

    public function test_email_is_updated_only_after_the_new_address_code_is_verified(): void
    {
        Notification::fake();
        $user = User::factory()->create([
            'user_id' => '000001',
            'email' => 'old@example.com',
            'email_verified_at' => now()->subDay(),
            'password' => Hash::make('unchanged-password'),
        ]);
        $this->actingAs($user, 'sanctum');

        $this->postJson('/api/v1/users/profile/email-change', [
            'email' => 'new@example.com',
        ])->assertOk();

        $user->refresh();
        $this->assertSame('old@example.com', $user->email);
        $this->assertSame('new@example.com', $user->pending_email);
        $this->getJson('/api/v1/users/profile')
            ->assertOk()
            ->assertJsonPath('data.pending_email', 'new@example.com');

        $code = null;
        Notification::assertSentOnDemand(
            VerifyEmailChange::class,
            function (VerifyEmailChange $notification, array $channels, $notifiable) use (&$code): bool {
                $code = $notification->code;
                $mail = $notification->toMail($notifiable);
                $html = view($mail->view, $mail->viewData)->render();

                $this->assertSame('emails.email-change-confirmation', $mail->view);
                $this->assertSame($code, $mail->viewData['code']);
                $this->assertStringContainsString($code, $html);
                $this->assertStringContainsString("Myanmar's Trusted B2B Marketplace", $html);

                return $notifiable->routes['mail'] === 'new@example.com';
            }
        );
        $this->assertIsString($code);

        $this->postJson('/api/v1/users/profile/email-change/confirm', [
            'code' => $code,
        ])->assertOk()
            ->assertJsonPath('data.email', 'new@example.com');

        $user->refresh();
        $this->assertSame('new@example.com', $user->email);
        $this->assertNotNull($user->email_verified_at);
        $this->assertNull($user->pending_email);
        $this->assertNull($user->email_change_code_hash);
        $this->assertTrue(Hash::check('unchanged-password', $user->password));
    }

    public function test_expired_code_does_not_change_the_current_email(): void
    {
        Notification::fake();
        $user = User::factory()->create([
            'user_id' => '000001',
            'email' => 'old@example.com',
        ]);
        $this->actingAs($user, 'sanctum');

        $this->postJson('/api/v1/users/profile/email-change', [
            'email' => 'new@example.com',
        ])->assertOk();

        $user->refresh()->forceFill([
            'email_change_code_expires_at' => now()->subMinute(),
        ])->save();

        $this->postJson('/api/v1/users/profile/email-change/confirm', [
            'code' => '000000',
        ])->assertUnprocessable();

        $this->assertSame('old@example.com', $user->fresh()->email);
    }

    public function test_profile_update_cannot_bypass_email_change_verification(): void
    {
        $user = User::factory()->create([
            'user_id' => '000001',
            'email' => 'old@example.com',
        ]);
        $this->actingAs($user, 'sanctum');

        $this->putJson('/api/v1/users/profile', [
            'email' => 'new@example.com',
        ])->assertUnprocessable();

        $this->assertSame('old@example.com', $user->fresh()->email);
    }

    public function test_email_change_rejects_an_address_owned_by_a_soft_deleted_user(): void
    {
        User::factory()->create([
            'user_id' => '000001',
            'email' => 'deleted@example.com',
        ])->forceFill(['deleted_at' => now()])->save();

        $user = User::factory()->create([
            'user_id' => '000002',
            'email' => 'current@example.com',
        ]);
        $this->actingAs($user, 'sanctum');

        $this->postJson('/api/v1/users/profile/email-change', [
            'email' => 'deleted@example.com',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        $this->assertNull($user->fresh()->pending_email);
    }

    public function test_email_confirmation_rejects_an_address_owned_by_a_soft_deleted_user(): void
    {
        User::factory()->create([
            'user_id' => '000001',
            'email' => 'deleted@example.com',
        ])->forceFill(['deleted_at' => now()])->save();

        $user = User::factory()->create([
            'user_id' => '000002',
            'email' => 'current@example.com',
            'pending_email' => 'deleted@example.com',
            'email_change_code_hash' => Hash::make('123456'),
            'email_change_code_expires_at' => now()->addMinutes(15),
        ]);
        $this->actingAs($user, 'sanctum');

        $this->postJson('/api/v1/users/profile/email-change/confirm', [
            'code' => '123456',
        ])->assertUnprocessable();

        $user->refresh();
        $this->assertSame('current@example.com', $user->email);
        $this->assertSame('deleted@example.com', $user->pending_email);
    }

    public function test_user_can_login_with_email_and_existing_password(): void
    {
        $user = User::factory()->create([
            'user_id' => '000001',
            'email' => 'new@example.com',
            'phone' => '+959123456789',
            'password' => Hash::make('unchanged-password'),
        ]);

        $this->postJson('/api/v1/login', [
            'identifier' => ' NEW@EXAMPLE.COM ',
            'password' => 'unchanged-password',
            'recaptcha_token' => 'test-token',
        ])->assertOk()
            ->assertJsonPath('data.user.email', 'new@example.com');

        $this->assertTrue(Hash::check('unchanged-password', $user->fresh()->password));
    }

    public function test_phone_login_accepts_identifier_and_legacy_phone_payloads(): void
    {
        User::factory()->create([
            'user_id' => '000001',
            'email' => 'buyer@example.com',
            'phone' => '+959123456789',
            'password' => Hash::make('unchanged-password'),
        ]);

        $credentials = [
            'password' => 'unchanged-password',
            'recaptcha_token' => 'test-token',
        ];

        $this->postJson('/api/v1/login', array_merge($credentials, [
            'identifier' => '09123456789',
        ]))->assertOk();

        $this->postJson('/api/v1/login', array_merge($credentials, [
            'phone' => '09123456789',
        ]))->assertOk();
    }

    public function test_login_rejects_an_invalid_identifier(): void
    {
        $this->postJson('/api/v1/login', [
            'identifier' => 'not-an-email-or-phone',
            'password' => 'unchanged-password',
            'recaptcha_token' => 'test-token',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('identifier');
    }
}
