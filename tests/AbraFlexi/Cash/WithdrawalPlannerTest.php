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

namespace Test\AbraFlexi\Cash;

use AbraFlexi\Cash\WithdrawalPlanner;
use PHPUnit\Framework\TestCase;

class WithdrawalPlannerTest extends TestCase
{
    private const BOX = 'code:POKLADNA KČ';

    public function testEveryIncomeGetsExpenseOfSameDateAndAmount(): void
    {
        $plan = $this->plan([
            $this->movement(1, '2020-01-10', true, 100.10),
            $this->movement(2, '2020-02-10', true, 200.20),
        ]);

        $this->assertSame([], $plan['receipts']);
        $this->assertSame([1, 2], array_column($plan['expenses'], 'receiptId'));
        $this->assertSame(['2020-01-10', '2020-02-10'], array_column($plan['expenses'], 'date'));
        $this->assertSame([100.10, 200.20], array_column($plan['expenses'], 'amount'));
        $this->assertEqualsWithDelta(0, $plan['balanceAfter'], 0.001);
        $this->assertSame([], $plan['problems']);
    }

    public function testRepeatedRunCreatesNothing(): void
    {
        $plan = $this->plan([
            $this->movement(1, '2020-01-10', true, 100),
            $this->movement(2, '2020-01-10', false, 100, ['ext:cashier:vydej-1']),
        ]);

        $this->assertSame([], $plan['expenses']);
        $this->assertSame([], $plan['problems']);
    }

    public function testStornoIncomeIsIgnored(): void
    {
        $plan = $this->plan([$this->movement(1, '2020-01-10', true, 100, [], self::BOX, true)]);

        $this->assertSame([], $plan['expenses']);
        $this->assertSame([], $plan['problems']);
    }

    public function testStornoedExpenseIsNotRecreatedAndStopsTheRun(): void
    {
        $plan = $this->plan([
            $this->movement(1, '2020-01-10', true, 100),
            $this->movement(2, '2020-01-10', false, 100, ['ext:cashier:vydej-1'], self::BOX, true),
        ]);

        $this->assertSame([], $plan['expenses']);
        $this->assertNotSame([], $plan['problems']);
    }

    public function testOtherCashBoxIsIgnored(): void
    {
        $plan = $this->plan([$this->movement(1, '2020-01-10', true, 100, [], 'code:POKLADNA EUR')]);

        $this->assertSame([], $plan['expenses']);
        $this->assertSame([], $plan['problems']);
    }

    public function testUnpaidInvoiceGetsReceiptAndExpense(): void
    {
        $plan = $this->plan([], [$this->invoice(7, 500, 300), $this->invoice(8, 400, 0)]);

        $this->assertSame([7], array_column($plan['receipts'], 'invoiceId'));
        $this->assertSame([300.0], array_column($plan['expenses'], 'amount'));
        $this->assertSame([8], array_column($plan['skippedInvoices'], 'id'));
        $this->assertSame([], $plan['problems']);
    }

    public function testForeignCurrencyInvoiceIsSkipped(): void
    {
        $plan = $this->plan([], [['currency' => 'code:EUR'] + $this->invoice(7, 500, 500)]);

        $this->assertSame([], $plan['receipts']);
        $this->assertSame('foreign currency', $plan['skippedInvoices'][0]['reason']);
    }

    public function testExistingUnpairedExpenseStopsTheRun(): void
    {
        $plan = $this->plan([
            $this->movement(1, '2020-01-10', true, 100),
            $this->movement(2, '2020-01-11', false, 100),
        ]);

        $this->assertCount(2, $plan['problems']);
        $this->assertStringContainsString('negative', $plan['problems'][0]);
    }

    public function testIncomeOutOfScopeLeavesBoxNotEmpty(): void
    {
        $plan = $this->plan([$this->movement(1, '2019-12-31', true, 100)]);

        $this->assertSame([], $plan['expenses']);
        $this->assertStringContainsString('not end empty', $plan['problems'][0]);
    }

    public function testDepositIsTakenFromLatestIncomes(): void
    {
        $plan = $this->plan([
            $this->movement(1, '2020-01-10', true, 100),
            $this->movement(2, '2020-02-10', true, 50),
            $this->movement(3, '2020-04-10', true, 70),
        ], [], [$this->deposit(9, '2020-03-01', 80)]);

        $this->assertSame([1, 3], array_column($plan['expenses'], 'receiptId'));
        $this->assertSame([70.0, 70.0], array_column($plan['expenses'], 'amount'));
        $this->assertSame([9], array_column($plan['deposits'], 'bankId'));
        $this->assertSame([], $plan['problems']);
    }

    public function testRepeatedRunWithBookedDepositCreatesNothing(): void
    {
        $plan = $this->plan([
            $this->movement(1, '2020-01-10', true, 100),
            $this->movement(2, '2020-02-10', true, 50),
            $this->movement(3, '2020-03-01', false, 80, ['ext:cashier:vklad-9']),
            $this->movement(4, '2020-01-10', false, 70, ['ext:cashier:vydej-1']),
        ], [], [$this->deposit(9, '2020-03-01', 80)]);

        $this->assertSame([], $plan['expenses']);
        $this->assertSame([], $plan['deposits']);
        $this->assertSame([], $plan['problems']);
    }

    public function testRunInterruptedAfterDepositContinues(): void
    {
        $plan = $this->plan([
            $this->movement(1, '2020-01-10', true, 100),
            $this->movement(2, '2020-02-10', true, 50),
            $this->movement(3, '2020-03-01', false, 80, ['ext:cashier:vklad-9']),
        ], [], [$this->deposit(9, '2020-03-01', 80)]);

        $this->assertSame([70.0], array_column($plan['expenses'], 'amount'));
        $this->assertSame([], $plan['problems']);
    }

    public function testDepositWithoutEnoughCashStopsTheRun(): void
    {
        $plan = $this->plan([$this->movement(1, '2020-02-10', true, 100)], [], [$this->deposit(9, '2020-01-01', 80)]);

        $this->assertStringContainsString('Not enough cash', $plan['problems'][0]);
    }

    public function testSkippedDocumentsAreLeftAlone(): void
    {
        $plan = $this->plan(
            [$this->movement(1, '2020-01-10', true, 100), $this->movement(2, '2020-02-10', true, 50)],
            [$this->invoice(7, 500, 500)],
            [],
            ['VF-7'],
            ['P-2'],
        );

        $this->assertSame([], $plan['receipts']);
        $this->assertSame([1], array_column($plan['expenses'], 'receiptId'));
        $this->assertSame([2], array_column($plan['skippedReceipts'], 'receiptId'));
        $this->assertEqualsWithDelta(50, $plan['balanceAfter'], 0.001);
        $this->assertSame([], $plan['problems']);
    }

    public function testUnknownSkippedCodeStopsTheRun(): void
    {
        $plan = $this->plan([$this->movement(1, '2020-01-10', true, 100)], [], [], [], ['P-999']);

        $this->assertSame(['Unknown document to skip: P-999'], $plan['problems']);
    }

    /**
     * @return array<string, mixed>
     */
    private function deposit(int $id, string $date, float $amount): array
    {
        return compact('id', 'date', 'amount');
    }

    /**
     * @param array<int, array<string, mixed>> $movements
     * @param array<int, array<string, mixed>> $invoices
     * @param array<int, array<string, mixed>> $deposits
     * @param string[]                         $skipInvoices
     * @param string[]                         $skipReceipts
     *
     * @return array<string, mixed>
     */
    private function plan(array $movements, array $invoices = [], array $deposits = [], array $skipInvoices = [], array $skipReceipts = []): array
    {
        return (new WithdrawalPlanner(self::BOX))->plan($movements, $invoices, '2020-01-01', '2020-12-31', $deposits, $skipInvoices, $skipReceipts);
    }

    /**
     * @param string[] $extIds
     *
     * @return array<string, mixed>
     */
    private function movement(int $id, string $date, bool $income, float $amount, array $extIds = [], string $box = self::BOX, bool $storno = false): array
    {
        return compact('id', 'date', 'income', 'amount', 'box', 'storno', 'extIds') + ['code' => 'P-'.$id];
    }

    /**
     * @return array<string, mixed>
     */
    private function invoice(int $id, float $amount, float $remaining): array
    {
        return ['id' => $id, 'code' => 'VF-'.$id, 'date' => '2020-03-01', 'amount' => $amount, 'remaining' => $remaining, 'currency' => 'code:CZK', 'storno' => false];
    }
}
