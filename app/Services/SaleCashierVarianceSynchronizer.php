<?php

namespace App\Services;

use App\Models\CashierReconciliation;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Support\Str;

class SaleCashierVarianceSynchronizer
{
    public function __construct(
        private readonly CashierVarianceCalculator $calculator,
        private readonly CashierShortageAllocator $allocator,
    ) {
    }

    /**
     * @param  list<int|string>|null  $cashierIds
     */
    public function sync(Sale $sale, User $actor, ?array $cashierIds = null): ?CashierReconciliation
    {
        $sale->loadMissing(['branch', 'shift', 'hrCashier', 'reconciliation']);
        $existing = $sale->reconciliation;

        if (! $sale->hr_cashier_id || $sale->expected_total === null || ! $sale->hrCashier || ! $sale->branch || ! $sale->shift) {
            if ($existing?->isMutable()) {
                $existing->delete();
                $sale->unsetRelation('reconciliation');

                return null;
            }

            return $existing;
        }
        if ($existing && ! $existing->isMutable()) {
            return $existing;
        }

        $expected = $this->calculator->format((string) $sale->expected_total);
        $actual = $this->calculator->format((string) $sale->total_amount);
        $calculation = $this->calculator->calculate($expected, $actual);
        $reference = 'SALE-'.$sale->id;
        $cashier = $sale->hrCashier;

        $attributes = [
            'hr_cashier_id' => $cashier->id,
            'branch_id' => $sale->branch_id,
            'shift_id' => $sale->shift_id,
            'cashier_employee_id' => $cashier->employee_id,
            'cashier_name' => $cashier->name,
            'branch_name' => $sale->branch->name,
            'shift_name' => $sale->shift->name,
            'till_number' => $reference,
            'pos_reference' => $reference,
            'business_date' => $sale->sales_date,
            'closed_at' => $existing?->closed_at ?? now(),
            'expected_total' => $expected,
            'actual_total' => $actual,
            'calculated_variance' => $calculation['amount'],
            'classification' => $calculation['classification'],
        ];

        if ($existing) {
            $existing->update($attributes);
            $existing->events()->create([
                'event_type' => 'updated',
                'actor_id' => $actor->id,
                'new_values' => [
                    'expected_total' => $expected,
                    'actual_total' => $actual,
                    'variance' => $calculation['amount'],
                    'classification' => $calculation['classification'],
                ],
            ]);

            $this->allocate($existing, $cashierIds);

            return $existing;
        }

        $record = CashierReconciliation::create([
            'uuid' => (string) Str::uuid(),
            'sale_id' => $sale->id,
            ...$attributes,
            'status' => 'draft',
            'created_by' => $actor->id,
        ]);

        $record->events()->create([
            'event_type' => 'created',
            'actor_id' => $actor->id,
            'new_values' => [
                'sale_id' => $sale->id,
                'status' => 'draft',
                'variance' => $record->calculated_variance,
                'classification' => $record->classification,
            ],
        ]);

        $this->allocate($record, $cashierIds);

        return $record;
    }

    /**
     * @param  list<int|string>|null  $cashierIds
     */
    private function allocate(CashierReconciliation $record, ?array $cashierIds): void
    {
        if (! $record->isMutable()) {
            return;
        }

        $this->allocator->sync($record, $cashierIds);
    }
}
