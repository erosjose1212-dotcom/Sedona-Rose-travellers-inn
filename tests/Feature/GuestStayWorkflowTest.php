<?php

namespace Tests\Feature;

use App\Models\Folio;
use App\Models\Guest;
use App\Models\OrderItem;
use App\Models\PosItem;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class GuestStayWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 10, 13)->setTime(12, 0));
    }

    public function test_scti_numbers_are_sequential_and_existing_numbers_are_preserved(): void
    {
        $actor = $this->actor();
        $first = $this->folio($actor);
        $second = $this->folio($actor);

        $this->assertSame('STAY-20261013-001', $first->transaction_id);
        $this->assertSame('STAY-20261013-002', $second->transaction_id);
        $first->update(['status' => 'voided']);
        $this->assertSame('STAY-20261013-003', $this->folio($actor)->transaction_id);
        $this->assertSame('STAY-20261013-001', $first->fresh()->transaction_id);
    }

    #[TestWith(['cashier', []])]
    #[TestWith(['admin', ['bstatus' => 'occupied']])]
    public function test_occupied_rooms_follow_check_in_time_instead_of_room_number(string $role, array $filters): void
    {
        $actor = $this->actor($role);
        $latest = $this->folio($actor);
        $earliest = $this->folio($actor);
        $middle = $this->folio($actor);
        $latest->room->update(['number' => '1']);
        $earliest->room->update(['number' => '13']);
        $middle->room->update(['number' => '8']);
        $latest->update(['checked_in_at' => now()->subMinutes(5)]);
        $earliest->update(['checked_in_at' => now()->subHours(2)]);
        $middle->update(['checked_in_at' => now()->subHour()]);
        $available = $this->room('available');

        $response = $this->actingAs($actor)->get(route('dashboard', $filters))->assertOk();

        $list = $response->viewData($role === 'admin' ? 'boardRooms' : 'occupiedRoomsList');
        $this->assertSame(['13', '8', '1'], $list->pluck('number')->all());
        $this->assertSame([$available->id], $response->viewData('availableRoomsList')->modelKeys());
        if ($role === 'cashier') {
            $html = new \DOMDocument;
            @$html->loadHTML($response->getContent());
            $rows = (new \DOMXPath($html))->query('//tr[contains(@class, "occupied-room-summary")]/@data-room-number');
            $this->assertSame(['13', '8', '1'], array_map(fn ($row) => $row->nodeValue, iterator_to_array($rows)));
        }
    }

    public function test_daily_sequence_starts_fresh_without_renumbering_historical_receipts(): void
    {
        $actor = $this->actor();
        $old = $this->folio($actor);
        $old->update(['transaction_id' => 'SCTI-923456']);
        $migration = require database_path('migrations/2026_10_13_072852_create_document_sequences_table.php');
        $migration->down();
        $migration->up();

        $this->assertSame('STAY-20261013-001', $this->folio($actor)->transaction_id);
        $this->assertSame('SCTI-923456', $old->fresh()->transaction_id);
    }

    public function test_receipt_reprints_keep_the_original_number_without_consuming_the_sequence(): void
    {
        $actor = $this->actor();
        $folio = $this->folio($actor);
        $folio->update(['status' => 'checked_out', 'checked_out_at' => now()]);
        $folio->issueReceipt();
        $this->actingAs($actor)->post(route('folios.receipt.print', $folio), ['operation_key' => (string) Str::uuid()])->assertOk()->assertSee('SCTI-20261013-001');
        $this->post(route('folios.receipt.print', $folio), ['operation_key' => (string) Str::uuid()])->assertOk()->assertSee('SCTI-20261013-001');

        $this->assertSame('STAY-20261013-002', $this->folio($actor)->transaction_id);
        $this->assertSame('STAY-20261013-001', $folio->fresh()->transaction_id);
    }

    public function test_failed_number_allocation_rolls_back_with_the_stay_transaction(): void
    {
        DB::beginTransaction();
        $this->assertSame('STAY-20261013-001', Folio::generateTransactionId());
        DB::rollBack();

        $this->assertSame('STAY-20261013-001', Folio::generateTransactionId());
        $this->assertSame('STAY-20261013-002', Folio::generateTransactionId());
    }

    public function test_multi_item_addons_aggregate_duplicates_and_retries_create_one_order(): void
    {
        $actor = $this->actor();
        $folio = $this->folio($actor);
        $first = $this->item('Water', 25);
        $second = $this->item('Guest Kit', 50);
        $payload = ['operation_key' => (string) Str::uuid(), 'items' => [
            ['id' => $first->id, 'qty' => 1], ['id' => $first->id, 'qty' => 2], ['id' => $second->id, 'qty' => 2],
        ]];

        $this->actingAs($actor)->post(route('folios.addon', $folio), $payload)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->post(route('folios.addon', $folio), $payload)->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_items', 2);
        $this->assertSame(7, $first->fresh()->stock_quantity);
        $this->assertSame(8, $second->fresh()->stock_quantity);
        $this->assertSame('175.00', $folio->fresh()->pos_total);
        $this->assertDatabaseHas('orders', ['folio_id' => $folio->id, 'total' => 175]);
        $this->assertSame(1, DB::table('audit_logs')->where('event', 'pos.room_charge')->count());
    }

    public function test_one_unavailable_addon_rolls_back_the_entire_cart(): void
    {
        $actor = $this->actor();
        $folio = $this->folio($actor);
        $first = $this->item('Water', 25);
        $second = $this->item('Unavailable Kit', 50);
        $second->update(['stock_quantity' => 0, 'is_available' => false]);

        $this->actingAs($actor)->post(route('folios.addon', $folio), ['operation_key' => (string) Str::uuid(), 'items' => [
            ['id' => $first->id, 'qty' => 1], ['id' => $second->id, 'qty' => 1],
        ]])->assertSessionHas('error')->assertSessionMissing('addon_saved_folio_id');

        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(10, $first->fresh()->stock_quantity);
        $this->assertSame([], $folio->fresh()->pos_items);
    }

    public function test_x_order_opens_history_while_add_on_keeps_it_collapsed(): void
    {
        $actor = $this->actor();
        $folio = $this->folio($actor);
        $this->actingAs($actor);

        foreach ([false, true] as $showPrevious) {
            $response = $this->get(route('folios.orders.index', [
                'folio' => $folio, 'panel' => 1, 'show_previous' => (int) $showPrevious,
            ]))->assertOk();
            $document = new \DOMDocument;
            @$document->loadHTML($response->getContent());
            $history = (new \DOMXPath($document))->query('//details[@id="previousGuestOrders"]')->item(0);

            $this->assertNotNull($history);
            $this->assertSame($showPrevious, $history->hasAttribute('open'));
        }
    }

    public function test_orders_panel_uses_relative_navigation_behind_an_https_proxy(): void
    {
        $actor = $this->actor();
        $this->folio($actor);
        $response = $this->actingAs($actor)->withHeaders(['X-Forwarded-Proto' => 'https'])
            ->get(route('dashboard'))->assertOk();
        preg_match('/const url = ([^\r\n]+);/', $response->getContent(), $match);
        $this->assertNotEmpty($match);
        $this->assertStringNotContainsString('http:', $match[1]);
        $this->assertStringNotContainsString('https:', $match[1]);
        $this->assertStringContainsString('/folios/__FOLIO__/orders', str_replace('\\/', '/', $match[1]));

        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $fallback = $xpath->query('//dialog[@id="guestOrdersDialog"]//a[@id="guestOrdersFullPageLink"]')->item(0);
        $this->assertNotNull($fallback);
        $this->assertSame('Open full page', trim($fallback->textContent));
        foreach ($xpath->query('//a[contains(@class,"btn-xorder") or contains(@class,"btn-addon")]') as $link) {
            $this->assertStringStartsWith('/folios/', $link->getAttribute('href'));
        }
    }

    public function test_order_history_follows_the_stay_after_transfer_and_keeps_legacy_addons(): void
    {
        $actor = $this->actor();
        $folio = $this->folio($actor);
        $folio->update(['pos_items' => [['name' => 'Legacy Pillow', 'qty' => 1, 'price' => 100, 'subtotal' => 100]]]);
        $item = $this->item('Current Guest Water', 25);
        $this->actingAs($actor)->post(route('folios.addon', $folio), [
            'operation_key' => (string) Str::uuid(), 'pos_item_id' => $item->id, 'quantity' => 2,
        ])->assertSessionHas('success');
        $other = $this->folio($actor);
        $otherItem = $this->item('Other Guest Snack', 10);
        $this->post(route('folios.addon', $other), ['operation_key' => (string) Str::uuid(), 'pos_item_id' => $otherItem->id, 'quantity' => 1]);
        $target = $this->room('available');
        $this->post(route('folios.transfer', $folio), ['target_room_id' => $target->id])->assertSessionHas('success');

        $response = $this->get('/folios/'.$folio->id.'/orders')->assertOk()
            ->assertSee('Current Guest Water')->assertSee('Legacy Pillow');
        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $history = (new \DOMXPath($document))->query('//details[@id="previousGuestOrders"]')->item(0);
        $this->assertStringNotContainsString('Other Guest Snack', $history->textContent);

        $this->assertSame('150.00', $folio->fresh()->pos_total);
    }

    public function test_authorized_order_correction_is_audited_and_retry_safe(): void
    {
        $actor = $this->actor('admin');
        [$folio, $item, $line] = $this->orderFixture($actor);
        $item->update(['price' => 99]);
        $payload = ['operation_key' => (string) Str::uuid(), 'expected_quantity' => 3, 'quantity' => 1, 'reason' => 'Two items were entered by mistake.'];

        $this->actingAs($actor)->post('/folios/'.$folio->id.'/orders/'.$line->id.'/correct', $payload)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->post('/folios/'.$folio->id.'/orders/'.$line->id.'/correct', $payload)->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertDatabaseHas('order_items', ['id' => $line->id, 'quantity' => 1, 'unit_price' => 25, 'subtotal' => 25]);
        $this->assertSame('25.00', $folio->fresh()->pos_total);
        $this->assertSame(7, $item->fresh()->stock_quantity, 'Delivered items must not silently return to inventory.');
        $this->assertSame(1, DB::table('audit_logs')->where('event', 'pos.order_corrected')->count());
    }

    public function test_cancelling_an_unprepared_dish_returns_its_stock_and_ingredients(): void
    {
        $actor = $this->actor('admin');
        $folio = $this->folio($actor);
        $egg = $this->item('Egg (Fried/Boiled)', 20, 'Kitchen Extras');
        $dish = $this->item('Tapsilog', 160, 'Breakfast');
        $dish->update(['kitchen_hours_only' => true]);
        $this->actingAs($actor)->post(route('folios.addon', $folio), ['operation_key' => (string) Str::uuid(), 'pos_item_id' => $dish->id, 'quantity' => 2])->assertSessionHas('success');
        $line = OrderItem::firstOrFail();

        $this->post('/folios/'.$folio->id.'/orders/'.$line->id.'/correct', ['operation_key' => (string) Str::uuid(), 'expected_quantity' => 2, 'quantity' => 0, 'reason' => 'Guest cancelled before preparation.'])->assertSessionHasNoErrors();

        $this->assertSame(10, $dish->fresh()->stock_quantity);
        $this->assertSame(10, $egg->fresh()->stock_quantity);
        $this->assertSame('cancelled', $line->order->fresh()->status);
        $this->assertSame('0.00', $folio->fresh()->pos_total);
        $this->assertDatabaseCount('order_items', 1);
    }

    public function test_cashier_cannot_correct_saved_orders(): void
    {
        $actor = $this->actor();
        [$folio, $item, $line] = $this->orderFixture($actor);

        $this->actingAs($actor)->post('/folios/'.$folio->id.'/orders/'.$line->id.'/correct', ['operation_key' => (string) Str::uuid(), 'expected_quantity' => 3, 'quantity' => 0, 'reason' => 'Cancel'])->assertForbidden();

        $this->assertSame(3, (int) $line->fresh()->quantity);
        $this->assertSame('75.00', $folio->fresh()->pos_total);
    }

    public function test_stale_corrections_and_quantity_increases_do_not_change_the_bill(): void
    {
        $actor = $this->actor('admin');
        [$folio, $item, $line] = $this->orderFixture($actor);
        $url = route('folios.orders.correct', [$folio, $line]);
        $this->actingAs($actor)->post($url, ['operation_key' => (string) Str::uuid(), 'expected_quantity' => 2, 'quantity' => 0, 'reason' => 'Stale request'])->assertConflict();
        $this->post($url, ['operation_key' => (string) Str::uuid(), 'expected_quantity' => 3, 'quantity' => 4, 'reason' => 'Another item'])->assertSessionHasErrors('quantity');

        $this->assertSame(3, $line->fresh()->quantity);
        $this->assertSame('75.00', $folio->fresh()->pos_total);
        $this->assertSame(7, $item->fresh()->stock_quantity);
        $this->assertSame(0, DB::table('audit_logs')->where('event', 'pos.order_corrected')->count());
    }

    public function test_order_correction_cannot_touch_another_stay_or_a_settled_bill(): void
    {
        $actor = $this->actor('admin');
        [$folio, $item, $line] = $this->orderFixture($actor);
        $other = $this->folio($actor);
        $payload = ['operation_key' => (string) Str::uuid(), 'expected_quantity' => 3, 'quantity' => 0, 'reason' => 'Cancel'];

        $this->actingAs($actor)->post('/folios/'.$other->id.'/orders/'.$line->id.'/correct', $payload)->assertNotFound();
        $folio->update(['status' => 'checked_out']);
        $this->post('/folios/'.$folio->id.'/orders/'.$line->id.'/correct', $payload)->assertConflict();

        $this->assertSame(3, (int) $line->fresh()->quantity);
    }

    #[TestWith(['12h', 1195, '2026-10-13 20:00:00'])]
    #[TestWith(['24h', 2100, '2026-10-14 08:00:00'])]
    public function test_package_conversion_rerates_from_check_in_and_retries_are_safe(string $tier, int $rate, string $checkout): void
    {
        $actor = $this->actor();
        $folio = $this->folio($actor);
        $folio->update(['checked_in_at' => '2026-10-13 08:00:00', 'extra_hours' => 2]);
        $payload = ['operation_key' => (string) Str::uuid(), 'rate_tier' => $tier, 'reason' => 'Guest requested a longer package.'];

        $this->actingAs($actor)->post('/folios/'.$folio->id.'/convert', $payload)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->post('/folios/'.$folio->id.'/convert', $payload)->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertDatabaseHas('folios', ['id' => $folio->id, 'rate_tier' => $tier, 'room_charge' => $rate, 'extra_hours' => 0, 'expected_checkout_at' => $checkout]);
        $this->assertSame(1, DB::table('audit_logs')->where('event', 'folio.package_converted')->count());
        $audit = json_decode(DB::table('audit_logs')->where('event', 'folio.package_converted')->value('new_values'), true);
        $this->assertSame('3h', $audit['before']['rate_tier']);
        $this->assertSame(2, $audit['before']['extra_hours']);
    }

    public function test_invalid_or_settled_package_conversion_does_not_change_the_stay(): void
    {
        $actor = $this->actor();
        $folio = $this->folio($actor);

        $this->actingAs($actor)->post('/folios/'.$folio->id.'/convert', ['operation_key' => (string) Str::uuid(), 'rate_tier' => '6h', 'reason' => 'Invalid package'])->assertSessionHasErrors('rate_tier');
        $folio->update(['status' => 'checked_out']);
        $this->post('/folios/'.$folio->id.'/convert', ['operation_key' => (string) Str::uuid(), 'rate_tier' => '12h', 'reason' => 'Longer stay'])->assertConflict();
        $this->assertSame('3h', $folio->fresh()->rate_tier);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_saved_addons_open_the_updated_bill_without_reposting(bool $panel): void
    {
        $actor = $this->actor();
        $folio = $this->folio($actor);
        $item = $this->item('Immediate Water', 25);
        $payload = ['operation_key' => (string) Str::uuid(), 'pos_item_id' => $item->id, 'quantity' => 2, 'panel' => $panel];

        $response = $this->actingAs($actor)->post(route('folios.addon', $folio), $payload);

        $response->assertSessionHasNoErrors()->assertSessionHas('addon_saved_folio_id', $folio->id)
            ->assertRedirect($panel ? route('folios.orders.index', ['folio' => $folio, 'panel' => 1]) : route('checkout.process', $folio));
        if ($panel) {
            $this->get($response->headers->get('Location'))->assertSee('sedona:guest-addons-saved', false);
        }
        $this->post(route('folios.addon', $folio), $payload)->assertSessionHasNoErrors();
        $this->get(route('checkout.process', $folio))->assertSee('Immediate Water')->assertViewHas('addOnsTotal', 50);
        $this->assertDatabaseCount('orders', 1);
        $this->assertSame(8, $item->fresh()->stock_quantity);
        $this->assertSame('445.00', $folio->fresh()->net_total);
    }

    public function test_staff_addons_keep_order_history_instead_of_opening_guest_checkout(): void
    {
        $actor = $this->actor();
        $folio = $this->folio($actor);
        $folio->room->update(['is_staff_quarters' => true]);
        $item = $this->item('Staff Water', 25);

        $this->actingAs($actor)->post(route('folios.addon', $folio), ['operation_key' => (string) Str::uuid(),
            'pos_item_id' => $item->id, 'quantity' => 1])->assertSessionHasNoErrors()
            ->assertRedirect(route('folios.orders.index', $folio))->assertSessionMissing('addon_saved_folio_id');

        $this->assertSame('25.00', $folio->fresh()->pos_total);
    }

    public function test_open_bill_can_read_current_addon_charges_without_changing_financial_facts(): void
    {
        $actor = $this->actor();
        $folio = $this->folio($actor);
        $item = $this->item('Immediate Water', 25);
        $url = '/folios/'.$folio->id.'/charges';
        $this->actingAs($actor)->getJson($url)->assertOk()->assertJsonPath('total', 0);
        $this->post(route('folios.addon', $folio), ['operation_key' => (string) Str::uuid(), 'pos_item_id' => $item->id, 'quantity' => 2]);
        $before = $folio->fresh()->getAttributes();

        $response = $this->getJson($url);

        $response->assertOk()->assertJsonPath('folio_id', $folio->id)->assertJsonPath('total', 50)
            ->assertJsonPath('items.0.name', 'Immediate Water')->assertJsonPath('items.0.qty', 2);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame($before, $folio->fresh()->getAttributes());
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('payment_entries', 0);
    }

    public function test_live_charges_deny_guests_unprivileged_users_and_ended_stays(): void
    {
        $actor = $this->actor();
        $folio = $this->folio($actor);
        $url = '/folios/'.$folio->id.'/charges';

        $this->getJson($url)->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson($url)->assertForbidden();
        $folio->update(['status' => 'checked_out']);
        $this->actingAs($actor)->getJson($url)->assertConflict();
        $this->getJson('/folios/999999/charges')->assertNotFound();
    }

    private function actor(string $role = 'cashier'): User
    {
        $actor = User::factory()->create();
        $actor->assignRole(Role::findOrCreate($role, 'web'));
        foreach (['manage_folios', 'view_dashboard', 'manage_shifts', 'view_all_shifts'] as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $actor;
    }

    private function room(string $status = 'occupied'): Room
    {
        return Room::create(['number' => (string) (Room::count() + 1), 'floor' => 1, 'name' => 'Classic', 'type' => 'Classic Room', 'status' => $status, 'base_rate_3h' => 395, 'base_rate_6h' => 785, 'base_rate_12h' => 1195, 'base_rate_24h' => 2100, 'base_rate_promo' => 995]);
    }

    private function folio(User $actor): Folio
    {
        return Folio::create(['room_id' => $this->room()->id, 'guest_id' => Guest::create(['name' => 'Guest '.Str::random(6), 'headcount' => 1])->id, 'user_id' => $actor->id, 'transaction_id' => Folio::generateTransactionId(), 'rate_tier' => '3h', 'checked_in_at' => now(), 'expected_checkout_at' => now()->addHours(3), 'room_charge' => 395, 'status' => 'active', 'pos_items' => []]);
    }

    private function item(string $name, int $price, string $category = 'Services'): PosItem
    {
        return PosItem::create(['name' => $name, 'category' => $category, 'price' => $price, 'is_tracked' => true, 'is_available' => true, 'stock_quantity' => 10, 'is_retired' => false]);
    }

    /** @return array{Folio, PosItem, OrderItem} */
    private function orderFixture(User $actor): array
    {
        $folio = $this->folio($actor);
        $item = $this->item('Water', 25);
        $this->actingAs($actor)->post(route('folios.addon', $folio), ['operation_key' => (string) Str::uuid(), 'pos_item_id' => $item->id, 'quantity' => 3])->assertSessionHas('success');

        return [$folio, $item, OrderItem::firstOrFail()];
    }
}
