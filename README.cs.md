# AbraFlexi Cashier

![Cashier](abraflexi-cashier.svg?raw=true)

> Automatizované "vysávání" hotovosti z pokladny ve vašem AbraFlexi systému

![PHP Version](https://img.shields.io/badge/php-%3E%3D8.1-blue)
![AbraFlexi](https://img.shields.io/badge/AbraFlexi-compatible-brightgreen)
![Dry Run](https://img.shields.io/badge/dry--run-supported-yellow)

## 📋 Popis

Tento nástroj postupně prochází všechny týdny od nejstaršího pohybu v pokladně až po současnost a vystavuje výdajové pokladní doklady dle aktuálního zůstatku.

- Iterace po týdnech (od nejstaršího záznamu)
- Možnost spustit v "dry-run" módu (bez zápisu)
- Integrace s [AbraFlexi REST API](https://doc.abraflexi.eu/)
- Snadné rozšíření a přizpůsobení

## 🛠️ Instalace

```bash
git clone https://github.com/VitexSoftware/abraflexi-cashier.git
cd abraflexi-cashier
composer install


MultiFlexi
----------

Pokladník pro AbraFlexi je připraven běžet jako [MultiFlexi](https://multiflexi.eu) aplikace.

Podívejte se na kompletní [stránku přehedu aplikací](https://www.multiflexi.eu/apps.php).

[![MultiFlexi App](https://github.com/VitexSoftware/MultiFlexi/blob/main/doc/multiflexi-app.svg)](https://www.multiflexi.eu/apps.php)

## Výdaj ke každému příjmu

S `ABRAFLEXI_CASH_MODE=per_income` vznikne ke každému nestornovanému hotovostnímu příjmu ve zvoleném období výdaj se stejným datem a částkou. Externí ID `ext:cashier:vydej-<id příjmu>` brání duplicitám.

`ABRAFLEXI_CASH_SETTLE_INVOICES=true` navíc ke každé neuhrazené korunové faktuře s hotovostní formou úhrady vytvoří příjem s datem vystavení faktury. Zapínejte jen tehdy, když víte, že faktury byly opravdu zaplaceny v hotovosti.

Hotovost odnesená do banky není osobní spotřeba. Nastavte `ABRAFLEXI_CASH_DEPOSIT_PATTERN` (například `VKLAD HOTOVOSTI`) a ke každému příchozímu korunovému bankovnímu pohybu s tímto textem v popisu vznikne vlastní pokladní výdaj (výchozí předpis `PP2-VÝDEJ`, externí ID `ext:cashier:vklad-<id pohybu>`). Vložená částka se odečte od nejnovějších předchozích příjmů, jejichž výdaje se o ni zkrátí. V dalších bězích ponechte stejný text.

Vyloučené příjmy (`ABRAFLEXI_CASH_SKIP_RECEIPTS`) zůstanou v pokladně, k vyloučeným fakturám (`ABRAFLEXI_CASH_SKIP_INVOICES`) nevznikne příjem. Neznámý kód běh zastaví.

Pokud by pokladna některý den šla do minusu nebo neskončila prázdná, nic se nezapíše (návratový kód 2).

Výchozí režim `weekly` vytváří jeden výdaj týdně. U již zpracovaného období režimy nestřídejte, `weekly` výdaje ke každému příjmu nepozná. `ABRAFLEXI_CASH_DRY_RUN=true` nebo `--dry-run` pouze vypíše, co by se provedlo.
