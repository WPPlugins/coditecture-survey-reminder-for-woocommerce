=== Coditecture Survey Reminder for WooCommerce ===
Contributors: wpcoditecturecom, freemius
Tags: woocommerce, customer-feedback, survey, email
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.4.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Collect post-purchase customer feedback with configurable surveys and follow-up emails.

== Description ==

Coditecture Survey Reminder for WooCommerce sends a configurable feedback email after an opted-in order is completed. Customers respond through a private, order-specific survey. Store owners manage survey questions and review responses from the WordPress admin.

The Free edition has no question-count limit. Coupon rewards are available with an eligible paid plan through Freemius.

== Installation ==

1. Upload the Free plugin ZIP through Plugins > Add New > Upload Plugin, or copy its folder into `/wp-content/plugins/`.
2. Activate Coditecture Survey Reminder for WooCommerce. Free and premium features are served by the same plugin.
3. Open Survey Reminder > Settings to configure the reminder and survey.
4. Test consent and scheduled delivery on a staging site before production use.

== Privacy ==

The plugin stores survey answers in a local WordPress database table and associates each response with its WooCommerce order. Survey access uses a unique random token; only a hash of the token is stored in order metadata. Reminder emails are sent only for orders with explicit checkout consent. No external analytics or tracking service is contacted.

== Frequently Asked Questions ==

= Does the Free plugin limit the number of questions? =

No. Survey questions and answer options are configurable without a question-count limit.

= Does the Free plugin issue discount coupons? =

No. Coupon rewards require an eligible paid plan and are enabled in the same plugin.

= Is MailPoet required? =

No. Email delivery uses WordPress `wp_mail()`.

== Changelog ==

= 1.4.0 =
* Integrated Freemius for licensing and paid-plan entitlement.
* Added optional one-use coupon rewards to the paid edition.
* Preserved unrestricted survey question configuration in the Free edition.
