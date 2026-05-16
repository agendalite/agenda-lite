# Changelog

## [1.0.0] - May 2026

Initial stable public release of Agenda Lite, the free WordPress booking plugin for services, professionals, availability, and appointment scheduling.

### Added

- Service management with name, description, duration, price, modality, status, and per-service booking settings.
- Professional/staff management with profile photo, contact details, service assignment, and individual availability.
- Business hours and staff-specific schedules.
- Single-day availability blocks for dates that should not be bookable.
- Public booking experience with service listing pages and individual service pages.
- Booking form with required customer fields and configurable visual/form elements.
- Admin booking calendar with day, week, and month views.
- Manual booking creation from the WordPress admin.
- Booking statuses with controlled transitions.
- Manual payment methods for in-person payment and bank transfer.
- Public booking receipt after completing the booking flow.
- Customers section with history grouped by email, totals, filters, latest booking, and CSV export.
- Customer history modal with clickable booking records when a calendar/admin target is available.
- Booking and customer CSV exports.
- Basic analytics dashboard for reservation activity.
- General settings for currency, date/time format, timezone, taxes, and email sender identity.
- SMTP settings to improve email deliverability.
- Anti-abuse controls with period limits, email verification codes, automatic prevention, manual blocking, and manual unblocking.
- Optional Google reCAPTCHA v3 protection for the public booking form.
- Optional marketing integrations for Google Tag Manager, Google Analytics, Google Ads, and Meta Pixel.
- Gutenberg blocks, Elementor widgets, and WPBakery widgets for service listing and individual service booking pages.
- Layered rate limiting on the public availability endpoint to reduce scraping and abusive traffic.

### Changed

- Powered By attribution is opt-in and disabled by default across shortcode, block, widget, and frontend rendering paths.
- Builder integrations render stable editor placeholders and reserve full booking rendering for the public frontend.
- Frontend timezone selection and admin calendar popovers use centered modal patterns for a cleaner interface.
- Critical admin booking actions use loading/disabled states to reduce accidental duplicate submissions.
- Free package removes locked premium workflows and hidden paywalled runtime barriers.

### Fixed

- Availability checks now stay aligned between frontend slot selection and server-side booking validation.
- Free-only runtime works without requiring Pro classes or premium modules.
- Customer deletion/restoration keeps booking history traceable instead of destroying historical reservation records.
- WPBakery and responsive layout rendering issues in service widgets.
- Receipt and email payment rows for free/manual-payment flows.
- WordPress Plugin Check and WPCS-related issues around sanitization, unslashing, prepared SQL, escaping, and internationalization.

### Security

- Admin form handlers and AJAX/admin-post actions verify nonce and capability before processing mutations.
- Public booking submissions use REST nonce verification.
- Request values are sanitized according to their expected type.
- Dynamic output is escaped with the appropriate WordPress escaping helpers.
- External services are documented in `readme.txt` with purpose, data sent, endpoints, terms, and privacy links.
