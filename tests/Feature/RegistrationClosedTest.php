<?php

namespace Tests\Feature;

use App\Models\User\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Public sign-up is off unless REGISTRATION_ENABLED=true; accounts are created by invitation.
 */
class RegistrationClosedTest extends TestCase
{
    use RefreshDatabase;

    public function test_web_and_api_registration_are_closed_by_default(): void
    {
        $this->withoutMiddleware(ValidateCsrfToken::class);

        $this->get('/register')->assertNotFound();
        $this->post('/register', [
            'name' => 'Stranger',
            'organization_name' => 'Stranger Co',
            'email' => 'stranger@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'terms' => true,
        ])->assertNotFound();
        $this->postJson('/api/auth/register', [
            'name' => 'Stranger',
            'email' => 'stranger2@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertNotFound();

        $this->assertDatabaseMissing('users', ['email' => 'stranger@example.com']);
        $this->assertDatabaseMissing('users', ['email' => 'stranger2@example.com']);
    }

    public function test_login_page_still_renders_without_the_register_route(): void
    {
        $this->get('/login')->assertOk();
    }

    public function test_existing_users_can_still_log_in(): void
    {
        $this->withoutMiddleware(ValidateCsrfToken::class);
        $organization = \App\Models\Organization\Organization::factory()->create(['status' => 'active']);
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'email' => 'member@example.com',
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);

        $this->post('/login', ['email' => 'member@example.com', 'password' => 'password']);

        $this->assertAuthenticatedAs($user);
    }
}
