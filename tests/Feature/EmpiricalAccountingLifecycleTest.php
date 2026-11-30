<?php

namespace Tests\Feature;

use App\Models\AccountingExport;
use App\Models\ApprovalRequest;
use App\Models\BusinessDay;
use App\Models\Folio;
use App\Models\PaymentEntry;
use App\Models\PosItem;
use App\Models\Room;
use App\Models\Shift;
use App\Models\StatementLine;
use App\Models\User;
use App\Services\AccountingExportService;
use App\Services\BillingService;
use App\Services\BusinessDayService;
use App\Services\FinancialSummaryService;
use App\Services\ShiftCalendar;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class EmpiricalAccountingLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['sedona.continuous_shift_enabled' => true, 'sedona.shift_handover_enabled' => false]);
        $this->at('2026-11-20 12:00');
        $this->seed(DatabaseSeeder::class);
    }

    #[TestWith(['06:30'])]
    #[TestWith(['05:00'])]
    #[TestWith(['06:01'])]
    public function test_two_cashiers_and_day_close_reconcile_to_independent_cash_book(string $schedule): void
    {
        if ($schedule !== '06:30') {
            ShiftCalendar::scheduleCutover('2026-11-23', $schedule);
        }
        $this->at('2026-11-30 16:00');
        $dayCashier = User::where('email', 'pau@sedonapms.com')->firstOrFail();
        $nightCashier = User::factory()->create(['name' => 'Empirical night cashier'])->assignRole('cashier');
        $owner = User::where('email', 'owner@sedonapms.com')->firstOrFail();
        $admin = User::where('email', 'admin1@sedonapms.com')->firstOrFail();
        $shift = Shift::create(['opened_by' => $dayCashier->id, 'opened_at' => now()->startOfDay()->setTime(6, 31), 'shift_type' => 'day', 'shift_date' => '2026-11-30', 'opening_float' => 1000]);
        $room = $this->room(['base_rate_24h' => 2100]);
        $item = $this->item(60.25);
        $this->actingAs($dayCashier);
        $folio = $this->checkIn($room, '24h');
        $deposit = ['operation_key' => (string) Str::uuid(), 'amount' => 2500, 'payment_method' => 'cash'];
        $this->post(route('folios.deposit.collect', $folio), $deposit)->assertSessionHasNoErrors();
        $this->post(route('folios.deposit.collect', $folio), $deposit)->assertSessionHasNoErrors();
        $this->post(route('pos.order.store'), ['operation_key' => (string) Str::uuid(), 'order_type' => 'walkin_pos', 'payment_method' => 'cash', 'cash_tendered' => 200, 'items' => [['id' => $item->id, 'qty' => 2]]])->assertSessionHas('success');
        $this->post(route('pos.order.store'), ['operation_key' => (string) Str::uuid(), 'order_type' => 'walkin_pos', 'payment_method' => 'gcash', 'gcash_amount' => 60.25, 'gcash_reference' => 'EMPIRICAL-GCASH', 'items' => [['id' => $item->id, 'qty' => 1]]])->assertSessionHas('success');
        $this->post(route('pos.order.store'), ['operation_key' => (string) Str::uuid(), 'order_type' => 'room_charge', 'room_id' => $room->id, 'folio_id' => $folio->id, 'items' => [['id' => $item->id, 'qty' => 1]]])->assertSessionHas('success');
        $this->post(route('shifts.expense.store'), ['operation_key' => (string) Str::uuid(), 'description' => 'Empirical cleaning supplies', 'category' => 'other', 'amount' => 200])->assertSessionHasNoErrors();
        $expenseReview = ApprovalRequest::where('kind', 'expense_review')->sole();
        $this->actingAs($owner)->post(route('approvals.review', $expenseReview), ['decision' => 'approve', 'note' => 'Counted and checked'])->assertSessionHasNoErrors();
        $this->actingAs($dayCashier);

        $service = app(FinancialSummaryService::class);
        [$dayStart, $dayEnd] = ShiftCalendar::bounds('2026-11-30', 'day');
        $day = $service->operatorShift($shift, $dayCashier, $dayStart, $dayEnd);
        $this->assertSame(2620.5, $day['cashSales']);
        $this->assertSame(60.25, $day['gcashSales']);
        $this->assertSame(-79.5, $day['moneyCountCash']);
        $this->assertSame(2500.0, $day['depositReconciliation']['closingCashHeld']);
        $this->assertSame(3420.5, $service->shift($shift)['expectedCash']);
        $this->assertSame(180.75, $service->period($dayStart, $dayEnd, true)['netRevenue']);

        $this->at('2026-12-01 00:30');
        $this->actingAs($nightCashier);
        $checkout = ['operation_key' => (string) Str::uuid(), 'apply_deposit' => true, 'payment_method' => 'cash', 'cash_tendered' => 0];
        $this->post(route('checkout.submit', $folio), $checkout)->assertSessionHasNoErrors();
        $this->post(route('checkout.submit', $folio), $checkout)->assertSessionHasNoErrors();
        $this->assertSame('2160.25', $folio->fresh()->gross_total);
        $this->assertSame('0.00', $folio->fresh()->net_total);
        $this->assertSame(339.75, app(BillingService::class)->calculate($folio->fresh())['remainingDeposit']);
        $this->post(route('folios.deposit_refund.store', $folio), ['operation_key' => (string) Str::uuid(), 'amount' => 339.75, 'payment_method' => 'cash', 'reason' => 'Unused guest deposit'])->assertSessionHasNoErrors();
        $refund = ApprovalRequest::where('kind', 'deposit_refund')->sole();
        $this->approveAndApply($refund, $owner, $nightCashier);
        $this->actingAs($nightCashier)->post(route('approvals.store'), ['operation_key' => (string) Str::uuid(), 'kind' => 'cash_drop', 'source_id' => $shift->id, 'reason' => 'Cash counted into safe', 'payload' => ['amount' => 500, 'destination' => 'safe', 'reference' => 'EMPIRICAL-SAFE']])->assertSessionHasNoErrors();
        $this->approveAndApply(ApprovalRequest::where('kind', 'cash_drop')->sole(), $owner, $nightCashier);

        [$nightStart, $nightEnd] = ShiftCalendar::bounds('2026-11-30', 'night');
        $night = $service->operatorShift($shift, $nightCashier, $nightStart, $nightEnd);
        $this->assertSame(-339.75, $night['cashSales']);
        $this->assertSame(1660.25, $night['moneyCountCash']);
        $this->assertSame(0.0, $night['depositReconciliation']['closingCashHeld']);
        $this->assertSame(2580.75, $service->shift($shift)['expectedCash']);
        $this->assertSame(1580.75, $service->shift($shift)['moneyCountCash']);
        $this->assertSame($day['moneyCountCash'], $service->operatorShift($shift, $dayCashier, $dayStart, $dayEnd)['moneyCountCash']);
        $this->assertSame(2500.0, $service->operatorShift($shift, $dayCashier, $dayStart, $dayEnd)['depositReconciliation']['closingCashHeld']);
        $this->assertSame(2280.75, (float) PaymentEntry::sum('cash_amount'));
        $this->assertSame(60.25, (float) PaymentEntry::sum('gcash_amount'));
        $this->assertSame(46, $item->fresh()->stock_quantity);
        $this->assertDatabaseCount('payment_entries', 5);
        $this->assertDatabaseCount('payment_refund_allocations', 1);
        [$start, $end] = ShiftCalendar::bounds('2026-11-30');
        $pnl = $service->period($start, $end, true);
        $this->assertSame(2341.0, $pnl['netRevenue']);
        $this->assertSame(2141.0, $pnl['profit']);
        $this->assertSame(200.0, $pnl['totalExpenses']);
        $this->actingAs($nightCashier)->get(route('shifts.remittance_slip', $shift))->assertViewHas('moneyCountCash', 1660.25);
        $this->get(route('dashboard'))->assertViewHas('myShiftMoney', fn (array $money): bool => $money['moneyCountCash'] === 1660.25);

        $gcash = PaymentEntry::where('kind', 'pos_sale')->where('gcash_amount', '>', 0)->sole();
        $statement = StatementLine::factory()->create(['user_id' => $owner->id, 'business_date' => '2026-11-30', 'posted_at' => $gcash->posted_at, 'reference' => 'EMPIRICAL-GCASH', 'gross_amount' => 60.25, 'net_amount' => 60.25, 'fee_amount' => 0]);
        DB::table('statement_matches')->insert(['statement_line_id' => $statement->id, 'payment_entry_id' => $gcash->id, 'amount' => 60.25, 'user_id' => $owner->id, 'created_at' => now()]);
        $settings = array_replace(app(BusinessDayService::class)->settings(), ['export_enabled' => true, 'tax_mode' => 'non_vat', 'opening_balance_reference' => 'Fixture opening cash 1000', 'approval_reference' => 'Fixture accounting policy', 'destination' => 'CSV', 'account_mappings' => array_combine(AccountingExportService::ACCOUNTS, AccountingExportService::ACCOUNTS)]);
        DB::table('accounting_settings')->where('id', 1)->update(['configuration' => json_encode($settings)]);
        $this->at('2026-12-01 07:00');
        $snapshot = app(BusinessDayService::class)->snapshot('2026-11-30');
        $this->assertSame([], $snapshot['exceptions']);
        $this->assertSame(228075, $snapshot['cash_cents']);
        $this->assertSame(6025, $snapshot['gcash_cents']);
        $this->assertSame(0, $snapshot['closing_deposit_cents']);
        $this->actingAs($owner)->post(route('admin.finance.close'), ['business_date' => '2026-11-30', 'reason' => 'Independent cash book reconciles'])->assertSessionHasNoErrors();
        $closed = BusinessDay::whereDate('business_date', '2026-11-30')->sole();
        $this->assertSame('closed', $closed->status);
        $this->post(route('admin.finance.export', $closed))->assertSessionHasNoErrors();
        $batch = AccountingExport::sole();
        $lines = collect($batch->lines);
        $this->assertSame(804100, $lines->sum('debit_cents'));
        $this->assertSame(804100, $lines->sum('credit_cents'));
        foreach (['cash' => 158075, 'gcash_clearing' => 6025, 'deposits' => 0, 'guest_receivable' => 0, 'expenses' => 20000, 'safe' => 50000, 'room_revenue' => -210000, 'dining_revenue' => -24100] as $account => $expected) {
            $accountLines = $lines->where('account', $account);
            $this->assertSame($expected, $accountLines->sum('debit_cents') - $accountLines->sum('credit_cents'), $account);
        }
        $this->actingAs($admin)->post(route('admin.finance.exports.review', $batch))->assertSessionHasNoErrors();
        $this->get(route('admin.finance.exports.download', $batch))->assertOk()->assertSee('sedona:2026-11-30:v1:');
    }

    public function test_itemized_bill_grace_discount_split_payment_and_saved_receipt_agree(): void
    {
        config(['sedona.extra_hour_rate' => 150]);
        $this->at('2026-11-30 07:18');
        $cashier = User::where('email', 'pau@sedonapms.com')->firstOrFail();
        $shift = Shift::create(['opened_by' => $cashier->id, 'opened_at' => now()->subHour(), 'shift_type' => 'day', 'shift_date' => '2026-11-30', 'opening_float' => 1000]);
        $room = $this->room();
        $item = $this->item(60.25);
        $this->actingAs($cashier);
        $folio = $this->checkIn($room, '3h', ['is_senior' => true, 'discount_id_ref' => 'FIXTURE-ID']);
        $this->assertSame('10:18', $folio->expected_checkout_at->format('H:i'));
        $this->post(route('folios.extend', $folio), ['operation_key' => (string) Str::uuid(), 'hours' => 2])->assertSessionHasNoErrors();
        $folio->fresh()->update(['extra_persons' => 1, 'extra_bedding' => 1, 'extra_towels' => 1]);
        $this->post(route('pos.order.store'), ['operation_key' => (string) Str::uuid(), 'order_type' => 'room_charge', 'room_id' => $room->id, 'folio_id' => $folio->id, 'items' => [['id' => $item->id, 'qty' => 2]]])->assertSessionHas('success');
        foreach ([['cash', 200, null], ['gcash', 300, 'EMPIRICAL-DEPOSIT']] as [$method, $amount, $reference]) {
            $this->post(route('folios.deposit.collect', $folio), ['operation_key' => (string) Str::uuid(), 'amount' => $amount, 'payment_method' => $method, 'gcash_reference' => $reference])->assertSessionHasNoErrors();
        }
        config(['sedona.extra_hour_rate' => 200]);
        $this->at('2026-11-30 12:33:00');
        $this->assertSame(0, app(BillingService::class)->calculate($folio->fresh())['excessHours']);
        $this->at('2026-11-30 12:33:01');
        $bill = app(BillingService::class)->calculate($folio->fresh());
        $this->assertSame(1, $bill['excessHours']);
        $this->assertSame(150.0, (float) $bill['hourRate']);
        $this->assertSame(1315.5, $bill['grossTotal']);
        $this->assertSame(79.0, (float) $bill['totalDiscount']);
        $this->assertSame(500.0, (float) $bill['depositApplied']);
        $this->assertSame(736.5, $bill['finalBalanceToPay']);
        $this->postJson(route('checkout.submit', $folio), ['operation_key' => (string) Str::uuid(), 'payment_method' => 'split', 'cash_tendered' => 1, 'gcash_amount' => 0])->assertUnprocessable()->assertJsonValidationErrors('cash_tendered');
        $this->postJson(route('checkout.submit', $folio), ['operation_key' => (string) Str::uuid(), 'payment_method' => 'split', 'cash_tendered' => 600, 'gcash_amount' => 200])->assertUnprocessable()->assertJsonValidationErrors('gcash_reference');
        $this->assertSame('active', $folio->fresh()->status);
        $this->assertDatabaseCount('payment_entries', 2);
        $checkout = ['operation_key' => (string) Str::uuid(), 'payment_method' => 'split', 'cash_tendered' => 600, 'gcash_amount' => 200, 'gcash_reference' => 'EMPIRICAL-SETTLEMENT', 'apply_deposit' => true];
        $this->post(route('checkout.submit', $folio), $checkout)->assertSessionHasNoErrors();
        $this->post(route('checkout.submit', $folio), $checkout)->assertSessionHasNoErrors();
        $saved = $folio->fresh();
        $this->assertSame('63.50', $saved->change_due);
        $this->assertSame('736.50', $saved->net_total);
        $this->assertSame('800.00', $saved->surcharge_total);
        $this->assertSame('120.50', $saved->pos_total);
        $this->assertSame(736.5, (float) PaymentEntry::sum('cash_amount'));
        $this->assertSame(500.0, (float) PaymentEntry::sum('gcash_amount'));
        $this->assertSame(1736.5, app(FinancialSummaryService::class)->shift($shift)['expectedCash']);
        $this->assertDatabaseCount('payment_entries', 3);
        config(['sedona.extra_person_rate' => 999, 'sedona.extra_bedding_rate' => 999, 'sedona.extra_towel_rate' => 999]);
        $this->get(route('folios.receipt', $folio))->assertViewHas('grossTotal', 1315.5)->assertViewHas('changeDue', 63.5)->assertViewHas('receiptPaymentMethod', 'split')->assertSee('EMPIRICAL-DEPOSIT')->assertSee('EMPIRICAL-SETTLEMENT');
        $this->get(route('folios.billing', $folio))->assertViewHas('grossTotal', 1315.5)->assertViewHas('hourRate', 150.0);
        $this->assertSame(1236.5, app(FinancialSummaryService::class)->period(now()->startOfDay(), now())['netRevenue']);
    }

    #[TestWith(['3h', 316.0, 'cash'])]
    #[TestWith(['4h', 420.0, 'gcash'])]
    #[TestWith(['6h', 632.0, 'cash'])]
    #[TestWith(['12h', 780.0, 'gcash'])]
    #[TestWith(['24h', 1360.0, 'cash'])]
    #[TestWith(['promo', 421.0, 'gcash'])]
    #[TestWith(['open', 316.0, 'cash'])]
    public function test_each_package_settles_at_its_independently_calculated_discounted_price(string $tier, float $expected, string $method): void
    {
        config(['sedona.midnight_promo_enabled' => true]);
        $this->at('2026-11-30 21:00');
        $cashier = User::where('email', 'pau@sedonapms.com')->firstOrFail();
        Shift::create(['opened_by' => $cashier->id, 'opened_at' => now()->subHour(), 'shift_type' => 'night', 'shift_date' => '2026-11-30', 'opening_float' => 0]);
        $this->actingAs($cashier);
        $folio = $this->checkIn($this->room(), $tier, ['is_senior' => true, 'discount_id_ref' => 'FIXTURE-ID']);
        $this->get(route('checkout.process', $folio))->assertViewHas('finalBalanceToPay', $expected);
        $this->post(route('checkout.submit', $folio), ['operation_key' => (string) Str::uuid(), 'payment_method' => $method, 'cash_tendered' => $method === 'cash' ? $expected : 0, 'gcash_amount' => $method === 'gcash' ? $expected : 0, 'gcash_reference' => $method === 'gcash' ? 'PACKAGE-'.$tier : null])->assertSessionHasNoErrors();
        $this->assertSame($expected, (float) $folio->fresh()->net_total);
        $this->assertSame($expected, (float) PaymentEntry::sum('cash_amount') + (float) PaymentEntry::sum('gcash_amount'));
        $this->get(route('folios.receipt', $folio))->assertViewHas('finalBalanceToPay', $expected);
    }

    public function test_pos_return_and_deposit_funded_write_off_do_not_invent_collections(): void
    {
        $this->at('2026-11-30 12:00');
        $cashier = User::where('email', 'pau@sedonapms.com')->firstOrFail();
        $owner = User::where('email', 'owner@sedonapms.com')->firstOrFail();
        $shift = Shift::create(['opened_by' => $cashier->id, 'opened_at' => now()->subHour(), 'shift_type' => 'day', 'shift_date' => '2026-11-30', 'opening_float' => 0]);
        $this->actingAs($cashier);
        $item = $this->item(100);
        $this->post(route('pos.order.store'), ['operation_key' => (string) Str::uuid(), 'order_type' => 'walkin_pos', 'payment_method' => 'cash', 'cash_tendered' => 200, 'items' => [['id' => $item->id, 'qty' => 2]]])->assertSessionHas('success');
        $sale = PaymentEntry::where('kind', 'pos_sale')->sole();
        $this->post(route('approvals.store'), ['operation_key' => (string) Str::uuid(), 'kind' => 'pos_refund', 'source_id' => $sale->id, 'reason' => 'Customer partial return', 'payload' => ['amount' => 50, 'payment_method' => 'cash']])->assertSessionHasNoErrors();
        $this->approveAndApply(ApprovalRequest::where('kind', 'pos_refund')->sole(), $owner, $cashier);
        $this->postJson(route('approvals.store'), ['operation_key' => (string) Str::uuid(), 'kind' => 'pos_refund', 'source_id' => $sale->id, 'reason' => 'Invalid excessive refund', 'payload' => ['amount' => 150.01, 'payment_method' => 'cash']])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $folio = $this->checkIn($this->room(['base_rate_3h' => 1000]), '3h');
        $this->post(route('folios.deposit.collect', $folio), ['operation_key' => (string) Str::uuid(), 'amount' => 300, 'payment_method' => 'cash'])->assertSessionHasNoErrors();
        $this->post(route('folios.force_checkout', $folio), ['operation_key' => (string) Str::uuid(), 'force_reason' => 'Approved uncollectible remainder'])->assertSessionHasNoErrors();
        $approval = ApprovalRequest::where('kind', 'write_off')->sole();
        $this->actingAs($owner)->post(route('approvals.review', $approval), ['decision' => 'approve', 'note' => 'Only 300 collected; write off 700', 'apply_write_off' => true, 'operation_key' => (string) Str::uuid()])->assertSessionHasNoErrors();

        $this->assertSame('executed', $approval->fresh()->status);
        $this->assertSame('checked_out', $folio->fresh()->status);
        $this->assertSame('700.00', $folio->fresh()->net_total);
        $this->assertSame(0.0, (float) PaymentEntry::where('kind', 'write_off')->sum('cash_amount'));
        $this->assertSame(450.0, (float) PaymentEntry::sum('cash_amount'));
        $this->assertSame(450.0, app(FinancialSummaryService::class)->shift($shift)['expectedCash']);
        $this->assertSame(450.0, app(FinancialSummaryService::class)->shift($shift)['moneyCountCash']);
        $pnl = app(FinancialSummaryService::class)->period(now()->startOfDay(), now());
        $this->assertSame(1200.0, $pnl['grossRevenue']);
        $this->assertSame(700.0, $pnl['losses']);
        $this->assertSame(50.0, $pnl['salesReturns']);
        $this->assertSame(450.0, $pnl['netRevenue']);
        $this->assertDatabaseCount('payment_entries', 4);
    }

    public function test_upgrade_preserves_existing_operational_rows_and_configured_discount_rates(): void
    {
        $this->at('2026-11-30 12:00');
        $cashier = User::where('email', 'pau@sedonapms.com')->firstOrFail();
        $shift = Shift::create(['opened_by' => $cashier->id, 'opened_at' => now()->subHour(), 'shift_type' => 'day', 'shift_date' => '2026-11-30', 'opening_float' => 1000]);
        $this->actingAs($cashier);
        $folio = $this->checkIn($this->room(), '3h');
        $this->post(route('folios.deposit.collect', $folio), ['operation_key' => (string) Str::uuid(), 'amount' => 500, 'payment_method' => 'cash'])->assertSessionHasNoErrors();
        $this->post(route('checkout.submit', $folio), ['operation_key' => (string) Str::uuid(), 'apply_deposit' => true, 'payment_method' => 'cash', 'cash_tendered' => 0])->assertSessionHasNoErrors();
        $ongoing = $this->checkIn($this->room(['number' => 'EMP-98']), '24h');
        $item = $this->item(25);
        $this->post(route('pos.order.store'), ['operation_key' => (string) Str::uuid(), 'order_type' => 'room_charge', 'room_id' => $ongoing->room_id, 'folio_id' => $ongoing->id, 'items' => [['id' => $item->id, 'qty' => 2]]])->assertSessionHas('success');
        $this->post(route('shifts.expense.store'), ['operation_key' => (string) Str::uuid(), 'description' => 'Existing supplies', 'category' => 'other', 'amount' => 75])->assertSessionHasNoErrors();
        DB::table('discount_rates')->where('discount_type', 'SENIOR')->where('room_tier', 'CLASSIC')->where('duration', '3h')->update(['amount' => 91.5]);
        DB::table('discount_rates')->where('discount_type', 'SENIOR')->where('room_tier', 'CLASSIC')->where('duration', 'promo')->update(['amount' => 0]);
        DB::table('discount_rates')->whereIn('duration', ['4h', 'promo'])->where(fn ($query) => $query->where('discount_type', '!=', 'SENIOR')->orWhere('room_tier', '!=', 'CLASSIC')->orWhere('duration', '!=', 'promo'))->delete();
        $hourlyMigration = require database_path('migrations/2026_11_30_000001_add_extra_hour_rate_to_folios.php');
        $hourlyMigration->down();
        DB::table('migrations')->whereIn('migration', ['2026_11_29_000001_seed_four_hour_and_promo_discount_rates', '2026_11_30_000001_add_extra_hour_rate_to_folios'])->delete();
        $discountRows = DB::table('discount_rates')->get()->keyBy('id');
        $before = $this->operationalHashes();
        $this->assertFalse(Schema::hasColumn('folios', 'extra_hour_rate'));

        $this->artisan('migrate', ['--force' => true, '--no-interaction' => true])->assertExitCode(0);

        $this->assertSame($before, $this->operationalHashes());
        $this->assertTrue(Schema::hasColumn('folios', 'extra_hour_rate'));
        $this->assertNull($folio->fresh()->extra_hour_rate);
        $this->assertSame('checked_out', $folio->fresh()->status);
        $this->assertSame('active', $ongoing->fresh()->status);
        foreach ($discountRows as $id => $row) {
            $this->assertSame((array) $row, (array) DB::table('discount_rates')->where('id', $id)->first());
        }
        $this->assertSame(91.5, (float) DB::table('discount_rates')->where('discount_type', 'SENIOR')->where('room_tier', 'CLASSIC')->where('duration', '3h')->value('amount'));
        $this->assertSame(0.0, (float) DB::table('discount_rates')->where('discount_type', 'SENIOR')->where('room_tier', 'CLASSIC')->where('duration', 'promo')->value('amount'));
        $this->assertSame(40.0, (float) DB::table('discount_rates')->where('discount_type', 'DC')->where('room_tier', 'CLASSIC')->where('duration', 'promo')->value('amount'));
        $afterFirstRun = $this->operationalHashes();
        $this->artisan('migrate', ['--force' => true, '--no-interaction' => true])->assertExitCode(0);
        $this->assertSame($afterFirstRun, $this->operationalHashes());
        $this->assertSame(1425.0, app(FinancialSummaryService::class)->shift($shift)['expectedCash']);
    }

    /** @return array<string, array{count: int, sha256: string}> */
    private function operationalHashes(): array
    {
        $hashes = [];
        foreach (['users', 'roles', 'permissions', 'model_has_roles', 'model_has_permissions', 'role_has_permissions', 'rooms', 'guests', 'folios', 'orders', 'order_items', 'pos_items', 'inventory_events', 'shifts', 'payment_entries', 'payment_refund_allocations', 'financial_operations', 'expenses', 'approval_requests', 'audit_logs', 'business_days', 'business_day_snapshots', 'accounting_settings', 'accounting_exports', 'document_sequences', 'invoices', 'statement_lines', 'statement_matches', 'statement_exclusions'] as $table) {
            $rows = DB::table($table)->get()->map(function (object $row) use ($table): string {
                $values = (array) $row;
                if ($table === 'folios') {
                    unset($values['extra_hour_rate']);
                }
                ksort($values);

                return json_encode($values, JSON_THROW_ON_ERROR);
            })->sort()->values()->all();
            $hashes[$table] = ['count' => count($rows), 'sha256' => hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR))];
        }

        return $hashes;
    }

    /** @param array<string, mixed> $attributes */
    private function room(array $attributes = []): Room
    {
        return Room::create($attributes + ['number' => 'EMP-99', 'name' => 'Empirical guest room', 'floor' => 1, 'type' => 'Classic Room', 'status' => 'available', 'base_rate_3h' => 395, 'base_rate_4h' => 525, 'base_rate_6h' => 790, 'base_rate_12h' => 975, 'base_rate_24h' => 1700, 'base_rate_promo' => 500]);
    }

    private function item(float $price): PosItem
    {
        return PosItem::create(['name' => 'Empirical bottled drink', 'category' => 'Beverages', 'price' => $price, 'stock_quantity' => 50, 'is_tracked' => true, 'is_available' => true, 'is_retired' => false, 'kitchen_hours_only' => false]);
    }

    /** @param array<string, mixed> $extra */
    private function checkIn(Room $room, string $tier, array $extra = []): Folio
    {
        $this->post(route('checkin.store'), $extra + ['operation_key' => (string) Str::uuid(), 'room_id' => $room->id, 'rate_tier' => $tier, 'headcount' => 2])->assertSessionHasNoErrors();

        return Folio::where('room_id', $room->id)->sole();
    }

    private function approveAndApply(ApprovalRequest $approval, User $owner, User $handler): void
    {
        $this->actingAs($owner)->post(route('approvals.review', $approval), ['decision' => 'approve', 'note' => 'Independent cash book verified'])->assertSessionHasNoErrors();
        $payload = ['operation_key' => (string) Str::uuid(), 'cash_handler_id' => $handler->id];
        $this->post(route('approvals.execute', $approval), $payload)->assertSessionHasNoErrors();
        $this->post(route('approvals.execute', $approval), $payload)->assertSessionHasNoErrors();
        $this->actingAs($handler);
    }

    private function at(string $time): void
    {
        $this->travelTo(CarbonImmutable::parse($time, 'Asia/Manila'));
    }
}
