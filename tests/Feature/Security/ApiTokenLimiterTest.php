<?php

namespace Tests\Feature\Security;

use App\Models\Organization\Organization;
use App\Models\Organization\Team;
use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Support\AssertsAudits;
use Tests\TestCase;

class ApiTokenLimiterTest extends TestCase
{
    use AssertsAudits;
    use RefreshDatabase;

    private const URL = '/api/auth/profile';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $org = Organization::factory()->create(['status' => 'active']);
        $team = Team::factory()->create(['organization_id' => $org->id]);
        $this->user = User::factory()->create(['organization_id' => $org->id, 'current_team_id' => $team->id]);
    }

    private function hit(string $bearer, string $ip = '10.0.0.1')
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$bearer])
            ->withServerVariables(['REMOTE_ADDR' => $ip])
            ->getJson(self::URL);
    }

    public function test_random_bearer_strings_share_the_ip_bucket(): void
    {
        for ($i = 0; $i < 180; $i++) {
            $this->hit('random-'.$i)->assertStatus(401);
        }
        $this->hit('random-final')->assertStatus(429);
        // A different IP is unaffected.
        $this->hit('random-other', '10.0.0.2')->assertStatus(401);
    }

    public function test_malformed_id_bearers_are_401_and_share_the_ip_bucket(): void
    {
        // A non-numeric or bigint-overflowing id before "|" used to throw in Postgres
        // (500) before the limiter counted the request.
        $this->hit('abc|def')->assertStatus(401);
        $this->hit('99999999999999999999999|def')->assertStatus(401);
        for ($i = 2; $i < 180; $i++) {
            $this->hit("x{$i}|y")->assertStatus(401);
        }
        $this->hit('abc|final')->assertStatus(429);
    }

    public function test_deleted_token_in_id_secret_format_falls_back_to_ip_bucket(): void
    {
        $plain = $this->user->createToken('phone')->plainTextToken;
        $this->user->tokens()->delete();

        for ($i = 0; $i < 180; $i++) {
            $this->hit($i % 2 ? $plain : 'random-'.$i)->assertStatus(401);
        }
        $this->hit($plain)->assertStatus(429);
    }

    public function test_valid_tokens_on_one_ip_get_separate_buckets(): void
    {
        $a = $this->user->createToken('a')->plainTextToken;
        $b = $this->user->createToken('b')->plainTextToken;

        for ($i = 0; $i < 180; $i++) {
            $this->hit($a)->assertOk();
        }
        $this->hit($a)->assertStatus(429);
        $this->hit($b)->assertOk();
    }

    public function test_idle_token_is_rejected_audited_and_deleted_once(): void
    {
        config(['sanctum.idle_expiration_days' => 30]);
        $plain = $this->user->createToken('old')->plainTextToken;
        $token = PersonalAccessToken::findToken($plain);
        $token->forceFill(['last_used_at' => now()->subDays(31)])->save();

        $this->hit($plain)->assertStatus(401);
        $this->assertAudited('auth.token_expired', $this->user, ['token_id' => $token->id]);
        $this->assertNull(PersonalAccessToken::find($token->id));

        $this->hit($plain)->assertStatus(401);
        $this->assertSame(1, \App\Models\User\UserActivityLog::where('action', 'auth.token_expired')->count());
    }

    public function test_never_used_token_idles_from_creation(): void
    {
        config(['sanctum.idle_expiration_days' => 30]);
        $plain = $this->user->createToken('old')->plainTextToken;
        PersonalAccessToken::findToken($plain)->forceFill(['created_at' => now()->subDays(40), 'last_used_at' => null])->save();

        $this->hit($plain)->assertStatus(401);
    }

    public function test_recently_used_token_works_and_refreshes_last_used(): void
    {
        config(['sanctum.idle_expiration_days' => 30]);
        $plain = $this->user->createToken('ok')->plainTextToken;
        $token = PersonalAccessToken::findToken($plain);
        $token->forceFill(['last_used_at' => now()->subDays(29)])->save();

        $this->hit($plain)->assertOk();
        $this->assertTrue($token->fresh()->last_used_at->gt(now()->subMinute()));
    }

    public function test_zero_disables_idle_expiry(): void
    {
        config(['sanctum.idle_expiration_days' => 0]);
        $plain = $this->user->createToken('old')->plainTextToken;
        PersonalAccessToken::findToken($plain)->forceFill(['last_used_at' => now()->subDays(400)])->save();

        $this->hit($plain)->assertOk();
    }
}
