<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SingleCashierLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['session.driver' => 'database']);
        $this->withoutVite();
        Role::findOrCreate('cashier', 'web');
        Role::findOrCreate('front_desk', 'web');
        Role::findOrCreate('owner', 'web');
    }

    public function test_cashier_login_records_an_active_session(): void
    {
        $first = User::factory()->create(['password' => 'password'])->assignRole('cashier');

        $this->post(route('login.submit'), ['email' => $first->email, 'password' => 'password'])->assertRedirect(route('dashboard'));
        $this->assertDatabaseHas('sessions', ['user_id' => $first->id]);
    }

    public function test_second_cashier_is_refused_while_first_cashier_session_is_active(): void
    {
        $first = User::factory()->create()->assignRole('cashier');
        $second = User::factory()->create(['password' => 'password'])->assignRole('front_desk');
        DB::table('sessions')->insert([
            'id' => 'active-cashier',
            'user_id' => $first->id,
            'payload' => base64_encode('{}'),
            'last_activity' => now()->addMinutes(5)->timestamp,
        ]);
        $this->post(route('login.submit'), ['email' => $second->email, 'password' => 'password'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertDatabaseMissing('sessions', ['user_id' => $second->id]);
    }

    public function test_expired_cashier_session_does_not_block_sign_in(): void
    {
        $first = User::factory()->create()->assignRole('cashier');
        $second = User::factory()->create(['password' => 'password'])->assignRole('cashier');
        DB::table('sessions')->insert([
            'id' => 'expired-cashier',
            'user_id' => $first->id,
            'payload' => base64_encode('{}'),
            'last_activity' => now()->subMinutes((int) config('session.lifetime') + 1)->timestamp,
        ]);

        $this->post(route('login.submit'), ['email' => $second->email, 'password' => 'password'])
            ->assertRedirect(route('dashboard'));
        $this->assertDatabaseHas('sessions', ['user_id' => $second->id]);
    }

    public function test_cashier_sign_out_releases_the_next_cashier(): void
    {
        $first = User::factory()->create(['password' => 'password'])->assignRole('cashier');
        $second = User::factory()->create(['password' => 'password'])->assignRole('cashier');

        $this->post(route('login.submit'), ['email' => $first->email, 'password' => 'password'])
            ->assertRedirect(route('dashboard'));
        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->assertDatabaseMissing('sessions', ['user_id' => $first->id]);

        $this->post(route('login.submit'), ['email' => $second->email, 'password' => 'password'])
            ->assertRedirect(route('dashboard'));
        $this->assertDatabaseHas('sessions', ['user_id' => $second->id]);
    }

    public function test_owner_can_sign_in_while_cashier_is_active(): void
    {
        $cashier = User::factory()->create()->assignRole('cashier');
        $owner = User::factory()->create(['password' => 'password'])->assignRole('owner');
        DB::table('sessions')->insert([
            'id' => 'active-cashier',
            'user_id' => $cashier->id,
            'payload' => base64_encode('{}'),
            'last_activity' => now()->timestamp,
        ]);

        $this->post(route('login.submit'), ['email' => $owner->email, 'password' => 'password'])
            ->assertRedirect(route('dashboard'));
    }
}
