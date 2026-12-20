# Stapleport Collect for Moodle

Beta payment gateway for **Enrolment on payment** (enrol_fee) only. Tested with Moodle 4.5.17+ on the SP test network. Use a dedicated payment account for this enrolment method. Live BNB Smart Chain USDT (chain 56) is unverified. Keep test mode enabled for evaluation.

## Install and try

1. Use Moodle 4.5, 64-bit PHP 8.3 with cURL and JSON, HTTPS, an accurate system clock and outbound HTTPS access. Back up your site.
2. Extract [the release ZIP](https://github.com/ZWJKFLC/moodle-paygw_stapleport/releases) into payment/gateway so that payment/gateway/stapleport/version.php exists. Run `php admin/cli/upgrade.php --non-interactive` from the Moodle root.
3. Enable Stapleport under Manage payment gateways. Create a payment account, configure its Stapleport gateway with your public EVM receiving address, select Stapleport Testnet (78756) and enable it. Never supply a seed or private key.
4. Enable Enrolment on payment. Add that method to a visible course with the dedicated account and a positive USD, EUR or CNY fee. The checkout includes Moodle's rounded gateway surcharge and uses ECB rates via Frankfurter for EUR and CNY.
5. As a signed-in learner without access, open the course, choose Stapleport, and proceed. Check the network and amount. Use the wallet, QR or copy controls. In test mode you can request free coins or try automatic payment without a wallet. Transactions are public.
6. Keep the tab open for verification. A test confirmation must survive refresh without a Moodle payment or course access. Use a new fee instance to repeat. [1.21 USDSP test receipt](https://blockscan-test.stapleport.com/tx/0xe81ba324ade0ce3b733970a7241019dd91fba3fedc02ccfcd5620c45cbca3c59).

## Boundaries and data

Verification runs on page requests. No background worker is included. Return to checkout if interrupted. Only a verified live payment can trigger Moodle delivery. One completion per learner and fee instance. No renewals or automated refunds. Review changed terms, expired, late, partial or excess payments manually before any retry. Do not pay twice.

The plugin stores learner and enrolment instance IDs, terms, quote, invoice and verification data in Moodle and implements the privacy API. Collect receives a random channel reference, address and amount. Verification uses external blockchain and Collect services. Browser wallet, explorer and test faucet requests can expose addresses and network metadata. Review your site's privacy and retention policies before enabling.

## Development and support

From ui run `npm ci && npm test && npm run build`. The generated checkout.html is included. GPLv3 or later. See LICENSE, LICENSE-ISC and THIRD_PARTY.txt for bundled code.

[GitHub Issues](https://github.com/ZWJKFLC/moodle-paygw_stapleport/issues) or [Discord](https://discord.gg/R2mCNM9GgT) via /ask. Redact personal details and credentials.

Database validation used MariaDB 10.11. PostgreSQL has not been independently tested. No API key or paid subscription is required. Blockchain network fees may apply to live transfers.
