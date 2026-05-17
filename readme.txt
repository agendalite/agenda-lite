=== Agenda Lite ===
Contributors: hostnauta
Tags: booking, appointments, calendar, scheduling, reservations
Requires at least: 6.0
Tested up to: 6.9
Requires PHP: 7.4
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

WordPress booking plugin with services, staff, availability, public booking pages, and admin management.

== Description ==

Agenda Lite (Free) provides a complete booking flow for WordPress:

- Service and staff management.
- Availability rules and scheduling.
- Public booking pages (service list + single service page).
- Customer area with email-based booking history.
- CSV exports and basic analytics.
- Manual payments (bank transfer / onsite payment).
- Anti-abuse protection to reduce mass/fraudulent attempts.

The Free plugin is fully functional on its own. A separate Pro add-on is available for additional integrations (online payments, calendar sync, video conferencing).

== Features ==

- Public booking flow with customizable fields.
- Service page with search, filters, and sorting.
- Admin calendar and booking management (edit, status changes, notes).
- Customers section: email-grouped history + CSV export.
- Onsite payment integrated (without online payment timeout logic).
- Automatic anti-abuse protection: default period checks, email code verification, automatic prevention, and manual customer blocks.
- SEO-friendly service pages (base fields and fallback metadata).
- Builder-safe widgets/blocks (stable placeholder in editor; real render in frontend):
  - Service page
  - Single service

== External Services ==

Agenda Lite only connects to external services if the site administrator enables/configures them.

- Google reCAPTCHA v3
  - Purpose: validate public booking form submissions and reduce automated abuse.
  - Data sent: reCAPTCHA token and (optionally) visitor IP.
  - When sent: on booking form submission when reCAPTCHA is enabled.
  - Endpoint/script:
    - https://www.google.com/recaptcha/api/siteverify
    - https://www.google.com/recaptcha/api.js?render=...
  - Terms: https://policies.google.com/terms
  - Privacy: https://policies.google.com/privacy

- Google Tag Manager / Google Analytics / Google Ads
  - Purpose: analytics and marketing measurement configured by the site owner.
  - Data sent: page/interaction events and browser metadata according to the owner setup.
  - When sent: when the corresponding integration is enabled in plugin settings.
  - Endpoints/scripts:
    - https://www.googletagmanager.com/gtm.js?id=...
    - https://www.googletagmanager.com/gtag/js?id=...
    - https://www.googletagmanager.com/ns.html?id=...
  - Terms: https://policies.google.com/terms
  - Privacy: https://policies.google.com/privacy

- Meta Pixel (Facebook)
  - Purpose: analytics and ad attribution configured by the site owner.
  - Data sent: page/interaction events and browser metadata according to the owner setup.
  - When sent: when Meta Pixel is enabled in plugin settings.
  - Endpoints/scripts:
    - https://connect.facebook.net/en_US/fbevents.js
    - https://www.facebook.com/tr?id=...
  - Terms: https://www.facebook.com/legal/terms
  - Privacy: https://www.facebook.com/privacy/policy/

== Installation ==

1. Upload the folder to `/wp-content/plugins/agenda-lite/` or install from the plugin directory.
2. Activate the plugin from `Plugins`.
3. Go to `Agenda Lite > Settings` and configure currency, timezone, and base preferences.
4. Create services, assign staff, and publish your booking flow.

== Frequently Asked Questions ==

= Does Free work without Pro? =
Yes. Free is fully usable on its own.

= Does the plugin use CDNs for bundled assets? =
No. Bundled assets are served locally from `/assets/vendor`.

== Changelog ==

= 1.0.1 =
* Maintenance release for Agenda Lite.
* Added supported currencies: ARS, BRL, CLP, COP, EUR, MXN, PEN, USD, and UYU.
* Fixed a runtime fatal error when initializing default settings on installations that call the centralized currency list.
* Fixed payment receipts and emails so "Pay now" shows the actual amount due/paid for percentage or fixed deposits.
* Improved money formatting for zero-decimal currencies such as CLP and COP.

= 1.0.0 =
* First public stable release.
* Builder-safe widgets/blocks (stable editor placeholder; real frontend rendering).
* Customers section with email-based history, trash, and CSV export.
* Automatic anti-abuse protection (default period checks, email code verification, automatic prevention, and manual customer blocks).
* Onsite payment integrated without online payment timeout cancellation.
* Frontend/backend UX improvements and security fixes (Plugin Check/PHPCS).
* Packaging aligned for WordPress.org and GitHub.

== Upgrade Notice ==

= 1.0.1 =
Maintenance release: fixes currency initialization and payment receipt totals.

= 1.0.0 =
Initial stable release of Agenda Lite Free.
