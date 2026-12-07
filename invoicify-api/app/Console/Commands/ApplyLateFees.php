<?php

namespace App\Console\Commands;

use App\Services\LateFeeService;
use Illuminate\Console\Command;

class ApplyLateFees extends Command
{
    protected $signature = 'invoicify:apply-late-fees';

    protected $description = 'Charge the late fee on unpaid invoices that are past their due date plus grace period.';

    public function handle(LateFeeService $lateFees): int
    {
        $count = $lateFees->assess();
        $this->info("Late fee charged on {$count} invoice(s).");

        return self::SUCCESS;
    }
}
