<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\Expense;
use App\Models\Session;
use App\Models\Transaction;
use App\Models\Visit;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class FinancialService
{
    /**
     * Calculate the net price for each session in a visit based directly on the session's own price only.
     *
     * @param Visit $visit
     * @return array<int, float> Map of [session_id => net_price]
     */
    public static function getVisitSessionsNetPrices(Visit $visit): array
    {
        $sessions = $visit->relationLoaded('sessions') ? $visit->sessions : $visit->sessions()->get();
        if ($sessions->isEmpty()) {
            return [];
        }

        $netPrices = [];
        foreach ($sessions as $session) {
            $netPrices[$session->id] = round((float) ($session->price ?? 0), 2);
        }

        return $netPrices;
    }

    /**
     * Calculate price for a single Session record directly from the session's own price.
     */
    public static function getSessionNetPrice(Session $session): float
    {
        return round((float) ($session->price ?? 0), 2);
    }

    /**
     * Calculate daily earnings for a specific employee on a given date (or date range).
     *
     * @param Employee $employee
     * @param string|null $fromDate Y-m-d
     * @param string|null $toDate Y-m-d
     * @return array{
     *   specialist_sessions_count: int,
     *   supervisor_sessions_count: int,
     *   specialist_percentage: float,
     *   supervisor_percentage: float,
     *   specialist_sessions_net_total: float,
     *   supervisor_sessions_net_total: float,
     *   specialist_earnings: float,
     *   supervisor_earnings: float,
     *   total_earnings: float,
     *   sessions_details: array
     * }
     */
    public static function calculateEmployeeEarnings(Employee $employee, ?string $fromDate = null, ?string $toDate = null): array
    {
        $specPct = $employee->getEffectiveSpecialistPercentage();
        $supPct = $employee->getEffectiveSupervisorPercentage();

        $query = Session::with(['visit.client', 'visit.request', 'visit.sessions'])
            ->where(function ($q) use ($employee) {
                $q->where('employee_id', $employee->id)
                  ->orWhere('supervisor_id', $employee->id);
            })
            ->whereHas('visit', function ($vq) use ($fromDate, $toDate) {
                $vq->where('status', 'completed');
                if ($fromDate) {
                    $vq->whereDate('date', '>=', $fromDate);
                }
                if ($toDate) {
                    $vq->whereDate('date', '<=', $toDate);
                }
            });

        $sessions = $query->get();

        $specCount = 0;
        $supCount = 0;
        $specNetTotal = 0.0;
        $supNetTotal = 0.0;
        $specEarnings = 0.0;
        $supEarnings = 0.0;
        $details = [];

        foreach ($sessions as $session) {
            $netPrice = self::getSessionNetPrice($session);
            $isSpec = ((int) $session->employee_id === (int) $employee->id);
            $isSup = ((int) $session->supervisor_id === (int) $employee->id);

            $sessionSpecShare = 0.0;
            $sessionSupShare = 0.0;

            if ($isSpec) {
                $specCount++;
                $specNetTotal += $netPrice;
                $sessionSpecShare = round($netPrice * ($specPct / 100.0), 2);
                $specEarnings += $sessionSpecShare;
            }

            if ($isSup) {
                $supCount++;
                $supNetTotal += $netPrice;
                $sessionSupShare = round($netPrice * ($supPct / 100.0), 2);
                $supEarnings += $sessionSupShare;
            }

            $details[] = [
                'session_id' => $session->id,
                'visit_id' => $session->visit_id,
                'date' => $session->visit?->date,
                'client_name' => $session->visit?->request?->name ?: ($session->visit?->client?->name ?? 'عميل'),
                'service_type' => $session->type,
                'raw_price' => (float) $session->price,
                'net_price' => $netPrice,
                'role' => ($isSpec && $isSup) ? 'مختص + مشرف' : ($isSpec ? 'مختص' : 'مشرف'),
                'earned' => round($sessionSpecShare + $sessionSupShare, 2),
            ];
        }

        return [
            'specialist_sessions_count' => $specCount,
            'supervisor_sessions_count' => $supCount,
            'specialist_percentage' => $specPct,
            'supervisor_percentage' => $supPct,
            'specialist_sessions_net_total' => round($specNetTotal, 2),
            'supervisor_sessions_net_total' => round($supNetTotal, 2),
            'specialist_earnings' => round($specEarnings, 2),
            'supervisor_earnings' => round($supEarnings, 2),
            'total_earnings' => round($specEarnings + $supEarnings, 2),
            'sessions_details' => $details,
        ];
    }

    /**
     * Generate or update automated daily payroll records for a specific date (runs at 11:59 PM daily or on demand).
     * Creates/updates Expense (is_automated=true) and Transaction (type=salary_payout, status=pending) for admin action.
     *
     * @param string|null $date Y-m-d (defaults to today)
     * @return array{processed_count: int, total_salaries: float, items: array}
     */
    public static function generateDailyPayroll(?string $date = null): array
    {
        $targetDate = $date ?: Carbon::today()->toDateString();
        $employees = Employee::all();

        $processedCount = 0;
        $totalSalaries = 0.0;
        $items = [];

        foreach ($employees as $employee) {
            $calc = self::calculateEmployeeEarnings($employee, $targetDate, $targetDate);
            $amount = $calc['total_earnings'];

            if ($amount <= 0) {
                continue;
            }

            $processedCount++;
            $totalSalaries += $amount;

            $desc = sprintf(
                'مرتب يومي تلقائي (%s) - %s [جلسات مختص: %d (%s%%) = %s ج.م | إشراف: %d (%s%%) = %s ج.م]',
                $targetDate,
                $employee->name,
                $calc['specialist_sessions_count'],
                $calc['specialist_percentage'],
                number_format($calc['specialist_earnings'], 2),
                $calc['supervisor_sessions_count'],
                $calc['supervisor_percentage'],
                number_format($calc['supervisor_earnings'], 2)
            );

            // Find or create automated expense for this employee & date
            $expense = Expense::where('is_automated', true)
                ->where('employee_id', $employee->id)
                ->whereDate('expense_date', $targetDate)
                ->first();

            if ($expense) {
                // Only update value/description if not already modified or keep it synced
                $expense->update([
                    'description' => $desc,
                    'value' => $amount,
                    'category' => 'مرتبات',
                ]);
            } else {
                $expense = Expense::create([
                    'description' => $desc,
                    'category' => 'مرتبات',
                    'value' => $amount,
                    'payment_method' => 'kashier',
                    'is_automated' => true,
                    'employee_id' => $employee->id,
                    'expense_date' => $targetDate,
                    'status' => 'pending',
                ]);
            }

            // Find or create corresponding transaction for admin payout action
            $transaction = Transaction::where('type', 'salary_payout')
                ->where('employee_id', $employee->id)
                ->whereDate('transaction_date', $targetDate)
                ->first();

            if ($transaction) {
                $transaction->update([
                    'description' => $desc,
                    'value' => $amount,
                    'wallet_number' => $employee->wallet_number,
                    'expense_id' => $expense->id,
                    'meta' => $calc,
                ]);
            } else {
                $transaction = Transaction::create([
                    'description' => $desc,
                    'type' => 'salary_payout',
                    'direction' => 'out',
                    'value' => $amount,
                    'payment_method' => 'kashier',
                    'status' => 'pending',
                    'wallet_number' => $employee->wallet_number,
                    'transaction_date' => $targetDate,
                    'employee_id' => $employee->id,
                    'expense_id' => $expense->id,
                    'meta' => $calc,
                ]);
            }

            $items[] = [
                'employee_id' => $employee->id,
                'employee_name' => $employee->name,
                'wallet_number' => $employee->wallet_number,
                'amount' => $amount,
                'status' => $transaction->status,
                'transaction_id' => $transaction->id,
                'expense_id' => $expense->id,
            ];
        }

        return [
            'date' => $targetDate,
            'processed_count' => $processedCount,
            'total_salaries' => round($totalSalaries, 2),
            'items' => $items,
        ];
    }

    /**
     * Get comprehensive financial summary for the entire system within a date range (or all-time if null).
     */
    public static function getSystemFinancialSummary(?string $fromDate = null, ?string $toDate = null): array
    {
        $visitsQuery = Visit::with(['request', 'sessions.employee', 'sessions.supervisor']);
        if ($fromDate) {
            $visitsQuery->whereDate('date', '>=', $fromDate);
        }
        if ($toDate) {
            $visitsQuery->whereDate('date', '<=', $toDate);
        }
        $visits = $visitsQuery->get();

        $totalFinalIncome = 0.0;
        $totalKashierIncome = 0.0;
        $totalCashIncome = 0.0;

        foreach ($visits as $visit) {
            $finalPrice = (float) ($visit->price ?? 0);
            $kashier = $visit->getEffectiveKashierAmount();
            $cash = $visit->getEffectiveCashAmount();

            $totalFinalIncome += $finalPrice;
            $totalKashierIncome += $kashier;
            $totalCashIncome += $cash;
        }

        // Manual Expenses (Petty cash, rent, electricity, etc.)
        $manualExpensesQuery = Expense::where('is_automated', false);
        if ($fromDate) {
            $manualExpensesQuery->where(function ($q) use ($fromDate) {
                $q->whereDate('expense_date', '>=', $fromDate)
                  ->orWhere(function ($q2) use ($fromDate) {
                      $q2->whereNull('expense_date')->whereDate('created_at', '>=', $fromDate);
                  });
            });
        }
        if ($toDate) {
            $manualExpensesQuery->where(function ($q) use ($toDate) {
                $q->whereDate('expense_date', '<=', $toDate)
                  ->orWhere(function ($q2) use ($toDate) {
                      $q2->whereNull('expense_date')->whereDate('created_at', '<=', $toDate);
                  });
            });
        }
        $manualExpenses = $manualExpensesQuery->get();
        $totalManualExpenses = (float) $manualExpenses->sum('value');
        $manualExpensesCash = (float) $manualExpenses->where('payment_method', '!=', 'kashier')->sum('value');
        $manualExpensesKashier = (float) $manualExpenses->where('payment_method', 'kashier')->sum('value');

        // Salaries (computed dynamically from sessions in period + check paid vs pending from transactions)
        $employees = Employee::all();
        $totalCalculatedSalaries = 0.0;
        foreach ($employees as $emp) {
            $empCalc = self::calculateEmployeeEarnings($emp, $fromDate, $toDate);
            $totalCalculatedSalaries += $empCalc['total_earnings'];
        }

        // Paid vs Pending Salary Transactions in period
        $txQuery = Transaction::where('type', 'salary_payout');
        if ($fromDate) {
            $txQuery->where(function ($q) use ($fromDate) {
                $q->whereDate('transaction_date', '>=', $fromDate)
                  ->orWhere(function ($q2) use ($fromDate) {
                      $q2->whereNull('transaction_date')->whereDate('created_at', '>=', $fromDate);
                  });
            });
        }
        if ($toDate) {
            $txQuery->where(function ($q) use ($toDate) {
                $q->whereDate('transaction_date', '<=', $toDate)
                  ->orWhere(function ($q2) use ($toDate) {
                      $q2->whereNull('transaction_date')->whereDate('created_at', '<=', $toDate);
                  });
            });
        }
        $salaryTransactions = $txQuery->get();
        $paidSalariesTotal = (float) $salaryTransactions->where('status', 'paid')->sum('value');
        $paidSalariesKashier = (float) $salaryTransactions->where('status', 'paid')->where('payment_method', 'kashier')->sum('value');
        $paidSalariesCash = (float) $salaryTransactions->where('status', 'paid')->where('payment_method', '!=', 'kashier')->sum('value');
        $pendingSalariesTotal = max(0.0, round($totalCalculatedSalaries - $paidSalariesTotal, 2));

        $totalExpenses = round($totalManualExpenses + $totalCalculatedSalaries, 2);
        $netProfit = round($totalFinalIncome - $totalExpenses, 2);

        // Available Balances (Actual cash/kashier on hand after paid expenses & paid salaries)
        $kashierBalance = round($totalKashierIncome - $manualExpensesKashier - $paidSalariesKashier, 2);
        $cashBalance = round($totalCashIncome - $manualExpensesCash - $paidSalariesCash, 2);
        $totalActualBalance = round($kashierBalance + $cashBalance, 2);

        return [
            'visits_count' => $visits->count(),
            'total_income' => round($totalFinalIncome, 2),
            'kashier_income' => round($totalKashierIncome, 2),
            'cash_income' => round($totalCashIncome, 2),
            'manual_expenses' => round($totalManualExpenses, 2),
            'manual_expenses_cash' => round($manualExpensesCash, 2),
            'manual_expenses_kashier' => round($manualExpensesKashier, 2),
            'total_salaries' => round($totalCalculatedSalaries, 2),
            'paid_salaries' => round($paidSalariesTotal, 2),
            'pending_salaries' => round($pendingSalariesTotal, 2),
            'total_expenses' => $totalExpenses,
            'net_profit' => $netProfit,
            'kashier_balance' => $kashierBalance,
            'cash_balance' => $cashBalance,
            'total_available_balance' => $totalActualBalance,
        ];
    }

    /**
     * Get financial summary and balance for each specialist.
     */
    public static function getSpecialistsFinancialBreakdown(?string $fromDate = null, ?string $toDate = null): Collection
    {
        $employees = Employee::all();
        $result = collect();

        foreach ($employees as $employee) {
            $calc = self::calculateEmployeeEarnings($employee, $fromDate, $toDate);

            // Check transactions for this employee
            $txQuery = Transaction::where('employee_id', $employee->id);
            if ($fromDate) {
                $txQuery->where(function ($q) use ($fromDate) {
                    $q->whereDate('transaction_date', '>=', $fromDate)
                      ->orWhere(function ($q2) use ($fromDate) {
                          $q2->whereNull('transaction_date')->whereDate('created_at', '>=', $fromDate);
                      });
                });
            }
            if ($toDate) {
                $txQuery->where(function ($q) use ($toDate) {
                    $q->whereDate('transaction_date', '<=', $toDate)
                      ->orWhere(function ($q2) use ($toDate) {
                          $q2->whereNull('transaction_date')->whereDate('created_at', '<=', $toDate);
                      });
                });
            }
            $txs = $txQuery->get();

            // Paid transactions (either marked status='paid' or legacy transactions without status)
            $paidAmount = (float) $txs->filter(function ($t) {
                return $t->status === 'paid' || empty($t->status);
            })->sum('value');

            $pendingTxAmount = (float) $txs->where('status', 'pending')->sum('value');
            $remainingBalance = max(0.0, round($calc['total_earnings'] - $paidAmount, 2));

            $result->push([
                'id' => $employee->id,
                'name' => $employee->name,
                'phone' => $employee->phone,
                'wallet_number' => $employee->wallet_number ?: 'غير مسجل',
                'category' => $employee->category ?: 'غير مصنف',
                'specialist_percentage' => $calc['specialist_percentage'],
                'supervisor_percentage' => $calc['supervisor_percentage'],
                'specialist_sessions_count' => $calc['specialist_sessions_count'],
                'supervisor_sessions_count' => $calc['supervisor_sessions_count'],
                'specialist_sessions_net_total' => $calc['specialist_sessions_net_total'],
                'supervisor_sessions_net_total' => $calc['supervisor_sessions_net_total'],
                'specialist_earnings' => $calc['specialist_earnings'],
                'supervisor_earnings' => $calc['supervisor_earnings'],
                'total_earnings' => $calc['total_earnings'],
                'paid_amount' => round($paidAmount, 2),
                'pending_tx_amount' => round($pendingTxAmount, 2),
                'remaining_balance' => $remainingBalance,
            ]);
        }

        return $result;
    }
}

