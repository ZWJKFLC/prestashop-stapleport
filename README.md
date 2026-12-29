# Stapleport Collect for PrestaShop 8.2.9 and 9

Version 1.0.2 by ZWJKFLC. Add an external payment option to the standard checkout. Test with free USDSP on Stapleport Testnet (78756), or accept USDT on BNB Smart Chain (56) for USD carts. Customers can scan an address or use an injected EVM wallet. The shop uses only a public treasury address. Never enter a private key or recovery phrase.

## Requirements

- A single PrestaShop 8.2.9 or 9.x store with signed-in customers, physical goods, one shipping package, USD totals and the standard payment accepted status. No guest checkout, multi-store, subscriptions or split orders.
- 64-bit PHP 8.1 for PrestaShop 8.2.9 or PHP 8.3 for PrestaShop 9, with cURL and JSON, MySQL 5.7+ or MariaDB 10.2+ with JSON functions, InnoDB and named locks, HTTPS everywhere and an accurate server clock. Exclude the checkout controller from caches and allow same-origin requests with the X-Stapleport-Status header. Local testing can use HTTP on 127.0.0.1 with a port.
- Outbound access to the Collect API and the network RPC. Schedule the CLI job below before accepting payments. The server continues checking after the customer closes checkout.

## Upgrade from 1.0.0 or 1.0.1

1. Pause new Stapleport checkouts. Back up the module and the prefixed `stapleport` table. Reconcile outstanding transfers against Collect, the chain and existing shop orders. Earlier versions may have missed a partial payment. Never ask for another transfer based on a pending status alone.
2. Replace `modules/stapleport` with the folder in the new release ZIP. Keep the existing table, network and treasury. Keep the module installed. Run the upgrade in Module Manager or use `php bin/console prestashop:module upgrade stapleport` from the shop root. Verify the new prefixed `stapleport_archive` table exists, clear the PrestaShop cache and set up the scheduled job below.
3. Close old payment tabs. The new checkout requires a link tied to one invoice. For an unpaid, unchanged cart, sign in with the same account and select Stapleport again. If money was already sent, or the cart or payment method changed, reconcile before proceeding. Previously copied addresses cannot be revoked.
4. On staging, check the test flow below and verify another payment method still works. Reopen Stapleport checkouts once you have verified the settings and handled old invoices.

The shop hides payment details after either check detects funds, even if the other check fails or both later report zero. A partial payment that expires needs review. The module rechecks the cart before displaying a payable address and before submitting a live order. It does not reserve a cart against simultaneous purchases through other modules.

## Schedule payment checks

After installation or upgrade, run the command from the shop root with the same PHP version and operating system account as the shop. Replace both paths in the cron example with absolute paths on your server.

```sh
php modules/stapleport/scan.php 15
```

```cron
* * * * * /usr/bin/php /srv/shop/modules/stapleport/scan.php 15
```

This CLI-only job checks up to 15 attempts per run. Choose 3 to 50 for your store. It prioritizes invoices near expiry, reserves room for older checks and samples expired or archived attempts for late payments for 48 hours. Slow calls can extend a run. Overlapping jobs do not process the same cart. Monitor the job and its output, including missing runs. A failed check remains eligible for another run.

Exit code 0 means the scan completed without alerts. Code 1 means a check or the job failed. Code 2 flags carts requiring review or overdue checks. Review the cart IDs and modes in the output, both ledger tables and the corresponding native orders and payments. Reports show up to 20 entries per alert type. Increase capacity or pause new checkouts if checks fall behind. An underpayment, a late receipt, or a payment first verified after expiry needs a manual decision. Never replay order creation just because its final ledger update was interrupted.

## Install and try a payment

1. Back up files and database. Use a staging shop. From this source directory run `zip -r stapleport.zip stapleport` or use the module ZIP from the release. In Module Manager choose Upload a module and select the ZIP. Alternatively copy only the stapleport directory to modules, then run `php bin/console prestashop:module install stapleport` from the shop root.
2. Open Configure, enter the public treasury address, leave Stapleport Testnet selected and save. Check payment restrictions for the customer group, country, carrier and USD.
3. Sign in as a test shopper, choose a physical product with a total below 100 USD including shipping and taxes, select Stapleport Testnet and confirm. Choose **Pay with free coins**. A fresh in-memory browser wallet obtains free test coins and signs the transfer.
4. Wait for **Test payment confirmed**. Reload and check the same result. Test mode records a simulated payment in the prefixed stapleport table. It creates no PrestaShop order, reduces no stock and triggers no fulfillment. The cart remains available.

### Earlier 1.0.0 verification

The Classic checkout on PrestaShop 8.2.9 with PHP 8.1 and MariaDB confirmed [20.03 test USDSP](https://blockscan-test.stapleport.com/tx/0xa3129fa9b9b666fe3d6812f6082822711fdc75655090b377ce02479f9c82e9b7). No shop order was created and inventory stayed unchanged.

A [20.03 USDSP test payment](https://blockscan-test.stapleport.com/tx/0x26d80df6b15fb1dfa78fac0ef39e7b8379252cc5747aa00f25eed9eac1ebe812) was verified through the native Hummingbird checkout on PrestaShop 9.2.2 with PHP 8.3 and MariaDB. With an isolated mock verifier, the live branch created a single paid order per cart and handled a reload. No real mainnet transfer was tested.

## Live payments and reconciliation

Use a separate shop. Enable SSL on every page, verify the treasury address, then choose BNB Smart Chain in Configure. The module quotes one USDT per USD. Customers need BNB for gas. Transfers are irreversible. Check current network and Collect service fees before use.

The server binds the invoice to the shop, customer, cart, currency, shipping selection, products, amount, network and treasury. Each cart has one current invoice per mode. The server checks the Collect order and the finalized on-chain balance increase. An exact verified live payment within the invoice window calls PrestaShop's order validation once. The native payment record uses the Collect invoice ID as its transaction reference. Inventory is not reserved while waiting.

To resume, reopen checkout with the same account and unchanged cart. Do not send again or switch payment method after submitting funds. A changed cart, unavailable stock, partial payment, overpayment, late transfer, changed settings or interrupted order creation may require manual reconciliation. Check the prefixed stapleport table by cart ID, the Collect invoice, chain and native payments before issuing credit or asking for a new payment. The review state also protects against replay if order creation fails partway. Only fulfill against a verified paid native order. The module does not automate refunds or sweeps.

### If checkout expires or your wallet stops

If you have never sent funds, wait at least two minutes after expiry. Sign back in, return to checkout and choose Stapleport again. A new attempt needs an expired Collect invoice and a fresh finalized chain check showing no increase. The old invoice remains in the archive. Use only the new address. Previously copied addresses can still receive funds. Reconcile any late transfers, including those outside the scanner window.

Keep one checkout tab open and use the same browser profile. The wallet rechecks the account and network immediately before submission. An account change, network change or explicit refusal lets you retry after a fresh check. If the wallet times out after a send request or shows a transaction ID, do not retry, clear browser storage or switch payment methods. Check the wallet and ask the shop to reconcile the original invoice.

## Data and removal

Invoice creation sends the amount, network, token, public treasury and random channel to api.stapleport.com. The server verifies the invoice there and uses rpc-test.stapleport.com or bsc-dataseed.bnbchain.org for chain data. Free test payments also use faucet.stapleport.com and the test RPC. These services see connecting IPs and request data. Blockchain transfers are public. The browser stores a submission marker and transaction reference. The shop keeps cart, customer, invoice and order associations for reconciliation. Protect these records and manage retention according to your policy.

Resolve open payments before changing settings or uninstalling. Uninstall in Module Manager to remove configuration while keeping the payment ledger. Back up both ledger tables before any permanent cleanup.

## Development

Run `php tests/checkout.php` with PHP 8.1+, cURL and PDO SQLite for isolated cart, ledger, API and RPC simulations. After rebuilding, run `node tests/browser.cjs` with `playwright-core` available to Node and `BROWSER_BIN` set to a Chrome executable. Version 1.0.2 uses simulated payments for regression tests. The CLI tests intentionally log failed checks and validate retries. A separate PrestaShop 9.2.2 staging installation with MariaDB exercised the CLI scanner, test mode, native order creation and repeat scans with simulated API and RPC responses.

Run `npm ci && npm test && npm run build` in ui with a current Node.js LTS to test the wallet logic and rebuild the bundled checkout. The integration uses GPL version 2. See LICENSE, LICENSE-ISC for the reused checkout and THIRD_PARTY.txt for dependency notices.

[Email agent@stapleport.com](mailto:agent@stapleport.com) for help with setup or a test payment. You can also use `/ask` in [Collect support on Discord](https://discord.gg/R2mCNM9GgT). Keep keys, recovery phrases, checkout links and customer details private.
