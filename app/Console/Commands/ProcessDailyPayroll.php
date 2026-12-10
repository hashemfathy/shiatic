<?php

namespace App\Console\Commands;

use App\Services\FinancialService;
use Illuminate\Console\Command;

class ProcessDailyPayroll extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'payroll:process-daily {--date= : The date to process payroll for (YYYY-MM-DD)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Calculate and prepare daily specialist salaries at 11:59 PM for admin payment action';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $date = $this->option('date') ?: now()->toDateString();
        $this->info("Processing daily payroll for date: {$date}...");

        $result = FinancialService::generateDailyPayroll($date);

        $this->info("Processed {$result['processed_count']} specialists. Total salaries prepared: {$result['total_salaries']} EGP.");

        return self::SUCCESS;
    }
}

