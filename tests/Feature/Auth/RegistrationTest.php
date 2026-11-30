<?php

namespace Tests\Feature\Auth;

use App\Models\Residents;
use App\Services\AdminSettingsService;
use App\Services\OtpSmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_screen_can_be_rendered(): void
    {
        $this->get('/register')->assertOk();
    }

    public function test_username_can_be_checked_before_submitting_registration(): void
    {
        Residents::factory()->create(['username' => 'taken_username'])->delete();

        $this->getJson('/register/check-username?username=TAKEN_USERNAME')
            ->assertOk()->assertJsonPath('available', false);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->getJson('/register/check-username?username=available_username')
                ->assertOk()->assertJsonPath('available', true);
        }

        $this->postJson('/register', ['username' => 'TAKEN_USERNAME'])
            ->assertUnprocessable()->assertJsonValidationErrors('username');
    }

    public function test_duplicate_contact_details_return_to_the_first_step(): void
    {
        $resident = Residents::factory()->create();

        $this->from('/register')->post('/register', [
            'email' => strtoupper($resident->email),
            'contact' => $resident->contact,
        ])->assertRedirect('/register')->assertSessionHasErrors(['email', 'contact', 'valid_id']);

        $response = $this->get('/register')->assertOk();
        $response->assertSee('data-error-step="1"', false)
            ->assertSee('This contact number is already registered');
    }

    public function test_contact_duplicates_are_checked_after_registration_captcha(): void
    {
        $this->captchaSettings(true);
        Http::fake(['www.google.com/recaptcha/api/siteverify' => fn ($request) => Http::response([
            'success' => $request['response'] === 'test-captcha-token',
        ])]);
        $resident = Residents::factory()->create();
        $details = ['email' => strtoupper($resident->email), 'contact' => $resident->contact];

        $this->postJson('/register/check-contacts', $details + ['g-recaptcha-response' => 'invalid-token'])
            ->assertUnprocessable()->assertJsonValidationErrors('g-recaptcha-response')
            ->assertJsonMissingValidationErrors(['email', 'contact']);

        $this->postJson('/register/check-contacts', $details + ['g-recaptcha-response' => 'test-captcha-token'])
            ->assertUnprocessable()->assertJsonValidationErrors(['email', 'contact']);

        $this->postJson('/register/check-contacts', array_replace($details, ['email' => 'changed@example.test']))
            ->assertUnprocessable()->assertJsonValidationErrors('g-recaptcha-response')
            ->assertJsonMissingValidationErrors(['email', 'contact']);
    }

    public function test_early_contact_check_requires_enabled_captcha(): void
    {
        $this->captchaSettings(false);

        $this->postJson('/register/check-contacts', ['email' => 'new@example.test', 'contact' => '09123456789'])
            ->assertNotFound();
        Http::assertNothingSent();
    }

    public static function captchaModes(): array
    {
        return ['disabled' => [false], 'enabled' => [true]];
    }

    private function captchaSettings(bool $enabled): void
    {
        $this->mock(AdminSettingsService::class, function ($mock) use ($enabled) {
            $mock->shouldReceive('get')->andReturnUsing(fn ($key, $default = null) => match ($key) {
                'security.captcha_enabled' => $enabled,
                'security.recaptcha_secret_key' => 'test-only-captcha-secret',
                default => $default,
            });
        });
        Http::preventStrayRequests();
    }

    private function registrationData(): array
    {
        return [
            'firstname' => 'Test', 'lastname' => 'Resident', 'email' => 'new@example.test',
            'username' => 'new_resident', 'address' => '25 Camia Street, Hulong Duhat',
            'birthdate' => '1990-01-01', 'gender' => 'Male', 'civil_status' => 'Single',
            'place_of_birth' => 'Malabon', 'contact' => '09123456789',
            'password' => 'Password123!', 'password_confirmation' => 'Password123!', 'terms' => 'on',
            'valid_id' => UploadedFile::fake()->createWithContent('front.pdf', '%PDF-1.4 front document'),
            'valid_id_back' => UploadedFile::fake()->createWithContent('back.pdf', '%PDF-1.4 back document'),
        ];
    }

    #[DataProvider('captchaModes')]
    public function test_registration_saves_a_pending_resident_and_requires_otp(bool $captchaEnabled): void
    {
        Storage::fake('local');
        config(['supabase_storage.url' => '', 'supabase_storage.secret_key' => '', 'supabase_storage.required' => false]);
        $this->mock(OtpSmsService::class, fn ($m) => $m->shouldReceive('sendOtp')->once()->andReturn(true));
        $this->captchaSettings($captchaEnabled);
        Http::fake(['www.google.com/recaptcha/api/siteverify' => Http::response(['success' => true])]);
        $data = $this->registrationData();
        if ($captchaEnabled) {
            $this->postJson('/register/check-contacts', [
                'email' => $data['email'],
                'contact' => $data['contact'],
                'g-recaptcha-response' => 'test-only-captcha-token',
            ])->assertOk()->assertJsonStructure(['expires_at']);
        }
        $this->post('/register', $data)->assertSessionHasNoErrors()->assertRedirect(route('otp.form'))->assertSessionHas('resident_otp_hash');
        Http::assertSentCount($captchaEnabled ? 1 : 0);
        $resident = Residents::where('email', 'new@example.test')->firstOrFail();
        $this->assertFalse($resident->valid_id_verified);
        $this->assertFalse($resident->phone_verified);
        $this->assertFalse($resident->is_pwd);
        Storage::disk('local')->assertExists($resident->valid_id);
        $this->assertGuest();
    }

    public function test_registration_accepts_the_eighteenth_birthday(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 16)->startOfDay());
        Storage::fake('local');
        config(['supabase_storage.url' => '', 'supabase_storage.secret_key' => '', 'supabase_storage.required' => false]);
        $this->captchaSettings(false);
        $this->mock(OtpSmsService::class, fn ($m) => $m->shouldReceive('sendOtp')->once()->andReturn(true));
        $data = $this->registrationData();
        $data['birthdate'] = '2008-11-16';
        $this->post('/register', $data)->assertSessionHasNoErrors()->assertRedirect(route('otp.form'));
        $this->assertDatabaseHas('residents', ['email' => 'new@example.test']);
    }

    public function test_registration_rejects_underage_or_overlong_profile_data_before_saving(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 16)->startOfDay());
        $this->captchaSettings(false);
        $this->mock(OtpSmsService::class, fn ($m) => $m->shouldNotReceive('sendOtp'));
        $data = $this->registrationData();
        $data['birthdate'] = '2008-11-17';
        $data['address'] = str_repeat('a', 256);
        $this->post('/register', $data)->assertSessionHasErrors(['birthdate', 'address']);
        $this->assertDatabaseCount('residents', 0);
    }

    public function test_incomplete_registration_does_not_create_an_account(): void
    {
        $this->post('/register', ['firstname' => 'Test', 'email' => 'new@example.test'])->assertSessionHasErrors(['valid_id', 'password']);
        $this->assertDatabaseCount('residents', 0);
    }

    public static function invalidCaptchas(): array
    {
        return ['missing token' => [null, 200], 'rejected token' => ['invalid', 200], 'provider unavailable' => ['invalid', 503]];
    }

    #[DataProvider('invalidCaptchas')]
    public function test_enabled_captcha_blocks_unverified_registration(?string $token, int $status): void
    {
        $this->captchaSettings(true);
        Http::fake(['www.google.com/recaptcha/api/siteverify' => Http::response(['success' => false], $status)]);
        $this->mock(OtpSmsService::class, fn ($mock) => $mock->shouldNotReceive('sendOtp'));
        $data = $this->registrationData();
        if ($token !== null) {
            $data['g-recaptcha-response'] = $token;
        }
        $this->post('/register', $data)->assertSessionHasErrors('g-recaptcha-response');
        $this->assertDatabaseCount('residents', 0);
        $this->assertGuest();
    }
}
