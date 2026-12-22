<?php

namespace Tests\Feature\Organization;

use App\Models\Organization\Organization;
use App\Models\Organization\OrganizationInvitation;
use App\Models\Organization\Team;
use App\Models\User\Role;
use App\Models\User\User;
use App\Models\User\UserActivityLog;
use App\Notifications\UserInvitationNotification;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Support\AssertsAudits;
use Tests\Support\SeedsRoleUsers;
use Tests\TestCase;

/**
 * Real seeded roles, real policies (no Gate::before): who may invite whom, and what acceptance produces.
 */
class InvitationControllerTest extends TestCase
{
    use AssertsAudits;
    use RefreshDatabase;
    use SeedsRoleUsers;

    private Organization $org;

    private Team $team;

    private Organization $otherOrg;

    /** @var array<string, User> */
    private array $users;

    private const PASSWORD = 'Str0ng!Passw0rd#2026';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);
        Notification::fake();
        $this->seedSystemRoles();
        [$this->org, $this->team] = $this->makeOrgWithTeam();
        [$this->otherOrg] = $this->makeOrgWithTeam();
        $this->users = $this->makeUsersForEveryRole($this->org, $this->team);
    }

    private function roleId(string $slug): int
    {
        return Role::where('slug', $slug)->whereNull('organization_id')->value('id');
    }

    private function invite(User $as, string $email, array $roleIds)
    {
        return $this->actingAs($as)->post(route('organization.invitations.store'), ['email' => $email, 'roles' => $roleIds]);
    }

    private function makeInvitation(array $attrs = []): OrganizationInvitation
    {
        return OrganizationInvitation::create(array_merge([
            'organization_id' => $this->org->id,
            'invited_by_user_id' => $this->users['organization_owner']->id,
            'email' => 'newhire@example.test',
            'roles' => [$this->roleId('lister')],
        ], $attrs));
    }

    // ------------------------------------------------------------------ who can invite

    public function test_only_roles_that_can_create_users_may_invite(): void
    {
        $allowed = ['super_admin', 'organization_owner', 'admin', 'manager'];
        $i = 0;
        foreach ($this->users as $slug => $user) {
            $i++;
            $response = $this->invite($user, "invitee{$i}@example.test", [$this->roleId('employee')]);

            if (in_array($slug, $allowed, true)) {
                $response->assertSessionHasNoErrors();
                $this->assertDatabaseHas('organization_invitations', ['email' => "invitee{$i}@example.test", 'organization_id' => $this->org->id]);
            } else {
                $response->assertForbidden();
                $this->assertDatabaseMissing('organization_invitations', ['email' => "invitee{$i}@example.test"]);
            }
        }
    }

    public function test_user_without_any_role_cannot_invite(): void
    {
        $nobody = User::factory()->create(['organization_id' => $this->org->id, 'current_team_id' => $this->team->id, 'is_active' => true]);
        \App\Models\System\OnboardingProgress::create([
            'user_id' => $nobody->id, 'organization_id' => $this->org->id, 'started_at' => now()->subHour(),
            'completed_at' => now(), 'current_step' => 'completed', 'steps_completed' => ['welcome'],
        ]);

        $this->invite($nobody, 'x@example.test', [$this->roleId('employee')])->assertForbidden();
        $this->assertSame(0, OrganizationInvitation::count());
    }

    public function test_sending_an_invitation_creates_it_in_the_inviters_org_and_audits(): void
    {
        $owner = $this->users['organization_owner'];
        $roleId = $this->roleId('buyer');

        $this->invite($owner, 'buyer@example.test', [$roleId])->assertSessionHasNoErrors();

        $invitation = OrganizationInvitation::where('email', 'buyer@example.test')->firstOrFail();
        $this->assertSame($this->org->id, $invitation->organization_id);
        $this->assertSame($owner->id, $invitation->invited_by_user_id);
        $this->assertSame([$roleId], $invitation->roles);
        Notification::assertSentOnDemand(UserInvitationNotification::class);
        $this->assertAudited('user.invited', $owner, ['invited_email' => 'buyer@example.test', 'roles' => [$roleId]]);
    }

    public function test_listing_invitations_requires_user_create_rights(): void
    {
        $this->actingAs($this->users['employee'])->get(route('organization.invitations.index'))->assertForbidden();
        $this->actingAs($this->users['organization_owner'])->get(route('organization.invitations.index'))->assertOk();
    }

    // ------------------------------------------------------------------ privilege escalation

    public function test_manager_cannot_invite_admin_owner_or_super_admin(): void
    {
        foreach (['admin', 'organization_owner', 'super_admin'] as $slug) {
            $this->invite($this->users['manager'], "{$slug}@example.test", [$this->roleId($slug)])
                ->assertSessionHasErrors('roles');
            $this->assertDatabaseMissing('organization_invitations', ['email' => "{$slug}@example.test"]);
        }
        Notification::assertNothingSent();
        $this->assertNotAudited('user.invited');
    }

    public function test_admin_cannot_invite_an_owner_or_super_admin(): void
    {
        foreach (['organization_owner', 'super_admin'] as $slug) {
            $this->invite($this->users['admin'], "{$slug}@example.test", [$this->roleId($slug)])
                ->assertSessionHasErrors('roles');
        }
        $this->assertSame(0, OrganizationInvitation::count());
    }

    public function test_nobody_but_a_super_admin_can_invite_a_super_admin(): void
    {
        $this->invite($this->users['organization_owner'], 'sa@example.test', [$this->roleId('super_admin')])
            ->assertSessionHasErrors('roles');
        $this->assertSame(0, OrganizationInvitation::count());

        $this->invite($this->users['super_admin'], 'sa@example.test', [$this->roleId('super_admin')])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('organization_invitations', ['email' => 'sa@example.test']);
    }

    public function test_a_mixed_role_list_is_rejected_when_any_role_is_too_high(): void
    {
        $this->invite($this->users['manager'], 'mix@example.test', [$this->roleId('buyer'), $this->roleId('admin')])
            ->assertSessionHasErrors('roles');
        $this->assertDatabaseMissing('organization_invitations', ['email' => 'mix@example.test']);
    }

    public function test_roles_at_or_below_the_inviters_level_are_allowed(): void
    {
        $this->invite($this->users['manager'], 'peer@example.test', [$this->roleId('manager')])->assertSessionHasNoErrors();
        $this->invite($this->users['manager'], 'lower@example.test', [$this->roleId('lister')])->assertSessionHasNoErrors();
        $this->invite($this->users['admin'], 'adm@example.test', [$this->roleId('admin')])->assertSessionHasNoErrors();
        $this->invite($this->users['organization_owner'], 'own@example.test', [$this->roleId('admin')])->assertSessionHasNoErrors();
        $this->assertSame(4, OrganizationInvitation::count());
    }

    public function test_roles_of_another_org_and_inactive_roles_cannot_be_granted(): void
    {
        $foreign = Role::factory()->create(['organization_id' => $this->otherOrg->id, 'slug' => 'foreign_custom', 'level' => 10, 'is_active' => true]);
        $own = Role::factory()->create(['organization_id' => $this->org->id, 'slug' => 'own_custom', 'level' => 10, 'is_active' => true]);
        $inactive = Role::factory()->create(['organization_id' => $this->org->id, 'slug' => 'retired_custom', 'level' => 10, 'is_active' => false]);
        $owner = $this->users['organization_owner'];

        $this->invite($owner, 'foreign@example.test', [$foreign->id])->assertSessionHasErrors('roles');
        $this->invite($owner, 'inactive@example.test', [$inactive->id])->assertSessionHasErrors('roles');
        $this->invite($owner, 'own@example.test', [$own->id])->assertSessionHasNoErrors();

        $this->assertSame(['own@example.test'], OrganizationInvitation::pluck('email')->all());
    }

    public function test_bulk_invitations_apply_the_same_role_ceiling(): void
    {
        $this->actingAs($this->users['manager'])->post(route('organization.invitations.bulk'), [
            'emails' => ['a@example.test', 'b@example.test'],
            'roles' => [$this->roleId('organization_owner')],
        ])->assertSessionHasErrors('roles');
        $this->assertSame(0, OrganizationInvitation::count());

        $this->actingAs($this->users['employee'])->post(route('organization.invitations.bulk'), [
            'emails' => ['a@example.test'],
            'roles' => [$this->roleId('employee')],
        ])->assertForbidden();

        $this->actingAs($this->users['manager'])->post(route('organization.invitations.bulk'), [
            'emails' => ['a@example.test', 'b@example.test'],
            'roles' => [$this->roleId('buyer')],
        ])->assertSessionHasNoErrors();
        $this->assertSame(2, OrganizationInvitation::count());
    }

    // ------------------------------------------------------------------ accept flow

    public function test_accepting_creates_the_user_in_the_invitations_org_with_the_invited_roles(): void
    {
        $roleIds = [$this->roleId('lister'), $this->roleId('buyer')];
        $invitation = $this->makeInvitation(['roles' => $roleIds]);

        $this->post(route('invitations.accept.store', $invitation->token), [
            'name' => 'New Hire',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
            'terms' => true,
        ])->assertSessionHasNoErrors()->assertRedirect(route('onboarding.index'));

        $user = User::where('email', 'newhire@example.test')->firstOrFail();
        $this->assertSame($this->org->id, $user->organization_id);
        $this->assertEqualsCanonicalizing($roleIds, $user->roles()->wherePivot('organization_id', $this->org->id)->pluck('roles.id')->all());
        $this->assertTrue($user->hasRole('lister'));
        $this->assertFalse($user->hasRole('organization_owner'));
        $this->assertNotNull($invitation->fresh()->accepted_at);
        $this->assertAuthenticatedAs($user);
        $this->assertAudited('user.invitation.accepted', $user, ['invited_email' => 'newhire@example.test', 'created_user_id' => $user->id]);
        $this->assertSame($this->org->id, UserActivityLog::where('action', 'user.invitation.accepted')->value('organization_id'));
    }

    public function test_an_expired_token_is_rejected(): void
    {
        $invitation = $this->makeInvitation(['expires_at' => now()->subMinute()]);

        $this->post(route('invitations.accept.store', $invitation->token), [
            'name' => 'Late', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD, 'terms' => true,
        ])->assertSessionHasErrors('error');

        $this->assertDatabaseMissing('users', ['email' => 'newhire@example.test']);
        $this->assertNull($invitation->fresh()->accepted_at);
        $this->assertGuest();

        $this->get(route('invitations.accept', $invitation->token))
            ->assertInertia(fn ($page) => $page->component('Invitations/Expired')->where('reason', 'expired'));
    }

    public function test_a_used_token_cannot_be_accepted_twice(): void
    {
        $invitation = $this->makeInvitation(['accepted_at' => now()->subDay()]);

        $this->post(route('invitations.accept.store', $invitation->token), [
            'name' => 'Twice', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD, 'terms' => true,
        ])->assertSessionHasErrors('error');

        $this->assertDatabaseMissing('users', ['email' => 'newhire@example.test']);

        $this->get(route('invitations.accept', $invitation->token))
            ->assertInertia(fn ($page) => $page->component('Invitations/Expired')->where('reason', 'accepted'));
    }

    public function test_an_unknown_token_is_rejected(): void
    {
        $this->post(route('invitations.accept.store', 'not-a-real-token'), [
            'name' => 'Nobody', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD, 'terms' => true,
        ])->assertSessionHasErrors('error');
        $this->assertDatabaseMissing('users', ['name' => 'Nobody']);

        $this->get(route('invitations.accept', 'not-a-real-token'))
            ->assertInertia(fn ($page) => $page->component('Invitations/Expired')->where('reason', 'invalid'));
    }

    // ------------------------------------------------------------------ cancel / resend

    public function test_cancel_deletes_the_invitation_and_audits(): void
    {
        $invitation = $this->makeInvitation();
        $admin = $this->users['admin'];

        $this->actingAs($admin)->delete(route('organization.invitations.destroy', $invitation))->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('organization_invitations', ['id' => $invitation->id]);
        $this->assertAudited('user.invitation.cancelled', $admin, ['invited_email' => 'newhire@example.test']);
    }

    public function test_another_orgs_invitation_cannot_be_cancelled_or_resent(): void
    {
        $invitation = $this->makeInvitation();
        $foreignOwner = $this->makeRoleUser('organization_owner', $this->otherOrg);

        $this->actingAs($foreignOwner)->delete(route('organization.invitations.destroy', $invitation))->assertForbidden();
        $this->actingAs($foreignOwner)->post(route('organization.invitations.resend', $invitation))->assertForbidden();

        $this->assertDatabaseHas('organization_invitations', ['id' => $invitation->id]);
        Notification::assertNothingSent();
        $this->assertNotAudited('user.invitation.cancelled');
        $this->assertNotAudited('user.invitation.resent');
    }

    public function test_roles_without_user_create_rights_cannot_cancel_or_resend_even_in_their_own_org(): void
    {
        $invitation = $this->makeInvitation();

        $this->actingAs($this->users['employee'])->delete(route('organization.invitations.destroy', $invitation))->assertForbidden();
        $this->actingAs($this->users['lister'])->post(route('organization.invitations.resend', $invitation))->assertForbidden();

        $this->assertDatabaseHas('organization_invitations', ['id' => $invitation->id]);
        Notification::assertNothingSent();
    }

    public function test_resend_notifies_extends_an_expired_invitation_and_audits(): void
    {
        $invitation = $this->makeInvitation(['expires_at' => now()->subDay()]);
        $owner = $this->users['organization_owner'];

        $this->actingAs($owner)->post(route('organization.invitations.resend', $invitation))->assertSessionHasNoErrors();

        Notification::assertSentOnDemand(UserInvitationNotification::class);
        $this->assertTrue($invitation->fresh()->expires_at->isFuture());
        $this->assertAudited('user.invitation.resent', $owner, ['invited_email' => 'newhire@example.test']);
    }

    public function test_an_accepted_invitation_cannot_be_resent(): void
    {
        $invitation = $this->makeInvitation(['accepted_at' => now()]);

        $this->actingAs($this->users['organization_owner'])
            ->post(route('organization.invitations.resend', $invitation))
            ->assertSessionHasErrors('error');

        Notification::assertNothingSent();
        $this->assertNotAudited('user.invitation.resent');
    }

    // ------------------------------------------------------------------ acceptance re-checks

    private function acceptPayload(): array
    {
        return ['name' => 'New Hire', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD, 'terms' => true];
    }

    public function test_acceptance_drops_roles_the_inviter_can_no_longer_grant(): void
    {
        $inviter = $this->makeRoleUser('manager', $this->org, $this->team);
        $invitation = $this->makeInvitation([
            'invited_by_user_id' => $inviter->id,
            'roles' => [$this->roleId('manager'), $this->roleId('lister')],
        ]);

        // the inviter is demoted after sending the invitation
        $inviter->roles()->detach();
        $inviter->roles()->attach($this->roleId('employee'), ['organization_id' => $this->org->id, 'team_id' => null]);

        $this->post(route('invitations.accept.store', $invitation->token), $this->acceptPayload())->assertSessionHasNoErrors();

        $user = User::where('email', 'newhire@example.test')->firstOrFail();
        $this->assertFalse($user->hasRole('manager'));
        $this->assertFalse($user->hasRole('lister'));
        $row = $this->assertAudited('user.invitation.roles_dropped', null, ['dropped_role_ids' => [$this->roleId('manager'), $this->roleId('lister')]]);
        $this->assertSame('security', $row->category);
    }

    public function test_acceptance_keeps_roles_the_inviter_can_still_grant(): void
    {
        $invitation = $this->makeInvitation(['invited_by_user_id' => $this->users['admin']->id, 'roles' => [$this->roleId('manager')]]);

        $this->post(route('invitations.accept.store', $invitation->token), $this->acceptPayload())->assertSessionHasNoErrors();

        $this->assertTrue(User::where('email', 'newhire@example.test')->firstOrFail()->hasRole('manager'));
    }

    public function test_acceptance_grants_nothing_when_the_inviter_was_deleted(): void
    {
        $inviter = $this->makeRoleUser('admin', $this->org, $this->team);
        $invitation = $this->makeInvitation(['invited_by_user_id' => $inviter->id, 'roles' => [$this->roleId('manager')]]);
        $inviter->delete();

        $this->post(route('invitations.accept.store', $invitation->token), $this->acceptPayload())->assertSessionHasNoErrors();

        $this->assertFalse(User::where('email', 'newhire@example.test')->firstOrFail()->hasRole('manager'));
    }

    public function test_existing_user_acceptance_also_drops_roles_the_inviter_can_no_longer_grant(): void
    {
        $inviter = $this->makeRoleUser('manager', $this->org, $this->team);
        $existing = $this->makeRoleUser('employee', $this->otherOrg, null, ['email' => 'newhire@example.test', 'password' => bcrypt(self::PASSWORD)]);
        $invitation = $this->makeInvitation(['invited_by_user_id' => $inviter->id, 'roles' => [$this->roleId('manager')]]);
        $inviter->roles()->detach();
        $inviter->roles()->attach($this->roleId('employee'), ['organization_id' => $this->org->id, 'team_id' => null]);

        $this->post(route('invitations.accept.store', $invitation->token), ['password' => self::PASSWORD])->assertSessionHasNoErrors();

        $existing = $existing->fresh();
        $this->assertSame($this->org->id, $existing->organization_id);
        $this->assertFalse($existing->hasRole('manager'));
    }

    public function test_existing_user_acceptance_leaves_teams_of_the_previous_org(): void
    {
        $inviter = $this->makeRoleUser('manager', $this->org, $this->team);
        $existing = $this->makeRoleUser('employee', $this->otherOrg, null, ['email' => 'newhire@example.test', 'password' => bcrypt(self::PASSWORD)]);
        $oldTeam = Team::factory()->create(['organization_id' => $this->otherOrg->id]);
        $oldTeam->users()->attach($existing->id, ['role' => 'editor']);
        $oldTeam->addUser($existing, Role::findOrFail($this->roleId('employee')));
        $invitation = $this->makeInvitation(['invited_by_user_id' => $inviter->id, 'roles' => [$this->roleId('employee')]]);

        $this->post(route('invitations.accept.store', $invitation->token), ['password' => self::PASSWORD])->assertSessionHasNoErrors();

        $existing = $existing->fresh();
        $this->assertSame($this->org->id, $existing->organization_id);
        $this->assertFalse($existing->teams()->whereKey($oldTeam->id)->exists());
        $this->assertFalse($existing->isMemberOfTeam($oldTeam));
        $this->assertSame($this->org->id, $existing->currentTeam->organization_id);
    }

    public function test_the_last_active_owner_of_an_org_cannot_be_pulled_into_another_org(): void
    {
        $owner = $this->makeRoleUser('organization_owner', $this->otherOrg, null, ['email' => 'newhire@example.test', 'password' => bcrypt(self::PASSWORD)]);
        $invitation = $this->makeInvitation();

        $this->post(route('invitations.accept.store', $invitation->token), ['password' => self::PASSWORD])->assertSessionHasErrors();

        $this->assertSame($this->otherOrg->id, $owner->fresh()->organization_id);
        $this->assertNull($invitation->fresh()->accepted_at);
    }

    public function test_an_owner_may_join_another_org_when_another_active_owner_remains(): void
    {
        $this->makeRoleUser('organization_owner', $this->otherOrg);
        $owner = $this->makeRoleUser('organization_owner', $this->otherOrg, null, ['email' => 'newhire@example.test', 'password' => bcrypt(self::PASSWORD)]);
        $invitation = $this->makeInvitation();

        $this->post(route('invitations.accept.store', $invitation->token), ['password' => self::PASSWORD])->assertSessionHasNoErrors();

        $this->assertSame($this->org->id, $owner->fresh()->organization_id);
    }
}
