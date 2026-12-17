<?php
/**
 * Plugin Name: P4B Meta Pixel Hygiene
 * Description: Keeps crawlers out of the Meta Conversions API events sent by Facebook for WooCommerce, stops crawler-triggered ?add-to-cart= GETs, and prevents duplicate browser Purchase events when a thank-you page is re-executed from the browser cache.
 *
 * Background (Sept 2026 investigation):
 *  - Facebook for WooCommerce sends a server-side (CAPI) PageView / ViewCategory / ViewContent /
 *    Search / AddToCart event on every page render. Its built-in crawler filter only knows Meta's
 *    own crawlers and the word "crawler", so SemrushBot, MJ12bot, PetalBot, GPTBot, curl, empty
 *    user agents etc. produced ~1,000 server PageViews per hour against ~30 real browser PageViews.
 *  - Category pages contain crawlable "?add-to-cart=ID" links; a GET on them triggers
 *    woocommerce_add_to_cart and therefore a server-side AddToCart event. Bots ignoring robots.txt
 *    caused bursts of 15-35 AddToCart events per hour with zero checkouts.
 *  - The plugin's "stale page" branch fires browser events WITHOUT an eventID when the page is
 *    executed more than 30 minutes after it was generated (tab restore, back navigation from disk
 *    cache, reopening the confirmation). On the thank-you page that re-fires Purchase in a way Meta
 *    cannot deduplicate. This site has no full-page cache, so keeping the eventID is always safe.
 *
 * Remove this file to restore the plugin's default behaviour.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class P4B_Meta_Pixel_Hygiene {

	/** Must mirror $cache_threshold in WC_Facebookcommerce_Pixel::build_event(). */
	const CACHE_THRESHOLD = 1800;

	/** Lower-case substrings that identify automated clients. Matched against the User-Agent. */
	const UA_PATTERNS = array(
		// generic
		'bot', 'crawl', 'spider', 'slurp', 'scraper', 'fetch', 'headless', 'phantomjs', 'selenium',
		'puppeteer', 'playwright', 'validator', 'monitor', 'preview', 'lighthouse', 'pagespeed',
		// http libraries / cli clients
		'curl/', 'wget/', 'python', 'go-http', 'java/', 'okhttp', 'httpclient', 'libwww', 'lwp-',
		'scrapy', 'axios/', 'postmanruntime', 'insomnia', 'http_request', 'wordpress/',
		// SEO / index / AI crawlers that do not carry "bot" in the UA
		'semrush', 'ahrefs', 'mj12', 'petal', 'baidu', 'yandex', 'duckduck', 'dataforseo', 'sitebulb',
		'screaming frog', 'perplexity', 'chatgpt', 'oai-search', 'claude', 'anthropic', 'bytespider',
		'meta-external', 'facebookexternalhit', 'whatsapp', 'skypeuripreview', 'ia_archiver', 'archive.org',
		'censys', 'shodan', 'zgrab', 'masscan', 'nmap',
	);

	/** @var array<int, array{url: string, args: array}> Queued CAPI HTTP POSTs to flush after response. */
	private static $queued_capi_requests = array();

	/** @var bool Whether the shutdown CAPI flush is currently running. */
	private static $flushing_capi = false;

	/** @var bool Whether the shutdown hook has been registered. */
	private static $shutdown_registered = false;

	public static function init(): void {
		// 1. Keep automated clients out of the Conversions API.
		add_filter( 'wc_facebook_is_crawler_request', array( __CLASS__, 'filter_is_crawler_request' ), 10, 2 );

		// 2. Ignore ?add-to-cart= GETs from automated or cookieless clients (runs before WC_Form_Handler at priority 20).
		add_action( 'wp_loaded', array( __CLASS__, 'drop_automated_add_to_cart' ), 15 );

		// 3. Do not start a new wp_woocommerce_sessions DB row on stateless GeoIP lookups (prevents 30k+ bot session rows/day).
		//    GeoIP country detection still runs on every page, and once a real shopper adds to cart (has_session() === true),
		//    woocommerce-eu-vat-compliance-premium still stores vat_country_widget_choice in their session.
		add_filter( 'wc_vat_start_session_for_geoip', '__return_false' );

		// 4. Defer & batch Facebook Conversions API (CAPI) HTTP POSTs until after the response is sent to the browser
		//    via fastcgi_finish_request(), so real customers never wait on graph.facebook.com and multi-event pages
		//    (e.g. PageView + ViewContent / Purchase) send a single batched POST instead of 2-3 blocking POSTs.
		add_filter( 'pre_http_request', array( __CLASS__, 'defer_capi_pixel_events' ), 10, 3 );

		// 5. Never let the pixel drop eventIDs on "stale" pages; suppress Purchase re-fires on the thank-you page.
		add_action( 'wp_footer', array( __CLASS__, 'print_stale_page_guard' ), 1 );

		// 6. Keep Action Scheduler retention to 7 days instead of 30 days to prevent wp_actionscheduler_actions
		//    and wp_actionscheduler_logs bloat from high-frequency Facebook & WooCommerce background jobs.
		add_filter(
			'action_scheduler_retention_period',
			static function (): int {
				return 7 * DAY_IN_SECONDS;
			}
		);
	}

	/**
	 * Whether the current HTTP request looks automated (crawler, script, empty UA, or forged origin Referer).
	 */
	public static function is_automated_request(): bool {
		static $result = null;
		if ( null !== $result ) {
			return $result;
		}

		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? strtolower( trim( (string) $_SERVER['HTTP_USER_AGENT'] ) ) : '';

		if ( '' === $ua ) {
			return $result = true;
		}

		foreach ( self::UA_PATTERNS as $pattern ) {
			if ( false !== strpos( $ua, $pattern ) ) {
				return $result = true;
			}
		}

		// Every real browser sends Accept-Language; scripted clients and most scrapers do not.
		if ( empty( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) ) {
			return $result = true;
		}

		// Real browsers always serialize an origin-only Referer with a trailing slash (e.g. "https://parts4boats.de/").
		// A bare scheme+host Referer with no trailing slash (e.g. "https://parts4boats.de") is a forged scraper header.
		if ( ! empty( $_SERVER['HTTP_REFERER'] ) && 1 === preg_match( '#^https?://[^/]+$#', trim( (string) $_SERVER['HTTP_REFERER'] ) ) ) {
			return $result = true;
		}

		return $result = false;
	}

	/**
	 * Whether the current request is a GET on a ?add-to-cart= URL.
	 */
	private static function is_get_add_to_cart_request(): bool {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';
		return 'GET' === $method && isset( $_GET['add-to-cart'] );
	}

	/**
	 * Filter for Facebook for WooCommerce: treat automated requests as crawlers so no CAPI event is sent.
	 *
	 * A GET add-to-cart request from a client that carries no cookies at all is also excluded: no
	 * real shopper reaches that URL without having visited a page first, but non-JS clients do.
	 */
	public static function filter_is_crawler_request( $is_crawler, $user_agent ): bool {
		if ( $is_crawler ) {
			return true;
		}
		if ( self::is_automated_request() ) {
			return true;
		}
		if ( self::is_get_add_to_cart_request() && empty( $_COOKIE ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Remove the add-to-cart request var so WC_Form_Handler::add_to_cart_action() does nothing
	 * for automated clients or stateless (cookieless) GET ?add-to-cart= scraper hits.
	 * Real shoppers use POST /?wc-ajax=add_to_cart (or POST on single product pages), or already
	 * carry first-party cookies from the archive page where they clicked the link.
	 */
	public static function drop_automated_add_to_cart(): void {
		if ( ! self::is_get_add_to_cart_request() ) {
			return;
		}
		if ( self::is_automated_request() || empty( $_COOKIE ) ) {
			unset( $_REQUEST['add-to-cart'], $_GET['add-to-cart'] );
		}
	}

	/**
	 * Intercepts outbound Meta CAPI Pixel event POSTs during frontend/AJAX requests, queues them,
	 * and flushes them in a single batched POST on shutdown after fastcgi_finish_request().
	 *
	 * @param false|array|\WP_Error $pre         Preemptive return value.
	 * @param array                 $parsed_args HTTP request arguments.
	 * @param string                $url         Request URL.
	 * @return false|array|\WP_Error
	 */
	public static function defer_capi_pixel_events( $pre, array $parsed_args, string $url ) {
		if ( false !== $pre || self::$flushing_capi ) {
			return $pre;
		}

		// Only defer in-flight web requests (not CLI or background WP-Cron jobs).
		if ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return $pre;
		}

		$method = isset( $parsed_args['method'] ) ? strtoupper( (string) $parsed_args['method'] ) : 'GET';
		if ( 'POST' !== $method ) {
			return $pre;
		}

		// Match only Meta Graph API Pixel events endpoint: https://graph.facebook.com/{version}/{pixel_id}/events
		if ( 1 !== preg_match( '#^https://graph\.facebook\.com/[^/]+/\d+/events(?:\?|$)#', $url ) ) {
			return $pre;
		}

		self::$queued_capi_requests[] = array(
			'url'  => $url,
			'args' => $parsed_args,
		);

		if ( ! self::$shutdown_registered ) {
			self::$shutdown_registered = true;
			add_action( 'shutdown', array( __CLASS__, 'flush_queued_capi_requests' ), 9999 );
		}

		return array(
			'headers'       => array( 'content-type' => 'application/json' ),
			'body'          => '{"events_received":1}',
			'response'      => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'       => array(),
			'http_response' => null,
		);
	}

	/**
	 * Flushes the response to the browser (so the customer experiences zero CAPI latency) and then
	 * sends all queued CAPI events for this request in a single batched Graph API POST.
	 */
	public static function flush_queued_capi_requests(): void {
		if ( empty( self::$queued_capi_requests ) ) {
			return;
		}

		$queue                      = self::$queued_capi_requests;
		self::$queued_capi_requests = array();

		if ( function_exists( 'fastcgi_finish_request' ) && ! headers_sent() ) {
			// Ensure any open output buffers and headers are sent before detaching from the client.
			fastcgi_finish_request();
		} elseif ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}

		self::$flushing_capi = true;

		// Merge multiple events targeting the same Graph API endpoint into a single batched request.
		$batches = array();
		foreach ( $queue as $item ) {
			$url  = $item['url'];
			$args = $item['args'];
			$body = isset( $args['body'] ) && is_string( $args['body'] ) ? json_decode( $args['body'], true ) : null;

			if ( is_array( $body ) && isset( $body['data'] ) && is_array( $body['data'] ) ) {
				if ( ! isset( $batches[ $url ] ) ) {
					$batches[ $url ] = array(
						'args'    => $args,
						'payload' => $body,
					);
				} else {
					$batches[ $url ]['payload']['data'] = array_merge(
						$batches[ $url ]['payload']['data'],
						$body['data']
					);
				}
			} else {
				$args['timeout']  = 4;
				$args['blocking'] = true;
				wp_safe_remote_post( $url, $args );
			}
		}

		foreach ( $batches as $url => $batch ) {
			$args             = $batch['args'];
			$args['body']     = wp_json_encode( $batch['payload'] );
			$args['timeout']  = 4;
			$args['blocking'] = true;
			wp_safe_remote_post( $url, $args );
		}

		self::$flushing_capi = false;
	}

	/**
	 * Printed at wp_footer priority 1, i.e. before the plugin's inline event script (priority 20).
	 */
	public static function print_stale_page_guard(): void {
		if ( is_admin() ) {
			return;
		}

		$purchase_event_id = '';
		if ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) {
			$order_id = absint( get_query_var( 'order-received' ) );
			$order    = $order_id ? wc_get_order( $order_id ) : false;
			if ( $order ) {
				$purchase_event_id = (string) $order->get_meta( '_meta_event_id' );
			}
		}
		?>
<script id="p4b-meta-pixel-hygiene">
(function () {
	var generated = window.__wc_fb_page_generated;
	if (!generated) { return; }
	var now = Math.floor(Date.now() / 1000);
	var stale = (now - generated) > <?php echo (int) self::CACHE_THRESHOLD; ?>;
<?php if ( '' !== $purchase_event_id ) : ?>
	if (stale) {
		// Thank-you page re-executed from browser cache: the Purchase was already sent, do not fire it again.
		window.wcFacebookPixelFiredEvents = window.wcFacebookPixelFiredEvents || {};
		window.wcFacebookPixelFiredEvents[<?php echo wp_json_encode( $purchase_event_id ); ?>] = true;
	}
<?php endif; ?>
	// No full-page cache on this site, so eventIDs are unique per render: keep them so Meta can deduplicate.
	window.__wc_fb_page_generated = now;
})();
</script>
		<?php
	}
}

P4B_Meta_Pixel_Hygiene::init();
