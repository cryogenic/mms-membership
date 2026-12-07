# Changelog

## 1.16.0
- Add a **new registrations bell** to the MMS dashboard hero. It counts applications submitted since the current admin last opened the dashboard, shows the number in a gold badge (99+ above that), and links to the Company List. The last-seen time is stored per admin in user meta (`mms_dashboard_seen_at`) and refreshed on every dashboard view, so the badge reports registrations that arrived since the previous visit. Upgrade-linked applications are not counted as new companies.
- DB version remains 0.17.0.

## 1.15.0
- Add a **view counter** to the public member directory. Every company tile shows an eye icon with the number of times its detail page has been opened, and the detail page repeats the count beside the status pill. Counts increment server-side on each valid detail view (active or expired, non-archived members only) and are stored in the new `directory_views` column.
- DB version **0.17.0** (adds `directory_views` to the application meta table).

## 1.14.0
- Add a **Plugin status** card to the MMS dashboard. It always shows the installed MMS Membership version and marks it **Up to date** or **Update available** with the new version. When an update is available, an **Update to {version}** button installs it directly from the dashboard (capability and nonce checked) and reloads the page with a success or failure notice, with no detour to the Plugins screen.
- DB version remains 0.16.0.

## 1.13.3
- Add system branding. The MMS wordmark now appears in the dashboard hero, and the MMS emblem is shown as the plugin icon in **Plugins → Installed Plugins**, so the plugin is easier to spot in the list.
- DB version remains 0.16.0.

## 1.13.2
- Add **Companies without email** to **MMS → Member Accounts**. Companies that have a member record but no valid PIC or company email are listed with a per-row email field and a **Save emails & create accounts** button. Submitting saves the address to the PIC details (and to the company email when empty) and immediately creates or links the member account, without sending any email. Invalid addresses and emails owned by staff users are skipped, and every processed company gets the usual `member_account_created` / `member_account_linked` activity entry.
- DB version remains 0.16.0.

## 1.13.1
- Add **Create accounts** to **MMS → Member Accounts**: a batch action that creates or links member logins for companies that already exist in the database but have no account (for imports performed without the "create accounts" option). It processes 50 records per request with a Continue prompt, prefers the PIC email then the company email, skips rows without a valid email and emails owned by staff users, and never sends email. Each processed row writes a `member_account_created` / `member_account_linked` activity entry noting that it came from the account backfill.
- DB version remains 0.16.0.

## 1.13.0
- Add **Archive** for expired companies. Expired records can be archived from the Company List or the detail screen (requires `mms_review_application`); the row keeps its `expired` status and gains `archived_at` / `archived_by`. Archived records disappear from the public directory, the member portal company switcher, Renewals, dashboard counts/recent lists and default exports, but keep their invoices, certificate, member account and history. A separate **Archived** status filter lists them with a **Restore** action in both the list and the detail screen.
- Archiving is blocked while a gateway bill is still pending. Archive and restore write `company_archived` / `company_restored` activity entries.
- Allow **permanent delete** for `expired` companies too (still only without payments and without a linked member account); drafts keep the existing rule.
- Add **Change membership type** (upgrade) for `active` and `expired` companies: a preview shows old → new type, the full new-type fee, a 12-month term starting today and a warning that the remaining term is not carried over. Submitting creates a linked new application (`previous_application_id`), copies company meta and documents (files duplicated into the new folder), keeps the same member account, and issues a new reference, membership number and certificate as `approved_unpaid` with an invoice of kind `upgrade` (ToyyibPay or manual).
- On payment the new application becomes `active` for 12 months; an active old record flips to the new `superseded` status (old expired records stay `expired`). Superseded records are hidden from the portal, Renewals, dashboard and kanban, remain visible to admins with a pill and links between old and new records, and their certificate can no longer be downloaded. Upgrades are blocked while a bill is pending.
- New activity actions: `membership_upgrade_started`, `membership_type_upgraded`, `membership_superseded`. DB version **0.16.0** (adds `archived_at`, `archived_by`, `previous_application_id` and indexes).

## 1.12.2
- Show the restricted **Delete** button directly in the **Company List** rows as well as on the company detail screen. It appears only for the same deletable rows (unsent `draft`, no payments, no member account) and posts through one shared hidden form so the bulk-action form is not nested.
- The list query now carries a per-row payment count for this check; submitted and paid records never show the button. DB version remains 0.15.0.

## 1.12.1
- Stamp the membership certificate with a red **EXPIRED** badge and the line "Membership ended on {date}" when the application status is `expired`. Active members keep the clean certificate. The download button remains available to expired members (and in the admin) so they keep proof of their past term, but the certificate can no longer be mistaken for an active one.
- The badge is status-driven: an `active` record whose expiry date has passed stays unstamped until the daily expiry check flips it to `expired`. DB version remains 0.15.0.

## 1.12.0
- Add a restricted **Delete draft** action on the company detail screen. It only appears for unsent `draft` applications with no payments/invoices and no linked member account; submitted, approved, active, expired and rejected records can never be deleted from the admin.
- Deleting a draft removes its application row, company meta, uploaded document files and rows, activity log entries and any queued password-reset jobs, after a confirmation prompt. A single `application_deleted` entry is written to the activity log with the reference and company name.
- The handler checks the `mms_review_application` capability and a dedicated nonce; blocked attempts return to the detail screen with an explanatory notice. DB version remains 0.15.0.

## 1.11.1
- Make the renewal reminder email editable in **Settings → Emails** with two new templates: **Renewal reminder — membership expiring** (`renewal_reminder`) and **Renewal reminder — membership expired** (`renewal_expired`). Both support the standard editor, placeholders and live preview like the other transactional emails.
- New placeholders: `{membership_no}`, `{expiry_date}`, `{days_left}` and `{days_text}` ("in 10 days" / "today"), alongside the existing `{name}`, `{company_name}`, `{membership_type}`, `{portal_url}` and `{site_name}`.
- `MMS_Renewals` now renders both cron and manual reminders from these templates; the heading, details table and **Renew membership** button stay under plugin control. Default wording is unchanged. DB version remains 0.15.0.

## 1.11.0
- Add a **Manual reminders** section to **MMS → Renewals**: a selectable list of members expiring within 30 days or already expired, with a per-row **Send reminder** button and a **Send reminders to selected** bulk action.
- Manual reminders reuse the existing renewal/expiry email content, respect the global **Pause all outbound email** guardrail (refused, not simulated), skip records without a valid PIC/company email, and enforce a one-hour per-member cooldown against double sends.
- Each manual send is logged as `renewal_reminder_manual` and shown in the Renewals activity and MMS → Log screens. A result notice reports sent, skipped and failed counts.
- No database schema change; DB version remains 0.15.0.

## 1.10.1
- Fix image alignment in the email preview (and in real emails): WordPress TinyMCE stores centering as `class="aligncenter"` (plus `alignleft`/`alignright`), which the email shell does not style. `MMS_Emails` now converts those classes to inline styles on `<img>`/`<figure>` — `display:block;margin:auto` for center, floats for left/right — merging with any existing `style` attribute.
- DB version remains 0.15.0.

## 1.10.0
- Restyle the **Settings → Emails → Delivery** sub-tab to match the template panels: composer-style kicker/heading, a message card with a larger pause switch, a live **Active / Paused** status pill and a shield note.
- Add a **Preview** button to every email template panel. It renders the current subject and editor body with sample member data and the branded email shell in a lightbox popup (iframe `srcdoc`, sandboxed), served by a new `mms_preview_email` AJAX endpoint that reuses `MMS_Emails` rendering. Nothing is sent and unsaved edits are included.
- Close the preview with the Close button, the backdrop or Esc; focus returns to the Preview button. DB version remains 0.15.0.

## 1.9.4
- Fix the **Settings → Emails** placeholder tags rendering invisible on the white card: the shared `mms-btn-ghost` style is white-on-dark, so tag chips now use the teal-on-white treatment in the Emails panel.
- DB version remains 0.15.0.

## 1.9.3
- Restyle the **Settings → Emails** template panels after the Bulk Email composer: kicker + heading + intro line, a message card with the subject field, a "Personalise with" bar of clickable placeholder tags, and a lightbulb note under the editor.
- Placeholder tags insert into the matching TinyMCE editor at the cursor (textarea fallback), matching the Bulk Email behaviour.
- DB version remains 0.15.0.

## 1.9.2
- Upgrade the **Settings → Emails** editors to the full toolbar used by the Bulk Email composer: text size, underline, strikethrough, text/background colours, alignment, blockquote, horizontal rule, image, table, remove-format and fullscreen.
- Enable the **Add Media** button (Media Library + upload) on every email template, with `wp_enqueue_media()` loaded on the Settings screen — images inserted this way survive the `wp_kses_post` save.
- Keep the WordPress bundled TinyMCE (no HugeRTE or third-party editor); styles the editor container and toolbar to match the MMS admin theme.
- DB version remains 0.15.0.

## 1.9.1
- Split **Settings → Emails** into sub-tabs (Delivery, Approved, Payment, Account, Password, Reset link, New company) so the page no longer stacks six editors.
- Delivery sub-tab holds the "Pause all outbound email" switch; each template gets its own compact panel.
- Sub-tab choice and editor state persist in the browser; hidden editors still submit correctly on save, and the layout falls back to stacked panels without JavaScript.
- Editors remain the WordPress bundled TinyMCE via `wp_editor` — no extra plugin or third-party editor dependency.
- DB version remains 0.15.0.

## 1.9.0
- Add an optional **Create member accounts for imported rows** checkbox to the import confirm step (default off).
- Accounts use the PIC email (company email when PIC is blank), are created with a random password and linked to their company; rows whose email already belongs to a member are linked to that account, and staff emails are skipped.
- No email is sent during account creation — use Reset Links afterwards to send set-password links. The confirm screen reports accounts created, accounts linked and rows imported without an account.
- DB version remains 0.15.0.

## 1.8.0
- Add **MMS → Import members**: upload a CSV or XLSX file, preview every row with validation notes, then confirm — no email, member account or invoice is created during import.
- Support 17 template columns; membership type by slug or label, status `pending` mapped to submitted, and eight date formats plus Excel date serials.
- Per-row guards: duplicate membership/certificate numbers are skipped or flagged, invalid dates and unknown types block the row, PIC name falls back to the company name, and blank emails are reported.
- Choose the default status used for blank rows (`expired` recommended, or pending/approved-unpaid/active); active rows expiring within 30 days are called out before confirming.
- Offer a default-on "pause all outbound email" checkbox that flips the Settings switch at confirm time, so the expiry cron cannot email freshly imported records.
- Read XLSX with a built-in ZIP reader when PHP `ext-zip` is unavailable, so imports work on standard shared hosting.
- DB version remains 0.15.0.

## 1.7.2
- Add a "Pause all outbound email" switch in Settings → Emails. While it is on, no email leaves the site (renewal reminders, receipts, reset links, bulk email) — built for live testing and data imports.
- Add `docs/mms-email-guard.php`, a standalone mu-plugin that blocks all `wp_mail()` output as an independent safety net for the first live deployment.

## 1.7.1
- Add a "Validity period" column (start – expiry, d/m/Y) to the Company List CSV, XLSX and PDF exports.
- Wrap long PDF cells onto extra lines instead of truncating them, so company names, statuses, emails and validity dates are shown in full; PDF column widths rebalanced for A4 landscape.

## 1.7.0
- Add optional Groq-powered AI Chat in MMS Settings with the `qwen/qwen3.8-27b` model, server-side API key storage, public/member display controls, input/output/rate limits and an admin Test Connection action.
- Add a responsive floating launcher and panel with quick FAQ prompts, keyboard and ARIA behaviour, clear/retry/error states and safe plain-text rendering.
- Restrict the assistant to curated FAQ knowledge; reject sensitive data, enforce nonces, honeypot, capability and rate limits, and never access member records or persist chat transcripts.
- Add dedicated regression/security and HTTP test tooling. DB version remains 0.15.0.

## 1.6.0
- Replace the dominant Compose/Drafts/History tab strip with a responsive four-step workflow: Set recipients, Compose message, Settings and Preview, with Drafts and History retained as secondary actions.
- Show the complete eligible recipient list visually with account details, membership status, manual-address badges, local filtering, removal controls and exclusion counts.
- Preserve all-member, active, non-active and filtered account selection, and add manually entered external addresses with parsing, deduplication, validation and staff exclusion.
- Fix manual-address submission so validated addresses clear the input, render chips and immediately refresh the visual recipient list.
- Save sender and reply-to addresses per draft/campaign; queued delivery, preview and test email use the campaign snapshot while legacy drafts retain the global defaults.
- Accept media-only messages consistently in the browser and server while continuing to reject whitespace-only content.
- Add isolated project tooling that links exactly 15 of the 50 demo companies to generated member accounts (10 active, 4 expired and 1 approved-unpaid) without sending email; tracked demo accounts are safely removable.
- DB version remains 0.15.0. No unsubscribe link, `List-Unsubscribe` header, public handler or opt-out processing is included.

## 1.5.0
- Add **MMS → Bulk Email** with Compose, Drafts and History screens for all, active, non-active and selected member accounts, including status filters and select-all across the filtered audience.
- Snapshot and deduplicate eligible accounts by registered email, classify activity across every linked company, and exclude staff, invalid addresses and duplicates before queueing.
- Add a WordPress TinyMCE composer with Media Library images, links, lists, headings, font formatting, alignment, tables, member placeholders, preview, saved drafts and a single `[TEST]` email.
- Deliver one campaign at a time through `wp_mail()`/FluentSMTP with five recipients per cron run, send pacing, five attempts with backoff and jitter, processing leases, interrupted-job recovery, cancellation and per-recipient delivery history.
- Add configurable forced sender and reply-to addresses, defaulting to `webadmin@macm.my` and `admin@macm.my`; API credentials remain in FluentSMTP. Access requires `mms_manage_bulk_email` and action-specific nonces.
- No unsubscribe link, `List-Unsubscribe` header, public unsubscribe handler or opt-out processing is included. "Sent" means accepted by the mail transport, not confirmed inbox delivery.
- DB version 0.15.0 adds the Bulk Email campaign and recipient tables.

## 1.4.0
- Add a dedicated Reset Links screen for searchable member accounts, individual reset requests and bulk requests for up to 100 selected accounts. Emails go to each account's registered address; queued, processing, retry, sent, failed and cancelled jobs can be reviewed, cancelled or retried.
- Send secure one-time set-password links instead of temporary passwords. Tokens expire after 72 hours, are stored only as HMAC-SHA256 hashes, are bound to their queue job and are consumed atomically after the new password and nonce have been validated.
- Add a WP-Cron email queue with up to 10 jobs per run, 30-second send pacing, five-minute recipient cooldowns, request throttling, five attempts with backoff and jitter, ten-minute leases and recovery for interrupted jobs. Queue storage excludes plaintext tokens, passwords, SMTP credentials and raw transport errors.
- Protect staff accounts, enforce `mms_manage_members` plus action-specific nonces, reject unlinked company/member combinations, deduplicate active jobs and cancel stale reset links when a member changes or resets their password.
- Add the customisable "Password reset — secure one-time link" email template, reset controls on Member Accounts and company details, queue activity labels, corrected UTC timestamps and scoped checkbox selection. "Sent" means accepted by `wp_mail()`, not confirmed inbox delivery.
- DB version 0.14.0 adds the password reset queue table and its unique active-job indexes.

## 1.3.0
- Add a searchable Member Accounts directory with linked companies, account summaries and a dedicated company/Person In Charge editor. Access requires `mms_manage_members`; saves use nonces, ownership checks, field validation and activity logging.

## 1.2.1
- Show a "New Update Available" notice on the MMS dashboard when Plugin Update Checker finds a newer release. The notice uses WordPress's cached update data and links authorised administrators to the Plugins update screen.

## 1.2.0
- Add a Finance screen with internal collection KPIs, monthly gross and membership revenue charts, filtered transactions, pagination, and PDF/XLSX/CSV reports. Reports use recorded MMS payments only and are not bank or gateway reconciliation.
- Add a ToyyibPay transaction-fee bearer setting: MACM absorbs the RM1.00 fee or the member pays it. Checkout shows Membership Fee, Transaction Fee and Total for initial and renewal payments.
- Store the membership amount, transaction fee and fee bearer as an invoice/payment snapshot. Existing invoices and active bills retain their original amount; manual payments carry no automatic gateway fee.
- Itemise transaction fees in invoices, receipts and receipt emails when charged to the member.

## 1.1.0
- Company List (admin) can be exported as **CSV**, **XLSX** or **PDF** from the list toolbar. The export follows the active filters (status, membership type, search, sort order) and includes every matching company, not only the current page.
- Columns: reference, company name, SSM/registration no., membership type, status, membership no., certificate no., member account, PIC name/email, company email/phone, state, document progress, submitted/activated/expiry dates.
- CSV is UTF-8 with BOM and guards against spreadsheet formula injection; XLSX is generated without ext-zip (frozen header row, filter buttons, sized columns); PDF is a branded landscape report with repeated table headers and page numbers.
- Export endpoints require the `mms_review_application` capability plus a nonce; unknown formats are rejected with 400.

## 1.0.0
- One login, many companies: a member account can now hold several company memberships. `member_user_id` is the source of truth; the legacy `mms_application_id` user meta stays as the default company.
- Member portal: company switcher (name + status chips), `?mms_company={application_id}` selection validated against ownership and remembered in `_mms_active_application`; every portal action (profile, password, certificate, invoice, receipt, payment, renewal) is scoped to the selected company.
- Admin company file: show all companies on an account, link/unlink an existing account (search by email, username or user ID), and warn when resetting a password shared across companies.
- Add company: account option None / Create new account / Attach to existing account; a PIC email that already has an account is attached automatically instead of being reported as an error.
- Existing accounts never receive new credentials: approvals and manual creation link the account, log `member_account_linked`, and email a new customisable template "Existing account — new company added" (company, reference, membership number, status, portal button). The approval email switches to "log in with your usual username and password" without a set-password link.
- Set-password links are only issued for newly created accounts.
- Project tooling: `.tools/backfill-member-links.php` links legacy `member_user_id = 0` applications from the `mms_application_id` user meta (dry-run supported).
- Security: ownership checks (`user_owns_application` / `resolve_application`) protect portal, certificate, invoice/receipt and payment endpoints against IDOR; regression and IDOR tests pass for single- and multi-company accounts.

## 0.22.2
- Allow more than one draft application: drafts now store `reference` as NULL (the UNIQUE index permits many NULLs) and receive the `MMS-YYYY-NNNN` reference when submitted. Adds an upgrade step that makes the `reference` column nullable and normalises existing empty values (DB version 0.12.0).
- Treat a missing reference as empty in every fallback label (`#id` / `APP-id`) across admin, payments, portal and resume pages.

## 0.22.1
- The username availability check now reports a member's own existing login as "the current username for this account" instead of "is available", so an already-registered username is never presented as free.

## 0.22.0
- Redesign the member dashboard with a premium layout that matches the login and set-password pages: member top bar (logo, account chip, log out), navy hero with company name, status pill, membership number and payment shortcut, stat tiles, and a two-column card grid with a sticky summary/account sidebar.
- Restyle payments, membership summary, company details, Person In Charge, documents (status pills), payment history (compact table) and the profile/password forms; tables follow the theme-neutral styling with labelled rows on mobile.
- Give the logged-out and "no membership linked" states the same split brand panel used on the member login page, with clear actions (member login / apply, back to site / log out).
- Add `assets/css/mms-portal.css` (loaded with `mms-login.css` on the portal only).

## 0.21.0
- Redesign the member set-password page with the same premium split layout as the login page: MACM brand panel with a 3-step progress list (application approved → set password → log in and pay) beside a white form panel.
- Add per-field Show/Hide password toggles and a live checklist (minimum length, passwords match) driven by `assets/js/mms-set-password.js`.
- Restyle the status panels (password saved, invalid/expired link) with success/error badges, member username and direct actions.
- Load `mms-login.css` and the new `assets/css/mms-set-password.css` only on the set-password page.

## 0.20.0
- Open the password reset form as a lightbox on the member login page, with Escape/backdrop close and inline success/error feedback.
- Add an AJAX reset endpoint (`mms_lost_password`) that only emails `mms_member` accounts, always returns the same neutral message (no account enumeration), and throttles per email (5 min) and per IP (1 min).
- Keep a no-JS fallback that posts to the core lost-password screen.
- Brand the core `wp-login.php` screens (login, lost password, reset password) with a MACM card layout, logo and palette via `assets/css/mms-login-screens.css`.

## 0.19.0
- Redesign the member login page with a premium split layout: MACM-branded panel (logo, membership benefits, secure-access note) beside a clean white sign-in card.
- Add a "New registration" button that links to the public membership registration page.
- Add a dedicated `assets/css/mms-login.css` stylesheet, scoped to the login shell, with responsive stacking on tablet and mobile.
- Add `MMS_Members::registration_url()` as the shared lookup for the registration page.

## 0.18.4
- Make the username and email of an existing member account editable from the Member account card.
- Check the new username live and exclude the account being edited, so an unchanged username is not reported as taken.
- Reject a username or email already used by another account, and record the change in the activity log.

## 0.18.3
- Check username availability live in the Create member account form, with available / already taken feedback.
- Block submission while the chosen username is taken and re-check after every edit.
- Return a specific error notice when a taken username reaches the server, instead of a generic failure.

## 0.18.2
- Add an editable Account email field to the Create member account form, prefilled from the Person In Charge email when available.
- Allow admins to create a member account for companies with no Person In Charge email by entering the account email manually.
- Keep the application's Person In Charge details unchanged when a different account email is used.

## 0.18.1
- Make the company name in the Company List link to the application detail screen.
- Show a Create member account form in the Member account card when a company has no linked login, using the Person In Charge email.
- Let admins set the username and password, create the account and email the login details in one step.

## 0.18.0
- Add a Member account section to the company detail screen showing the linked username and email.
- Let admins generate or type a new member password, save it and email the new login details to the member in one step.
- End any active member sessions after an admin password reset and record the change in the activity log.
- Add an editable "Member password — reset by admin" email template to Settings → Email notifications.

## 0.17.0
- Add an Activity Log screen under MMS → Log with every recorded application, document, payment, email and certificate event.
- Filter the log by activity type or search by company, reference, details or IP; paginate 30 events per page.
- Colour-coded activity pills and direct links from each event to the company detail screen.

## 0.16.1
- Rename the applications screen and its menu entry to "Company List".
- Rename the duplicate "MMS" submenu entry to "Dashboard".
- Add newest / oldest date sorting to the company list, kept across pagination and filters.

## 0.16.0
- Add a "Membership performance" dashboard band with a 12-month applications trend chart and monthly fees collected chart.
- Add a 90-day expiry forecast strip with overdue, 0–30, 31–60 and 61–90 day buckets linked to Renewals.
- Charts are server-rendered SVG (no external library) and data is cached for 10 minutes.

## 0.15.1
- Add search by company name, SSM/ROS number or membership number to the public directory.
- Paginate the member list at nine companies per page, keeping the search term across pages.
- Redesign the directory with a premium hero, search bar, company cards, status pills and styled pagination.

## 0.15.0
- Add a public member directory via the `[mms_directory]` shortcode.
- List active and expired members with company name, validity dates and Active/Expired status.
- Show company details (name, SSM/ROS number, validity, phone, address) on the same page when a company is clicked.

## 0.14.0
- Add username and temporary password fields when an admin creates a company manually.
- Check username availability as the admin types, and validate it again on save.
- Generate a random temporary password and email the login details to the Person In Charge.
- Add a customisable "Member account — login details" email template.

## 0.13.2
- Customisable approval and payment email templates (subject and WYSIWYG body) in Settings → Email notifications, with placeholders and safe HTML sanitising.
- Settings screen sections are grouped into six tabs with one sticky Save action, a remembered last tab and no-JavaScript fallback.

## 0.13.1
- Settings screen sections are grouped into tabs with a single Save action, instead of one long page.

## 0.13.0
- Customisable approval and payment email templates (subject and WYSIWYG body) in Settings → Email notifications, with placeholders.
- Keep the branded layout, application details and action buttons under plugin control; blank fields fall back to the default wording.
- Sanitise custom HTML with `wp_kses_post` and escape all placeholder values.

## 0.12.1
- Release notes in the Plugins update screen are now generated from this changelog.
- Release workflow can update an existing GitHub release instead of failing on re-runs.

## 0.12.0
- Add GitHub release updates through Plugin Update Checker v6: standard "Update Now" in Plugins, release notes as changelog.
- Separate `MMS_DB_VERSION` from the plugin version; schema upgrades run on `plugins_loaded` with a transient lock, with `admin_init` as fallback.
- Disable WordPress auto-updates for this plugin so schema migrations only run when an admin updates manually.
- Support private repositories through the `MMS_GITHUB_TOKEN` constant (never stored in the plugin or database).
- Add release workflow that builds `mms-membership-{version}.zip` with `vendor/` included.

## 0.11.0
- Generate invoice PDFs at approval and receipt PDFs after payment, downloadable by members and admins.
- Record manual admin payments (amount, date, channel, reference) and activate membership through the existing flow.
- Add invoice & receipt logo upload in Settings (with bundled MACM logo fallback).
- Store payment period start/end on the payment row.

## 0.10.0
- Certificate numbering per membership type and state (`TYPE/MEMBERSHIP/STATE/SERIAL`).
- Add State field to public registration and manual company creation.

## 0.9.2
- Bulk actions on the application list (mark under review, approve with payment pending).

## 0.9.1
- Premium styling for Applications, Renewals and Settings screens.

## 0.9.0
- Premium admin dashboard with kanban, redesigned member portal, admin certificate download and manual company creation.

## 0.8.0
- Renewals and expiry: daily cron, reminders at 30/14/7/0 days, renewal payments and Renewals report.

## 0.7.1
- Membership certificate uses the MACM certificate template via FPDI.

## 0.7.0
- ToyyibPay payments, automatic activation, receipt email and certificate PDF.

## 0.6.0
- Member login, portal, profile and password forms.

## 0.5.0
- Member accounts at approval and set-password links.

## 0.4.0
- Admin review panel, decisions, need-info resume links and bulk approval.

## 0.3.0
- Public multi-step registration form and document upload.

## 0.2.0
- Membership types, document catalogue and Settings screen.

## 0.1.0
- Initial plugin structure, database tables, roles and capabilities.
