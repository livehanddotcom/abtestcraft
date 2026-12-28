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
 *
 * `*` stands for anything, `#` for a number.
 */
final class KnownNames
{
    private const COOKIES = [
        // Google, Meta, Microsoft, LinkedIn, TikTok, Pinterest, X, Reddit, Snap
        '_ga', '_ga_*', '_gid', '_gat*', '_gac_*', '_gcl_*', '_dc_gtm_*', '__utm*', '__gads', '__gpi', '__gpi_optout',
        '__eoi', 'FPID', 'FPLC', 'FPAU', 'FPGCLAW', 'FPGSID', 'AMP_TOKEN', '_gaexp', '_opt_*', '_fbp', '_fbc',
        '_uetsid*', '_uetvid*', '_uetmsclkid*', 'MUID', '_clck', '_clsk', 'li_gc', 'li_sugr', 'li_fat_id', 'li_giant',
        '_li_ss', '_li_dcdm_c', 'ln_or', '_ttp', '_tt_*', 'ttcsid*', '_pin_unauth', '_pinterest_*', '_derived_epik',
        '_epik', '_twpid', '_rdt_uuid', '_rdt_cid', '_rdt_em', '_scid*', '_ScCbts', '_sctr',
        // Analytics, heatmaps, recordings, monitoring, testing tools that work in the browser
        '_hj*', '_pk_*', 'ajs_*', 'amplitude_*', 'amp_*', 'mp_*_mixpanel', '_hp2_*', '_sp_id*', '_sp_ses*', '_ce.*',
        '_CEFT', 'cebs*', '_lfa*', '_lr_*', 's_cc', 's_sq', 's_vi*', 's_fid', 's_nr*', 's_ppv*', 's_ecid', 'AMCV_*',
        'AMCVS_*', '_dd_s', '_mf_*', 'mouseflow', 'fs_uid', 'fs_lua', '_vwo_*', '_vis_opt_*', '_shopify_y',
        '_shopify_s', 'crisp-client*', 'ph_*_posthog', '_pendo_*', '__qca', '__rtbh.*', '_cs_*', '__cuid',
        '_conv_v', '_conv_s', '_conv_r', '_biz_*', '_gd_*', 'sbjs_*', '_ym_*',
        // Marketing and chat
        '__hstc', '__hssc', '__hssrc', 'hubspotutk', 'messagesUtk', '_mkto_trk', 'intercom-*', 'drift_*', 'driftt_*',
        '__zlcmid', '__kla_id', '_mailmunch_*', 'mailmunch_*', '_omappv*', 'omSeen*', 'omCount*', 'visitor_id#',
        'visitor_id#-hash', 'pardot', 'lpv#', '__tawkuuid', 'twk_*', 'TawkConnectionTime', '_attn_*', '__attentive_*',
        '_ok', '_okac', '_okbk', '_okdetect', '_okgid', '_oklv', '_okla', '__leadinfo*', '_zitok', '_calltrk*',
        'calltrk_*', '__ctmid', '_cioid', '_cioanonid', '__adroll*', '__ar_v4', '_te_', 'cto_*', 'criteo*',
        'taboola*', 'outbrain*',
        // Payment and spam protection
        '__stripe_mid', '__stripe_sid', '_GRECAPTCHA', 'cf_chl_*', 'cf_clearance', 'datadome', '_abck', 'bm_*',
        'ak_bmsc', '_px*', 'pxcts',
        // Load balancers and firewalls
        '__cf_bm', '__cfduid', '__cfruid', '__cfseq*', '__cflb', '__cfwaitingroom', '_cfuvid', 'AWSALB*', 'AWSELB*',
        'ARRAffinity*', 'BIGipServer*', 'SERVERID*', 'ROUTEID*', 'incap_ses_*', 'visid_incap_*', 'nlbi_*', 'TS01*',
        'GCLB', 'GAESA', 'INGRESSCOOKIE', 'sticky*', 'DO-LB', 'sucuri_*', 'akavpau_*', 'akaalb_*', 'AKA_A2',
        'fly-*', 'platform_affinity*', 'dtCookie*', 'rxVisitor*', 'rxvt*', 'dtPC*', 'dtSa*',
    ];

    /** Consent banners: what a visitor agreed to counts, their ID and its time don't */
    private const CONSENT_COOKIES = [
        'CookieConsent', 'CookieConsentBulkSetting-*', 'cookieyes-consent', 'cookieyesID', 'cky-consent', 'cmplz_*',
        'OptanonConsent', 'OptanonAlertBoxClosed', 'cc_cookie', 'euconsent', 'euconsent-v2', 'usprivacy', 'uc_settings',
        'uc_user_interaction', 'usercentrics*', 'klaro', 'borlabs-cookie', '_iub_cs-*', 'axeptio_*', 'didomi_token',
        'tarteaucitron', 'truste.*', 'notice_preferences', 'notice_gdpr_prefs', 'notice_behavior', 'notice_poptime',
        'TAconsentID', 'moove_gdpr_popup', 'CookieLawInfoConsent', 'CookieScriptConsent*', 'consentUUID',
        'consentDate', '__cmp*', 'cmapi_*', 'osano_*', 'termly_*', 'cookiefirst-*', 'cookiehub', 'cookiehint*',
        '_evidon_*', 'real_cookie_banner*', '_swb_*', 'FCCDCF', 'FCNEC', 'FCOEC',
    ];

    /** Click and message IDs in the links of ads and newsletters */
    private const PARAMETERS = [
        'gclid', 'gclsrc', 'gbraid', 'wbraid', 'dclid', 'gad', 'gad_source', 'gad_campaignid', 'gadid', 'srsltid',
        '_ga', '_gl', 'fbclid', 'fbadid', 'msclkid', 'ttclid', 'twclid', 'li_fat_id', 'epik', 'rdt_cid', 'ScCid',
        'yclid', '_openstat', 'igshid', 'igsh', 'irclickid', 'irgwc', 'cjevent', 'awc', 'tduid', 'mc_cid', 'mc_eid',
        '_hsenc', '_hsmi', '__hstc', '__hssc', '__hsfp', 'hsa_*', 'hsCtaTracking', 'mkt_tok', '_kx', 'vero_id',
        'vero_conv', 'oly_enc_id', 'oly_anon_id', '_bta_tid', '_bta_c', 's_kwcid', 'ef_id', 'wickedid', 'pk_cid',
        'mtm_cid', 'gdfms', 'gdftrk', 'gdffi', 'obclid', 'tblci', 'dicbo', 'ml_subscriber', 'ml_subscriber_hash',
    ];

    /** The browser's part of any request (Traits looks at some itself) */
    private const BROWSER_HEADERS = [
        'accept', 'accept-charset', 'accept-encoding', 'accept-language', 'cache-control', 'connection',
        'content-length', 'content-type', 'cookie', 'date', 'expect', 'host', 'http2-settings', 'if-match',
        'if-modified-since', 'if-none-match', 'if-range', 'if-unmodified-since', 'keep-alive', 'origin', 'pragma',
        'priority', 'proxy-connection', 'referer', 'sec-ch-ua', 'sec-ch-ua-mobile', 'sec-ch-ua-platform',
        'sec-fetch-mode', 'sec-fetch-site', 'sec-fetch-user', 'te', 'trailer', 'transfer-encoding', 'upgrade',
        'upgrade-insecure-requests', 'user-agent',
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
        '*-trace-id', '*-trace-context', 'x-b3-*', 'b3', 'traceparent', 'tracestate', 'baggage', 'sentry-trace',
        'newrelic', 'x-newrelic-*', 'x-datadog-*', 'x-request-start', 'x-queue-start', 'x-timer', 'x-turbo-request-id',
        // Cloudflare, CloudFront and AWS, Fastly, Akamai, Bunny, Azure, Google Cloud, Fly, Railway, DigitalOcean, ...
        'cdn-loop', 'cf-ray', 'cf-visitor', 'cf-ew-via', 'cf-worker', 'cf-pseudo-ipv4', 'cf-ja3-*', 'cf-ja4*',
        'cf-cache-status', 'cf-edge-*', 'cf-bot-*', 'cf-threat-score', 'cf-verified-bot', 'x-amz-cf-id',
        'x-amz-cf-pop', 'x-amz-date', 'x-amz-content-sha256', 'x-amz-source-*', 'x-amzn-trace-id', 'x-amzn-tls-*',
        'cloudfront-forwarded-proto', 'cloudfront-viewer-address', 'cloudfront-viewer-http-version',
        'cloudfront-viewer-ja3-*', 'cloudfront-viewer-ja4-*', 'cloudfront-viewer-tls', 'cloudfront-viewer-header-*',
        'fastly-ff', 'fastly-ssl', 'fastly-client', 'fastly-orig-*', 'fastly-soc-*', 'x-varnish', 'x-varnish-*',
        'x-cache*', 'x-served-by', 'x-backend*', 'x-akamai-*', 'akamai-*', 'cdn-requestid', 'cdn-proxyver', 'cdn-*id',
        'x-azure-*', 'x-arr-ssl', 'x-arr-log-id', 'x-site-deployment-id', 'was-default-hostname', 'disguised-host',
        'max-forwards', 'x-waws-*', 'x-appservice-*', 'x-appengine-request-log-id', 'x-appengine-https',
        'x-appengine-user-ip', 'x-appengine-default-version-hostname', 'fly-*', 'x-railway-*', 'x-render-*', 'render-*',
        'rndr-*', 'x-do-*', 'do-*', 'x-koyeb-*', 'x-sucuri-*', 'x-incap-*', 'incap-*', 'client-disposition',
        'client-ssl', 'x-ngrok-*', 'x-ddev-*',
    ];

    /** PHP's `$_SERVER`: what it says about any request, and the headers again */
    private const SERVER_VARIABLES = [
        'HTTP_*', 'HTTPS', 'HTTP2', 'H2*', 'REQUEST_*', 'QUERY_STRING', 'CONTENT_*', 'SERVER_*', 'SCRIPT_*',
        'DOCUMENT_*', 'PATH_*', 'ORIG_*', 'PHP_SELF', 'PHP_AUTH_*', 'AUTH_TYPE', 'GATEWAY_INTERFACE', '*_ADDR',
        'REMOTE_PORT', 'REMOTE_HOST', 'STATUS', 'URL', 'UNIQUE_ID', 'SSL_TLS_SNI', 'SSL_VERSION*', 'SSL_PROTOCOL',
        'SSL_SECURE_RENEG', 'SSL_COMPRESS_METHOD', 'SSL_CIPHER*', 'SSL_SESSION_*', 'SSL_SERVER_*', 'argc', 'argv',
    ];

    /** @var array<string, string> The pattern made from each list */
    private static array $patterns = [];

    public static function isCookie(string $name): bool
    {
        return preg_match(self::$patterns['cookies'] ??= self::pattern(self::COOKIES), $name) === 1;
    }

    public static function isConsentCookie(string $name): bool
    {
        return preg_match(self::$patterns['consent'] ??= self::pattern(self::CONSENT_COOKIES), $name) === 1;
    }

    public static function isParameter(string $name): bool
    {
        return preg_match(self::$patterns['parameters'] ??= self::pattern(self::PARAMETERS), $name) === 1;
    }

    /** @param string $name In lower case */
    public static function isBrowserHeader(string $name): bool
    {
        return in_array($name, self::BROWSER_HEADERS, true);
    }

    /** @param string $name In lower case */
    public static function isNetworkHeader(string $name): bool
    {
        return preg_match(self::$patterns['network'] ??= self::pattern(self::NETWORK_HEADERS), $name) === 1;
    }

    public static function isServerVariable(string $name): bool
    {
        return preg_match(self::$patterns['server'] ??= self::pattern(self::SERVER_VARIABLES), $name) === 1;
    }

    /**
     * Whether a name is on a site's own list (config/abtestcraft.php)
     *
     * @param string[] $names
     */
    public static function isListed(string $name, array $names): bool
    {
        return $names !== [] && preg_match(self::pattern($names), $name) === 1;
    }

    /** @param string[] $names */
    private static function pattern(array $names): string
    {
        $parts = array_map(
            static fn($name) => strtr(preg_quote((string) $name, '~'), ['\*' => '.*', '\#' => '\d+']),
            $names,
        );

        return '~^(?:' . implode('|', $parts) . ')$~Di';
    }
}
