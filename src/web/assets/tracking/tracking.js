/**
 * ABTestCraft Tracking Script
 * Multi-goal conversion tracking for phone clicks, email clicks,
 * form submissions, file downloads, page visits, and custom events.
 *
 * Runs once per test on the page: on a tested page for that page's test
 * (configuration in window.ABTestCraftConfig), and on any other page for the
 * visitor's tests whose goals count on any page (configurations handed over
 * by the page-visit script, which loads this file when it needs it).
 *
 * Turbo Drive and htmx's boosted links show the next page in the same
 * document: its scripts run, and this file's is already there. Each page's
 * page-visit script stops the page before (A._newPage), and each page then
 * starts its own tests (R19-B1).
 *
 * Sent with comment lines, blank lines and indentation removed
 * (ABTestCraft::compactJs()): no multi-line strings or template literals,
 * and a block comment only on lines of its own.
 */
(function() {
    'use strict';

    var A = window.ABTestCraft = window.ABTestCraft || {};

    // Turbo shows its copy of a page it had before, until the page itself arrives and runs its scripts
    if (document.documentElement.hasAttribute('data-turbo-preview')) return;

    // Already loaded (another page before this one in the same document, or for tests of other pages)
    if (A._startPage) {
        A._startPage();
        return;
    }

    /** Tracking for each test running on this page */
    var instances = [];
    var startedHandles = Object.create(null);

    // The choice may have changed since the server rendered the page, even between tag callbacks.
    function canReport() {
        return !A.hasConsent || A.hasConsent();
    }

    /**
     * Start tracking one test's goals on this page. offPage: not the test's
     * own page (its impression isn't pushed to the dataLayer here).
     */
    function start(config, offPage) {
    var testHandle = config.testHandle || '';
    var variant = config.variant || '';
    var trackingEndpoint = config.trackingEndpoint || '/actions/abtestcraft/track/convert';
    var enableDataLayer = config.enableDataLayer || false;
    // "All conversions (unlimited)" counting: repeats on the same page are sent too
    var countEveryConversion = config.countEveryConversion || false;
    // For analytics tools: the version's name ("Variant B"), the test's name
    // (only sent when the dataLayer is on) and GA4's experience string
    var variantLabel = config.variantLabel || variant;
    var testName = config.testName || '';
    var experienceVariant = config.experienceVariant || '';

    /**
     * Push an event to the dataLayer, creating it if a tag manager hasn't yet
     * (it reads earlier entries when it loads, so nothing is lost)
     */
    function pushToDataLayer(event, extra) {
        if (!enableDataLayer || !canReport()) return;
        window.dataLayer = window.dataLayer || [];
        var data = {
            'event': event,
            'abtestcraft_name': testHandle,
            'abtestcraft_variant': variant,
            'abtestcraft_variant_label': variantLabel
        };
        if (testName) data['abtestcraft_test_name'] = testName;
        for (var key in extra) {
            if (Object.prototype.hasOwnProperty.call(extra, key)) data[key] = extra[key];
        }
        window.dataLayer.push(data);
    }

    // Goals configuration (new multi-goal system)
    var goals = config.goals || {};

    // Tracking options (global toggles from settings)
    var trackPhoneClicks = config.trackPhoneClicks !== false;
    var trackEmailClicks = config.trackEmailClicks !== false;
    var trackFormSubmissions = config.trackFormSubmissions !== false;
    var trackFileDownloads = config.trackFileDownloads !== false;

    // Track which goals have already fired (prevent duplicates)
    var firedGoals = {};

    // Track active MutationObservers for cleanup
    var activeObservers = [];

    // What stop() undoes: event listeners, and what's still to do when the visitor leaves the page
    var listeners = [];
    var whenLeaving = [];

    function listen(target, type, handler, capture) {
        target.addEventListener(type, handler, capture);
        listeners.push([target, type, handler, capture]);
    }

    /**
     * Another page took this one's place in the same document
     */
    function stop() {
        stopped = true;
        listeners.forEach(function(l) { l[0].removeEventListener(l[1], l[2], l[3]); });
        listeners = [];
        activeObservers.slice().forEach(function(active) { active.cleanup(); });
        whenLeaving.slice().forEach(function(leave) { leave(); });
    }
    var stopped = false;

    // Default file extensions
    var defaultExtensions = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'zip', 'rar', 'gz', 'tar'];

    /**
     * Send conversion to server, and push it to the dataLayer if enabled.
     *
     * Pass countOnServer = false for conversions the server records itself:
     * smart-mode (Easy mode) form goals are counted when Freeform or Formie
     * accepts the submission, so the browser only pushes the dataLayer event.
     */
    function sendConversion(goalType, goalId, countOnServer) {
        // Once per goal type per page, or with every conversion counted, at most every 250 ms (one click can reach
        // more than one listener)
        var key = goalType + '-' + (goalId || 'default');
        var now = new Date().getTime();
        if (firedGoals[key] && (!countEveryConversion || now - firedGoals[key] < 250)) return;
        firedGoals[key] = now;

        if (countOnServer !== false) {
            postConversion(goalType, goalId);
        }

        pushToDataLayer('abtestcraft_conversion', { 'conversion_type': goalType });
    }

    /**
     * POST a conversion to the tracking endpoint
     */
    function postConversion(goalType, goalId) {
        var data = new FormData();
        data.append('testHandle', testHandle);
        data.append('conversionType', goalType);
        if (goalId) {
            data.append('goalId', goalId);
        }
        onceJoined(function() { send(data); });
    }

    /**
     * Someone new whose page came from Cloudflare: the server hears of them from their browser, and only counts what
     * they do after that. So it waits for the answer (A._joining), but no longer than they stay on the page.
     */
    function onceJoined(report) {
        if (!A._joining) {
            report();
            return;
        }
        var go = function() {
            window.removeEventListener('pagehide', go);
            if (report) report();
            report = null;
        };
        window.addEventListener('pagehide', go);
        A._joining.then(go);
    }

    function send(data) {
        // Use sendBeacon for reliability (fires even on page unload). It returns false when the browser's queue is
        // full, and some privacy extensions make it throw: sent another way then
        var sent = false;
        try {
            sent = !!navigator.sendBeacon && navigator.sendBeacon(trackingEndpoint, data);
        } catch (e) { /* sent below */ }
        if (sent) return;
        if (window.fetch) {
            window.fetch(trackingEndpoint, { method: 'POST', body: data, credentials: 'same-origin', keepalive: true })
                .catch(function() {});
            return;
        }
        var xhr = new XMLHttpRequest();
        xhr.open('POST', trackingEndpoint, true);
        xhr.send(data);
    }

    /**
     * Get the form element a form-plugin event refers to.
     * Freeform 5 dispatches its events on `document` and passes the form as
     * `event.form`; Formie (and older Freeform) dispatch on the form itself.
     */
    function getEventForm(event) {
        if (event.form && event.form.nodeType === 1) return event.form;
        if (event.target && event.target.nodeType === 1) return event.target;
        return null;
    }

    /**
     * Whether Freeform's answer is to the whole form: it says the same after each page of a multi-page one
     */
    function isFreeformFinished(event) {
        return !event.response || event.response.finished !== false;
    }

    /**
     * Get a Freeform form's handle (Freeform 5: data-handle; older: data-freeform-form)
     */
    function getFreeformHandle(form) {
        return form.getAttribute('data-handle') || form.getAttribute('data-freeform-form');
    }

    /**
     * Formie 3 keeps its settings as JSON in data-fui-form
     */
    function getFormie3Config(form) {
        var raw = form.getAttribute('data-fui-form');
        if (!raw || raw.charAt(0) !== '{') return {};
        try {
            return JSON.parse(raw) || {};
        } catch (e) {
            return {};
        }
    }

    /**
     * Get a Formie form's handle (Formie 4: data-formie-handle; Formie 3:
     * data-form-handle, with its data-fui-form JSON as a fallback)
     */
    function getFormieHandle(form) {
        return form.getAttribute('data-formie-handle')
            || form.getAttribute('data-form-handle')
            || getFormie3Config(form).formHandle
            || null;
    }

    function isFormieForm(form) {
        return form.hasAttribute('data-formie') || form.hasAttribute('data-fui-form');
    }

    function isFormieAjax(form) {
        var method = form.getAttribute('data-formie-submit-method') || form.getAttribute('data-form-submit-method');
        if (!method) {
            var config = getFormie3Config(form);
            method = config.submitMethod || (config.settings && config.settings.submitMethod);
        }
        return method === 'ajax';
    }

    /**
     * Whether a page-reload Formie submit is not the final submission: an
     * intermediate page of a multi-page form, or a Back/Save action. Formie 3
     * exposes the pages and current page in its data-fui-form settings.
     */
    function isFormieNonFinalSubmit(form) {
        var action = form.querySelector('input[name="submitAction"]');
        if (action && action.value && action.value !== 'submit') return true;

        // Formie 3: pages and current page are in the data-fui-form settings
        var settings = getFormie3Config(form).settings || {};
        var pages = settings.pages || [];
        if (settings.hasMultiplePages && pages.length && settings.currentPageId != null) {
            var lastPage = pages[pages.length - 1];
            if (lastPage && String(settings.currentPageId) !== String(lastPage.id)) return true;
        }

        // Formie 4: a hidden pageId input holds the current page; each page is
        // a [data-formie-page-id] section
        var pageInput = form.querySelector('input[name="pageId"]');
        var pageSections = form.querySelectorAll('[data-formie-page-id]');
        if (pageInput && pageInput.value && pageSections.length > 1) {
            var lastId = pageSections[pageSections.length - 1].getAttribute('data-formie-page-id');
            if (lastId && pageInput.value !== lastId) return true;
        }

        return false;
    }


    /**
     * Smart mode, Freeform page-reload forms: after a successful submission
     * Freeform reloads the page and renders its success message inside the
     * form (once; a refresh doesn't show it again). Count that on page load.
     * If the form redirects elsewhere on success, that page isn't under test
     * and has no tracking script, same as page-visit goals.
     */
    function checkFreeformPageReloadSuccess() {
        var formGoal = goals.form;
        if (!formGoal || !formGoal.enabled) return;
        if (!trackFormSubmissions) return;

        var goalConfig = formGoal.config || {};
        if ((goalConfig.mode || 'advanced') !== 'smart') return;

        var forms = document.querySelectorAll('form[data-freeform]');
        for (var i = 0; i < forms.length; i++) {
            var form = forms[i];
            if (form.hasAttribute('data-ajax')) continue;
            if (!form.querySelector('.freeform-form-success, .ff-form-success')) continue;
            if (!shouldTrackSmartForm(goalConfig, 'freeform', getFreeformHandle(form))) continue;

            sendConversion('form', formGoal.id, false);
            return;
        }
    }

    /**
     * Whether a smart-mode form goal covers this form (no forms selected = all forms)
     */
    function shouldTrackSmartForm(goalConfig, plugin, handle) {
        var formsToTrack = goalConfig.parsedForms || [];
        if (formsToTrack.length === 0) return true;

        return formsToTrack.some(function(f) {
            return f.plugin === plugin && f.handle === handle;
        });
    }

    /**
     * Smart mode, page-reload forms. Freeform and Formie fire no JavaScript
     * success event when a form submits with a full page load, so count the
     * submit of a selected form. AJAX forms are skipped here and counted on
     * their success event, which confirms the submission was accepted.
     */
    function trackSmartPageReloadSubmit(form, formGoal) {
        var plugin = null;
        var handle = null;

        if (form.hasAttribute('data-freeform')) {
            // Freeform cancels this event and re-submits with form.submit(),
            // and only the server knows if the submission succeeded. Page-reload
            // Freeform forms are counted on the reloaded page instead (see
            // checkFreeformPageReloadSuccess); AJAX ones on freeform-ajax-success.
            return;
        } else if (isFormieForm(form)) {
            if (isFormieAjax(form) || isFormieNonFinalSubmit(form)) return;
            plugin = 'formie';
            handle = getFormieHandle(form);
        } else {
            // Not a Freeform/Formie form (e.g. search or newsletter)
            return;
        }

        if (!shouldTrackSmartForm(formGoal.config || {}, plugin, handle)) return;

        sendConversion('form', formGoal.id, false);
    }

    /**
     * Check if element matches CSS selector
     */
    function matchesSelector(element, selector) {
        if (!selector || !element) return false;

        // The element itself or one it's inside, by the whole selector: split at its commas, ":not(.a, .b)" became two
        // halves that each mean something else (R22-G-F3)
        try {
            return !!element.closest(selector);
        } catch (e) {
            // One of several isn't valid ("form.contact, "): each on its own, below
        }

        try {
            var selectors = selector.split(',').map(function(s) { return s.trim(); });
            for (var i = 0; i < selectors.length; i++) {
                if (element.matches(selectors[i])) return true;
                // Also check if element is inside a matching parent
                if (element.closest(selectors[i])) return true;
            }
        } catch (e) {
            console.warn('ABTestCraft: Invalid selector', selector);
        }

        return false;
    }

    /**
     * Whether an element is shown: it takes up space (not display:none, not
     * inside a hidden parent) and isn't hidden or transparent. Measured by its
     * boxes rather than offsetParent, which is also null for a position:fixed
     * element such as a "Thanks!" toast.
     */
    function isVisible(el) {
        return isLaidOut(el) && !isTransparent(el);
    }

    function isLaidOut(el) {
        return !!el && !!(el.offsetWidth || el.offsetHeight || el.getClientRects().length) &&
               getComputedStyle(el).visibility !== 'hidden';
    }

    // A transparent container also hides the message, even when its own opacity is 1.
    function isTransparent(el) {
        for (var node = el; node; node = node.parentElement) {
            if (getComputedStyle(node).opacity === '0') return true;
        }
        return false;
    }

    /**
     * Check if URL matches goal path
     */
    function urlMatchesPath(url, goalPath, matchType) {
        if (!goalPath) return false;

        // An external link written without a path still visits the root.
        var currentPath = pathOf(url || window.location.href) || '/';
        var goal = pathOf(goalPath);
        // "thank-you" is the page /thank-you; "contains" means any part of the path
        if (goal && goal.charAt(0) !== '/' && matchType !== 'contains') goal = '/' + goal;

        switch (matchType) {
            case 'startsWith':
                return currentPath.indexOf(goal) === 0;
            case 'contains':
                return currentPath.indexOf(goal) !== -1;
            case 'exact':
            default:
                // A trailing slash is the same page
                return (currentPath.replace(/\/+$/, '') || '/') === (goal.replace(/\/+$/, '') || '/');
        }
    }

    /**
     * A URL's path, lowercase, without host, query string or fragment. Craft's
     * URLs with the script name (/index.php?p=page, /index.php/page) give the
     * page's path (Craft's default path parameter). Same rules as
     * Goal::matchesPageUrl().
     */
    function pathOf(value) {
        var parts = String(value).toLowerCase().trim().split('#')[0].split('?');
        var path = parts[0].replace(/^(?:https?:)?\/\/[^\/]+/, '');
        var m = path.match(/^(.*?)\/index\.php(\/.*)?$/);
        if (m) {
            if (m[2]) {
                path = m[1] + m[2];
            } else {
                var page = (parts[1] || '').split('&').filter(function(kv) { return kv.indexOf('p=') === 0; })[0];
                page = page ? page.slice(2).replace(/\+/g, ' ') : '';
                try { page = decodeURIComponent(page); } catch (e) { /* keep it encoded */ }
                path = m[1] + '/' + page.replace(/^\/+/, '');
            }
        }
        // /%C3%BCber-uns and /über-uns are the same page
        try { path = decodeURIComponent(path); } catch (e) { /* keep it encoded */ }
        return path.toLowerCase();
    }

    /**
     * Get file extension from URL
     */
    function getFileExtension(href) {
        if (!href) return null;
        var path = href.split('?')[0].split('#')[0];
        var parts = path.split('.');
        if (parts.length > 1) {
            return parts.pop().toLowerCase();
        }
        return null;
    }

    /**
     * Handle phone click goal
     */
    function handlePhoneClick(href) {
        var phoneGoal = goals.phone;
        if (!phoneGoal || !phoneGoal.enabled) return false;
        if (!trackPhoneClicks) return false;

        if (href.toLowerCase().indexOf('tel:') === 0) {
            sendConversion('phone', phoneGoal.id);
            return true;
        }
        return false;
    }

    /**
     * Handle email click goal
     */
    function handleEmailClick(href) {
        var emailGoal = goals.email;
        if (!emailGoal || !emailGoal.enabled) return false;
        if (!trackEmailClicks) return false;

        if (href.toLowerCase().indexOf('mailto:') === 0) {
            sendConversion('email', emailGoal.id);
            return true;
        }
        return false;
    }

    /**
     * Handle download goal
     */
    function handleDownloadClick(href) {
        var downloadGoal = goals.download;
        if (!downloadGoal || !downloadGoal.enabled) return false;
        if (!trackFileDownloads) return false;

        var ext = getFileExtension(href);
        if (!ext) return false;

        var extensions = (downloadGoal.config && downloadGoal.config.extensions) || defaultExtensions;
        if (Array.isArray(extensions) && extensions.indexOf(ext) !== -1) {
            sendConversion('download', downloadGoal.id);
            return true;
        }
        return false;
    }

    /**
     * Page visit goal, links to other sites only. Visits to pages on this
     * site are counted by the page-visit beacon on every page (see
     * PageVisitService), including after redirects, so only clicks through
     * to an external URL matching the goal are counted here: the goal must
     * name that site ("https://partner.example/landing"). A goal that's only
     * a path is a page on this site, so a link to another site's home page
     * isn't a visit to a goal of "/".
     */
    function handlePageLinkClick(href) {
        var pageGoal = goals.page;
        if (!pageGoal || !pageGoal.enabled) return false;
        if (!isExternalLink(href)) return false;

        var goalConfig = pageGoal.config || {};
        var pageUrl = goalConfig.pageUrl;
        var matchType = goalConfig.matchType || 'exact';

        var goalHost = hostOf(pageUrl);
        if (!goalHost || goalHost !== hostOf(href)) return false;

        if (urlMatchesPath(href, pageUrl, matchType)) {
            sendConversion('page', pageGoal.id);
            return true;
        }
        return false;
    }

    /**
     * Handle click events
     */
    function handleClick(event) {
        var target = event.target;

        // Walk up the DOM to find the link (an SVG link's tag name is lowercase), or an image map's area
        while (target && !/^(A|AREA)$/i.test(String(target.tagName))) {
            target = target.parentElement;
        }

        if (!target) return;

        // Browsers ignore spaces around a link's address, and its scheme's case ("Mailto:" pasted from Word)
        var href = target.getAttribute('href') || target.getAttribute('xlink:href');
        if (!href) return;
        href = href.replace(/^\s+|\s+$/g, '');

        // Check each goal type
        handlePhoneClick(href);
        handleEmailClick(href);
        handleDownloadClick(href);
        handlePageLinkClick(href);
    }

    /**
     * Handle form submission with smart success detection
     */
    function handleFormSubmit(event) {
        var formGoal = goals.form;
        if (!formGoal || !formGoal.enabled) return;
        if (!trackFormSubmissions) return;

        var form = event.target;
        var goalConfig = formGoal.config || {};

        // Smart mode is handled by handleSmartSubmit (page-reload forms) and
        // the form plugins' success events (AJAX forms)
        if ((goalConfig.mode || 'advanced') === 'smart') return;

        var formSelector = goalConfig.formSelector;
        var successMethod = goalConfig.successMethod || 'any';
        var successSelector = goalConfig.successSelector;

        // Check if this form matches the configured selector
        if (formSelector && !matchesSelector(form, formSelector)) {
            return;
        }

        // Seen here, so the Freeform AJAX listener (setupFreeformListener) leaves it to this
        form._abtestcraftSubmitSeen = true;

        // Handle based on success detection method
        if (successMethod === 'any') {
            // Track immediately (not recommended)
            sendConversion('form', formGoal.id);
        } else if (successMethod === 'redirect') {
            // Counted on the thank-you page, if the visitor gets there: the submission is remembered for the next
            // page, whose page-visit beacon reports it, and the server counts it when that page is the thank-you
            // page. Without a thank-you page, or without sessionStorage, it's counted now as before.
            if (!successSelector) {
                sendConversion('form', formGoal.id);
                return;
            }
            setTimeout(function() {
                if (!event.defaultPrevented) {
                    if (!rememberFormRedirect(formGoal.id)) sendConversion('form', formGoal.id);
                    return;
                }
                // The page's own script cancelled the submit: failed validation (it stays on the page), or a
                // script that submits the form itself after checks of its own (reCAPTCHA v3, jQuery Validate:
                // form.submit() fires no submit event), or Turbo or htmx, which send the form and show the next page
                // in this document (stop(), R19-B3). Remembered only if the page is left soon after.
                var forget = function() {
                    window.removeEventListener('pagehide', leaving);
                    whenLeaving = whenLeaving.filter(function(leave) { return leave !== leaving; });
                };
                var leaving = function() {
                    forget();
                    rememberFormRedirect(formGoal.id);
                };
                window.addEventListener('pagehide', leaving);
                whenLeaving.push(leaving);
                setTimeout(forget, 30000);
            }, 0);
        } else if (successMethod === 'element') {
            // Wait for success element to appear (AJAX forms)
            observeSuccessElement(form, successSelector, function() {
                sendConversion('form', formGoal.id);
            });
        }
    }

    /**
     * Smart mode, page-reload forms. Registered on window in the bubble phase
     * so it runs after the form plugin's own submit handler: if that handler
     * cancelled the submit (e.g. client-side validation failed), nothing is
     * counted.
     */
    function handleSmartSubmit(event) {
        var formGoal = goals.form;
        if (!formGoal || !formGoal.enabled) return;
        if (!trackFormSubmissions) return;
        if (((formGoal.config || {}).mode || 'advanced') !== 'smart') return;
        if (event.defaultPrevented) return;
        if (!event.target || event.target.nodeType !== 1) return;

        trackSmartPageReloadSubmit(event.target, formGoal);
    }

    /**
     * Remember a form submission for the next page (see handleFormSubmit).
     * Read and cleared by the page-visit beacon (PageVisitService).
     */
    function rememberFormRedirect(goalId) {
        try {
            var key = 'abtestcraft_form_redirect';
            var list = JSON.parse(window.sessionStorage.getItem(key) || '[]');
            if (!Array.isArray(list)) list = [];
            list.push({ t: testHandle, g: goalId });
            window.sessionStorage.setItem(key, JSON.stringify(list.slice(-10)));
            return true;
        } catch (e) {
            return false;
        }
    }

    /**
     * Observe DOM for success element appearance (for AJAX forms)
     */
    function observeSuccessElement(form, selector, callback) {
        if (!selector) {
            callback();
            return;
        }

        // Cleanup any existing observer for this form
        activeObservers.slice().forEach(function(active) {
            if (active.form === form) active.cleanup();
        });

        // In the form, and on the page; any match that's visible (not just the first: R13-C7)
        function visibleMatches() {
            return Array.prototype.slice.call(document.querySelectorAll(selector)).filter(isVisible);
        }

        // A message that's there already (an earlier submission's, or another form's) says nothing about this one,
        // which may well fail (R19-B7). It counts once it's shown again, or written anew.
        var shownBefore = visibleMatches();

        function checkSuccess(changes) {
            var visible = visibleMatches();
            shownBefore = shownBefore.filter(function(el) {
                return visible.indexOf(el) !== -1 && !changes.some(function(change) {
                    return change.type === 'childList' && (el.contains(change.target) ||
                        Array.prototype.some.call(change.addedNodes, function(added) { return added.contains(el); }));
                });
            });
            var isNew = visible.some(function(el) { return shownBefore.indexOf(el) === -1; });
            if (!isNew) return;
            cleanup();
            callback();
        }

        // Observe for DOM changes
        // When a class starts a fade the mutation can still see opacity 0. The end of the fade
        // changes the computed style without another DOM mutation.
        function afterFade(event) {
            if (event.type === 'animationend' || event.propertyName === 'opacity') checkSuccess([]);
        }
        document.addEventListener('transitionend', afterFade);
        document.addEventListener('animationend', afterFade);
        // A fade run by a script (element.animate(), with a delay) ends with no DOM change and no event: while a
        // message is laid out but transparent, look again until it shows or the watch ends
        var poll = null;
        function watchFade() {
            if (poll) return;
            var fading = Array.prototype.some.call(document.querySelectorAll(selector), function(el) {
                return isLaidOut(el) && isTransparent(el);
            });
            if (fading) poll = setInterval(function() { checkSuccess([]); }, 250);
        }
        watchFade();
        var observer = new MutationObserver(function(changes) {
            checkSuccess(changes);
            if (activeObservers.indexOf(active) !== -1) watchFade();
        });
        observer.observe(document.body, {
            childList: true,
            subtree: true,
            attributes: true,
            // `hidden` (el.hidden = false) and `open` (a <dialog> or <details>) show an element too
            attributeFilter: ['class', 'style', 'hidden', 'open']
        });

        // A slow answer (a large upload, a payment) can take a while (R19-B9)
        var timeout = setTimeout(cleanup, 60000);

        var active = { form: form, cleanup: cleanup };
        activeObservers.push(active);

        function cleanup() {
            observer.disconnect();
            document.removeEventListener('transitionend', afterFade);
            document.removeEventListener('animationend', afterFade);
            clearInterval(poll);
            clearTimeout(timeout);
            activeObservers = activeObservers.filter(function(other) { return other !== active; });
        }
    }

    /**
     * The host a full address names ("https://www.Partner.example/x" and
     * "//partner.example/x" give "partner.example"), or null for a path
     */
    function hostOf(value) {
        var s = String(value || '').trim();
        if (!/^(https?:)?\/\//i.test(s)) return null;
        try {
            return new URL(s, window.location.href).host.toLowerCase().replace(/^www\./, '');
        } catch (e) {
            return null;
        }
    }

    /**
     * Whether a link points to another host
     */
    function isExternalLink(href) {
        try {
            var url = new URL(href, window.location.href);
            return (url.protocol === 'http:' || url.protocol === 'https:') && url.host !== window.location.host;
        } catch (e) {
            return false;
        }
    }

    /**
     * Smart form tracking using native plugin events
     * Supports: Freeform, Formie
     * Handles multiple form selection (parsedForms array)
     */
    function setupSmartFormTracking() {
        var formGoal = goals.form;
        if (!formGoal || !formGoal.enabled) return;
        if (!trackFormSubmissions) return;

        var goalConfig = formGoal.config || {};
        var mode = goalConfig.mode || 'advanced';

        // Only use smart tracking in 'smart' mode
        if (mode !== 'smart') return;

        // Freeform tracking using native event
        listen(document, 'freeform-ajax-success', function(event) {
            var form = getEventForm(event);
            if (!form || !isFreeformFinished(event)) return;
            var formHandle = getFreeformHandle(form);

            if (!shouldTrackSmartForm(goalConfig, 'freeform', formHandle)) {
                return;
            }

            sendConversion('form', formGoal.id, false);
        });

        // Formie. Formie 3 and Formie 4 (with or without its compatibility
        // mode) signal success differently, so listen for each and dedupe via
        // sendConversion (one form conversion per page load). Capture phase so
        // events that don't bubble are still seen.
        //
        // Page-reload forms: Formie cancels the native submit, validates, then
        // re-submits with form.submit(), which fires no submit event. The
        // "submitting now" signal is onFormieSubmit (Formie 3: fires only once
        // valid; Formie 4: fires on every attempt with detail.ok) or Formie 4's
        // formie:submit:after (detail.ok, code PREFLIGHT_COMPLETE).
        function handleFormiePageReloadSubmit(event) {
            var form = getEventForm(event);
            if (!form || !isFormieForm(form) || isFormieAjax(form)) return;

            var detail = event.detail || {};
            if ('ok' in detail && detail.ok !== true) return; // Formie 4: failed attempt

            if (isFormieNonFinalSubmit(form)) return;
            if (!shouldTrackSmartForm(goalConfig, 'formie', getFormieHandle(form))) return;

            sendConversion('form', formGoal.id, false);
        }

        // AJAX forms: the submission result (Formie 3/4 compat:
        // onAfterFormieSubmit; Formie 4: formie:submit:result)
        function handleFormieAjaxResult(event) {
            var form = getEventForm(event);
            if (!form || !isFormieForm(form) || !isFormieAjax(form)) return;

            var detail = event.detail || {};
            var meta = detail.meta || {};
            if ('ok' in detail && detail.ok !== true) return;
            if (detail.code === 'PREFLIGHT_COMPLETE') return; // not the final result
            // Intermediate page of a multi-page form
            if (detail.nextPageId || meta.nextPageId || detail.nextPage || meta.isFinalPage === false) return;
            // Formie 4 shows spam submissions a fake success; don't count them
            if (detail.outcome === 'rejected' || meta.outcome === 'rejected') return;

            if (!shouldTrackSmartForm(goalConfig, 'formie', getFormieHandle(form))) return;

            sendConversion('form', formGoal.id, false);
        }

        listen(document, 'onFormieSubmit', handleFormiePageReloadSubmit, true);
        listen(document, 'formie:submit:after', handleFormiePageReloadSubmit, true);
        listen(document, 'onAfterFormieSubmit', handleFormieAjaxResult, true);
        listen(document, 'formie:submit:result', handleFormieAjaxResult, true);
    }

    /**
     * Legacy Freeform listener (for advanced mode backward compatibility)
     */
    function setupFreeformListener() {
        if (!trackFormSubmissions) return; // R13-C12
        var formGoal = goals.form;
        if (!formGoal || !formGoal.enabled) return;

        var goalConfig = formGoal.config || {};
        var mode = goalConfig.mode || 'advanced';

        // In smart mode, use the dedicated smart tracking instead
        if (mode === 'smart') return;

        listen(document, 'freeform-ajax-success', function(event) {
            if (!isFreeformFinished(event)) return;
            var formSelector = goalConfig.formSelector;
            var form = getEventForm(event);

            // Check if this form matches (if selector configured)
            if (formSelector) {
                if (!form || !matchesSelector(form, formSelector)) return;
            }

            // Already counted by handleFormSubmit, on submit ("Any submission") or when the success element
            // appears: counting here too would count it twice with "All conversions"
            var successMethod = goalConfig.successMethod || 'any';
            if (form && form._abtestcraftSubmitSeen && (successMethod === 'any' || successMethod === 'element')) return;
            // Counted on the thank-you page (R13-C5)
            if (successMethod === 'redirect') return;

            sendConversion('form', formGoal.id);
        });
    }

    /**
     * Custom event goal (see ABTestCraft.trackConversion below)
     */
    function trackCustom(eventName) {
        var customGoal = goals.custom;
        if (!customGoal || !customGoal.enabled) {
            console.warn('ABTestCraft: Custom goal not configured');
            return;
        }

        var goalConfig = customGoal.config || {};
        // Support both single eventName (string) and multiple eventNames (array)
        var eventNames = goalConfig.eventNames || [];
        // Backward compatibility: also check single eventName string
        if (goalConfig.eventName && eventNames.length === 0) {
            eventNames = [goalConfig.eventName];
        }

        if (eventNames.indexOf(eventName) !== -1) {
            sendConversion('custom', customGoal.id);
        }
    }

    /**
     * Initialize tracking
     */
    function init() {
        if (stopped) return;
        if (!testHandle) {
            console.warn('ABTestCraft: No test handle configured');
            return;
        }

        // Add click listener for phone, email, download, and page goals
        listen(document, 'click', handleClick, true);
        // A middle click (open in a new tab) fires auxclick, not click
        listen(document, 'auxclick', function(event) {
            if (event.button === 1) handleClick(event);
        }, true);

        // Add form submit listeners (capture for advanced mode; bubble on
        // window for smart mode so cancelled submits can be skipped)
        listen(document, 'submit', handleFormSubmit, true);
        listen(window, 'submit', handleSmartSubmit, false);

        // Setup smart form tracking (for 'smart' mode)
        setupSmartFormTracking();
        checkFreeformPageReloadSuccess();

        // Setup legacy Freeform listener (for 'advanced' mode)
        setupFreeformListener();

        // Push initial test data to dataLayer (on the test's own page only):
        // the plugin's own event, and GA4's recommended event for A/B tests
        if (!offPage) {
            pushToDataLayer('abtestcraft_impression', {});
            if (enableDataLayer && experienceVariant && canReport()) {
                window.dataLayer.push({ 'event': 'experience_impression', 'exp_variant_string': experienceVariant });
            }
        }

        if (canReport()) tagClaritySession();
    }

    /**
     * Tag the Microsoft Clarity session (recordings and heatmaps) with the
     * visitor's version, as a custom tag named abtestcraft_<test handle>, so
     * Clarity can be filtered by version.
     *
     * Uses Clarity's own command queue: the same stub its snippet creates,
     * which the snippet keeps if it already exists. Clarity applies queued
     * commands when it loads, so the tag isn't missed when Clarity is added
     * after the page loads (by a tag manager, or once a visitor accepts a
     * cookie banner). Without Clarity, the queued command is never used.
     */
    function tagClaritySession() {
        window.clarity = window.clarity || function () {
            (window.clarity.q = window.clarity.q || []).push(arguments);
        };
        window.clarity('set', 'abtestcraft_' + testHandle, variant);
    }

    // Initialize when DOM is ready
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

    return { trackCustom: trackCustom, stop: stop };
    }

    function startOnce(config, offPage) {
        if (!config || !config.testHandle || startedHandles[config.testHandle]) return;
        startedHandles[config.testHandle] = true;
        instances.push(start(config, offPage));
    }

    // Custom events reported on this page, kept for tests the page-visit script starts later (their goals count on
    // any page, and the request that finds them ends after the event: R13-C4)
    var earlyEvents = [];

    /**
     * Public API for custom event goals: counts for every test on the page
     * that has a custom goal with this event name
     */
    A.trackConversion = function(eventName) {
        // A page that's arriving in this document: kept for it (its page-visit script says when it starts)
        if (A._next && A._next()) {
            A._q = A._q || [];
            A._q.push([eventName, true]);
            return;
        }
        earlyEvents.push(eventName);
        for (var i = 0; i < instances.length; i++) {
            instances[i].trackCustom(eventName);
        }
    };

    function startLate(config) {
        var first = instances.length;
        startOnce(config, true);
        for (var i = first; i < instances.length; i++) {
            for (var j = 0; j < earlyEvents.length; j++) {
                instances[i].trackCustom(earlyEvents[j]);
            }
        }
    }

    /** Used by the page-visit script to start tests whose goals count on any page */
    A._startPending = function() {
        var pending = A._pending || [];
        A._pending = [];
        for (var i = 0; i < pending.length; i++) {
            startLate(pending[i]);
        }
        // Custom events reported before this script was ready
        var queued = A._q || [];
        A._q = [];
        for (var j = 0; j < queued.length; j++) {
            // (a page cached before 1.10.0 queues the name on its own)
            A.trackConversion([].concat(queued[j])[0]);
        }
    };

    /** The page's own test, and those waiting */
    A._startPage = function() {
        startOnce(window.ABTestCraftConfig, false);
        A._startPending();
    };

    /** Used by the page-visit script as a page starts: the one before it in this document is gone */
    A._newPage = function() {
        var before = instances;
        instances = [];
        startedHandles = Object.create(null);
        earlyEvents = [];
        A._pending = [];
        for (var i = 0; i < before.length; i++) {
            before[i].stop();
        }
    };

    A._startPage();
})();
