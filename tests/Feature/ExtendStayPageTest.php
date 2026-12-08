<?php

namespace Tests\Feature;

use App\Models\Folio;
use App\Models\Guest;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ExtendStayPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 12, 8)->setTime(8, 0));
    }

    public function test_cashier_can_open_extend_from_a_normal_dashboard_link_and_submit_once(): void
    {
        [$actor, $folio] = $this->stay();
        $this->actingAs($actor);
        $dashboard = $this->get(route('dashboard'))->assertOk();
        $dom = new \DOMDocument;
        @$dom->loadHTML($dashboard->getContent());
        $links = (new \DOMXPath($dom))->query('//a[@href="'.url('/folios/'.$folio->id.'/extend').'" and not(@onclick)]');
        $this->assertSame(1, $links->length, 'Extend must work as navigation when popup JavaScript fails.');
        $page = $this->get('/folios/'.$folio->id.'/extend')->assertOk()->assertSee('10:00 AM');
        $page->assertSee(route('folios.extend', $folio), false);
        $payload = ['hours' => 1, 'operation_key' => (string) Str::uuid()];
        $this->post(route('folios.extend', $folio), $payload)->assertRedirect(route('dashboard'))->assertSessionHasNoErrors();
        $this->post(route('folios.extend', $folio), $payload)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('folios', ['id' => $folio->id, 'extra_hours' => 1,
            'expected_checkout_at' => '2026-12-08 11:00:00', 'room_charge' => 395, 'net_total' => 525]);
        $this->assertSame(1, DB::table('audit_logs')->where('event', 'folio.extended')->count());
    }

    #[TestWith(['12h', 1195, '2026-12-08 19:00:00'])]
    #[TestWith(['24h', 2100, '2026-12-09 07:00:00'])]
    public function test_forward_conversion_forms_use_current_stay_rules(string $tier, int $rate, string $checkout): void
    {
        [$actor, $folio] = $this->stay();
        $this->actingAs($actor)->get('/folios/'.$folio->id.'/extend')->assertOk()->assertSee('Convert to '.($tier === '12h' ? '12' : '24').' hours');
        $this->post(route('folios.convert', $folio), ['operation_key' => (string) Str::uuid(),
            'rate_tier' => $tier, 'reason' => 'Guest requested this package.'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('folios', ['id' => $folio->id, 'rate_tier' => $tier, 'room_charge' => $rate, 'expected_checkout_at' => $checkout]);
    }

    public function test_open_time_uses_conversion_without_an_extra_hours_form(): void
    {
        [$actor, $folio] = $this->stay();
        $folio->update(['stay_mode' => 'open']);
        $this->actingAs($actor)->get('/folios/'.$folio->id.'/extend')->assertOk()
            ->assertSee('Open Time bills additional hours automatically')->assertDontSee('name="hours"', false);
    }

    public function test_guest_and_unauthorized_accounts_cannot_open_extend_and_settled_stays_return_safely(): void
    {
        [$actor, $folio] = $this->stay();
        $url = '/folios/'.$folio->id.'/extend';
        $this->get($url)->assertRedirect(route('login'));
        $other = User::factory()->create();
        $this->actingAs($other)->get($url)->assertForbidden();
        $folio->update(['status' => 'checked_out']);
        $this->actingAs($actor)->get($url)->assertRedirect(route('dashboard'))->assertSessionHas('info');
    }

    private function stay(): array
    {
        $actor = User::factory()->create(['is_active' => true]);
        $actor->assignRole(Role::findOrCreate('cashier', 'web'));
        foreach (['manage_folios', 'view_dashboard'] as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $room = Room::create(['number' => '7', 'floor' => 1, 'name' => 'Classic', 'type' => 'Classic Room',
            'status' => 'occupied', 'base_rate_3h' => 395, 'base_rate_6h' => 785, 'base_rate_12h' => 1195, 'base_rate_24h' => 2100]);
        $guest = Guest::create(['name' => 'Extension QA guest', 'headcount' => 1]);
        $folio = Folio::create(['room_id' => $room->id, 'guest_id' => $guest->id, 'user_id' => $actor->id,
            'transaction_id' => Folio::generateTransactionId(), 'rate_tier' => '3h', 'checked_in_at' => now()->setTime(7, 0),
            'expected_checkout_at' => now()->setTime(10, 0), 'room_charge' => 395, 'status' => 'active', 'pos_items' => []]);

        return [$actor, $folio];
    }
}
