# ABTestCraft Plugin for Craft CMS

A/B testing for Craft CMS 5 - test page variations and track conversions with statistical significance.

**Website:** [abtestcraft.com](https://abtestcraft.com)

## Features

- **Server-Side Testing**: No page flicker. Visitors are assigned variants before the page renders
- **Fast Tested Pages**: Most visitors of a busy tested page can get one that's already made, on any site, with nothing to set up (new, off by default: see [Keeping Tested Pages Ready](#keeping-tested-pages-ready))
- **Tested Pages from Cloudflare**: Visitors can get their version of a tested page from Cloudflare, close to them (new: see [Serving Tested Pages from Cloudflare](#serving-tested-pages-from-cloudflare))
- **Change This Page**: Test changes to a page without copying it: the variant is a draft of the page, edited in Craft's own entry editor, and the winner is published with one click
- **Entry-Based Variants**: Or show visitors an entirely different entry, for a different template or a page built separately
- **Multi-Goal Tracking**: Track multiple conversion types per test (forms, phone clicks, emails, downloads, page visits), counted on any page of the site or only on the tested page
- **Craft Commerce**: Purchases and Added to cart goals, and tests judged on revenue per visitor, with refunds, cancelled orders and edited orders kept right (see [Craft Commerce](#craft-commerce))
- **Several Variants (A/B/n)**: Test up to three variants against the original in one test, with statistics corrected for comparing several at once
- **Results by Group**: See each test broken down by device, new vs returning visitors, campaign and source, with safeguards against reading too much into small groups
- **Who's in the Test**: Optionally limit a test to some visitors, such as mobile visitors, new visitors, or people from a campaign
- **Trustworthy Results**: Per-visitor conversion rates on a primary goal, a chi-squared test with a configurable confidence threshold (80-99%), and no winner called until the test has reached its planned sample size and minimum duration
- **Clean Data**: Bots, crawlers, logged-in editors and previews are left out automatically, and a warning shows when visitors aren't split as configured
- **Smart Form Tracking**: Native integration with Freeform and Formie plugins
- **GA4/GTM Integration**: Push events to dataLayer for analytics tracking
- **SEO Protection**: Automatic noindex/canonical tags on variant entries
- **Cascade Support**: Child pages inherit parent's variant assignment
- **Privacy-Friendly**: First-party cookies only, no external trackers, and an optional consent mode (Google Consent Mode, Cookiebot, CookieYes, Complianz, OneTrust, CookieConsent)
- **Scheduling**: Start and end tests automatically
- **Apply the Winner**: Show a winning variant to everyone on the original page, by hand or automatically when a winner is found
- **Safety Guardrail**: Optionally pause a test whose variant is clearly doing much worse, built to avoid false alarms
- **Microsoft Clarity**: Sessions are tagged with each visitor's version, for recordings and heatmaps per version
- **Share with Clients**: Preview links that show the original or the variant without logging in, and read-only results pages that can be saved as a PDF
- **Dashboard Widget**: Running tests and new winners on Craft's dashboard, with Pause and Resume
- **History and Notes**: Starts, pauses, settings changes and page edits, with who did it and when, and notes your team adds

## Requirements

- Craft CMS 5.0.0 or later
- PHP 8.2 or later
- Optional: Craft Commerce 5, for the Purchases and Added to cart goals and revenue results
- Pages rendered by Craft's own templates. Visitors are assigned a version when Craft renders the page, so a headless front end (one that reads content over GraphQL or the Element API, or a site in `headlessMode`) isn't tested: it always gets the original content.

## Installation

1. Install with Composer:

```bash
composer require livehand/abtestcraft
```

2. Install the plugin from the Craft Control Panel under **Settings > Plugins**, or via CLI:

```bash
./craft plugin/install abtestcraft
```

### On Craft Cloud

Install it locally as above, then commit `composer.json`, `composer.lock` and `config/project/` and deploy: Cloud installs the plugin and runs `./craft up` on each deploy. Then:

- **Email**: set up a mail adapter (SMTP or an email service's own) in **Settings → Email**. Cloud has no mail service, so the default Sendmail sends nothing. See [Emails](#emails).
- **Schedules and the weekly summary**: add `abtestcraft/tests/run-scheduled` as a Scheduled Command, every 15 minutes. Pages served from Cloud's edge cache don't run the check. See [Scheduling](#scheduling).
- **Forms and carts on cached pages**: use `{{ csrfInput({ async: true }) }}`. See [Cached product pages](#cached-product-pages).
- **Caching**: nothing to set up. Cloud's cache is purged for a test's pages when it starts and while they change. See [Static & Full-Page Caching](#static--full-page-caching-blitz-cdns).

## Updating

1. **Back up the database** (`./craft db/backup`), and keep your current `composer.lock`. Going back to an earlier version means restoring both: the plugin's database updates can't be undone on their own. Visitors who first joined a test after that backup aren't in it, so some get the other version. If tested pages come [from Cloudflare](#serving-tested-pages-from-cloudflare), disconnect it and delete its rules there before you go back to 1.12.1 or older.
2. **Update the plugin**: from **Utilities → Updates**, or `composer require livehand/abtestcraft:^1.12.1` (the Plugin Store writes an exact version in `composer.json`, which `composer update` alone keeps).
3. **Run `./craft up`** in the same deploy (Craft Cloud and most deploy scripts already do). It applies the plugin's database updates and project config. When a version has database updates (1.12.0 does), Craft answers every front-end page and tracking request with a "503 Service Unavailable" until `./craft up` has run, and the control panel asks to finish the update, so run it straight after the code is in place: conversions sent in that window aren't counted.
4. **Restart long-running queue workers** (`./craft queue/listen`, or one run by Supervisor or systemd): they keep the old code in memory.
5. **Caches**: when an update changes the small script on every page, the plugin clears Blitz's cached pages once by itself. Other full-page caches and CDNs (Cloudflare, Varnish, nginx) keep serving pages with the old script until they expire: purge them after deploying.
6. **Form goals set to Thank You Page Redirect** (Advanced Mode), when updating from 1.9.0 or earlier: check the **Thank You Page URL** in the test's goal settings. It used to make no difference, as the goal counted when the form was sent. It now counts when the visitor reaches that page, so with another address (the form filled in `/thank-you`) nothing is counted. After five visitors in a row miss the thank-you page, the results page and the Tests list warn you. The results and the test's settings also show the last landing path.
7. **Change this page tests**, when updating from 1.11.0 or earlier: compare each variant with its page before you publish it. The update repairs most of what earlier versions got wrong with blocks. [CHANGELOG.md](CHANGELOG.md) lists what only you can decide.

Running tests keep running through an update: visitors keep their versions and nothing is reset. In 1.9.0, the cookie with a visitor's ID could expire before the one with their version: for the first weeks after the update, a few returning visitors get a new ID and are counted again, in the version they already had. Updating from 1.0.x or 1.1.0 rewrites every visitor's record, which takes a while on a big site: run `./craft up` from the command line rather than the browser. 1.0.x recorded only each visitor's last conversion, so after that update each goal's converted visitors come from 1.0.x's daily counts. A visitor who went back and forth between two goals (phone, email, phone) is counted more than once for them. The **Any goal** results are exact. Each version's notes are in [CHANGELOG.md](CHANGELOG.md).

## Quick Start

### 1. Create a Test

1. Open the page you want to test in the entry editor and choose **Create A/B test** from its action menu (**…**), or go to **ABTestCraft** in the control panel sidebar and click **New Test**
2. Enter a name and choose the original page
3. Choose where the variant comes from (see [Two Kinds of Test](#two-kinds-of-test)):
   - **Change this page** (the default): saving the test creates a draft of the page, the variant draft
   - **Use a different entry**: choose another entry
4. Configure your goals (what counts as a conversion)
5. Set your traffic split (default 50/50)

On a multi-site install, a test runs on one site: the one chosen in the site menu on the Tests page when you click **New Test** (or the site you're editing the entry on). The form says which. To test the same page on two sites, create a test on each; their results are separate.

A **Change this page** variant is a Craft draft, and a draft has a version on each of the page's sites. Only the test's site's version is tested, but fields another site shares with it (fields not translated per site, Craft's default, and Matrix fields whose entries are saved to every site or the site group) are the same field: saving one on that site changes the variant on the test's site too. The entry editor names those fields on the other sites. Publishing the variant applies the draft as Craft does, so it publishes every site's version, including edits made on another site. If that site has its own test on the page, this changes the original that test compares against. Edit the variant only on the test's site, or undo other sites' edits before publishing.

### 2. Make the Variant

For **Change this page**, click **Edit the draft** on the test's settings page and change what you want to test, such as a heading, an image or a block, with Live Preview as usual.

### 3. Start the Test

Click **Start test** when ready.

### 4. View Results

Results update in real-time as visitors convert. The plugin calculates:
- Conversion rates per variant: the share of visitors who completed the test's primary goal
- Statistical significance (Chi-squared test) and confidence level
- Relative improvement percentage
- The planned sample size, and how many more days until a result can be called
- A breakdown for every goal

See [How Results Are Calculated](#how-results-are-calculated).

## Two Kinds of Test

Visitors stay on the original page's address in both. Everything else (goals, traffic split, schedule, guardrail, results, sharing) works the same way.

### Change this page

The variant is a draft of the page: **A/B test variant: *test name*** in the page's drafts menu. Visitors in the variant group see the draft in place of the page.

- **Edit it like any draft.** Changes save automatically, and variant visitors see them right away. History records saves of the page draft. If you save just a Matrix card, add a note about it in History. For bigger changes, pause the test first. Until the draft has a change of its own, the test's settings and results say that both groups see the same page.
- **It stays in step with the page.** When someone saves the original page during the test, those changes also reach the variant, except in the parts the variant changed. A fixed typo or new opening hours on the original appear in the variant too. A part is a whole field, or a block in a Matrix field: if the variant edited a rich text field (CKEditor, with or without entries inside it), the page's later edits to that field don't reach the variant, and publishing the variant puts its version of the field on the page. Make those edits in the variant too.
- **It's protected while the test is on.** The variant draft can't be applied in the entry editor (Craft says why), and its Delete button is hidden, and its name and notes are kept. The entry editor shows a notice on the variant draft, on the original page, and on the page's other drafts.
- **Publish the winner with one click.** Choose **Variant wins, publish it** from the **End test** menu: the draft is applied to the page, with a revision note saying where it came from, so you can restore earlier content from a revision. Check the authors after reverting. Craft can leave the newer byline in place. Ending the test any other way leaves the variant as a regular draft, **Variant from A/B test “…” (ended)**, which the results page can still publish or delete. (A draft you swap for another before the test ends is named **(replaced)**.)
- **Check the address before publishing.** The results page warns when it finds a different slug or parent. You may see this even with a fixed address or when Craft keeps a later edit to the original. Check every language, set up any redirects and update links and Page Visits goals that use the old address. Craft applies these edits when you publish.
- **Your own drafts work too.** The test's settings can use an existing saved draft of the page instead of creating one.

Only the page itself is tested: its child pages are shown as usual to both groups.

A draft is its own element, so in templates `entry.id` is the draft's ID for variant visitors, as in Craft's own previews of drafts. Use `entry.canonicalId` where a template looks things up by the page's ID (for example, entries related to this page), and both groups see the same.

Drafts exist in every site of their page, and fields that aren't translatable are shared between sites, as with any Craft draft. Publishing the variant applies it to every site that shares that content. If the page gets another site during a test, because its section does for example, the variant starts there with what the page has on that site: its blocks, and whatever has been translated by then. Of the variant's own changes, those to fields the sites share are there too. The page has to get the site before the variant does: let Craft's queue finish before anyone goes on with the variant, and where a section lets each entry choose its sites, add the new one to the page first, and then to the variant. The other way round, publishing the variant can leave that site with two copies of the blocks that are kept per site. A variant that lacks one of its page's sites can't always be published on Craft before 5.10.13. On Craft 5.8.22 to 5.11.1, adding a site to a section can empty Content Block fields in every language, in drafts and on pages, with or without ABTestCraft. So update Craft before you add one.

**Editing the page during a test.** Changes to the page reach the variant draft as soon as the page is saved, except in the fields the draft changed itself: there the draft keeps its own version, as Craft does when it merges a draft. Craft's merge has a few limits with Matrix blocks (and other nested entries):
- **Their order.** Reordering the page's blocks reaches the draft only if the draft hasn't changed that field's blocks itself (from Craft 5.12.6; on earlier versions it never does). Otherwise publishing the variant puts them back in the draft's order, and a block added between others can come later in the draft than on the page. On sites with several languages, Craft 5.12.6 to 5.12.9 can put the cards inside a block back in their old order if, before saving that block, someone both moves a card and adds an entry inside another one. That can happen on any entry, with or without ABTestCraft. Craft 5.12.10 has it fixed. Before that, look at the order after saving, and move the card again if you need to.
- **Another entry type.** When someone gives the page another type during the test, the draft gets it too. It keeps what both types have: its fields, its own changes to them and the order of its blocks. What it had changed in fields that only the old type has can be gone with that type, as on the page itself. Once the page has the old type again (you revert it, say), the draft then has the page's content in them, though what it had changed in the blocks inside such a field is still there. The same goes for a block on the page. (Before Craft 5.4, though, such a field can be empty in the draft's version of that block.) (Before 5.12.8, Craft can empty fields in the page's other languages when its type is switched, whether it's tested or not.) If it's the draft that has another type than the page, it gets the page's later edits to its title and its blocks, but not those to other fields, and publishing the variant undoes them. A block that has another type in the draft than on the page doesn't get the page's later edits to its fields either. On some versions of Craft, 5.10.14 for example, a draft whose type was switched can't be published if its rich text (CKEditor) has an entry with blocks of its own. So choose the type before you make the variant, and test another type with **Use a different entry**. The results page warns before you publish a draft with another type.
- **A block added to the page during the test and then removed from the draft** stays removed from the draft, and publishing the variant removes it from the page.
- **A block removed from the page** is removed from the draft too, unless the draft edited it (blocks inside blocks too). On early versions of Craft 5, a block inside a block stays in the draft, and publishing the variant brings it back to the page, when the draft changed any of the blocks beside it.
- **A block the draft edited** gets the page's later edits to its other fields from Craft 5.6.2. On earlier versions it keeps what it had in its fields when the draft edited it, though its title and the blocks inside it still get the page's edits. A block added to the page during the test keeps the fields it was added with, too. On early versions of Craft 5, moving a block in the draft does the same to the field's other blocks. Publishing the variant can then put a block's older content back on the page, so update Craft before you test a page with blocks.
- **Neo's blocks.** Neo merges its own blocks, and ABTestCraft keeps the draft's where its editor left them. Two kinds of blocks that were removed from the draft come back to it, though: one that was added to the page during the test, with the page's next save at the latest, and one that the draft had changed before, if the page is reverted. Disable them in the draft instead. And a block that the draft has changed is in it twice if someone deletes it from the page and brings it back with a revert after Craft's garbage collection has run: delete the one you don't want before you publish the variant. Moving the page's blocks never changes their order in the draft, on any version of Craft, and publishing the variant puts them back in the draft's order. ABTestCraft doesn't look after a Neo field that's inside a Matrix block: a block that was removed from the draft there comes back once it's changed on the page. And if someone moves one of the page's blocks into another block, or out of one, while the page has a draft, Neo can mix up the two versions' places for it, with or without ABTestCraft. When either version's blocks are changed next, some can end up inside the wrong one, or Neo refuses to save or publish them (“Blocks of type … are not allowed as children of blocks of type …”). Drag the block back to where it belongs and save again. It's best to make such moves when no test runs on the page.
- **Reverting the page** to an earlier revision counts as a page save: the draft gets the page's content back, except where the draft has its own edits. A block the revert brings back to the page comes back to the draft too, unless the draft removed it itself: then publishing the variant would remove it from the page again. If several blocks that were deleted before the test come back at once, and the draft has changed one of that field's blocks, they can end up between others. Check their order before you publish the variant.

- **Editing an existing entry or address from a variant draft can change the original page immediately.** This applies to Matrix and Addresses fields shown as an element index, cards in those fields before Craft 5.5.1 and entries in CKEditor text before Craft 5.5.0. The notice names fields at risk, including those nested inside Matrix, Content Blocks, address layouts and CKEditor entries. On older Craft versions, a card nested inside a block may already have a separate draft copy, so the warning can be conservative. Choose **Use a different entry** to test changes to those items. Editing a separate related entry itself changes it everywhere it is used, even when the two versions have different entries. **Open in a new tab**, in a block's menu or slideout, does it on every version of Craft: from a draft, too, it opens the page's own block. Edit the variant's blocks where they are.
- **Check Enabled and the post and expiry dates before publishing.** Visitors can see the variant at the live original address even if its draft is disabled, expired or scheduled for later. Publishing applies those settings to the original and can take it offline. Dates affect all sites. Check each site’s Enabled setting too. The results page warns before publishing. If a new warning applies after you opened results, review it on the updated page before trying again.

The variant draft can stay open in the entry editor while someone edits the page. What you changed in it is kept, and what you didn't change follows the page.

When several people work on a tested page at the same moment, saving it, editing it or its variant and publishing the variant wait for each other, normally for less than a second. If one save takes many seconds, the others can wait up to a minute. ABTestCraft may then ask you to publish again in a moment, and Craft may refuse a save with "Could not acquire a lock to save the element." What you typed is in your draft of the page, so save it again. A form of the page that was open before the variant was published still has the page's old title, slug and dates, and saving it puts those back, as Craft does when two people edit any entry. A block's slideout does that with the block's title and status. Reload the page before editing it.

For bigger changes to the page, end the test first, or make the same change in the variant draft.

Uninstalling ABTestCraft leaves variant drafts as regular drafts. It deletes every test and its results, and leaves `config/abtestcraft.php` where it is. To stop tests but keep them, switch the plugin off in **Settings → Plugins** instead. While it's off, don't edit the variants' drafts: before Craft 5.10, blocks inside a block that a draft has changed can then be deleted, or replace the page's. The same goes for going back to ABTestCraft 1.11.0 or older. If tested pages come [from Cloudflare](#serving-tested-pages-from-cloudflare), disconnect it and delete its rules there before you uninstall ABTestCraft or switch it off.

### Use a different entry

The variant is another entry, usually a disabled copy of the page, rendered with its own template at the original page's address. Use this for a different template or section, or a page built separately. Its own URL gets `noindex` and a canonical link to the original while the test runs (replacing the robots and canonical tags and headers from SEO plugins such as SEOmatic), and child pages of the original, at every level, follow the visitor's version. With SEOmatic, the variant entry is also left out of its sitemaps while the test runs or is paused, and while its winner is shown.

At the original's address the variant takes the original page's place: in templates, `entry.url`, `entry.children`, `entry.parent`, `entry.level`, its siblings and `entry.localized` (a language switcher) are the original page's, and stay element queries, so `entry.children.limit(5)` works as usual. Everything else is the variant entry's own, including `entry.slug`, `entry.section`, `entry.type`, its status and dates, and `entry.supportedSites`: a template that picks navigation or includes by slug, or lists the sites from `supportedSites`, sees the variant's.

Read the page from `entry` in its template. On a Single, the variable named after its section (`homepage`, with Craft's `preloadSingles`) is the variant too, but a page fetched by the template itself (`craft.entries.section('homepage').one()`) is always the original.

A variant entry that's **enabled** is a page like any other: besides its own address, it's in your lists, search results, feeds, the JSON and GraphQL your templates or front end ask for, and Craft's own search. Keep it disabled, as a copy made for a test normally is.

`entry.id` is still the variant entry's. Where a template looks the page up by its ID, or records something against it, use `craft.abtestcraft.page(entry)`, which is the original page for variant visitors and the entry itself everywhere else:

```twig
{% set page = craft.abtestcraft.page(entry) %}
{# Previous and next in a section, which Craft finds by the entry's ID #}
{% set prev = page.getPrev({section: 'news'}) %}
{# Active navigation #}
<a href="{{ item.url }}"{{ item.id == page.id ? ' aria-current="page"' }}>
{# Related entries, and comment or rating forms posting the page's ID #}
{% set related = craft.entries.relatedTo(page).all() %}
<input type="hidden" name="entryId" value="{{ page.id }}">
```

On a child page, `entry.parent` is the visitor's variant, in the original's place (so `entry.parent.children` lists the original's child pages). `entry.ancestors` on a child page still lists the original page; use `entry.parent` (or `craft.abtestcraft.getParent(entry)`) for a breadcrumb that shows the variant. A **Use a different entry** test covers the pages below its page, so no other test can start on those while it runs (and it can't start while one of them is in a running test). **Change this page** tests cover only their own page, so pages below theirs can be tested at the same time. If a tested page is moved below a **Use a different entry** test's page while both run, both keep running, and the moved page and the pages below it show only their own test: end one of them to go back to a single test.

Whether a test changes the page or uses a different entry can't be changed once it has started.

## Several Variants (A/B/n)

A test can compare the original with up to three variants: three headlines, or a short, medium and long form. Each visitor still sees one version, chosen on the server, at the page's own address.

- **Setting it up**: choose **Number of variants** in the test's settings. For **Change this page** tests, each extra variant gets its own draft of the page when you save (named "A/B test variant B: …"); for **Use a different entry** tests, pick an entry for each. A test's variants are all the same kind.
- **Traffic split**: equal by default (34 / 33 / 33 with two variants, 25 each with three), or a custom share per version.
- **Fixed once started**: variants can be added or removed until the test starts. Adding one part-way would compare it on different days and visitors, so to try another idea, end the test and start a new one. You can still edit a variant's content while it runs. See [History and Notes](#history-and-notes).
- **More visitors**: each version needs its full planned sample, and the sample is larger with more variants (about 1.2 times as many visitors per version with two variants, 1.3 times with three), on top of there being more versions to fill.
- **Results**: every variant is compared with the original. The comparisons are corrected together (Holm–Bonferroni), so at 95% there's still at most about a 5% chance that any "winner" is a fluke. The variant with the highest conversion rate among those that beat the original wins, with a note when the runner-up is close; the original wins only when every variant is significantly worse.
- **Safety guardrail**: watches each variant separately. When one is clearly losing, it switches off just that variant: its visitors see the original from then on, its results are kept as they were, and the rest of the test carries on. When the last variant is switched off, the test pauses (or ends), as with one variant.
- **Ending**: **End test** opens a dialog: pick the winner (pre-selected when the results have called one), then publish it (drafts), show it to everyone, show it only to the test's group (targeted tests), or just record it. When a winning draft is published, the other variants' drafts are kept as regular drafts of the page.

Tests with one variant look and work exactly as before, and every test from before 1.8.0 is a one-variant test.

## Goal Types

**Count goals on** (in the test's goals) decides where phone and email clicks, file downloads, form entries and custom events count for visitors in the test:

- **Any page of the site** (the default): a visitor who sees the tested page, browses on and taps the phone number in another page's footer is counted. On a multi-site install, that's any page of the test's own site: a visitor who moves to another site (from `/` to `/fr/`, say) isn't counted there. This works on cached pages too: the small script on every page loads the click tracking for visitors in such a test.
- **Only the tested page**: only conversions on the tested page itself (and, for **Use a different entry** tests, its child pages and the variant entry's own page) count. Use this when the test is about something on that page, such as a bigger "Call now" button, and calls from elsewhere would blur the result.

Clicks inside an embedded frame from another site (a map, a booking widget, a video player) happen in that site's page, which ABTestCraft can't see, so they aren't counted. Clicks that open a link in a new tab (middle click, or Ctrl/Cmd-click) are.

Page-visit goals always count on the page you choose. The Craft Commerce goals (Purchases and Added to cart) always count on any page, since checkout is rarely the tested page. Tests created before 1.7.0 keep counting as they always did (clicks, downloads and custom events on the tested page; Easy-mode form entries as described below) until you choose an option; changing it on a running test only affects conversions from then on.

Choose a test's goals before it starts. A goal added to a running test counts only from then on, and visitors already in the test count as not having converted on it. The same goes for a goal whose settings, or **Count goals on**, you change. If the traffic split was changed too, one version can have more of those visitors, which makes it look worse than it is: the results page then says the result can't be trusted, no winner is called, and the safety guardrail doesn't act on that goal. A goal you switch off stops counting, but with **Any goal** as the primary goal the visitors who converted on it still count: the results say so, and nothing acts on them until you choose one goal. To measure something else, end the test and start a new one.

### Phone Click
Tracks clicks on `tel:` links.

### Email Click
Tracks clicks on `mailto:` links.

### Form Submission
Tracks form submissions with smart detection:
- **Easy (Smart) Mode**: Counts successful submissions of the Freeform or Formie forms you select (Freeform 5; Formie 3 and 4). Submissions are counted on the server when the form plugin accepts them, so AJAX and page-reload forms both work, and a redirect to a thank-you page doesn't matter. Failed validation, intermediate pages of multi-page forms, submissions the form plugin flags as spam, and unselected forms don't count.
  - Selected forms count where **Count goals on** says: on any page of the site, or only on the tested page. With **no forms selected**, any Freeform or Formie form counts, in the same places.
  - Tests from before 1.7.0 that haven't chosen an option: a selected form counts wherever it's submitted, and with no forms selected, any form counts only when it's submitted on the tested page.
- **Advanced Mode**: Configure CSS selectors for custom forms. Detected in the browser, where **Count goals on** says. Success is detected in one of three ways:
  - **Success Message Appears** (AJAX forms): counted when an element matching the selector is shown after the form is sent, whether it's added to the page, unhidden (`hidden`, `class` or `style`), faded in from fully transparent (by CSS or a script), or a fixed-position toast. A message that's in the page but fully transparent (`opacity: 0`, on it or on a container) isn't on show yet. The message has to appear within 60 seconds of sending. If an element matching the selector is already on show when the form is sent (the last try's message, say), it has to change to count.
  - **Thank You Page Redirect** (forms that load a new page): counted when the visitor reaches the thank-you page after sending the form, so a submission the server turns down (the form shown again with errors) or one the page's own script stops doesn't count. The thank-you page must be a page of your Craft site. If it's the form's own page with a query string (`/contact?sent=1`), those query parameters must be there too. Without one (`/contact`), a form shown again with errors counts as well: for a form that reloads its own page with a notice, send a [custom event](#custom-event) from the template when it shows the notice. A form that opens its answer in a new tab (`target="_blank"`) isn't counted this way: use **Any Submission** for it. For a form on another page than the tested one, a **Page Visit** goal for the thank-you page is the safer choice: a form sent in the first moments after its page opens, before the tracking script has loaded there, isn't seen.
  - **Any Submission**: counted when the form is sent, whether or not it succeeds.

Spam checks that Freeform runs later in the queue (such as AI-based spam checks) can't be taken into account, because the conversion is recorded when the form is submitted.

### File Download
Tracks downloads by file extension (PDF, DOC, XLS, ZIP, etc.). The extension has to be in the link's path: a link such as `/download?id=12`, which answers with a PDF, isn't seen as one. Use a Custom Event for those.

### Page Visit
Tracks visits to a specific URL. Match types: exact, starts with, contains. Only the path is compared, in any case: the host, query string and fragment are ignored. Craft's addresses with `index.php` (`/index.php?p=thank-you` or `/index.php/thank-you`, when `omitScriptNameInUrls` is off) are the same page as `/thank-you`, and so, for an exact match, is `/thank-you/`. For a test on a site under a path (`/fr/`), a goal can be the site's own path: `/thank-you` matches `/fr/thank-you`, and also the primary site's `/thank-you`. To count only the French page, enter `/fr/thank-you`.

Counted when a visitor who has seen the test reaches the page, on any page of the site, including after a redirect (such as a form's thank-you page). A small beacon script on every page reports the visit for visitors in a test (see [How page-visit goals are counted](#how-page-visit-goals-are-counted)). A click through to a page on **another** site counts too, when the goal is that page's full address (`https://partner.example/landing`, or the site's front page, `https://partner.example/`). Visits to your own pages never count for such a goal. A page is on your own site when its address has the domain of the test's site, or the one the visitor is on. Another of your Craft sites with its own domain (or subdomain) is another site here: clicks through to its page count, since the visitor's cookie doesn't reach it. A goal that's only a path (`/landing`) is a page on your own site, so links to other sites never match it. If the goal's page is below the tested page (`/brochure/thank-you`), nobody joins the test there: they haven't seen either version yet. If the goal matches the tested page itself, a visitor can join and convert on that first view.

### Purchases (Craft Commerce)
Counts visitors in the test who complete an order, anywhere in the store. As the primary goal, the test can be judged on revenue per visitor or on the purchase rate. See [Craft Commerce](#craft-commerce).

### Added to Cart (Craft Commerce)
Counts visitors in the test who add something to their cart. See [Craft Commerce](#craft-commerce).

### Custom Event
Track custom conversions via JavaScript:

```javascript
// In your template or JavaScript
window.ABTestCraft.trackConversion('newsletter_signup');
```

The name must match one entered in the test's Custom Event goal; other names aren't counted.

## Configuration

Configure global settings in **ABTestCraft > Settings**:

| Setting | Key in `config/abtestcraft.php` | Default | Description |
|---------|-----|---------|-------------|
| Cookie Duration | `cookieDuration` | 30 days | How long a visitor keeps their version after their last view of a tested page |
| Track Phone Clicks | `trackPhoneClicks` | On | Automatically track tel: links |
| Track Email Clicks | `trackEmailClicks` | On | Automatically track mailto: links |
| Track Form Submissions | `trackFormSubmissions` | On | Automatically track form submits |
| Track File Downloads | `trackFileDownloads` | On | Automatically track file downloads |
| Conversion Rate Limit | `conversionRateLimit` | 10/min | Max conversions per visitor per test per minute (the page-visit beacon has its own limit of about 240 page views per visitor per minute) |
| Conversion Counting | `conversionCountingMode` | Per Goal Type (`per_goal_type`) | How to count multiple conversions: the first conversion only (`first_only`), one per goal type, or every conversion (`unlimited`). Only the raw totals change, not the result |
| Significance Threshold | `significanceThreshold` | 95% (`0.95`) | How sure a result must be. A winner needs a little more: see [How Results Are Calculated](#how-results-are-calculated) |
| Minimum Test Duration | `minimumTestDays` | 7 days | Days a test must run before a winner is called |
| Minimum Detectable Effect | `minimumDetectableEffect` | 10% (`0.10`) | Smallest relative improvement to detect, from 5% (`0.05`) to 50% (`0.50`) |
| Send Significance Email | `sendSignificanceEmail` | On | Email when a test reaches significance |
| Weekly summary (on the Emails page) | `sendWeeklySummary` | Off | A Monday email about running tests. Switched on the Emails page; set in the file, the file wins (see [Emails](#emails)) |
| Notification Emails | `notificationEmails` | (empty) | Addresses that get every ABTestCraft email on every environment (can be an environment variable); more people are added on the Emails page |
| (no field) | `productionSite` | worked out | Whether this is the live site, for the Emails page's list. By default, worked out from dev mode and `CRAFT_ENVIRONMENT` |
| Enable dataLayer | `enableDataLayer` | Off | Push events to GA4/GTM |
| Exclude Bots | `excludeBots` | On | Known bots and crawlers see the control and aren't counted |
| Exclude Control Panel Users | `excludeControlPanelUsers` | On | People logged in with control panel access see the control and aren't counted |
| Require Consent | `requireConsent` | Off | Only include visitors who've given consent. Its options are `consentModeSignal`, `consentCookie` (`auto`, `cookiebot`, `cookieyes`, `complianz`, `onetrust`, `cookieconsent`, `custom` or `none`), `consentOneTrustGroup`, `consentCookieName` and `consentCookieValue` (see [Consent Mode](#consent-mode)) |
| Revenue Counts (Commerce) | `revenueCounts` | Products after discounts (`net`) | Or the order total (`total`); see [What counts as revenue](#what-counts-as-revenue) |
| Don't count orders with these statuses (Commerce) | `excludedOrderStatuses` | None | Order statuses (their UIDs, as a list or separated by commas) whose orders don't count, such as Cancelled |
| Keep tested pages ready | `versionCache` | Off | Send most visitors of a busy tested page one that's already made (see [Keeping Tested Pages Ready](#keeping-tested-pages-ready)) |
| (no field) | `versionCacheIgnore` | None | Cookies, URL parameters and request headers that none of your pages depend on (see [When a page could be ready but isn't](#when-a-page-could-be-ready-but-isnt)) |
| Cloudflare | (not in the file) | Not connected | Have Cloudflare send visitors their version of tested pages. You connect it for each environment (see [Serving Tested Pages from Cloudflare](#serving-tested-pages-from-cloudflare)) |

### Settings in `config/abtestcraft.php`

Any of these settings can be set in `config/abtestcraft.php` instead, using its key from the table above. A setting set there wins over the control panel. Its field on the settings page is greyed out and says it's set in the file, and saving the page leaves it alone. The file can use environment variables, and can differ per environment:

```php
<?php

use craft\helpers\App;

return [
    '*' => [
        'cookieDuration' => 60,
    ],
    'production' => [
        'notificationEmails' => App::env('ABTESTCRAFT_EMAILS'),
    ],
];
```

**When a value can't work, the default is used.** For the cookie duration, significance threshold, minimum detectable effect, conversion rate limit, minimum test duration, conversion counting, revenue counting and the consent settings, a value that's out of range or misspelt (`'cookieDuration' => 0`, `'significanceThreshold' => 95` instead of `0.95`) is replaced by the default rather than used. So is a setting set to an environment variable that isn't set on that server. The field says so, **Get help → Copy diagnostics** lists it, and a warning is logged. The same applies to a value in the project config that the settings page wouldn't accept (one edited by hand, say), until the settings are saved again.

**With `allowAdminChanges` off** (as on most production sites), the settings page opens read-only, as for any Craft plugin: change settings on a development environment and deploy the project config, or set them in `config/abtestcraft.php`. The **Emails** page (who gets ABTestCraft's emails and the weekly summary) isn't project config, so it can be changed on any environment.

Each test also has, on its settings page:

- **Primary Goal**: the goal its result is judged on. "Any goal" (the default) counts a visitor who completed any of the test's enabled goals.
- **Schedule**: optional start and end times (see [Scheduling](#scheduling)).
- **When a Winner Is Found**: email only (default), end the test, or end it and show the winner to everyone (see [Applying the Winner](#applying-the-winner)).
- **Safety Guardrail**: optional, off by default (see [Safety Guardrail](#safety-guardrail)).

## How Results Are Calculated

- **Per visitor.** A version's conversion rate is the share of its visitors who completed the primary goal at least once. Each visitor counts once, however many pages they view or times they convert, which is what the significance test assumes. Page views and raw conversion counts are shown alongside, but don't decide the result.
- **Primary goal.** With several goals, choose the one that matters most as the test's primary goal; the others are still reported in the goal breakdown. "Any goal" counts a visitor who completed any enabled goal.
- **No early calls.** A winner is only called once each version has reached the planned sample size (worked out from the control's conversion rate, the Minimum Detectable Effect and the Significance Threshold) **and** the test has run the Minimum Test Duration. Until then the confidence is shown as provisional, and no significance email is sent. Checking results repeatedly and stopping the first time they look significant is the most common way A/B tests produce false winners.
- **What a winner needs.** At a 95% threshold, two identical versions should get a winner in at most about 5% of tests, however often the results are looked at. So a winner needs a little more than the threshold the first time the test is judged, at its planned sample, and much more after that:

  | Threshold | At the planned sample | After it |
  |---|---|---|
  | 90% | 92% | 99.8% |
  | 95% | 96% | 99.9% |
  | 99% | 99.2% | 99.98% |

  - In simulations of 60,000 tests with identical versions at 95%, 4.2% had a winner by twice the planned sample and 4.9% by ten times. Asking for 95% at every look gave one in 16% and more than 25%.
  - A real difference the size of the Minimum Detectable Effect is found at the planned sample in about 75% of tests, in 87% by twice the sample and in 97% by three times. Judged on revenue per visitor it's fewer, about 60% at the planned sample, since order values vary so much. If there's no winner at the planned sample, only a clear difference makes one later, so ending the test there is usually the best choice.
  - A winner that was called stays called unless its confidence drops below 80%. The results page says when it was called and at what confidence, also after it has faded. The Tests list, the weekly summary and the email when a test ends say when it's less clear than it was.
  - Each goal is judged on its own. Change what a test is judged on (the primary goal, or rate against revenue), and the new goal gets its own first look. Change back, and the first one carries on where it was: it doesn't get a second first look.
  - Lowering the Minimum Detectable Effect after that first look makes the planned sample larger, but a winner still needs the higher confidence. Choose it before the test starts. Raising it during a test makes the sample smaller, and the first look may then come right away: doing that because a version is ahead makes a false winner much more likely.
  - A test that ended before updating to 1.10.0 keeps its verdict, at the threshold itself.
- **No significant difference** once the sample is reached means the change didn't make a measurable difference: either version is a reasonable choice. With several variants, one that did clearly worse than the original is named, even though none won. **No clear winner** means a result came close, past the threshold but short of what a winner needs.
- **Split check.** If visitors split noticeably differently from the traffic split (for example 60/40 on a 50/50 test), the results page warns you: a page cache, redirect or bot traffic is usually affecting one version, which makes the comparison unreliable. It warns only from 100 visitors and when the split is very unlikely to be chance (p < 0.001). If you change the split while the test runs, each day is checked against the split it had, without the day of the change. Once the guardrail switches a variant off, new visitors are split between the versions still in the test in proportion to their shares, and the check compares those versions.
- **When a result can't be relied on.** The results page, the Tests list, the dashboard widget, shared links and the emails say not to act on a result yet, and why, if
  - the split check fails;
  - a version had no conversions on a goal that the others' rate says it should have had at least 10 on (it doesn't have the tracked form, say);
  - with [tested pages from Cloudflare](#serving-tested-pages-from-cloudflare), a version may only win because some of its visitors weren't counted. Something can block the reports that count them, for one version only. Those of them who come back or reach a goal are found, and the others make the version look better than it is (or worse, if its clicks weren't reported either);
  - you changed the traffic split while the test ran, and comparing the visitors from before and after the change separately doesn't confirm the result. One version has more of the newest visitors after such a change. They have had less time to convert, and they can be different people from the first ones, who came on a weekend or from a campaign, say. That can make a version win that isn't better, or hide that one is. Let the test run on until the result is confirmed, or start a new one.

  In the last two cases, the result also has to be the same by the conversions alone: each one is compared with the traffic split there was when its visitor came. If visitors weren't counted, it has to be the same among those who were counted right away, too.

  **When a Winner Is Found** doesn't act on a result as long as it can't be relied on: you get an email instead, and can still end the test yourself. A scheduled end ends the test without recording a winner. Once a missing form or link is fixed, start a new test: the visitors from before still count as not having converted.
- **A handful of conversions.** With fewer than 5 conversions expected in a version, Fisher's exact test is used instead of the chi-squared test, which is far too sure of itself there.
- **Conversion Counting** (in the settings) only changes the raw conversion totals, not the result. Changing it while a test runs applies from then on: an order counted before the change that is later cancelled or restored can leave the test's raw total one off.
- **Changing the significance threshold, Minimum Detectable Effect or minimum test duration** applies to every test's results page, ended tests included. An ended test keeps the winner recorded when it ended, but its confidence and verdict are worked out again, so a test ended as a win can then show "No significant difference" beside its winner. Copy the results (or export them) before changing these if you need them as they were.
- **Small and empty numbers.**
  - A comparison needs at least 10 visitors in each version. Below that it shows no confidence.
  - A variant with no visitors yet shows no improvement, rather than −100%.
  - Until the original has a conversion, there's nothing to work out the planned sample from, and the test isn't judged: it says it's waiting for conversions. The exception is a goal the original can't or hardly ever reaches (a form only the variant has, say). Once the variants convert so well that the original should have had about 10 conversions too, having none is a result.
  - A Minimum Detectable Effect that would take the original's rate past 100% is planned as a rise to 99.99%.
- **The 95% range** beside each rate is a Wilson score interval. It stays sensible on small samples and at 0% or 100%: 0 of 500 visitors is "0% to 0.76%", not "0% to 0%".
- **The range on a change in revenue per visitor** (Fieller's method) leaves out 0% whenever the difference itself is clear, so a winner's range never includes a loss.
- **The headline confidence** is the winner's. An ended test shows the confidence and change of the variant recorded as its winner; when whoever ended it chose another winner than the numbers give, the results say both. Before there's a winner, it's the leading variant's: the one with the highest rate (or revenue per visitor) among those still in the test, or of them all once the guardrail has switched every variant off. It's rounded down to 0.1% and shown as at most 99.9%, so a result just short of what a winner needs never shows as reaching it.
- **Switched-off variants** leave the correction. With several variants, the confidence level is corrected for the variants still in the test, and so is the planned sample. When the guardrail switches one off, the rest are compared as if the test had one variant fewer.
- **Paused time doesn't count.** A paused test shows everyone the original and counts nothing. Its day count, the Minimum Test Duration and the time estimate count only the time it was running, so a pause doesn't let a test reach a verdict on fewer days of data. Resuming keeps the original start date. Time in the trash counts as paused.
- **Days follow the site's clock**, the time zone in **Settings → General**, even for someone whose account is set to another time zone. That covers the day count, the chart's days, the dates in "Ran 8 days, Dec 1 to Dec 9", and the weekly summary's Monday. A week the clocks change in is still 7 days, and so is a pause over a clock change. Exact times, such as in a test's history, show in your own time zone.

## Craft Commerce

With Craft Commerce 5 installed, tests get two more goals, **Purchases** and **Added to cart**, and a Commerce section in the plugin's settings. Without Commerce, none of this appears.

### What you can test

The tested page is an entry, as with every test: the home page, a landing page, a collection or category page built as an entry, or a content page. ABTestCraft measures what visitors to that page go on to buy anywhere in the store. A Commerce product page can't be the tested page yet.

### Purchases and Added to cart

- **Purchases** counts visitors who complete an order, on any page of the site and however long after they saw the tested page (while their visitor cookie lasts; see **Cookie Duration**). An order counts in every running test the visitor is in.
- **Added to cart** counts visitors who add something to their cart, when they add it. Increasing a quantity counts too. Reducing it or removing the item doesn’t undo the add. Repeated adds still count as one visitor. If your site keeps a wish list as a second Commerce cart, saving to it counts too. A cart completed later from somewhere else (a payment gateway, or the control panel) counts as a purchase, not as an add.
- A cart can link to one visitor at a time, so an order that a payment gateway completes later (in a webhook, without the visitor's cookie) is still credited to the right version.

### Judging a test on revenue

When **Purchases** is a test's primary goal, choose what it's judged on:

- **Revenue per visitor** (recommended): the revenue from a version's visitors divided by all of them, including the ones who bought nothing. It combines how many buy and how much they spend, so a variant that sells fewer but larger orders is judged fairly.
- **Purchase rate**: the share of visitors who bought, like any other goal. It needs fewer visitors, which can suit a small store.

Results show both either way. For revenue per visitor:

- Each visitor's spend counts up to the 99th percentile of buyers' spend, so one very large order can't decide the test. The results show the limit in the order currency. Only spending above the limit is left out, so several buyers can reach it without any reduction.
- Versions are compared with Welch's t-test, with the same confidence threshold, minimum duration and correction for several variants as other tests. If a few orders make the original’s revenue per visitor too uncertain to put an upper limit on the percentage change, you’ll see the observed change without a range.
- A verdict needs at least 50 buyers in each version as well as the planned sample. Revenue varies much more than conversions do, so expect a revenue test to need more visitors than a purchase-rate test (the new-test form's **How long will this take?** shows both, using the store's own order values from the last 90 days).

### What counts as revenue

- A test counts orders from the store of its site, in that store's currency. With two stores (a US and an EU site, say) and one landing page entry on both sites, create a test on each site: each counts its own store's orders in its own currency, and their results aren't added together. An order paid in one of the store's other payment currencies counts at its value in the store's currency. Don't move a site to another store while its test runs: the test would add up orders in two currencies.
- **Revenue counts** (in the settings): **products after discounts, without tax or shipping** (the default), or **the order total**. Tax and shipping depend on where the customer is, not on the page you're testing. Without tax means without tax included in prices too (VAT): a €120 product with 20% VAT included counts as €100. Free shipping leaves the products' revenue as it is. When Commerce removes tax included in prices (for a buyer abroad, or with a valid VAT ID), products count without it, the same as for any other buyer.
- Donations count as revenue (they're part of the order). Subscriptions don't, since they aren't orders.

### After checkout

- **Refunds** made in Commerce come off the order's revenue while its test runs (never more than the order's value). Commerce records a refund against the whole order, not against products or shipping, so with **products after discounts** a refund comes off in proportion: refunding a tenth of an order takes a tenth off its products' revenue, even when the refund was for shipping. A refund of what was paid beyond the order's value (an item taken off a paid order, or a payment taken twice) leaves its revenue as it is. The visitor still counts as a buyer. Refunds recorded outside Commerce aren't seen: one made only in the payment provider's dashboard never reaches Commerce (Stripe for Craft Commerce 5.2 records only refunds made in Craft), so the order stays fully paid there and in the results. Refund from the order in Craft's control panel, which also refunds the payment at the provider.
- **Don't count orders with these statuses** (in the settings): an order that moves into one of these, say Cancelled, stops counting, both as revenue and as a purchase, and counts again if it moves out. Changing the list applies to orders already in running and paused tests, as if they had just moved into their status; ended tests keep their results. The recheck runs in Craft's queue, and a change in `config/abtestcraft.php` is noticed within a minute.
- **Orders edited in the control panel** after they're completed count at their new value.
- **Deleting an order** doesn't take it out of the results, and a deleted order's later changes aren't seen, even once it's restored. To stop an order counting, give it one of the statuses above (such as Cancelled) instead.
- Once a test ends, its results are final: later refunds and order changes don't alter them. If your store sees many returns (a 30-day return window, say), keep a revenue test running that much longer before ending it, so its refunds are counted. Changing **Revenue counts** in the settings does recalculate them.

### Orders that staff finish, split or bring in

- **A customer's cart finished by staff** in the control panel, or by a payment provider's webhook, counts on the day it's completed if the cart is linked to the visitor. ABTestCraft makes that link when the visitor changes the cart while in a running test that counts purchases for the store. At completion, the order counts for each qualifying test the visitor is in, even if they joined another one after the last cart change.
- **A cart link sent by email and opened on another device** normally keeps the visitor who filled the cart. If the second device is in any running test that counts purchases for this store, it can take over the cart link. The purchase then counts for that device’s qualifying tests, even if the devices are in different tests.
- **An order split in two:** the original order counts, at its new value. The new order has no visitor, so it isn't counted.
- **Phone orders and imports** made in the control panel or by code have no visitor either, and aren't counted.

### Orders that aren't counted

- Orders paid with Commerce's **Dummy** gateway, which is only for testing.
- Orders from people logged in with control panel access (with **Exclude Control Panel Users** on), and from bots.
- Orders after the visitor's cookie has expired, or on another device or browser than the one that saw the test. (A cart they filled while in the test and pay for within 90 days still counts.)
- Checkouts on another domain or a headless front end that doesn't send the visitor's cookie.
- Orders from visitors of a variant the safety guardrail has switched off, after it did.

Other test purchases, such as card payments in a gateway's test mode, look like real orders. Don't make test purchases on the live site while a test is running.

### Cached product pages

Pages that aren't under test stay cached. For **Added to cart** to count from a cached product page, its add-to-cart form needs a CSRF token that isn't cached with the page:

- **Blitz**: use `{{ craft.blitz.csrfInput() }}` in the form.
- **Craft Cloud**: use `{{ csrfInput({ async: true }) }}` (or turn on Craft's `asyncCsrfInputs`). Cloud doesn't do this by itself, and a page with a regular `csrfInput()` isn't cached at the edge.

### Comparing revenue in GA4

ABTestCraft doesn't send a purchase event of its own, since your store's GA4 `purchase` event would be counted twice. With the dataLayer setting on, every impression also sends GA4's `experience_impression` event, so GA4 can split your existing purchase events by version (see [GA4/GTM Integration](#ga4gtm-integration)). As with conversions, GA4's numbers won't match ABTestCraft's exactly; decide tests on ABTestCraft's results.

### If Commerce is removed

Tests keep running and keep their revenue results, which come from ABTestCraft's own tables. Purchases and adds to cart stop being counted, and the test says so.

### Privacy

An order row links a test visitor to a Commerce order, and so to a customer. When a test ends, its order rows keep their amounts but lose the link to the order. A cart's link to its visitor is deleted when the order completes, after 90 days if it never does, and when the visitor withdraws consent (with consent mode on, carts are only linked to visitors who've given it).

## Results by Group

Below the main results, the **Breakdown** shows each version's conversion rate on the primary goal for groups of visitors:

- **Device**: Mobile (phones) or Desktop (computers and tablets). Tablets count as desktop: most iPads identify themselves as a Mac, so they can't be told apart reliably on the server.
- **New vs returning**: new on their first visit to the site (for 30 minutes after their first page view), returning after that. A small first-party cookie (`_abtestcraft_first`, the time of the first visit, no ID) is set on every page, following consent mode like the plugin's other cookies. Safari keeps cookies set by scripts for 7 days, so there "returning" means "visited in the last 7 days".
- **Campaign** and **Source**: the `utm_campaign` and `utm_source` tags on the link the visitor arrived by, lower-cased. Only visitors who land on the tested page from a tagged link have one. These tabs only appear when some visitors had the tag, and list the 10 groups with most visitors, then "Everything else".

A visitor's groups are recorded once, when they're first assigned, and their later conversions are credited to those groups: a visitor who lands from a campaign on a phone and converts a week later on a laptop counts as "mobile, that campaign". Each table ends with an **All visitors** row.

With several groups, one will often look like a winner by chance, so:

- Each variant is compared in a group once it and the original both reach the planned sample size for the group's own conversion rate. This is the same calculation the whole test uses, with 1,000 visitors when the original has no conversions in the group. Judged on revenue, each also needs 50 buyers there.
- A row says **Too few visitors to tell** until at least one variant has.
- Otherwise it says **Variant likely better** or **Variant likely worse** only when the difference holds after correcting for the number of groups compared (Holm–Bonferroni), and **No clear difference** when it doesn't.
- Groups never call a winner, and a group's verdict can come and go as visitors arrive: the higher confidence a test's winner needs after its planned sample isn't asked of groups. Decide on the whole test's result, or run a new test aimed at the group.
- If the traffic split was changed during the test, or the test's result is in doubt, the groups show their numbers, and the ones with enough visitors say **Not compared**. What makes the whole test's numbers misleading does the same in every group, and only the whole test's result allows for it.

The breakdown is also on the shared results link, in its PDF, and in the CSV export (`./craft abtestcraft/tests/export`). Tests that were already running when a site updated to 1.7.0 have groups from the update onwards, and say so.

## Who's in the Test

By default, everyone who visits the tested page is in the test. Switch on **Only some visitors** (in the test's settings) to limit it to visitors who match all of:

- **Devices**: mobile only or desktop only (tablets count as desktop: see [Results by Group](#results-by-group))
- **Visitors**: new or returning only
- **Campaigns** and **Sources**: one or more `utm_campaign` or `utm_source` values. A value matches exactly, ignoring case and spaces at either end (`Spring-Sale` matches `spring-sale`, not `spring-sale-2`). It's read from the address of the visit to the tested page itself, so a campaign link has to land on that page (a visitor who lands elsewhere and clicks through to it carries no campaign). With **Require Consent** on, a visitor joins only after accepting your cookie banner, and by their next page the tags are gone: have the banner reload the page when they accept, or most campaign visitors never join. A reload can clear a form the visitor has started. Ask before they start typing or save their input across the reload.

Visitors who don't match see the original page, get no test or visitor cookies and aren't counted. Conditions are checked when a visitor would be assigned; once in, a visitor keeps their version on later visits even if those don't match (for example, they came from the campaign, then came back directly), so nobody sees both versions and their later conversions still count. Changing who's in a running test only affects who joins from then on, and is recorded in the test's history.

The results page, the shared results link and the Tests list say who a targeted test was for, because a result for one group doesn't automatically hold for everyone. When the variant wins, **End test** offers **Variant wins, show it to everyone** and **Variant wins, show it only to** the test's visitors. Showing it only to the group means the page depends on the visitor, so it can't be cached while that's on. The group is checked on each visit, with no cookie: for a campaign or source, that means visits to the page by a link with that tag, so a visitor who comes back to the page directly sees the original. Publishing a draft always changes the page for everyone.

## Who's Counted

Only real visitors take part in tests. These see the control, get no cookies and aren't counted:

- **Bots**: search engine crawlers, link previews (Slack, Facebook, Bluesky, Mastodon and the like), uptime monitors, headless browsers and HTTP libraries such as curl. Bots don't keep cookies, so otherwise each request would count as a new visitor. Turn off with **Exclude Bots**.
- **Prefetches and prerenders**: a browser loading a tested page ahead of time, in case the visitor opens it (Chrome's speculation rules, `<link rel="prefetch">`, Firefox's link prefetching). The request gets a `410` with `Cache-Control: no-store`, which browsers drop, and the page is loaded normally if the visitor does open it. A goal page that's prerendered is only counted once the visitor actually sees it. Turbo and htmx, which fetch links on hover, are covered too (see [Turbo, htmx and single-page sites](#turbo-htmx-and-single-page-sites)).
- **Visitors the page turns away**: when a tested page's own template sends someone elsewhere or refuses them (`{% requireLogin %}`, `{% requirePermission %}`, `{% redirect %}`, `{% exit 404 %}`), they haven't seen it. They're counted when they do.
- **`HEAD` requests**: link checkers and monitors that only ask for the headers. A CDN or caching proxy may turn a `HEAD` request into a normal one before it reaches your site (nginx's cache does by default), and then it counts like a visit unless it's recognized as a bot, as most monitors and link checkers are.
- **Control panel users**: anyone logged in with control panel access (also while using **Log in as** to see the site as another user), so editors checking their own pages don't skew results. Turn off with **Exclude Control Panel Users**.
- **Previews**: Live Preview and shared preview links.

Visitors whose browser blocks cookies are counted too, but the plugin can't remember them: each page view gets a version at random and counts as a new visitor. Few browsers block first-party cookies, so this rarely moves results. A private window, or clearing cookies, also makes a returning visitor new.

Visitors with JavaScript turned off see their version and are counted, since that happens on the server. Click goals (phone, email, downloads, custom events) and Page Visits goals are counted by small scripts, so those visitors can't convert through them. Ad blockers don't get in the way: everything the plugin loads and sends comes from your own site, and uBlock Origin and AdGuard with their default lists, and the lists Brave Shields uses (EasyList, EasyPrivacy and Brave's own), block none of it (checked December 2026).

To see a variant on the real page while logged in, add `?abtestcraft=variant` (or `variant2`, `variant3` or `control`) to the tested page's URL. Those views are never counted. The parameter is ignored for visitors without control panel access, and a variant is shown only to someone Craft lets view its draft or entry.

## Scheduling

Give a test a start time, an end time, or both, on its settings page. A scheduled test starts by itself (clearing cached copies of its pages, as starting does) and ends by itself. At the end, a winner is recorded if one can be called by then, and shown to everyone if the test is set to.

Schedules are checked during normal site traffic, at most once a minute. The same check sends the weekly summary. Pages served from a cache without running Craft (Blitz's server rewrites, Craft Cloud's edge cache) don't run it. On quiet sites, run the check from cron every few minutes so tests start and end on time:

```bash
*/5 * * * * /path/to/project/craft abtestcraft/tests/run-scheduled
```

On Craft Cloud, add `abtestcraft/tests/run-scheduled` as a Scheduled Command on the environment's **Commands** screen, every 15 minutes (`*/15 * * * *`, Cloud's shortest interval).

The same check applies each running test's safety guardrail and "When a winner is found". During a page view it spends at most about 0.3 seconds on them and carries on from where it stopped the next minute, so with many running tests (or a large store) each test is looked at every few minutes rather than every minute. The cron command checks every test each time. A test's rules are also checked after a conversion, at most once a minute per test.

Tests due to end are ended before others are started, so a test can be scheduled to start at the moment another one on the same page ends. If a scheduled test can't start (for example, its page is already in another running test), its schedule is cleared and you're emailed why.

Times are in your own time zone (your account's, or the system's), as in Craft's other date fields. An end time is a moment, not a length: pausing the test doesn't move it, and paused time isn't counted towards the minimum duration.

An end time must still be ahead when you save it; to end a test now, use **End test** on its results page. A start time in the past starts the test at the next check. A start time that passes while the test is in the trash is cleared when you restore it, so a restored test doesn't start by itself. So is the end time of a test that comes back paused, or the next check would end it for good: give it a new one if it needs one.

Only one change is made to a test at a time. If two people (or one person and the scheduled check, the safety guardrail or "When a winner is found") change a test at the same moment, the first change is made and the second is checked against it: ending a test that has just ended, pausing a test that has just been paused, or starting a test that has just started on the same page as another says so and changes nothing. The check reads the test again before it acts, so what you save while it works out the results stays, and a test you've just given a later end time keeps running. A settings form opened before someone else saved the test isn't saved, so it can't undo their changes; reload it and make your changes again.

## Applying the Winner

When a test's variant wins, ABTestCraft can **show the variant to everyone** (or, for a test limited to some visitors, only to them: see [Who's in the Test](#whos-in-the-test)) on the original page's URL, with no cookies or tracking. Child pages follow, the variant's own URL keeps pointing search engines at the original (canonical), and the pages can be cached normally. Choose **Variant wins, show it to everyone** from the results page's **End test** menu (or **Show the variant to everyone** once the variant has won), use **Show the variant to everyone** on a completed test's results page, or set the test's **When a Winner Is Found** to do it automatically. **Stop showing the variant** puts the original back at any time. Blitz's and Craft Cloud's caches for the page are cleared (and purged, with a Blitz purger) whenever this changes. Any other CDN needs purging yourself, see [Static & Full-Page Caching](#static--full-page-caching-blitz-cdns).

The original entry still supplies anything that SEO plugins build from the page's own entry, such as its title and meta description. To make the change permanent, publish the variant (for **Change this page** tests, **Publish the variant** on the results page applies the draft to the page), or copy a variant entry's content into the original entry (and give it the variant's entry type or template, if it has its own), then stop showing the variant. To have the variant entry take the original's place instead, stop showing the variant first (while it's shown, the entry's own page is kept out of search engines), then switch off the original and give the variant entry its slug. If your template itself shows the variant differently (see [Twig Variables](#twig-variables)), that isn't part of what's published: a developer makes it the page's own design first. Another test can't run on a page while a winner is being shown there, and a winner can't be shown there while another test runs: a test that ends by itself then ends without showing its winner, and its email says why.

**If you turn the original back on while still showing a different entry as the winner**, clear Blitz and purge any other full-page cache for the winning entry's own URL. While the original was offline, the winner was an ordinary page at that URL. A web server serving Blitz files directly can keep sending the saved page without its `noindex` and canonical tags.

**Publish it or show it?**

- **Variant wins, publish it** (**Change this page** tests): the variant draft is applied to the page, so the page itself changes, as when an editor applies a draft. If someone's save of the page is under way, publishing waits for it to finish. You can restore earlier content from a revision. Check the byline afterwards.
- **Variant wins, show it to everyone**: the page itself is unchanged, and ABTestCraft shows the variant in its place on every view. **Stop showing the variant** on the results page undoes it at once, but anything built from the page's own entry (SEO titles, feeds, search) still has the original. Use it to roll a win out while you decide, or for **Use a different entry** tests, whose variant can't be published onto the page.

**When a Winner Is Found** can also just end the test, or (the default) only email you. Like the results page, it only acts once a winner can be called: the test has reached its planned sample size and minimum duration, and the result is significant and can be relied on (see [How Results Are Calculated](#how-results-are-calculated)).

## Sharing with Clients

People without a control panel account, such as a client or a manager, can see a test through a link. Create links in the **Share with clients** panel at the bottom of a test's results page:

- **Preview links** open the tested page's address showing the variant (the first variant in a multi-variant test), with a small bar to switch between the original and each variant. They work for a test in any status, so a client can approve a variant before the test starts (on a test that hasn't started, **Share a preview** in its settings opens the panel). Views through a preview link are never assigned, tracked or counted. The link shows the version on the original page itself; child pages don't follow it.
- **Results links** open a read-only copy of the results page: the verdict, conversion rates, confidence, charts, results by goal, the hypothesis, what the variant changes, and the learnings. It has no admin actions, and **Save as PDF** prints a clean copy.

Each link expires after 1, 7, 30 or 90 days, or never, and can be revoked at any time, which stops it working at once. The panel shows when each link was last opened. Links are long random tokens, sent with `noindex` and `Referrer-Policy: no-referrer` and never cached. A test's links stop working while it's in the trash and work again if it's restored; deleting it permanently deletes them. Creating and revoking links needs the **Share tests with clients** permission (with results access), and a preview link also needs permission to view the test's page and its variants (drafts included), since it shows them to anyone who has it.

A preview link opens your own page, so analytics or session-recording scripts on that page (Google Analytics, Hotjar and so on) can record its address, link included. Anyone who can see those reports could open the preview. Give preview links an expiry, and revoke them once the client has seen the variant.

Preview links work with Blitz whatever its query string setting: ABTestCraft tells Blitz not to serve a cached page for them. The one exception is a server rewrite that serves Blitz's cached files for URLs with any query string (only possible with **Query String Caching** set to cache them as the same page). Exclude URLs containing `abtestcraft-preview=` from that rule. A CDN that caches pages regardless of query strings needs the same exception.

## Dashboard Widget

Add **A/B Tests** from the dashboard's **New widget** menu to see running and paused tests: tests that have found a winner come first, then running tests, then paused ones. Each shows how much better or worse the variant is doing than the original (in color only once it's a real result), a one-line verdict, and how far the test is toward its planned sample, and links to its results. People who can manage tests also get a link to its settings and a **Pause** or **Resume** button (a test paused by the safety guardrail isn't resumed from here: check its results first). It's available to users who can view test results.

## History and Notes

Each test's results page has a **History** panel listing what happened to it and when, newest first:

- Created, started, paused, resumed and ended, with who did it, or that the schedule, the safety guardrail or the "When a winner is found" setting did
- Settings changes, with each value before and after (the pages, traffic split, goals, primary goal, schedule, winner rule, guardrail, name, hypothesis and description)
- Edits to the test's original or variant page while it's running or paused, linking to the page, whose revisions show what changed
- The winner shown to everyone or not, and moves to and from the trash

A draft save records an editing session. Saving only a nested Matrix card can change what visitors see without saving the parent draft or adding a History item. Add a note with the date and the change.

People who can manage tests can add a note to any item ("Paused while the booking system was down"), or add a note of their own, now or on an earlier date ("Newsletter promoting the exhibition went out"), and edit or delete notes later. History and notes stay in the control panel: they're not on results links shared with clients.

Tests created before 1.4.0 get the history their dates show (created, started, ended), marked as recorded before history was kept.

## Safety Guardrail

An optional per-test setting that pauses a test (or ends it with the original as the winner) if the variant is clearly doing much worse than the original, so a bad variant doesn't cost conversions for weeks. You choose the drop (25% by default), the goal (the primary goal by default), how sure it must be, and the minimum data before it can act.

On a test judged on revenue per visitor it watches the share of visitors who convert, not the revenue, so a variant with fewer but larger orders can set it off.

It's built to avoid false alarms. It only acts when **all** of these are true:

- the variant converts at least the chosen percentage worse than the original
- the drop is very unlikely to be chance: 99% confidence by default, on a sequential test that stays reliable however often it's checked (a naive "25% behind" rule fires constantly early in a test, when differences are mostly luck)
- each version has at least 250 visitors and the original at least 25 conversions (adjustable)

In simulations of 2,000 tests where both versions were identical and checked every 100 visitors up to 6,000 per version, it triggered in 7 at a 10% conversion rate and in 5 at 5%: about 1 test in 300. A naive "25% behind" rule triggered in more than a third of them.

**On lower-traffic sites, the guardrail often won't trigger until each version has a few thousand visitors.** Catching a 25% drop typically takes about 3,000 visitors per version when the original converts at 10%, and about 6,000 at 5%; only very large drops are caught sooner. A variant that gets a small share of the traffic takes longer, as it has fewer visitors to judge by. It's a safety net, not a substitute for checking your results. The results page shows whether it's waiting for data, watching, or has acted.

When it triggers, every visitor sees the original again, the test's data is kept, and you're emailed why. If you start a paused test again with the same settings, it pauses again unless the results change.

## Consent Mode

With **Require Consent** switched on, only visitors who've given consent take part. Everyone else sees the original page, gets no cookies and isn't counted. Visitors who withdraw consent are taken out of tests and lose ABTestCraft's cookies. That takes a "no": ABTestCraft's own record of one, or a banner cookie recording a choice without analytics (which also overrules an earlier "yes" from Consent Mode or `setConsent()`). A visitor with no record of a choice either way (Safari deletes cookies set by JavaScript, including ABTestCraft's consent cookie and most banners', after 7 days) keeps their cookies, and isn't counted until their banner sends their choice again. Consent comes from any of:

- **Google Consent Mode**, which most consent banners send. A visitor's choice (`update`) always counts. A `default` of "granted" counts only when the visitor hasn't chosen yet, and only when the page sets no default for a region: with `denied` for the EU and `granted` elsewhere, ABTestCraft can't tell where the visitor is, so it waits for their choice. ABTestCraft watches the `analytics_storage` signal by default (A/B testing measures behaviour, the "analytics" or "statistics" choice in most banners); you can choose `personalization_storage` or `functionality_storage` instead. Whether A/B testing counts as analytics or personalization is a legal call for each site.
- **A consent banner's own cookie**: Cookiebot, CookieYes, Complianz, OneTrust or CookieConsent (detected automatically), or a custom cookie name and value.
- **JavaScript**: call `ABTestCraft.setConsent(true)` (or `false`) when the visitor chooses.

Results then only reflect visitors who consented. Visitors join a test on their next view of a tested page after they consent, so a conversion on the page where someone first consents isn't counted.

**Forms after consent.** Visitors don't join on a form POST. For a redirect, ABTestCraft uses the referring page to identify the test. If the browser omits the referring path, a form that posts to its own page still identifies it. A form that posts to a separate action without a referring path can leave the answer unprotected, so the visitor can join and see a different version there.

A one-minute cookie keeps the visitor out on the next view of a page in that test. It also covers successful Freeform and Formie submissions that may redirect by script. If the form shows success inline or **Add to cart** leads to an untested cart page, the next ordinary view within that minute can be skipped, along with conversions before the visitor joins. The same view can be skipped if a form on another page posts to the tested page without a referring path and redirects elsewhere. Another tab can use up the cookie before the answer loads.

Changing these settings changes the small script on every page; saving them in the control panel refreshes the Blitz cache at once, and if you set them in `config/abtestcraft.php`, Blitz's cache is cleared and purged within a minute (see [Static & Full-Page Caching](#static--full-page-caching-blitz-cdns)). Purge any other CDN yourself.

### Cookies

ABTestCraft's cookies are all first-party, `SameSite=Lax`, and `Secure` on HTTPS. "Cookie Duration" is the setting (30 days by default). The first three are renewed each time the visitor sees a tested page while its test runs, so for them it runs from the visitor's last view of one, not their first: someone who comes back every week keeps their version for the whole test. If your privacy policy says how long cookies last, word it that way. With **Require Consent** on, none is set before consent, and withdrawing consent removes them all except the record of the choice: about half a second after Google Consent Mode or `ABTestCraft.setConsent(false)` says so, or, when only the banner's own cookie records it, on the visitor's next page view that reaches Craft. One exception is the short-lived form cookie. If the visitor withdraws before their first test assignment, that cookie can remain until the next page view that reaches Craft or the minute runs out. It contains no visitor ID. The other is `_abtestcraft_copy` on other pages than the one they were on. It isn't used any more, and goes when they open that page or after a week.

| Cookie | Holds | Lasts | Set |
|--------|-------|-------|-----|
| `_abtestcraft_vid` | A random visitor ID (no personal data) | Cookie Duration | When a visitor is first assigned to a test. `HttpOnly` |
| `_abtestcraft_{siteId}_{testHandle}` | The version the visitor sees, then a dot and a short code for the test, such as `variant.0a1b2c3d4e5f` | Cookie Duration | For each test the visitor is in. `HttpOnly` |
| `_abtestcraft_on` | `1` | Cookie Duration | With the first assignment, so the page-visit beacon knows whether to call in. Readable by JavaScript |
| `_abtestcraft_first` | The time of the visitor's first page view (no ID) | Cookie Duration | On every front-end page, for "New vs returning". Set by JavaScript |
| `_abtestcraft_consent` | `1` or `0`: the visitor's choice | Cookie Duration | With Require Consent on, when Google Consent Mode or `ABTestCraft.setConsent()` reports a choice. Kept when consent is withdrawn (as `0`), so the refusal is remembered. A `1` is removed when a banner's cookie later records a "no" |
| `_abtestcraft_form` | The ID of the test, or tests, the form's page is in | 1 minute | When a visitor who isn't in a test yet sends a form from one of its pages, so they don't join on the page that answers it. Before the first assignment it can outlast withdrawal by up to a minute. `HttpOnly` |
| `_abtestcraft_copy` | Which of Cloudflare's copies of the page is the visitor's version (no ID) | 7 days, or Cookie Duration if that's shorter | For a tested page's own address, if [Cloudflare is connected](#serving-tested-pages-from-cloudflare). `HttpOnly` |

Someone whose first page came from [Cloudflare](#serving-tested-pages-from-cloudflare) gets the first three from a script in that page. As soon as it has reported the view, your server's answer renews them, with `HttpOnly` where the table says so. Until then, the version also says when Cloudflare's copy of the page was made, such as `variant.0a1b2c3d4e5f.1798862400`.

**Opening two tabs at once.** Two requests can leave the browser before either receives its first visitor cookie. When Craft has already verified the same form cookie and the first-visit times match, ABTestCraft uses a five-second cache entry to give both requests the same random visitor ID. The cache key uses a hash of the host and form cookie. ABTestCraft neither creates nor stores the form cookie for this check. Withdrawing consent clears the pending match. Without those cookies or a working shared cache and lock, simultaneous first requests can count as separate visitors and a later submission can count for the version whose cookie arrived last. If two first visits overlap and one template redirects after the other tab has shown the test, the visitor and a conversion on that page can be missed. When possible, handle redirects before rendering the tested page.

## Emails

ABTestCraft emails go to:

- **The Emails page** (ABTestCraft → Emails), for people with the "Choose who gets ABTestCraft emails" permission: add any address, with or without an account (a client, an agency), and remove people. It's kept in the database, so it can be changed on a live site where admin changes are off. Anyone who can view results can add or remove themselves with **Email me** on the Tests list and results pages; they're emailed at their account's current address while their account is active and can view results.
- **Notification Emails** in the plugin's settings: addresses that get every email on every environment, set by a developer in project config. It can be an environment variable, such as `$ABTESTCRAFT_EMAILS`, to email different people on each environment.

Emails are plain text, sent with Craft's email settings (**Settings → Email**). An email decided during a page view goes into Craft's queue, so the visitor doesn't wait for the mail server: it's sent right after the page (on a server without PHP-FPM, sometimes only when someone next opens the control panel), or by your queue worker. From cron (`run-scheduled`) and queue workers it's sent at once. If `runQueueAutomatically` is off, run a queue worker, or these emails wait in the queue. **On Craft Cloud, set up a mail adapter** such as SMTP or an email service's own: Cloud has no mail service, so its default Sendmail doesn't work. When an email can't be delivered to anyone, ABTestCraft's pages say so (to admins and people who choose who gets emails) until one gets through.

Each address gets one copy. Links to the control panel (the results page, the Emails page) go only to addresses whose account can open ABTestCraft; others are told the results are in the site's control panel. Every email says why its recipient gets it, and people on the list get a link to stop (on the site's front end, so it works when the control panel is behind an IP allowlist; it asks first). If no one gets emails, nothing is sent, and the control panel warns you on ABTestCraft's pages.

**Development and staging sites don't email the list**, since it's copied with the database, unless it's switched on there on the Emails page. Addresses in the settings are emailed everywhere. A site counts as development or staging when dev mode is on, or `CRAFT_ENVIRONMENT` is set and doesn't start with production, prod, prd or live. If that's wrong, set it in `config/abtestcraft.php`:

```php
return [
    'productionSite' => true,
];
```

**Links in emails** use the site's address. Emails are often sent from the queue or cron, or after a visitor's page view, where the address isn't certain, so ABTestCraft uses the one an admin last saw in the control panel. If your site doesn't define `@web` (Craft takes it from each request otherwise), an admin should open the control panel once after installing: until then, links in an email sent after a visitor's page view take that request's address, which a visitor could fake. Defining `@web` in `config/general.php`, as Craft recommends, avoids this.

The weekly summary is switched on or off on the Emails page. `'sendWeeklySummary' => false` in `config/abtestcraft.php` wins over the switch, for example to keep a staging copy of the live database from sending it.

| Email | When |
|-------|------|
| A test has a winner | Once per test, when a winner can be called (switch off with **Send Significance Email**) |
| Winner applied | When **When a Winner Is Found** ends a test |
| A result to check | Once per test, when there's a winner by the numbers, but the results can't be relied on |
| Safety guardrail | When the guardrail pauses or ends a test |
| Variant switched off | When the guardrail switches off one variant of a test with several (the rest of the test carries on) |
| Scheduled start, end or failed start | When a schedule acts |
| Weekly summary | Monday mornings from 8am site time, when switched on (off by default). It goes out with the first check that Monday; if nothing runs the check all Monday (no traffic and no cron), that week's summary is skipped |

## Microsoft Clarity

If Microsoft Clarity is on the page, each visitor's session is tagged with their version as a custom tag named `abtestcraft_<test handle>` (for example `abtestcraft_homepageHero` = `variant`). Filter Clarity's recordings and heatmaps by that tag to compare how people use each version. Nothing to set up. This works however Clarity is added, including later through a tag manager or only once a visitor accepts your cookie banner.

## Twig Variables

Access A/B test information in your templates via `craft.abtestcraft`:

```twig
{# Check if there's an active test on this page #}
{% if craft.abtestcraft.hasActiveTest() %}
    {# Get current version: 'control', 'variant', or with several variants 'variant2', 'variant3' #}
    {% set variant = craft.abtestcraft.getActiveVariant() %}

    {# Its name: 'Original', 'Variant', or 'Variant A', 'Variant B'... #}
    {% set name = craft.abtestcraft.getActiveVariantLabel() %}

    {# Conditional content based on variant #}
    {% if craft.abtestcraft.isShowingVariant() %}
        {# Variant-specific content #}
    {% endif %}
{% endif %}

{# For cascade support - get parent accounting for variant #}
{% set parent = craft.abtestcraft.getParent(entry) %}

{# Get children accounting for variant borrowing #}
{% set children = craft.abtestcraft.getChildren(entry) %}

{# Check if current page is a cascaded child #}
{% if craft.abtestcraft.isCascaded() %}
    ...
{% endif %}

{# The page an entry stands for: the original page for visitors shown a variant entry, otherwise the entry #}
{% set page = craft.abtestcraft.page(entry) %}
```

While an ended test's winner is shown on the page, these answer as they did for that variant's visitors, so a template that shows the variant differently keeps doing so. Publishing the variant, or no longer showing it, ends that: publishing changes the page's content, not your templates. Make the variant's design the page's own before you publish. The results page says so when a template has used these functions. If your template sends the version to your analytics, `hasActiveTest()` and `getActiveVariant()` go on answering until you stop showing the winner, though nobody is being compared any more.

With [Sprig](https://plugins.craftcms.com/sprig), or any other request that renders only part of a page, there's no tested page to ask about: `getActiveVariant()` is empty when a component refreshes itself. Pass it in when the page renders, for example `{{ sprig('_components/offer', { version: craft.abtestcraft.getActiveVariant() }, { id: 'offer' }) }}`, and keep it when the component refreshes (with `s-val:version`, or a hidden input). Give each component an ID of its own, as here: without one, its page can't be kept ready for the next visitor (see [Keeping Tested Pages Ready](#keeping-tested-pages-ready)).

These never stop a page: if the plugin's database work fails, they answer as Craft would without the plugin (the entry's own parent and children), and the page is kept out of page caches.

## Permissions

The plugin registers four permissions:

- **Manage A/B tests** (`abtestcraft:manageTests`): Create, edit, start, pause, resume, complete, and delete tests, and save learnings
- **View test results** (`abtestcraft:viewResults`): View test statistics and results, and the dashboard widget (people who can manage tests can do this too)
  - **Share tests with clients** (`abtestcraft:shareTests`): Create and revoke preview and results links (a preview link also needs permission to view the test's page and variants)
  - **Choose who gets ABTestCraft emails** (`abtestcraft:manageEmails`): Add and remove people on the Emails page, and switch the weekly summary on or off

Users who aren't admins also need Craft's own **Access the control panel** and **Access ABTestCraft** permissions (the second is under the first). Without both, the plugin's permissions do nothing: its pages show "403 Forbidden", its actions are refused however they're sent, the dashboard widget isn't shown, and ABTestCraft's emails stop going to that person. The entry editor still shows its ABTestCraft notice on a tested page and on a variant, so anyone editing it knows visitors may see what they save, but without links to the test. Someone who can only view results sees the Results buttons but not Edit, New Test, Pause or End test. Only admins see the plugin's Settings, as Craft allows only admins to change plugin settings.

These permissions cover tests on every site: on a multi-site install there's no per-site version of them. Craft's own entry permissions decide which pages someone can test. Saving or starting a test, or serving its winner, needs permission to save (publish) the tested page on the test's site, since it puts the variant in front of visitors: being able to view a page, and so make drafts of it, isn't enough. When the variant is someone else's draft, showing it to visitors also needs permission to view and save other users' drafts in that section: starting the test, giving it a start time, showing its winner, or setting it to show a winner when one is found. The test's other settings can be saved without it. An entry used as a variant needs permission to view it, and to save it too if it isn't live (disabled, or not yet posted). Pausing, ending, deleting and viewing results don't check entries, so someone who can manage tests can pause or end any site's tests. When someone can't edit a test's page, its results page offers only pausing and ending (with a note saying why), and the test form says saving or starting it needs someone who can.

## GA4/GTM Integration

When enabled, the plugin pushes events to `window.dataLayer` (creating it if your tag manager hasn't yet):

### Events

| Event | When Fired | Parameters |
|-------|------------|------------|
| `abtestcraft_impression` | A visitor in the test sees the tested page | `abtestcraft_name`, `abtestcraft_variant`, `abtestcraft_variant_label`, `abtestcraft_test_name` |
| `abtestcraft_conversion` | A goal is reached | The same, plus `conversion_type` |
| `experience_impression` | With every impression (GA4's own event for A/B tests) | `exp_variant_string` |

- `abtestcraft_name`: the test's handle (`homeHero`).
- `abtestcraft_variant`: the version's key (`control`, `variant`, `variant2`, `variant3`).
- `abtestcraft_variant_label`: the version's name as the results page shows it (`Original`, `Variant`, or `Variant A`/`B`/`C` with several variants). Report on this one: `variant2` is Variant B.
- `abtestcraft_test_name`: the test's name. It's in the page source, so don't put anything in a test name you wouldn't want visitors to see.
- `conversion_type`: `phone`, `email`, `form`, `download`, `page` or `custom`.
- `exp_variant_string`: `ABTestCraft-<handle>-<version>`, e.g. `ABTestCraft-homeHero-VariantB`.

### GTM Setup

1. Create Data Layer Variables for `abtestcraft_name`, `abtestcraft_variant_label`, `conversion_type` and `exp_variant_string`
2. Create Custom Event triggers for `abtestcraft_conversion` and `experience_impression`
3. Give each trigger a GA4 Event tag of the same name. For `abtestcraft_conversion`, send `abtestcraft_name`, `abtestcraft_variant_label` and `conversion_type`. For `experience_impression`, send only `exp_variant_string`. Other variables can still hold values from a previous event.
4. Create event-scoped Custom Dimensions in GA4 for `abtestcraft_name`, `abtestcraft_variant_label` and `exp_variant_string`

`abtestcraft_conversion` is pushed once per page each time a goal is reached, even when ABTestCraft has already counted that visitor for it (clicking the phone number again on another page, or visiting the goal page again). For Formie forms that reload the page, this event fires after browser validation, before the server accepts the submission. A rejected submission can therefore appear in GA4 even when ABTestCraft correctly leaves it out. In GA4, compare the users who converted, not the event count.

GA4 counts visitors its own way and may not see visitors who decline cookies, so its numbers won't match ABTestCraft's exactly. Decide tests on ABTestCraft's results.

## API Endpoints

The paths below use Craft's default action trigger (`actions`). With your own `actionTrigger`, or Craft in a subfolder, use the site's action URL (`{{ actionUrl('abtestcraft/track/convert') }}` in Twig); the page script does this itself.

### Record Conversion

```
POST /actions/abtestcraft/track/convert
```

Parameters:
- `testHandle` (string, required): The test handle
- `conversionType` (string, required): phone, email, form, download, page, or custom
- `goalId` (positive integer, optional) is accepted for compatibility. The endpoint selects the current goal by test handle and conversion type.

When calling this endpoint directly, check the page scope and, for a custom goal, the event name in your own code first. Only the browser tracking script checks the page and custom event name before sending the request.

No CSRF token is required, so conversions keep working on cached pages. A conversion is only recorded for a visitor who was assigned a variant (identified by their first-party cookie), requests from bots and logged-in control panel users are ignored, and the endpoint is rate limited. Easy-mode form goals are counted on the server instead, so `form` reports for them are ignored.

### Record Page Visit

```
POST /actions/abtestcraft/track/page
```

Parameters:
- `url` (string, required): The page URL

Sent by the page-visit beacon. Records page-visit goals for the requesting visitor's running tests and returns `{"success": true, "events": [...]}`, where `events` holds the dataLayer events to push when the dataLayer is enabled. For running tests whose goals count on any page, it also returns `tests` (their tracking settings) and `script` (the tracking script's URL). Same CSRF and cookie rules as above; it's rate limited to about 240 page views per visitor per minute.

## Console Commands

```bash
# List all tests with their ID, status, handle and name
./craft abtestcraft/tests/list

# Show results for a test
./craft abtestcraft/tests/stats <testId or handle>

# Clear the cached stats for a test and recalculate them (--force skips the confirmation)
./craft abtestcraft/tests/recalculate-stats <testId or handle>

# Delete visitor assignment records older than 90 days from completed tests
# (--days=<n> changes the age, 1 or more; --force skips the confirmation)
./craft abtestcraft/tests/cleanup

# Print a test's results as CSV (only the CSV goes to standard output)
./craft abtestcraft/tests/export <testId or handle> > results.csv

# Run scheduled starts and ends, safety guardrails, "When a winner is found" and the weekly summary now
# (they also run during site traffic; run this from cron on quiet sites)
./craft abtestcraft/tests/run-scheduled

# Cloudflare: check whether it works, add its rules (with an API token), show them, or disconnect it
./craft abtestcraft/cloudflare/check
./craft abtestcraft/cloudflare/connect
./craft abtestcraft/cloudflare/rules
./craft abtestcraft/cloudflare/disconnect
```

Test IDs are shown by `abtestcraft/tests/list`. Before 1.0.2 the commands were `./craft abtestcraft/a-b-test-craft/<command>`; that form still works. Child-page (cascade) mappings don't need a command: they're rebuilt automatically when a test starts, when its pages change, when its winner is shown, and when entries under a tested page are moved or added.

## How It Works

1. **Visitor arrives**: Plugin checks if there's an active test for the requested URL
2. **Assignment**: Visitor is assigned to control or variant (persisted in cookie)
3. **Template swap**: If assigned to variant, the variant draft (or the variant entry, with its template) is rendered instead (or sent at once, if it's [ready](#keeping-tested-pages-ready))
4. **Tracking**: JavaScript tracks click goals (phone, email, downloads, custom events) on the tested page, and on other pages for tests whose goals count on any page; Easy-mode form goals are counted on the server when the form plugin accepts a submission, and page-visit goals by a small beacon on every page
5. **Statistics**: per-visitor conversion rates on the primary goal, with a chi-squared test once the planned sample and minimum duration are reached (see [How Results Are Calculated](#how-results-are-calculated))
6. **Notification**: Email sent when a test has a winner

### How page-visit goals are counted

When a visitor is assigned to a test, they also get a `_abtestcraft_on=1` cookie. It holds no data and is readable by JavaScript. Every front-end page includes a small beacon script that's identical for every visitor, so it's safe on cached pages. For visitors with that cookie, the beacon sends the page URL to `/actions/abtestcraft/track/page`, and the server records any page-visit goal it matches for the tests that visitor is in. That's one extra small request per page view, only for visitors who've been in a test. Pages are matched on their path; the query string is ignored. For the visitor's tests whose goals count on any page, the response also includes their tracking settings, and the beacon loads the tracking script (`/actions/abtestcraft/track/script`, versioned and cacheable) to count click goals on that page. The beacon also sets the first-visit cookie used for "new or returning".

### Turbo, htmx and single-page sites

With Hotwire Turbo Drive, and htmx's boosted links (`hx-boost`), a new page is shown without a full page load. ABTestCraft notices: each tested page counts its own visit and goals, and the last page's stop. A custom event a page's own script reports while the page arrives counts for that page.

**Links fetched on hover.** A tested page Turbo fetches on hover (or with `data-turbo-preload`) isn't counted until the visitor opens it, and opening it is then a full page load, so the visitor is assigned and counted once. Anything kept between pages with `data-turbo-permanent` (a playing video, say) starts again on that one click. Add `data-turbo-prefetch="false"` to a link to a tested page to avoid both. A link inside a Turbo Frame works as usual for visitors already in the test. For someone who isn't in it yet, hovering over the link and then clicking it opens the whole page.

**Not supported on tested pages:**

- htmx replacing only part of a page: `hx-boost` with `hx-target` or `hx-select`, or with the `morph` swap styles.
- Swup, Barba, or your own code that swaps pages.

With these, the server counts each fetch of a tested page as a view, also one fetched ahead of a click that never comes (Swup's preload plugin, Barba's prefetch). The page's click, form, custom event and Page Visit goals may not be counted, or may count for the page before it. Make links to tested pages, and from them to other tested pages, load normally (Swup's `data-no-swup` or Barba's `data-barba-prevent`, for example).

### Content Security Policy

ABTestCraft adds small inline scripts to your pages. If your site's policy allows scripts by nonce (`script-src 'nonce-…'` or `script-src-elem 'nonce-…'`), they get the same nonce as the page's own scripts, or the one in the policy Craft sends (as a header or a `<meta>` tag). A policy added later, by your web server or CDN, can't be seen from Craft: then at least one `<script>` in the page's own HTML needs its nonce. A policy that allows scripts by hash, or allows no inline scripts at all, blocks them: visitors are still counted, but not their clicks, page visits or custom events. It's the same if the policy doesn't let a page send anything to your own site: `connect-src` (or `default-src`, if there's no `connect-src`) needs `'self'`.

## Trial and Licensing

You can install ABTestCraft from the Plugin Store as a free trial and use every feature, including creating and running tests, so you can evaluate it on staging before buying. Craft shows a reminder in the control panel until you purchase a license.

A license is $99 per site, including a year of updates. Renewals are $99 a year.

When a newer version of ABTestCraft is out, the Tests page shows admins a note with a link to what's new and an **Update** button where the site allows updating from the control panel (or a renewal link, when your year of updates has ended). It can be hidden until the next version.

<a id="caching-each-version-of-a-tested-page"></a>

## Keeping Tested Pages Ready

While a test runs, its pages can't come from a full-page cache such as Blitz's (see [below](#static--full-page-caching-blitz-cdns)), so Craft makes them for every visitor. With **Keep tested pages ready** on (in **ABTestCraft > Settings**, or `versionCache` in `config/abtestcraft.php`), most visitors of a busy tested page get one that's already made. It works on any site, with or without Blitz, and there's nothing to set up. It's new, so it's off by default.

Visitors are assigned, counted and given their cookies exactly as before: results are the same with it on or off. Only the making of the page is left out. On our test sites the server takes about a third of the time it took with 1.11, and about half of what it takes without ABTestCraft: 20 to 29 ms, most of it for starting Craft. The longer a page takes to make, the more that saves.

**How a page gets ready.** Once two people got exactly the same page, a minute or more apart, ABTestCraft keeps it in Craft's cache for others like them: as it was sent, with whatever your site's modules do to a page at the very end (add a security policy, minify it). (It takes a few more people when the page's elements get new random IDs each time, as some templates and plugins make them. And if something failed while the page was made, by the errors in Craft's log, it takes ten minutes instead of one, and the page is made again every five: a picture that couldn't be made just then mustn't be missing for long.) So the more visitors a page has, the more of them get it ready: in our simulation about half with 300 visits a day, four in five with 1,000 and nearly all with 3,000, and fewer when something on the page is edited every few hours. With 20 visits a day hardly anyone does.

**Who gets it.** ABTestCraft notices what a page looks at to choose what it shows: a cookie of your site, the visitor's language, whether they're on a phone, the campaign they came from. Two visitors only share a page if they have the same of all these. And someone with anything new about them that could change a page gets theirs made first: another kind of device or browser, language, referrer, campaign, choice in the consent banner, or cookie of your site. If it's the same page, the next visitor like them gets the ready one. If it's another (a menu made for phones, say), that one is kept as well. A page that was only seen from one or two networks yet stays with their visitors, as your site could be showing it to nobody but your office. From the third on, it's for everyone. One visitor in a hundred still gets theirs made, to check that the ready page is right.

**No version is faster than another.** A page that loads sooner would seem to be the better one. So a visitor in the test only gets a ready page if they'd have got one in every version. While one version isn't ready, or can't be, the others are made for each visitor too.

**What's each visitor's own is put in as the page is sent:** Craft's CSRF token (`csrfInput()`), the nonces of a Content Security Policy, and the hidden values in Freeform's and Formie's forms. So forms on a ready page work as usual, also without JavaScript.

**A page is made again:**

- when something on it changes: an entry, asset, category, global set, product, price or form, the test or its goals, a template, a config file, a file that your templates or modules name (`svg('@webroot/icons/logo.svg')`), or anything else that was read from the database for it (so a page with a list of the most read articles is made again each time someone reads one);
- when any entry or draft is saved, if it has a list that any entry could be in (one without a section, the pages below it, `relatedTo`). While an editor is writing, that's every few seconds, so until they're done such a page is made for each visitor as before;
- when any entry, category or product is saved, if you use SEOmatic: it then updates a table that it reads for every page;
- after a deployment. If PHP is set not to look for changed files (`opcache.validate_timestamps=0`), it runs the old code until it's restarted or its cache is cleared, which deployments to such a server do last. Pages get ready again from then on;
- when an entry on the site goes live or expires, and at every full and half hour;
- earlier if the page says how long it's right (`{% expires in 5 minutes %}`, Craft 5.2 or later).

**These are made for each visitor, as before:**

- pages for people who are signed in, have something in their cart or session, or have just answered a form;
- pages for a visitor with a cookie, URL parameter or request header that could be their own ID, or with a parameter such as `?sort=price`. ABTestCraft knows those of analytics tools, ads, chat widgets, consent banners, hosts and CDNs, and they don't count, unless the page looks at one: then it's made for each visitor who has it. A header with the same value for several visitors doesn't count as an ID either, such as a secret that your CDN sends to your server;
- previews, share links, and the second and later pages of a paginated list;
- pages with a database query that your own code keeps for a while (`craft.query()...cache(300)`), for that long after something it reads changed: your site may still show the old rows then;
- visits at another address than the site's base URL (a second domain, or the name a CDN asks your server under);
- pages that do more than show something: they set a cookie, write to the database (a view counter), keep something in the session, ask another server, read another database, choose by chance (`random()`, `shuffle`), use the visitor's IP address or location (also if a plugin finds that out for them), or say that they're for one visitor (`Cache-Control: private`);
- all pages while a plugin lets only some people in: Patrol in maintenance mode, Sherlock with its list of IP addresses for the front end, or Knock Knock (the pages it protects);
- all pages in dev mode, on sites whose own code runs right before Craft shows a page (it listens to Craft's `TemplatesController`) or chooses the versions, and where PHP loads code before any request (`opcache.preload`).

**To see how it's doing**, open **Get help** (at the bottom of a test's results page, and in the settings). Under "Ready pages" it says which tested pages are ready, and why another one isn't. The settings page counts them. A ready page is sent with the header `X-ABTestCraft-Page: ready`, unless Craft's `sendPoweredByHeader` is off.

If anything about a ready page fails, the visitor gets the page made as usual, and the error is logged.

### When a page could be ready but isn't

**Get help** names what keeps a page from being ready. If none of your pages depend on it, list it as `versionCacheIgnore` in `config/abtestcraft.php`:

```php
return [
    'versionCache' => true,
    'versionCacheIgnore' => ['customer_id', 'ref_*', 'ip'],
];
```

- **A cookie, URL parameter or request header**, by its name (`*` stands for anything): what a visitor has in it no longer counts, even if a page looks at it. A page with that value in it still isn't given to others.
- **`ip`**: your site uses the visitor's IP address, but not for what a page shows (it logs it, for example).
- **`call`**: your pages ask another server for something that's the same for everyone. Don't list it if that server counts your visitors: a ready page doesn't ask it.

Give every [Sprig](https://plugins.craftcms.com/sprig) component on a tested page an ID: `{{ sprig('_components/news', {}, {id: 'latest-news'}) }}`. Without one, Sprig makes up a new one for each visitor, so no two of them get the same page and it's never ready.

### What ABTestCraft can't see

Some things change a page without anyone being told: a file your own code looks for (one that closes the site for maintenance, say), what another system or a trigger writes to the database, the tables behind a database view, the time of day. A ready page can show them as they were up to half an hour ago. If that's too long for a page, let it say how long it's right (`{% expires in 5 minutes %}`), or that it's for one visitor only (`{% header "Cache-Control: private" %}`). It's then made for each visitor, as before.

Sending a ready page doesn't run its templates. ABTestCraft notices a page that counts its views in the database, and makes that for each visitor. It can't see one that counts them in Craft's cache, in Redis, in a file or with a function of the database's own: those views would be missing. Let such a page say it's for one visitor only, too.

### Updating from 1.11

In 1.11, the same setting (**Cache each version of tested pages**) let Blitz keep the copies. Blitz isn't needed for it any more, and the update deletes those copies. If you added a rule for addresses with `__abtestcraft-` to your web server, you can remove it.

## Serving Tested Pages from Cloudflare

For sites behind Cloudflare, on any plan. Cloudflare can send visitors their version of a tested page from a location near them, without asking your server for it. It's new, and does nothing until you connect it.

**How it works.** Cloudflare keeps a copy of each version of a page that's [kept ready](#keeping-tested-pages-ready).

- **New visitors** get a version by chance, as always. Here it's Cloudflare that picks it, and sends that version's copy. Their browser then puts them in the test and reports that. So someone whose browser runs no scripts isn't counted, and can get another version the next time; most of those are bots. If a blocker only stops the report, they're counted as soon as your server sees them again: on the page itself, or when they reach a goal there (an order, a form or a page).
- **Visitors who come back** have a cookie for the page that says which copy is theirs. After a week, one view comes from your server again.

Everyone keeps their version. Views and conversions are counted as before: the small script on the page reports each view of a copy. The more visitors a page has, the more of them get a copy: Cloudflare has its own in each of its locations, and drops one that nobody there asked for in eleven minutes. The next visitor then gets the page from your server, and those after them the copy.

**To connect it**, for each domain at Cloudflare:

1. In **ABTestCraft > Settings**, under **Cloudflare**, follow the link to create an API token for the site's domain. It needs the permissions **Transform Rules: Edit**, **Cache Rules: Edit** and **Zone: Read**.
2. Paste it and select **Connect to Cloudflare**.

ABTestCraft adds four rules to the domain, after your own, which it doesn't change: two URL Rewrite Rules, a Cache Rule and a Request Header Transform Rule. The token isn't kept: you can delete it afterwards. Connecting also switches on **Keep tested pages ready**. Where settings can't be changed (as on most live sites), switch that on in your development environment and deploy it.

**When you test another page, connect again.** One of the rules has the list of your tested pages, as new visitors only get copies of those. The test's own page and the settings say when a page isn't on it. Until you've connected again, its new visitors get it from your server. Pages of drafts and paused tests are on the list too, so there's nothing to do when a test starts. (If your web server sends Blitz's cached pages without PHP, new visitors get such a page through PHP until then: a little later, but still from Blitz's cache.) After six months the list ends by itself unless it's renewed, and the settings page says so a month before.

**To never think of it again**, put the token in the site's environment as `ABTESTCRAFT_CLOUDFLARE_TOKEN` instead of pasting it. Give it access to this domain only, and don't delete it at Cloudflare. The settings page then connects with one press, and ABTestCraft renews the list by itself whenever it has to. If it can't, because the token has expired for example, the settings page says so. In a deployment, `./craft abtestcraft/cloudflare/connect` does the same as the button.

To add the rules by hand or with Terraform, see `./craft abtestcraft/cloudflare/rules` (`--json`), and then run the check. The two for visitors who come back are on the settings page too, and never change. If your domain isn't in a Cloudflare account of your own because your host takes care of it (Craft Cloud, for one), there's nowhere to add them.

**It's tested before any visitor gets a copy.** ABTestCraft opens each tested page through Cloudflare, and checks that the copies are kept, that versions aren't mixed up, and that a page for one visitor isn't kept. It does so every day, and at once when a visitor's browser reports another version than theirs. Until a page passes, and whenever it doesn't, visitors get it from your server as before. The settings page and `./craft abtestcraft/cloudflare/check` say what's wrong and what to change. Three things at Cloudflare to know about:

- **Your own cache rules** apply to the copies too. If one ignores the query string, put brackets around its expression and add `and not starts_with(http.request.uri.query, "__abtc=")`. Leave tested pages out of any rule that keeps pages whatever your site's `Cache-Control` header says.
- **Bot Fight Mode** can stop the check. Add an IP Access Rule that allows your server's IP address.
- With **Always Online** on, Cloudflare keeps each copy for one minute only.

**If your web server itself keeps people out or redirects them**, in its own configuration (nginx, `.htaccess`), do that at Cloudflare before you connect the site. Cloudflare sends a copy without asking your server, so a list of IP addresses there, or a redirect by language or country, doesn't work for the pages it has. Access, a WAF rule or a Redirect Rule does: they come before the copies. What Craft does itself (a template, a module or a plugin that redirects) can stay as it is. Nobody gets copies of a site with a password from your web server, or while Patrol, Sherlock or Knock Knock lets only some people in.

**These come from your server, as before:**

- pages for visitors who have a session, even an empty one: they're signed in, have a cart, or your site keeps something else there. Craft's own 404 page starts one too, so on a site with neither a favicon nor a 404 template, every visitor soon has one;
- pages for visitors who haven't agreed to cookies (with **Require Consent** on), and for those who come back with a browser that blocks the small script;
- addresses with a query string (`?page=2`) or with more than six parts;
- pages that Turbo or htmx load into the one that's open;
- pages that look at something about the visitor that can be different the next time: their language, whether they're on a phone, where they came from, or a cookie of your site. If it's only a cookie (has the banner been closed?), new visitors can still get a copy: they don't have it yet;
- pages with something of each visitor's own in their HTML: a form's security token (from Craft 5.1 on, the setting `asyncCsrfInputs` has a script load that), a form made with Freeform or Formie 4, or a nonce for a Content Security Policy;
- pages that aren't ready in every version yet, as no version may be faster than another.

**New visitors get a copy if, besides that:**

- the test is for all visitors, and **Require Consent** is off;
- its split is 50/50, 75/25, or the same share for three or four versions. Cloudflare can't share out others fairly;
- the page is the same for all of them in each version: people without cookies got it in three networks, on phones and on computers;
- their browser has no cookie of your site yet, not even an analytics tool's;
- they open the page's own address, also with what ads and newsletters add to it (`gclid`, `utm_source` and the like). If the page uses one of those (a hidden form field for the campaign, say), whoever comes with one gets the page from your server;
- the page's Content Security Policy, if it has one, allows inline scripts without a nonce, and lets the page send to your own site (see [Content Security Policy](#content-security-policy)). If your web server adds a policy later, select **Check now** in ABTestCraft's settings. By itself, ABTestCraft notices within ten minutes on a busy page, and later on a quiet one. New visitors aren't counted until then;
- visitors' browsers have reported each version of the page in the last two days. When those reports stop (a firewall can block them, for example), your server soon counts new visitors itself. If one version had many visitors until then, its results [may not be relied on](#how-results-are-calculated) for a while, and say so;
- they aren't a crawler. Those get the original page from your server.

**Get help** says for each tested page whether new visitors can get it from Cloudflare, whether those who come back can, and why not.

**When you change something**, Cloudflare isn't told. Visitors can get the page as it was for up to a minute after the change, or up to about ten if it's seldom opened, and nobody gets it twice. It's the same when you pause or end the test, or take the page offline. If something has to be gone at once, also select **Purge Everything** at Cloudflare (**Caching → Configuration**). Do that too when you switch on **Require Consent**: a copy from before it doesn't ask first. (Nobody is counted for one of those, and the cookies it sets are removed at once.)

**To disconnect it**, select **Disconnect** on the settings page. Within about ten minutes, every page comes from your server again. Then delete the rules at Cloudflare: their names start with "ABTestCraft". If another site in the same domain uses ABTestCraft too, only delete the rule that names this site, as that one needs the others. With a token in the site's environment, the settings page can do all of this, and so can `./craft abtestcraft/cloudflare/disconnect`. Rules that are left there do nothing for your visitors, but they add a parameter to the address of the pages on the list, so a page cache in front of PHP doesn't find those. Before you uninstall ABTestCraft, switch it off in **Settings → Plugins** or go back to 1.12.1 or older, disconnect and delete the rules too.

## Static & Full-Page Caching (Blitz, CDNs)

Variant assignment happens on the server when a page renders, so a page must not be served from a shared full-page cache while it's being tested. ABTestCraft handles this automatically:

- **All setups**: pages with a running test (the tested page, and for **Use a different entry** tests its child pages) are sent with `Cache-Control: private, no-cache` (or Craft's own `no-store`, when Craft has already sent that, for example on a page that sets a cookie), so CDNs and reverse proxies won't share one visitor's variant with everyone. A winner shown only to phones or only to computers is sent with `Vary: User-Agent, Sec-CH-UA-Mobile`.
- **Craft's `{% cache %}` tag**: blocks are stored by URL, and every version of a tested page has the original's URL. So on a page with a running test, ABTestCraft keeps them for each version separately, also those that are cached `globally`. They're made again when they would be on your other pages. In previews, and for a visitor who has just answered a form, they're rendered fresh. Other pages keep their caches.
- **Blitz**: detected automatically, no configuration needed. ABTestCraft tells Blitz not to cache tested pages (the tested page, its child pages for **Use a different entry** tests, and the variant entry's own URL while it carries the test's `noindex`/canonical tags). Whenever a running test is started or saved, it clears their existing Blitz cache, including query-string and paginated versions, and purges them through any configured purger such as Cloudflare. Blitz's cache generator is never assigned a variant or counted as an impression. Blitz is told as each request starts, before it looks for a cached copy, so tested pages don't pay for Blitz's bookkeeping on a page it won't keep (about a fifth of their time). ABTestCraft keeps the list of tested addresses in Craft's data cache and refreshes it whenever a test changes; a tested page that gets a new address is covered within 5 minutes, and is kept out of Blitz during its render meanwhile, as before.
- **Craft Cloud**: no configuration needed. Cloud's static cache keeps serving a page it cached before a test started, without the test ever running. So whenever a test is started, its pages change while it runs, or you start or stop showing a winner, ABTestCraft invalidates Craft's caches for the tested page, the variant entry and (for **Use a different entry** tests) the tested page's child pages, the same way saving those entries does, and Cloud drops its copies. This also clears Craft's `{% cache %}` blocks for them, and works for any other page cache that follows Craft's cache invalidation.

When the small script ABTestCraft adds to every page changes (after an update that changes it, or when consent settings change, including in `config/abtestcraft.php`), Blitz's whole cache is cleared and purged once, within a minute, so cached pages get the new script.

Only the pages under test skip the cache, and only while the test is running. Every other page stays cached as usual. When the test is paused or completed, its pages are cached again on the next visit.

With Craft Commerce, cached product pages need an uncached CSRF token for **Added to cart** to count (see [Cached product pages](#cached-product-pages)).

If your CDN ignores origin `Cache-Control` headers (for example, a Cloudflare "Cache Everything" rule), add a bypass rule for the tested URLs while the test runs. On CloudFront, the same goes for a cache policy with a **Minimum TTL** above 0: it keeps pages for that long even when they say `private` or `no-store`.

With nginx's own cache, switch `fastcgi_cache_lock` (or `proxy_cache_lock`) off for the tested URLs. With it on, visitors who ask for a page at the same moment wait for each other, so that one answer can be stored for all of them. A tested page is never stored, so on a busy page they only wait. It's off by default.

If a CDN or reverse proxy caches your pages and neither Blitz nor Craft Cloud purges it (no Blitz purger is set up for it, or you don't use Blitz), purge the page's URL from the CDN yourself when you start or resume a test on it, and when you start or stop showing a winner. Purge its addresses with a query string too (`?utm_source=…`, `?page=2`), which most CDNs keep as separate copies, and for a **Use a different entry** test the pages below it. Until then, the CDN keeps serving its cached copy: a page cached before the test started gets no visitors assigned, and the original page doesn't come back after you stop showing the variant. That goes for tests that start or end on schedule too: purge the page after the start time. With a Blitz purger (such as Cloudflare), ABTestCraft purges these pages automatically.

This matters most with a cache that serves an expired copy while it fetches a new one in the background (`stale-while-revalidate`, or nginx's `proxy_cache_background_update`). A page it cached before the test started is never replaced, since tested pages can't be stored, so every visitor keeps getting the old copy. Each background fetch carries a visitor's cookies, though, and reaches Craft: the test then counts people who never saw it, and its results mean nothing. If you purged late, end the test and start a new one.

Pages that were cached before you updated to 1.1.0 don't include the page-visit beacon yet. Refresh your Blitz cache (or purge your CDN) once after updating, so page-visit goals are counted on cached pages too.

## Several Servers

Tests work the same on a site that runs on several web servers with one database. Visitors don't need to stay on one server. A few things to set up, most of which Craft asks for anyway:

- **Cache:** let the servers share it (Redis, or Craft's database cache). Tests also work with a cache on each server, but then:
  - Clear Craft's data caches on all servers after you start or stop showing a winner: `{% cache %}` blocks on the other servers can keep the old version for up to a day.
  - Each server has [ready pages](#keeping-tested-pages-ready) of its own. When something changes on one server, the others notice it with their next visitor and make all their ready pages again. (Not what a page view itself writes to the database, such as a view counter: a list of the most read articles can be up to half an hour behind on the others.) If a script on your pages calls an address of your site's own with every view, and that writes to the database (a view counter, say), it's a change each time, and hardly any page stays ready. Let the servers share a cache then.
- **Locks:** keep Craft's default (the database), or use Redis. With a file lock on each server, two of them can start, end or change the same test at once.
- **Cron:** `abtestcraft/tests/run-scheduled` can run on one server or on all of them.
- **Clocks:** keep them in step (NTP), as Craft's own dates need. A difference of up to 10 seconds doesn't matter.
- **Deploys:** keep a server with new code out of rotation until `craft up` has run. Once the last server is updated, purge the CDN, including `/actions/abtestcraft/track/script`.
- **`config/abtestcraft.php`:** change it on all servers together.

## Data Retention & Backup

### Database Tables

The plugin creates the following tables that should be included in your backup strategy:

| Table | Purpose | Growth Rate |
|-------|---------|-------------|
| `abtestcraft_tests` | Test configurations | Low (manual creation) |
| `abtestcraft_goals` | Goal configurations | Low (tied to tests) |
| `abtestcraft_variants` | Each test's variants: entry or draft, traffic share, switched off by the guardrail | Low (up to three per test) |
| `abtestcraft_visitors` | Visitor assignments | Medium (one per unique visitor per test) |
| `abtestcraft_visitor_goals` | Which goal types each visitor has converted on (prevents double counting) | Medium (at most one per visitor per goal type per test, plus one for any goal) |
| `abtestcraft_daily_stats` | Aggregated statistics | Low (one row per day/variant/goal) |
| `abtestcraft_segment_stats` | Results by group (device, new or returning, campaign, source) | Low to medium (one row per day/variant/group/goal) |
| `abtestcraft_test_descendants` | Child pages of each tested page (cascade support) | Low (rebuilt automatically) |
| `abtestcraft_rate_limits` | Rate limiting cache | Self-cleaning (auto-purges old entries) |
| `abtestcraft_state` | Plugin state, such as when the weekly summary was last sent | Tiny |
| `abtestcraft_share_links` | Preview and results links shared with clients | Low (created by hand) |
| `abtestcraft_activity` | Each test's history and notes | Low (a few rows per test) |
| `abtestcraft_recipients` | Who gets ABTestCraft emails (the Emails page) | Tiny |
| `abtestcraft_orders` | Craft Commerce orders from visitors in a test: amounts, currency, status, refunds | Low to medium (one per test per order) |
| `abtestcraft_carts` | Which visitor started each Craft Commerce cart | Self-cleaning (deleted when the order completes, or after 90 days) |

### Data Retention

- **Visitor data**: Kept until you remove it. `./craft abtestcraft/tests/cleanup` deletes visitor assignment records from completed tests (older than 90 days by default). Results come from the aggregated daily statistics, so they don't change. Permanently deleting a test removes all of its visitor data and results. Running and paused tests keep every visitor, as each one's version and conversions are needed until the test ends.
- **What a visitor's record holds**: the random ID in their `_abtestcraft_vid` cookie, the test and version, when they joined, the first goal they converted on and when, whether they were on a phone or a computer, new or returning, and the `utm_campaign` and `utm_source` they came with. There's no name, IP address, page history or browser details. It can be linked to a person only through their cookie, or a Craft Commerce order while its test runs (see [Privacy](#privacy)).
- **One visitor's data**: ask them for the value of their `_abtestcraft_vid` cookie (browser developer tools show it), and look it up as `visitorId` in `abtestcraft_visitors`, `abtestcraft_visitor_goals`, `abtestcraft_orders` and `abtestcraft_carts`. Withdrawing consent removes their cookies, which are the only link to them; the anonymous records stay, so the results don't change.
- **Statistics**: Aggregated daily, raw impressions not stored
- **[Ready pages](#keeping-tested-pages-ready)**: In Craft's cache, without anything that's one visitor's own. To know that different people got the same page, ABTestCraft keeps hashes of the first ones' IP address and browser and of the IDs in their cookies (made with your site's security key) until the page is ready, or for a week at most.
- **Completed tests**: Remain in database for historical reference
- **Deleted pages and sites**: A test belongs to its original page and that page's site. If the page (or the site) is deleted, the test stays but can't show anything until the page is restored. Deleting the page or the site for good deletes the test and all its results with it; Craft does this by itself once a deleted entry or site has been in its trash longer than the `softDeleteDuration` setting (30 days by default). The Tests list says when a page a test needs is gone, also for an ended test, and that its results go with it. Export a test's results first (`./craft abtestcraft/tests/export <testId>`) if you'll want them.
- **Deleted tests**: **Delete test** (on a test's settings page) moves it to the **Trash** tab, where it stops running and its data is kept. If its winner is being shown to visitors, they go back to the original page: publish the variant first to keep it. From there you can **Restore** it (a test that was running comes back paused. A start time that passed meanwhile is cleared, and so is the end time of a test that comes back paused: see [Scheduling](#scheduling)) or **Delete permanently**, which removes the test and all its results and can't be undone.

### Archiving Old Data

For high-traffic sites, consider periodically:
1. Exporting completed test results (`./craft abtestcraft/tests/export <testId>`) to your analytics platform or records
2. Running `./craft abtestcraft/tests/cleanup` to remove old visitor records from completed tests (their results don't change), or deleting tests you no longer need (not one whose winner is still shown to visitors) and then deleting them permanently from the Trash tab
3. Monitoring the `abtestcraft_rate_limits` table size (auto-cleans but verify)

### Backup Recommendations

Include these tables in your database backups:
```sql
abtestcraft_tests
abtestcraft_goals
abtestcraft_variants
abtestcraft_visitors
abtestcraft_visitor_goals
abtestcraft_daily_stats
abtestcraft_segment_stats
abtestcraft_test_descendants
abtestcraft_state
abtestcraft_share_links
abtestcraft_activity
abtestcraft_recipients
abtestcraft_orders
abtestcraft_carts
```

The `abtestcraft_rate_limits` table is transient and doesn't need to be backed up.

**Restoring a backup** puts tests and results back as they were when it was made. Visitors who first came after the backup are unknown to the restored database. When they return they keep the version they saw (their test cookie names the test) and are counted as new, since their visits and conversions since the backup aren't in it. Visitors whose cookie dates from before 1.10.0 and who first came after the backup are assigned again, so some see the other version. Restoring a backup made before an update, with the updated code in place, needs `./craft up` again (see [Updating](#updating)). Emails waiting in Craft's queue at the backup are queued again, so one already sent since can be sent a second time.

## When Something Fails

ABTestCraft is built so that its own failures don't stop your site:

- **Pages always show.** If the plugin's database work fails while a page is shown (a lock wait timeout or deadlock on its tables, say, or a table lost in a partial restore), the visitor gets the page as it would be without the plugin. Databases wait a long time for a lock by default (Postgres without limit, MySQL 50 seconds for a row and a year for a table), so the plugin's own queries wait at most 2 seconds for one (or your own shorter `lock_timeout`, `innodb_lock_wait_timeout` or `lock_wait_timeout`), then the page shows without the plugin: the original version, with no tracking script. That copy is kept out of Blitz and CDN caches, so visitors get the test again as soon as the plugin works. The error goes in Craft's log and in Diagnostics. The 2 seconds are per query, not per page: a template that calls `craft.abtestcraft` several times (a navigation listing child pages with `getChildren()`, say) can wait 2 seconds for each. And a table lock (`LOCK TABLES`, an `ALTER TABLE`) can hold up Craft's own saves too, such as adding to a cart, since the plugin's tables reference Craft's: on a busy shop those requests fill the PHP workers, and every page slows down until the lock ends. Run migrations and backups that lock tables outside busy hours.
- **A MySQL or MariaDB table lock** on the plugin's tables (`LOCK TABLES`, an `ALTER TABLE` that copies the table, or a backup without `--single-transaction`) also holds up Craft's own saves of entries and orders until it's released, checkout included, because the database extends it to the tables they refer to. That's the database's doing, with or without the plugin: back up with `--single-transaction`, as Craft's own backups do.
- **Tracking requests fail quietly.** One that can't be recorded answers `{"success": false}` (with a `503` if it failed before anything could be counted), which visitors don't see.
- **Other work goes ahead without the plugin's part.** Checkouts, entry saves, draft applies, structure moves and form submissions aren't held up. The plugin's part runs in a savepoint inside their database transaction, so a failure in it can't undo their work. The order isn't counted (a purchase that couldn't be counted is counted on the order's next save). An item for the test's history, or a child page to map, is left to Craft's queue. The one exception is a deadlock on MySQL or MariaDB (and on MariaDB 11.6 or later, two changes of one row at the same moment): the database then rolls back the whole transaction, so the shopper's add to cart or the editor's save fails with an error and can simply be tried again; nothing is left half saved. While the plugin can't read its tables, its safeguard that a test's variant draft can't be deleted or applied doesn't apply.
- **The database or disk itself:** if the database can't be reached, or `storage` can't be written (a full disk), Craft shows its own error page, with or without the plugin.
- **The cache:** with a cache that keeps nothing, the once-a-minute check, the check after a conversion and the check queued after an order read when they last ran from the database (one small query). If the cache server is down, Craft itself fails on every page.
- **Craft's queue table locked:** a buyer in a test waits at checkout until the lock is released, because the plugin queues the test's rules check. Commerce's own order status emails wait the same way. The order is completed either way.
- **A mail server that doesn't answer:** emails decided during a page view are sent from the queue, so that visitor isn't held up.
- **No queue runner:** with `runQueueAutomatically` off and no worker or cron running `craft queue/run`, those emails wait until the queue runs, and so do the variants after the plugin was switched off (see below). Scheduled starts and ends still happen on time (at the next page view, or `craft abtestcraft/tests/run-scheduled`). Diagnostics shows how many ABTestCraft emails are waiting.
- **The plugin switched off** (in Settings → Plugins, or by a deploy's project config): tested pages show the original, with no cookies or tracking. The test isn't paused, so those days count towards its running time. While it's off, tested pages are sent without ABTestCraft's `Cache-Control` header, so a CDN may cache the original: purge the tested pages from your CDN after switching it back on. Blitz and Craft Cloud are cleared for you: every cached page, since pages cached while it was off have no tracking script. What was edited on the pages of **Change this page** tests in the meantime is brought into their variants by Craft's queue (at once when `run-scheduled` notices it). Both start on the first request that runs Craft after it's back on (a control panel visit, a page Blitz hasn't cached, or the scheduled check), so after a deploy that switches it back on, run `./craft abtestcraft/tests/run-scheduled` (or open the control panel); on a site whose pages all come from Blitz, the cached originals are served until then. Two ways of switching it off can't be seen afterwards for every page: Craft's `disabledPlugins` config setting, and a deploy without the plugin's files. ABTestCraft finds tested pages Blitz cached in the meantime, and then clears everything, but not other pages cached without its script, or `{% cache %}` blocks, when no tested page was cached. After either, clear Blitz's cache and Craft's data caches yourself, and save the tested pages that were edited in the meantime once more, so their variants get those changes. Switching it off isn't recorded in the test's history.

## Best Practices

### Test Duration
- Run tests for at least 7 days to account for weekly traffic patterns (the Minimum Test Duration setting enforces this)
- Wait until the results page calls a result before declaring a winner; until then the confidence is provisional
- Don't stop a test the first time it looks significant: early differences often disappear

### Traffic Requirements
Sample size needed depends on your baseline conversion rate and minimum detectable effect (at 95% confidence and 80% power, before the correction for repeated looks):
- 10% baseline, 20% MDE: ~3,800 visitors per variant
- 5% baseline, 10% MDE: ~31,000 visitors per variant
- 2% baseline, 10% MDE: ~81,000 visitors per variant

Low-traffic sites should use a larger Minimum Detectable Effect (20% to 50%, chosen before the test starts) and test bigger changes.

### Goals
- Track the metric that matters most to your business
- With several goals, set the test's Primary Goal to the one that matters most
- Enable one goal type per test for clearest results

## Support

- **Questions or problems:** [open an issue](https://github.com/livehanddotcom/abtestcraft/issues/new/choose) on GitHub (public), or email info@abtestcraft.com (private).
- **Get help** (at the bottom of every test's results page, and in the plugin's settings) shows where to ask, with **Copy diagnostics**: versions, related plugins, the plugin's settings, the test's setup and numbers, its recent history and the plugin's recent warnings and errors. Paste it into your issue or email so we can set up the same test and see the problem. It never includes visitor data, email addresses, license keys or passwords. Keep **Hide test names, site names, addresses and URLs** ticked for GitHub.
- **Logs:** the plugin writes its own log to `storage/logs/abtestcraft-YYYY-MM-DD.log` (or to stdout where Craft streams its logs, as on Craft Cloud), and keeps its last 50 warnings and errors for the diagnostics.

## License

This plugin is licensed under the [Craft License](https://craftcms.github.io/license/).
