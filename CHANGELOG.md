# Changelog

## Unreleased

### Changed
- Updated Craft and Craft Commerce API usage to avoid deprecated calls.

### Fixed
- Fixed code that’s deprecated in PHP 8.4 and later.

## 4.4.1 - 2026-12-28

### Changed
- Updated Plugin Kit to 2.6.2 and the frontend build toolchain to Vite 8.4.6.

### Fixed
- Fixed customers being left waiting with **Match available stock** when more stock arrived before a variant sold out. The next customers are now notified for the units added.

## 4.4.0 - 2026-12-24

### Changed
- Failed back-in-stock emails now show the mail server’s own error message.
- On Craft 5.9.17 and earlier, back-in-stock emails that definitely failed, because the mail server refused them or was down, are now retried.
- Confirmation emails now use the template and subject configured when they’re sent, including those queued by custom code without either.
- Improved the performance of sending notifications for large restocks on PostgreSQL when the database’s statistics are out of date.
- Improved the performance of completed-history retention on PostgreSQL for stores with a large number of notified requests in restocks still in progress, where the `reconcile` command and garbage collection could take many minutes.
- Improved the performance of the Past demand filter on Products on PostgreSQL for stores with a very large number of active requests, where the page could take many minutes to load.
- Improved the performance of searching Products on PostgreSQL for stores with a very large request history, where a search matching many subscribers could take many minutes.

### Fixed
- Fixed updating from Craft 4 failing when there were existing notification requests.
- Fixed Back in Stock’s database links to Commerce variants and stores being missing when it was installed before Commerce, which left a deleted product’s requests and notification history behind.
- Fixed customers not being able to request a notification again on a site that was deleted before updating from 4.1 or earlier and has since been restored.
- Fixed back-in-stock emails being sent again when the mail server may already have accepted them, on Craft 5.9.18 and later.
- Fixed back-in-stock emails being recorded as unconfirmed and never retried when Craft’s own sender address was missing or invalid.
- Fixed customers being emailed again at the next restock when the queue worker stopped just after sending their notification.
- Fixed back-in-stock notifications already queued for a restock being sent after the product sold out and came back into stock when the queue was behind, beyond the stock-matched limit.
- Fixed a failed notification being retried automatically after its product sold out and came back into stock, on top of the new notification’s own emails.
- Fixed later batches of back-in-stock notifications not being sent, and the `reconcile` command stopping, on Craft Cloud and other queues that limit how long a job can be delayed.
- Fixed batches being sent an hour late, or all at once, and sends in progress being marked as unconfirmed, around a daylight saving change.
- Fixed back-in-stock notifications staying on “Sending” on PHP 8.2 when a mail server or event listener returned an error that wasn’t valid UTF-8.
- Fixed jobs left in the queue after disabling or uninstalling Back in Stock stopping other queue jobs from running.
- Fixed a product that sold out and came back into stock while it was in the trash reusing its old restock once restored, which could stop waiting customers being notified.
- Fixed customers not being notified when a variant restored on its own from the trash was already back in stock.
- Fixed customers not being notified when they signed up or confirmed their request while the variant was being saved back into stock.
- Fixed a stock-matched place given up by a cancelled email not going to the next waiting customer when the store has a disabled site and the queue runs from the front end.
- Fixed requests made before their site moved to another Commerce store still being selected for the original store’s restocks, which could close that store’s notification and cancel its other customers’ emails when the new store had no stock.
- Fixed customers who subscribed on a site that’s since been disabled being emailed or failing to be emailed depending on how the queue was run. They’re now left waiting without taking a stock-matched place until the site is enabled again.
- Fixed changing the Stock Threshold or Require Available for Purchase setting while the queue is running still using the old value for waiting customers and queued notifications.
- Fixed notification requests never being emailed when the address was entered with an invisible character in its domain, such as a zero-width space from copied text. Requests already waiting with one are now emailed too.
- Fixed notification requests occasionally failing with a database error on MySQL when several customers signed up at the same moment.
- Fixed notification requests and restock emails being held up on MySQL while a large completed history is removed.
- Fixed submitting a notification request twice in quick succession sending two verification emails, with the link in the first one not working.
- Fixed submitting a notification request again not sending a new verification link, activating the request or renewing its expiry when a `beforeCreateSubscription` event listener had changed its email, site or locale.
- Fixed notification requests from two similar email domains, such as `straße.de` and `strasse.de`, counting as the same subscriber on servers with ICU 75 or older.
- Fixed **Erase subscriber data** missing some of a customer’s requests, or erasing another customer’s, for email domains such as `straße.de` and `strasse.de`.
- Fixed opening a verification link again after the customer had already been notified saying the link was invalid or had expired. It now says the request is already confirmed.
- Fixed saving an existing notification request again with the deprecated `Logs::saveLog()` making cancelled, expired and unverified requests active, and resetting the request’s user and store.
- Fixed the default notification emails showing a variant title incorrectly when it contained characters used by Markdown, such as `Poster 50*70 / 60*90 cm`. If you’ve customised one of these System Messages, change `{{ variant.title }}` in its body to `{{ variantTitle }}`, printed on its own.
- Fixed prices, numbers and dates in emails sent from an email template using the format of whoever’s browser ran the queue, rather than the customer’s language.
- Fixed the variant’s price in emails being the price of whoever’s browser ran the queue on stores with customer-specific catalog pricing. Emails now use the general price.
- Fixed emails sent from a custom or bundled email template showing another site’s name and URL when the same queue run had just sent that site a System Message.
- Fixed `{{variant}}` written without spaces in an email subject showing the variant’s title in curly braces when sending from an email template.
- Fixed a failed confirmation email failing again when retried after correcting the Confirmation Email Template or Confirmation Email Subject setting.
- Fixed a notification losing sent, failed, cancelled and unconfirmed emails from its totals, or staying on “Notifications in progress”, when requests were removed during a restock, such as by deleting their site.
- Fixed a notification staying on “Notifications in progress” after every email was sent, when the last emails finished at the same moment or the queue worker stopped. The `reconcile` command now corrects notifications already affected.
- Fixed a notification showing customers as cancelled, and its sending as finished, while they were waiting to be emailed after being selected again.
- Fixed a notification showing more subscribers selected than were waiting, when a selected subscriber cancelled before their email was sent and someone else joined during the same restock.
- Fixed notifications leaving subscribers on a site where the product is disabled out of the waiting count, and saying everyone waiting was selected when they weren’t.
- Fixed a notification with both failed and unconfirmed sends still being titled “Notifications need review” after it was marked as reviewed.
- Fixed a notification staying off the review list when a send failed or couldn’t be confirmed in the same second it was marked as reviewed.
- Fixed the Overview review alert and the **Needs review** filters leaving out a notification with a recent failure once completed history retention removed the failed subscriber.
- Fixed a late send that succeeded still showing the error from when it was marked unconfirmed.
- Fixed the `reconcile` command and garbage collection failing when a request expiry or completed history retention period was set to a very large number of days.
- Fixed settings pages not saving, without saying why, when a setting that’s no longer shown had an invalid value.
- Fixed changing the Products view after following a sorted link from the Overview replacing your saved sort order.
- Fixed products that aren’t on the primary site being grouped together when sorting Products by title.
- Fixed product type names not being translated in the Product Type column on Products, or when sorting by it.
- Fixed the Site sort on a variant’s subscriptions using the order the sites were created in instead of their names.
- Fixed times in the Products, Subscriptions and Activity tables being unreadable in Traditional Chinese, and showing AM and PM in English in other languages.
- Fixed a variant’s Activity tab and the Overview’s Recent activity showing events out of order around the start of daylight saving, which could repeat or leave out events across pages.
- Fixed long email addresses overlapping the next column on small screens in a variant’s Subscriptions and Activity tabs.
- Fixed a notification’s page being wider than the screen on phones when it had retried sends.
- Fixed the confirm and cancel pages being laid out left to right on sites in right-to-left languages.
- Fixed the arrows on the Overview’s links pointing the wrong way when the control panel is in a right-to-left language.

## 4.3.1 - 2026-12-19

### Fixed
- Fixed notifications queued while a product was selling out being sent with its next restock, beyond the stock-matched limit.
- Fixed a closed notification losing the counts of recipients removed by completed history retention when its failed sends were retried or a late send finished.

## 4.3.0 - 2026-12-11

### Changed
- Improved the performance of sending back-in-stock notifications for large restocks, which recounted every delivery attempt in the notification after each email.
- Improved the performance of cancellation links on stores with a large request history.
- Improved the performance of the Overview on stores with a large request history.
- Improved the performance of searching Products on multi-site installs.
- A notification’s summary no longer suggests its recipients were selected from the stock shown, which is the stock at the last check.
- A notification’s Needs Review count is now labelled Failed or Unconfirmed once the notification has been reviewed.
- The Overview’s first-run page now says it returns if every earlier request is removed before any product comes back in stock.

### Fixed
- Fixed notification requests failing when a template passes an empty `options` hash through `json_encode`.
- Fixed the “Cancel subscription” and “Erase subscriber data” actions on a variant’s Subscriptions tab not opening their confirmation dialog.
- Fixed updating from 4.1 failing when a request belonged to a site that had been deleted.
- Fixed notifications sent before upgrading directly from 4.1.8 or earlier showing the upgrade time as their sent date.
- Fixed the confirm and cancel links in emails sent by a console queue worker pointing to the front end on headless sites that set `baseCpUrl` and `omitScriptNameInUrls`.
- Fixed the “View product” link in the default availability email opening the product’s default variant when product URLs include a query string. If you’ve customised the “When a subscribed product is available again” System Message, change `{{ variant.url }}` to `{{ variant.url|raw }}`.
- Fixed completed-history retention removing delivery records that a restock still in progress relies on, which could notify more customers than there was stock for.
- Fixed later batches of a back-in-stock notification still being sent after the product sold out and came back into stock, beyond the stock-matched limit.
- Fixed customers who confirm their notification request after the product is back in stock not being notified until the next stock change.
- Fixed the `reconcile` command not closing a restock nobody was still waiting on after a missed sell-out, which could stop new subscribers being notified when the variant came back in stock.
- Fixed the `reconcile` command counting a variant and its restock once for each site people subscribed from, rather than once, on stores with several sites.
- Fixed a product that sold out while disabled not starting a new restock when it came back, which could stop waiting customers being notified.
- Fixed customers not being notified when a product is enabled or restored after its stock arrived while it was disabled or in the trash.
- Fixed Back in Stock emails ignoring the sender set for a site under Craft’s email Site Overrides when no plugin sender is configured.
- Fixed expiring a large number of stale back-in-stock requests at once running out of memory, which left them all active and stopped old history being purged.
- Fixed a notification’s detail page failing to load for very large restocks, by paging its delivery attempts.
- Fixed notification emails queued before upgrading to 4.2 being sent again after the upgrade, or being sent to cancelled and expired subscriptions.
- Fixed parallel queue workers occasionally notifying more customers than the stock-matched limit allows.
- Fixed emails sent from a custom or bundled email template showing another site’s name and URL when the queue handled several sites’ emails in one run.
- Fixed email subjects not being translated into the customer’s language when sending from an email template, as they were in 4.1.
- Fixed the cancellation page for an already-notified or expired request saying no more notifications would be sent, when the customer had subscribed to the same product again.
- Fixed email template settings that use an alias such as `@templates` failing to find the template.
- Fixed the deprecated `Service::sendMail()` and `SendEmailNotification` job throwing an error when the Notification Email Template setting is empty. They now fall back to the bundled template, as in 4.1.
- Fixed an error when calling the deprecated `Logs::getAllLogs()` method.
- Fixed the deprecated `findInterestedEmails()` method only checking the oldest waiting subscriber’s site, so customers waiting on other sites or stores weren’t notified.
- Fixed rate-limited notification requests from a normal form showing an error page instead of returning to the page with an error message.
- Fixed verification links, notification requests and control panel pages showing a database error on PostgreSQL when given an ID larger than the database allows.
- Fixed the Overview review alert and the **Needs review** filters leaving out failed or unconfirmed emails recorded in the last 30 days when their notification opened earlier.
- Fixed Recent activity and a variant’s Activity tab leaving out the newest events, or repeating events across pages, after subscriber data was erased or a verification email was re-sent.
- Fixed the Back in Stock control panel pages showing product and variant titles from another site on multi-site installs, and the Product / Variant sort not matching the titles shown.
- Fixed the In Stock value in Products and on a variant’s page showing one store’s stock on multi-store installs. It now shows each store’s stock where people are waiting, labelled by store.
- Fixed retrying failed sends on a notification that had already finished changing its “Finished” time to when the retry ran.
- Fixed Activity showing a confirmation request as “Customer subscribed” once it was confirmed, expired or cancelled.
- Fixed a notification’s page saying its delivery attempts hadn’t been created yet after Completed History Retention removed its recipients.
- Fixed the Overview’s “View all waiting products” link not showing the most-waited-for products first when a different sort had been saved on Products.
- Fixed old Back in Stock control panel URLs redirecting endlessly on servers that pass Craft’s path parameter in the query string with `omitScriptNameInUrls` enabled.
- Fixed customers not being notified during a stock-matched restock when an earlier customer’s email was cancelled before sending because their request was cancelled or expired. A customer whose email was cancelled while the product was disabled is now notified once it’s enabled again.
- Fixed the `reconcile` command selecting requests it was about to expire, which used up places in a stock-matched restock.
- Fixed customers not being notified when a product sold out and came back into stock before the queue ran.
- Fixed opening a verification link a second time, as an email security scanner may have done first, saying the link was invalid or had expired. It now says the request is already confirmed.
- Fixed submitting the request form again for an existing request leaving it unchanged. A request waiting for verification is now activated if verification is no longer required, rather than sent another verification email, and a waiting request’s expiry starts again.
- Fixed customers who subscribe again after their site moved to another Commerce store not being notified from the new store’s stock.
- Fixed changing the Stock Threshold or Require Available for Purchase setting not notifying customers waiting for variants that now count as available until their stock next changed.
- Fixed the default availability email and the bundled email templates showing a “View product” link that went nowhere for products without URLs. If you’ve customised the “When a subscribed product is available again” System Message, wrap the link in `{% if variant.url %}`.
- Fixed emails sent from a custom email template having no subject when the Email Subject or Confirmation Email Subject setting was cleared. They now use the default subject.
- Fixed turning off Enable CP Section removing the Access Back In Stock permission, so saving a user group took the permission away. The setting now only hides the navigation item.

## 4.2.3 - 2026-12-02

### Fixed
- Fixed the confirm and cancel links in notification emails not working on Craft 5.12.4 and later.

## 4.2.2 - 2026-11-29

### Changed
- Update the selector parser used by Tailwind Typography to 6.1.5.

## 4.2.1 - 2026-11-24

### Added
- Added a first-run page to the Overview, linking to the template guide, which shows until the first request arrives.

### Changed
- Changed the Overview’s empty “Products people are waiting for” and “Recent activity” lists to show an empty state explaining what will appear there.

## 4.2.0 - 2026-11-06

### Added
- Added an Overview showing demand by product variant, recent subscription activity and notifications needing review.
- Added optional email verification, signed cancellation links with a confirmation page, and subscription states for pending verification, active, notified, cancelled and expired requests.
- Added actions to cancel subscriptions and erase subscriber data, with a new “Cancel subscriptions and erase subscriber data” permission.
- Added a stock-matched notification policy that selects the oldest waiting customers according to available inventory and a configurable subscribers-per-unit ratio.
- Added the `stockFieldHandle` config setting to use a custom variant field for stock availability and stock-matched notifications, including variants with unlimited Commerce inventory. ([#43](https://github.com/verbb/back-in-stock/issues/43))
- Added `craft.backInStock.isVariantInStock()` so storefront forms can follow the same stock rules as Back in Stock, including `stockFieldHandle`. ([#43](https://github.com/verbb/back-in-stock/issues/43))
- Added notification history with per-recipient delivery attempts, error details, stock and recipient settings, and sent, failed, cancelled or unconfirmed outcomes. Confirmed failures can be retried automatically; unconfirmed sends are retained for review.
- Added **Retry failed sends** and **Mark as reviewed** actions, with a new “Retry failed notifications and mark notifications as reviewed” permission.
- Added configurable subscription expiry and completed-history retention.
- Added editable Craft System Messages for confirmation, verification and availability emails, with localised subjects and message bodies. Existing email templates and saved subjects are preserved on upgrade.
- Added the `craft craft-commerce-back-in-stock/reconcile` command to recover missed inventory changes and stalled notifications, expire old requests and remove completed history. Expiry, retention and stalled-notification recovery also run during Craft’s garbage collection.
- Added developer events for subscription creation and state changes, recipient selection, outgoing subscription messages, and completed delivery attempts.

### Changed
- Replaced Logs with Products, with product-type filtering, product/variant, SKU and subscriber-email search, current stock, links to notifications needing review, and Subscriptions and Activity tabs for each variant.
- Changed notification delivery to use configurable batches, queue availability checks after Commerce commits inventory changes and recheck stock before sending each notification.
- Changed fresh installations to match notification recipients to available stock by default; upgraded installations retain their existing notify-everyone behaviour until the setting is changed.
- Changed successful JSON registration responses to include the subscription `state`, while preserving the existing response fields.
- Changed registration rate limiting to use the forwarded client IP when `trustedHosts` names specific proxies.

### Fixed
- Fixed failed-email log messages omitting the recipient’s email address or error details.

### Deprecated
- Deprecated the legacy Log and Inventory domain APIs in favour of subscriptions, restock runs and delivery attempts. Compatibility adapters remain available throughout the 4.x release line.
- Deprecated immediate post-delivery purging through `purgeRequests`; use `historyRetention` to keep completed history for a configurable period. The existing setting remains functional throughout 4.x.

## 4.1.13 - 2026-11-05

### Fixed
- Fixed an error when registering interest with a non-numeric variant ID.
- Fixed the Confirmation Email Template setting being hidden when Confirmation Email was on and no template was set.

## 4.1.12 - 2026-10-15

### Changed
- Updated Craft API usage to avoid deprecated calls.

## 4.1.11 - 2026-10-07

### Changed
- Require Verbb Base 3.0.20 or later so shared control-panel layouts use the current asset bundle namespace. ([verbb-base#3](https://github.com/verbb/verbb-base/issues/3))

## 4.1.10 - 2026-10-05

### Fixed
- Fixed a medium-severity improper control of interaction frequency vulnerability.
- Fixed a low-severity information disclosure vulnerability.

## 4.1.9 - 2026-10-02

### Changed
- Updated the required version of `verbb/base` to 3.0.19.

### Fixed
- Fixed a low-severity information disclosure vulnerability.

## 4.1.8 - 2026-09-30

### Fixed
- Fixed notification email subjects and template paths failing when accessing Craft Commerce variant properties. ([#42](https://github.com/verbb/back-in-stock/issues/42))
- Ensure settings can only be saved by authorized administrators.
- Fixed a high-severity database query vulnerability. ([GHSA-26jq-4pv4-7qgg](https://github.com/verbb/back-in-stock/security/advisories/GHSA-26jq-4pv4-7qgg))

## 4.1.7 - 2026-09-23

### Changed
- Render notification email subjects and template-path expressions in Twig sandbox.

## 4.1.6 - 2026-09-14

### Changed
- Updated documentation for clearer, more consistent guidance.
- Clarified optional PHP configuration with focused examples and linkable setting details.

## 4.1.5 - 2026-09-13

### Changed
- Normalize plugin settings.

## 4.1.4 - 2026-05-19

### Added
- Add an `includeAvailableForPurchase` setting to treat variants disabled for purchase as out of stock.

## 4.1.3 - 2026-05-10

### Fixed
- Fix duplicate notification emails when multiple Commerce stock-related events fire during a single variant update.

## 4.1.2 - 2026-05-03

### Fixed
- Fix inventory updates for variants.

## 4.1.1 - 2026-04-29

### Fixed
- Fix logs links by resolving Commerce variant rows to the product edit URL.
- Fix product/variant link.

## 4.1.0 - 2025-11-26

### Added
- Add support for Commerce 5.5 and proper inventory-tracking handling.

### Changed
- Now requires Commerce 5.5+.

## 4.0.9 - 2025-08-13

### Fixed
- Fix incorrect URL for product/variant when one can’t be found.

## 4.0.8 - 2025-07-18

### Fixed
- Fix back-in-stock logic for deeming when a variant comes back in stock.

## 4.0.7 - 2025-03-05

### Added
- Add `stockThreshold` plugin setting to control the minimum stock level to trigger notifications.

## 4.0.6 - 2025-02-03

### Fixed
- Fix log table “Product/Variant” using the Product Type cpEditUrl, instead of the individual Product/Variant cpEditUrl.

## 4.0.5 - 2024-12-31

### Fixed
- Fix an error related to plugin settings.

## 4.0.4 - 2024-12-14

### Added
- Add “From Name” and “From Email” plugin settings.

### Changed
- Email template plugin settings now support aliases and .env variables.

### Fixed
- Fix an issue for case-sensitive email checks.
- Fix an error when viewing logs.

## 4.0.3 - 2024-11-21

### Fixed
- Fix an error on Postgres installs.

## 4.0.2 - 2024-11-20

### Added
- Logs are now sortable.
- Logs can be searched.
- Logs are now lazy-loaded for performance.

### Changed
- Logs are now paginated.
- Logs are now listed newest first by default.

### Fixed
- Fix an error where checks for out of stock variants were being performed on unsaved variants.

## 4.0.1 - 2024-11-08

### Fixed
- Fix an error when adding an email with options.

## 4.0.0 - 2024-10-25

### Changed
- Now requires Craft 5.0+.
- Now requires Craft Commerce 5.0+.

## 3.0.9 - 2025-08-12

### Fixed
- Fix incorrect URL for product/variant when one can’t be found.

## 3.0.8 - 2025-07-18

### Fixed
- Fix back-in-stock logic for deeming when a variant comes back in stock.

## 3.0.7 - 2025-03-05

### Added
- Add `stockThreshold` plugin setting to control the minimum stock level to trigger notifications.

## 3.0.6 - 2025-02-03

### Fixed
- Fix log table “Product/Variant” using the Product Type cpEditUrl, instead of the individual Product/Variant cpEditUrl.

## 3.0.5 - 2024-12-31

### Fixed
- Fix an error related to plugin settings.

## 3.0.4 - 2024-12-14

### Added
- Add “From Name” and “From Email” plugin settings.

### Changed
- Email template plugin settings now support aliases and .env variables.

### Fixed
- Fix an issue for case-sensitive email checks.

## 3.0.3 - 2024-11-21

### Fixed
- Fix an error on Postgres installs.

## 3.0.2 - 2024-11-20

### Added
- Logs are now sortable.
- Logs can be searched.
- Logs are now lazy-loaded for performance.

### Changed
- Logs are now paginated.
- Logs are now listed newest first by default.

### Fixed
- Fix an error where checks for out of stock variants were being performed on unsaved variants.

## 3.0.1 - 2024-11-08

### Fixed
- Fix an error when adding an email with options.

## 3.0.0 - 2024-10-25

> {note} The plugin’s package name has changed to `verbb/back-in-stock`. Back in Stock will need be updated to 3.0 from a terminal, by running `composer require verbb/back-in-stock && composer remove mediabeastnz/craft-commerce-back-in-stock`.

### Changed
- Migration to `verbb/back-in-stock`.
- Now requires Craft 4.0+.
- Now requires Craft Commerce 4.0+.

## 2.1.1 - 2023-06-01

### Fixed
- Fixed issue - duplicate entries when options are supplied.

## 2.1.0 - 2022-07-10

### Added
- Ability to view customer submissions in the Control Panel.

## 2.0.0 - 2022-07-09

### Added
- Craft CMS and Commerce 4 support.

## 1.4.3 - 2022-07-09

### Fixed/Added
- Flash message is now set for those not using ajax to submit the form. The default message can be overwritten by using translations.

## 1.4.2 - 2022-07-09

### Added
- Added support for translating the subject line. This uses the customers locale and stores it in the database for later. This will require a migration so remember to run `craft migrate/all` if it is not already a part fo your deploy script.

## 1.4.1 - 2022-07-09

### Fixed
- Fixed an issue with customers being able to subscribe multiple times (Issue #14)
- Fixed an issue with subject/preheader text not rendering correctly (Issue #9).

## 1.4.0 - 2020-05-27

### Added
- Confirmation emails can be sent to the customer now (Feature Request #6).
- Confirmation emails can use a custom template, subject line and is optional (off by default).

### Fixed
- Fixed an issue where duplicate records could be added resulting in multiple emails being sent.
- Tested on Craft 3.4 and Commerce 3.1.

## 1.3.1 - 2020-04-08

### Fixed
- Response from form can now be translated (Thanks @pieter-janDB)

## 1.3.0 - 2019-12-20

### Added
- You can now automatically purge user details after emails are sent. Useful if GDPR or similar is a requirement.

## 1.2.0 - 2019-12-19

### Fixed
- Email notifications are only fired once. An issue could of occured previously if the product had multiple variants and the user selected anything but the first variant. Thanks @jmauzyk.

## 1.1.0 - 2019-06-09

### Added
- Ability to store additional options e.g. product attributes etc (Thanks Josh Crawford)
- Responses are now ajax friendly
- Added response message for when email is already detected
 
### Fixed
- Validation issues when no email was entered and other various responses
- Creating a new product would cause an error as no variant was found, this is now fixed

## 1.0.1 - 2019-05-30

### Changed
- Minor update to plugin icon

## 1.0.0 - 2019-05-19

### Added
- Initial release
