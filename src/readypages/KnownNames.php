<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

/**
 * Cookies, address parameters and request headers that come with nearly every visit and that no page is made from:
 * the IDs and times of analytics, ad networks, chat widgets, consent banners, hosts and proxies. For these only
 * whether they're there counts (Traits), and a page with such a value in it is never shared.
 *
 * A name belongs here only if its value can't choose what a page shows. One that's missing costs speed (its visitors
 * get the page as it's always been made); a wrong one could show someone the wrong page. So no name that can say who
 * is signed in: `X-Forwarded-User`, `X-Amzn-Oidc-Identity`, `X-MS-Client-Principal-Name`, a client certificate's.
 * A campaign's own name or number in an ad's link does choose pages: those are on a list of their own (CAMPAIGNS).
 *
 * `*` stands for anything, `#` for a number. Names are known by the entry they're like: there's no end to `_ga_*`.
 */
final class KnownNames
{
    private const COOKIES = [
        // Google, Meta, Microsoft, LinkedIn, TikTok, Pinterest, X, Reddit, Snap
        '_ga', '_ga_*', '_gid', '_gat*', '_gac_*', '_gcl_*', '_dc_gtm_*', '__utm*', '__gads', '__gpi', '__gpi_optout',
        '__gsas', '__eoi', '_gali', '_dcid', '_gtmeec', 'FPID', 'FPLC', 'FPAU', 'FPGCL*', 'FPGSID', '_fbp', '_fbc',
        '_uetsid*', '_uetvid*', '_uetmsclkid*', 'MUID', '_clck', '_clsk', 'li_gc', 'li_sugr', 'li_fat_id', 'li_giant',
        '_li_ss', '_li_dcdm_c', 'ln_or', '_ttp', '_tt_*', 'ttcsid*', '_pin_unauth', '_pinterest_*', '_derived_epik',
        '_epik', '_twpid', '_rdt_uuid', '_rdt_cid', '_rdt_em', 'reddit_*', '_scid*', '_scclid', '_ScCbts', '_sctr',
        '_schn', 'uet_vid',
        // (An ad's click ID, which many sites' own scripts keep like this for their forms)
        'gclid', 'gbraid', 'wbraid', 'fbclid', 'msclkid', 'ttclid', 'twclid',
        // Analytics, heatmaps, recordings, monitoring, testing tools that work in the browser
        '_hj*', '_pk_*', 'matomo_*', 'ajs_*', 'amplitude_*', 'amp_*', 'mp_*_mixpanel', '_hp2_*', '_hp5_*', '_sp_id*',
        '_sp_ses*', '_ce.*', '_ceir', '_cer.*', '_CEFT', 'cebs*', '_lfa*', '_lr_*', 's_vi*', 's_fid', 's_ecid',
        'AMCV_*', 'AMCVS_*', 'kndctr_*', 'com.adobe.alloy.*', 'mbox', '_dd_s', '_mf_*', 'mf_*', 'mouseflow', 'fs_uid',
        'fs_lua', '_vwo_*', '_shopify_y', '_shopify_s', '_shopify_sa_*', 'crisp-client*', 'ph_*_posthog', '_pendo_*',
        '__qca', '__rtbh.*', '_cs_*', '__cuid', '_conv_v', '_conv_s', '_biz_*', '_gd_*', '_ym_*', '_lo_*', '__lotl',
        '__lotr', '__insp_*', 'stg_*', '_stg_*', 'nmstat', 'QSI_*', '_ALGOLIA', 'muxData', '_chartbeat*', '_cb',
        '_cb_*', '_parsely_*', 'atidvisitor', 'atuserid', 'pa_user', '_pcid', '_pctx', '_pprv', '_pcus', 'ai_user',
        'ai_session', 'rl_*', 'optimizely*', 'ABTasty*', 'Hm_*', 'HMACCOUNT', '_evga_*', '_sfid_*', '_its.*', 'ictf_*',
        'sliguid', 'slireg', 'slirequested', '_reb2b*', 'cb_anonymous_id', 'cb_user_id', 'cb_group_id',
        // (Cloudflare's Zaraz, for any of these)
        'cfz_*', 'cfzs_*',
        // Marketing and chat
        '__hstc', '__hssc', '__hssrc', 'hubspotutk', 'messagesUtk', '_mkto_trk', 'intercom-*', 'drift_*', 'driftt_*',
        '__zlcmid', '__kla_id', '_mailmunch_*', 'mailmunch_*', '_omappv*', 'visitor_id#', 'visitor_id#-hash',
        'pardot', '__tawkuuid', 'twk_*', 'TawkConnectionTime', '_attn_*', '__attentive_*', '_ok', '_okac', '_okbk',
        '_okdetect', '_okgid', '_oklv', '_okla', '__leadinfo*', '_zitok', '_calltrk*', 'calltrk_*', '__ctmid',
        '_cio', '_cioid', '_cioanonid', 'cioFT', 'cioLT', '__adroll*', '__ar_v4', '_te_', 'cto_*', 'criteo*',
        'taboola*', 'outbrain*', 'prism_*', '__ss', '__ss_*', '_li_id*', '_li_ses*', 'wc_visitor', 'wc_client*',
        'wc_swap', 'acalltracker*', 'ubvs', 'ubvt', 'ubpv', 'hblid', 'olfsk', 'wcsid', 'tawk_*', 'TawkCookie',
        'SnapABug*', 'wisepops*', '_sn_a', '_sn_m', '_sn_n', 'sqzl_*', 'AwinChannelCookie', 'adformfrpid', '_cq_duid',
        '_cq_suid', '_rd_wa_*', '_sp_wa_*', '__exponea_*', '__q_state_*', '__q_domainTest', 'sib_cuid', '_fw_crm_v',
        'stape*', '_sbp*', 'awin_*', '_aw_m_*', '_aw_sn_*', 'rakuten_*', 'rmStore*', 'IR_*', 'cje',
        // Payment and spam protection
        '__stripe_mid', '__stripe_sid', '_GRECAPTCHA', 'cf_chl_*', 'cf_clearance', 'datadome', '_abck', 'bm_*',
        'ak_bmsc', '_px*', 'pxcts',
        // Firewalls
        '__cf_bm', '__cfduid', '__cfruid', '__cfseq*', '__cfwaitingroom*', '_cfuvid', 'cf_ob_info', 'cf_use_ob',
        'incap_ses_*', 'visid_incap_*', 'reese84', 'TS01*', 'TSPD_*', 'aws-waf-token', 'sucuri_*', 'akavpau_*',
        'dtCookie*', 'rxVisitor*', 'rxvt*', 'dtPC*', 'dtSa*', 'dtLatC*',
    ];

    /** The same kind of cookies, but with one value for many visitors: load balancers', a page's or a day's */
    private const COMMON_COOKIES = [
        'AWSALB*', 'AWSELB*', 'ARRAffinity*', 'BIGipServer*', 'SERVERID*', 'ROUTEID*', '__cflb', 'nlbi_*', 'GCLB',
        'GAESA', 'INGRESSCOOKIE', 'sticky*', 'DO-LB', 'akaalb_*', 'AKA_A2', 'fly-*', 'platform_affinity*',
        'NSC_*', 'ASLBSA*', 'ApplicationGatewayAffinity*', 'AlteonP',
        '_gaexp', '_opt_*', '_vis_opt_*', 's_cc', 's_sq', 's_nr*', 's_ppv*', 'sbjs_*', 'lpv#', 'ajs_group*',
        'AMP_TOKEN', 'omSeen*', 'omCount*', '_conv_r',
    ];

    /**
     * Consent banners: what a visitor agreed to counts, their ID and its time don't (ConsentAnswers). Most of them say
     * what they are: `CookieConsent`, `cookieyes-consent`, `OptanonConsent`, `euconsent-v2`, `cf_consent`, ...
     */
    private const CONSENT_COOKIES = [
        '*consent*', 'cookieyesID', 'cmplz_*', 'OptanonAlertBoxClosed', 'cc_cookie', 'usprivacy', 'uc_settings',
        'uc_user_interaction', 'usercentrics*', 'klaro', 'borlabs-cookie', '_iub_cs-*', 'axeptio_*', 'didomi_token',
        'tarteaucitron', 'truste.*', 'notice_preferences', 'notice_gdpr_prefs', 'notice_behavior', 'notice_poptime',
        'moove_gdpr_popup', '__cmp*', 'cmapi_*', 'osano_*', 'termly_*', '__tlbcpv', '__tltpl_*', '__tluid',
        'cookiefirst-*', 'cookiehub', 'cookiehint*', '_evidon_*', 'real_cookie_banner*', '_swb_*', 'FCCDCF', 'FCNEC',
        'FCOEC', 'CookieControl', '__hs_*', 'ppms_privacy_*', 'TC_PRIVACY*',
    ];

    /**
     * IDs of a click or a person in the links of ads and newsletters. Not what's the same for everyone who followed a
     * link: whoever shares an ID with another counts as the same person (SeenPages).
     */
    private const CLICK_IDS = [
        'gclid', 'gbraid', 'wbraid', 'dclid', 'srsltid', '_ga', '_gl', 'fbclid', 'msclkid', 'ttclid', 'twclid',
        'li_fat_id', 'epik', 'rdt_cid', 'ScCid', 'yclid', 'ysclid', 'ndclid', 'qclid', 'igshid', 'igsh', 'irclickid',
        'cjevent', 'awc', 'ranSiteID', 'tduid', 'mc_eid', '_hsenc', '__hstc', '__hssc', '__hsfp', 'mkt_tok', '_kx',
        '_ke', 'vero_id', 'vero_conv', 'oly_enc_id', 'oly_anon_id', '_bta_tid', 'ef_id', 'wickedid', 'obclid', 'tblci',
        'dicbo', 'ml_subscriber', 'ml_subscriber_hash', 'pk_vid', 'mtm_vid', 'matomo_vid', 'vgo_ee', '__s',
        'ck_subscriber_id', '_bhlid', 'ss_email_id', 'sfmc_id', 'et_rid', 'sc_uid', 'sc_eh', 'elq', 'elqak',
        'bsft_uid', 'bsft_clkid', 'bsft_mid', 'at_recipient_id',
    ];

    /** ... and what says which campaign, ad or search word it was: a page can be made for one */
    private const CAMPAIGNS = [
        'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'utm_id', 'utm_source_platform',
        'utm_creative_format', 'utm_marketing_tactic', 'utm_*', 'gclsrc', 'gad', 'gad_source', 'gad_campaignid',
        'gadid', 'campaignid', 'adgroupid', 'fbadid', '_openstat', 'irgwc', 'cjdata', 'ranMID', 'ranEAID', 'mc_cid',
        '_hsmi', 'hsCtaTracking', 'hsa_acc', 'hsa_cam', 'hsa_grp', 'hsa_ad', 'hsa_src', 'hsa_tgt', 'hsa_kw', 'hsa_mt',
        'hsa_net', 'hsa_ver', 'hsa_la', 'hsa_ol', 'hsa_*', 's_kwcid', 's_cid', '_bta_c', 'gdfms', 'gdftrk', 'gdffi',
        'pk_campaign', 'pk_cpn', 'pk_kwd', 'pk_keyword', 'pk_source', 'pk_medium', 'pk_content', 'pk_cid', 'pk_id',
        'mtm_*', 'matomo_*', 'piwik_*', 'ss_source', 'ss_campaign_*', 'sfmc_activityid', 'et_cid', 'sc_src', 'sc_lid',
        'sc_llid', 'elqTrackId', 'elqTrack', 'elqaid', 'elqat', 'elqCampaignId', 'bsft_*', 'at_*', 'itm_*', 'cmpid',
        'wt_mc', 'xtor', 'cm_mmc*',
    ];

    /**
     * The browser's part of any request (Traits looks at some itself), and how it was sent: `early-data` is for one
     * that came before the connection was ready. Not `origin` and `content-type`: no browser sends them when someone
     * opens a page, and a site can answer with the same.
     */
    private const BROWSER_HEADERS = [
        'accept', 'accept-charset', 'accept-encoding', 'accept-language', 'cache-control', 'connection',
        'content-length', 'cookie', 'date', 'early-data', 'expect', 'host', 'http2-settings', 'if-match',
        'if-modified-since', 'if-none-match', 'if-range', 'if-unmodified-since', 'keep-alive', 'pragma',
        'priority', 'proxy-connection', 'purpose', 'referer', 'sec-ch-ua', 'sec-ch-ua-mobile', 'sec-ch-ua-platform',
        'sec-fetch-mode', 'sec-fetch-site', 'sec-fetch-user', 'sec-purpose', 'te', 'trailer', 'transfer-encoding',
        'upgrade', 'upgrade-insecure-requests', 'user-agent',
    ];

    /**
     * What no browser sends when someone opens a page: only scripts and services do, or somebody by hand. Sites give
     * them something else than the page (htmx a part of it), and Craft leaves out the scripts one of these names.
     */
    private const SCRIPT_HEADERS = [
        'x-requested-with', 'origin', 'content-type', 'authorization', 'accept-charset', 'x-http-method-override',
        'x-craft-*', 'x-registered-*', 'x-debug*', 'x-pjax*', 'x-jax*', 'hx-*', 'turbo-*', 'x-inertia*', 'x-livewire*',
        'x-up-*', 'x-form-monitor-*',
    ];

    /** What proxies and hosts say about the request itself: the visitor's IP, its path, its time, its ID */
    private const NETWORK_HEADERS = [
        'via', 'forwarded', 'x-forwarded', 'x-forwarded-for', 'x-forwarded-by', 'x-forwarded-host', 'x-forwarded-https',
        'x-forwarded-method', 'x-forwarded-path', 'x-forwarded-port', 'x-forwarded-prefix', 'x-forwarded-proto',
        'x-forwarded-protocol', 'x-forwarded-scheme', 'x-forwarded-server', 'x-forwarded-ssl', 'x-forwarded-uri',
        'x-original-forwarded-for', 'x-original-host', 'x-original-ip', 'x-original-method', 'x-original-proto',
        'x-original-uri', 'x-original-url', 'x-rewrite-url', 'x-host', 'x-port', 'x-scheme', 'x-https', 'x-ssl',
        'x-ssl-cipher', 'x-ssl-protocol', 'x-real-ip', 'x-real-port', 'x-client-ip', 'x-client-port',
        'x-cluster-client-ip', 'x-remote-addr', 'x-remote-ip', 'x-remote-port', 'client-ip', 'true-client-ip',
        '*-connecting-ip', '*-connecting-ipv6', '*-client-ip', 'x-envoy-*',
        'request-id', 'request-context', '*-request-id', '*-requestid', '*-correlation-id', 'correlation-id',
        'x-unique-id', '*-trace-id', '*-trace-context', 'x-b3-*', 'b3', 'traceparent', 'tracestate', 'baggage',
        'sentry-trace', 'newrelic', 'x-newrelic-*', 'x-datadog-*', 'x-request-start', 'x-queue-start', 'x-timer',
        'x-turbo-request-id',
        // Cloudflare, CloudFront and AWS, Fastly, Akamai, Bunny, Azure, Google Cloud, Fly, Railway, DigitalOcean, ...
        'cdn-loop', 'cf-ray', 'cf-visitor', 'cf-ew-via', 'cf-worker', 'cf-pseudo-ipv4', 'cf-ja3-*', 'cf-ja4*',
        'cf-cache-status', 'cf-edge-*', 'cf-bot-*', 'cf-threat-score', 'cf-verified-bot', 'cf-warp-tag-*',
        'cf-0rtt-unique',
        'x-amz-cf-id', 'x-amz-cf-pop', 'x-amz-date', 'x-amz-content-sha256', 'x-amz-source-*', 'x-amzn-trace-id',
        'x-amzn-tls-*',
        'cloudfront-forwarded-proto', 'cloudfront-viewer-address', 'cloudfront-viewer-http-version',
        'cloudfront-viewer-ja3-*', 'cloudfront-viewer-ja4-*', 'cloudfront-viewer-tls', 'cloudfront-viewer-header-*',
        'fastly-ff', 'fastly-ssl', 'fastly-client', 'fastly-orig-*', 'fastly-soc-*', 'x-varnish', 'x-varnish-*',
        'x-cache*', 'x-served-by', 'x-backend*', 'x-akamai-*', 'akamai-*', 'cdn-requestid', 'cdn-proxyver', 'cdn-*id',
        'x-azure-*', 'x-arr-ssl', 'x-arr-log-id', 'x-site-deployment-id', 'was-default-hostname', 'disguised-host',
        'max-forwards', 'x-waws-*', 'x-appservice-*', 'x-appengine-request-log-id', 'x-appengine-https',
        'x-appengine-user-ip', 'x-appengine-default-version-hostname', 'fly-*', 'x-railway-*', 'x-render-*', 'render-*',
        'rndr-*', 'x-do-*', 'do-*', 'x-koyeb-*', 'x-sucuri-*', 'x-incap-*', 'incap-*', 'client-disposition',
        'client-ssl', 'x-ngrok-*', 'x-ddev-*', 'x-vercel-*', 'x-nf-client-connection-ip', 'x-nf-sign',
    ];

    /** PHP's `$_SERVER`: what it says about any request, and the headers again */
    private const SERVER_VARIABLES = [
        'HTTP_*', 'HTTPS', 'HTTP2', 'H2*', 'REQUEST_*', 'QUERY_STRING', 'CONTENT_*', 'SERVER_*', 'SCRIPT_*',
        'DOCUMENT_*', 'PATH_*', 'ORIG_*', 'PHP_SELF', 'PHP_AUTH_*', 'AUTH_TYPE', 'GATEWAY_INTERFACE', '*_ADDR',
        'REMOTE_PORT', 'REMOTE_HOST', 'STATUS', 'URL', 'UNIQUE_ID', 'SSL_TLS_SNI', 'SSL_VERSION*', 'SSL_PROTOCOL',
        'SSL_SECURE_RENEG', 'SSL_COMPRESS_METHOD', 'SSL_CIPHER*', 'SSL_SESSION_*', 'SSL_SERVER_*', 'argc', 'argv',
        // The server's own, another for each of a site's: containers, AWS Lambda
        'HOSTNAME', 'LAMBDA_*', '_X_AMZN_*', 'AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY', 'AWS_SESSION_TOKEN',
        'AWS_CONTAINER_*', 'AWS_LAMBDA_*', 'AWS_REQUEST_ID',
    ];

    /** @var array<string, string> The pattern made from each list */
    private static array $patterns = [];

    /** The entry a cookie's name is like; null for any other cookie */
    public static function cookie(string $name): ?string
    {
        return self::entry([...self::COOKIES, ...self::COMMON_COOKIES], $name, 'cookies');
    }

    /** Whether many visitors have the same value in it */
    public static function isCommonCookie(string $name): bool
    {
        return self::entry(self::COMMON_COOKIES, $name, 'common') !== null;
    }

    public static function consentCookie(string $name): ?string
    {
        return self::entry(self::CONSENT_COOKIES, $name, 'consent');
    }

    public static function clickId(string $name): ?string
    {
        return self::entry(self::CLICK_IDS, $name, 'clicks');
    }

    public static function campaign(string $name): ?string
    {
        return self::entry(self::CAMPAIGNS, $name, 'campaigns');
    }

    /**
     * Which of the parameters are mentioned in a template or a site's own code. (Craft gives out all of an address's
     * parameters at once: which one is looked at, can't be noticed.)
     *
     * @return string[]
     */
    public static function parametersIn(string $code): array
    {
        self::$patterns['mentioned'] ??= '~(?<![\w-])(?:' . implode('|', array_map(
            static fn(string $entry) => self::part($entry),
            [...self::CLICK_IDS, ...self::CAMPAIGNS],
        )) . ')(?![\w-])~';
        preg_match_all(self::$patterns['mentioned'], $code, $found);

        return array_values(array_unique($found[0]));
    }

    /** @param string $name In lower case */
    public static function isBrowserHeader(string $name): bool
    {
        return in_array($name, self::BROWSER_HEADERS, true);
    }

    /** @param string $name In lower case */
    public static function isScriptHeader(string $name): bool
    {
        return self::entry(self::SCRIPT_HEADERS, $name, 'scripts') !== null;
    }

    /** @param string $name In lower case */
    public static function networkHeader(string $name): ?string
    {
        return self::entry(self::NETWORK_HEADERS, $name, 'network');
    }

    public static function isServerVariable(string $name): bool
    {
        return self::entry(self::SERVER_VARIABLES, $name, 'server') !== null;
    }

    /**
     * The entry of a site's own list (config/abtestcraft.php) a name is like
     *
     * @param string[] $names
     */
    public static function listed(string $name, array $names): ?string
    {
        return $names === [] ? null : self::entry(array_values($names), $name);
    }

    /**
     * @param list<string> $entries
     * @param string|null $key To keep the pattern for the next name
     */
    private static function entry(array $entries, string $name, ?string $key = null): ?string
    {
        $pattern = $key === null ? null : self::$patterns[$key] ?? null;
        if ($pattern === null) {
            $parts = array_map(
                static fn(int $i, string $entry) => self::part($entry, '.*') . "(*MARK:$i)",
                array_keys($entries),
                $entries,
            );
            $pattern = '~^(?:' . implode('|', $parts) . ')$~Dsi';
            if ($key !== null) {
                self::$patterns[$key] = $pattern;
            }
        }

        return preg_match($pattern, $name, $found) === 1 ? $entries[(int) $found['MARK']] : null;
    }

    private static function part(string $entry, string $anything = '\w+'): string
    {
        return strtr(preg_quote($entry, '~'), ['\*' => $anything, '\#' => '\d+']);
    }
}
