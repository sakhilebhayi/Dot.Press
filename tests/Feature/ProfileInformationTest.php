<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * EA-1 S-01: the email address finds people for sharing, invitations and the central sign-in, so it only changes here
 * where this app owns it, and a changed address is never counted as verified.
 */
class ProfileInformationTest extends TestCase
{
    use RefreshDatabase;

    private const UUID = '0d6f4f8e-1c55-4b8e-9a37-2d1f3c4b5a60';

    public function test_profile_information_can_be_updated_and_a_local_email_change_is_lower_cased_and_unverified(): void
    {
        config(['dotsso.enabled' => false]);
        $this->actingAs($user = User::factory()->create());

        $this->put('/user/profile-information', [
            'name' => 'Test Name',
            'email' => '  Test@Example.COM ',
        ])->assertSessionHasNoErrors();

        $user->refresh();
        $this->assertEquals('Test Name', $user->name);
        $this->assertEquals('test@example.com', $user->email);
        $this->assertNull($user->email_verified_at);
    }

    public function test_keeping_the_same_address_keeps_it_verified(): void
    {
        config(['dotsso.enabled' => false]);
        $this->actingAs($user = User::factory()->create(['email' => 'same@example.test']));

        $this->put('/user/profile-information', ['name' => 'New Name', 'email' => 'Same@Example.test'])->assertSessionHasNoErrors();

        $this->assertSame('New Name', $user->fresh()->name);
        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    public function test_an_address_another_account_holds_in_any_letter_case_is_refused(): void
    {
        config(['dotsso.enabled' => false]);
        User::factory()->create(['email' => 'alice@victim.test']);
        $this->actingAs($user = User::factory()->create(['email' => 'mallory@example.test']));

        $this->put('/user/profile-information', ['name' => 'Alice Smith', 'email' => 'Alice@Victim.test'])
            ->assertSessionHasErrorsIn('updateProfileInformation', 'email');

        $this->assertSame('mallory@example.test', $user->fresh()->email);
    }

    public function test_email_cannot_be_changed_locally_when_linked_to_infodot(): void
    {
        config(['dotsso.enabled' => false]);
        $user = User::factory()->create(['email' => 'mallory@example.test', 'name' => 'Mallory']);
        $user->forceFill(['infodot_user_uuid' => self::UUID])->save();
        $this->actingAs($user);

        $this->put('/user/profile-information', ['name' => 'Alice Smith', 'email' => 'alice@victim.test'])
            ->assertSessionHasErrorsIn('updateProfileInformation', 'email');

        $user->refresh();
        $this->assertSame('mallory@example.test', $user->email);
        $this->assertSame('Mallory', $user->name, 'a refused request changes nothing');
        $this->assertNotNull($user->email_verified_at);
        $this->assertStringContainsString('managed by InfoDot', session('errors')->getBag('updateProfileInformation')->first('email'));
    }

    public function test_email_cannot_be_changed_locally_while_central_sign_in_is_on_even_for_an_unlinked_account(): void
    {
        config(['dotsso.enabled' => true]);
        $this->actingAs($user = User::factory()->create(['email' => 'mallory@example.test']));

        $this->put('/user/profile-information', ['name' => 'Alice Smith', 'email' => 'alice@victim.test'])
            ->assertSessionHasErrorsIn('updateProfileInformation', 'email');

        $this->assertSame('mallory@example.test', $user->fresh()->email);
    }

    public function test_a_managed_account_can_still_change_its_name(): void
    {
        config(['dotsso.enabled' => false]);
        $user = User::factory()->create(['email' => 'linked@example.test']);
        $user->forceFill(['infodot_user_uuid' => self::UUID])->save();
        $this->actingAs($user);

        $this->put('/user/profile-information', ['name' => 'Renamed', 'email' => 'linked@example.test'])->assertSessionHasNoErrors();
        $this->put('/user/profile-information', ['name' => 'Renamed Again'])->assertSessionHasNoErrors();

        $this->assertSame('Renamed Again', $user->fresh()->name);
        $this->assertSame('linked@example.test', $user->fresh()->email);
    }

    public function test_the_profile_page_says_whether_infodot_manages_the_address(): void
    {
        config(['dotsso.enabled' => false]);
        $local = User::factory()->withPersonalTeam()->create();
        $linked = User::factory()->withPersonalTeam()->create();
        $linked->forceFill(['infodot_user_uuid' => self::UUID])->save();

        $this->actingAs($local)->get('/user/profile')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Profile/Show')->where('emailManagedByInfoDot', false));
        $this->actingAs($linked)->get('/user/profile')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Profile/Show')->where('emailManagedByInfoDot', true));
    }
}
