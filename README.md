# Beepo for WordPress

Phone alerts for WordPress and WooCommerce sites, sent to a [Beepo](https://beepo.dev) chat. The wordpress.org listing text lives in `readme.txt`.

## Install with Composer

For Bedrock or other Composer-managed sites. From Packagist (every tag here):

```sh
composer require beepo/beepo-wp
```

Once the plugin is on wordpress.org it is also on [WP Packages](https://wp-packages.org) and [WPackagist](https://wpackagist.org) with no extra step: `composer require wp-plugin/beepo` or `composer require wpackagist-plugin/beepo`. All three install to `wp-content/plugins/beepo` (or `web/app/plugins/beepo` on Bedrock).

## How it works

1. A WordPress or plugin hook fires (new order, form entry, comment, PHP crash…).
2. An integration in `includes/integrations/` turns it into a card (`Beepo_Events::emit()`), if that event is switched on in Settings › Beepo.
3. The card goes into the `wp_beepo_queue` table and is sent at the end of the request (after `fastcgi_finish_request()` where available) to `POST https://api.beepo.dev/v1/events` with the source token. Failures retry from WP-Cron after 1, 5, 15 and 60 minutes. Fatal errors skip the queue.
4. Buttons point at `/wp-json/beepo/v1/action`. Beepo signs each press with the source's signing secret (`x-beepo-signature: t=<unix>,v1=<hex hmac-sha256 of "t.body">`); the plugin checks it (5 minute window, each press runs once) and runs the handler from the `beepo_action_handlers` filter as the user chosen in settings.
5. With a check-in URL saved, WP-Cron pings it every 5 minutes.

| File | Job |
| --- | --- |
| `beepo.php` | Plugin header, loads everything, `beepo_send()` |
| `includes/class-beepo-plugin.php` | Boot, cron schedules, activation |
| `includes/class-beepo-settings.php` | Options (token and secret in their own non-autoloaded options; `BEEPO_TOKEN`, `BEEPO_SIGNING_SECRET`, `BEEPO_API_URL` constants override) |
| `includes/class-beepo-admin.php` | Settings › Beepo page, Send test, delivery log, connect notice |
| `includes/class-beepo-queue.php` / `class-beepo-client.php` | Queue table, retries, HTTP |
| `includes/class-beepo-events.php` | `emit()`, button helpers |
| `includes/class-beepo-actions.php` | REST route, signature check, handlers |
| `includes/class-beepo-heartbeat.php` / `class-beepo-site-health.php` | Check-in ping, Site Health tests |
| `includes/integrations/*` | Site health, security, comments/users, forms, WooCommerce |

## Hooks for developers

- `beepo_send( array $card )`: queue your own card (Beepo event fields).
- `beepo_card` filter: change or cancel (`false`) any card; gets the plugin event id.
- `beepo_action_handlers` filter: add buttons' handlers, `'id' => function ( $payload, $who ) { return 'Done'; }`.
- `beepo_buttons_available` filter: force buttons on or off (for example on a staging site behind a tunnel).
- `beepo_order_accepted` action: runs when someone presses Accept on an order.

## Testing

Tested on WordPress 7.2, WooCommerce 11.4.1 and Contact Form 7 6.2.6 (PHP 8.3, MariaDB) against a mock Beepo API; [Plugin Check](https://wordpress.org/plugins/plugin-check/) 2.2.0 reports no errors. Not yet run against the real Beepo API or with WPForms, Gravity Forms, Elementor Pro, Fluent Forms, Ninja Forms or WooCommerce Subscriptions (their hooks follow each plugin's docs).

## Release

Push a version tag (`0.1.0`) and `.github/workflows/deploy.yml` publishes to wordpress.org's SVN. Bump the version in `beepo.php` (header and `BEEPO_VERSION`) and `readme.txt` (Stable tag, Changelog) first. Packagist picks up every tag on its own, through its GitHub hook.
