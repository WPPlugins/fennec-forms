=== Fennec Forms ===
Contributors: fennecpress
Tags: contact form, form builder, payment form, multi-step form, stripe
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.1.16
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Contact forms, multi-step lead capture forms and Stripe payment forms, with conditional logic and file uploads. Entries stay on your site.

== Description ==

Fennec Forms is a contact form and form builder plugin for WordPress: multi-step lead forms, conditional questions, file uploads, and forms that take a payment. Everything below works without an account, a license key or a paid plan.

= Build forms =

* **Drag-and-drop builder** with a live preview, keyboard shortcuts, undo, and half/third-width columns.
* **21 field types:** single line text, paragraph, email, number, phone, website, date, time, name, address, dropdown, multiple choice, checkboxes, file upload, consent, hidden, product, total, section heading, text block and page break.
* **Multi-step forms:** add a page break to split a long form into steps, with a progress bar. Each step is checked before the visitor moves on.
* **Conditional logic:** show or hide any field based on earlier answers. Hidden fields are never required and never stored.
* **Starter templates:** contact, multi-step lead form, event registration, job application, newsletter sign-up and quote request.
* **File uploads:** choose allowed file types, size and number of files. Files go to a private folder and are downloaded from the entry screen in wp-admin.

= Collect and use entries =

* **Entries stored on your site**, with search, unread and starred views, spam and trash with restore, private notes, editing, bulk actions and CSV export.
* **Email notifications** to you and an optional confirmation to the person who submitted, with merge tags such as `{field:name}` and `{all_fields}`.
* **Confirmation message or redirect**, personalised with the visitor's answers.
* **Signed webhooks:** send each submission as JSON to Zapier, Make, n8n, a CRM or your own app.

= Take payments with Stripe =

* Add product and total fields, connect your own Stripe account, and visitors pay on Stripe's hosted Checkout page.
* Entries are marked paid only after Stripe confirms it, and refunds are recorded.
* **No platform fee.** You pay Stripe's normal processing fees and nothing to Fennec Press.

= Spam protection and accessibility =

* Every form has a honeypot, a minimum-fill-time check and a per-visitor rate limit, with no CAPTCHA puzzle.
* Optional Cloudflare Turnstile, hCaptcha or reCAPTCHA v3 for busy or targeted forms.
* Real labels, fieldsets for grouped choices, `aria-invalid` on fields with errors, and an error summary that receives focus. Styles inherit your theme.

= Works the WordPress way =

* **Block and shortcode:** add the "Fennec Form" block, or `[fennec_form id="123"]`.
* **Import** forms from WPForms, Contact Form 7 and Gravity Forms, with entries from Gravity Forms and WPForms Pro. The original plugin's data is never changed.
* **Abilities API:** forms can be listed and drafted by AI agents. Entries are not shown to agents unless you opt in.

= Fennec Forms Pro =

Fennec Forms is complete on its own, and nothing in it is locked or time-limited. A separate add-on, [Fennec Forms Pro](https://fennecpress.com/plugins/fennec-forms), adds calculated fields, notification routing, Stripe subscriptions and promotion codes, and webhook retries with a delivery log.

= Credits =

* DM Serif Display typeface, Copyright 2019 Google LLC, derived from Source Serif, Copyright 2014-2018 Adobe. SIL Open Font License 1.1 (`lib/fennec-admin-ui/src/fonts/OFL.txt`).
* Icons in the admin screens: `@wordpress/icons` by the WordPress contributors, GPLv2 or later.

== External services ==

Fennec Forms contacts no other service until you set one of these up or opt in:

* **Your webhook addresses.** If you add webhook URLs to a form, each submission to that form is sent to them: form ID and title, entry ID and submission time, the field labels and values, an event name, ID and time, the plugin's name and your site's address. The User-Agent header holds the plugin version and your site's address, and an X-Fennec-Signature header (an HMAC-SHA256 made with the form's secret) lets the receiver check the sender. Private and local network addresses are refused. The services you choose have their own terms and privacy policies.
* **Stripe** (https://api.stripe.com), for payments. If you enter your own Stripe API keys and add a Product or Total field to a form, the plugin connects to Stripe when someone submits that form with an amount to pay. It creates a Checkout session with the products and amounts (or the form's title and payment description), the currency, the email address from the form's first email field, your site's host name, the form and entry IDs and your site's return addresses. It reads the session back when the visitor returns and in up to two scheduled checks within about a day, and expires an unpaid session. Card details are entered on Stripe's page and never reach your site. If you add your site's address in Stripe as a webhook endpoint (`/wp-json/fennec-forms/v1/stripe/webhook`), Stripe sends payment and refund events to it. [Terms](https://stripe.com/legal/ssa), [privacy](https://stripe.com/privacy).
* **Cloudflare Turnstile** (https://challenges.cloudflare.com), an optional CAPTCHA, off by default. [Terms](https://www.cloudflare.com/website-terms/), [privacy](https://www.cloudflare.com/privacypolicy/).
* **hCaptcha** (https://js.hcaptcha.com, https://api.hcaptcha.com), an optional CAPTCHA, off by default. [Terms](https://www.hcaptcha.com/terms), [privacy](https://www.hcaptcha.com/privacy).
* **Google reCAPTCHA** (https://www.google.com/recaptcha), an optional CAPTCHA, off by default. [Terms](https://policies.google.com/terms), [privacy](https://policies.google.com/privacy).
* **Fennec Press usage sharing** (https://fennecpress.com/api/plugins/usage), off by default. An administrator can opt in on the Usage sharing screen to send a daily signal with this plugin's slug and version, the consent flag and a random installation token. It contains no site address, email address, form entries or visitor data. Fennec Press stores a hash of the token with the latest version and time, and its server sees your server's IP address. Uncheck the setting to stop and to have the record removed; a token hash and the withdrawal time are kept for up to 90 days. Without new signals the record is removed after 90 days. No features depend on it. [Details](https://fennecpress.com/legal/plugin-data), [terms](https://fennecpress.com/terms), [privacy](https://fennecpress.com/privacy).

If you choose a CAPTCHA provider, visitors' browsers load that provider's script when a page with a form opens, so the provider receives the visitor's IP address and browser data at that point. When the form is submitted, your site sends the provider the verification token and the visitor's IP address.

= Privacy =

With each submission Fennec Forms stores in your database: the values entered, a one-way hash of the submitter's IP address (for rate limiting; the address itself is not stored), the browser's user agent string, and the time. Hidden fields record more only if you add these tokens: `{page_url}`, `{page_title}`, `{referrer}`, `{query:NAME}`, and `{user_email}` and `{user_id}`, which identify a visitor who is logged in.

An audit log in your database records what administrators do in the plugin: user ID, action, time and details such as the form or entry ID. It is kept for one year.

The plugin suggests text for your privacy policy (Settings → Privacy) and works with Tools → Export Personal Data and Erase Personal Data. Entries are found when the email address was entered as a field value; an address inside a message is not found. Erasing deletes those entries and their uploaded files, except files that an import left in another plugin's folder.

= Source code =

The builder's readable sources are in `assets/builder/src/` and `lib/fennec-admin-ui/src/`, and the webpack configuration is in `source-build/`. To rebuild both bundles with Node.js 22, run this in the extracted fennec-forms folder:

```
cd source-build
mkdir -p packages/fennec-admin-ui plugins/fennec-forms/assets/builder
cp -R ../lib/fennec-admin-ui/src packages/fennec-admin-ui/
cp -R ../assets/builder/src plugins/fennec-forms/assets/builder/
npm init -y
npm pkg set overrides.webpack=5.111.1 overrides.colord=2.10.0 overrides.sass=1.105.1 overrides.terser=5.51.2
npm install --no-audit --no-fund --save-exact @wordpress/scripts@36.1.0 @wordpress/icons@17.0.0
./node_modules/.bin/wp-scripts build --config tooling/webpack.config.js --config-name fennec-admin-ui --config-name fennec-forms-builder
```

The results are in `packages/fennec-admin-ui/build/` and `plugins/fennec-forms/assets/builder/build/` under source-build. The plugin uses the copies in `lib/fennec-admin-ui/build/` and `assets/builder/build/`.

== Installation ==

1. In wp-admin, go to Plugins → Add New, search for "Fennec Forms", then install and activate it.
2. Go to Fennec Forms → Add New and pick a template. Adjust the fields and set the form to Published.
3. Add the "Fennec Form" block to a page, or paste the shortcode shown in the form list.
4. Optional: add your Stripe keys or a CAPTCHA provider under Fennec Forms → Settings.

== Frequently Asked Questions ==

= Is Fennec Forms really free? =

Yes. Multi-step forms, conditional logic, file uploads, Stripe payments, entries, CSV export, webhooks and spam protection are all in the free plugin, with no limits on forms or entries.

= Does Fennec Forms take a fee on payments? =

No. Payments go through your own Stripe account, so you pay Stripe's normal processing fees and nothing else. Refunds and disputes are handled in Stripe.

= Where are entries and uploaded files stored? =

Entries are in your WordPress database, in the plugin's own tables. Files go to a randomly named folder inside your uploads directory that is closed to the web by .htaccess and web.config rules. Uploads are accepted only after your site has confirmed that the web server refuses that folder. To check, the plugin writes small test files there and requests them from your own site; this happens when you save a form with a file field, when you press "Check now", and once a day. On Nginx you may need to add the rule shown in wp-admin.

= Can I move my existing forms over? =

Yes. Fennec Forms → Tools imports forms from WPForms, Contact Form 7 and Gravity Forms, and entries from Gravity Forms and WPForms Pro. Imported forms are drafts with a report of anything that was approximated, so review them before you swap the embed.

= Why is the upload size smaller than I set? =

Your server sets a maximum upload size, and the builder and the form show the smaller of the two. Your host can raise the server limit.

= Do I need a CAPTCHA? =

Usually not. Every form already has a honeypot, a minimum fill time and a rate limit.

= My form says it could not be verified. Why? =

Submissions need JavaScript or a page that was loaded recently. If a page cache serves very old copies of your pages, clear it.

= What happens to my data if I uninstall? =

Everything is kept unless you tick "Delete all forms, entries, uploaded files and settings when the plugin is deleted" under Fennec Forms → Settings → Data first. On a multisite network each site decides for itself. Deactivating keeps entries and settings, but cancels webhooks that are still waiting to be sent.

= How do I verify webhook signatures? =

Each request carries `X-Fennec-Signature: t=<unix time>,v1=<hex HMAC-SHA256>`. Compute HMAC-SHA256 over `<t>.<raw request body>` with the form's signing secret (shown in the form builder) and compare; reject timestamps older than five minutes.

== Screenshots ==

1. Build a form in one place: fields, column widths and conditional logic, with a live preview.
2. Your form on the front end, styled by your theme. "Rough budget" appears only when it applies.
3. Every entry stays on your site, with search, filters and CSV export.
4. See all your forms, their status and new entries at a glance.

== Changelog ==

= 1.1.16 =
* Admin screens read each filter, search term and page number by name, then unslash, sanitize and check it where it is read.
* Website fields and {query:name} defaults use WordPress's URL and text sanitizers.

Older versions are listed in changelog.txt.

== Upgrade Notice ==

= 1.1.16 =
Stricter sanitizing of admin screen filters and website addresses. Updating from 1.1.14 or older? Clear your page cache.

= 1.1.15 =
Clear your page cache after updating, so that visitors get pages with the new form security token.
