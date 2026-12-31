<?php

declare(strict_types=1);

/**
 * This file is part of the CashTools for AbraFlexi package
 *
 * https://github.com/VitexSoftware/abraflexi-cashier
 *
 * (c) Vítězslav Dvořák <http://vitexsoftware.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace AbraFlexi\Cash;

/**
 * Decide which documents are needed to pair every cash income with an expense.
 *
 * Works on plain arrays only, so nothing here touches AbraFlexi.
 *
 * Movement: id, code, date (Y-m-d), income (bool), amount, box, storno (bool), extIds (string[])
 * Deposit:  id, date (Y-m-d), amount - cash carried from the box to the bank
 * Invoice:  id, code, date (Y-m-d), amount, remaining, currency, storno (bool)
 */
class WithdrawalPlanner
{
    public const EXPENSE_PREFIX = 'ext:cashier:vydej-';
    public const DEPOSIT_PREFIX = 'ext:cashier:vklad-';
    public const CURRENCY = 'code:CZK';

    private string $box;

    public function __construct(string $box)
    {
        $this->box = $box;
    }

    /**
     * @param array<int, array<string, mixed>> $movements all movements, the whole history
     * @param array<int, array<string, mixed>> $invoices     cash invoices to be settled, empty to disable
     * @param array<int, array<string, mixed>> $deposits     cash deposits found on the bank account
     * @param string[]                         $skipInvoices invoice codes not to be settled
     * @param string[]                         $skipReceipts receipt codes to be left without any expense
     *
     * @return array<string, mixed>
     */
    public function plan(array $movements, array $invoices, string $since, string $until, array $deposits = [], array $skipInvoices = [], array $skipReceipts = []): array
    {
        $movements = array_values(array_filter($movements, fn (array $m): bool => $m['box'] === $this->box));

        // A stornoed expense still occupies its external ID: it must not be recreated
        $used = [];

        foreach ($movements as $movement) {
            foreach ($movement['extIds'] as $extId) {
                $used[$extId] = ['amount' => $movement['storno'] ? null : $this->cents($movement['amount'])];
            }
        }

        $receipts = [];
        $skipped = [];

        // A mistyped code must not silently do nothing
        $unknown = array_merge(
            $invoices ? array_diff($skipInvoices, array_column($invoices, 'code')) : [],
            array_diff($skipReceipts, array_column($movements, 'code')),
        );

        foreach ($invoices as $invoice) {
            if ($invoice['storno'] || $invoice['date'] < $since || $invoice['date'] > $until) {
                continue;
            }

            if (\in_array($invoice['code'], $skipInvoices, true)) {
                $skipped[] = $invoice + ['reason' => 'excluded by configuration'];
            } elseif ($invoice['currency'] !== self::CURRENCY) {
                $skipped[] = $invoice + ['reason' => 'foreign currency'];
            } elseif ($this->cents($invoice['remaining']) <= 0) {
                $skipped[] = $invoice + ['reason' => 'nothing left to pay'];
            } else {
                $receipts[] = [
                    'invoiceId' => $invoice['id'],
                    'invoice' => $invoice['code'],
                    'date' => $invoice['date'],
                    'amount' => (float) $invoice['remaining'],
                ];
            }
        }

        // Incomes still to be paired: what is not yet covered by their own expense
        $incomes = [];
        $skippedReceipts = [];

        foreach ($movements as $movement) {
            if (
                !$movement['income'] || $movement['storno'] || $this->cents($movement['amount']) <= 0
                || $movement['date'] < $since || $movement['date'] > $until
            ) {
                continue;
            }

            if (\in_array($movement['code'] ?? '', $skipReceipts, true)) {
                $skippedReceipts[] = ['receiptId' => $movement['id'], 'code' => $movement['code'], 'date' => $movement['date'], 'amount' => (float) $movement['amount']];

                continue;
            }

            $expense = $used[self::EXPENSE_PREFIX.$movement['id']] ?? null;
            $incomes[] = [
                'receiptId' => $movement['id'],
                'invoice' => null,
                'date' => $movement['date'],
                'free' => $expense === null ? $this->cents($movement['amount']) : ($expense['amount'] === null ? 0 : max(0, $this->cents($movement['amount']) - $expense['amount'])),
                'order' => $movement['id'],
                'paired' => $expense !== null,
            ];
        }

        foreach ($receipts as $index => $receipt) {
            $incomes[] = [
                'receiptId' => null,
                'invoice' => $receipt['invoice'],
                'date' => $receipt['date'],
                'free' => $this->cents($receipt['amount']),
                // New receipts will get higher IDs than the existing ones, in this order
                'order' => \PHP_INT_MAX - \count($receipts) + $index,
                'paired' => false,
            ];
        }

        [$bankDeposits, $depositProblems] = $this->allocateDeposits($incomes, $deposits, $used, $since, $until);

        $expenses = [];

        foreach ($incomes as $income) {
            if (!$income['paired'] && $income['free'] > 0) {
                $expenses[] = [
                    'receiptId' => $income['receiptId'],
                    'invoice' => $income['invoice'],
                    'date' => $income['date'],
                    'amount' => (float) ($income['free'] / 100),
                ];
            }
        }

        $before = [];

        foreach ($movements as $movement) {
            if (!$movement['storno']) {
                $before[] = [$movement['date'], ($movement['income'] ? 1 : -1) * $this->cents($movement['amount'])];
            }
        }

        $after = $before;

        foreach ($receipts as $receipt) {
            $after[] = [$receipt['date'], $this->cents($receipt['amount'])];
        }

        foreach (array_merge($expenses, $bankDeposits) as $expense) {
            $after[] = [$expense['date'], -$this->cents($expense['amount'])];
        }

        // Excluded receipts stay in the box, they must not make the guard fail
        $checked = $after;

        foreach ($skippedReceipts as $receipt) {
            $checked[] = [$receipt['date'], -$this->cents($receipt['amount'])];
        }

        return [
            'receipts' => $receipts,
            'expenses' => $expenses,
            'deposits' => $bankDeposits,
            'skippedInvoices' => $skipped,
            'skippedReceipts' => $skippedReceipts,
            'balanceBefore' => array_sum(array_column($before, 1)) / 100,
            'balanceAfter' => array_sum(array_column($after, 1)) / 100,
            'problems' => array_merge(
                array_map(static fn (string $code): string => 'Unknown document to skip: '.$code, array_values($unknown)),
                $depositProblems,
                $this->checkBalance($checked),
            ),
        ];
    }

    /**
     * Take each bank deposit out of the latest incomes received before it.
     *
     * Already booked deposits take their share too, so a repeated run splits the incomes the same way.
     *
     * @param array<int, array<string, mixed>> $incomes  reduced in place
     * @param array<int, array<string, mixed>> $deposits
     * @param array<string, mixed>             $used     external IDs already stored
     *
     * @return array{0: array<int, array<string, mixed>>, 1: string[]} deposits to book and problems
     */
    private function allocateDeposits(array &$incomes, array $deposits, array $used, string $since, string $until): array
    {
        usort($incomes, static fn (array $a, array $b): int => [$a['date'], $a['order']] <=> [$b['date'], $b['order']]);
        usort($deposits, static fn (array $a, array $b): int => [$a['date'], $a['id']] <=> [$b['date'], $b['id']]);

        $toBook = [];
        $problems = [];

        foreach ($deposits as $deposit) {
            if ($deposit['date'] < $since || $deposit['date'] > $until) {
                continue;
            }

            $missing = $this->cents($deposit['amount']);

            for ($i = \count($incomes) - 1; $i >= 0 && $missing > 0; --$i) {
                if ($incomes[$i]['date'] <= $deposit['date']) {
                    $take = min($missing, $incomes[$i]['free']);
                    $incomes[$i]['free'] -= $take;
                    $missing -= $take;
                }
            }

            if (isset($used[self::DEPOSIT_PREFIX.$deposit['id']])) {
                continue;
            }

            if ($missing > 0) {
                $problems[] = sprintf('Not enough cash received before deposit #%d of %s, missing %.2f', $deposit['id'], $deposit['date'], $missing / 100);
            }

            $toBook[] = ['bankId' => $deposit['id'], 'date' => $deposit['date'], 'amount' => (float) $deposit['amount']];
        }

        return [$toBook, $problems];
    }

    /**
     * Balance may never drop below zero at the end of a day and must end at zero.
     *
     * @param array<int, array{0: string, 1: int}> $entries date and signed amount in cents
     *
     * @return string[]
     */
    private function checkBalance(array $entries): array
    {
        $days = [];

        foreach ($entries as [$date, $cents]) {
            $days[$date] = ($days[$date] ?? 0) + $cents;
        }

        ksort($days);

        $balance = 0;
        $problems = [];

        foreach ($days as $date => $cents) {
            $balance += $cents;

            if ($balance < 0 && !$problems) {
                $problems[] = sprintf('Cash box would be negative on %s: %.2f', $date, $balance / 100);
            }
        }

        if ($balance !== 0) {
            $problems[] = sprintf('Cash box would not end empty, final balance %.2f', $balance / 100);
        }

        return $problems;
    }

    private function cents(float|int|string $amount): int
    {
        return (int) round((float) $amount * 100);
    }
}
