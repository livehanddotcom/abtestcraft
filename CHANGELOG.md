# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

No database changes. Cloudflare is only used once you connect it. The small script that ABTestCraft adds to every page is new, so ABTestCraft clears Blitz's cached pages once by itself. Purge other full-page caches and CDNs after updating.

### Added
- **Tested pages from Cloudflare.** For sites behind Cloudflare, on any plan. Cloudflare can send visitors their version of a tested page from a location near them, without asking your server for it: new visitors their first page, and those who come back the next ones. You connect it on the settings page, with an API token that ABTestCraft uses for that and doesn't keep. If you put the token in the site's environment instead, ABTestCraft also keeps its rules up to date by itself when you test other pages. It adds four rules to your domain, switches on **Keep tested pages ready**, and checks that everything works. Everyone keeps their version, and views and conversions are counted as before. Someone who gets their first page this way is counted by their browser instead of your server. If those reports stop for a version, your server counts everyone again, and the results say so if they can't be relied on. Each page is tested through Cloudflare before any visitor gets a copy, and every day after that. If something's wrong, visitors get the page from your server, and the settings page says what to change. Some pages still always come from your server, such as those with a Freeform or Formie 4 form: **Get help** names them, with the reason. See [Serving Tested Pages from Cloudflare](https://github.com/livehanddotcom/abtestcraft/blob/main/README.md#serving-tested-pages-from-cloudflare).
- The commands `abtestcraft/cloudflare/check`, `connect`, `rules` and `disconnect`, for the same from the command line or in a deployment.
- **Get help** says which tested pages visitors can get from Cloudflare, and why not another.

### Fixed
- **Keep tested pages ready** now works on sites behind a Cloudflare Tunnel or another proxy or CDN that adds an ID or a secret of its own to every request, and on sites whose config tells Craft which header has the visitor's IP address (`ipHeaders` or `trustedHosts`, as many sites behind Cloudflare or a load balancer do). There, tested pages were made for every visitor, as if the setting were off.
- Visitors with the cookies of more tools get ready pages: Cloudflare's Zaraz, the cookie banners of HubSpot, Matomo, Civic, Cookie Information and most others, Adobe's Web SDK, Lucky Orange, Mouseflow, Piwik PRO, Siteimprove, Qualtrics, Clearbit, Qualified, Brevo, ActiveCampaign, Unbounce and WhatConverts, for example. So do visitors who follow the links of more newsletters and ads, which have an ID for each person or click: those of ActiveCampaign, Drip, Kit, beehiiv, Emarsys, Salesforce, Eloqua, SharpSpring, Nextdoor and Quora, for example. They all got the right page, but Craft made it for each of them.
- With **Keep tested pages ready** on, a page that an installed package makes for the visitor's location is always made for each visitor. Visitors from elsewhere could get the same page if the package found their IP address in a way that ABTestCraft didn't notice: in a list of headers by itself, in a header that its settings name, with Craft's `getRemoteIP()`, or before ABTestCraft's turn. In a shop, that could happen with any plugin that looks up the location, on pages that show the cart. It could also happen after an update of the package, on hosts where every file has the same date, after a change that Composer doesn't know of, such as a patch, or while PHP still ran the package's old code after a deployment.
- After you change the traffic split of a running test, its results can no longer name a wrong winner because of that, or say there's no difference when there is one. One version has more of the newest visitors then. Some of those haven't converted yet (people who come back for it a few days later, for example), and the first ones can have been different people: a launch, a campaign, a weekend. So one version looked better or worse than it was. A test of two versions that do equally well could get a winner, and a variant that does better could end up with "No significant difference". Now the result also has to be the same when the visitors from before and after the change are compared separately. Otherwise the results say so, and **When a winner is found** and the guardrail wait. The Breakdown by group shows such a test's numbers, but no longer says which version is likely better in a group. This was so in every version of ABTestCraft. If you've changed the split of a test, look at its results after updating, even if it has ended.
- When you change the traffic split of a running test, the results still say so if visitors weren't split as configured before. Only the days after the change were checked. So a result you couldn't rely on, because a page cache had kept visitors from one version for example, could get a winner just because the split was changed.

## [1.12.1] - 2026-12-30

No database changes and no new settings.

### Fixed
- **Keep tested pages ready** sends a ready page to far more visitors. On a site with ABTestCraft from the Plugin Store or Composer, 1.12.0 only sent one to visitors whose browsers say exactly the same about themselves, down to their version, even if nothing on the page depends on that. Everyone else got the right page, but Craft had to make it for them. On two of our test sites, about four times as many visitors get a ready page now. **Get help** no longer says that such a page can look at everything about its visitors.
- On Craft 5.12.9 and later, tested pages with certain lists stay ready while someone works on other entries: lists of entries that have something in a field (`.topics(':notempty:')`), and those that show each entry of several sites once (`.unique()`). They were made again whenever anything was saved, even a draft. Nobody saw an old page.

## [1.12.0] - 2026-12-30

This version has a small database update: it drops two indexes that nothing used, so new visitors are written faster. Run `./craft up` right after updating. The new setting is off by default.

### Added
- **Keep tested pages ready**: most visitors of a busy tested page can get one that's already made. While a test runs, its pages can't come from a page cache, so Craft made them for every visitor. Now ABTestCraft keeps a page in Craft's cache once two visitors got exactly the same one, for each version, and sends it to others like them. It notices what a page looks at to choose what it shows (a cookie, the language, whether it's a phone), and visitors only share one if they have the same of all these. On our test sites the server takes about a third of the time for it that 1.11 took, and about half of what Craft takes without ABTestCraft. It works on every site, with or without Blitz, also with forms (Freeform, Formie and your own) and in shops, and there's nothing to set up. Visitors are assigned and counted as before, and what's their own on the page, such as a form's security token, is put in as it's sent. When something on the page changes, it's made again. A page that isn't the same for everyone is made for each visitor, as before. No version is sent ready before the others are, as one that loads faster would seem to be the better one. The switch is in **ABTestCraft > Settings** (`versionCache` in `config/abtestcraft.php`). See [Keeping Tested Pages Ready](https://github.com/livehanddotcom/abtestcraft/blob/main/README.md#keeping-tested-pages-ready).
- **Get help** says which tested pages are ready, and why another one isn't. The settings page counts them.
- `versionCacheIgnore` in `config/abtestcraft.php`: cookies, URL parameters and request headers that none of your pages depend on, for sites where they keep pages from being ready.

### Changed
- **Keep tested pages ready** takes the place of 1.11's **Cache each version of tested pages**, which needed Blitz. If you had that on, the new one is on. The update deletes the copies Blitz kept, and you can remove the web server rule for addresses with `__abtestcraft-`.
- Viewing a page that's in no test takes ABTestCraft one question to the database: 4 short statements with its limit for waiting, instead of 9 on PostgreSQL and 15 on MySQL.
- Tested pages are faster with the new setting off, too. For a visitor who's been there before, ABTestCraft adds 12 to 14 database statements instead of 36 to 44.
- Craft's `{% cache %}` blocks work on tested pages: they're kept for each version, and made again when they would be on your other pages. Before, they were made again for every visitor, so an entry that goes live on schedule could show up in them sooner there.
- The script on every page reports the page views of visitors who are in a test. Answering it takes 12 database statements instead of up to 19. Its limit is now about 240 page views a minute for each visitor instead of 120.
- The Tests page loads faster, above all with many tests: with 18 tests it takes 17 database statements instead of 179. From ten minutes after a test's end, its results are kept instead of being worked out for every view.

### Fixed
- Visitors of a tested page could get the other version's `{% cache %}` blocks, if the site's own code had used such a block earlier in the same request (in a module, for example).
- When a shop's orders couldn't be read just then (a locked table, say), an ended test's results were kept without their revenue, until Craft's data cache was cleared. They're now worked out again at the next view.
- In a **Change this page** test on a site in several languages, the cards inside one of the variant's blocks keep their order when an entry is added inside one of them. A card that only the variant has went back to its old place (Craft 5.12.6 and later).
- When the variant of a **Change this page** test has won and is shown to everyone, a card deleted from it is gone from the page at once. Blitz's copies of the page and its `{% cache %}` blocks could go on showing the card until the draft was saved (up to Craft 5.6.4).
- A command of your own that sets how long it waits for a locked row or table (`innodb_lock_wait_timeout`, `lock_timeout`) keeps that limit. Once it had saved an entry, the one from before was back.
- On a site in several languages, the variant of a **Change this page** test gets what's added to a Neo field that the page's entry type got during the test. Neo leaves it out of drafts in one of the languages. The variant didn't show it then, and publishing the variant deleted it from the page, in every language.
- With Snaptcha checking the site's forms, goals on phone and email links, downloads, pages and custom events are counted, and **Stop the emails** in ABTestCraft's emails works. Snaptcha turned both away, because they aren't sent by a form on your pages. You don't have to exclude anything in Snaptcha's settings.
- With Craft's cache in the database (as on Craft Cloud without Valkey), views of a tested page no longer add warnings to the site's log ("Unable to insert cache data"). Each one did, if the page's template asks which version it shows.
- With more tests running than the dashboard widget has room for, it says how many more there are on each site and links them. **See all tests (6 more)** opened one site's tests, and those 6 could be on another.

## [1.11.1] - 2026-12-27

No database changes and no new settings.

> [!IMPORTANT]
> If you have **Change this page** tests whose variant isn't published yet, compare each variant with its page after updating, and before you publish it. ABTestCraft repairs most of what went wrong with blocks in variants, but some of it only you can decide: see "Soon after the update" below.

### Changed
- Craft's lists of entries, saving an entry and updating a cart are faster with the plugin installed, also on sites without tests. ABTestCraft now checks whether an entry, a cart or a visitor can be in a test before it prepares the database for its own work. How much faster depends on the site. On our test sites, a list of 100 entries takes 27 database statements instead of 827 on MySQL (22 without the plugin), and 22 instead of 422 on PostgreSQL (19 without). Saving a page that isn't in a test takes 37 instead of 235 on PostgreSQL while 56 **Use a different entry** tests run (22 without). For someone who has never been in a test, updating a cart of 10 lines takes 62 fewer on MySQL.
- The results page warns before you publish a variant draft that has another entry type than its page. What was edited in the page's other fields than its title and blocks during the test doesn't reach such a draft, and publishing it undoes that.

### Fixed
- On Craft 5.9.0 to 5.12.1, a page in a **Change this page** test can be saved again if one of its Matrix, Addresses, Content Block or CKEditor fields is required. Since ABTestCraft 1.10.0, saving such a page or its variant didn't end until PHP stopped it, autosaves included. The page's changes never reached the variant, so publishing the variant deleted blocks that had been added to the page during the test. Up to Craft 5.9.22, moving blocks in the variant also moved them on the live page. Craft 5.12.2 and later don't have this problem, but the variant can still lack what was changed on the page before you updated Craft: the repair described below adds it. Someone's own draft of a tested page now gets what a colleague changes in such a field, too. Craft left that out, so applying the draft could undo it.
- In a **Change this page** test, blocks shown as cards stay in the version they're changed in, and in their place. Changing one in its slideout could put it in the wrong version, or in both. Most of that comes from how Craft handles drafts, so it depends on your version of Craft:
  - The tested page showed a block twice after someone had added it during the test and later corrected it in its slideout (Craft 5.5 to 5.9.6). The page's next edit then took the block away from the variant, and publishing the variant removed it from the page. On newer versions of Craft it could still happen after reverting a page that had been edited on one of those and, up to 5.12.5, when a script had changed the variant's blocks.
  - A block changed in the variant twice (up to Craft 5.9.12), or once if it had been added to the page during the test (up to Craft 5.9.6), lost its link with the page's own block. The page's later changes to it no longer reached the variant, and publishing the variant undid them. A block added during the test then showed twice in the variant, and on the page once the variant was published.
  - When someone changed a block twice in the page's editor before saving the page, a variant with its own version of that block showed both (up to Craft 5.9.12).
  - A block inside another block, changed in the variant, showed on the live page next to the page's own (Craft 5.8.16 and later). Up to Craft 5.9.23, the variant's content could also replace the page's, and removing such a block from the variant, or deleting the variant, then deleted it from the page. On Craft 5.10 and 5.11, the page's next change to such a block could replace the variant's version of it. The same went for entries in a block's rich text field (CKEditor), on older versions of Craft too.
  - A block inside another block that had been changed in the variant was gone from it once the outer block was changed there too (Craft 5.5 to 5.9.17). Publishing the variant removed it from the page.
  - Text typed in a block inside one the variant had already changed was on the live page at once, before anyone saved it. That happened where the slideout shows the inner block open instead of as a card: in Matrix fields up to Craft 5.9.23, and in content blocks on every version that has them.
  - What someone had typed in a block of the variant, and not saved yet, ended up on the live page if a colleague started editing the page at that moment and then saved it (Craft 5.5 and later).
  - Publishing left out changes to blocks the variant already had its own copies of, unless something else in the same field had changed too. Before Craft 5.9.7, a variant has its own copy of every block added to the page during the test.
  - Publishing could put the page's blocks in an order that neither version had shown. That happened if a block was added to the page during the test and moved there later, and nobody had changed that field in the variant (up to Craft 5.9.6).
  - On pages in several languages, blocks that had been moved in the variant went back to the page's order as its form loaded again after saving, or was opened the next time. That happened once someone had added an entry inside one of the page's blocks, in the variant or on the page, even without saving it (Craft 5.12.6 and later).
  - A block whose slideout was closed without saving, and saved another time, ended up behind the next block if the page had been saved or the variant's blocks had been moved since.
  - What was changed in a block on the page got lost in the variant while someone had that block open there in its slideout, or had typed in it and closed it without saving. Its old title, slug and status came back, blocks that had been added inside it were gone, and publishing the variant undid the change on the page too (Craft 5.5 and later).
  - A slideout that had been closed without saving, and was opened again after someone else had saved the same block, showed blocks twice, and blocks they had removed were back (Craft 5.5 and later).
  - A block that was added to the page during the test and then removed from the variant came back in the variant with the page's next change. That happened if it was inside another block (Craft 5.9.7 and later), or if someone had typed in it before without saving.
  - When a block with other blocks inside was deleted from the page, the variant lost it too, even if one of the blocks inside had been changed in the variant (up to Craft 5.9.6). It keeps what was changed in it.
  - A block that was deleted from the page stayed in the variant if someone had opened it there and saved it without changing anything (Craft 5.5 to 5.12.5). Publishing the variant put it back on the page.
  - A variant that kept such a block was published without the blocks that had been added inside it on the page during the test (up to Craft 5.9.6).
  - An entry in a block's rich text field (CKEditor) that was removed from the page was deleted from the variant's own version of that text too, if the block had been changed in the variant more than once. It still showed there for 30 days (Craft's default), until Craft deleted it for good.
  - A rich text (CKEditor) with entries in it stopped following the page's once its block had been changed in the variant more than once, although nobody had changed the text there. Publishing the variant put the page's old text back, in every language. Before Craft 5.9.7, the same happened to such a text in every block that was added to the page during the test. This is fixed on Craft 5.8.16 and later: older versions would then refuse to save changes to those entries in the variant.
- On sites in several languages whose Matrix fields keep each language's own blocks (the field's **Propagation Method**), a block added to the page in another language than the test's no longer cuts the variant off. On Craft 5.9.7 to 5.9.17, nothing that was changed on the page after that reached the variant, in any language, and publishing the variant failed with a database error. Someone's own draft of the page couldn't be applied then either. On Craft 5.9.0 to 5.9.6, each save of the page gave the variant that block once more, and publishing could put the page's text over the variant's in that language. Up to Craft 5.12.5, what was changed on the page in another language didn't reach blocks the variant has its own version of, and publishing could remove the new block from the page. Variants that are behind catch up soon after the update.
- A language that a page gets while its test runs, because its section gets another site for example, comes out right in the variant. It starts there with what the page has in that language, and with the variant's changes to fields that aren't translated. Before, where each language has blocks of its own, the variant showed every block twice there, and so did the page once the variant was published. Publishing it also undid what had been translated on the page before the variant had the language. A rich text (CKEditor) with entries in it didn't follow the page's there, and what the variant had changed in a block could be undone. If you added a language before this update, compare the variant with the page in that language before you publish it: delete the second copies, and put in what has been translated since. On Craft 5.8.22 to 5.11.1, Craft itself can empty Content Block fields when a section gets another site, in variants and on pages. So update Craft before you add one.
- When someone gives a page in a test another entry type, the variant keeps what both types have: its fields, its own changes to them and the order of its blocks. Its own changes were lost, and Craft emptied its fields in every language except the one the page was saved in (before Craft 5.12.8 in that one too, except for what was changed along with the type). The variant's visitors saw that at once, and so did everyone once the variant was published. The same goes for a block on the page that gets another type: the variant lost its own changes to that block. And once the page has its old type again (after a revert, say), the variant has the page's content in the fields that only this type has, with its own changes to the blocks in them. Fields it had changed stayed empty, for its visitors too. Publishing the variant emptied them on the page, or failed because of a required field.
- What changes on the page while someone has the variant open in Craft's Preview stays. Typing there put the page's old title back, and moving or removing a block took one away that the page had got since. Publishing the variant undid both on the page too.
- Pressing **Save draft** on a variant right after opening it, before the editor had finished loading, counted every field as changed in the variant. The page's later changes to them didn't reach it any more, and publishing the variant undid those. Until the editor is ready, the button now does nothing.
- A block that was deleted from the page and is back, because someone reverted the page or saved their own draft with changes to that block, is back in the variants as well, in its place. A variant that had its own copy of the block lost it for good, and publishing the variant deleted it from the page again. On Craft 5.12.7 and later, that happened with every variant made after the block was deleted. When several blocks come back at once, check their order in the variant, see [Change this page](https://github.com/livehanddotcom/abtestcraft/blob/main/README.md#change-this-page).
- Soon after the update, ABTestCraft repairs the tests this has happened to, through Craft's queue. It leaves alone what someone may have done on purpose, so some things only you can decide or put right. Compare the variants of your **Change this page** tests with their pages before you publish them:
  - A block in the variant that lost its link with the page's stays without one (up to Craft 5.9.12). ABTestCraft can't tell it from one that somebody duplicated or added. The page's later changes to that block don't reach the variant, and publishing the variant undoes them. An address that was added to the page during the test can show twice in the variant after the update.
  - A rich text (CKEditor) with entries in it can still be cut off from the page's, in a block that was changed in the variant more than once or, up to Craft 5.9.6, was added to the page during the test. ABTestCraft can't tell whether someone changed the text there. If you find the page's old text in the variant, put the new one in before you publish it. Before Craft 5.8.16, check this in every test: it still happens after the update.
  - A variant that shows a block twice keeps both, and so does a page if the two aren't the same any more, because someone has corrected one of them. Delete the one you don't want. If someone only corrected a block inside the second one, and the page hasn't been saved since, the page keeps the first one and the variant has the correction. If you publish a variant that shows a block twice, the page gets both once something was changed in one of them. Up to now, it got the last one only, without what had been changed in the others.
  - A variant that lost a block doesn't get it back if one of the same name has been added to it since.
  - A variant still lacks a block it lost before the update. That can be one that was deleted from the page and is back there. Up to Craft 5.9.17, it can also be a block inside another one, if it was changed in the variant, or added to the page during the test, before the outer block was changed in the variant. ABTestCraft can't tell whether someone removed it from the variant. To keep it on the page, add it to the variant before you publish that.
  - A block that was removed from the variant can be back in it (up to Craft 5.9.12, and in required fields on Craft 5.9 and later). Remove it again.
  - A variant can still have a block that was deleted from the page before the update, though nobody changed it in the variant (Craft 5.5 to 5.12.5). Remove it if you don't want it back on the page.
  - Text that was replaced on a page stays as it is. The page's revisions still have the old text, and blocks that are gone.
  - If someone had changed blocks in the page's editor before the update and saves the page after it, a variant with its own version of such a block can still show both (up to Craft 5.9.12).
- A test scheduled to start at the moment another test on the same page ends now starts. The check started tests before it ended others, so the second test was refused and lost its start time, the first one ended, and no test ran.
- A paused test can't be ended with **Variant wins, show it to everyone** while another test runs on its page. It said the variant was shown, but visitors got the other test. The message names that test, and nothing changes. A test that ends by itself still ends: its email says why its winner isn't shown. The same goes when the variant's page or draft is gone.
- A running or paused test restored from the trash after its end time stays paused, without an end time. It ended by itself a minute later, and an ended test can't be started again.
- Publishing a variant, saving its page and editing either of them now wait for each other when they happen at the same moment. The page's old content could come back although the plugin said the variant was published, and a change that had just been saved could go missing from the page or its variants.
- Settings saved while the scheduled check, the safety guardrail or **When a winner is found** is working on the same test are kept. They could put the old name, hypothesis, traffic split and end time back, or end a test by what had just been changed: its end time, **When a winner is found**, or what the guardrail does.
- No other test can start on a child page of a **Use a different entry** test that has only just started. With more than 50 child pages, ABTestCraft lists them in Craft's queue, and until that had run a second test was let through and both covered the same page.
- What was edited on a tested page while ABTestCraft was switched off reaches its variants once it's switched back on, through Craft's queue. Visitors who get the variant saw the old content until the page's next save. Variants that are still behind from before this update catch up soon after it.
- An ended test whose variant draft a new test uses can be saved again, to add its learnings for example. It was refused with "That draft is already the variant of the test …".
- On a page in a **Change this page** test, everything an editor changes in a block and in the blocks inside it reaches the page, and so does what a colleague changes in there meanwhile. The same goes for someone's own draft of the page. When the editor had changed the outer block twice before saving the page, Craft undid the colleague's change (up to Craft 5.9.12) or left out what the editor changed inside (Craft 5.9.13 and later). It still does that on pages that aren't being tested. On every page, it still undoes what the colleague changes in a rich text (CKEditor) that has entries in it.
- On Craft 5.9.18 to 5.12.5, a live page could show a block inside another block twice. That happened when someone had corrected it in its slideout, and then a draft was opened in which the outer block had been changed. ABTestCraft now prevents this on all pages, tested or not.
- A block inside another block can be saved or deleted by itself: in a browser tab of its own, or by a script, such as an import. Craft before 5.12 doesn't count that as a change to the page, and later versions don't if the block is deleted. So it didn't reach a variant that had changed something else in the outer block. Its visitors didn't see the change, and publishing the variant undid it: the old text was back, a new block was gone from the page, or a deleted one was on it again. Changes from before this update arrive with it. It's no longer undone either when someone saves what they had changed on a tested page meanwhile, or applies a draft of it: their own, or the one of a test that has ended.
- On pages with a Neo field, a variant keeps the blocks its editor left in it, in their order, and gets the page's new ones where the page has them. Neo put a block back that had been removed from the variant, once it was changed on the page or after `resave/entries`. Publishing did that too, so the page got a block that the variant had been shown without. A block that the page got during the test and lost again stayed in the variant, and was back on the page once the variant was published. New blocks could be in the wrong place in the variant, or inside another block, and in some languages they came first. A block that was changed on both sides moved above the others in the variant, and one that a revert brought back to the page was in the variant twice. A card that the page got inside a Neo block while the variant was open in the entry editor was lost once its editor added or removed another card there. Some removed blocks still come back, see [Change this page](https://github.com/livehanddotcom/abtestcraft/blob/main/README.md#change-this-page).
- When a variant can't be published, or a test can't be saved, because something else is being saved at the same moment, the message says so, and to try again. It showed the database's own error, or said that a variant's entry might be gone. On MariaDB 11.6 and later this can happen while Craft updates its search index.
- After **Start test** and **Pause test** on a test's own page, the message that says so can be read. The page reloaded and took it away.
- Switching ABTestCraft off while its jobs wait in Craft's queue no longer leaves them there as failed with a PHP error, and no longer stops the jobs behind them. An email that was waiting says why it wasn't sent, and can be retried once the plugin is back on.

## [1.11.0] - 2026-12-21

No database changes. The new setting is off by default, so nothing changes until you switch it on.

### Added
- **Cache each version of tested pages** (Blitz 5.12.10 or later, with its file storage). A new setting, off by default and shown to admins on sites with Blitz. Blitz keeps a copy of each version of a tested page. The first visitor to get a version renders it, and later visitors who get the same version are sent the copy. ABTestCraft still decides each visitor's version, sets their cookie and counts them on every request, so results are the same with the setting on or off; only the page's templates are skipped. Visitors outside the test get a copy of the original. Copies are replaced when the test, its goals, its entries, the site or ABTestCraft's settings change. Logged-in users, visitors with a session, previews, share links, a visitor who has just answered a tested form, paginated pages and pages with a CSP nonce are rendered as before. So is a page whose own `Cache-Control` says `private` or `no-store`, or that varies by cookie, whether a template, a module or another plugin says so; a site's `no-store` stays on the response. If Blitz isn't set up for it, the setting says why and stays off. Diagnostics shows whether it's in effect, today's hits, misses and bypasses, and the reasons for the last few bypasses. See [Caching each version of a tested page](https://github.com/livehanddotcom/abtestcraft/blob/main/README.md#caching-each-version-of-a-tested-page).

## [1.10.1] - 2026-12-18

Sites using **Require Consent** get a new page script. ABTestCraft refreshes Blitz automatically when it detects the change. Purge other full-page caches and CDNs after deploying.

### Changed
- With Blitz, tested pages are about 20% faster. ABTestCraft now tells Blitz a page is tested as the request starts, so Blitz no longer looks for a cached copy and records the page's contents for a page it then discards. Other pages are unaffected: a page Blitz serves through PHP spends a fraction of a millisecond more on the check, and pages served by your web server's Blitz rewrite don't run it at all.
- Clarified the conversion API parameters. A goal ID cannot replace the required conversion type.
- Documented when to clear Blitz after turning the original entry back on while still showing a winner.

### Fixed
- When both Google Consent Mode and `ABTestCraft.setConsent()` report a choice before the page script loads, the latest update wins. An earlier Google grant could allow analytics after a visitor withdrew consent.
- Tracking scripts now pick up the nonce from a Content Security Policy meta tag with single-quoted content or spaces around the equals sign.
- The **Success Message Appears** form goal now counts a confirmation that's already in the page but fully transparent once it fades in, by CSS or by a script. Before, it was taken as already shown and never counted.
- The Tests list and dashboard widget warn when the traffic split is off or a version unexpectedly has no conversions for a goal, even before the planned sample is reached.
- Blitz can cache a winning entry at its own address again after the original goes offline, even if **Show winner** is still on.

## [1.10.0] - 2026-12-18

> [!IMPORTANT]
> Check running tests whose form goal uses **Thank You Page Redirect** (Advanced Mode). The goal now counts a submission when the visitor reaches its **Thank You Page URL**, not when the form is sent. If that address isn't your form's thank-you page (the form used to fill in `/thank-you`), nothing is counted until you correct it. A test that had a winner at 95% may say "No clear winner" after updating: see **Fewer false winners** below.

### Added
- A test that hasn't started has **Share a preview** in its settings, which opens the results page's **Share with clients** panel, so a client can approve a variant before the test starts.
- When Craft's email settings can't deliver ABTestCraft's emails to anyone (as with Sendmail on Craft Cloud, which has no mail server), ABTestCraft's pages now warn admins and people who manage its emails, with a link to the email settings for admins. Diagnostics say whether the last email got through. The warning goes once an email is delivered.
- The variant draft notice names fields where editing an existing entry or address can change the original immediately, including nested fields and reused block types with different labels. It covers Matrix and Addresses indexes, their cards before Craft 5.5.1 and entries in CKEditor text before Craft 5.5.0.
- The results page warns before publishing a disabled, expired or future-dated draft or one whose slug or parent changed. If a new warning applies while results are open, publishing waits until you review it.
- Sites using Hotwire Turbo Drive or htmx's boosted links (`hx-boost`) are supported. Each tested page shown that way counts its own clicks, forms and page visits. They were lost or credited to the first tested page, a "Thank You Page Redirect" form was never counted, and hovering over a link counted people who never opened the page. A custom event a page's own script reports as the page arrives counts for that page, and a Page Visits goal counts when its link was redirected.
- On a site whose Content Security Policy allows scripts by nonce, ABTestCraft's scripts get the page's nonce. The browser blocked them, so visitors were counted but their clicks, page visits and custom events weren't.
- The test form, the results page and the scheduled-start email say when a **Change this page** variant has no changes yet, so both groups would see the same page.
- The Tests list says when a page a test needs is deleted or in the trash, and the results page offers **Stop showing the variant** when a winner's own page is gone. The list said the winner was shown, and a new test on the page was refused without saying why.

### Changed
- **Smallest change worth detecting** goes up to 50%, for sites with few visitors. Its help, and the results page of a test that would take very long, now say to change it before a test starts: raising it while one runs can call a winner by chance.
- The weekly summary says when an ended test's winner was chosen by hand, and when a test ended before a result could be called. The results page of such a test says its difference may be chance.
- The results page, Tests list, test settings, dashboard widget and weekly summary warn when five or more visitors in a row submit a form and miss its thank-you page. The results and settings also show the last landing path. The form asks for the address and no longer fills in `/thank-you`.
- The results page and the weekly summary say when a test's scheduled end comes before it can be judged.
- **Results by goal** shows a difference in green or red only for the test's own result. Any other difference there may be chance.
- The results page says what to do when a test would take more than three months, and that a test without a winner at its planned sample can be ended. A variant that was chosen as the winner without a significant result no longer has the headline "The variant won".
- The weekly summary links to the Tests list.
- The CSV export says which test it is: its name, site, status and dates.
- **A result that can't be relied on is no longer called safe to act on.** With visitors not split as the test is set to, or a version that had no conversions on the goal because it doesn't have the tracked form, the results page said "safe to act on" above its own red warning, and **When a Winner Is Found** ended the test and could show the variant to everyone. Now the results, the Tests list, the dashboard widget, shared links and emails say not to act on it yet and why, nothing is applied automatically, and a scheduled end records no winner. The winner's email follows once there's nothing left to doubt. On **Any goal**, versions that each lack a goal another one has (a phone link against an email link) count as made that way.
- Changing the traffic split while a test runs no longer sets off the warning that visitors aren't split as configured: only the days after the change are checked.
- With fewer than 5 conversions expected in a version, results use Fisher's exact test. On a very uneven split, one or two conversions could be called a winner at 99.9%.
- **Fewer false winners.** Results are worked out again with every visitor and every look, and each time is another chance for luck to show a winner. With two identical versions at the 95% threshold, about 16% of tests had a "winner" by twice the planned sample, not 5%. A winner now needs 96% confidence when the test reaches its planned sample and 99.9% after that (worked out from your threshold), which keeps false winners under 5% up to ten times the sample. Some real winners take longer to call. The results page shows the confidence needed now, and when a winner was called. If the difference fades afterwards, the results page, the Tests list, the dashboard widget, the weekly summary and the email when the test ends say so. A running test whose result was just past the threshold may no longer have a winner after you update; ended tests keep theirs. The README's "How Results Are Calculated" has the details.
- **A visitor's cookies are renewed each time they see a tested page**, so **Cookie Duration** runs from their last view, not their first. Someone who came back every week was given a version again after 30 days, maybe the other one, and counted as a new visitor. If your privacy policy says how long these cookies last, check its wording.
- **Nothing is judged until the original has a conversion.** A goal nobody had completed yet was judged at 1,000 visitors per version ("No significant difference", 0 against 0). The test now says it's waiting for conversions. A goal only the variant can reach is still judged, once the variant has about 10 conversions.
- The **Share with clients** panel and the README now say that a preview link opens on the variant, with a bar to switch to the original.
- The README has new **Updating** and **On Craft Cloud** sections, each setting's key for `config/abtestcraft.php`, and notes on which site a test runs on, two stores, campaign matching, schedule time zones, and publishing a winner versus showing it. It explains the three ways of counting conversions; how results are worked out with few visitors, for switched-off variants and by the site's clock; that a goal written as a path on a site like `/eu/` also matches the primary site's page; and that a refund made only in Stripe's dashboard isn't seen.
- The plugin's download (from Composer or the Plugin Store) no longer includes its own test suite and development files, so it's about a third smaller.
- Fewer database queries on every page. One query now says whether a page takes part in a running test (as its page, a page below it, or a variant), so a page in no test skips the other lookups, and a variant's entry is loaded once per page.
- Faster with a large store. Revenue now has its own database index (a migration; run `php craft up` after updating), so with a million orders the Tests list and dashboard widget take about 1.5 s instead of 6.5 s, and a test with 400,000 orders shows its results in under a second instead of nearly five.
- "Get help" loads its diagnostics when you open it. They were built with every results and settings page, reading the whole orders table twice (about a second with a million orders).
- The once-a-minute check that runs during a page view spends at most about 0.3 s on the tests' rules, carrying on from where it stopped the next time, so a visitor no longer waits for every running test to be checked. With 150 running tests and a million orders, one visitor a minute waited up to 10 seconds. The cron command still checks every test.
- A test's rules are checked after a conversion at most once a minute. With 400,000 buyers the check took 0.6 s for every converting visitor.
- `abtestcraft/tests/cleanup` deletes old visitors 5,000 at a time, instead of all of a test's visitors in one statement.
- Ending a test asks first, and says an ended test can't be started again. With one variant, one click in the **End test** menu ended it.
- The README has a section on sites that run on several servers, says what a visitor's record holds and how to find one visitor's data, and covers Turbo and htmx, Content Security Policy, caches that refresh in the background, goals added to a running test, and orders that staff finish, split or bring in.

### Fixed
- Browser tracking works for test handles such as `constructor`. The page scripts also pick up nonces from `script-src-elem`.
- After consent is withdrawn, the page skips analytics events and Clarity tags even when a test is still loading or a page-visit response arrives late.
- Revenue charts keep full precision until currency formatting. Daily figures include cumulative revenue per visitor for tests judged on revenue.
- The Tests list identifies the wait for minimum duration once the sample is complete. Results advice also works for a site with one administrator.
- Publishing a variant from Results now keeps the authors chosen in the draft. The confirmation distinguishes disabling a page on one site from disabling it everywhere.
- Two tabs opening a test for the first time together could see different forms and credit a submission to the untouched version. Overlapping requests with the same verified Craft form cookie and first-visit time now share an assignment.
- Results and shared reports warn earlier when many visitors saw a previous page. They show the spending limit with currency precision, and the Tests list labels time to the planned sample.
- Entry notices account for offline winners and paused pages. Results hide draft actions that Craft would refuse.
- The page script now respects a banner refusal even with an earlier consent grant or a Google default of granted. A click after withdrawal could still reach the data layer.
- Variant draft warnings include fields inside addresses. The entry editor also accounts for an offline original and directs editors without test management permission to a manager.
- Starts With and Contains goals count clicks to another site’s home page even if the link omits the final slash.
- Accepting cookies after page load now starts the 30-minute first visit even if the visitor leaves without opening another page, also with a banner that ABTestCraft reads by its cookie. Returning visitors could miss a test limited to them.
- Revenue results omit the percentage range when a few large orders leave the change without a reliable upper limit. It could suggest a clear loss while the result was still uncertain.
- A Page Visits goal such as `//booking/contact` no longer counts a local visit to `/contact` on another host.
- Opening a completed report while cleanup runs no longer hides the page-switch warning. A cookie left over from a deleted test no longer lets someone join a new test on a form redirect.
- Clicks on links such as `//partner.example/landing` now count for a Page Visits goal on that domain with the matching path.
- A page switch across midnight could hold up a winner by counting visitors who joined before the switch. The warning now uses exact join times when available. Visitor cleanup preserves the count for ended tests.
- A Page Visits goal (or a form's thank-you page) entered without `https://`, such as `partner.example/landing`, now counts. It was taken for a path on your own site, so it was accepted and never counted anything.
- When the safety guardrail has switched variants off, the results, the Tests list and the emails no longer say that any version is a reasonable choice. They name the variants that did clearly worse.
- A test the guardrail ended says so on its results page and in the Tests list. They said that the original was chosen as the winner, and that the difference may be chance.
- **Start test** on a test with a scheduled start asks first, and the message after saving one no longer says to start it yourself.
- Visitors who just accepted cookies no longer join on a form POST. A one-minute cookie also protects the next view in the test after a redirect, including Formie steps and **Add to cart**. If the browser hides the referring path, forms that post to their own page still get this protection. See the README for limits.
- A visitor no longer joins on a goal page included as a child of the tested page, such as `/brochure/thank-you`. A goal matching the tested page itself can still count on the first view.
- A Page Visits goal on another site counts only clicks through to it. A goal of `https://partner.example/` also counted every view of your own home page, and `https://partner.example/contact` your own contact page. The same goes for another of your Craft sites with its own domain.
- "This result can't be trusted" (a goal was added or changed while the test ran, and the traffic split too) is said as soon as it's known. It came only once the test reached its planned sample.
- A test judged on **Any goal** whose goal was switched off while it ran says so on the results page, the Tests list and the dashboard widget before it reaches its planned sample. Only the weekly summary did.
- The days left follow the traffic split as it is now. After a change from 5% to 50% they were still worked out from the average since the start.
- While a winner is shown to everyone, the variant entry's own page no longer tells search engines to leave it out once the original page is switched off. If you gave the variant entry the original's place and address, the live page stayed out of Google until you clicked **Stop showing the variant**. The results page now tells you to, and so does the entry editor.
- A variant draft that's open in a tab no longer undoes a block's title or status that someone changed on the page meanwhile, or switches a page back on that was switched off. A draft whose tab was already open when it became a test's variant is protected in the same way.
- Opening **Preview** on a variant draft no longer cuts a CKEditor field with entries in it off from the page. Craft took the unchanged text for the variant's own, so the page's later edits of it didn't reach the variant, and publishing the variant put the old text back. The same goes for such text inside blocks.
- Editing an ended test's draft in an old tab no longer renames it back to "A/B test variant".
- **Publish the variant** says when the page is on other sites too, as the fields and blocks they share with it change there as well.
- The results page of a running test says when its original page isn't live (expired or switched off). It looked like any running test.
- A test judged on any goal no longer says the change "didn't make a measurable difference to any goal", which read as "to none of the goals". It says what it compares, and that single goals can still differ.
- The Tests list and the results page no longer say a winner is shown when the original page isn't live, or its entry is gone. A variant entry that's in the trash can't be shown to everyone.
- Variant entries that lost are no longer kept out of search engines while another variant is shown as the winner.
- Applying an ended test's variant draft in the entry editor counts as publishing the variant. The results page said the draft was deleted and everyone saw the original.
- `craft.abtestcraft.isCascaded()` is also true on child pages while a winner is shown, as it was for the variant's visitors. A `{% cache %}` block that uses these functions is refreshed when you start or stop showing a winner.
- A wrong page or variant chosen on a running test and put right soon after no longer stops the test from calling a winner, unless many of its visitors (5% or more) joined in between. Another entry with the same title as the one before is now noticed, and is in the test's history.
- The email about a test that ended by itself says it was ended, not that the winner was applied, when nothing else was set to happen.
- The results page of an ended test whose original page is switched off for the test's site no longer says the page was deleted.
- A test's settings page that was open in another tab no longer undoes goals, a traffic split or variants saved since. Only changes to the test's other settings were noticed; now any save is.
- On **Any goal**, a goal switched off while the test runs no longer decides the winner without a word: its earlier conversions still count, so the results say so, and nothing acts on them until you choose one goal. The same goes for a test that's given another original page or variant after many visitors saw the first one.
- Saving an ended test's settings with "Create a new draft of the original page when saving" chosen no longer stops showing its winner to visitors, and no longer changes the split it ran with.
- Deleting a test whose winner is shown to visitors says that they go back to the original page.
- A goal whose settings or **Count goals on** were changed during a test is treated like a goal added then: with a changed traffic split too, the result isn't trusted.
- A running or paused test can't be saved without any goal, and a test whose end time has passed can't be started: it ended a minute later, for good.
- Publishing a variant no longer deletes a block from the page that the variant had lost on 1.9.0, where a block added to the page while the variant's draft was open in a tab was dropped by that tab's next save.
- A template that shows the variant differently with `craft.abtestcraft.isShowingVariant()` (or the functions like it) keeps doing so while the test's winner is shown to everyone. The functions answered as if there were no variant, so everyone got the losing design while the results page and the email said the winner was shown. The results page also says that publishing a variant doesn't include what a template does differently for it.
- The message about a winner that's still shown on a page, when you start another test there, says to publish it or stop showing it, not only to stop showing it, which puts the losing version back.
- With **Require Consent** on, the test form says that visitors from a campaign join only if the cookie banner reloads the page when they accept.
- The email about a test that ended on schedule says what it was judged on and by how much the variant differed. Judged on revenue, the winner can have the lower conversion rate, which looked like a mistake.
- When a test judged on revenue has a winner, the results page and the email say that later refunds can still change it, and to wait for most returns before ending it.
- The form goal's help suggested a selector for one Freeform form that Freeform 5 doesn't have, so nothing was counted. It's `form[data-handle="contact"]`. If a test uses `form[data-freeform-form="…"]`, change it.
- A Form Selector with a comma inside brackets, such as `form:not(.search, .newsletter)`, matches what it says. It was split at the comma, so it could count forms it excludes, or none.
- Shared results and the unsubscribe page write dates the way the site does when its language is English: on a British site, 4 January was "1/4/2027".
- An original page chosen as the winner without a significant result has the headline "The original was chosen as the winner", not "The original won".
- A variant draft has the original page's address also after the page moves or its slug changes. Links the template makes from `entry.url`, such as a canonical link, led visitors of the variant to the old address.
- The Tests list and the results page say when an ended test's original page is in the trash: the test and its results are deleted with it when Craft empties its trash.
- `abtestcraft/tests/cleanup` also removes old visitor records of ended tests in the plugin's trash.
- The test form says that a Page Visits goal's address has to follow the page when it moves, and that no winner is called before the Minimum Test Duration, whatever the scheduled end.
- Publishing a variant no longer deletes a block the page got while the variant's draft was open in a tab. Adding, removing or moving a block in that tab posted the list of blocks from before, so the new one left the variant, and publishing took it off the page. This includes lists of blocks inside a Content Block field.
- A test keeps its form goal's Easy Mode and ticked forms when it's saved while Freeform or Formie is switched off.
- The results page's Revenue panel says which goal the result is judged on. It said the purchase rate for every test not judged on revenue, also when that was any goal or another one.
- Results shared with a link, and their PDF, no longer print the charts' descriptions for screen readers as text.
- The entry editor says when visitors see an ended test's winner instead of the page being edited.
- A result just short of a winner says which version was ahead, and the results page, the email and `abtestcraft/tests/stats` agree on what a winner needed when a test ends on schedule.
- An ended test whose results can't be trusted, because a goal was added and the split changed while it ran, says so on its results page and in the CSV export, not only in the Tests list.
- For an ended test whose recorded winner isn't the one the numbers give, the CSV export and `abtestcraft/tests/stats` give both. The export also says when results are provisional.
- With every variant switched off by the guardrail, the Tests list and results page name the variant the numbers beside it are about.
- For a test judged on revenue per visitor, the **End test** dialog lists that instead of the purchase rates, and says when buyers are what's still missing.
- **Start test** and **Pause test** ask you to save first when the test's settings have unsaved changes. Both reload the page, so the changes were lost.
- A goal a test has on, but whose tracking is switched off in ABTestCraft's settings, says so in the test's settings and on its results page.
- The settings page refuses an emptied **Minimum Test Duration**. It was saved as 0 days.
- Editing two variants' drafts within half an hour records both in the test's History, not only the first.
- The safety guardrail can no longer be set to watch a goal the test doesn't have on.
- After uninstalling, the variant drafts left on a page are named after their variant, instead of all having the same name.
- A block added to the page while its test runs, and then removed from the variant draft, stays removed. It came back in the variant at the page's next save, and on the page when the variant was published.
- Reverting a page to a revision from before its test started reaches the variant draft after Craft's clean-up (`gc`) too. Publishing the variant put the undone changes back.
- With Formie 4, someone who can manage tests but not open forms no longer loses a form goal's ticked forms by saving the test. They saw "No forms found", and any form counted after they saved. A ticked form that isn't listed stays ticked until it's unticked.
- The Tests list no longer shows a result in green or red because a winner was recorded by hand when the numbers show no significant difference.
- The History still names someone whose account has been deleted.
- Publishing a variant with a changed address in an Addresses field keeps the page's newer street and city after Craft's clean-up (`gc`).
- A tested **Single** whose template reads the page from the variable named after its section (`homepage`, with `preloadSingles`, as in Craft's starter project) showed variant visitors the original, and counted them as having seen the variant.
- A visitor whom a tested page's own template sends elsewhere or turns away (`{% requireLogin %}`, `{% redirect %}`, `{% exit 404 %}`) is no longer counted: they haven't seen the page. They're counted when they do.
- Saving a test's settings no longer replaces its handle with one made from its name. That changed the name analytics got, lost clicks from pages already open, and stopped a second test with the same name being saved. The handle is now only filled in for a new test, and always in a form the test accepts (a site's `handleCasing` could make one it refused).
- A variant draft that's open in the entry editor while someone edits the page no longer takes back the page's old title, address, status, entry type, parent, authors or dates at its next autosave. Publishing the variant put them back on the page.
- After Craft's clean-up (`gc`) had run, publishing a variant could put back the old text of a block the page had changed since, and reverting the page didn't reach the variant's copy of a block.
- Publishing a variant reports success, and is in the History, when another plugin's code fails right after Craft has applied the draft. It said the draft no longer exists.
- For variant visitors only, a template or route that a site's module chose for the tested page was replaced with the section's own.
- On several servers whose clocks differ by a few seconds, an order placed right after joining a test wasn't counted.
- While an update reaches one server after another, a server without it no longer has its old tracking script kept for a year under the new one's address.
- `abtestcraft/tests/cleanup` refuses `--days` below 1 or that isn't a number. It deleted every visitor record of completed tests. A test ID that's too large says "not found" instead of a database error.
- Updating on MySQL or MariaDB, after an update that was stopped partway, also adds the indexes and foreign keys the first one didn't get to.
- A confidence threshold with a decimal (97.5%) shows as it is on the results page, not rounded up.
- On a test judged on any goal, the note that a version has no conversions on one goal no longer says something needs fixing: the versions may be meant to lead to different goals.
- A warning logged again and again no longer pushes the others out of the recent problems in Diagnostics.
- ABTestCraft emails no longer send control panel links (View results, the Emails page) to addresses that can't open them, such as a client or an agency on the email list without an account. They're told the results are in the site's control panel instead.
- The results page and History name and link only entries the viewer can view (as the test's settings already did). Someone with results access saw the titles, editing links and addresses of variants in sections they can't open, also in History's list of settings changes.
- The entry editor's notice tells people who can't pause a test to ask someone who manages A/B tests to pause it, instead of telling them to pause it.
- On Craft before 5.12.6, reverting a page to an earlier revision while its test ran could leave the variant draft with the content the page was reverted away from. Older Craft doesn't record a revert's changes as new, so its merge skipped them.
- A test with a very large number of campaigns or sources (200,000 different `utm_campaign` values, say, which any visitor can add) no longer runs its results page out of memory. The Breakdown by group adds up everything past the top ten as it reads.
- Mapping a **Use a different entry** test's child pages no longer runs out of memory under a parent with 50,000 descendants. It took 2 seconds and 16 MB.
- With Postgres, a checkout no longer loses its order when ABTestCraft's database work fails during it (a lock wait timeout on its tables, or a table missing after a partial restore). Commerce said the order was complete, but Postgres had cancelled the save. The plugin's part of checkouts, entry saves, draft applies, structure moves and form submissions now runs in a savepoint, and a failure in it is logged instead of stopping the work. With MySQL or Postgres, editors could not save any entry while the plugin couldn't read its tables.
- Pages show when ABTestCraft's database work fails: the visitor gets the page without the test or its tracking script, kept out of Blitz and CDN caches, and the error goes in Craft's log and Diagnostics. A tested page gave an error page instead. Tracking requests that can't be recorded answer `503` with `{"success": false}` instead of the site's error page. See "When Something Fails" in the README.
- With a cache that keeps nothing (a misconfigured or full cache server), the once-a-minute check no longer runs on every request, about 20 extra database queries each: it also keeps when it last ran in the database.
- Updating from 1.0.x or 1.1.0 no longer runs out of memory on MySQL when one test has a few million visitors. The migrations that fill in visitor goals and per-visitor stats now read visitors 500 at a time (10 million visitors: 14 MB, about 33 minutes). Running `craft up` again after such a failure is safe.
- Unicode direction override characters (such as U+202E) are removed from test names and share link labels. One could reverse the rest of an email's subject or line, or of a table cell in the control panel.
- The settings page no longer shows "License Status: Unknown" before Craft has checked the license with craftcms.com (on a new Craft Cloud environment, for example). It shows the status once Craft knows it.
- The settings page now respects `config/abtestcraft.php`. A setting set there is greyed out on the page and says so, instead of looking editable while the file won. Saving the page used to copy the file's values into the project config, so a value meant for one environment (a development cookie duration, say) reached every environment with the next deploy. Saving now keeps the saved values of settings the file sets.
- A setting that can't work is no longer used as it is. A cookie duration, significance threshold, minimum detectable effect, conversion rate limit, minimum test duration, conversion counting, revenue counting or consent setting that's out of range or misspelt in `config/abtestcraft.php` (or in the project config, edited by hand), or set there to an environment variable that isn't set, now gets its default. A cookie duration of 0 made every page view a new visitor. The settings page and **Get help → Copy diagnostics** say which settings fell back, and a warning is logged.
- ABTestCraft's emails no longer hold up the visitor whose page view runs the once-a-minute check. With a mail server that doesn't answer (outgoing SMTP blocked by the host, say), each address added a minute, so a scheduled start and a winner email kept one visitor's page loading for two minutes. Emails decided during a page view now go into Craft's queue and are sent once the page has been sent (or by your queue worker); from cron and queue workers they're sent at once.
- A test's winner email is recorded before it's sent, so a request stopped while the mail server doesn't answer doesn't send it again at the next check.
- With Craft 5.12.6 or later, a **Use a different entry** test's child pages show the visitor's variant as their parent again (`entry.parent`, breadcrumbs, "back to" links). Craft 5.12.6 began reloading an entry's parent unless it was loaded for the same site, so child pages showed the original page as their parent.
- A **Use a different entry** test's child pages are mapped when it starts, when its pages change, or when its winner is shown, not on every save. With more than 50 child pages each mapping is a queue job, so creating and starting a test queued two.
- Reverting a page to one of its revisions while a **Change this page** test is running on it no longer turns the page into a draft (it disappeared from the site and the entries list). For a page first created by code (an import or a script), Craft's revert records a change to the page's ID, and merging that into the variant draft saved the draft over the page. Craft 5.12.6 fixes the underlying bug in Craft itself ([craftcms/cms#21634](https://github.com/craftcms/cms/issues/21634)); this fix covers earlier Craft 5 versions.
- A Matrix block added to a page in the same second as a **Change this page** test is created now reaches the variant draft. Craft only merges blocks newer than the draft, to the second, so the block was missing from the variant, and publishing the variant removed it from the page.
- Publishing a variant twice at once (a double click, or two people) now publishes it once. The second request waits, then says the draft was just published, instead of showing a database error or applying the draft a second time.
- If Craft Commerce is removed, or switched off, while a test has its Purchases or Added to cart goal on, the Tests list and the weekly summary now say purchases and carts aren't being counted, as the results page and the test form already did. A test judged on purchases no longer shows a time estimate there, since it would never arrive.
- The results page's "Craft Commerce isn't installed" notice no longer shows for a test whose Purchases and Added to cart goals are both switched off.
- The results page says "1 page per visitor", not "1 pages per visitor".
- Visitors using the DuckDuckGo browser on iPhone or Android, or the Baidu or Sogou mobile apps, take part in tests again; they were treated as bots. Google Read Aloud, Google's favicon fetcher, Siteimprove, Sitebulb, Prerender, Kubernetes probes and load balancer health checks are now treated as bots, so they're no longer counted as new visitors on every request.
- With SEOmatic (or another SEO plugin, or a template that writes its own tags), a **Use a different entry** variant's own URL now says only `noindex` with one canonical link to the original page. It used to keep the SEO plugin's own robots tag ("all") and canonical (to itself) alongside ABTestCraft's, and SEOmatic's `X-Robots-Tag` and canonical `Link` headers too. The headers now match.
- A visitor whose browser sends an ABTestCraft cookie with `[]` in its name no longer gets an error page on a tested page.
- With SEOmatic, a **Use a different entry** variant is left out of SEOmatic's sitemaps while its test runs or is paused, and while its winner is shown. Its sitemap is rebuilt when that starts or stops.
- A winner shown only to phones or only to computers is sent with `Vary: User-Agent, Sec-CH-UA-Mobile`, so caches and search engines know the page differs by device.
- The tracking script on tested pages is about half the size (comments and indentation are no longer sent).
- A **Page Visits** goal without a URL, or a **Custom Event** goal without an event name, can no longer be saved: it could never count a conversion. The test form says what's missing under the field.
- When a test can't be saved, the form keeps the goals you entered instead of going back to the saved ones.
- A completed test's results page no longer offers to show the winning variant when another test is using its draft (the button only gave an error); it says the draft is in use.
- Phone and email links written in capitals (`TEL:`, `MAILTO:`) or with spaces around the link, and links inside SVG graphics, now count for the Phone Clicks and Email Clicks goals.
- A middle click on a link (opening it in a new tab) now counts for the Phone Clicks, Email Clicks and File Downloads goals, and for Page Visits goals on links to other sites, as a normal click does.
- File Downloads extensions saved in capitals or with a dot (`PDF`, `.docx`) now match downloaded files. A File Downloads goal with every extension removed can no longer be saved, since it could never count.
- Page Visits goals, and goals that count on any page, are no longer missed for visitors who view more than about ten pages a minute. The page-visit beacon has its own limit of 120 a minute; the conversion limit setting still applies to everything else.
- With **All conversions** counting, repeated clicks and custom events on the same page now each count. They were counted once per page, as in the other modes.
- The dashboard widget counts a test's days the same way as the results page (a test started today is on day 0, not day 1).
- Low conversion rates are compared unrounded. The improvement, confidence ranges, best variant and planned sample used the rates rounded to two decimals, so 0.125% against 0.129% showed as +0% (and 0.12% against 0.13% as +8.33% for a true +3.25%). Confidence ranges show two decimals, so a low rate's range no longer reads "0.1% to 0.1%".
- When the original has no conversions (or no revenue) yet, the results page, the dashboard widget and the winner email no longer give a "0%" or "+0.0%" change: they show both versions' rates, "—", or (in the email) "not available". The explainer says the planned sample can't be worked out yet and the test waits for at least 1,000 visitors per version, instead of calling that number "enough to reliably catch a change".
- Confidence is rounded down for display, so a result just short of the threshold (94.996%) shows as 94.9%, not 95.0% beside "No significant difference". The CSV export now stops at 99.9% too, and both it and the `stats` console command round down.
- The safety guardrail can switch off a variant when another running test shares one of the test's pages (after a page moves in the structure, for example). Saving was refused by the one-test-per-page check, and the error was logged every minute. Starting, resuming or moving a test onto another test's page is still refused.
- "The original converts better" now gives the variant's change ("the variant converts 13.7% worse"), not that figure as the original's lead. The same applies before the result is called ("The variant is 30% behind the original").
- A test judged on revenue with no buyers yet now says it is waiting for at least 50 buyers in each version, and the Tests list says "Waiting for buyers" instead of "100% of sample".
- The weekly summary no longer gives a paused test an estimate ("too early to call"), and marks a variant the guardrail switched off.
- After the guardrail switches off all but one variant, the Breakdown by group no longer corrects for the switched-off variants, and the explainer no longer describes several comparisons.
- Days are counted by the site's clock, so a test that ran a week across a daylight saving change shows 7 days, not 6.
- Changes to a test are made one at a time. When two people, or a person and the scheduled check, the safety guardrail or "When a winner is found", changed a test at the same moment, each saved the test as their page had loaded it:
  - Resuming a test on a page opened before it ended started it running again.
  - Two tests on the same page could both start.
  - A manual pause straight after the guardrail's dropped the guardrail's reason.
  - A test moved to the trash could still be ended.
  - Restoring a test someone had just deleted permanently showed an error page.
  - Pausing or ending on an older page could switch back on a variant the guardrail had just switched off.

  Each change is now checked against the test as it's saved. The second one says what happened ("This test has already ended", "This test is in the trash") and changes nothing.
- Two people saving a test's settings at the same moment no longer both save: the second is told someone else saved it first. (Saving a form opened before someone else saved was already refused, but not when both saves arrived together.)
- A test that never started (a draft, or one waiting for its start time) can no longer be ended; the control panel never offered it, but a forged request was accepted, and could publish or show the variant.
- An end time that has already passed can no longer be saved. A draft saved that way started and ended in the same minute, with no visitors and two emails.
- A test restored from the trash after its start time passed no longer starts by itself at the next check: the start time is cleared, as a restored running test comes back paused.
- Switching ABTestCraft off and on again no longer stops running tests on pages cached by Blitz. While it was off, Blitz cached its pages as the original, and once it was back on, those copies were served without running Craft, so the test assigned and counted nobody on them until the cache was cleared. Running tests' pages, and pages showing a winner to everyone, are now cleared from the cache when ABTestCraft is switched on or off.
- A test's settings page no longer shows an error after the test's site is deleted; it says the site has been deleted.
- In a **Use a different entry** test, a grandchild of the tested page (or a page further down) no longer shows the variant entry as its own parent for variant visitors. Only the tested page's direct children get the variant as their parent; deeper pages keep their real parent, whose parent is the variant. The same applies while a winner is shown.
- A browser prefetching or prerendering a tested page (Chrome's speculation rules, `<link rel="prefetch">`, Firefox's link prefetching) no longer assigns a version or counts the visitor before they've opened the page. It gets a `410` with `Cache-Control: no-store`, which browsers drop, and the page is loaded normally when the visitor opens it. A prerendered page also no longer reports a Page Visits goal until it's shown.
- `HEAD` requests (link checkers, monitors) to a tested page are no longer assigned a version or counted.
- Bluesky's and Mastodon's link previews, Iframely and Google's page renderer are now treated as bots.
- Page Visits goals now count on sites with `omitScriptNameInUrls` off, where Craft's links (and so the visitor's address) are `/index.php?p=thank-you`, and for addresses with a trailing slash (`/thank-you/`, as on sites with `addTrailingSlashesToUrls`). Neither matched a goal for `/thank-you`, so the goal never counted.
- Singular and plural wording ("About 1 day left", "1 visitor"), and thousands separators in emails.
- Revenue lift ranges whose two ends round to the same value ("likely -100% to -100%", for a variant with visitors but no buyers yet) are no longer shown: on the results page, in its revenue table, or in emails. The conversion-rate chart's scale no longer goes past 100%.
- People who can manage tests can now open the Tests list and results pages; they needed **View test results** as well, and got a 403 without it. They also get the dashboard widget and **Email me**. The permission screen says so.
- The **Settings** link under ABTestCraft is only shown to admins. Craft only lets admins open plugin settings, so everyone else got a 403.
- Starting a paused test says "Test resumed.", not "Test started."
- Adding or removing a goal is no longer also recorded in the test's History as "Goal settings changed". That line is now kept for changes to a kept goal's settings.
- A **Use a different entry** variant that's moved under the original page in the structure no longer stops a running test being paused or ended. That check now applies only to draft tests.
- A test that can't be saved because the original page is missing now says "Original Page cannot be blank", matching the form's label.
- Saving a test from a request without a name or handle gives a validation message, not an error page.
- Adding a note to the History or creating a share link no longer gives an error page when it fails outside the results page's own buttons.
- On a French (or other non-English) site, a shared results page and the unsubscribe page now show numbers and currency formatted the English way, to match their English text, and say `lang="en-US"`. They mixed "60,75 €" and "1 000" with "33.8%".
- A shared results page and the unsubscribe page no longer get SEOmatic's title, social and hreflang tags. Tables in a printed results page no longer run off the edge of the page.
- Two visitors converting at the same moment no longer occasionally log a database error from the conversion rate limit, and the limit's count no longer misses one of them.
- Diagnostics now hide IP addresses (IPv4 and IPv6) and UUIDs in log lines wherever they appear, including next to underscores. Times with seconds are no longer mangled.
- Accessibility: the **Start test** button is disabled for keyboard and screen reader users too when the test has no goals, and says why. The Start, Pause and Delete buttons work with the Space key. The Breakdown tabs support Home and End. Tables that scroll sideways (the Tests list, the trash, the Revenue table) can be scrolled with the keyboard and are labelled. History's "Add a note" buttons say which event they belong to. The trash table's headers are marked up as headers, and the link on the Emails settings note is underlined.
- The dashboard widget sorts tests by name ignoring case, and writes the day count with a thousands separator.
- Amounts in emails are formatted the English way, to match their text. An email sent during a visit to a French site gave "2,90 $US".
- The scheduled-end email's planned sample, the guardrail's visitor counts and the number of days in emails have thousands separators.
- The weekly summary gives a scheduled start's time zone ("Dec 20, 9:00 am PST").
- Diagnostics name SMTP as "SMTP" (it said "Esmtp"), and say when the **Send Weekly Summary** setting isn't used because the Emails page's switch has been saved.
- Updating from 1.0.x keeps each goal's conversions. 1.0.0 recorded only a visitor's last conversion, so a visitor who tapped the phone link and then the email link was counted for the email goal only, and the update's per-visitor rebuild dropped the phone conversion from that goal's results. The update now uses 1.0.0's daily counts for each goal where they're higher (except with **All conversions** counting, where those counts include repeats, whether it's set in the settings or in `config/abtestcraft.php`). A visitor who went back and forth between two goals in 1.0.x is counted more than once for them, as 1.0.x's records can't tell that visitor from several.
- Uninstalling ABTestCraft removes its dashboard widget (left behind, it showed as a missing widget) and its jobs waiting in the queue (which could only fail).
- Installing ABTestCraft where its tables are left from an earlier install (one that stopped part way on MySQL, or the plugin removed without uninstalling) no longer fails with "table already exists". Empty tables are replaced. If they still hold tests, installing stops and says how to keep or remove them.
- On a page with a running test, Craft's `{% cache %}` blocks showed every visitor the version that was cached first, as they're stored by URL and both versions share it. They're now rendered for each visitor on tested pages (and on pages showing a winner to one group). Other pages keep their caches.
- On Craft Cloud without a cron job, a test that started on schedule during normal traffic left its page in Cloud's cache, so it ran without anyone being assigned until the cache expired (up to a day). The check during traffic now runs before Craft Cloud sends the request's cache purges. Starting from the control panel, or from `abtestcraft/tests/run-scheduled` on cron, wasn't affected.
- When Craft Commerce is installed but switched off, ABTestCraft's notices, the weekly summary and diagnostics say "Craft Commerce is switched off", not "isn't installed".
- A results page builds a test's numbers once, not three times (its Get help panel built them again for each of its two versions of the diagnostics). A test judged on revenue with 300,000 visitors and 100,000 orders now opens in about half the time.
- Ending a test that has already ended is refused with "This test has already ended. Reload the page to see how it ended." Clicking **End test** on a results page opened before the test's scheduled end (or before someone else ended it) used to end it again: a second "Ended" in the history, a new end date, and the earlier winner and choice to show it replaced. Two endings at the same moment no longer both go through.
- Saving a test's settings from a page opened before someone else saved them is refused, with a message to reload: it used to undo their changes without a word, since the form sends every setting as it was when opened.
- For someone who has chosen their own time zone in their Craft account, the results page's daily revenue chart counted orders by their date instead of the site's, and the weekly summary could go on the wrong day when the scheduled check ran during their visit to the control panel. Cancelling an order or changing its status in the control panel now takes it off the site's date it counted on, and diagnostics name the site's time zone (and theirs, if different). The update from before 1.2.0, run from the control panel, rebuilds daily stats by the site's dates too.
- A hypothesis, variant description, learnings or note longer than 16,000 characters is refused with a message under the field (the boxes stop there too). On MySQL a test or its learnings gave "Couldn't save" with nothing to say why, and a note gave a database error. A test that can't be saved for another reason now says the error is in Craft's logs.
- Phone, email, form, download and custom-event conversions are counted on sites with their own `actionTrigger` or installed in a subfolder. The page script posted them to `/actions/abtestcraft/track/convert` whatever the site's action URL, so on those sites they were never counted. It now uses the address Craft gives, as page-visit goals already did.
- The test form's Safety guardrail section says its email goes to everyone who gets ABTestCraft emails, with a link to the Emails page. It said only the Notification Emails in the settings got it, as before 1.9.0.
- Someone who can manage tests but can't edit a test's page (on another site, say) no longer gets buttons that only fail: the results page offers pausing and ending, with a note saying who can resume it or show or publish a variant, and the test form says that saving or starting it needs someone who can edit the page.
- The **ABTestCraft** item in the control panel's menu is only shown to people who can open its pages. Someone with **Access the control panel** and **View test results** but not **Access ABTestCraft** got a 403 from it.
- When the plugin's settings can't be saved because the confidence threshold is out of range, the settings page shows the message instead of an error page (its example table used the refused value). The **Smallest change worth detecting** field and the on/off switches now show their own messages.
- A value sent as a list where one value belongs (a hand-made request, never the plugin's own forms) gives a validation message instead of an error page, on the test form, the Emails page, the results page's notes, learnings and **End test**, and the plugin's settings.
- For someone whose Craft account formats numbers another way (French, say), ABTestCraft's control panel pages showed counts that way ("4 402 visitors") beside rates the English way ("35.84%"). Numbers and amounts on these pages, the dashboard widget and the settings page's examples are now all formatted the English way, like their words and like ABTestCraft's emails and shared pages. Dates still follow the person's settings.
- Screen readers now hear what the results page's two charts show (each version's conversion rate, or revenue per visitor, at the start and end, and the new visitors each version got) instead of skipping them. Every day's figures are still in the Daily figures table.
- On a phone, the Tests list's tabs wrap instead of pushing **Trash** off the screen, a test's share links stack so **Revoke** stays on screen, and the results page's goals table and the settings page's example table scroll sideways instead of widening the page.

- In **Use a different entry** tests, `entry.url` and `entry.parent.url` gave the variant entry's own address instead of the tested page's, so links built from them (canonical tags, breadcrumbs) pointed visitors to the variant's URL, a 404 when the variant entry is disabled as the README suggests.
- With Blitz, the whole cache was cleared again and again: the page script's fingerprint was worked out differently in control panel requests and on the front end, and the once-a-minute check runs in both.
- A visitor whose test cookie outlived their visitor cookie (or whose test's handle was reused after the old test was deleted for good) kept their version but none of their conversions counted. They're now linked to a visitor record, or assigned again.
- Child pages added in the control panel during a **Use a different entry** test (or while its winner is shown) weren't given the variant as their parent: a new entry is a draft until it's first published, and publishing it fired no event the plugin listened to.
- On a multi-site install, moving an entry in a structure updated child-page mapping only for tests on the site selected in the control panel.
- An editor looking at the original of a page that shows a winner (`?abtestcraft=control`) could get that page cached by Blitz, so visitors then saw the original.
- **Only the tested page** form goals didn't recognise a tested page whose address has accented letters.
- `ABTestCraft.trackConversion()` called by the page's own scripts before the tracking script had loaded did nothing. It's now defined at the top of every page and sends what was asked for once the tracking script loads.
- Form goals set to **Thank You Page Redirect** missed forms whose own script cancels the submit and sends the form itself after its checks (reCAPTCHA v3, jQuery Validate).
- **Any page of the site** goals counted clicks and forms on the install's other sites too. They now count on the test's own site only.
- With **All conversions** counting, an Advanced-mode Freeform AJAX form counted each submission twice.
- **Added to cart** counted every cart update (a quantity changed in the cart, a coupon added) as an add. It now counts an item added, or more of one.
- Refunds, order edits and status changes made while a test was paused were never applied to its results.
- An order completed by someone **Exclude control panel users** leaves out, who logged in after their cart was linked (an editor testing checkout), was counted.
- With a tax rate that's included in prices and also applies to shipping, **Products after discounts** revenue left out the shipping's tax twice, so it was too low.
- A variant draft taken from behind the page (an existing draft chosen as the variant, or an ended test's winner shown after the page was edited) showed the page as it was then. Held drafts are now brought up to date with the page, as Craft does for drafts.
- Craft's "Couldn't apply draft" message and the entry editor's notice told editors to end a test that couldn't be ended (one not started yet, or in the trash). They now say what to do for the test's state.
- Saving a test's settings after its variant draft was deleted (in another tab) gave a database error.
- The no-recipients warning wasn't shown when both optional emails are off, though a test's safety guardrail and schedule emails still went to no one.
- On the Tests list, someone who can only view results got an error clicking a not-started test's name. It's no longer a link for them.
- The dashboard widget offered **Resume** to people who can't edit the test's page, which was then refused. It's shown only to people who can resume the test.
- The planned sample's progress was rounded, so a test at 99.7% said 100% beside "Too early to call". It's now rounded down.
- A revenue comparison showed confidence with fewer than 10 visitors in a version (the README says none below 10).
- The Tests list, the CSV export and the `stats` command gave an ended test's best variant's change, not that of the winner recorded when it ended.
- The `stats` command's split warning gave only the first variant's share in an A/B/n test. It now lists every version's.
- The safety guardrail's note on the results page said it pauses the test when it's set to end it.
- The winner email for a test the original won showed the variant's change (below zero) without saying whose it was.
- A test's first day said "Day 0", and on the Tests list an ended test's confidence wasn't marked provisional when its sample wasn't reached.
- A conversion whose second database update failed released both of its claims, so a retry counted the first update again.
- Advanced-mode form goals set to **Success Message Appears** now notice a message shown by removing its `hidden` attribute (common in hand-written AJAX forms), and a message fixed on screen (a toast). Neither was ever counted.
- **Page Visits** goals now count addresses with letters outside ASCII (`/über-uns`, which browsers send encoded), and addresses longer than 2,048 characters (long ad or mailing tracking links), which were dropped.
- A click on a link to another site no longer counts for a **Page Visits** goal written as a path. A goal of `/` counted a click on any outside link (to Facebook, say), and `/landing` a click to `partner.example/landing`. A click to another site counts when the goal is that page's full address.
- Form goals set to **Thank You Page Redirect** count when the visitor reaches the thank-you page after submitting, not when the form is sent, so a submission the server turns down (the form shown again with its errors), or one the page's own script cancels, no longer counts.
- The 95% ranges use Wilson's method. They said "0% to 0%" for no conversions from 500 visitors and "100% to 100%" for 3 of 3 (with no range drawn), and were too narrow with few visitors.
- In the Breakdown by group, a group whose original had no conversions always said "No clear difference", however clearly a variant converted.
- A variant with no visitors yet no longer shows a -100% change, or "converting about the same": it says it has no visitors yet.
- The goals table's change matches the result (+24.69%, not +24.6%), and the winner email and the dashboard widget give it to two decimals. Diagnostics round confidence down, as everywhere else (it could say 100%).
- With every variant switched off by the safety guardrail, the headline confidence is that of the comparison, not 0.0%.
- The CSV export and the `stats` command give an ended test's recorded winner, so a test the guardrail ended says the original won, not "None".
- A test paused across a daylight saving change counts its days right. A test that ran March 30 to April 13 in Auckland, paused over the April change, showed 11 days instead of 12.
- For someone whose Craft account is set to another time zone, a test's run dates ("Ran 8 days, Dec 1 to Dec 9"), its Started and Ended times on the settings page and the breakdown's "counted from" follow the site's clock, as its day count and charts do. They could be a day out.
- The Tests list writes days left with a thousands separator, and screen readers no longer hear the variant's name twice in the dashboard widget.
- On Craft 5.9 and later, moving a page under a tested page (or away from it) now updates which child pages follow the test. Craft changed the event a move fires, so moves were missed.
- A variant entry deleted and then restored from the trash keeps its child pages following the visitor's version, and deleting a page between the tested page and a deeper page updates the deeper page's place.
- Child pages of a tested page are mapped in one transaction, and pages added or moved under a tested page are cleared from Blitz and Craft Cloud afterwards, so none is cached without the test.
- On a variant entry shown at the original's address, `entry.children`, `entry.parent`, `entry.level` and `entry.localized` are the original page's, and `entry.children` is an element query again (`entry.children.limit(5)` failed). On a child page, `entry.parent.children` lists the original's child pages, not the variant's own, and `craft.abtestcraft.getParent()` returns the variant only for the page whose parent it is.
- Editing a variant entry shown to everyone now refreshes the page in Blitz, which skips disabled entries.
- Switching ABTestCraft off and on by a project config deploy clears its tests' cached pages, as switching it in the control panel does. Pages cached while it was off kept being served without the test.
- `?abtestcraft=control` and `?abtestcraft=variant` are never answered from Blitz's cache.
- Changing Craft's `actionTrigger` refreshes Blitz-cached pages, whose page-visit script still posted to the old address. A clear that failed is tried again at the next check.
- With **Require Consent** on, a visitor with no record of a choice (Safari deletes cookies set by JavaScript after 7 days) no longer loses their test cookies, which counted them again as new. Only a "no" removes them.
- A visitor who lost their visitor ID cookie but kept a test's cookie is counted as a visitor, so a version can't have more converted visitors than visitors. The visitor ID and the "in a test" cookie are renewed with each test's cookie.
- **Page Visits** and thank-you addresses entered without their leading slash (`thank-you`) now match.
- A **Page Visits** goal naming another site's page loads the tracking script on every page when goals count on any page, so clicks to it count.
- A thank-you page on the form's own address with a query string (`/contact?sent=1`) counts only with that query string, not when the form is shown again after an error.
- **Success Message Appears** checks every element matching the selector, not only the first. Freeform AJAX forms with **Thank You Page Redirect** count once with **All conversions**, and not at all with **Track Form Submissions** off.
- `ABTestCraft.trackConversion()` called before the page's tests had loaded also counts for tests that start later on the page (goals counted on any page).
- Preview links and `?abtestcraft=` no longer send the page-visit beacon, which counted the visit in the version the person was really in.
- An editor who can't view another user's drafts can save a test whose variant draft is someone else's. The variant draft was replaced by a new one (dropping the winner shown to everyone on an ended test).
- A started test can't be switched between **Change this page** and **Use a different entry**, which left it without a variant.
- Publishing a variant other than the one shown to everyone releases the winner's draft, which still said the test held it.
- Revenue with tax included in prices, taxed on the order total, no longer takes the tax on shipping off twice.
- Refunds, cancellations and order edits made while a test is in the trash are applied (it can be restored and resumed).
- An editor who logs in after adding to the cart, then completes the order somewhere their session isn't (a payment webhook, the control panel), isn't counted.
- When a database error inside ABTestCraft is handled on PostgreSQL, the page's own transaction keeps working; it could fail with "current transaction is aborted".
- Upgrading from 1.0.0 can run again after stopping partway on MySQL (its visitor-goals migration failed every retry).
- A Matrix block the variant draft edited, in a single save, stays in the variant when the page removes it. It was removed from the variant too, so publishing the variant later dropped it from the page.
- On a **Use a different entry** variant, `entry.siblings` lists the original page's siblings; it listed the original page itself too.
- With a cache that keeps nothing, the rules check after a conversion runs at most once a minute per test, and one check is queued for a test's new orders. They ran, or were queued, for every conversion and order.
- Diagnostics shows how many ABTestCraft emails are waiting in Craft's queue, and whether Craft runs the queue by itself.
- Pausing a test that's already paused says so; it said only "Could not pause test."
- A visitor's first page view sends the visitor ID cookie once; it was sent twice.
- A refund of what was paid beyond an order's value no longer comes off its revenue: removing an out-of-stock item from a paid order and refunding it counted the item twice, and refunding a payment taken twice left the order worth nothing.
- Where tax included in prices is removed (a buyer abroad, or a valid VAT ID), the tax removed from shipping is no longer taken off the products' revenue.
- With Google Consent Mode defaults for a region (`denied` for the EU, `granted` elsewhere), visitors in that region who hadn't chosen were taken as having consented and put in tests. A default now counts only when the page sets none for a region, and never over a stored choice.
- A visitor who withdraws consent on a page without a test loses ABTestCraft's cookies on their next page view. The page script stopped calling in, so the visitor ID and test cookies stayed until a tested page.
- On MySQL, when a deadlock rolls back a checkout's or an entry save's whole database transaction while ABTestCraft records its part, the error now reaches Craft or Commerce, which report it. The rest of the work was saved without what came before the deadlock, and the save reported success.
- On Postgres, a lock held on ABTestCraft's tables (a long migration, a backup) no longer makes every page wait for it. The plugin's queries give up after 2 seconds and the page shows without the plugin, as for any other failure.
- `craft.abtestcraft.getChildren()`, `getParent()` and `isVariantEntry()` no longer give visitors an error page when the plugin's tables can't be read. The **A/B Tests** dashboard widget no longer breaks Craft's Dashboard then, and switching the plugin on no longer shows an error.
- Saving the plugin's recent problems (for **Copy diagnostics**) can no longer undo an entry or order save on Postgres when it fails.
- Blitz no longer caches a tested page whose template turns Blitz's caching on (`craft.blitz.options({cachingEnabled: true})`), which served one visitor's version to everyone.
- Deleting the first variant's entry of a **Use a different entry** test (a loser, once another variant runs on or is shown to everyone) no longer takes the original's child pages out of the test.
- After ABTestCraft is switched back on, pages Blitz or Craft Cloud cached while it was off are cleared (they had no tracking script, so goals counted on any page weren't counted there), and child pages moved while it was off are mapped again.
- A block inside a block (Matrix in Matrix) that a variant draft edited is no longer removed from the variant when the page removes it, and publishing an ended test's draft keeps a block the variant edited.
- A **Use a different entry** variant's `entry.localized` is an element query again (`entry.localized.siteId(2).one()` in a language switcher), and `craft.abtestcraft.page(entry)` gives the page an entry stands for, for templates that look the page up by its ID.
- After restoring a database backup, visitors who first came after the backup keep the version they saw, and are counted again; about half were switched to the other version. Each test's cookie now holds the version, then a dot and a short code for the test (`variant.0a1b2c3d4e5f`), so the plugin can tell a restored test from a new test that reuses a deleted one's handle. Cookies set before 1.10.0 still work, for tests that were running before the update, including for visitors whose visitor cookie has since expired (1.9.0 didn't renew it).
- `ABTestCraft.setConsent()` called before ABTestCraft's script has loaded (a consent banner that answers first) is no longer lost; the choice is applied when the script loads.
- A visitor whose visitor ID cookie is gone, but who still has a test's cookie, is put back in that version only if the cookie is for this test and the version still gets visitors. A cookie for a version that was stopped, or one left from another test, put the visitor in a version the test no longer shows.
- Showing a paused test's winner now clears the child pages from Blitz and Craft Cloud once their queued mapping has run, so they don't keep the version cached before.
- A **Change this page** test no longer clears or maps again the pages below its page when one is moved. Only a **Use a different entry** test reaches the pages below its page.
- A **Change this page** test whose variant edited a group block (its title, a block inside it, or a block added to it) keeps the whole group, in its place, when the page removes it. The blocks and addresses inside that the variant hadn't edited were deleted with the page's group, so the variant showed an empty or partial group, and publishing the variant put that on the page. Publishing or deleting the draft leaves the page's earlier revisions as they were, including after the page is reverted to one of them (the page's next edit changed that revision too), and when two pages' groups are kept at the same moment (one page's record of its group was lost).
- Two saves of a page in the same second (an import or a script) that both edit a block the variant draft also edited now both reach the draft. The second was missed, and publishing the variant put the page's older text back.
- A custom consent cookie whose name has a dot in it (`site.consent`) now grants consent. PHP stores such a cookie under an underscore, so the server never found it.
- A consent banner's cookie that records a "no" now withdraws consent given earlier through Google Consent Mode or `ABTestCraft.setConsent()`.
- A tested page whose template ends in an error (`{% exit 404 %}`) now shows Craft's error page to every visitor, counted once. Variant visitors got the variant's template without its variables (an error in production), and every visitor was counted twice.
- On MySQL, the plugin's own queries also wait at most 2 seconds for a lock on its tables. A lock held there (a backup without `--single-transaction`, `LOCK TABLES`, a long migration) made every page, tracking request, checkout and entry save wait for it, up to 50 seconds for a row lock and without practical limit for a table lock, and other shoppers' add to cart could fail while one waited.
- Switching ABTestCraft off and on by a project config deploy now clears the tested pages from Blitz and Craft Cloud and maps child pages again, as switching it in the control panel does. Pages cached while it was off kept being served without the test.
- A purchase that couldn't be counted (the plugin's tables locked) is counted on the order's next save. The order made its visitor a buyer in the revenue results but never counted in the Purchases goal.
- On Postgres, the 1.10.0 update builds its new index on the orders table without blocking it, so an order completed during the update is counted.
- The recent problems in Diagnostics are no longer replaced by one request's when reading them failed (the plugin's tables locked).
- A **Change this page** test can start on a page above a page with a running **Use a different entry** test, whichever starts first. Its child pages aren't in it.
- A **Use a different entry** test's variant entry moved below its original page after the test started is no longer treated as one of the original's child pages. Visits to its own address were assigned and counted.
- A page below a **Use a different entry** test's original that's added to the test's site later now follows the test once it's saved. It wasn't mapped until the test's pages next changed.
- A page moved out of a tested page's structure with **Move to** (another section, Craft 5.3 and later) no longer follows the test.
- Changing **Don't count orders with these statuses** (on the settings page, by a deploy or in `config/abtestcraft.php`) now applies to orders already in running and paused tests, in a queued job so a large store's settings save isn't held up. An order already Cancelled kept counting after Cancelled was ticked, and one in a status that was unticked stayed left out.
- ABTestCraft switched off without a plugin event (Craft's `disabledPlugins` setting, or a deploy with its package missing for a while) is now noticed once it's back: a running test's page (the tested page, its variants' pages or the pages below it) found in Blitz, or a page showing a winner cached without ABTestCraft's page script, means it was off, so the next check clears what was cached meanwhile. Blitz kept serving those pages as the original.
- Installing and uninstalling ABTestCraft clear Blitz and Craft's caches. After uninstalling, cached pages kept the page script (posting to actions that no longer exist) and a winner shown at the original's address; after reinstalling, pages cached while it was gone had no page script.
- A **Change this page** variant draft opened on another of the page's sites no longer says visitors are seeing it. The test runs on its own site only; the notice now says that, names the fields that site shares with the test's site (saving those changes the variant there too), and says that publishing the variant publishes that site's version too. The test's history notes an edit made there only when it changed a shared field.
- An order completed while ABTestCraft's tables were locked (by a long report, a backup or a migration) is counted on the order's next save, as the README says, on the day it was placed, and also when it was counted in another of its visitor's tests. Its link to the visitor was removed before counting failed, so it never was. Likewise a refund made then, and an order whose conversion couldn't be counted no longer stays marked as the buyer's purchase.
- The 2-second limit on waiting for a lock now also lowers a longer `lock_timeout` a Postgres site sets itself (only none was lowered), applies to a read replica (Craft's `replicas` setting), and covers the Dashboard widget.
- The test form's forms list says forms count where **Count goals on** says, as they have since 1.7.0. It said unticked forms count only on the tested page.
- A test decided on its first day says "after less than a day" on the results page and in the email, not "after 1 day" and "0 days".
- `abtestcraft/tests/list` widens its handle column for long handles, which ran into the name.
- On MariaDB 11.6 and later, adding to cart on a busy site no longer fails. Counting the add inside the cart's save conflicted with page views counting at the same moment ("Record has changed since last read", from MariaDB's snapshot isolation, on by default since 11.6), and MariaDB then undid the whole save. Counting orders, adds to cart, refunds and status changes now waits until Commerce's save has finished, which also stops a deadlock between the two failing the save on MySQL.
- A **Change this page** variant that reorders the page's blocks (Matrix, at any depth) on a multi-site page keeps its order when the page is saved. Craft records the change on the test's site only, but the blocks' order is shared by every site, and its merge on another site put the page's order back, so variant visitors saw the original's order.
- A visitor whose first two views of a test arrive at once (two tabs, say) gets the same version in both. The second view's record clashed with the first's, so that page showed without the test, and an error was logged.
- While an update waits for `craft up`, a request reaching Craft no longer runs ABTestCraft's once-a-minute check. The check emptied Blitz for the changed page script, so the whole site was served Craft's "being updated" page until the update ran.
- An editor using Craft's **Log in as** to try the site as a customer is left out like other control panel users. They were counted, and so were their test orders.
- On an environment without admin changes (production), the settings page's **Get help**, **Copy diagnostics** and **Help** buttons work. Craft's read-only view had disabled them with the settings. A saved value that isn't valid there says to save the settings where admin changes are allowed.
- Saving a variant draft with entries in a CKEditor field is no longer recorded in the test's history as an edit of the original page. CKEditor saves those entries again, including the ones the draft shares with the page.
- A new visitor whose count failed (today's stats locked by a long report, say) is counted on their next visit. They were shown the test and recorded, but never counted, so the test's conversion rates and revenue per visitor came out too high.
- Importing many pages below a tested page with more than 50 child pages queues one mapping job, not one per page, and no longer clears the test's pages from Blitz and Craft Cloud for each page.
- Orders and carts another plugin or a payment gateway saves in a queue job are no longer credited to whichever visitor's browser runs the queue (Craft's `runQueueAutomatically`, on by default). They counted for that visitor's version, or not at all if that person is left out of tests.
- An order counts only in the test of the person who placed it, and as it's saved in the end: a status changed while another change is being handled is respected, and a cancellation ABTestCraft missed (its tables locked) is put right on the order's next save.
- On a tested page that sets a CDN's own cache headers (`CDN-Cache-Control`, `Surrogate-Control`, as Craft's `{% expires %}` tag does on Craft Cloud), those now say private too, as `Cache-Control` already did. A CDN could keep one visitor's version and serve it to everyone.
- With Blitz, copies of a tested page cached at its address in capitals (`/About`) are cleared with the page. A winner first shown while Blitz is switched off replaces the original once Blitz is back on.
- A **Change this page** variant that reorders the page's blocks keeps its order when it's published, shown to everyone or chosen again after the page was edited once the test had ended, and for blocks inside a group.
- A change to one of the page's blocks saved by itself (from the element index's or a card's own editor) reaches the variant draft right away, not at the page's next save.
- On Postgres set to a stricter isolation level (`repeatable read`), visitors and conversions arriving at the same moment are no longer missing from the daily counts.
- On MySQL and MariaDB, the Breakdown by group keeps the revenue of campaigns whose names differ only by an accent or an emoji with the visitors it counts them with.
- On a MySQL database connected without full emoji support, a visitor whose `utm_campaign` has an emoji takes part in the test. The emoji is stored as its short name (`:tada:`).
- The page-visit request makes a handful of database queries however many tests the visitor has been in. It made 4 to 6 for each.
- Withdrawing consent with Google Consent Mode or `ABTestCraft.setConsent(false)` removes ABTestCraft's cookies about half a second later. The visitor ID and test cookies stayed until the visitor's next page view.
- Google Cloud, Azure and Envoy health checks are now treated as bots.
- A consent cookie name, OneTrust group or excluded order status that isn't valid is now pointed out on the settings page and in Diagnostics. (It's still used as it is: the default could count visitors who didn't agree to it.) `excludedOrderStatuses` in `config/abtestcraft.php` can also be text, with commas between statuses; text was ignored.
- The weekly summary lists each ended test once. It looked back exactly seven days from when it was sent, so a test could be in two summaries, or in none.
- A winner shown only to the visitors its test was for is described that way in the weekly summary and the entry editor's notice, not as "shown to everyone".
- The entry editor's notice on a paused test's page says visitors see the original. It said some see the variant.
- The results page gives no time left for a test judged on purchases while Craft Commerce is off, as the Tests list does.
- Choosing another draft as a running test's variant is now recorded in its History. The draft it replaces is named "(replaced)", not "(ended)".
- Dates in History show in the reader's own time zone, not that of the person who made the change, and a note keeps the day it was given for people further west. (Changes recorded before this update keep their text.)
- Saving a test's settings no longer moves a start or end time an hour earlier when it's in the hour that repeats as the clocks go back.
- "Started today" goes by the calendar day. It showed for 24 hours.
- Times in Diagnostics and the audit log name their time zone.
- The dashboard widget shows a test the safety guardrail paused, however many tests are running. With more than eight it was left out.
- Restoring a test that was deleted for good in another tab, or pausing one that's in the trash, goes back to the Tests list with a message instead of showing an error page.
- With several variants, one that did clearly worse than the original is named when none won. The results page, the shared results and the list said any version was a reasonable choice, and the emails said there was no significant difference.
- The safety guardrail no longer stops a harmless variant on an uneven traffic split. With 10% of visitors seeing the variant and a 1% conversion rate, about 1 test in 15 with two identical versions was paused. On an uneven split it now needs more visitors to act.
- A goal added to a running test, together with a changed traffic split, no longer gives a false winner. Visitors from before the goal count as not converted on it, and one version had more of them. The results page, list and emails now say the result can't be trusted, no winner is called, and the safety guardrail doesn't stop a variant for that goal. The test form says what adding a goal to a running test does.
- An ended test shows the confidence and change of the variant recorded as its winner, and says so when the numbers give another winner. It showed the leading variant's, so a variant that did 20% worse could read "The variant won. 99.9% confidence".
- The likely range of a winner's revenue per visitor no longer includes a loss.
- Conversion rates under 0.01% show four decimals ("0.0033% against 0%", not "0% against 0%"), changes are rounded the same way everywhere, and currencies with three decimals keep them in the export.
- The results chart's scale is readable for currencies with large amounts, such as the Vietnamese dong, and a day with visitors between days without any shows as a point.
- **Stop showing the variant**, or putting the test in the trash, also clears `{% cache %}` blocks made while a **Change this page** variant was shown. They kept the variant's content.
- Other cache headers a tested page might send (`X-LiteSpeed-Cache-Control`, a future `Expires`, a `CDN-Cache-Control` set outside Craft) no longer let a cache keep it.
- The order of blocks in a Matrix field inside a Content Block, changed in a variant on a multi-site page, stays when the page is saved.
- A variant keeps the content it still uses when an editor removes it from the page and Craft's clean-up runs: entries in a CKEditor field, and blocks inside a group, on sections that keep no revisions.
- A scheduled start that falls at a moment the test or the database is busy is tried again for an hour. One short lock erased the schedule, with a "couldn't start" email.
- With the history table locked, a scheduled or automatic change still sends its email, and its History item is added a little later. Both were lost.
- An order cancelled while ABTestCraft's statistics are locked is taken out of the results once they're free, and one whose count was cut off halfway is counted on its next save.
- A page saved or moved below a tested page while the test's page list is locked is added to the test by Craft's queue. It stayed out until its next save.
- A customer's cart finished by staff counts when no gateway was chosen. Commerce gives such a cart its first gateway, and when that was **Dummy** the order was taken for a test purchase.
- Staff who are in a test themselves can open a customer's cart without the order being lost to the results.
- A purchase is counted when a deadlock stops Commerce's own completion of the order and Commerce saves it again.
- An edit made by a queue job isn't put down in History to the person whose browser ran the queue, and a tested page rendered by a job is the original and counts nobody.
- A variant edited while its test is paused is noted that way in History. It said visitors saw the change right away.
- "Success Message Appears" forms: a message already on the page when the form is sent no longer counts a failed submission, and one that takes up to a minute to appear counts (it was 10 seconds).
- A multi-page Freeform form sent without a page load reports its GA4 conversion after the last page, not the first, and Easy-mode forms on pages that aren't tested report theirs too.
- A conversion the browser can't send in the background (its queue is full, or an extension refuses) is sent the ordinary way.
- Phone and email links in image maps count, and no more dataLayer events are sent after a visitor withdraws consent.
- Text typed in a test's learnings or a History note is no longer lost without a word when you leave the page or save the other one.
- The results page of a deleted site's test with a results link opens. It gave an error page.
- In a test's settings: a paused test has **Resume test** and **View results**, a scheduled one shows when it starts, and saving over changes made in your own other tab no longer says someone else made them.
- The dashboard widget says which day a test started, when that was yesterday but less than 24 hours ago, not "Started today".

### Security
- After a refused save (a forged request with any entry's ID), the test form showed that entry's title and address to someone who can't view it. The form now leaves out entries the person can't view.
- Only pages a person may save (publish) can be tested. Someone with **Manage tests** but no permission to save an entry (or edit its site) can no longer save a test on that page, start or resume it, or show its winner to everyone: being able to view it, and so make drafts of it, isn't enough. Nor can they choose an entry they can't view as a variant, or one that isn't live (disabled, or not yet posted) unless they can save it. Pausing and ending without showing a winner are still allowed, since they stop visitors seeing the variant. A new test can no longer be saved to a site the person can't edit.
- A shared results page, a client preview and the unsubscribe page always send `<meta name="referrer" content="no-referrer">`, and any other referrer meta tag is removed. SEOmatic's own tag (`no-referrer-when-downgrade`) took priority over the `Referrer-Policy` header and sent the secret link to other HTTPS sites.
- The conversion rate limit can no longer be dodged by sending a different `CF-Connecting-IP`, `X-Forwarded-For` or other proxy header with each request: it now applies per visitor per test, whatever IP address the request claims, as the setting now says. (Craft trusts proxy headers from any host unless its `trustedHosts` setting lists your proxies.) A very long header or test handle no longer fills the error log with database errors.
- Diagnostics and the plugin's list of recent problems hide secrets that a logged error might quote: Craft's security key, the database password, the mail transport's passwords and API keys, license keys, and environment variables named like passwords, secrets, keys or tokens.
- The plugin's permissions now need Craft's **Access the control panel** and **Access ABTestCraft** too, as the README says. Craft only checks those for control panel pages, so someone with **Manage tests** but neither could still save, start, pause, end, publish, share and delete tests by sending the plugin's actions directly (through the front end's `/actions/` address, for example), and could add people to the Emails page. The dashboard widget, the entry editor's notice and its **Create A/B test** item follow the same rule, and ABTestCraft's emails stop for someone whose access is taken away.
- `?abtestcraft=variant` shows a test's variant only to someone Craft lets view its draft or entry. Any control panel user could see an unpublished variant draft with it.
- A preview link's address is shown in the **Share with clients** panel only to people who can view the test's page and variants, as only they can create one. Anyone who could share could copy a preview link someone else made, showing entries or drafts they can't open.
- Starting a **Change this page** test, or showing its winner, needs rights to view and save its variant draft when it's someone else's: showing a draft to visitors publishes it. Someone who could publish the page but not open a colleague's drafts could put one live.
- Making a preview link now needs permission to view the test's page and its variants, drafts included. A preview link shows them to anyone who has it, so **Share tests with clients** used to let someone share drafts in a section they couldn't open themselves. Creating or revoking any link also needs results access, as the emails do.
- The conversion endpoint only counts goals the test has, turned on, and counted in the browser. Anyone can call it, and a made-up report of another type (a custom event, say) used to count towards "any goal", even on a test whose goals are all counted on the server (Purchases, Easy-mode forms).
- Requests anyone can send (an unknown visitor ID, a malformed cookie, the rate limit) are no longer logged as warnings, so they can't fill the plugin's list of recent problems in Diagnostics and push out real ones. The rate-limit message no longer includes the visitor's IP address, and the bad-cookie message no longer quotes the cookie.
- "Create A/B test" links (`tests/new?controlEntryId=…`) only fill in a page the person can view, so an entry's title can't be read by its ID.
- Giving a test a start time, or setting it to show its winner to everyone, now needs the same rights as starting it. When its variant was someone else's draft, a person who couldn't start the test could still schedule it, which showed the draft to visitors.
- ABTestCraft's emails link only to pages the person receiving them can open. Someone with control panel access but not **View test results** got links that gave a 403.

## [1.9.0] - 2026-12-07

### Added
- **Purchases and Added to cart goals** for Craft Commerce 5 stores. Purchases counts completed orders from visitors in the test, from any page of the site (checkout is rarely the page being tested). Added to cart counts visitors who add something to their cart. Carts are linked to visitors, so an order a payment gateway completes later still counts.
- **Tests judged on revenue.** A test with Purchases as its primary goal can be judged on revenue per visitor (recommended) or on the purchase rate, and its results show both. Revenue per visitor counts everyone in the test, buyers or not; each visitor's spend is capped at the 99th percentile, so one very large order can't decide the test. A verdict needs at least 50 buyers in each version, and the planned sample uses the spread of the original's revenue per visitor (the new-test form's estimate uses the store's orders from the last 90 days). Orders paid with Commerce's Dummy gateway are test purchases and never count.
- **Revenue that stays right after checkout:** refunds come off (never more than the order's value), orders that move into an excluded status such as Cancelled stop counting (and count again if they move out), and orders edited in the control panel after they complete count at their new value.
- Revenue on the results page (a table, a chart and the Breakdown by group), the Tests list, emails, console stats, the CSV export and diagnostics. The new-test form's "How long will this take?" switches to revenue when Purchases judges the test.
- A **Commerce** section in the plugin's settings: whether revenue is products after discounts or the order total, and which order statuses don't count.
- **An Emails page for who gets ABTestCraft emails**, which works on a live site where admin changes are off (it's kept in the database, not project config). Anyone with the new "Choose who gets ABTestCraft emails" permission (under "View results", and needing it) can add any address, with or without an account (a client, an agency), remove people, and switch the weekly summary on or off.
- **"Email me"** on the Tests list and every results page: anyone who can view results adds or removes themselves. They're emailed at their account's current address, and stop getting emails if their account is suspended, deleted or can no longer view results. Each address is on the list once, so "Stop emailing me" and the link in an email always stop the emails; an address in the plugin's settings says so, since only a developer can remove it.
- **Every email says why its recipient gets it**, and people on the list get a link to stop. The link is on the site's front end, like share links, so it works for people outside the team when the control panel is behind an IP allowlist or a login (headless sites use the control panel). It asks first, so a mail scanner opening the link doesn't take anyone off.
- **Development and staging sites don't email the list** unless it's switched on there, so a copy of the live database doesn't email real people. A site counts as development or staging when dev mode is on or `CRAFT_ENVIRONMENT` is set and doesn't start with production, prod, prd or live (so "production-eu" is live); set `productionSite` in `config/abtestcraft.php` if that's wrong. The Emails page says which this site is.
- **Notification Emails can be an environment variable**, such as `$ABTESTCRAFT_EMAILS`, so each environment emails its own people. These addresses get every email on every environment, alongside the list. The field suggests your environment variables like Craft's own settings, and checks the addresses in the variable when you save.

### Changed
- The safety guardrail, "When a winner is found" and the winner email run in a queue job after orders and carts change a test's results, so checkout doesn't wait for them.
- The tests table's old variant columns (`variantEntryId`, `variantDraftId`, `trafficSplit`) are removed. Any test without a variant row gets one from them first. **Going back to 1.8.0 after updating isn't supported.** The test model keeps read-only (deprecated) properties for them; code that sets them now gets an error. Restart any long-running queue workers after updating, as they still expect the old columns.
- The weekly summary's on/off switch moved from the plugin's settings to the Emails page. Updating keeps it on where it was on. `sendWeeklySummary` in `config/abtestcraft.php` still wins, so a per-environment value keeps working on a copy of the live database.
- The "no notification address" warning in the control panel now links to the Emails page, or suggests "Email me" to people who can't change the list.
- Diagnostics count who gets emails (never the addresses): the Notification Emails setting after resolving an environment variable, the list, whether this site counts as live, and the weekly summary (on or off, and when it was last due and whether it was sent).

### Removed
- For developers: `TestRecord::getVariantEntry()`, `Test::haveVariantsChanged()`, `Test::prepareVariantsForSave()` and `Test::validateNotDescendantOfControl()`. Use `Test::getVariantEntry()` and the test's variants instead.

### Fixed
- On sites using Craft's database cache (as Craft Cloud does without Valkey), the check during normal traffic (scheduled starts and ends, the safety guardrail, "When a winner is found" and the weekly summary) ran once and then almost never again, as expired cache rows stopped it. It now runs once a minute with any cache. Running `abtestcraft/tests/run-scheduled` from cron wasn't affected. Diagnostics name the cache.
- An email the site's email settings couldn't deliver (Sendmail on a host without a mail server, such as Craft Cloud) was counted as sent, and only Craft's own log said otherwise. Each failed email is now logged by the plugin and shown in diagnostics, which also name the email transport. Diagnostics never show email addresses, including in those errors.
- Links in emails sent from the queue or cron (scheduled starts and ends, the weekly summary, winner and guardrail emails) went to "@web/admin/…" on sites whose URL is `@web`. They now use the site's address as last seen in the control panel by an admin, so a visitor's Host header (which they can forge) no longer ends up in the links. Sites that define `@web` or `baseCpUrl` keep using it.
- `./craft abtestcraft/tests/run-scheduled` waits for a check already running during site traffic to finish, instead of running alongside it, and exits with a "try again" code if it doesn't finish within 30 seconds.
- The CSV export (`./craft abtestcraft/tests/export`) shows a campaign or source name starting with `=`, `+`, `-` or `@` as text, so a crafted link can't put a working formula in the spreadsheet.
- A variant page in the trash stopped a running test from being paused or ended.
- Headline figures could wrap in the middle of a number on narrow screens and in print.
- The results line chart was invisible on a test's first day.
- The results page's Get help line had too little contrast, and the share link field had no label.
- Accessibility: the test's Status, Started and Ended details are a description list, as in Craft's own details, instead of out-of-order headings.

## [1.8.0] - 2026-12-05

### Added
- **Several variants in one test (A/B/n).** Compare the original with up to three variants. Each extra variant gets its own draft of the page ("Change this page") or its own entry ("Use a different entry"), with an equal or custom traffic split. Every variant is compared with the original, corrected for making several comparisons (Holm–Bonferroni), and the planned sample grows to match; the best variant that beats the original wins, with a note when the runner-up is close. The results page, charts, Breakdown, shared link, PDF, CSV, emails, dashboard widget and console show every version. Variants are fixed once a test starts.
- **The safety guardrail switches off just a losing variant** in a test with several, and the rest of the test carries on (its visitors see the original, its results are kept).
- **End test dialog** for tests with several variants: pick the winner, then publish it, show it to everyone or to the test's group, or just record it. The other variants' drafts are kept as regular drafts.
- **"How long will this take?"** on the new-test form: enter the page's daily visitors and conversion rate to see the visitors and time a test needs with one, two or three variants, at your settings.
- **"How to read these results"** on the results page and shared results links: what the conversion rate, the ranges and confidence mean, why a test needs so many visitors and doesn't stop early, and how several variants are compared, with the test's own numbers.
- **Warnings where they matter:** while you type a custom traffic split that adds up to more than 100%; when changing the split of a test that has started; when ending a test before its planned sample or minimum days; when editing a variant's entry while its test runs (the entry editor now has a notice for "Use a different entry" variants too); and on the results page when a version never reaches a goal the others reach often, such as a variant using a form that isn't selected in the test's form goal.
- **Get help**, at the bottom of every test's results page and in the plugin's settings: where to ask (a GitHub issue, or email) and the docs, with **Copy diagnostics** to paste into a support request. It describes your setup and the test (never visitor data, email addresses or license keys), and can hide test names, site names, addresses and URLs for a public GitHub issue. The plugin also keeps its own log, `storage/logs/abtestcraft-YYYY-MM-DD.log`, and its last 50 warnings and errors for the diagnostics.
- GA4 / dataLayer: every event also has `abtestcraft_variant_label` ("Variant B") and `abtestcraft_test_name`, and each impression also sends GA4's own `experience_impression` event with `exp_variant_string`.
- `craft.abtestcraft.getActiveVariantLabel()` ("Variant B").

### Changed
- Emails, the console and the CSV export call the original "Original" (they said "Control").
- The "Minimum Detectable Effect" setting is now "Smallest change worth detecting", with a worked example of the visitors and time each choice needs.

### Fixed
- Deleting a test's variant entry for good (emptying Craft's trash) no longer deletes the test and its results with it; the test shows its variant as missing.
- After "Publish it", the results page and shared link say the variant was published to the page. They said everyone sees the original page and offered to show the variant to everyone.
- The results page's charts shrink again when the window gets narrower (they could push the page wider than the window).
- Confidence never shows as "100%": a result is never certain, so it stops at 99.9%.
- A test the safety guardrail paused, then ended by hand, no longer says the guardrail ended it.
- The GA4 help in the plugin's settings listed the wrong event names (`split_test_*`). The README had them right.
- The dataLayer events are no longer lost when Google Tag Manager or a consent banner sets up `window.dataLayer` after the page loads.
- The message when a page can't join a test now says when it's a page above or below it, and who a winner is shown to.
- People who can only view results no longer see New Test, Edit and Edit test buttons that led to "403 Forbidden".
- Accessibility: higher contrast for the chart axis, Breakdown tabs, Tests list counts and shared results link; links in running text are underlined; wide tables can be scrolled with the keyboard.

## [1.7.0] - 2026-12-04

### Added
- **Results by group.** A Breakdown panel on the results page shows each version's conversion rate by device (mobile or desktop), new vs returning visitors, campaign (`utm_campaign`) and source (`utm_source`). Groups are recorded when a visitor is first assigned, and later conversions are credited to them. Rows say "Too few visitors to tell" until a group has enough visitors, and only say a version is likely better or worse when the difference holds after correcting for the number of groups (Holm–Bonferroni); the test itself is still decided on its overall result. Also on the shared results link, its PDF, and the CSV export.
- **Who's in the test.** A test can be limited to some visitors: mobile or desktop, new or returning, and lists of campaigns or sources. Everyone else sees the original page and isn't counted; visitors already in a test keep their version. The results page, shared link and Tests list say who a test was for, and changes are recorded in the test's history.
- **Show a winner only to its group.** When a targeted test's variant wins, End test also offers "Variant wins, show it only to" the test's visitors (the page then isn't cached while it's shown).
- **Count goals on any page.** A new "Count goals on" setting: any page of the site (the default for new tests) or only the tested page. With any page, phone and email clicks, file downloads, form entries and custom events count wherever a visitor in the test completes them, including on cached pages. Tests created before this version keep counting exactly as before until you choose.

### Changed
- Changing consent settings in `config/abtestcraft.php` now refreshes Blitz's cache within a minute, as saving them in the control panel already did, so cached pages never keep a script with the old consent settings.
- The script on every page now also sets a first-visit cookie (`_abtestcraft_first`, the time of the first visit, no ID) for "new vs returning", following consent mode like the plugin's other cookies. Updating clears (and purges) Blitz's cache once so cached pages get the new script; Craft Cloud clears its cache on every deploy. With another CDN, purge it once after updating.

## [1.6.3] - 2026-12-04

### Changed
- The control panel, permissions, settings and notification emails now say "A/B test" throughout. Some places still used "split test", the plugin's old name: the Tests page heading and breadcrumbs, the "Manage A/B tests" permission, the Google Analytics settings, and every email subject (for example "A/B test 'Pricing headline' has a winner"). If you filter these emails by subject, update the filter. Log messages no longer say "split test", and warnings in the log and the browser console start with "ABTestCraft:".

## [1.6.2] - 2026-12-04

### Fixed
- On Craft Cloud, a page that Cloud had cached before its test started kept being served from the cache, so the test ran without anyone being assigned (for up to a day, or until the entry was saved). Starting a test, changing its pages while it runs, and starting or stopping showing a winner now invalidate Craft's caches for the tested page, its child pages and the variant entry, the same way saving those entries does, so Cloud drops its copies. This also clears Craft's own `{% cache %}` blocks for those pages. On 1.6.1 and earlier, save the tested entry after starting the test.

## [1.6.1] - 2026-12-04

### Changed
- The help text under **Variant Page URL** in the test form now says “Visitors aren’t sent to this URL: they see this entry at the original page’s address.” instead of using the word “control”.

## [1.6.0] - 2026-12-03

### Added
- Same-page tests: a test's variant can now be a draft of the original page (**Change this page**, the default for new tests) instead of another entry. Saving the test creates the draft, **A/B test variant: *test name***, which variant visitors see in place of the page. Edit it in Craft's own entry editor, with Live Preview; changes reach variant visitors right away.
- Saving the original page during a test merges its changes into the variant draft, except in the parts the variant changed.
- While its test is on, the variant draft can't be applied or deleted in the entry editor, and its name and notes are kept. The entry editor shows a notice on the variant draft, on the tested page and on the page's other drafts.
- **Variant wins, publish it** in the **End test** menu applies the variant draft to the page, with a revision note. A test that ends another way leaves a regular draft, which the results page can publish or delete.
- **Create A/B test** in the entry editor's action menu starts a test on that page.
- A test can use an existing saved draft of the page as its variant.
- The History panel records variant draft edits, publishing and deleting.

### Changed
- The test form starts with the choice between **Change this page** and **Use a different entry** (the variant entry, as before).

## [1.5.0] - 2026-12-03

### Added
- When a newer version of ABTestCraft is out, the Tests page shows admins a note: how many updates there are, whether one is a critical fix, a link to what's new, and an **Update** button that starts Craft's updater where the site allows updating from the control panel (or a renewal link, when the license's year of updates has ended). It can be hidden until the next version, and it only reads the update info Craft already has.

### Changed
- New tests can be created whatever Craft says about the license. Before, an invalid license, one tied to another install, or one that didn't cover the installed version blocked creating tests. Craft's own license notices still say what needs fixing.

## [1.4.0] - 2026-11-30

### Added
- Preview links: share a link that opens a test's original page for anyone, without logging in, with a small bar to switch between the original and the variant. Works before a test starts, so clients can approve a variant. Preview views are never assigned, tracked or counted.
- Results links: a read-only copy of a test's results page for people without control panel access, with a **Save as PDF** button that prints a clean copy. It shows the verdict, rates, confidence, charts, results by goal, hypothesis and learnings, and no admin actions.
- Links are created and revoked in a new **Share with clients** panel on the results page. Each expires after 1, 7, 30 or 90 days, or never, and shows when it was last opened. A new permission, **Share tests with clients**, controls who can create them.
- **A/B Tests** dashboard widget: running and paused tests, with new winners first. Each shows how the variant compares, a short verdict and progress toward the planned sample, with links to the results and settings and a Pause or Resume button.
- A **Resume** button on a paused test's results page.
- A **History** panel on each test's results page: created, started, paused, resumed and ended (by whom, or by the schedule, guardrail or winner rule), settings changes with before and after, edits to the test's pages while it runs, and the winner shown or not. Managers can add notes to any item, or notes of their own on any date. Existing tests get the history their dates show.

### Changed
- The results page shows Pause, Resume, End test and the learnings editor only to people who can manage tests (others saw them, but couldn't use them).
- The "Page Visit" goal is now labeled "Page Visits", like the other goals.
- Time a test spends paused (or in the trash) no longer counts toward its day count, the minimum test duration or the time estimate, and the daily charts show a pause as a gap.

### Fixed
- Resuming a paused test no longer resets its start date, which restarted the day count and the minimum duration and threw off the time estimate.

## [1.3.2] - 2026-11-27

### Fixed
- Sites on 1.0.0 couldn't update to 1.2.0 or later while a test was running: Craft rolled the update back. They can now update directly.

## [1.3.1] - 2026-11-26

### Changed
- Redesigned the results page. It opens with a plain-language verdict ("The variant converts 23.45% better", "Too early to call", "Paused by the safety guardrail"), a confidence meter marking the threshold, and each version's conversion rate drawn with its 95% range on one scale, so you can see how far apart they are.
- The results page's five colored end-test buttons are now a single "End test" menu, plus one highlighted button for the recommended step once a winner can be called.
- Charts use a calmer palette (the original in slate, the variant in indigo), with fewer, horizontal date labels. Green and red are kept for outcomes.
- Visitor counts throughout the results page and Tests list now have thousands separators.
- The Tests list shows each test's status with a colored dot, rates as "406 of 3,412", and the difference in gray until it's significant.
- The test edit page shows the test's name as its title, and its sidebar buttons no longer sit in a gray strip.

## [1.3.0] - 2026-11-26

### Added
- **Scheduling**: tests can start and end at set times. Schedules are checked during site traffic (at most once a minute) and by the new `./craft abtestcraft/tests/run-scheduled` command for cron. A scheduled start that can't happen clears the schedule and emails why.
- **Show the winner to everyone**: when the variant wins, it can be shown to everyone on the original page's URL (no cookies or tracking, cacheable, child pages included), by hand from the results page or when ending a test. Stop showing it at any time.
- **When a Winner Is Found** (per test): email only (default), end the test, or end it and show the winning variant to everyone. Only acts once a winner can be called.
- **Safety Guardrail** (per test, optional): pauses a test (or ends it with the original as the winner) when the variant converts at least a chosen percentage worse (25% by default) on a chosen goal, the drop is very unlikely to be chance (99% confidence by default, on a sequential test that stays reliable when checked continuously), and there's enough data (250 visitors per version and 25 conversions by default). The percentage, goal, strictness and minimums are adjustable. The results page shows its status, and the form explains that on lower-traffic sites it often won't trigger until each version has a few thousand visitors.
- **Consent mode** (setting, off by default): only visitors who've given consent take part; everyone else sees the original page, gets no cookies and isn't counted, and visitors who withdraw consent are taken out of tests. Consent comes from Google Consent Mode (`analytics_storage` by default), a consent banner's cookie (Cookiebot, CookieYes, Complianz, OneTrust or custom), or `ABTestCraft.setConsent()`.
- Emails when the safety guardrail acts, when a winner is applied automatically, and when a schedule starts, ends or can't start.
- **Weekly summary** email on Monday mornings (off by default).
- A warning on ABTestCraft's control panel pages when emails are switched on but no notification address is set.
- Microsoft Clarity sessions are tagged with each visitor's version (`abtestcraft_<test handle>`), however Clarity is added to the page, including later through a tag manager or after cookie consent.

### Changed
- The "has a winner" email is sent once per test. It could repeat every hour while a test kept getting conversions.
- Saving consent settings in the control panel refreshes the Blitz cache, since the script on every page changes.

### Fixed
- Fixed the trashed date, conversion dates and the `cleanup` cutoff being written in the site's timezone while dates are read as UTC.
- Fixed the Tests page ignoring the site selected in the control panel on multi-site installs. Tests on other sites couldn't be listed, and new tests were always created on the primary site. The Tests page now has a site switcher, and the entry pickers only offer entries from the test's site.
- Fixed control panel errors when the plugin's settings, Tests list or results templates were opened directly by URL (such as `admin/abtestcraft/settings`). They now return a 404.
- Fixed the 1.2.0 results migration taking hours on large PostgreSQL sites upgrading from 1.0.x (about 12 seconds for a million visitors now).
- Fixed page visit goals not matching on sites with a path in their base URL (such as `/fr/`). Goal paths are now matched relative to the test's site as well as the full path.
- Fixed the results page's test buttons running off the edge of narrow windows. They now wrap onto a second line.

## [1.2.0] - 2026-11-26

> [!IMPORTANT]
> Results are now calculated per visitor, so the numbers on existing tests change when you update. Conversion rates used to divide conversions from all goals by page views (every load of a tested page, including reloads and child pages), which understated rates and overstated confidence. A winner is now only called once a test has reached its planned sample size and run at least 7 days, so a test that showed "significant" before may now show "Collecting Data". Bots and logged-in control panel users are no longer counted from now on. Run `./craft up` after updating: the migration rebuilds visitor counts from your existing visitor records.

### Added
- Each test has a **Primary Goal**: the goal its result is judged on. "Any goal" (the default) counts a visitor who completed any enabled goal. The other goals are still reported in the goal breakdown.
- A winner is only called, and the significance email only sent, once each version has reached the planned sample size and the test has run the new **Minimum Test Duration** setting (7 days by default). Until then the results page shows the confidence as provisional and how many days are left.
- A warning on the results page when visitors split noticeably differently from the configured traffic split, which usually means a page cache, redirect or bots are affecting one version.
- Bots, crawlers, link previews, uptime monitors and HTTP libraries see the control and aren't counted (**Exclude Bots**, on by default).
- People logged in with control panel access see the control and aren't counted (**Exclude Control Panel Users**, on by default). They can preview a variant on the real page with `?abtestcraft=variant` or `?abtestcraft=control`; those views are never counted.
- Console `stats`, `recalculate-stats` and `export` accept a test handle as well as an ID.

### Changed
- Conversion rates are the share of visitors who converted on the primary goal, and significance is tested on visitors (each visitor is one trial). Page views and raw conversion counts are shown alongside.
- The significance test uses an exact p-value instead of a lookup table, and the planned sample size uses the configured significance threshold (it assumed 95%).
- Visitor counts are kept in the daily statistics, so `cleanup` no longer changes a test's results. `cleanup` also removes the deleted visitors' goal records.
- The conversion rate chart shows the cumulative rate, and the traffic chart shows new visitors per day.
- `export` prints only the CSV to standard output, so `> results.csv` gives a clean file, and includes per-goal results.
- Conversion Counting now only changes the raw conversion totals, not the result.
- Chart.js is bundled with the plugin instead of loaded from a CDN.

### Fixed
- Fixed previews (Live Preview and preview links) assigning a variant and counting an impression.
- Fixed two running tests being able to target the same page, in which case one of them silently got no traffic. A test can't be started on a page that's already part of a running test, including as a child page.
- Fixed test start and end dates being read in the site's timezone instead of UTC, which shifted test durations and the dates shown in the control panel by the site's UTC offset.
- Fixed the progress column on the Tests page always showing 0%.
- Fixed the significance email linking to `/admin` on sites with a different control panel path.
- Fixed the conversion endpoint giving visitors who weren't in a test a visitor ID cookie.
- Fixed the README's sample size examples, which were about ten times too low.

## [1.1.0] - 2026-11-26

> [!IMPORTANT]
> Conversions now count wherever on the site a visitor completes them after being assigned to a test, not only on the tested page. This is standard A/B test attribution and counts landing page → contact page → thank-you page journeys that were missed before. If you use Blitz or a CDN, refresh the cache once after updating so cached pages include the new page-visit beacon.

### Added
- Easy-mode form goals are counted on the server when Freeform or Formie accepts a submission (Freeform 5, Formie 3 and 4). AJAX and page-reload forms both work, forms that redirect to a thank-you page are now counted, and page caching doesn't affect them.
- Page-visit goals count on any page of the site, including after a redirect, through a small beacon script on every front-end page. The beacon is the same for every visitor, so it's safe on Blitz- and CDN-cached pages, and only sends a request for visitors who've been assigned to a test (marked by a new `_abtestcraft_on` cookie).
- A selected form now counts wherever a visitor in the test submits it, not only on the tested page.
- Page-visit conversions are pushed to the dataLayer (when enabled) on whichever page they happen.

### Changed
- Easy-mode form goals with no forms selected still count any Freeform or Formie form only when it's submitted on the tested page.
- On the tested page, page-visit goals are only counted from link clicks when the link goes to another site; visits to pages on this site are counted by the beacon.
- The tracking endpoint ignores `form` conversions for Easy-mode form goals, so a submission is never counted twice (including from pages cached with an older tracking script).

### Fixed
- Fixed form submissions that redirect to a thank-you page outside the test never being counted.
- Fixed Formie page-reload submissions that the server rejected as spam still being counted: the form plugin's own spam verdict is now used.
- Fixed page-visit goals not counting when the goal page was reached by a redirect or by browsing other pages first.

## [1.0.2] - 2026-11-26

### Added
- Tests can now be deleted from the control panel: **Delete test** on a test's settings page moves it to a new **Trash** tab on the Tests page. Trashed tests stop running and keep their data; from the Trash tab you can restore them or delete them permanently, which also removes their results.
- Shorter console commands: `./craft abtestcraft/tests/list`, `stats`, `recalculate-stats`, `cleanup` and `export`. The previous `./craft abtestcraft/a-b-test-craft/<command>` form still works.

### Changed
- Restoring a test that was running when it was deleted brings it back paused, so visitors aren't sent to the variant again until you start it. Its pages are cleared from the Blitz cache when you start it, rather than when it's restored.

### Fixed
- Fixed there being no way to delete a test, or to restore or permanently delete one in the trash, from the control panel. A trashed test's handle couldn't be reused, and the error message pointed to options that didn't exist.
- Fixed tests in the trash being editable, startable or completable by opening their URLs directly; their pages now send you to the Trash tab.
- The tab counts on the Tests page now update right away after a test is saved, completed, deleted or restored, instead of up to a minute later.

## [1.0.1] - 2026-11-25

### Added
- Blitz compatibility: pages with a running test (the control entry, its child pages and the variant entry's own URL) are excluded from the Blitz cache. Their cached copies, including query-string and paginated versions, are cleared and purged through any configured purger (e.g. Cloudflare) when a running test is saved, started or restored, and again once a queued child-page rebuild finishes. Blitz's cache generator is never assigned a variant or counted as an impression. ([#2](https://github.com/livehanddotcom/abtestcraft/issues/2), [#6](https://github.com/livehanddotcom/abtestcraft/issues/6))
- Pages with a running test are sent with `Cache-Control: private, no-cache` so CDNs and reverse proxies don't share one visitor's variant.

### Changed
- Trial installs can create and run tests, so the plugin can be fully evaluated before purchase. ([#6](https://github.com/livehanddotcom/abtestcraft/issues/6))
- The license notice (trial or license problem) now appears only on ABTestCraft's own control panel pages instead of every page, and replaces the duplicate banner on the Tests page.
- The conversion tracking endpoint no longer requires a CSRF token, which went stale on cached pages and caused conversions to be dropped. Conversions are still only recorded for the visitor's own assigned variant, and the endpoint is still rate limited.

### Fixed
- Fixed "Argument #1 ($id) must be of type int, string given" errors when saving, starting, pausing, completing or deleting tests and saving learnings. ([#1](https://github.com/livehanddotcom/abtestcraft/issues/1), [#3](https://github.com/livehanddotcom/abtestcraft/pull/3), [#5](https://github.com/livehanddotcom/abtestcraft/issues/5))
- Fixed type errors when the database driver returns integer columns as strings.
- Fixed the license status always reading as "Unknown" on Craft 5, which meant trial and license problems were never detected. The plugin now reads the status Craft actually keeps.
- Fixed a server error (HTTP 500) when saving a test with a handle already used by another test, including one in the trash. It's now a validation error on the Handle field.
- Fixed the test form losing everything you'd typed when a save failed validation.
- Test actions now reject malformed test IDs with a 400 error instead of acting on the wrong test.
- Fixed the "variant can't be a child of the control" check ignoring disabled entries, so a disabled child entry could be chosen as the variant.
- A variant's canonical link is now only added when the control entry is live, so it never points at a 404.
- Fixed a server error (HTTP 500) for visitors shown the variant when the control entry has child entries, on all Craft 5 versions.
- Fixed conversions being over-counted in the default "one conversion per goal type" mode: a visitor alternating goal types (e.g. phone, email, phone) was counted again each time (5 alternating conversions counted as 5 instead of 2). Conversion de-duplication now uses a new `abtestcraft_visitor_goals` table with a unique key, which also stops simultaneous requests from counting the same conversion twice; the upgrade migration backfills existing conversions.
- Fixed a conversion being lost permanently if updating the stats failed partway through.
- Fixed saving an existing test moving it to whichever site the control panel was viewing.
- Fixed new tests being creatable by posting directly to the save action when the license doesn't allow it.
- Fixed impressions and conversions being undercounted under concurrent traffic (in testing, 26–48% of impressions were lost at 20 concurrent requests). Counts are now atomic, and the first hit of the day can no longer create duplicate stats rows.
- Fixed the significance email being sent again on every conversion once a test was significant; the one-hour cooldown now applies.
- Fixed tested pages becoming cacheable by CDNs if a template or another plugin set a public `Cache-Control` header later in the request; the private header is now enforced on the final response.
- Fixed Freeform page-reload (non-AJAX) forms never counting in Easy (smart) mode; they're now counted when Freeform shows its success message after the reload.
- Fixed Formie page-reload forms never counting in Easy (smart) mode, and added Formie 4 support, with or without its compatibility mode. Intermediate pages of multi-page forms and Back/Save actions don't count, and submissions Formie 4 silently rejects as spam aren't counted for AJAX forms.
- Fixed the `craft.abtestcraft.buildFormSelector()` Twig helper returning selectors that don't match Freeform 5 or Formie 3/4 forms.
- Fixed tests never showing the variant when the variant (or control) entry is disabled, pending or expired. Variants are usually kept disabled so they aren't public at their own URL; they're now loaded regardless of status. ([#7](https://github.com/livehanddotcom/abtestcraft/pull/7))
- Fixed saving a test failing with "Handle must be lowercase" when the handle was auto-generated from a multi-word name: the control panel generates camelCase handles (e.g. `homepageHero`), which are now accepted alongside kebab-case, including by the conversion tracking endpoint. ([#4](https://github.com/livehanddotcom/abtestcraft/pull/4))
- Fixed tests in the trash still running: a trashed test no longer swaps variants, records conversions, adds SEO tags, or keeps its pages out of the page cache. Restoring a running test from the trash clears its pages from the Blitz cache.
- Fixed Freeform form goals in Easy (smart) mode: the success handler threw a JavaScript error on Freeform 5 and never matched selected forms, while any form submit on the page (including failed validation or unrelated forms) was counted instead. AJAX forms are now counted only when Freeform or Formie reports a successful submission of a selected form; page-reload forms are counted when a selected form is submitted and the form plugin didn't cancel the submit (e.g. failed client-side validation). For the most accurate form goals, use AJAX forms. Formie 4 form handles (`data-formie-handle`) are now recognised.

## [1.0.0] - 2026-01-11

### Added
- Initial release for Craft CMS 5
- Server-side A/B testing with entry-based variants
- Multi-goal conversion tracking:
  - Phone click tracking (`tel:` links)
  - Email click tracking (`mailto:` links)
  - Form submission tracking (with Freeform/Formie integration)
  - File download tracking (PDF, DOC, XLS, ZIP, etc.)
  - Page visit tracking (exact, starts with, contains matching)
  - Custom event tracking via JavaScript API
- Chi-squared statistical significance testing
- Configurable confidence threshold (80-99%)
- Minimum detectable effect (MDE) calculator
- Traffic split configuration (0-100%)
- GA4/GTM dataLayer integration
- Automatic SEO protection for variant entries (noindex, canonical)
- Cascade support for nested entry structures
- Soft delete support with audit trail
- Email notifications when tests reach significance
- Rate limiting for conversion tracking
- User permissions: Manage Tests, View Results
- Twig variables for template integration
- Console commands to list tests, show and export results, recalculate stats, and clean up old visitor data
- Control panel interface for test management and results
