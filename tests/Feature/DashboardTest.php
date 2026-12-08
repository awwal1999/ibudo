<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_the_login_page()
    {
        $response = $this->get(route('dashboard'));
        $response->assertRedirect(route('login'));
    }

    public function test_authenticated_users_can_visit_the_dashboard()
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $response = $this->get(route('dashboard'));
        $response->assertOk();
    }

    public function test_guests_cannot_reach_phone_verification_notice_or_active_role_update(): void
    {
        $this->get(route('phone.verification.notice'))->assertRedirect(route('login'));
        $this->put(route('active-role.update'), ['role' => 'landlord'])->assertRedirect(route('login'));
    }

    public function test_phone_unverified_users_are_redirected_to_notice(): void
    {
        $user = User::factory()->unverifiedPhone()->create();

        $this->actingAs($user)->get(route('security.edit'))
            ->assertRedirect(route('phone.verification.notice'));
        $this->actingAs($user)->put(route('active-role.update'), ['role' => 'landlord'])
            ->assertRedirect(route('phone.verification.notice'));
    }

    public function test_roleless_user_gets_the_empty_state_dashboard(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page->component('dashboard')->where('nav', null));
    }
}
