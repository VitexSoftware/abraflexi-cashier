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
 * Movement: id, date (Y-m-d), income (bool), amount, box, storno (bool), extIds (string[])
 * Invoice:  id, code, date (Y-m-d), amount, remaining, currency, storno (bool)
 */
class WithdrawalPlanner
{
    public const EXPENSE_PREFIX = 'ext:cashier:vydej-';
    public const CURRENCY = 'code:CZK';

    private string $box;

    public function __construct(string $box)
    {
        $this->box = $box;
    }

    /**
     * @param array<int, array<string, mixed>> $movements all movements, the whole history
     * @param array<int, array<string, mixed>> $invoices  cash invoices to be settled, empty to disable
     *
     * @return array<string, mixed>
     */
    public function plan(array $movements, array $invoices, string $since, string $until): array
    {
        $movements = array_values(array_filter($movements, fn (array $m): bool => $m['box'] === $this->box));

        // A stornoed expense still occupies its external ID: it must not be recreated
        $used = [];

        foreach ($movements as $movement) {
            foreach ($movement['extIds'] as $extId) {
                $used[$extId] = true;
            }
        }

        $receipts = [];
        $skipped = [];

        foreach ($invoices as $invoice) {
            if ($invoice['storno'] || $invoice['date'] < $since || $invoice['date'] > $until) {
                continue;
            }

            if ($invoice['currency'] !== self::CURRENCY) {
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

        $expenses = [];

        foreach ($movements as $movement) {
            if (
                !$movement['income'] || $movement['storno'] || $this->cents($movement['amount']) <= 0
                || $movement['date'] < $since || $movement['date'] > $until
                || isset($used[self::EXPENSE_PREFIX.$movement['id']])
            ) {
                continue;
            }

            $expenses[] = [
                'receiptId' => $movement['id'],
                'invoice' => null,
                'date' => $movement['date'],
                'amount' => (float) $movement['amount'],
            ];
        }

        foreach ($receipts as $receipt) {
            $expenses[] = [
                'receiptId' => null,
                'invoice' => $receipt['invoice'],
                'date' => $receipt['date'],
                'amount' => $receipt['amount'],
            ];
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

        foreach ($expenses as $expense) {
            $after[] = [$expense['date'], -$this->cents($expense['amount'])];
        }

        return [
            'receipts' => $receipts,
            'expenses' => $expenses,
            'skippedInvoices' => $skipped,
            'balanceBefore' => array_sum(array_column($before, 1)) / 100,
            'balanceAfter' => array_sum(array_column($after, 1)) / 100,
            'problems' => $this->checkBalance($after),
        ];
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
