<?php
/**
 * Plugin Name: App bridge
 * Description: Exposes a linked Node app's capabilities as WordPress abilities. The app declares them in a public
 *              manifest (/.well-known/wp-abilities.json); this plugin registers each one under the app's pinned
 *              namespace, lets WordPress check permission and input, and forwards the call to the app, signed.
 * Version:     1.0.0
 * License:     MIT
 *
 * It is generic: nothing in it is specific to one app. Set its three options (see docs/deploy.md):
 *   wpe_app_bridge_url        the app's base URL (https only)
 *   wpe_app_bridge_secret     the shared signing secret (autoload no; never shown)
 *   wpe_app_bridge_namespace  the one ability namespace this app may use; the manifest must declare the same one
 * The app's manifest is the only per-app input.
 *
 * Signature, both directions: hex(HMAC-SHA256(secret, timestamp + "\n" + path + "\n" + hex(sha256(body)))), sent as
 * X-WPE-Bridge-Signature with X-WPE-Bridge-Timestamp (Unix seconds); 300 seconds of skew; replays refused.
 *
 * The manifest is cached in the option wpe_app_bridge_cache and refreshed hourly (WP-Cron), with
 * `wp wpe-app-bridge refresh`, and when the app sends a signed POST to /wpe-app-bridge/v1/manifest-changed.
 * Requests never fetch the manifest; registration reads the cache.
 */

defined( 'ABSPATH' ) || exit;

const WPE_APP_BRIDGE_PING_PATH    = '/wpe-app-bridge/v1/manifest-changed';
const WPE_APP_BRIDGE_SKEW         = 300;
const WPE_APP_BRIDGE_MAX_MANIFEST = 65536;
const WPE_APP_BRIDGE_MAX_TIMEOUT  = 60;

$GLOBALS['wpe_app_bridge_registered']       = array();
$GLOBALS['wpe_app_bridge_runtime_skipped'] = array();

function wpe_app_bridge_sign( string $secret, string $ts, string $path, string $body ): string {
	return hash_hmac( 'sha256', $ts . "\n" . $path . "\n" . hash( 'sha256', $body ), $secret );
}

/** @return array{url:string,secret:string,namespace:string}|WP_Error */
function wpe_app_bridge_config() {
	$url       = untrailingslashit( (string) get_option( 'wpe_app_bridge_url', '' ) );
	$secret    = (string) get_option( 'wpe_app_bridge_secret', '' );
	$namespace = (string) get_option( 'wpe_app_bridge_namespace', '' );
	if ( '' === $url || '' === $secret || ! preg_match( '/^[a-z0-9-]+$/', $namespace ) ) {
		return new WP_Error( 'wpe_app_bridge_not_configured', 'The app bridge needs an app URL, a secret and a namespace.' );
	}
	if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) || ! wp_parse_url( $url, PHP_URL_HOST ) ) {
		return new WP_Error( 'wpe_app_bridge_url_not_https', 'The app URL must be an https URL.' );
	}
	return array( 'url' => $url, 'secret' => $secret, 'namespace' => $namespace );
}

function wpe_app_bridge_endpoint_ok( $endpoint ): bool {
	return is_string( $endpoint ) && '' !== $endpoint && '/' === $endpoint[0]
		&& ! preg_match( '#//|\.\.|://|[?\#\\\\\s]#', $endpoint );
}

/**
 * Validates a manifest against the site-pinned namespace. Pure: no options, no registry.
 *
 * @return array{abilities:array,skipped:array,error:?string}
 */
function wpe_app_bridge_plan( array $manifest, string $namespace ): array {
	$out = array( 'abilities' => array(), 'skipped' => array(), 'error' => null );
	if ( 1 !== ( $manifest['version'] ?? null ) ) {
		$out['error'] = 'bad-version';
		return $out;
	}
	if ( ( $manifest['namespace'] ?? null ) !== $namespace ) {
		$out['error'] = 'namespace-mismatch';
		return $out;
	}
	$seen = array();
	foreach ( (array) ( $manifest['abilities'] ?? array() ) as $a ) {
		$name = is_array( $a ) && is_string( $a['name'] ?? null ) ? $a['name'] : '';
		$perm = is_array( $a ) ? ( $a['permission'] ?? '' ) : '';
		$perm = ( null === $perm || '' === $perm ) ? 'manage_options' : $perm;
		$why  = null;
		if ( ! preg_match( '#^[a-z0-9-]+/[a-z0-9-]+$#', $name ) ) {
			$why = 'bad-name';
		} elseif ( 0 !== strpos( $name, $namespace . '/' ) ) {
			$why = 'outside-namespace';
		} elseif ( isset( $seen[ $name ] ) ) {
			$why = 'duplicate';
		} elseif ( ! wpe_app_bridge_endpoint_ok( $a['endpoint'] ?? null ) ) {
			$why = 'bad-endpoint';
		} elseif ( ! is_string( $perm ) || ! preg_match( '/^[a-z0-9_]+$/', $perm ) ) {
			$why = 'bad-permission';
		} elseif ( ( isset( $a['input_schema'] ) && ! is_array( $a['input_schema'] ) ) || ( isset( $a['output_schema'] ) && ! is_array( $a['output_schema'] ) ) ) {
			$why = 'bad-schema';
		}
		if ( null !== $why ) {
			$out['skipped'][] = array( 'name' => $name, 'why' => $why );
			continue;
		}
		$seen[ $name ] = true;
		$annotations   = array();
		foreach ( array( 'readonly', 'destructive', 'idempotent' ) as $k ) {
			if ( isset( $a['annotations'][ $k ] ) ) {
				$annotations[ $k ] = (bool) $a['annotations'][ $k ];
			}
		}
		$timeout = (int) ( $a['timeout'] ?? 0 );
		$def     = array(
			'name'        => $name,
			'label'       => is_string( $a['label'] ?? null ) && '' !== $a['label'] ? $a['label'] : $name,
			'description' => is_string( $a['description'] ?? null ) ? $a['description'] : '',
			'endpoint'    => $a['endpoint'],
			'permission'  => $perm,
			'annotations' => $annotations,
			'timeout'     => min( WPE_APP_BRIDGE_MAX_TIMEOUT, max( 1, $timeout ?: 30 ) ),
		);
		foreach ( array( 'input_schema', 'output_schema' ) as $k ) {
			if ( isset( $a[ $k ] ) ) {
				$def[ $k ] = $a[ $k ];
			}
		}
		$out['abilities'][] = $def;
	}
	return $out;
}

function wpe_app_bridge_cache(): array {
	$c = get_option( 'wpe_app_bridge_cache', array() );
	return is_array( $c ) ? $c : array();
}

/** The plan for the cached manifest under the current options, or null when there is nothing to register. */
function wpe_app_bridge_current_plan(): ?array {
	$cfg   = wpe_app_bridge_config();
	$cache = wpe_app_bridge_cache();
	if ( is_wp_error( $cfg ) || ! is_array( $cache['manifest'] ?? null ) ) {
		return null;
	}
	return wpe_app_bridge_plan( $cache['manifest'], $cfg['namespace'] );
}

/**
 * Fetches the manifest and caches it. A failure keeps the last good manifest and records the error.
 *
 * @return array{ok:true,registered:int,skipped:array}|WP_Error
 */
function wpe_app_bridge_refresh() {
	$cfg = wpe_app_bridge_config();
	if ( is_wp_error( $cfg ) ) {
		return $cfg;
	}
	$cache                 = wpe_app_bridge_cache();
	$cache['last_attempt'] = time();
	$res                   = wp_remote_get(
		$cfg['url'] . '/.well-known/wp-abilities.json',
		array(
			'timeout'             => 10,
			'redirection'         => 0,
			'limit_response_size' => WPE_APP_BRIDGE_MAX_MANIFEST + 1,
			'headers'             => array( 'Accept' => 'application/json' ),
		)
	);
	$error = null;
	$data  = null;
	$plan  = null;
	if ( is_wp_error( $res ) ) {
		$error = 'The manifest could not be fetched (' . $res->get_error_code() . ').';
	} elseif ( 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
		$error = 'The manifest answered HTTP ' . (int) wp_remote_retrieve_response_code( $res ) . '.';
	} else {
		$body = (string) wp_remote_retrieve_body( $res );
		if ( strlen( $body ) > WPE_APP_BRIDGE_MAX_MANIFEST ) {
			$error = 'The manifest is larger than 64 KB.';
		} else {
			$data = json_decode( $body, true );
			if ( ! is_array( $data ) ) {
				$error = 'The manifest is not a JSON object.';
			} else {
				$plan = wpe_app_bridge_plan( $data, $cfg['namespace'] );
				if ( null !== $plan['error'] ) {
					$error = 'The manifest was rejected: ' . $plan['error'] . '.';
				}
			}
		}
	}
	if ( null !== $error ) {
		$cache['last_error'] = $error;
		update_option( 'wpe_app_bridge_cache', $cache, false );
		return new WP_Error( 'wpe_app_bridge_refresh_failed', $error );
	}
	$cache['manifest']   = $data;
	$cache['fetched_at'] = time();
	$cache['last_error'] = null;
	update_option( 'wpe_app_bridge_cache', $cache, false );
	return array( 'ok' => true, 'registered' => count( $plan['abilities'] ), 'skipped' => $plan['skipped'] );
}

/** Forwards one ability call to the app. Errors never carry the app's body. */
function wpe_app_bridge_forward( array $def, $input ) {
	$cfg = wpe_app_bridge_config();
	if ( is_wp_error( $cfg ) ) {
		return $cfg;
	}
	$user = wp_get_current_user();
	$body = wp_json_encode(
		array(
			'input'  => $input,
			'caller' => array( 'user_id' => (int) $user->ID, 'login' => (string) $user->user_login, 'roles' => array_values( (array) $user->roles ) ),
			'site'   => home_url(),
		)
	);
	$ts   = (string) time();
	$res  = wp_remote_post(
		$cfg['url'] . $def['endpoint'],
		array(
			'timeout'     => $def['timeout'],
			'redirection' => 0,
			'cookies'     => array(),
			'headers'     => array(
				'Content-Type'           => 'application/json',
				'Accept'                 => 'application/json',
				'X-WPE-Bridge-Timestamp' => $ts,
				'X-WPE-Bridge-Signature' => wpe_app_bridge_sign( $cfg['secret'], $ts, $def['endpoint'], $body ),
			),
			'body'        => $body,
		)
	);
	if ( is_wp_error( $res ) ) {
		$msg = $res->get_error_message();
		if ( false !== stripos( $msg, 'timed out' ) || false !== strpos( $msg, 'cURL error 28' ) ) {
			return new WP_Error( 'wpe_app_bridge_timeout', sprintf( 'The app did not answer within %d seconds.', $def['timeout'] ) );
		}
		return new WP_Error( 'wpe_app_bridge_unreachable', 'The app could not be reached.' );
	}
	$code = (int) wp_remote_retrieve_response_code( $res );
	if ( $code < 200 || $code >= 300 ) {
		return new WP_Error( 'wpe_app_bridge_app_error', sprintf( 'The app answered HTTP %d.', $code ) );
	}
	$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
	if ( ! is_array( $data ) ) {
		return new WP_Error( 'wpe_app_bridge_bad_response', "The app's answer was not a JSON object." );
	}
	return $data;
}

function wpe_app_bridge_status(): array {
	if ( function_exists( 'wp_has_ability' ) ) {
		wp_has_ability( 'wpe-app-bridge/status' ); // Makes sure registration has run in this request.
	}
	$cache = wpe_app_bridge_cache();
	$plan  = wpe_app_bridge_current_plan();
	$cfg   = wpe_app_bridge_config();
	return array(
		'url'              => (string) get_option( 'wpe_app_bridge_url', '' ),
		'namespace'        => (string) get_option( 'wpe_app_bridge_namespace', '' ),
		'config_error'     => is_wp_error( $cfg ) ? $cfg->get_error_code() : null,
		'manifest_version' => $cache['manifest']['version'] ?? null,
		'fetched_at'       => isset( $cache['fetched_at'] ) ? gmdate( 'c', (int) $cache['fetched_at'] ) : null,
		'last_attempt'     => isset( $cache['last_attempt'] ) ? gmdate( 'c', (int) $cache['last_attempt'] ) : null,
		'last_error'       => $cache['last_error'] ?? null,
		'plan_error'       => $plan['error'] ?? null,
		'registered'       => array_values( $GLOBALS['wpe_app_bridge_registered'] ),
		'skipped'          => array_merge( $plan['skipped'] ?? array(), $GLOBALS['wpe_app_bridge_runtime_skipped'] ),
	);
}

// ---- Registration (reads the cache only; runs after other plugins so a name clash skips ours).

add_action(
	'wp_abilities_api_categories_init',
	static function () {
		wp_register_ability_category( 'wpe-app-bridge', array( 'label' => 'App bridge', 'description' => 'Status of the bridge between this site and its linked app.' ) );
		$plan = wpe_app_bridge_current_plan();
		$cfg  = wpe_app_bridge_config();
		if ( $plan && ! $plan['error'] && $plan['abilities'] && ! is_wp_error( $cfg ) && ! wp_has_ability_category( $cfg['namespace'] ) ) {
			$cat = wpe_app_bridge_cache()['manifest']['category'] ?? array();
			wp_register_ability_category(
				$cfg['namespace'],
				array(
					'label'       => sanitize_text_field( is_string( $cat['label'] ?? null ) ? $cat['label'] : $cfg['namespace'] ),
					'description' => sanitize_text_field( is_string( $cat['description'] ?? null ) ? $cat['description'] : 'Capabilities served by the linked app.' ),
				)
			);
		}
	},
	100
);

add_action(
	'wp_abilities_api_init',
	static function () {
		wp_register_ability(
			'wpe-app-bridge/status',
			array(
				'label'               => 'App bridge status',
				'description'         => "Reports the linked app's URL, its manifest version and refresh time, and which of its abilities are registered or skipped.",
				'category'            => 'wpe-app-bridge',
				'output_schema'       => array( 'type' => 'object' ),
				'permission_callback' => static fn() => current_user_can( 'manage_options' ),
				'execute_callback'    => static fn() => wpe_app_bridge_status(),
				'meta'                => array( 'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ), 'show_in_rest' => true ),
			)
		);
		$plan = wpe_app_bridge_current_plan();
		if ( ! $plan || $plan['error'] ) {
			return;
		}
		$cfg = wpe_app_bridge_config();
		foreach ( $plan['abilities'] as $def ) {
			if ( wp_has_ability( $def['name'] ) ) {
				$GLOBALS['wpe_app_bridge_runtime_skipped'][] = array( 'name' => $def['name'], 'why' => 'already-registered' );
				continue;
			}
			$args = array(
				'label'               => $def['label'],
				'description'         => $def['description'],
				'category'            => $cfg['namespace'],
				'permission_callback' => static fn() => current_user_can( $def['permission'] ),
				'execute_callback'    => static fn( $input = null ) => wpe_app_bridge_forward( $def, $input ),
				'meta'                => array( 'annotations' => $def['annotations'], 'show_in_rest' => true ),
			);
			foreach ( array( 'input_schema', 'output_schema' ) as $k ) {
				if ( isset( $def[ $k ] ) ) {
					$args[ $k ] = $def[ $k ];
				}
			}
			if ( wp_register_ability( $def['name'], $args ) ) {
				$GLOBALS['wpe_app_bridge_registered'][] = $def['name'];
			}
		}
	},
	100
);

// ---- The app's "manifest changed" ping (what the platform would send on deploy).

function wpe_app_bridge_rest_manifest_changed( WP_REST_Request $request ) {
	$denied = new WP_Error( 'wpe_app_bridge_bad_signature', 'Bad or missing signature.', array( 'status' => 401 ) );
	$cfg    = wpe_app_bridge_config();
	if ( is_wp_error( $cfg ) ) {
		return $denied;
	}
	$ts  = (string) $request->get_header( 'X-WPE-Bridge-Timestamp' );
	$sig = strtolower( (string) $request->get_header( 'X-WPE-Bridge-Signature' ) );
	if ( ! ctype_digit( $ts ) || abs( time() - (int) $ts ) > WPE_APP_BRIDGE_SKEW
		|| ! hash_equals( wpe_app_bridge_sign( $cfg['secret'], $ts, WPE_APP_BRIDGE_PING_PATH, (string) $request->get_body() ), $sig ) ) {
		return $denied;
	}
	$seen_key = 'wpe_app_bridge_seen_' . substr( $sig, 0, 32 );
	if ( get_transient( $seen_key ) ) {
		return $denied;
	}
	set_transient( $seen_key, 1, 2 * WPE_APP_BRIDGE_SKEW );
	$r = wpe_app_bridge_refresh();
	if ( is_wp_error( $r ) ) {
		return new WP_Error( 'wpe_app_bridge_refresh_failed', $r->get_error_message(), array( 'status' => 502 ) );
	}
	return array( 'refreshed' => true, 'registered' => $r['registered'] );
}

add_action(
	'rest_api_init',
	static function () {
		register_rest_route(
			'wpe-app-bridge/v1',
			'/manifest-changed',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true', // Authenticated by signature in the callback.
				'callback'            => 'wpe_app_bridge_rest_manifest_changed',
			)
		);
	}
);

// ---- Hourly refresh.

add_action( 'wpe_app_bridge_hourly', static function () { wpe_app_bridge_refresh(); } );
add_action(
	'init',
	static function () {
		$ok   = ! is_wp_error( wpe_app_bridge_config() );
		$next = wp_next_scheduled( 'wpe_app_bridge_hourly' );
		if ( $ok && ! $next ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'wpe_app_bridge_hourly' );
		} elseif ( ! $ok && $next ) {
			wp_clear_scheduled_hook( 'wpe_app_bridge_hourly' );
		}
	}
);

// ---- WP-CLI: wp wpe-app-bridge refresh|status

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	class WPE_App_Bridge_CLI {
		/**
		 * Fetches the app's manifest now.
		 */
		public function refresh() {
			$r = wpe_app_bridge_refresh();
			if ( is_wp_error( $r ) ) {
				WP_CLI::error( $r->get_error_message() );
			}
			WP_CLI::success( sprintf( 'Manifest refreshed: %d abilities, %d skipped.', $r['registered'], count( $r['skipped'] ) ) );
		}

		/**
		 * Shows the bridge status (never the secret).
		 */
		public function status() {
			WP_CLI::line( wp_json_encode( wpe_app_bridge_status(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
		}
	}
	WP_CLI::add_command( 'wpe-app-bridge', 'WPE_App_Bridge_CLI' );
}
