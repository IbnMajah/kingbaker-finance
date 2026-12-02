<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class CashierReconciliationAllocation extends Model
{
    protected $fillable = [
        'cashier_reconciliation_id',
        'hr_cashier_id',
        'cashier_employee_id',
        'cashier_name',
        'allocated_amount',
        'source_reference',
    ];

    protected $casts = [
        'allocated_amount' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        $guard = function (self $allocation): void {
            $status = CashierReconciliation::query()
                ->whereKey($allocation->cashier_reconciliation_id)
                ->value('status');

            if ($status && ! in_array($status, ['draft', 'rejected'], true)) {
                throw new LogicException('Posted shortage allocations are immutable.');
            }
        };

        static::saving($guard);
        static::deleting($guard);
    }

    public function reconciliation(): BelongsTo
    {
        return $this->belongsTo(CashierReconciliation::class, 'cashier_reconciliation_id');
    }

    public function cashier(): BelongsTo
    {
        return $this->belongsTo(HrCashier::class, 'hr_cashier_id');
    }
}
