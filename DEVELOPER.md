## Install in production environment
Run `composer install --no-dev`

## Start with Docker
### Requirements
- Docker >= v17.04.0+
- docker-compose >= v1.17.0

### Running with docker directly
```
> docker-compose up -d
> docker exec -u 1000:1000 -it wp_plugin_wordpress composer install -d ./wp-content/plugins/woocommerce-gateway-placetopay
```

#### If support for Makefile exists
```
> make install
```
> The container listen in port 6969: `http://127.0.0.1:6969/`

#### Admin Backend
```
http://127.0.0.1:6969/wp-login.php
```


### Code structure
`src/GatewayMethod.php` is the gateway registered in WooCommerce: it holds the settings and receives the
WooCommerce entry points, the work is done by the services:

| Path | Responsibility |
|---|---|
| `src/GatewaySettings.php` | Resolved gateway configuration used by the services |
| `src/Order/OrderMeta.php` | Payment meta keys and HPOS-safe reads (fallback to meta written by versions <= 3.2.x) |
| `src/Order/OrderRepository.php` | Order queries through `wc_get_order` / `wc_get_orders` |
| `src/Order/OrderLock.php` | Lock of an order in the database, so simultaneous requests do not charge its saved card twice |
| `src/Order/UnpaidOrderGuard.php` | Queries the session before WooCommerce cancels an unpaid order |
| `src/Checkout/CheckoutValidator.php` | Buyer data, amount limits and pending orders validation |
| `src/Checkout/RedirectionScript.php` | Redirection or lightbox script on the order pay page |
| `src/Payment/PaymentRequestFactory.php` | Data of every request that starts a payment or saves a card: session of an order, charge of a saved card, session to save a card |
| `src/Payment/PaymentProcessor.php` | Sends the payments of the orders (session or charge of a saved card), records them and updates the order |
| `src/Payment/PaymentResultHandler.php` | Applies a session result to the order (return, notification and cron) |
| `src/Payment/RefundProcessor.php` | Refund button of the order: reverse of the approved transaction, result saved in the meta of each refund |
| `src/Transactions/TransactionsTable.php` | Table of payment attempts of the white label (`{prefix}{client}_transactions`), created and upgraded when the plugin loads |
| `src/Transactions/TransactionRepository.php` | Reads, writes and searches the attempts |
| `src/Transactions/TransactionRecorder.php` | Records each attempt when the session is created and each time its result is read |
| `src/SavedCards/SavedCards.php` | Saved cards as `WC_Payment_Token_CC` (token of the service, franchise, last digits, expiration, environment): save, offer only those of the current environment, invalidate in the service when deleted |
| `src/SavedCards/CardIcon.php` | Logo of the franchise of a saved card (icons of WooCommerce) for My account, the classic checkout and the admin page |
| `src/SavedCards/CardEnrollment.php` | Session to save a card (subscription) from My account or from the checkout, and its return |
| `src/SavedCards/CardEnrollmentResult.php` | Result of the return of the session to save a card |
| `src/Notification/NotificationHandler.php` | Notification endpoint: signature validation and processing |
| `src/Cron/PendingOrdersProcessor.php` | Queries the sessions of the orders still waiting for payment |
| `src/Admin/AdminPage.php` | Admin page (WooCommerce > client name): menu, assets and REST routes |
| `src/Admin/SettingsSchema.php` | Settings fields by section, saved with the WooCommerce settings API of the gateway |
| `src/Admin/ConnectionTester.php` | Tests the credentials against the payment service before saving them |
| `src/Admin/LogReader.php` | Reads the WooCommerce log files of the gateway |
| `src/Admin/Diagnostics.php` | Server, store and integration checks of the diagnostics tab |
| `src/Admin/TransactionsView.php` | Attempts as the transactions tab and the order show them |
| `src/Admin/OrderPaymentBox.php` | Payment box of the order: attempts and query of the session status |
| `src/Admin/SavedCardsView.php` | Saved cards of the buyers as the saved cards tab shows them |
| `admin/src/` | React app of the admin page, built to `assets/build/` |

Orders must only be accessed with the order CRUD (`wc_get_order()`, `$order->get_meta()`,
`$order->update_meta_data()`, `$order->save()`), never with `get_post_meta()`/`update_post_meta()`,
so the plugin works with HPOS and with the posts storage.

Changes to the payment flow are verified end to end in a local store with `tests/e2e/verify.sh`, see
[VERIFICATION.md](VERIFICATION.md).

The WooCommerce functions and hooks with non-obvious behavior used by the plugin (for example the
stock functions) are described in [WOOCOMMERCE_FUNCTIONS.md](WOOCOMMERCE_FUNCTIONS.md).

### Admin page
The admin page is a React app with the WordPress components (`@wordpress/components`). React and the
components are the ones of WordPress, the build only contains the code of the page. It needs Node 20 or higher:

```bash
npm ci
npm run build   # or `npm run start` to rebuild on every change
```

`assets/build/` is not in git, `make compile` (`generate-white-label.sh`) builds it once before creating the zips
of all the clients. It runs `npm ci` only when `package-lock.json` changed and the build only when the page changed.

- The page must work from the minimum WordPress version of the plugin (6.5): use only components that exist
  in it. JSX is compiled with `createElement` (`babel.config.json`) because the `react-jsx-runtime` script
  that the default build requires exists only since WordPress 6.6.
- The texts are translated in PHP (`src/Admin/AdminStrings.php`, with the `.po` files of the plugin) and
  sent to the page, so the page needs no JavaScript translation files.
- The settings are still the WooCommerce settings fields of the gateway (`CountryConfig::getFields()`), each
  white label shows its own fields. A new field goes to its section in `SettingsSchema::SECTIONS`.

### Useful file paths
Log for the plugin in development or testing environment
> wp-content/uploads/wc-logs/PlacetoPay-xxx.log

Path to the cron file is:
> wp-content/plugins/woocommerce-gateway-placetopay/cron/ProcessPendingOrderCron.php

If the cron does not process orders on your server, pass the site URL as an argument:

```bash
php wp-content/plugins/woocommerce-gateway-placetopay/cron/ProcessPendingOrderCron.php https://my-store.com
```


## Request example for the notification url:

``Note: It is only possible if you are in a test or development environment``

1. Make an example purchase
2. Copy the session number and the purchase order number on the PlacetoPay platform
3. Paste in **requestId** and **reference** respectively
4. Execute the request and it will respond with a code, it is the signature
5. Use the signature to execute the request again and simulate the process

```rest
Request: https://mysite.com/wp-json/placetopay-payment/v2/callback/
Method: POST
{
  "status": {
    "status": "APPROVED",
    "message": "Se ha aprobado su pago",
    "reason": "00",
    "date": "2016-09-15T13:49:01-05:00"
  },
  "requestId": 58,
  "reference": "ORDER-1000",
  "signature": "feb3e7cc76939c346f9640573a208662f30704ab"
}

```

### Compress Plugin As Zip File

In terminal run
```bash
make compile
```

Or adding version number in filename to use
```bash
make compile PLUGIN_VERSION=_X.Y.Z
```

## Translations

### Supported languages
- Spanish (es_ES)
- Spanish Colombian (es_CO)
- Spanish Costa Rican (es_CR)
- Spanish Chile (es_CL)
- Spanish Puerto Rican (es_PR)
- English (en)

### Conversion
Because WordPress handles languages by regionalization, we must support individual languages.
The changes must be made in the woocommerce-gateway-placetopay-es_ES.po file,
which will apply the changes for the languages
  - es_ES
  - es_CO
  - es_CR
  - es_PR

In addition, the changes must also be supported for woocommerce-gateway-placetopay-es_CL.po
In this way, we handle only two files (woocommerce-gateway-placetopay-es_ES.po,
and woocommerce-gateway-placetopay-es_CL.po) and still support all other languages by localization.

Make the respective changes to the files specified above and run the following command in the root of the project
```
> php -f commands/ResolveTranslationsCommand.php
```
