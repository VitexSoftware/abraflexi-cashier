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

    /**
     * @param array<int, array<string, mixed>> $movements
     * @param array<int, array<string, mixed>> $invoices
     *
     * @return array<string, mixed>
     */
    private function plan(array $movements, array $invoices = []): array
    {
        return (new WithdrawalPlanner(self::BOX))->plan($movements, $invoices, '2020-01-01', '2020-12-31');
    }

    /**
     * @param string[] $extIds
     *
     * @return array<string, mixed>
     */
    private function movement(int $id, string $date, bool $income, float $amount, array $extIds = [], string $box = self::BOX, bool $storno = false): array
    {
        return compact('id', 'date', 'income', 'amount', 'box', 'storno', 'extIds');
    }

    /**
     * @return array<string, mixed>
     */
    private function invoice(int $id, float $amount, float $remaining): array
    {
        return ['id' => $id, 'code' => 'VF-'.$id, 'date' => '2020-03-01', 'amount' => $amount, 'remaining' => $remaining, 'currency' => 'code:CZK', 'storno' => false];
    }
}
