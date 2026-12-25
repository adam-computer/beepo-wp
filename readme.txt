=== Beepo – Phone alerts for your site ===
Contributors: getbeepo
Tags: notifications, push notifications, alerts, woocommerce, monitoring
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.4.11
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Phone alerts for crashes, failed emails, forms, comments, WooCommerce and bookings, with buttons that act on your site.

== Description ==

Beepo is a phone app for alerts from the apps and sites you run. This plugin sends your WordPress site's important moments to a Beepo chat, so you see them as cards on your phone instead of digging through email.

What makes it different from an email or a plain push: cards have buttons that act on the site (approve a comment, complete an order, confirm a booking), signed with the site's own secret. Several sites can share one chat, and a team can share it too.

**Site health**

* PHP fatal errors, with the plugin or theme that caused them (one card per error per hour)
* Emails WordPress couldn't send, like order confirmations or password resets
* Automatic updates that failed
* Updates waiting (once a day, only when something changed)
* Disk almost full, scheduled tasks (WP-Cron) stuck, and the SSL certificate running out

**Security**

* A new administrator, or a user made administrator
* An administrator signing in from a new device, with a link to their profile
* Bursts of failed logins, as one card
* Plugins activated or deleted

**Forms**

* Entries from Contact Form 7, WPForms, Gravity Forms, Elementor Pro, Fluent Forms and Ninja Forms, with a Copy email button

**Comments and users**

* Comments waiting for approval, with **Approve** and **Spam** buttons
* Posts submitted for review, with a **Publish** button
* New user signups

**WooCommerce**

* Failed payments, refunds, low and out-of-stock products
* Product reviews, with **Approve** and **Spam** buttons when they wait for approval
* A daily sales summary at 9 PM: orders, revenue and best seller (optional)
* New orders (optional, with a minimum total), with a **Mark complete** button
* Ring mode for restaurants and pickup shops: new orders ring through Focus and repeat every minute (up to 5 times) until someone opens the chat or taps **Accept**
* Failed subscription renewals (WooCommerce Subscriptions)

**Bookings**

* New and cancelled bookings from WooCommerce Bookings and Amelia
* WooCommerce Bookings that need confirming get **Confirm** and **Decline** buttons

**Agencies and many client sites**

* One agency key joins every site by itself, to one chat or a chat per site, with no Connect button: set it in wp-config.php, run it as a code snippet from ManageWP or MainWP, or bulk-install the small key plugin next to Beepo from any dashboard
* On a MainWP Dashboard, add the free Beepo for MainWP add-on: client sites going down and coming back, syncs and updates that fail, and a daily list of updates waiting

**Is the site still up?**

Press **Tell me if this site goes down** and the site checks in with Beepo every 5 minutes. When the check-ins stop, because the site is down or WP-Cron stopped running, Beepo alerts you. **Send a test alert** shows what that looks like.

**For developers**

Send your own cards from a theme or plugin:

`beepo_send( array( 'title' => 'Import finished', 'message' => '1,204 products updated', 'priority' => 'low' ) );`

Change or cancel any card with the `beepo_card` filter, and add your own buttons with the `beepo_action_handlers` filter.

== External services ==

This plugin sends data to Beepo (https://beepo.dev), a service run by the plugin's author, so that it can show alerts on your phone. Nothing is sent until you connect the site on Settings › Beepo, or give it an agency key.

* **What is sent:** for each event you switch on, a card with a title, a short message, a link to the related wp-admin page and details such as the order number and total, the form's name, or the error message, file and page path (without the part after the ?). Comment cards include the commenter's name and the comment. Security cards include usernames, and for a new-device sign-in the browser, IP address and country. Customer names and email addresses are only sent when you turn on "Customer details". Form field values are only sent when you turn on "Form fields", and fields that look like a password or card details are never sent. Every card includes your site's address.
* **When:** when one of the events you switched on happens, when you press Send a test card, and when the settings page or Site Health checks the connection (api.beepo.dev/v1/me).
* **Connecting:** pressing Connect to Beepo sends your site's address, its name and the address to come back to (api.beepo.dev/v1/connect/wordpress/start). Afterwards, or when you enter a pairing code, the site sends the one-time code, its address, name, WordPress version and plugin version to get its keys (api.beepo.dev/v1/connect/wordpress/claim). Pressing Disconnect, or deleting the plugin, sends the site's token so Beepo stops accepting it (api.beepo.dev/v1/connect/wordpress/disconnect).
* **Agency key:** when the site has an agency key (the BEEPO_CONNECT_KEY constant, the key plugin, or pasted under Advanced), it sends the key, its address, name, WordPress version and plugin version to join the agency's chat and get its keys (api.beepo.dev/v1/connect/wordpress/enroll). Until it has joined, it tries again every few minutes.
* **MainWP Dashboards:** on a MainWP Dashboard, connecting, a daily check, and adding or removing a client site also send the number of client sites MainWP manages (api.beepo.dev/v1/connect/wordpress/dashboard). The settings page asks which client sites joined, and downloading Beepo with your key makes the agency key (api.beepo.dev/v1/connect/wordpress/agency).
* **Downtime alerts:** pressing Tell me if this site goes down sends the site's token, address and name to make its check-in (api.beepo.dev/v1/connect/wordpress/checkin); Turn off sends the token to delete it. The site then requests its check-in URL every 5 minutes (in.beepo.dev). That request carries no site data.
* **SSL check:** once a day the site opens an https connection to its own address to read when its certificate runs out. Nothing is sent to Beepo unless it is about to.
* **Button presses:** when someone presses a button on a card, Beepo calls this site's REST route `/wp-json/beepo/v1/action` with a signed request. The site only accepts buttons it put on a card itself, and runs them as the WordPress user you pick, with that user's permissions. Buttons approve or spam comments, publish posts waiting for review, accept or complete orders, and confirm or decline bookings. They can't manage users, plugins, themes or settings.

Beepo's terms: https://beepo.dev/terms
Beepo's privacy policy: https://beepo.dev/privacy

The plugin's source code is developed in the open at https://github.com/adam-computer/beepo-wp.

== Installation ==

1. In Plugins › Add New, search for "Beepo", install it and activate it. Then open Settings › Beepo.
2. Press Connect to Beepo. Sign in (or make a free account), pick the chat for this site's cards, and you're back in WordPress. No keys to copy.
3. Tick the events you want and press Save. Then press Send a test card to my phone, and tap its button to check that buttons reach the site.

Beepo open on another device? In the Beepo app, go to Add a source › A WordPress site › Get a pairing code, and type the code under "Have a pairing code?".

== Frequently Asked Questions ==

= Do I need a Beepo account? What does it cost? =

Yes, a Beepo account receives the cards. Making one is free, and the free plan includes 5,000 cards a month. Paid plans on beepo.dev raise that limit and add team features. Everything in this plugin works on every plan; nothing in it is locked.

= Does it slow down my site? =

No. Cards are sent after the page has gone to the visitor, and retried in the background if Beepo can't be reached.

= Why are the buttons missing? =

Buttons need a signing secret, and the site must be reachable on https, because Beepo calls the site when a button is pressed. Sites on localhost or a .local or .test address get links only.

= WooCommerce already has an app. Why use this? =

The WooCommerce app is great for orders. Beepo adds what it doesn't cover: PHP errors, security events, form entries, comments and site checks, for all your sites in one inbox, with buttons and ring mode.

= I manage many client sites. Do I press Connect on each one? =

No. In Beepo, go to Add a source › A WordPress site › Many client sites and make an agency key. Put it on every site with `define( 'BEEPO_CONNECT_KEY', 'beepo_wpk_…' );` in wp-config.php, a code snippet in ManageWP or MainWP, or by bulk-installing the key plugin next to Beepo. Each site joins by itself, to one chat or a chat of its own, and still gets its own keys, so Disconnect works per site. Revoking the key stops new sites from joining.

= Does it work with MainWP? =

Yes. Install Beepo and the Beepo for MainWP add-on on your MainWP Dashboard site: it sends client sites going down and coming back, failed syncs and updates, and a daily list of updates waiting.

= My cards arrive late =

If WP-Cron is turned off on your site, retries wait for a real cron job. Tools › Site Health shows a warning when cards are stuck.

== Screenshots ==

1. Connect the site with one button, or with a pairing code from the Beepo app.
2. Pick what to send and how loud each alert is.
3. The delivery log shows every card the site sent to Beepo.

== Changelog ==

= 0.4.11 =
* The new-device sign-in card links to the administrator's profile instead of having a Log them out button. Buttons no longer touch user accounts.
* The site only accepts taps on buttons it made itself. Buttons on cards sent before this update stop working; open those items in WordPress.
* Buttons act as the administrator who connected the site, or the user you pick under Cards, and no longer fall back to the first administrator. If your site was connected before this update and nobody was picked, pick someone under Cards to get buttons back.
* Crash cards show the page's path without the part after the ?, which can hold private data.
* Fixed: disk almost full, SSL certificate and stuck scheduled tasks cards were not sent.
* Answers from Beepo are checked and cleaned before they are saved.
* Deleting the plugin from a copy on another port no longer disconnects the original site.

= 0.4.10 =
* Contact Form 7 entries reach your phone when the form's email fails too, marked as the only copy and sent as high priority. Before, only entries whose email went out made a card.
* Fields that look like a password or card details (password, card number, CVC, IBAN) are never sent, even with "Form fields" on.

= 0.4.9 =
* The Beepo app is now on Google Play too: the test card and Connection tab link to both the App Store and Google Play.

= 0.4.8 =
* A site that joined with a key before checks its keys with Beepo when Beepo is activated again or gets a new key. If its source was deleted in Beepo, it joins again with the key right away, instead of waiting until it sends a card.

= 0.4.7 =
* A site with an agency key joins the moment Beepo is activated, also when WP-Cron is turned off. If cron still never runs, the next visit after the page is sent tries again.
* A site that joined with a key and whose source was deleted in Beepo forgets the dead keys and joins again with its key, or says why it can't.
* Installing a newer "Beepo with your key" zip replaces the agency key on the site.

= 0.4.6 =
* MainWP Dashboard: Refresh under "Watch them join" now shows the latest count right away.

= 0.4.5 =
* A friendlier Connection tab: one Connect button with what you'll get, and a pairing code or agency key under "Other ways".
* On a MainWP Dashboard, the Connection tab walks you through 3 steps: connect the dashboard, download Beepo with your agency key for your client sites, and see how many of them joined.
* A client site that joined with an agency key says which chat gets its cards.

= 0.4.4 =
* One zip for client sites: the "Beepo with your key" download from Beepo is this plugin with your agency key inside. Install and activate it and the site joins; no separate key plugin needed.

= 0.4.3 =
* Settings › Beepo has tabs: Connection, Cards and Delivery log, plus Client sites on a MainWP Dashboard with Beepo for MainWP.
* Cards shows only what this site can use. Forms, WooCommerce and Bookings fold into one "Also works with" line until their plugin is installed.
* Saving one tab no longer changes another tab's settings, and the cards of a plugin you haven't installed yet keep their defaults.

= 0.4.2 =
* Agency key under Connect: "Connecting many client sites?" takes the key and joins right away, no need to open Advanced.
* On a MainWP Dashboard, Settings › Beepo says to connect it to the chat your client sites use, and the dashboard tells Beepo how many client sites it has, so Beepo can show how many joined.

= 0.4.1 =
* The MainWP cards moved to their own add-on, Beepo for MainWP, which also adds a Beepo page under MainWP › Add-ons. Add-ons can add integrations with the `beepo_integrations` filter.

= 0.4.0 =
* Agency keys: one key joins many sites to one chat, with no Connect button. Set it in wp-config.php, with a dashboard code snippet, or with the key plugin.
* MainWP: on a MainWP Dashboard, cards for client sites going down and back up, failed syncs, failed updates, and a daily updates-waiting card with an Update all plugins button.

= 0.3.1 =
* Install with Composer: `composer require beepo/beepo-wp` (Packagist).

= 0.3.0 =
* Downtime alerts in one click: Tell me if this site goes down makes the check-in in Beepo, with Send a test alert and Turn off.
* An administrator signing in from a new device sends a card with a Log them out button.
* New site health cards: disk almost full, scheduled tasks stuck, and the SSL certificate running out.
* A card when WordPress can't send an email.
* Daily sales summary for WooCommerce (off by default).
* Bookings from WooCommerce Bookings and Amelia, with Confirm and Decline for bookings that need confirming.

= 0.2.0 =
* Copies of the site (staging, clones) pause instead of sending into the real site's chat, until you say whether it's a copy or the site moved.
* Disconnect, and deleting the plugin, turn the site's key off in Beepo too. Connecting again picks up the same chat and its history.
* When wp-admin is on a different address than the site, the settings page offers a pairing code instead of Connect.
* Form field values are off by default; turn on "Form fields" to include them.
* Declares support for WooCommerce's order tables (HPOS).

= 0.1.0 =
* First version.
