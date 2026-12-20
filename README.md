![Beepo for WordPress](.wordpress-org/banner-1544x500.png)

# Beepo for WordPress

Get a push on your phone when something on your WordPress site needs you: a new WooCommerce order, a form entry, a comment to approve, a PHP crash, a new administrator, or the site going down. Cards land in a [Beepo](https://beepo.dev) chat, and their buttons act on the site: **Mark complete**, **Approve**, **Spam**, **Confirm booking**, **Log them out**.

[Download the latest release](https://github.com/adam-computer/beepo-wp/releases/latest) · [Guide](https://docs.beepo.dev/guides/wordpress) · [beepo.dev/integrations/wordpress](https://beepo.dev/integrations/wordpress)

![The site sends a card to your phone, and a tap on Mark complete completes the order on the site](.github/use-case.png)

> The plugin is waiting for review on WordPress.org. Until it's listed, install it from the zip on the [releases page](https://github.com/adam-computer/beepo-wp/releases/latest).

## Install

1. Download `beepo-<version>.zip` from the [latest release](https://github.com/adam-computer/beepo-wp/releases/latest).
2. In WordPress, open **Plugins › Add New › Upload Plugin**, pick the zip and activate it.
3. Open **Settings › Beepo** and press **Connect to Beepo**. Sign in (or make a free account), pick a chat and click **Connect**. There are no keys to copy.
4. Tick what you want to hear about, then press **Send a test card to my phone**.

WordPress open on another device? In the Beepo app, go to **Add a source › A WordPress site › Get a pairing code** and type the code in Settings › Beepo.

Needs WordPress 6.5 or later and PHP 7.4 or later. Buttons need the site on a public `https` address, because Beepo calls the site when one is pressed.

### Many client sites (agencies)

Pressing Connect on 40 sites is no fun. In the Beepo app, go to **Add a source › A WordPress site › Many client sites** and make an agency key (`beepo_wpk_…`). Put it on every site in one of three ways:

- `define( 'BEEPO_CONNECT_KEY', 'beepo_wpk_…' );` in `wp-config.php`
- a code snippet run on all sites from ManageWP or MainWP: `update_option( 'beepo_connect_key', 'beepo_wpk_…', false );`
- **Download key plugin** in Beepo, then bulk-install it next to Beepo from your dashboard. It hands over the key and turns itself off.

Each site then joins the key's chat by itself within a few minutes, with its own token and signing secret, so Disconnect and the staging-copy check work per site. A site that is already connected can't be taken over with a key. Revoking the key stops new sites from joining; joined sites keep working.

### Install with Composer

For Bedrock or other Composer-managed sites, from Packagist (every tag here):

```sh
composer require beepo/beepo-wp
```

Once the plugin is on WordPress.org it is also on [WP Packages](https://wp-packages.org) and [WPackagist](https://wpackagist.org) with no extra step: `composer require wp-plugin/beepo` or `composer require wpackagist-plugin/beepo`. All three install to `wp-content/plugins/beepo` (or `web/app/plugins/beepo` on Bedrock).

## What it sends

Each event has its own switch and priority (Low, Normal or High).

| Group | Cards | Buttons |
| --- | --- | --- |
| WooCommerce | New orders (with an optional minimum total), failed payments, refunds, low and out-of-stock products, reviews, failed subscription renewals, a daily sales summary | Mark complete, Accept (ring mode) |
| Bookings | New and cancelled bookings from WooCommerce Bookings or Amelia | Confirm, Decline |
| Forms | Entries from Contact Form 7, WPForms, Gravity Forms, Elementor Pro, Fluent Forms and Ninja Forms | Copy email |
| Content | Comments waiting for approval, posts submitted for review, new users | Approve, Spam, Publish |
| Site health | PHP fatal errors, emails that fail to send, failed and waiting updates, disk almost full, stuck WP-Cron tasks, SSL certificate running out | |
| Security | New administrators, bursts of failed logins, plugins activated or deleted, an administrator signing in from a new device | Log them out |
| MainWP (Dashboard site, with the Beepo for MainWP add-on) | Client sites down and back up (MainWP uptime checks), failed syncs, failed updates, a daily list of updates waiting across all sites, what Update all did | Update all plugins |
| Downtime | One click makes a Beepo check-in. Miss 10 minutes and you get a card | |

**Ring mode** makes new orders ring through Focus and repeat every minute (up to 5 times) until someone opens the chat or taps **Accept**: made for restaurants and pickup shops.

## Privacy

Nothing is sent until you press **Connect to Beepo** or give the site an agency key. Customer names and emails, and what people typed into forms, are only sent when you turn on **Customer details** or **Form fields**. A staging copy of the site sends nothing until you say whether it's a copy or the site moved. Every outgoing request is listed under *External services* in [`readme.txt`](readme.txt). See Beepo's [privacy policy](https://beepo.dev/privacy) and [terms](https://beepo.dev/terms).

## For developers

### Send your own cards

```php
beepo_send( array(
	'title'    => 'Import finished',
	'message'  => '1,204 products updated',
	'priority' => 'low',
	'url'      => admin_url( 'edit.php?post_type=product' ),
) );
```

`beepo_send()` takes [Beepo event fields](https://docs.beepo.dev/api) (`title` is required; also `message`, `event`, `priority`, `group`, `url`, `data`, `actions`) and returns `true` once the card is queued.

### Change or cancel any card

```php
add_filter( 'beepo_card', function ( $card, $event_id ) {
	if ( 'order.created' === $event_id && $card['data']['total'] < 10 ) {
		return false; // No card for small orders.
	}
	return $card;
}, 10, 2 );
```

### Add your own buttons

Register a handler, then put a button on a card with `Beepo_Events::button()`:

```php
add_filter( 'beepo_action_handlers', function ( $handlers ) {
	$handlers['import.retry'] = function ( $payload, $who ) {
		my_import_run( (int) $payload['import_id'] );
		return 'Import started again'; // Shown on the card.
	};
	return $handlers;
} );

beepo_send( array(
	'title'   => 'Import failed',
	'actions' => array_filter( array( Beepo_Events::button( 'import.retry', 'Retry', array( 'import_id' => 42 ), 'primary' ) ) ),
) );
```

Handlers run as the user chosen in Settings › Beepo, so check capabilities as you would in wp-admin. `$who` says who pressed the button in Beepo.

### Other hooks and constants

| Name | What it does |
| --- | --- |
| `beepo_integrations` filter | Add your own integration: a class extending `Beepo_Integration`, with its events on Settings › Beepo (Beepo for MainWP uses it) |
| `beepo_buttons_available` filter | Force buttons on or off, for example on a staging site behind a tunnel |
| `beepo_order_accepted` action | Runs when someone presses Accept on an order, with the order and who pressed it |
| `beepo_api_url` filter, `BEEPO_API_URL` | Point the plugin at another Beepo API |
| `BEEPO_TOKEN`, `BEEPO_SIGNING_SECRET` | Set the keys in `wp-config.php` instead of the settings page |

## How it works

1. A WordPress or plugin hook fires. An integration in `includes/integrations/` turns it into a card with `Beepo_Events::emit()`, if that event is switched on.
2. The card goes into the `wp_beepo_queue` table and leaves at the end of the request (after `fastcgi_finish_request()` where available) for `POST https://api.beepo.dev/v1/events`. Failures retry from WP-Cron after 1, 5, 15 and 60 minutes. Fatal errors skip the queue.
3. Buttons point at `/wp-json/beepo/v1/action`. Beepo signs each press with the site's signing secret (`x-beepo-signature: t=<unix>,v1=<hex hmac-sha256 of "t.body">`). The plugin checks it (5-minute window, each press runs once) and runs the matching handler from `beepo_action_handlers`. Anything unsigned or unknown is refused.
4. With downtime alerts on, WP-Cron pings the site's Beepo check-in every 5 minutes.

| File | Job |
| --- | --- |
| `beepo.php` | Plugin header, loads everything, `beepo_send()` |
| `includes/class-beepo-plugin.php` | Boot, cron schedules, activation |
| `includes/class-beepo-settings.php` | Options; the token and secret live in their own non-autoloaded options |
| `includes/class-beepo-admin.php` | Settings › Beepo: connect, pairing code, events, test card, delivery log, downtime |
| `includes/class-beepo-queue.php`, `class-beepo-client.php` | Queue table, retries, HTTP |
| `includes/class-beepo-events.php` | `emit()` and button helpers |
| `includes/class-beepo-actions.php` | REST route, signature check, handlers |
| `includes/class-beepo-heartbeat.php`, `class-beepo-site-health.php` | Check-in ping, Site Health tests |
| `includes/integrations/` | Site health, security, content, forms, WooCommerce, bookings |
| `assets/` | Settings page CSS, the connect notice's script |

## Development

There's no build step: the repo is the plugin. Mount or symlink it into a WordPress install's `wp-content/plugins/beepo`, activate it, and connect it to a Beepo account.

Before a pull request, run [Plugin Check](https://wordpress.org/plugins/plugin-check/) (`wp plugin check beepo`); it should report nothing apart from the files `.distignore` keeps out of the zip.

## Release

1. Bump the version in `beepo.php` (the header and `BEEPO_VERSION`) and `readme.txt` (Stable tag and Changelog).
2. Build the zip from the files `.distignore` doesn't exclude, in a folder named `beepo`, and attach it to a GitHub release tagged `v<version>`.
3. Once the plugin is approved on WordPress.org, push a tag without the `v` (like `0.3.0`) and `.github/workflows/deploy.yml` publishes it to wordpress.org's SVN. It needs the `SVN_USERNAME` and `SVN_PASSWORD` repo secrets. Packagist picks up every tag on its own, through its GitHub hook.

## License

GPLv2 or later. See [`readme.txt`](readme.txt).
