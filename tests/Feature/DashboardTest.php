<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_the_login_page()
    {
        $response = $this->get('/dashboard');
        $response->assertRedirect('/login');
    }

    public function test_authenticated_users_can_visit_the_dashboard()
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        // The dashboard is the Generate page.
        $this->get('/dashboard')->assertRedirect('/generations');

        \Illuminate\Support\Facades\Http::fake(['*/v1/pricing' => \Illuminate\Support\Facades\Http::response([
            'rates' => [], 'tokens' => [],
        ])]);
        $this->get('/generations')->assertOk();
    }
}
