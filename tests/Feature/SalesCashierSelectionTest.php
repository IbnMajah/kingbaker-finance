<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\HrCashier;
use App\Models\Sale;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SalesCashierSelectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_sale_forms_offer_active_hr_cashiers(): void
    {
        $user = User::factory()->create(['owner' => true]);
        $branch = Branch::create(['name' => 'Central', 'location' => 'Accra']);
        $shift = Shift::create(['name' => 'Morning', 'start_time' => '06:00', 'end_time' => '14:00', 'active' => true]);

        $active = HrCashier::create([
            'employee_id' => 'EMP-1',
            'name' => 'Ama Mensah',
            'status' => 'active',
            'branch_id' => $branch->id,
        ]);
        HrCashier::create([
            'employee_id' => 'EMP-2',
            'name' => 'Inactive Cashier',
            'status' => 'inactive',
            'branch_id' => $branch->id,
        ]);

        $this->actingAs($user)
            ->withSession(['two_factor_authenticated' => true])
            ->get('/sales/create')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Sales/Create')
                ->has('cashiers', 1)
                ->where('cashiers.0.name', 'Ama Mensah')
                ->where('cashiers.0.employee_id', 'EMP-1'));

        $sale = Sale::create([
            'branch_id' => $branch->id,
            'shift_id' => $shift->id,
            'sales_date' => now()->toDateString(),
            'amount' => 100,
            'cashier' => 'Legacy Free Text',
        ]);

        $this->actingAs($user)
            ->withSession(['two_factor_authenticated' => true])
            ->get("/sales/{$sale->id}/edit")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Sales/Edit')
                ->has('cashiers', 1)
                ->where('sale.cashier', 'Legacy Free Text')
                ->where('cashiers.0.id', $active->id));
    }

    public function test_sale_cashier_must_be_a_synced_hr_cashier(): void
    {
        $user = User::factory()->create(['owner' => true]);
        $branch = Branch::create(['name' => 'Central', 'location' => 'Accra']);
        $shift = Shift::create(['name' => 'Morning', 'start_time' => '06:00', 'end_time' => '14:00', 'active' => true]);
        $cashier = HrCashier::create([
            'employee_id' => 'EMP-1',
            'name' => 'Ama Mensah',
            'status' => 'active',
            'branch_id' => $branch->id,
        ]);

        $payload = [
            'branch_id' => $branch->id,
            'shift_id' => $shift->id,
            'sales_date' => now()->toDateString(),
            'amount' => 50,
            'cash_amount' => 50,
        ];

        $this->actingAs($user)
            ->withSession(['two_factor_authenticated' => true])
            ->from('/sales/create')
            ->post('/sales', array_merge($payload, ['cashier' => 'Typed By Hand']))
            ->assertRedirect('/sales/create')
            ->assertSessionHasErrors(['hr_cashier_id', 'cashier']);

        $this->actingAs($user)
            ->withSession(['two_factor_authenticated' => true])
            ->from('/sales/create')
            ->post('/sales', array_merge($payload, [
                'hr_cashier_id' => $cashier->id,
                'cashier' => 'Typed By Hand',
            ]))
            ->assertRedirect('/sales/create')
            ->assertSessionHasErrors('cashier');

        $inactive = HrCashier::create([
            'employee_id' => 'EMP-2',
            'name' => 'Inactive Cashier',
            'status' => 'inactive',
            'branch_id' => $branch->id,
        ]);

        $this->actingAs($user)
            ->withSession(['two_factor_authenticated' => true])
            ->from('/sales/create')
            ->post('/sales', array_merge($payload, [
                'hr_cashier_id' => $inactive->id,
                'cashier' => 'Inactive Cashier',
            ]))
            ->assertRedirect('/sales/create')
            ->assertSessionHasErrors(['hr_cashier_id', 'cashier']);

        $this->actingAs($user)
            ->withSession(['two_factor_authenticated' => true])
            ->from('/sales/create')
            ->post('/sales', array_merge($payload, [
                'hr_cashier_id' => $cashier->id,
                'cash_amount' => '50.25',
            ]))
            ->assertRedirect('/sales/create')
            ->assertSessionHasErrors('cash_amount');

        $this->actingAs($user)
            ->withSession(['two_factor_authenticated' => true])
            ->post('/sales', array_merge($payload, [
                'hr_cashier_id' => $cashier->id,
                'cashier' => 'Ama Mensah',
            ]))
            ->assertRedirect('/sales');

        $this->assertDatabaseHas('sales', [
            'branch_id' => $branch->id,
            'hr_cashier_id' => $cashier->id,
            'cashier' => 'Ama Mensah',
        ]);
    }

    public function test_editing_a_sale_can_keep_a_historical_cashier_name(): void
    {
        $user = User::factory()->create(['owner' => true]);
        $branch = Branch::create(['name' => 'Central', 'location' => 'Accra']);
        $shift = Shift::create(['name' => 'Morning', 'start_time' => '06:00', 'end_time' => '14:00', 'active' => true]);
        $sale = Sale::create([
            'branch_id' => $branch->id,
            'shift_id' => $shift->id,
            'sales_date' => now()->toDateString(),
            'amount' => 75,
            'cashier' => 'Old Paper Name',
        ]);

        $this->actingAs($user)
            ->withSession(['two_factor_authenticated' => true])
            ->put("/sales/{$sale->id}", [
                'branch_id' => $branch->id,
                'shift_id' => $shift->id,
                'sales_date' => now()->toDateString(),
                'amount' => 75,
                'cashier' => 'Old Paper Name',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('sales', [
            'id' => $sale->id,
            'cashier' => 'Old Paper Name',
        ]);
    }

    public function test_shortage_entry_lists_only_hr_cashiers_and_splits_the_shortage(): void
    {
        $user = User::factory()->create(['owner' => true]);
        $branch = Branch::create(['name' => 'Central', 'location' => 'Accra']);
        $shift = Shift::create(['name' => 'Morning', 'start_time' => '06:00', 'end_time' => '14:00', 'active' => true]);
        $cashiers = collect(['Ama', 'Kofi', 'Esi'])->map(fn (string $name, int $index) => HrCashier::create([
            'employee_id' => 'EMP-'.($index + 1),
            'name' => $name,
            'status' => 'active',
            'role' => 'cashier',
            'branch_id' => $branch->id,
        ]));
        HrCashier::create([
            'employee_id' => 'SUP-1',
            'name' => 'Shift Supervisor',
            'status' => 'active',
            'role' => 'supervisor',
            'branch_id' => $branch->id,
        ]);

        $this->actingAs($user)
            ->withSession(['two_factor_authenticated' => true])
            ->get('/sales/create')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Sales/Create')
                ->has('shortageCashiers', 3)
                ->where('shortageCashiers.0.name', 'Ama')
                ->has('cashiers', 3));

        $this->actingAs($user)
            ->withSession(['two_factor_authenticated' => true])
            ->post('/sales', [
                'branch_id' => $branch->id,
                'shift_id' => $shift->id,
                'sales_date' => now()->toDateString(),
                'amount' => 0,
                'total_amount' => 0,
                'cash_amount' => 0,
                'hr_cashier_id' => $cashiers[0]->id,
                'cashier' => 'Ama',
                'expected_total' => 3000,
                'cashier_ids' => $cashiers->pluck('id')->all(),
            ])
            ->assertRedirect('/sales');

        $this->assertDatabaseCount('cashier_reconciliation_allocations', 3);
        foreach ($cashiers as $cashier) {
            $this->assertDatabaseHas('cashier_reconciliation_allocations', [
                'hr_cashier_id' => $cashier->id,
                'allocated_amount' => 1000,
            ]);
        }
    }

    public function test_shortage_dropdown_refreshes_cashiers_from_hr(): void
    {
        config(['services.hr.base_url' => 'https://hr.test', 'services.hr.token' => 'secret']);
        $user = User::factory()->create(['owner' => true]);
        HrCashier::create([
            'employee_id' => 'OLD-1',
            'name' => 'Cached Cashier',
            'status' => 'active',
            'role' => 'cashier',
        ]);
        Http::fake(['hr.test/*' => Http::response(['data' => [[
            'employee_id' => 'EMP-NEW',
            'name' => 'New Cashier',
            'status' => 'active',
            'role' => 'Cashier',
        ]]], 200)]);

        $this->actingAs($user)
            ->withSession(['two_factor_authenticated' => true])
            ->get('/sales/create')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('shortageCashiers', 1)
                ->where('shortageCashiers.0.name', 'New Cashier')
                ->where('shortageCashiers.0.employee_id', 'EMP-NEW'));

        Http::assertSent(function ($request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return str_contains($request->url(), '/api/v1/integration/cashiers')
                && ($query['role'] ?? null) === 'Cashier';
        });
    }
}
