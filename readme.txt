=== The Courier Guy Connect App ===
Contributors: talenttcgone
Tags: woocommerce, shipping, rates, lockers, delivery
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 3.0.18
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Adds live rates from the TCG API alongside enabled WooCommerce shipping methods, including locker, kiosk, and pickup-point delivery options.

== Description ==

The Courier Guy Connect App connects your WooCommerce store to the TCG delivery network. At checkout, live rates fetched from the TCG API appear alongside enabled methods such as Local Pickup and Flat Rate, and customers can choose delivery to a locker, kiosk, or pickup point using an interactive map.

Features:

* Live shipping rates from the TCG API at checkout (classic and block checkout supported).
* Locker / kiosk / pickup-point selection with an interactive map.
* Order export to CSV with date and status filters.
* Order synchronisation with the TCG platform, including tracking updates and a "Fulfilled" order status.
* Diagnostics tab with connection checks.
* HPOS (High-Performance Order Storage) compatible.

This plugin requires WooCommerce 8.0 or newer.

== External services ==

This plugin connects a WooCommerce store to TCG Connect, the e-commerce fulfilment service of The Courier Guy South Africa (Pty) Ltd ("TCG"). It cannot work without that service: shipping rates, pickup-point lists, shipment bookings, waybills, labels and tracking all come from TCG. It also uses OpenStreetMap map tiles to draw the pickup-point map.

Nothing is sent to any service when the plugin is activated. TCG is contacted only after a store administrator has accepted the data sharing terms below and connected the store on the TCG App screen.

= Why the plugin sends orders to TCG =

TCG Connect is where the merchant fulfils orders with The Courier Guy: it imports the store's orders, gets courier quotes, books each order as a door-to-door or locker/kiosk/pickup-point shipment, prints the waybill and label, tracks delivery and handles returns. An order that TCG does not receive cannot be booked, collected, delivered or tracked. That is the only reason order data is sent; it is not used for analytics, advertising or tracking of the store or its visitors.

= Data sharing terms =

Before the store can be connected, an administrator must tick "I have read and accept these data sharing terms" on the TCG App screen. The acceptance (date, user and terms version) is saved on the site. The terms state:

* **Which orders.** By default only orders whose customer chose a The Courier Guy shipping rate at checkout are sent. An administrator can choose "All orders that need delivery" (TCG App → Home → Orders sent to TCG) for stores that also ship orders with other delivery methods, such as Flat rate or Free shipping, with The Courier Guy and book them in TCG Connect. That option is off unless selected. Orders collected by the customer (Local Pickup) and orders without shipping are never sent. An administrator can also send a single order with "Send to TCG" on the order screen.
* **What is sent per order:** order number and status, customer name, email address and phone number, billing and delivery addresses, customer note, items (name, SKU, quantity, dimensions, weight), order totals and the chosen shipping service. Later status changes, edits, cancellations and deletions of those orders are sent too, and TCG can look up and export those orders from the store.
* **At checkout,** the shopper's delivery address and cart contents are sent to TCG to calculate rates and list pickup points.
* TCG processes the data under the terms and privacy policy linked below. The store remains responsible for telling its customers that order details are shared with its courier; suggested privacy policy wording is added under Settings → Privacy.

Stores connected with an earlier version are asked to accept the updated terms; until they do, only orders that use a TCG shipping rate are sent.

= 1. TCG API — api-tcg.co.za =

* **Service:** the TCG Connect API of The Courier Guy South Africa (Pty) Ltd, used for shipping rates, pickup points and order fulfilment.
* **Address:** api-tcg.co.za. (TCG's test server, dev.api-tcg.co.za, is only used by TCG's internal development builds, never by the released plugin.)
* **Connecting the store:** when an administrator presses "Accept and Generate Site Key", the plugin requests a site code from TCG. When the TCG App screen is opened, it checks the connection by sending the site code and access token (cached for 5 minutes).
* **Shipping rates:** when a shopper's cart or checkout calculates shipping, the plugin sends the delivery address, the parcels (dimensions, weight and description of each item) and the cart value.
* **Pickup points:** when a shopper chooses a locker, kiosk or pickup-point rate and the map opens, the plugin sends the delivery province and the pickup-point type.
* **Orders:** for the orders described under "Data sharing terms", when the order is placed the plugin sends the order details listed there, after first asking TCG for the store's order settings for that order number. Status changes, edits and cancellations made on the order screen are sent for that order, and when it is moved to Trash or deleted its order number is sent. TCG returns the waybill, label and tracking details, which the plugin stores on the order.
* **Calls from TCG:** TCG can also contact the store through the WordPress REST API, using the store's private site code, to update the connection, update an order's status and tracking, look up or export the orders shared with it, and move an order to Trash. The usual WordPress security checks apply.
* **Terms of service:** [The Courier Guy Terms and Conditions](https://thecourierguy.co.za/terms-conditions)
* **Privacy policy:** [The Courier Guy Privacy Notice (POPIA)](https://thecourierguy.co.za/popia)

= 2. TCG store logging — api-tcg.co.za (optional, off by default) =

* **Service:** TCG's support logging service on api-tcg.co.za.
* **When:** only while an administrator has ticked "Send diagnostic logs to TCG" (TCG App → Diagnostics). Off by default on new installs and on upgrades; the plugin works the same with it off.
* **What is sent:** each plugin log entry with the store's site code: time, severity, plugin version, message and context. For a failed rate or order request, the context can include the request and response, which contain customer addresses, contact details and order contents.
* **Terms of service:** [The Courier Guy Terms and Conditions](https://thecourierguy.co.za/terms-conditions)
* **Privacy policy:** [The Courier Guy Privacy Notice (POPIA)](https://thecourierguy.co.za/popia)

= 3. TCG Connect returns portal — tcgconnect.co.za =

* **Service:** TCG Connect's public returns form.
* **When:** only if the administrator presses "Create Return Page". The plugin then creates a page with a link to the form. The page loads nothing from TCG; a customer's details reach TCG only if they follow the link and fill in the form on tcgconnect.co.za. The link contains the store's public store reference, never its site code or any other credential.
* **Terms of service:** [The Courier Guy Terms and Conditions](https://thecourierguy.co.za/terms-conditions)
* **Privacy policy:** [The Courier Guy Privacy Notice (POPIA)](https://thecourierguy.co.za/popia)

= 4. OpenStreetMap tiles — tile.openstreetmap.org =

* **Service:** map tiles from the OpenStreetMap Foundation, used as the background of the pickup-point map.
* **When:** loaded by the shopper's browser only when the shopper opens the pickup-point map at checkout.
* **What is sent:** the shopper's IP address, browser user agent, the checkout page address (as referrer) and the map area being viewed.
* **Terms of service:** [OpenStreetMap Foundation Terms of Use](https://wiki.osmfoundation.org/wiki/Terms_of_Use) and [Tile Usage Policy](https://operations.osmfoundation.org/policies/tiles/)
* **Privacy policy:** [OpenStreetMap Foundation Privacy Policy](https://wiki.osmfoundation.org/wiki/Privacy_Policy)

== Support ==

Author: talenttcgone

Author email: [connect@tcglocker.co.za](mailto:connect@tcglocker.co.za)

== Installation ==

1. Upload the plugin files to the `/wp-content/plugins/` directory, or install the plugin zip through the WordPress plugins screen.
2. Activate the plugin through the 'Plugins' screen in WordPress.
3. Go to the "TCG App" menu in wp-admin, generate a site key, and connect your store to the TCG platform.
4. Use the "Add TCG to All Zones" button to add the TCG shipping method to your WooCommerce shipping zones.

== Frequently Asked Questions ==

= Does this plugin require WooCommerce? =

Yes. WooCommerce 8.0 or newer must be installed and active.

= Does it work with the WooCommerce block checkout? =

Yes, both the classic shortcode checkout and the block-based checkout are supported, as well as FunnelKit checkout pages.

= Does the plugin send my store's data anywhere? =

It sends what is needed to get you a rate, a pickup-point list, and a booked collection — see "External Services" above for exactly what and when. That traffic is the service itself; the plugin cannot function without it.

Diagnostic logging is separate and is **off by default**. Nothing is sent to TCG's logging service unless you turn on "Send diagnostic logs to TCG" under TCG App → Diagnostics, and you can turn it back off at any time. With it off, log entries stay on your site and are readable in the Diagnostics tab.

The plugin does not track administrator activity, does not use analytics of any kind, and does not send anything on installation or activation.

= What does the Return page do? =

It is an optional page you can create from TCG App → Home. It explains how returns work and links customers to the TCG Connect returns form, which opens in a new tab on tcgconnect.co.za. The form is not embedded in your site, and the page itself sends no data.

== Changelog ==

= 3.0.18 =
* Improved security of the connection between your store and TCG.
* Orders are now only sent to TCG when their status matches the order statuses chosen in your TCG settings. If none are chosen, nothing changes.

= 3.0.17 =
* Now requires WordPress 6.2 or newer.
* Works better alongside security, maintenance-mode and access-control plugins. If one of them restricts the WordPress REST API, allow this plugin through so TCG can reach your store.
* The plugin no longer edits your site's .htaccess file, and removes anything an earlier version added there.
* Code quality improvements.

= 3.0.16 =
* Security improvements when upgrading from older versions. Stores still using a site key from before version 3.0 need to generate a new one on the TCG App screen.

= 3.0.15 =
* By default, only orders where the customer chose a The Courier Guy shipping rate are sent to TCG. To send every order that needs delivery, choose that option under TCG App → Home. Local Pickup orders and orders without shipping are never sent.
* Existing stores are asked to accept the updated data sharing terms.

= 3.0.14 =
* Behind-the-scenes tidy-up so the plugin cannot clash with other plugins. Your settings, orders and shipping zones carry over automatically; nothing needs to be reconnected.
* New "Require a phone number at checkout" setting on the TCG App screen (on by default). The plugin no longer changes WooCommerce's own phone field setting.
* Activating the plugin no longer adds TCG to your shipping zones. That now happens when you connect your store.

= 3.0.13 =
* New: data sharing terms. An administrator accepts them when connecting the store. They explain which order details are shared with TCG and why.
* New: choose which orders are sent to TCG, plus suggested privacy policy wording under Settings → Privacy.
* Security: the Return page no longer contains any private store details. Existing Return pages are updated automatically.
* Security: private connection details are hidden in all logs.
* Activating the plugin no longer creates a Return page. Create one from TCG App → Home when you need it; an existing page is never overwritten.

= 3.0.12 =
* When an order that was sent to TCG is trashed or deleted in WooCommerce, TCG is told so its copy is removed too.
* Improved how TCG shipping details are saved on orders. Older orders keep working.

= 3.0.11 =
* Orders now record the correct delivery type (door-to-door, locker, kiosk or pickup point) based on the TCG service the customer chose.

= 3.0.10 =
* More reliable connection with TCG on hosting that handles security settings differently.
* Clearer diagnostics for connection problems.

= 3.0.9 =
* Follows your TCG store settings for which orders to send, including excluded shipping methods.

= 3.0.8 =
* The pickup-point map now only opens for TCG's locker, kiosk and pickup-point shipping options.
* Fixed the map reopening after the customer switched to another shipping option.

= 3.0.7 =
* Removed the Dev/Live switch from the admin screen. The plugin always connects to TCG's live service.

= 3.0.6 =
* TCG shipping options are labelled "TCG" at checkout so customers can recognise them.

= 3.0.5 =
* Fixed an error that could stop the admin area loading after an update.

= 3.0.4 =
* Fixed a "critical error" that could take the whole site down when WooCommerce was deactivated or mid-update. The plugin now shows a notice instead.

= 3.0.3 =
* Improved error reporting in the Diagnostics tab.

= 3.0.2 =
* The apartment/suite address line is optional again at checkout.

= 3.0.1 =
* Sharing diagnostic logs with TCG is now opt-in under TCG App → Diagnostics, and off by default.
* Detailed debug logging is now off by default.
* The Return page links to the TCG returns form instead of embedding it.
* Waybill and label buttons open the document in a new tab.
* Order details saved by the plugin no longer clash with other shipping and tracking plugins.
* Security and privacy improvements.

= 3.0.0 =
* New plugin name: The Courier Guy Connect App. Deactivate any earlier TCG plugin before activating this one.
* Security improvements throughout the plugin.

= 2.0.6 =
* Locker, kiosk and pickup-point locations now match the province and delivery type chosen at checkout.

= 2.0.5 =
* When an order is deleted in TCG, the matching WooCommerce order is moved to Trash.

= 2.0.4 =
* Fixed an issue with locker and economy rates.

= 2.0.3 =
* Compatibility improvements, tested up to WordPress 7.1.
* Fixed orders occasionally being sent to TCG twice.

= 2.0.2 =
* Fixed the map opening for shipping methods that are not TCG locker, kiosk or pickup-point options.
* Added support for the Delivered order status.

= 2.0.1 =
* TCG rates now appear alongside your other shipping methods instead of replacing them.

= 2.0.0 =
* Updates can now be installed from the WordPress Plugins screen.

= 1.8.4 =
* Fixed the pickup-point map not opening on some checkout layouts and themes.
* Map problems at checkout are now recorded in the Diagnostics tab.

= 1.8.2 =
* Fixed order updates from TCG not reaching stores installed in a subfolder (for example example.com/shop/).

= 1.7.7 =
* Map files are now included with the plugin, plus security and code quality improvements.
