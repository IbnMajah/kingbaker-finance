<?php

namespace App\Services;

use App\Models\CashierReconciliation;
use App\Models\CashierVarianceLedgerEntry;
use App\Models\CashierVarianceOutbox;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class CashierVarianceWorkflow
{
    public function approve(
        CashierReconciliation $reconciliation,
        User $actor,
        ?string $comment = null
    ): void
    {
        DB::transaction(function () use ($reconciliation, $actor, $comment): void {
            $locked = CashierReconciliation::query()->lockForUpdate()->findOrFail($reconciliation->id);

            if ($locked->status !== 'submitted') {
                throw new RuntimeException('Only submitted reconciliations can be approved.');
            }

            if ((int) $locked->created_by === (int) $actor->id) {
                if ($locked->classification === 'shortage' || ! $actor->isAdminOrManager()) {
                    throw new RuntimeException(
                        $locked->classification === 'shortage'
                            ? 'You cannot approve a cash shortage you entered.'
                            : 'You cannot approve a reconciliation you created.'
                    );
                }
            }

            $locked->update([
                'status' => 'approved',
                'approved_by' => $actor->id,
                'approved_at' => now(),
                'rejected_by' => null,
                'rejected_at' => null,
                'rejection_reason' => null,
            ]);

            $shares = $this->sharesFor($locked);

            foreach ($shares as $share) {
                CashierVarianceLedgerEntry::create([
                    'uuid' => (string) Str::uuid(),
                    'cashier_reconciliation_id' => $locked->id,
                    'hr_cashier_id' => $share['hr_cashier_id'],
                    'branch_id' => $locked->branch_id,
                    'shift_id' => $locked->shift_id,
                    'cashier_employee_id' => $share['employee_number'],
                    'cashier_name' => $share['cashier_name'],
                    'branch_name' => $locked->branch_name,
                    'shift_name' => $locked->shift_name,
                    'entry_date' => $locked->business_date,
                    'entry_type' => $locked->classification,
                    'variance_amount' => $share['amount'],
                    'reason' => $locked->comments,
                    'created_by' => $actor->id,
                ]);
            }

            $locked->events()->create([
                'event_type' => 'approved',
                'actor_id' => $actor->id,
                'reason' => $comment,
                'new_values' => [
                    'status' => 'approved',
                    'variance' => $locked->calculated_variance,
                    'allocations' => $shares,
                ],
            ]);

            if ($locked->classification === 'shortage') {
                $payload = [
                    'source_reference' => $locked->uuid,
                    'date' => $locked->business_date->toDateString(),
                    'reason' => $locked->comments ?: 'Approved cashier shortage',
                    'finance_context' => [
                        'sale_id' => $locked->sale_id,
                        'branch' => $locked->branch_name,
                        'shift' => $locked->shift_name,
                        'reference' => $locked->pos_reference,
                        'approved_at' => now()->toIso8601String(),
                    ],
                ];

                if (count($shares) === 1) {
                    $payload['employee_number'] = $shares[0]['employee_number'];
                    $payload['amount'] = $shares[0]['amount'];
                } else {
                    $payload['amount'] = $locked->calculated_variance;
                    $payload['allocations'] = array_map(function (array $share) {
                        if (! is_string($share['source_reference']) || $share['source_reference'] === '') {
                            throw new RuntimeException('Each shortage share needs a source reference.');
                        }

                        return [
                            'employee_number' => $share['employee_number'],
                            'cashier_name' => $share['cashier_name'],
                            'amount' => $share['amount'],
                            'source_reference' => $share['source_reference'],
                        ];
                    }, $shares);
                }

                CashierVarianceOutbox::create([
                    'event_uuid' => (string) Str::uuid(),
                    'cashier_reconciliation_id' => $locked->id,
                    'event_type' => 'shortage.created',
                    'payload' => $payload,
                    'status' => 'pending',
                    'available_at' => now(),
                ]);
            }
        });
    }

    public function reject(
        CashierReconciliation $reconciliation,
        User $actor,
        string $reason
    ): void {
        DB::transaction(function () use ($reconciliation, $actor, $reason): void {
            $locked = CashierReconciliation::query()->lockForUpdate()->findOrFail($reconciliation->id);

            if ($locked->status !== 'submitted') {
                throw new RuntimeException('Only submitted reconciliations can be rejected.');
            }

            $locked->update([
                'status' => 'rejected',
                'rejected_by' => $actor->id,
                'rejected_at' => now(),
                'rejection_reason' => $reason,
            ]);

            $locked->events()->create([
                'event_type' => 'rejected',
                'actor_id' => $actor->id,
                'reason' => $reason,
                'new_values' => ['status' => 'rejected'],
            ]);
        });
    }

    public function reverse(
        CashierReconciliation $reconciliation,
        User $actor,
        string $reason
    ): void {
        DB::transaction(function () use ($reconciliation, $actor, $reason): void {
            $locked = CashierReconciliation::query()->lockForUpdate()->findOrFail($reconciliation->id);

            if ($locked->status !== 'approved') {
                throw new RuntimeException('Only approved reconciliations can be reversed.');
            }

            $originals = $locked->ledgerEntries()->whereNull('reverses_entry_id')->orderBy('id')->get();

            if ($originals->isEmpty()) {
                throw new RuntimeException('This reconciliation has no ledger entry to reverse.');
            }

            $calculator = app(CashierVarianceCalculator::class);

            foreach ($originals as $original) {
                CashierVarianceLedgerEntry::create([
                    'uuid' => (string) Str::uuid(),
                    'cashier_reconciliation_id' => $locked->id,
                    'hr_cashier_id' => $original->hr_cashier_id,
                    'branch_id' => $locked->branch_id,
                    'shift_id' => $locked->shift_id,
                    'reverses_entry_id' => $original->id,
                    'cashier_employee_id' => $original->cashier_employee_id,
                    'cashier_name' => $original->cashier_name,
                    'branch_name' => $locked->branch_name,
                    'shift_name' => $locked->shift_name,
                    'entry_date' => today(),
                    'entry_type' => "{$locked->classification}_reversal",
                    'variance_amount' => $calculator->negate((string) $original->variance_amount),
                    'reason' => $reason,
                    'created_by' => $actor->id,
                ]);
            }

            $locked->update([
                'status' => 'reversed',
                'reversed_at' => now(),
            ]);

            $locked->events()->create([
                'event_type' => 'reversed',
                'actor_id' => $actor->id,
                'reason' => $reason,
                'old_values' => [
                    'status' => 'approved',
                    'variance' => $locked->calculated_variance,
                ],
                'new_values' => [
                    'status' => 'reversed',
                    'reversal_variance' => $calculator->negate((string) $locked->calculated_variance),
                ],
            ]);

            if ($locked->classification === 'shortage') {
                $references = $locked->allocations()->count() > 1
                    ? $locked->allocations()->orderBy('id')->pluck('source_reference')->values()->all()
                    : [];

                CashierVarianceOutbox::firstOrCreate(
                    [
                        'cashier_reconciliation_id' => $locked->id,
                        'event_type' => 'shortage.reversed',
                    ],
                    [
                        'event_uuid' => (string) Str::uuid(),
                        'payload' => [
                            'source_reference' => $locked->uuid,
                            'source_references' => $references,
                            'reason' => $reason,
                        ],
                        'status' => 'pending',
                        'available_at' => now(),
                    ]
                );
            }
        });
    }

    /**
     * @return list<array{hr_cashier_id: int, employee_number: string, cashier_name: string, amount: mixed, source_reference: string|null}>
     */
    private function sharesFor(CashierReconciliation $reconciliation): array
    {
        $allocations = $reconciliation->allocations()->orderBy('id')->get();

        if ($allocations->isEmpty()) {
            return [[
                'hr_cashier_id' => $reconciliation->hr_cashier_id,
                'employee_number' => $reconciliation->cashier_employee_id,
                'cashier_name' => $reconciliation->cashier_name,
                'amount' => $reconciliation->calculated_variance,
                'source_reference' => null,
            ]];
        }

        return $allocations->map(fn ($allocation) => [
            'hr_cashier_id' => $allocation->hr_cashier_id,
            'employee_number' => $allocation->cashier_employee_id,
            'cashier_name' => $allocation->cashier_name,
            'amount' => $allocation->allocated_amount,
            'source_reference' => $allocation->source_reference,
        ])->all();
    }
}
