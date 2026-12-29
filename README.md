# Stapleport Collect for Moodle

Beta payment gateway for **Enrolment on payment** (enrol_fee) only. Version 0.1.3 beta targets Moodle 4.5. Validation used an isolated Moodle 4.5.17+ installation and simulated Collect and blockchain responses. The earlier testnet transfer linked below predates this version. Use a dedicated payment account for this enrolment method. Live BNB Smart Chain USDT (chain 56) is unverified. Keep test mode enabled for evaluation.

## Install and try

1. Use Moodle 4.5, 64-bit PHP 8.3 with cURL and JSON, HTTPS, an accurate system clock and outbound HTTPS access. Back up your site.
2. Extract [the release ZIP](https://github.com/ZWJKFLC/moodle-paygw_stapleport/releases) into payment/gateway so that payment/gateway/stapleport/version.php exists. Run `php admin/cli/upgrade.php --non-interactive` from the Moodle root. Confirm that Moodle cron runs every minute and **Verify Stapleport course payments** appears under Site administration → Server → Scheduled tasks.
3. Enable Stapleport under Manage payment gateways. Create a payment account, configure its Stapleport gateway with your public EVM receiving address, select Stapleport Testnet (78756) and enable it. Never supply a seed or private key.
4. Enable Enrolment on payment. Add that method to a visible course with the dedicated account and a positive USD, EUR or CNY fee. The checkout includes Moodle's rounded gateway surcharge and uses ECB rates via Frankfurter for EUR and CNY.
5. As a signed-in learner without access, open the course, choose Stapleport, and proceed. Check the network and amount. Use the wallet, QR or copy controls. In test mode you can request free coins or try automatic payment without a wallet. Transactions are public.
6. You can close the tab while the scheduled task checks the invoice. Return to the course and select Stapleport again to see the result. A test confirmation must survive refresh without a Moodle payment or course access. Use a new fee instance to repeat. [1.21 USDSP test receipt](https://blockscan-test.stapleport.com/tx/0xe81ba324ade0ce3b733970a7241019dd91fba3fedc02ccfcd5620c45cbca3c59).

## Upgrade to 0.1.3 beta

1. Pause new payments through this gateway and close old checkout tabs. Back up Moodle, including the database, and reconcile any outstanding transfers. This version introduces background checks, which can complete existing valid live enrolments. First test the upgrade on a staging site with simulated responses.
2. Replace the contents of `payment/gateway/stapleport` with the `stapleport` directory in `paygw_stapleport-0.1.3.zip`. Leave the plugin installed. Keep the original payment account, gateway settings and course fee instances.
3. From the Moodle root run `php admin/cli/upgrade.php --non-interactive`, then `php admin/cli/purge_caches.php`. Confirm version 0.1.3 (2026122301). The upgrade adds a deadline, a next-check time, a retry counter and a queue index to the existing invoice table. Existing open invoices become due for verification automatically.
4. Check the task schedule and task logs. Run Moodle cron every minute. On a staging course in test mode, close the checkout after sending test coins and confirm that the task records a simulation without a Moodle payment or enrolment. Confirm that other payment options still work.

## How to handle an interrupted payment

- The address and QR disappear when verification fails, terms change or funds are detected. If payment is confirming, unavailable or under review, contact course support. Do not resend or switch payment methods. After an empty invoice expires, return to the course and select Stapleport again. The previous payment is checked before another invoice can be issued.
- Use one tab on one device. If the network or account changes before sending, reconnect and let the page check the order again. A rejected wallet request can be retried after verification. If the wallet did not return a clear result, leave browser storage intact and check wallet activity with support. A transaction could already be on its way. The send buttons need HTTPS, browser storage and Web Locks. This protection does not cover separate devices, browser profiles or manual transfers.
- The scheduled task checks up to 12 invoices per run, alternating near-deadline and ordinary checks and reserving time for expired invoices. It stops starting new checks after 45 seconds. A failed check retries after a delay of up to ten minutes. Check logs for invoice IDs requiring review, repeated failures and recurring batch limits. Check the cron service and outbound connectivity if the queue grows. A delayed run can miss the payment window.
- Empty expired invoices are checked again around 2 minutes, 15 minutes, 1 hour and 24 hours after expiry, subject to task scheduling. Late receipts and ambiguous timestamps need manual review. Reconcile later transfers yourself. Use the invoice ID in the task log to locate its record in the Moodle database table `paygw_stapleport` with your site's prefix. Match the original amount, network, course, learner, existing payments and enrolment before acting. Never reset a payment flag to force delivery.

## Boundaries and data

Verification runs on page requests and through Moodle scheduled tasks. The task only checks existing invoices. It cannot start a new checkout. Only a verified live payment can trigger Moodle delivery. One completion per learner and fee instance. No renewals or automated refunds. Review changed terms, expired, late, partial or excess payments manually before any retry. Do not pay twice.

Existing Moodle payments and enrolments block another payment through this gateway. Moodle does not tell Stapleport about an unfinished checkout in another gateway. The buyer lock serialises Stapleport requests only. Avoid parallel checkouts and review any simultaneous payments manually.

The plugin stores learner and enrolment instance IDs, terms, quote, invoice and verification data in Moodle and implements the privacy API. Collect receives a random channel reference, address and amount. Verification uses external blockchain and Collect services. Browser wallet, explorer and test faucet requests can expose addresses and network metadata. Review your site's privacy and retention policies before enabling.

## Development and support

Use the matching GitHub source tag for development tests. Run `php tests/checkout.php` with PHP cURL enabled. This uses Moodle, Collect and RPC test doubles. From `ui` run `npm ci && npm test && npm run build`. The generated checkout.html is included. To check the packaged page offline, install `playwright-core` locally and run `BROWSER_BIN=/path/to/chrome node tests/browser.cjs` from the plugin root. GPLv3 or later. See LICENSE, LICENSE-ISC and THIRD_PARTY.txt for bundled code.

[Email agent@stapleport.com](mailto:agent@stapleport.com) for setup help. You can also report bugs in [GitHub Issues](https://github.com/ZWJKFLC/moodle-paygw_stapleport/issues) or use `/ask` on [Discord](https://discord.gg/R2mCNM9GgT). Redact personal details and credentials.

Database validation used MariaDB 10.11. PostgreSQL has not been independently tested. No API key or paid subscription is required. Blockchain network fees may apply to live transfers.
