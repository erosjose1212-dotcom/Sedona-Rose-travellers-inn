<?php

namespace Tests\Feature;

use App\Models\ApprovalRequest;
use App\Models\Expense;
use App\Models\Folio;
use App\Models\Room;
use App\Models\Shift;
use App\Models\User;
use App\Services\DiscountService;
use App\Services\FinancialSummaryService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CashFlowAndDiscountRemediationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['sedona.continuous_shift_enabled' => true]);
        $this->travelTo('2026-11-29 10:00:00');
        $this->seed(DatabaseSeeder::class);
        $this->owner = User::where('email', 'owner@sedonapms.com')->firstOrFail();
        $this->cashier = User::where('email', 'pau@sedonapms.com')->firstOrFail();
    }

    public function test_admin_executed_cash_drop_and_expense_reversal_reconcile_with_cashiers_shift(): void
    {
        $shift = Shift::create(['opened_by' => $this->cashier->id, 'opened_at' => now()->subHour(), 'shift_date' => today(), 'shift_type' => 'day', 'opening_float' => 1000]);
        $room = Room::where('is_staff_quarters', false)->firstOrFail();

        $this->actingAs($this->cashier)->post(route('checkin.store'), [
            'operation_key' => (string) Str::uuid(), 'room_id' => $room->id, 'rate_tier' => '4h', 'headcount' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $folio = Folio::where('room_id', $room->id)->where('status', 'active')->sole();

        $this->post(route('folios.deposit.collect', $folio), [
            'operation_key' => (string) Str::uuid(), 'amount' => 1000, 'payment_method' => 'cash',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->post(route('shifts.expense.store'), [
            'operation_key' => (string) Str::uuid(), 'description' => 'Drawer petty out', 'category' => 'other', 'amount' => 200,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $expense = Expense::latest('id')->firstOrFail();

        // Cashier requests a cash drop; owner approves AND executes it.
        $this->post(route('approvals.store'), [
            'operation_key' => (string) Str::uuid(), 'kind' => 'cash_drop', 'source_id' => $shift->id,
            'reason' => 'Mid-shift safe drop', 'payload' => ['amount' => 300, 'destination' => 'safe', 'reference' => 'DROP-001'],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $dropApproval = ApprovalRequest::latest('id')->firstOrFail();

        $this->actingAs($this->owner)->post(route('approvals.review', $dropApproval), ['decision' => 'approve', 'note' => 'Verified'])->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->post(route('approvals.execute', $dropApproval), ['operation_key' => (string) Str::uuid()])->assertSessionHasNoErrors();

        // Cashier's operatorShift MUST reflect the -300 cash drop even though owner executed it.
        $summary = app(FinancialSummaryService::class)->operatorShift($shift, $this->cashier, now()->startOfDay(), now()->endOfDay());
        $this->assertSame(1000.0, $summary['cashSales']);
        $this->assertSame(200.0, $summary['drawerExpenses']);
        $this->assertSame(-300.0, (float) $summary['cashMovements']->sum('amount'));
        $this->assertSame(500.0, $summary['netCash']);

        // Reverse the expense as owner; shift total_expenses must drop back to 0 and credit original cashier.
        $this->actingAs($this->owner)->delete(route('admin.accounting.expenses.delete', $expense), [
            'operation_key' => (string) Str::uuid(), 'reason' => 'Returned cash', 'evidence_reference' => 'REV-001',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $revApproval = ApprovalRequest::latest('id')->firstOrFail();
        $admin = User::where('email', 'admin1@sedonapms.com')->firstOrFail();
        $this->actingAs($admin)->post(route('approvals.review', $revApproval), ['decision' => 'approve', 'note' => 'OK'])->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('approvals.execute', $revApproval), ['operation_key' => (string) Str::uuid()])->assertSessionHasNoErrors();

        $this->assertSame('0.00', $shift->fresh()->total_expenses);
        $after = app(FinancialSummaryService::class)->operatorShift($shift, $this->cashier, now()->startOfDay(), now()->endOfDay());
        $this->assertSame(0.0, $after['drawerExpenses']);
        $this->assertSame(700.0, $after['netCash']);
    }

    public function test_four_hour_and_promo_discounts_apply_and_can_be_updated_in_admin(): void
    {
        $this->assertSame(105.0, DiscountService::getDiscountAmount('SENIOR', 'Classic Room', '4h'));
        $this->assertSame(125.0, DiscountService::getDiscountAmount('PWD', 'Premium Room', '4h'));
        $this->assertSame(165.0, DiscountService::getDiscountAmount('SENIOR', 'VIP Suite Room', '4h'));
        $this->assertSame(50.0, DiscountService::getDiscountAmount('DC', 'Classic Room', '4h'));
        $this->assertSame(79.0, DiscountService::getDiscountAmount('SENIOR', 'Classic Room', 'promo'));

        $this->actingAs($this->owner)->post(route('admin.discounts.update'), [
            'discount_type' => 'SENIOR', 'room_tier' => 'CLASSIC',
            'amounts' => ['3h' => 79, '4h' => 110, '6h' => 158, '12h' => 195, '24h' => 340, 'promo' => 150],
            'reason' => 'Configure 4h and promo rates',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(110.0, DiscountService::getDiscountAmount('SENIOR', 'Classic Room', '4h'));
        $this->assertSame(150.0, DiscountService::getDiscountAmount('SENIOR', 'Classic Room', 'promo'));
    }

    public function test_saving_checkout_draft_does_not_persist_live_overtime_on_active_folio(): void
    {
        $room = Room::where('is_staff_quarters', false)->firstOrFail();
        $this->actingAs($this->cashier)->post(route('checkin.store'), [
            'operation_key' => (string) Str::uuid(), 'room_id' => $room->id, 'rate_tier' => '3h', 'headcount' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $folio = Folio::where('room_id', $room->id)->where('status', 'active')->sole();

        $this->travel(5)->hours();
        $this->postJson(route('folios.deposit', $folio), ['payment_method' => 'cash', 'cash_tendered' => 500])->assertOk();

        $this->assertSame(0, (int) $folio->fresh()->overtime_hours);
    }
}
