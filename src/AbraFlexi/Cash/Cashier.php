<?php

declare(strict_types=1);

/**
 * This file is part of the CashTools for AbraFlexi package
 *
 * https://github.com/VitexSoftware/AbraFlexi-CashTools
 *
 * (c) Vítězslav Dvořák <http://vitexsoftware.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace AbraFlexi\Cash;

use Ease\Shared;

/**
 * Cashier - Vysavač pokladny.
 */
class Cashier extends \AbraFlexi\PokladniPohyb
{
    use datescope;

    /**
     * Dry-run mód - pouze simulace bez zápisu.
     *
     * Must not be named $dryRun: the library uses that property and drops read results when set.
     */
    public bool $simulate = false;
    private string $expenseText;
    private string $box;

    /** @var array<string, mixed> */
    private array $connection;

    public function __construct(string $scope = 'last_month', $options = [])
    {
        parent::__construct(null, $options);
        $this->connection = $options;
        $this->setScope($scope);
        $this->expenseText = (string) Shared::cfg('ABRAFLEXI_CASH_TEXT', 'Osobní spotřeba');
        $this->box = \AbraFlexi\Functions::code((string) Shared::cfg('ABRAFLEXI_CASH_BOX', 'POKLADNA KČ'));
    }

    /**
     * Povolit režim suchého běhu.
     */
    public function enableDryRun(): void
    {
        $this->simulate = true;
    }

    /**
     * Provést "vysávání" pokladny.
     *
     * @return array Výsledky operace
     *
     * @return array<string, int>
     */
    public function fixAll(): array
    {
        $start = \DateTime::createFromInterface($this->dateScope->getStartDate());
        $end = $this->dateScope->getEndDate();
        $balance = 0.0;

        $created = 0;
        $skipped = 0;

        $this->addStatusMessage('Fixing between '.$start->format('Y-m-d').' and '.$end->format('Y-m-d'), 'debug');

        while ($start <= $end) {
            $periodStart = \DateTimeImmutable::createFromMutable($start);
            $periodEnd = $periodStart->modify('+6 day');

            $currentWeek = new \DatePeriod($periodStart, new \DateInterval('P1D'), $periodEnd);

            $this->addStatusMessage('Processing '.$periodStart->format('Y-m-d').' '.$periodEnd->format('Y-m-d'));

            $weekIncome = $this->getCashIncome($currentWeek);

            $balance += $weekIncome;

            if ($weekIncome > 0.0) {
                if ($this->expenseExistsForWeek($periodEnd)) {
                    $this->addStatusMessage('   -> Expense already exists for this week. Skipping.', 'notice');
                    ++$skipped;
                } elseif ($this->simulate) {
                    echo "   -> DRY RUN: Would create expense for {$balance} Kč\n";
                } else {
                    $expense = $this->createCashExpense($weekIncome, $periodEnd);

                    if ($expense->getRecordIdent()) {
                        $this->addStatusMessage('#'.$expense->getRecordId().' '.$expense->getRecordIdent().' '.$expense->getDataValue('datVyst').' -'.$weekIncome, 'success');
                        ++$created;
                    } else {
                        ++$skipped;
                    }
                }
            } else {
                ++$skipped;
            }

            $start->modify('+1 week');
        }

        return [
            'created' => $created,
            'skipped' => $skipped,
        ];
    }

    /**
     * Pair every cash income with an expense of the same date and amount.
     *
     * Nothing is written unless the cash box ends up empty and never goes negative.
     *
     * @param bool $settleInvoices create cash receipts for unpaid cash invoices first
     *
     * @return array<string, mixed> report
     */
    public function withdrawPerIncome(bool $settleInvoices = false): array
    {
        $since = $this->since->format('Y-m-d');
        $until = $this->until->format('Y-m-d');
        $planner = new WithdrawalPlanner($this->box);

        if ($settleInvoices) {
            $this->assertCzkBox();
        }

        $deposits = $this->loadBankDeposits();
        $skipInvoices = $this->codeList('ABRAFLEXI_CASH_SKIP_INVOICES');
        $skipReceipts = $this->codeList('ABRAFLEXI_CASH_SKIP_RECEIPTS');
        $plan = $planner->plan($this->loadMovements(), $settleInvoices ? $this->loadCashInvoices() : [], $since, $until, $deposits, $skipInvoices, $skipReceipts);
        $report = [
            'dryRun' => $this->simulate,
            'box' => $this->box,
            'scope' => [$since, $until],
            'planned' => ['receipts' => $plan['receipts'], 'expenses' => $plan['expenses'], 'deposits' => $plan['deposits']],
            'created' => ['receipts' => [], 'expenses' => [], 'deposits' => []],
            'skippedInvoices' => $plan['skippedInvoices'],
            'skippedReceipts' => $plan['skippedReceipts'],
            'balanceBefore' => $plan['balanceBefore'],
            'balanceAfter' => $plan['balanceAfter'],
            'problems' => $plan['problems'],
        ];

        foreach ($plan['receipts'] as $receipt) {
            $this->addStatusMessage(sprintf('receipt %s %.2f for invoice %s', $receipt['date'], $receipt['amount'], $receipt['invoice']), 'debug');
        }

        foreach ($plan['expenses'] as $expense) {
            $this->addStatusMessage(sprintf('expense %s %.2f for %s', $expense['date'], $expense['amount'], $expense['invoice'] ?? 'receipt #'.$expense['receiptId']), 'debug');
        }

        foreach ($plan['deposits'] as $deposit) {
            $this->addStatusMessage(sprintf('bank deposit %s %.2f', $deposit['date'], $deposit['amount']), 'debug');
        }

        foreach ($plan['problems'] as $problem) {
            $this->addStatusMessage($problem, 'error');
        }

        if ($plan['problems'] || $this->simulate) {
            return $report;
        }

        foreach ($plan['receipts'] as $receipt) {
            $this->settleInvoice($receipt);
            $report['created']['receipts'][] = $receipt;
        }

        if ($plan['receipts']) {
            // Re-read to learn the IDs of the new receipts and to verify what was stored
            $plan = $planner->plan($this->loadMovements(), [], $since, $until, $deposits, [], $skipReceipts);
            $report['problems'] = $plan['problems'];

            if ($plan['problems']) {
                foreach ($plan['problems'] as $problem) {
                    $this->addStatusMessage($problem, 'error');
                }

                return $report;
            }
        }

        // Deposits first: a repeated run relies on all of them taking their share before expenses exist
        foreach ($plan['deposits'] as $deposit) {
            $this->createCashExpense(
                $deposit['amount'],
                new \DateTimeImmutable($deposit['date']),
                WithdrawalPlanner::DEPOSIT_PREFIX.$deposit['bankId'],
                (string) Shared::cfg('ABRAFLEXI_CASH_DEPOSIT_TEXT', 'Vklad hotovosti na účet'),
                (string) Shared::cfg('ABRAFLEXI_CASH_DEPOSIT_ACCOUNTING', 'PP2-VÝDEJ'),
            );
            $this->addStatusMessage(sprintf('#%s %s %s -%.2f', $this->getRecordID(), $this->getRecordIdent(), $deposit['date'], $deposit['amount']), 'success');
            $report['created']['deposits'][] = $deposit + ['id' => $this->getRecordID()];
        }

        foreach ($plan['expenses'] as $expense) {
            $this->createCashExpense($expense['amount'], new \DateTimeImmutable($expense['date']), WithdrawalPlanner::EXPENSE_PREFIX.$expense['receiptId']);
            $this->addStatusMessage(sprintf('#%s %s %s -%.2f', $this->getRecordID(), $this->getRecordIdent(), $expense['date'], $expense['amount']), 'success');
            $report['created']['expenses'][] = $expense + ['id' => $this->getRecordID()];
        }

        $check = $planner->plan($this->loadMovements(), [], $since, $until, $deposits, [], $skipReceipts);
        $report['balanceAfter'] = $check['balanceBefore'];
        $report['problems'] = $check['problems'];

        return $report;
    }

    /**
     * All movements of the cash box, whole history.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function loadMovements(): array
    {
        $this->dataReset();
        $movements = [];

        $rows = $this->getColumnsFromAbraFlexi('full', ['pokladna' => $this->box, 'limit' => 0]);
        $this->assertRead($this, $rows, 'cash movements');

        foreach ($rows as $row) {
            $movements[] = [
                'id' => (int) $row['id'],
                'code' => (string) $row['kod'],
                'date' => $this->day($row['datVyst']),
                'income' => (string) $row['typPohybuK'] === 'typPohybu.prijem',
                'amount' => (float) $row['sumCelkem'],
                'box' => $this->box,
                'storno' => filter_var($row['storno'] ?? false, \FILTER_VALIDATE_BOOL),
                'extIds' => array_values(array_map('strval', (array) ($row['external-ids'] ?? []))),
            ];
        }

        return $movements;
    }

    /**
     * Incoming CZK bank payments whose description marks them as cash carried to the bank.
     *
     * @return array<int, array<string, mixed>> empty when ABRAFLEXI_CASH_DEPOSIT_PATTERN is not set
     */
    protected function loadBankDeposits(): array
    {
        $pattern = trim((string) Shared::cfg('ABRAFLEXI_CASH_DEPOSIT_PATTERN', ''));

        if ($pattern === '') {
            return [];
        }

        $bank = new \AbraFlexi\Banka(null, $this->connection);
        $deposits = [];

        $rows = $bank->getColumnsFromAbraFlexi('full', ['typPohybuK' => 'typPohybu.prijem', 'limit' => 0]);
        $this->assertRead($bank, $rows, 'bank movements');

        foreach ($rows as $row) {
            if (
                mb_stripos((string) ($row['popis'] ?? ''), $pattern) !== false
                && (string) $row['mena'] === WithdrawalPlanner::CURRENCY
                && !filter_var($row['storno'] ?? false, \FILTER_VALIDATE_BOOL)
            ) {
                $deposits[] = ['id' => (int) $row['id'], 'date' => $this->day($row['datVyst']), 'amount' => (float) $row['sumCelkem']];
            }
        }

        return $deposits;
    }

    /**
     * Issued invoices to be paid in cash.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function loadCashInvoices(): array
    {
        $invoicer = new \AbraFlexi\FakturaVydana(null, $this->connection);
        $invoices = [];

        $rows = $invoicer->getColumnsFromAbraFlexi('full', ['formaUhradyCis' => 'code:HOTOVE', 'limit' => 0]);
        $this->assertRead($invoicer, $rows, 'cash invoices');

        foreach ($rows as $row) {
            $invoices[] = [
                'id' => (int) $row['id'],
                'code' => (string) $row['kod'],
                'date' => $this->day($row['datVyst']),
                'amount' => (float) $row['sumCelkem'],
                'remaining' => (float) $row['zbyvaUhradit'],
                'currency' => (string) $row['mena'],
                'storno' => filter_var($row['storno'] ?? false, \FILTER_VALIDATE_BOOL),
            ];
        }

        return $invoices;
    }

    /**
     * Create cash receipt paying the invoice on its issue date.
     *
     * @param array<string, mixed> $receipt
     */
    protected function settleInvoice(array $receipt): void
    {
        $invoice = new \AbraFlexi\FakturaVydana(null, $this->connection);
        $invoice->setDataValue('id', $receipt['invoiceId']);

        $paid = $invoice->hotovostniUhrada($receipt['amount'], [
            'pokladna' => $this->box,
            'typDokl' => \AbraFlexi\Functions::code((string) Shared::cfg('ABRAFLEXI_CASH_TYPE', 'STANDARD')),
            'datumUhrady' => $receipt['date'],
        ]);

        if (!$paid) {
            throw new \RuntimeException('Cannot settle invoice '.$receipt['invoice']);
        }

        $this->addStatusMessage(sprintf('Invoice %s paid in cash %s %.2f', $receipt['invoice'], $receipt['date'], $receipt['amount']), 'success');
    }

    /**
     * @return string[] comma separated document codes from configuration
     */
    private function codeList(string $key): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) Shared::cfg($key, '')))));
    }

    private function assertCzkBox(): void
    {
        $boxes = new \AbraFlexi\RW(null, $this->connection + ['evidence' => 'pokladna']);
        $found = $boxes->getColumnsFromAbraFlexi('full', ['kod' => \AbraFlexi\Functions::uncode($this->box)]);

        if (empty($found[0]) || (string) $found[0]['mena'] !== WithdrawalPlanner::CURRENCY) {
            throw new \RuntimeException('Invoices can be settled only into an existing CZK cash box, not '.$this->box);
        }
    }

    /**
     * An unread cash box must never be mistaken for an empty one.
     */
    private function assertRead(\AbraFlexi\RO $client, mixed $rows, string $what): void
    {
        if ($client->lastResponseCode !== 200 || !\is_array($rows)) {
            throw new \RuntimeException('Cannot read '.$what.' (HTTP '.$client->lastResponseCode.')');
        }
    }

    private function day(mixed $date): string
    {
        return $date instanceof \DateTimeInterface ? $date->format('Y-m-d') : substr((string) $date, 0, 10);
    }

    /**
     * Získat zůstatek pokladny k danému datu.
     *
     * @param \DatePeriod<\DateTimeImmutable, \DateTimeImmutable, null> $datePeriod
     */
    protected function getCashIncome(\DatePeriod $datePeriod): float
    {
        $weekSumData = $this->getSumsFromAbraFlexi(['sumCelkem'], [
            'datVyst' => $datePeriod,
            'typPohybuK' => 'typPohybu.prijem',
            'pokladna' => $this->box,
            'storno' => false,
        ]);

        // print_r($weekSumData);
        return \array_key_exists('group', $weekSumData) ? (float) $weekSumData['group']['value']['value']['income'] : 0.0;
    }

    /**
     * Vytvořit výdajový pokladní doklad.
     *
     * @param string $extId external ID preventing duplicates
     */
    protected function createCashExpense(float $amount, \DateTimeImmutable $date, string $extId = '', string $text = '', string $accounting = ''): self
    {
        $this->dataReset();
        $day = \AbraFlexi\Functions::dateToFlexiDate(\DateTime::createFromImmutable($date));
        $this->setData([
            'typPohybuK' => 'typPohybu.vydej', // Výdej
            'datVyst' => $day,
            'datUcto' => $day,
            'popis' => $text ?: $this->expenseText,
            'sumZklCelkem' => $amount,
            'sumCelkem' => $amount,
            'duzpPuv' => $day,
            'typDokl' => \AbraFlexi\Functions::code((string) Shared::cfg('ABRAFLEXI_CASH_TYPE', 'STANDARD')),
            'pokladna' => $this->box,
            'stavUzivK' => 'stavUziv.genKasa',
        ]);

        if ($extId !== '') {
            $this->setDataValue('id', $extId);
        }

        if (Shared::cfg('ABRAFLEXI_CASH_ROW')) {
            $this->setDataValue('rada', \AbraFlexi\Functions::code((string) Shared::cfg('ABRAFLEXI_CASH_ROW')));
        }

        $subitem = [
            'typPolozkyK' => 'typPolozky.ucetni',
            'stavUzivK' => 'stavUziv.genKasa',
            'autogen' => true,
            'datVyst' => $day,
            'cenaMj' => $amount,
            'sumZkl' => $amount,
            'sumCelkem' => $amount,
            'mnozMj' => 1,
            'kopTypUcOp' => true,
            'nazev' => 'výběr z pokladny',
        ];

        $this->addArrayToBranch($subitem);

        $accounting = $accounting ?: (string) Shared::cfg('ABRAFLEXI_CASH_ACCOUNTING', '');

        if ($accounting !== '') {
            $this->setDataValue('typUcOp', \AbraFlexi\Functions::code($accounting));
        }

        $this->sync();

        return $this;
    }

    /**
     * Zkontrolovat, zda již existuje výdajový doklad pro daný týden.
     *
     * Older releases dated the expense one day after the week end, so both days are checked.
     */
    protected function expenseExistsForWeek(\DateTimeImmutable $weekEnd): bool
    {
        $expenses = $this->getColumnsFromAbraFlexi(
            ['id', 'kod', 'datVyst', 'popis', 'sumCelkem'],
            [
                'typPohybuK' => 'typPohybu.vydej',
                'datVyst' => new \DatePeriod($weekEnd, new \DateInterval('P1D'), $weekEnd->modify('+1 day')),
                'popis' => $this->expenseText,
                'pokladna' => $this->box,
                'storno' => false,
            ],
        );

        return !empty($expenses);
    }
}
