<?php

namespace Tests\Feature;

use App\Jobs\ProcessCashierVarianceOutbox;
use App\Models\Branch;
use App\Models\CashierReconciliation;
use App\Models\CashierVarianceLedgerEntry;
use App\Models\HrCashier;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Sale;
use App\Models\Shift;
use App\Models\User;
use App\Services\CashierVarianceCalculator;
use App\Services\CashierVarianceWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class CashierVarianceTest extends TestCase
{
    use RefreshDatabase;

    public function test_expected_minus_actual_matches_the_pos_surplus(): void
    {
        $result = app(CashierVarianceCalculator::class)->calculate('46250.00', '46310.00');

        $this->assertSame('-60.00', $result['amount']);
        $this->assertSame('surplus', $result['classification']);
    }

    public function test_positive_variance_is_a_shortage(): void
    {
        $result = app(CashierVarianceCalculator::class)->calculate('100.00', '80.00');

        $this->assertSame('20.00', $result['amount']);
        $this->assertSame('shortage', $result['classification']);
    }

    public function test_recording_a_sale_creates_a_calculated_cashier_variance(): void
    {
        $user = User::factory()->create(['owner' => true]);
        [$branch, $shift, $cashier] = $this->makeCashierFixtures();

        $this->actingAs($user)
            ->withSession(['two_factor_authenticated' => true])
            ->post('/sales', [
                'branch_id' => $branch->id,
                'shift_id' => $shift->id,
                'sales_date' => now()->toDateString(),
                'amount' => 80,
                'cash_amount' => 100,
                'hr_cashier_id' => $cashier->id,
                'expected_total' => 80,
            ])
            ->assertRedirect('/sales');

        $sale = Sale::firstOrFail();
        $this->assertSame('100.00', $sale->total_amount);
        $this->assertSame('80.00', $sale->expected_total);
        $this->assertDatabaseHas('cashier_reconciliations', [
            'sale_id' => $sale->id,
            'hr_cashier_id' => $cashier->id,
            'expected_total' => 80,
            'actual_total' => 100,
            'calculated_variance' => -20,
            'classification' => 'surplus',
            'status' => 'draft',
        ]);
    }

    public function test_approval_posts_an_immutable_ledger_entry_and_queues_shortage_for_hr(): void
    {
        Bus::fake();
        [$reconciliation, $creator, $approver] = $this->makeReconciliation('20.00', 'shortage');

        app(CashierVarianceWorkflow::class)->approve($reconciliation, $approver);

        $reconciliation->refresh();
        $this->assertSame('approved', $reconciliation->status);
        $this->assertDatabaseHas('cashier_variance_ledger_entries', [
            'cashier_reconciliation_id' => $reconciliation->id,
            'entry_type' => 'shortage',
            'variance_amount' => 20,
        ]);
        $this->assertDatabaseHas('cashier_variance_outbox', [
            'cashier_reconciliation_id' => $reconciliation->id,
            'event_type' => 'shortage.created',
            'status' => 'pending',
        ]);
        Bus::assertNothingDispatched();

        $entry = CashierVarianceLedgerEntry::firstOrFail();
        $this->expectException(LogicException::class);
        $entry->update(['reason' => 'Tampered']);
    }

    public function test_surplus_is_not_sent_to_hr(): void
    {
        Bus::fake();
        [$reconciliation, , $approver] = $this->makeReconciliation('-60.00', 'surplus');

        app(CashierVarianceWorkflow::class)->approve($reconciliation, $approver);

        $this->assertDatabaseHas('cashier_variance_ledger_entries', [
            'cashier_reconciliation_id' => $reconciliation->id,
            'entry_type' => 'surplus',
            'variance_amount' => -60,
        ]);
        $this->assertDatabaseCount('cashier_variance_outbox', 0);
        Bus::assertNothingDispatched();
    }

    public function test_approved_reconciliation_values_are_immutable(): void
    {
        Bus::fake();
        [$reconciliation, , $approver] = $this->makeReconciliation('-60.00', 'surplus');
        app(CashierVarianceWorkflow::class)->approve($reconciliation, $approver);

        $this->expectException(LogicException::class);
        $reconciliation->fresh()->update(['actual_total' => '1.00']);
    }

    public function test_outbox_event_can_retry_safely_after_hr_failure(): void
    {
        Bus::fake();
        config([
            'services.hr.base_url' => 'https://hr.test',
            'services.hr.token' => 'service-token',
        ]);
        [$reconciliation, , $approver] = $this->makeReconciliation('20.00', 'shortage');
        app(CashierVarianceWorkflow::class)->approve($reconciliation, $approver);
        $event = $reconciliation->outboxEvents()->firstOrFail();

        Http::fakeSequence()
            ->push(['message' => 'Unavailable'], 503)
            ->push(['data' => ['id' => 'HR-42']], 200);
        try {
            (new ProcessCashierVarianceOutbox($event->id))->handle();
            $this->fail('Expected the HR request to fail.');
        } catch (\RuntimeException) {
            $this->assertDatabaseHas('cashier_variance_outbox', [
                'id' => $event->id,
                'status' => 'pending',
                'attempts' => 1,
            ]);
        }

        (new ProcessCashierVarianceOutbox($event->id))->handle();

        $this->assertDatabaseHas('cashier_variance_outbox', [
            'id' => $event->id,
            'status' => 'processed',
            'attempts' => 2,
            'external_reference' => 'HR-42',
        ]);
    }

    public function test_reversal_creates_an_offsetting_entry_without_changing_the_original(): void
    {
        Bus::fake();
        [$reconciliation, , $approver] = $this->makeReconciliation('-60.00', 'surplus');
        $workflow = app(CashierVarianceWorkflow::class);
        $workflow->approve($reconciliation, $approver);
        $original = CashierVarianceLedgerEntry::firstOrFail();

        $workflow->reverse($reconciliation->fresh(), $approver, 'Receipt entered twice');

        $this->assertDatabaseHas('cashier_variance_ledger_entries', [
            'reverses_entry_id' => $original->id,
            'entry_type' => 'surplus_reversal',
            'variance_amount' => 60,
        ]);
        $this->assertSame('reversed', $reconciliation->fresh()->status);
        $this->assertSame('-60.00', $original->fresh()->variance_amount);
    }

    public function test_staff_cannot_self_approve(): void
    {
        [$reconciliation] = $this->makeReconciliation('20.00', 'shortage');
        $staff = User::factory()->create([
            'owner' => false,
            'role' => 'staff',
        ]);
        $reconciliation->update(['created_by' => $staff->id]);

        try {
            app(CashierVarianceWorkflow::class)->approve($reconciliation->fresh(), $staff);
            $this->fail('Expected staff self-approval to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertSame('You cannot approve a cash shortage you entered.', $exception->getMessage());
        }

        $this->assertSame('submitted', $reconciliation->fresh()->status);
    }

    public function test_admin_cannot_approve_own_shortage(): void
    {
        Bus::fake();
        [$reconciliation, $admin] = $this->makeReconciliation('20.00', 'shortage');

        $this->actingAs($admin)
            ->withSession(['two_factor_authenticated' => true])
            ->from("/cashier-variances/{$reconciliation->id}")
            ->put("/cashier-variances/{$reconciliation->id}/approve")
            ->assertRedirect("/cashier-variances/{$reconciliation->id}")
            ->assertSessionHas('error', 'You cannot approve a cash shortage you entered.');

        $this->assertSame('submitted', $reconciliation->fresh()->status);
        $this->assertNull($reconciliation->fresh()->approved_by);
    }

    public function test_accountant_can_approve_a_shortage_entered_by_someone_else(): void
    {
        Bus::fake();
        [$reconciliation, , $approver] = $this->makeReconciliation('20.00', 'shortage');
        $accountant = $this->accountant($reconciliation->branch_id);
        $reconciliation->update(['created_by' => $approver->id]);

        $this->actingAs($accountant)
            ->withSession(['two_factor_authenticated' => true])
            ->put("/cashier-variances/{$reconciliation->id}/approve")
            ->assertSessionHas('success');

        $this->assertSame('approved', $reconciliation->fresh()->status);
        $this->assertSame($accountant->id, $reconciliation->fresh()->approved_by);
        $this->assertDatabaseHas('cashier_variance_ledger_entries', [
            'cashier_reconciliation_id' => $reconciliation->id,
            'entry_type' => 'shortage',
            'variance_amount' => 20,
        ]);
    }

    public function test_accountant_cannot_approve_a_shortage_they_entered(): void
    {
        [$reconciliation] = $this->makeReconciliation('20.00', 'shortage');
        $accountant = $this->accountant($reconciliation->branch_id);
        $reconciliation->update(['created_by' => $accountant->id]);

        $this->actingAs($accountant)
            ->withSession(['two_factor_authenticated' => true])
            ->from("/cashier-variances/{$reconciliation->id}")
            ->put("/cashier-variances/{$reconciliation->id}/approve")
            ->assertSessionHas('error', 'You cannot approve a cash shortage you entered.');

        $this->assertSame('submitted', $reconciliation->fresh()->status);
    }

    public function test_shortage_is_divided_equally_and_sent_to_hr_per_cashier(): void
    {
        Bus::fake();
        config([
            'services.hr.base_url' => 'https://hr.test',
            'services.hr.token' => 'service-token',
        ]);
        [$reconciliation, , $approver] = $this->makeReconciliation('3000.00', 'shortage');
        [$branch, $shift] = [$reconciliation->branch, $reconciliation->shift];
        $second = HrCashier::create([
            'employee_id' => 'KB-2',
            'name' => 'Second Cashier',
            'status' => 'active',
            'role' => 'cashier',
            'branch_id' => $branch->id,
            'default_shift_id' => $shift->id,
        ]);
        $third = HrCashier::create([
            'employee_id' => 'KB-3',
            'name' => 'Third Cashier',
            'status' => 'active',
            'role' => 'cashier',
            'branch_id' => $branch->id,
            'default_shift_id' => $shift->id,
        ]);
        HrCashier::create([
            'employee_id' => 'SUP-1',
            'name' => 'Shift Supervisor',
            'status' => 'active',
            'role' => 'supervisor',
            'branch_id' => $branch->id,
        ]);

        $reconciliation->update(['status' => 'draft']);
        app(\App\Services\CashierShortageAllocator::class)->sync($reconciliation->fresh(), [
            $reconciliation->hr_cashier_id,
            $second->id,
            $third->id,
        ]);
        $reconciliation->update(['status' => 'submitted']);

        $this->assertDatabaseHas('cashier_reconciliation_allocations', [
            'cashier_reconciliation_id' => $reconciliation->id,
            'hr_cashier_id' => $second->id,
            'allocated_amount' => 1000,
        ]);
        $this->assertSame('3000.00', number_format(
            (float) $reconciliation->allocations()->sum('allocated_amount'),
            2,
            '.',
            ''
        ));

        app(CashierVarianceWorkflow::class)->approve($reconciliation->fresh(), $approver);

        $this->assertSame(3, CashierVarianceLedgerEntry::query()->where('entry_type', 'shortage')->count());
        $this->assertDatabaseHas('cashier_variance_ledger_entries', [
            'hr_cashier_id' => $third->id,
            'variance_amount' => 1000,
        ]);

        Http::fake(['hr.test/*' => Http::response(['data' => ['id' => 'HR-1']], 200)]);
        $event = $reconciliation->outboxEvents()->firstOrFail();
        (new ProcessCashierVarianceOutbox($event->id))->handle();

        Http::assertSentCount(3);
        $references = $reconciliation->allocations()->orderBy('id')->pluck('source_reference')->all();
        $sentReferences = [];
        foreach (Http::recorded() as [$request]) {
            $body = $request->data();
            $this->assertTrue(Str::isUuid($body['source_reference']));
            $this->assertSame($reconciliation->uuid, $body['parent_source_reference']);
            $this->assertSame('1000.00', number_format((float) $body['amount'], 2, '.', ''));
            $sentReferences[] = $body['source_reference'];
        }
        $this->assertSame($references, $sentReferences);
        $this->assertSame('processed', $event->fresh()->status);

        app(CashierVarianceWorkflow::class)->reverse(
            $reconciliation->fresh(),
            $approver,
            'Split entered on the wrong shift'
        );
        $reversal = $reconciliation->outboxEvents()->where('event_type', 'shortage.reversed')->firstOrFail();
        $this->assertSame($references, $reversal->payload['source_references']);
    }

    public function test_manager_can_approve_own_surplus(): void
    {
        Bus::fake();
        [$reconciliation] = $this->makeReconciliation('-60.00', 'surplus');
        $manager = User::factory()->create([
            'owner' => false,
            'role' => 'manager',
        ]);
        $reconciliation->update(['created_by' => $manager->id]);

        app(CashierVarianceWorkflow::class)->approve($reconciliation->fresh(), $manager);

        $this->assertSame('approved', $reconciliation->fresh()->status);
        $this->assertSame($manager->id, $reconciliation->fresh()->approved_by);
        $this->assertDatabaseCount('cashier_variance_outbox', 0);
    }

    public function test_duplicate_sale_reconciliation_is_rejected(): void
    {
        [$existing, $creator] = $this->makeReconciliation('20.00', 'shortage');

        $this->actingAs($creator)
            ->withSession(['two_factor_authenticated' => true])
            ->from('/cashier-variances/create')
            ->post('/cashier-variances', [
                'sale_id' => $existing->sale_id,
                'expected_total' => '80.00',
                'submit' => true,
            ])
            ->assertRedirect('/cashier-variances/create')
            ->assertSessionHasErrors('sale_id');

        $this->assertDatabaseCount('cashier_reconciliations', 1);
    }

    public function test_cashier_show_page_includes_sales_and_ledger(): void
    {
        Bus::fake();
        [$reconciliation, , $approver] = $this->makeReconciliation('20.00', 'shortage');
        app(CashierVarianceWorkflow::class)->approve($reconciliation, $approver);

        $this->actingAs($approver)
            ->withSession(['two_factor_authenticated' => true])
            ->get("/cashiers/{$reconciliation->hr_cashier_id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Cashiers/Show')
                ->where('cashier.employee_id', 'KB-0817-0042')
                ->has('sales.data', 1)
                ->has('ledger.data', 1)
                ->where('summary.sales_count', 1));
    }

    public function test_odd_shortage_cents_stay_with_the_total(): void
    {
        $shares = app(CashierVarianceCalculator::class)->splitEqually('10.00', 3);

        $this->assertSame(['3.34', '3.33', '3.33'], $shares);
        $this->assertSame(1000, array_sum(array_map(
            fn (string $share) => (int) round((float) $share * 100),
            $shares
        )));
    }

    private function accountant(int $branchId): User
    {
        $approve = Permission::create([
            'name' => 'approve_cashier_variances',
            'display_name' => 'Approve Cashier Variances',
            'module' => 'finance',
            'action' => 'approve',
            'active' => true,
        ]);
        $role = Role::create([
            'name' => 'accountant',
            'display_name' => 'Accountant',
            'description' => 'Accountant',
            'active' => true,
        ]);
        $role->permissions()->attach($approve);
        $user = User::factory()->create([
            'owner' => false,
            'role' => 'accountant',
            'branch_id' => $branchId,
        ]);
        $user->roles()->attach($role);

        return $user;
    }

    /**
     * @return array{CashierReconciliation, User, User}
     */
    private function makeReconciliation(string $variance, string $classification): array
    {
        [$branch, $shift, $cashier] = $this->makeCashierFixtures();
        $creator = User::factory()->create(['owner' => true]);
        $approver = User::factory()->create(['owner' => true]);
        $sale = Sale::create([
            'branch_id' => $branch->id,
            'shift_id' => $shift->id,
            'hr_cashier_id' => $cashier->id,
            'sales_date' => today(),
            'amount' => $classification === 'shortage' ? 80 : 46310,
            'total_amount' => $classification === 'shortage' ? 100 : 46250,
            'expected_total' => $classification === 'shortage' ? 80 : 46310,
            'cashier' => $cashier->name,
        ]);

        $reconciliation = CashierReconciliation::create([
            'uuid' => (string) Str::uuid(),
            'sale_id' => $sale->id,
            'hr_cashier_id' => $cashier->id,
            'branch_id' => $branch->id,
            'shift_id' => $shift->id,
            'cashier_employee_id' => $cashier->employee_id,
            'cashier_name' => $cashier->name,
            'branch_name' => $branch->name,
            'shift_name' => $shift->name,
            'till_number' => 'SALE-'.$sale->id,
            'pos_reference' => 'SALE-'.$sale->id,
            'business_date' => today(),
            'closed_at' => now(),
            'expected_total' => $classification === 'shortage' ? '100.00' : '46250.00',
            'actual_total' => $classification === 'shortage' ? '80.00' : '46310.00',
            'calculated_variance' => $variance,
            'classification' => $classification,
            'status' => 'submitted',
            'created_by' => $creator->id,
            'verified_by' => $creator->id,
            'submitted_at' => now(),
        ]);

        return [$reconciliation, $creator, $approver];
    }

    /**
     * @return array{Branch, Shift, HrCashier}
     */
    private function makeCashierFixtures(): array
    {
        $branch = Branch::create([
            'name' => 'Turntable',
            'location' => 'Turntable',
            'active' => true,
        ]);
        $shift = Shift::create([
            'name' => 'Afternoon',
            'start_time' => '14:00',
            'end_time' => '22:00',
            'active' => true,
        ]);
        $cashier = HrCashier::create([
            'employee_id' => 'KB-0817-0042',
            'name' => 'Test Cashier',
            'status' => 'active',
            'branch_id' => $branch->id,
            'default_shift_id' => $shift->id,
            'last_seen_at' => now(),
            'last_synced_at' => now(),
        ]);

        return [$branch, $shift, $cashier];
    }
}
