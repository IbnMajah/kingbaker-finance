<?php

namespace App\Services;

use App\Models\CashierReconciliation;
use App\Models\HrCashier;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CashierShortageAllocator
{
    public function __construct(private readonly CashierVarianceCalculator $calculator)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'cashier_ids' => ['nullable', 'array'],
            'cashier_ids.*' => [
                'integer',
                'distinct',
                Rule::exists('hr_cashiers', 'id')->where(fn ($query) => $query
                    ->where('status', 'active')
                    ->where('role', 'cashier')),
            ],
        ];
    }

    /**
     * @param  list<int|string>|null  $hrCashierIds
     */
    public function sync(CashierReconciliation $reconciliation, ?array $hrCashierIds): void
    {
        if (! $reconciliation->isMutable()) {
            return;
        }

        if ($reconciliation->classification !== 'shortage') {
            $this->deleteAllocations($reconciliation);

            return;
        }

        if ($hrCashierIds === []) {
            throw ValidationException::withMessages([
                'cashier_ids' => 'Select at least one cashier for this shortage.',
            ]);
        }

        if ($hrCashierIds === null) {
            $hrCashierIds = $reconciliation->allocations()->orderBy('id')->pluck('hr_cashier_id')->all();
        }

        if ($hrCashierIds === []) {
            $hrCashierIds = [$reconciliation->hr_cashier_id];
        }

        $ids = array_values(array_unique(array_filter(array_map(
            fn ($id) => (int) $id,
            $hrCashierIds
        ))));

        if ($ids === []) {
            throw ValidationException::withMessages([
                'cashier_ids' => 'Select at least one cashier for this shortage.',
            ]);
        }

        $cashiers = HrCashier::query()
            ->active()
            ->where('role', 'cashier')
            ->whereIn('id', $ids)
            ->get()
            ->sortBy(fn (HrCashier $cashier) => array_search($cashier->id, $ids, true))
            ->values();

        if ($cashiers->count() !== count($ids)) {
            throw ValidationException::withMessages([
                'cashier_ids' => 'Each selected person must be an active cashier from HR.',
            ]);
        }

        $shares = $this->calculator->splitEqually((string) $reconciliation->calculated_variance, $cashiers->count());

        $this->deleteAllocations($reconciliation);

        foreach ($cashiers as $index => $cashier) {
            $reconciliation->allocations()->create([
                'hr_cashier_id' => $cashier->id,
                'cashier_employee_id' => $cashier->employee_id,
                'cashier_name' => $cashier->name,
                'allocated_amount' => $shares[$index],
                'source_reference' => (string) Str::uuid(),
            ]);
        }
    }

    private function deleteAllocations(CashierReconciliation $reconciliation): void
    {
        $reconciliation->allocations()->get()->each->delete();
    }
}
