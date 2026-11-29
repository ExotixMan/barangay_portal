<?php

namespace Tests\Feature\Auth;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\Residents;
use App\Services\AdminSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_screen_can_be_rendered(): void
    {
        $this->get('/login')->assertOk();
    }

    public function test_admin_otp_screen_shows_the_masked_sms_destination(): void
    {
        $this->partialMock(AdminSettingsService::class, fn ($mock) => $mock
            ->shouldReceive('get')->with('security.login_otp_enabled', 'false')->andReturn(true));
        $role = AdminRole::create(['name' => 'staff']);
        $admin = AdminUser::create([
            'first_name' => 'Test',
            'last_name' => 'Administrator',
            'email' => 'admin@example.test',
            'username' => 'test_admin',
            'password' => bcrypt('Password123!'),
            'contact_number' => '0912 345 6789',
            'status' => 'active',
            'role_id' => $role->id,
        ]);

        $smsEndpoint = 'https://api.semaphore.co/api/v4/messages';
        Http::preventStrayRequests();
        Http::fake([$smsEndpoint => Http::response()]);

        $this->post('/login', ['login' => $admin->username, 'password' => 'Password123!'])
            ->assertRedirect(route('otp.form'));
        Http::assertSent(fn ($request) => $request->url() === $smsEndpoint && $request['number'] === '639123456789');
        $this->get(route('otp.form'))->assertOk()
            ->assertSee('******6789')->assertDontSee('ad****@example.test')->assertDontSee($admin->contact_number);
    }

    public function test_verified_residents_can_login_with_username_and_password(): void
    {
        $resident = Residents::factory()->create();
        $this->post('/login', ['login' => $resident->username, 'password' => 'Password123!'])
            ->assertSessionHasNoErrors()->assertRedirect(route('barangay_system.index'));
        $this->assertAuthenticatedAs($resident);
    }

    public function test_wrong_password_is_rejected(): void
    {
        $resident = Residents::factory()->create();
        $this->post('/login', ['login' => $resident->email, 'password' => 'wrong-password'])
            ->assertSessionHasErrors('login');
        $this->assertGuest();
    }

    public function test_residents_waiting_for_id_approval_cannot_login(): void
    {
        $resident = Residents::factory()->create(['valid_id_verified' => false, 'valid_id_status' => 'for_verification']);
        $this->post('/login', ['login' => $resident->email, 'password' => 'Password123!'])->assertSessionHasErrors('login');
        $this->assertGuest();
    }

    public function test_residents_can_logout(): void
    {
        $resident = Residents::factory()->create();
        $this->actingAs($resident)->post(route('logout.res'))->assertRedirect('/login');
        $this->assertGuest();
    }
}
