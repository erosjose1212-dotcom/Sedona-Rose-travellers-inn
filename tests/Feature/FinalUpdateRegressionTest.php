<?php

namespace Tests\Feature;

use App\Models\AccountingExport;
use App\Models\ApprovalRequest;
use App\Models\BusinessDay;
use App\Models\DiscountRate;
use App\Models\Expense;
use App\Models\Folio;
use App\Models\Room;
use App\Models\Shift;
use App\Models\User;
use App\Services\AccountingExportService;
use App\Services\BillingService;
use App\Services\DiscountService;
use App\Services\FinancialSummaryService;
use App\Services\ShiftCalendar;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class FinalUpdateRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-11-20 12:00', 'Asia/Manila'));
        $this->seed(DatabaseSeeder::class);
        config(['sedona.continuous_shift_enabled' => true]);
    }

    #[TestWith(['06:30', '06:29', '06:32'])]
    #[TestWith(['05:00', '04:59', '05:02'])]
    #[TestWith(['06:01', '06:00', '06:03'])]
    public function test_delayed_drop_requires_current_cashier_and_posts_once_to_their_form(string $schedule, string $before, string $after): void
    {
        if ($schedule !== '06:30') {
            ShiftCalendar::scheduleCutover('2026-11-23', $schedule);
        }
        $outgoing = User::where('email', 'pau@sedonapms.com')->firstOrFail();
        $owner = User::where('email', 'owner@sedonapms.com')->firstOrFail();
        $incoming = User::factory()->create()->assignRole('cashier');
        $this->travelTo(CarbonImmutable::parse('2026-11-30 '.$before, 'Asia/Manila'));
        $shift = Shift::create(['opened_by' => $outgoing->id, 'opened_at' => now()->subHours(12), 'shift_date' => '2026-11-29', 'shift_type' => 'night', 'opening_float' => 1000]);
        $night = ShiftCalendar::bounds(ShiftCalendar::date(), 'night');
        $this->actingAs($outgoing)->post(route('approvals.store'), [
            'operation_key' => (string) Str::uuid(), 'kind' => 'cash_drop', 'source_id' => $shift->id,
            'reason' => 'Safe drop at handover', 'payload' => ['amount' => 300, 'destination' => 'safe', 'reference' => 'HANDOVER'],
        ])->assertSessionHasNoErrors();
        $approval = ApprovalRequest::latest('id')->firstOrFail();
        $this->travelTo(CarbonImmutable::parse('2026-11-30 '.$after, 'Asia/Manila'));
        $this->actingAs($owner)->post(route('approvals.review', $approval), ['decision' => 'approve', 'note' => 'Verified'])->assertSessionHasNoErrors();
        $this->get(route('approvals.index', ['status' => 'approved']))->assertOk()->assertSee('Cashier handling this money')->assertSee($incoming->name);
        $this->postJson(route('approvals.execute', $approval), ['operation_key' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('cash_handler_id');
        $this->assertDatabaseCount('cash_movements', 0);
        $this->postJson(route('approvals.execute', $approval), ['operation_key' => (string) Str::uuid(), 'cash_handler_id' => $outgoing->id, 'cash_handler_period_start' => $night[0]->toIso8601String()])->assertUnprocessable()->assertJsonValidationErrors('cash_handler_id');
        $this->postJson(route('approvals.execute', $approval), ['operation_key' => (string) Str::uuid(), 'cash_handler_id' => 999999])->assertUnprocessable()->assertJsonValidationErrors('cash_handler_id');
        $payload = ['operation_key' => (string) Str::uuid(), 'cash_handler_id' => $incoming->id];
        $this->post(route('approvals.execute', $approval), $payload)->assertSessionHasNoErrors();
        $this->post(route('approvals.execute', $approval), $payload)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('cash_movements', 1);
        $summary = app(FinancialSummaryService::class);
        [$start, $end] = ShiftCalendar::bounds(ShiftCalendar::date(), 'day');
        $this->assertEquals(-300, $summary->operatorShift($shift, $incoming, $start, $end)['cashMovements']->sum('amount'));
        $this->assertEquals(0, $summary->operatorShift($shift, $outgoing, ...$night)['cashMovements']->sum('amount'));
        $this->assertSame(700.0, $summary->shift($shift)['expectedCash']);
        $this->assertDatabaseHas('cash_movements', ['user_id' => $incoming->id, 'approval_request_id' => $approval->id]);
        $this->assertDatabaseHas('approval_requests', ['id' => $approval->id, 'executed_by' => $owner->id]);
        $audit = json_decode(DB::table('audit_logs')->where('event', 'approval.executed')->where('auditable_id', $approval->id)->value('new_values'), true);
        $this->assertSame($incoming->id, $audit['cash_handler_id']);
    }

    public function test_returned_expense_is_credited_to_the_cashier_receiving_it_after_handover(): void
    {
        ShiftCalendar::scheduleCutover('2026-11-23', '06:01');
        $this->travelTo(CarbonImmutable::parse('2026-11-30 06:00', 'Asia/Manila'));
        $cashier = User::where('email', 'pau@sedonapms.com')->firstOrFail();
        $owner = User::where('email', 'owner@sedonapms.com')->firstOrFail();
        $admin = User::where('email', 'admin1@sedonapms.com')->firstOrFail();
        $incoming = User::factory()->create()->assignRole('cashier');
        $shift = Shift::create(['opened_by' => $cashier->id, 'opened_at' => now()->subHours(12), 'shift_date' => '2026-11-29', 'shift_type' => 'night', 'opening_float' => 1000]);
        $this->actingAs($cashier)->post(route('shifts.expense.store'), ['operation_key' => (string) Str::uuid(), 'category' => 'other', 'description' => 'Returned supply purchase', 'amount' => 200])->assertSessionHasNoErrors();
        $expense = Expense::latest('id')->firstOrFail();
        $this->actingAs($owner)->delete(route('admin.accounting.expenses.delete', $expense), ['operation_key' => (string) Str::uuid(), 'reason' => 'Cash returned', 'evidence_reference' => 'RETURN'])->assertSessionHasNoErrors();
        $approval = ApprovalRequest::where('kind', 'expense_reversal')->sole();
        $this->travelTo(CarbonImmutable::parse('2026-11-30 06:03', 'Asia/Manila'));
        $this->actingAs($admin)->post(route('approvals.review', $approval), ['decision' => 'approve', 'note' => 'Verified'])->assertSessionHasNoErrors();
        $this->post(route('approvals.execute', $approval), ['operation_key' => (string) Str::uuid(), 'cash_handler_id' => $incoming->id])->assertSessionHasNoErrors();
        [$start, $end] = ShiftCalendar::bounds('2026-11-30', 'day');
        $summary = app(FinancialSummaryService::class);
        $this->assertSame(200.0, $summary->operatorShift($shift, $incoming, $start, $end)['netCash']);
        $this->assertSame(1000.0, $summary->shift($shift)['expectedCash']);
        $this->assertSame('0.00', $shift->fresh()->total_expenses);
    }

    #[TestWith(['SENIOR', 91.5])]
    #[TestWith(['PWD', 91.5])]
    #[TestWith(['DC', 0.0])]
    public function test_legacy_promo_snapshot_keeps_its_recorded_three_hour_discount(string $type, float $amount): void
    {
        $schedule = ['SENIOR' => ['CLASSIC' => ['3h' => 91.5]], 'DC' => ['CLASSIC' => ['3h' => 0]]];
        $this->assertSame($amount, DiscountService::getDiscountAmount($type, 'Classic Room', 'promo', $schedule));
        $this->assertSame($amount, DiscountService::getOptionsForRoom('Classic Room', 'promo', $schedule)[$type]);
        $schedule['SENIOR']['CLASSIC']['promo'] = 0;
        $this->assertSame(0.0, (float) DiscountService::getDiscountAmount('SENIOR', 'Classic Room', 'promo', $schedule));
    }

    public function test_discount_upgrade_preserves_property_defaults_and_rollback_keeps_existing_rows(): void
    {
        DiscountRate::where('duration', 'promo')->delete();
        DiscountRate::where(['discount_type' => 'SENIOR', 'room_tier' => 'CLASSIC', 'duration' => '3h'])->update(['amount' => 91.5]);
        $migration = require database_path('migrations/2026_11_29_000001_seed_four_hour_and_promo_discount_rates.php');
        $migration->up();
        $this->assertDatabaseHas('discount_rates', ['discount_type' => 'SENIOR', 'room_tier' => 'CLASSIC', 'duration' => 'promo', 'amount' => 91.5]);
        DiscountRate::where(['discount_type' => 'SENIOR', 'room_tier' => 'CLASSIC', 'duration' => 'promo'])->update(['amount' => 75]);
        $migration->up();
        $migration->down();
        $this->assertDatabaseHas('discount_rates', ['discount_type' => 'SENIOR', 'room_tier' => 'CLASSIC', 'duration' => 'promo', 'amount' => 75]);
    }

    public function test_hourly_rate_is_saved_and_used_by_checkout_prints_and_historical_reports(): void
    {
        $this->travelTo('2026-11-30 08:00:00');
        $cashier = User::where('email', 'pau@sedonapms.com')->firstOrFail();
        Shift::create(['opened_by' => $cashier->id, 'opened_at' => now(), 'shift_date' => today(), 'shift_type' => 'day', 'opening_float' => 0]);
        $room = Room::where('number', '6')->firstOrFail();
        config(['sedona.extra_hour_rate' => 150]);
        $this->actingAs($cashier)->post(route('checkin.store'), ['operation_key' => (string) Str::uuid(), 'room_id' => $room->id, 'rate_tier' => '3h', 'headcount' => 1])->assertSessionHasNoErrors();
        $folio = Folio::where('room_id', $room->id)->sole();
        $this->assertSame('150.00', $folio->extra_hour_rate);
        $this->post(route('folios.extend', $folio), ['operation_key' => (string) Str::uuid(), 'hours' => 1])->assertSessionHasNoErrors();
        config(['sedona.extra_hour_rate' => 200]);
        $this->get(route('checkout.process', $folio))->assertOk()->assertViewHas('hourRate', 150.0)->assertSee('let addHourUnitPrice = 150;', false)->assertSee('150.00/hr');
        $this->get(route('folios.billing', $folio))->assertOk()->assertSee('150.00');
        $this->post(route('checkout.submit', $folio), ['operation_key' => (string) Str::uuid(), 'payment_method' => 'cash', 'cash_tendered' => 545])->assertSessionHasNoErrors();
        $this->assertSame('545.00', $folio->fresh()->gross_total);
        $this->get(route('folios.receipt', $folio))->assertOk()->assertSee('150.00');
        $summary = app(FinancialSummaryService::class)->period(now()->startOfDay(), now());
        $this->assertSame(150.0, $summary['overtimeRevenue']);
        $this->assertSame(0.0, $summary['surchargesRevenue']);
        $folio->extra_hour_rate = null;
        $this->assertSame(130.0, (float) app(BillingService::class)->calculate($folio)['hourRate']);
    }

    public function test_export_rebuild_uses_snapshot_hourly_rate_instead_of_current_configuration(): void
    {
        $owner = User::where('email', 'owner@sedonapms.com')->firstOrFail();
        $settings = ['export_enabled' => true, 'tax_mode' => 'non_vat', 'opening_balance_reference' => 'Verified balances', 'approval_reference' => 'Owner policy', 'destination' => 'CSV',
            'account_mappings' => array_combine(AccountingExportService::ACCOUNTS, AccountingExportService::ACCOUNTS)];
        DB::table('accounting_settings')->where('id', 1)->update(['configuration' => json_encode($settings)]);
        $snapshot = ['folios' => [['id' => 1, 'room_charge' => 395, 'surcharge_total' => 130, 'pos_total' => 0, 'discount_amount' => 0, 'deposit_applied' => 0, 'force_checkout' => false, 'force_by' => null, 'extra_hours' => 1]],
            'payments' => [], 'expenses' => [], 'movements' => [], 'statements' => [], 'shifts' => [], 'invoices' => []];
        $day = BusinessDay::create(['business_date' => '2026-11-19', 'version' => 1, 'status' => 'closed', 'snapshot' => $snapshot]);
        config(['sedona.extra_hour_rate' => 200]);
        $this->actingAs($owner)->post(route('admin.finance.export', $day))->assertSessionHasNoErrors();
        $lines = collect(AccountingExport::sole()->lines);
        $this->assertSame(13000, $lines->where('account', 'overtime_revenue')->sum('credit_cents'));
        $this->assertCount(0, $lines->where('account', 'surcharge_revenue'));
        $admin = User::where('email', 'admin1@sedonapms.com')->firstOrFail();
        foreach ([2 => 150, 3 => 170] as $version => $rate) {
            $batch = AccountingExport::latest('id')->firstOrFail();
            $this->actingAs($admin)->post(route('admin.finance.exports.review', $batch))->assertSessionHasNoErrors();
            $this->post(route('admin.finance.exports.delivered', $batch), ['reference' => 'Delivery '.$version])->assertSessionHasNoErrors();
            $snapshot['folios'][0]['extra_hour_rate'] = $rate;
            $snapshot['folios'][0]['surcharge_total'] = $rate;
            $day->update(['version' => $version, 'snapshot' => $snapshot]);
            $this->actingAs($owner)->post(route('admin.finance.export', $day))->assertSessionHasNoErrors();
        }
        $allLines = collect(AccountingExport::all())->flatMap(fn (AccountingExport $batch): array => $batch->lines);
        $overtime = $allLines->where('account', 'overtime_revenue');
        $this->assertSame(17000, $overtime->sum('credit_cents') - $overtime->sum('debit_cents'));
        $this->assertCount(3, AccountingExport::all());
    }
}
