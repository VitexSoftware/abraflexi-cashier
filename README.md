# Cashier for AbraFlexi

![Cashier](abraflexi-cashier.svg?raw=true)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](LICENSE)
![Packaging: deb](https://img.shields.io/badge/packaging-.deb-red?logo=debian&logoColor=white)

**Cashier for AbraFlexi** is a PHP-based tool that helps manage your cash register by generating weekly expense receipts based on the current balance in your AbraFlexi account.

## Features

- Iterates through weeks from the earliest transaction to the most recent
- Calculates weekly cash income
- Automatically creates an expense receipt at the end of each week
- Supports dry-run mode for simulation without data changes
- Easily extendable and configurable

## Configuration

You can set the following environment variables to control behavior:

- `ABRAFLEXI_URL`, `ABRAFLEXI_LOGIN`, `ABRAFLEXI_PASSWORD`, `ABRAFLEXI_COMPANY`
- `ABRAFLEXI_CASH_MODE` – `weekly` (default) or `per_income`
- `ABRAFLEXI_CASH_FIX_SCOPE` – `last_month` (default), `last_year`, `2020-01-01>2020-12-31`, …
- `ABRAFLEXI_CASH_BOX` – default `POKLADNA KČ`
- `ABRAFLEXI_CASH_ROW`
- `ABRAFLEXI_CASH_TYPE` – default `STANDARD`
- `ABRAFLEXI_CASH_ACCOUNTING`
- `ABRAFLEXI_CASH_TEXT` – default `Osobní spotřeba`
- `ABRAFLEXI_CASH_SETTLE_INVOICES` – see below, default `false`
- `ABRAFLEXI_CASH_DRY_RUN` – report only, default `false`
- `ABRAFLEXI_CASH_SKIP_INVOICES`, `ABRAFLEXI_CASH_SKIP_RECEIPTS` – comma separated codes to leave alone
- `ABRAFLEXI_CASH_DEPOSIT_PATTERN`, `ABRAFLEXI_CASH_DEPOSIT_TEXT`, `ABRAFLEXI_CASH_DEPOSIT_ACCOUNTING` – cash deposits to the bank, see below

## One expense for every income

With `ABRAFLEXI_CASH_MODE=per_income` every non-cancelled cash income in the scope gets an expense with the same date and amount. The external ID `ext:cashier:vydej-<income id>` prevents duplicates.

`ABRAFLEXI_CASH_SETTLE_INVOICES=true` also creates a cash receipt, dated on the invoice issue date, for every unpaid CZK invoice with the cash payment form. Use it only when you know those invoices were really paid in cash.

Cash carried to the bank is not personal consumption. Set `ABRAFLEXI_CASH_DEPOSIT_PATTERN` (for example `VKLAD HOTOVOSTI`) and every incoming CZK bank movement in the scope with that text in its description gets its own cash expense (`PP2-VÝDEJ` by default, external ID `ext:cashier:vklad-<bank id>`). The deposited amount is taken from the latest incomes received before it, whose own expenses are reduced accordingly. Keep the same pattern on every following run.

Excluded receipts (`ABRAFLEXI_CASH_SKIP_RECEIPTS`) stay in the cash box. Excluded invoices (`ABRAFLEXI_CASH_SKIP_INVOICES`) get no new receipt. An unknown code stops the run.

Do not switch between `weekly` and `per_income` for an already processed period: `weekly` does not recognise expenses created per income.

Nothing is written (exit code 2) if the cash box would become negative on any day or would not end empty.

```bash
abraflexi-cashier-withdrawal --dry-run --mode=per_income --scope='2020-01-01>2020-12-31' --output=report.json
```

Options: `--environment=FILE`, `--scope=`, `--mode=`, `--settle-invoices`, `--dry-run`, `--output=`.

## Contributing

Contributions are welcome! Feel free to open issues or submit pull requests.

## License

This project is licensed under the MIT License.

---

**Project Homepage:** [github.com/VitexSoftware/abraflexi-cashier](https://github.com/VitexSoftware/abraflexi-cashier)

MultiFlexi
----------

Cashier for AbraFlexi is ready for run as [MultiFlexi](https://multiflexi.eu) application.

See the full list of ready-to-run applications within the MultiFlexi platform on the [application list page](https://www.multiflexi.eu/apps.php).

[![MultiFlexi App](https://github.com/VitexSoftware/MultiFlexi/blob/main/doc/multiflexi-app.svg)](https://www.multiflexi.eu/apps.php)
