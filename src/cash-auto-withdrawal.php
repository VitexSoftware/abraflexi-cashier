#!/usr/bin/env php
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

require_once __DIR__.'/../vendor/autoload.php';

use AbraFlexi\Cash\Cashier;
use Ease\Shared;

// Define Application Name
\defined('APP_NAME') || \define('APP_NAME', 'AbraFlexi Cash Vacuum');

$options = getopt('o:e:', ['output:', 'environment:', 'dry-run', 'scope:', 'settle-invoices', 'mode:']);
$envFile = $options['environment'] ?? $options['e'] ?? (file_exists(__DIR__.'/../.env') ? __DIR__.'/../.env' : null);

// Load configuration from environment or .env file
Shared::init(
    ['ABRAFLEXI_URL', 'ABRAFLEXI_LOGIN', 'ABRAFLEXI_PASSWORD', 'ABRAFLEXI_COMPANY'],
    $envFile,
);

$destination = $options['output'] ?? $options['o'] ?? Shared::cfg('RESULT_FILE', 'php://stdout');
$scope = $options['scope'] ?? Shared::cfg('ABRAFLEXI_CASH_FIX_SCOPE', 'last_month');
$mode = $options['mode'] ?? Shared::cfg('ABRAFLEXI_CASH_MODE', 'weekly');
$dryRun = \array_key_exists('dry-run', $options) || filter_var(Shared::cfg('ABRAFLEXI_CASH_DRY_RUN', false), \FILTER_VALIDATE_BOOL);
$settle = \array_key_exists('settle-invoices', $options) || filter_var(Shared::cfg('ABRAFLEXI_CASH_SETTLE_INVOICES', false), \FILTER_VALIDATE_BOOL);

$exitcode = 0;
$report = [];
$cashier = null;

try {
    if (!\in_array($mode, ['weekly', 'per_income'], true)) {
        throw new \InvalidArgumentException('Unknown ABRAFLEXI_CASH_MODE '.$mode);
    }

    if ($settle && $mode !== 'per_income') {
        throw new \InvalidArgumentException('Settling invoices requires ABRAFLEXI_CASH_MODE=per_income');
    }

    $cashier = new Cashier($scope);

    if (Shared::cfg('APP_DEBUG')) {
        $cashier->logBanner();
    }

    if ($dryRun) {
        $cashier->enableDryRun();
        $cashier->addStatusMessage('Running in DRY-RUN mode. No real changes will be saved.');
    }

    if ($mode === 'per_income') {
        $report = $cashier->withdrawPerIncome($settle);
        $exitcode = $report['problems'] ? 2 : 0;
    } else {
        $report = $cashier->fixAll();
    }
} catch (\Exception $exception) {
    $exitcode = 1;
    $report['error'] = $exception->getMessage();
    fwrite(\STDERR, $exception->getMessage().\PHP_EOL);
}

$report['exitcode'] = $exitcode;
$written = file_put_contents($destination, json_encode($report, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE).\PHP_EOL);

if ($cashier !== null) {
    $cashier->addStatusMessage(sprintf('Saving result to %s', $destination), $written ? 'success' : 'error');
}

exit($exitcode);
