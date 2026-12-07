<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Invoice;
use Carbon\Carbon;

/**
 * Late-fee rule (see docs/BUSINESS_RULES.md):
 *  - an invoice that is still unpaid MORE than `late_fee_grace_days` days after its due date
 *    gets a one-time fee of `late_fee_percent` % of the installment amount;
 *  - the day the grace period ends is still free: due date + grace days = last day without a fee;
 *  - the fee is charged once per invoice and is added to what the client owes.
 */
class LateFeeService
{
    /** The fee for an installment of this size, e.g. 5% of 1,000 = 50.00. */
    public function feeFor(float $amount): float
    {
        return round($amount * (float) config('invoicify.late_fee_percent') / 100, 2);
    }

    /**
     * Charge the fee on every invoice that has just become eligible.
     * Safe to run as often as you like: invoices that already have a fee are skipped.
     *
     * @return int how many invoices were charged
     */
    public function assess(?Carbon $asOf = null, ?Client $client = null): int
    {
        if ((float) config('invoicify.late_fee_percent') <= 0) {
            return 0;
        }

        $asOf = ($asOf ?? today())->copy()->startOfDay();
        // Eligible when due_date + grace < asOf, i.e. due_date is before (asOf - grace).
        $cutoff = $asOf->copy()->subDays((int) config('invoicify.late_fee_grace_days'));

        $invoices = Invoice::unpaid()
            ->where('late_fee', 0)
            ->whereDate('due_date', '<', $cutoff->toDateString())
            ->when($client, fn ($q) => $q->where('client_id', $client->id))
            ->get();

        foreach ($invoices as $invoice) {
            $invoice->update(['late_fee' => $this->feeFor($invoice->amount)]);
        }

        return $invoices->count();
    }
}
