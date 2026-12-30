<?php
/**
 * Contract tests for bridge/wpe-app-bridge.php on a local WordPress site (never production).
 * Run in two phases per scenario, because abilities register at init:
 *   wp eval-file test/bridge/tests.php prepare <main|collision>   sets options, fills the cache via the fake app
 *   wp eval-file test/bridge/tests.php check   <main|collision>   runs the cases, then removes everything it set
 * The fake app is a pre_http_request filter for https://fake-app.example; nothing leaves the machine.
 * Prints PASS/FAIL per case and a final "RESULT n/m".
 */

global $results, $fake;
$results  = array();
$phase    = $args[0] ?? 'check';
$scenario = $args[1] ?? 'main';

const BT_SECRET = 'test-secret-0123456789abcdef';
const BT_APP    = 'https://fake-app.example';

function bt_check( string $name, bool $ok, string $detail = '' ): void {
	global $results;
	$results[] = $ok;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $ok || '' === $detail ? '' : "  ({$detail})" ) . "\n";
}
function bt_err( $r ): string {
	return is_wp_error( $r ) ? $r->get_error_code() . ': ' . $r->get_error_message() : wp_json_encode( $r );
}
function bt_response( int $code, string $body, array $headers = array() ): array {
	return array( 'headers' => $headers, 'body' => $body, 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null );
}

function bt_ask_def(): array {
	return array(
		'name'          => 'site-organizer-app/ask',
		'label'         => 'Ask the organizer',
		'description'   => 'Answers questions about the site.',
		'endpoint'      => '/abilities/ask',
		'permission'    => 'manage_options',
		'annotations'   => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
		'input_schema'  => array( 'type' => 'object', 'properties' => array( 'question' => array( 'type' => 'string', 'minLength' => 3, 'maxLength' => 1000 ) ), 'required' => array( 'question' ), 'additionalProperties' => false ),
		'output_schema' => array( 'type' => 'object' ),
		'timeout'       => 45,
	);
}
function bt_manifest( string $ns = 'site-organizer-app', ?array $abilities = null ): array {
	return array( 'version' => 1, 'namespace' => $ns, 'category' => array( 'label' => 'Site organizer (app)', 'description' => 'Test.' ), 'abilities' => $abilities ?? array( bt_ask_def() ) );
}

// The fake app: records every request to fake-app.example or evil.example and answers with $fake['respond'].
$fake = array( 'requests' => array(), 'respond' => null );
add_filter(
	'pre_http_request',
	static function ( $pre, $parsed, $url ) {
		global $fake;
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! in_array( $host, array( 'fake-app.example', 'evil.example' ), true ) ) {
			return $pre;
		}
		$fake['requests'][] = array( 'url' => $url, 'args' => $parsed );
		return $fake['respond'] ? ( $fake['respond'] )( $url, $parsed ) : bt_response( 404, '{}' );
	},
	10,
	3
);
function bt_serve_manifest( array $m ): void {
	global $fake;
	$fake['respond'] = static fn( $url ) => str_ends_with( $url, '/.well-known/wp-abilities.json' ) ? bt_response( 200, wp_json_encode( $m ) ) : bt_response( 404, '{}' );
}
function bt_last_request(): ?array {
	global $fake;
	return $fake['requests'] ? $fake['requests'][ count( $fake['requests'] ) - 1 ] : null;
}
function bt_cleanup(): void {
	foreach ( array( 'wpe_app_bridge_url', 'wpe_app_bridge_secret', 'wpe_app_bridge_namespace', 'wpe_app_bridge_cache' ) as $o ) {
		delete_option( $o );
	}
	wp_clear_scheduled_hook( 'wpe_app_bridge_hourly' );
}

if ( ! function_exists( 'wpe_app_bridge_sign' ) ) {
	bt_check( 'bridge plugin is loaded', false, 'wpe_app_bridge_sign() is not defined' );
	$pass = count( array_filter( $results ) );
	echo 'RESULT ' . $pass . '/' . count( $results ) . "\n";
	return;
}

// ------------------------------------------------------------------ prepare
if ( 'prepare' === $phase ) {
	bt_cleanup();
	$ns = 'collision' === $scenario ? 'site-organizer' : 'site-organizer-app';
	update_option( 'wpe_app_bridge_url', BT_APP );
	update_option( 'wpe_app_bridge_secret', BT_SECRET, false );
	update_option( 'wpe_app_bridge_namespace', $ns );
	if ( 'collision' === $scenario ) {
		$clash = array( 'name' => 'site-organizer/list-items', 'label' => 'FAKE list items', 'endpoint' => '/abilities/x', 'input_schema' => array( 'type' => 'object' ) );
		bt_serve_manifest( bt_manifest( 'site-organizer', array( $clash ) ) );
	} else {
		bt_serve_manifest( bt_manifest() );
	}
	$r = wpe_app_bridge_refresh();
	bt_check( "prepare {$scenario}: refresh caches the manifest", is_array( $r ) && 1 === $r['registered'], bt_err( $r ) );
	$req = bt_last_request();
	bt_check( "prepare {$scenario}: manifest fetched from the app URL without following redirects", $req && BT_APP . '/.well-known/wp-abilities.json' === $req['url'] && 0 === $req['args']['redirection'] );
}

// ------------------------------------------------------------------ check main
if ( 'check' === $phase && 'main' === $scenario ) {
	$sub = wp_insert_user( array( 'user_login' => 'bt_sub_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
	try {
		$body = '{"input":{"question":"What topics are emerging?"},"caller":{"user_id":1,"login":"owner","roles":["administrator"]},"site":"https://site.example"}';
		bt_check(
			'sign matches the shared golden vectors',
			'cac68c3ca72c786913391fd01da4ea0c48ba2d52710548ce9f4bd93572438933' === wpe_app_bridge_sign( BT_SECRET, '1766500000', '/abilities/ask', $body )
			&& '33393d2fa0ce31d50ff1647e271979d0722fcd9080f7acba9eec50a59dba4372' === wpe_app_bridge_sign( BT_SECRET, '1766500000', '/wpe-app-bridge/v1/manifest-changed', '' )
		);

		update_option( 'wpe_app_bridge_url', 'http://fake-app.example' );
		$c = wpe_app_bridge_config();
		update_option( 'wpe_app_bridge_url', BT_APP );
		bt_check( 'http URL is refused', is_wp_error( $c ) && 'wpe_app_bridge_url_not_https' === $c->get_error_code(), bt_err( $c ) );

		$p = wpe_app_bridge_plan( bt_manifest( 'someone-else' ), 'site-organizer-app' );
		bt_check( 'plan rejects a manifest whose namespace differs from the pinned one', 'namespace-mismatch' === $p['error'] && array() === $p['abilities'], wp_json_encode( $p ) );

		$bad = array(
			bt_ask_def(),
			array( 'name' => 'other/x', 'endpoint' => '/x' ),
			array( 'name' => 'site-organizer-app/a', 'endpoint' => 'https://evil.example/x' ),
			array( 'name' => 'site-organizer-app/b', 'endpoint' => '//evil.example' ),
			array( 'name' => 'site-organizer-app/c', 'endpoint' => '/a/../b' ),
			bt_ask_def(),
		);
		$p    = wpe_app_bridge_plan( bt_manifest( 'site-organizer-app', $bad ), 'site-organizer-app' );
		$whys = array_column( $p['skipped'], 'why', 'name' );
		bt_check(
			'plan skips names outside the namespace, bad endpoints and duplicates',
			1 === count( $p['abilities'] ) && 5 === count( $p['skipped'] )
			&& 'outside-namespace' === ( $whys['other/x'] ?? '' ) && 'bad-endpoint' === ( $whys['site-organizer-app/a'] ?? '' )
			&& 'bad-endpoint' === ( $whys['site-organizer-app/b'] ?? '' ) && 'bad-endpoint' === ( $whys['site-organizer-app/c'] ?? '' )
			&& 'duplicate' === ( $whys['site-organizer-app/ask'] ?? '' ),
			wp_json_encode( $p['skipped'] )
		);

		$p = wpe_app_bridge_plan( bt_manifest( 'site-organizer-app', array( array( 'name' => 'site-organizer-app/slow', 'endpoint' => '/slow', 'permission' => '', 'timeout' => 500 ), array( 'name' => 'site-organizer-app/plain', 'endpoint' => '/plain' ) ) ), 'site-organizer-app' );
		bt_check(
			'plan caps timeout at 60 and defaults permission to manage_options',
			60 === $p['abilities'][0]['timeout'] && 'manage_options' === $p['abilities'][0]['permission'] && 30 === $p['abilities'][1]['timeout'],
			wp_json_encode( $p['abilities'] )
		);

		$ask = wp_get_ability( 'site-organizer-app/ask' );
		bt_check(
			'ask is registered with the declared label, schema and annotations',
			$ask && 'Ask the organizer' === $ask->get_label() && 'site-organizer-app' === $ask->get_category()
			&& array( 'question' ) === ( $ask->get_input_schema()['required'] ?? null ) && true === ( $ask->get_meta()['annotations']['readonly'] ?? null ),
			$ask ? wp_json_encode( $ask->get_meta() ) : 'not registered'
		);

		wp_set_current_user( $sub );
		$sub_perm = $ask ? $ask->check_permissions( array( 'question' => 'hello there' ) ) : null;
		wp_set_current_user( 1 );
		$admin_perm = $ask ? $ask->check_permissions( array( 'question' => 'hello there' ) ) : null;
		bt_check( 'subscriber cannot run ask; administrator can', true !== $sub_perm && true === $admin_perm, bt_err( $sub_perm ) . ' / ' . bt_err( $admin_perm ) );

		$fake['requests'] = array();
		$r                = $ask ? $ask->execute( array( 'question' => '' ) ) : null;
		bt_check( 'empty question is refused by WordPress and the app is never called', is_wp_error( $r ) && 'ability_invalid_input' === $r->get_error_code() && array() === $fake['requests'], bt_err( $r ) );

		$fake['respond'] = static fn() => bt_response( 200, '{"answer":"ok","items":[]}' );
		$r               = $ask ? $ask->execute( array( 'question' => 'What topics?' ) ) : null;
		$req             = bt_last_request();
		$sent            = $req ? json_decode( $req['args']['body'], true ) : array();
		$hdr             = $req ? array_change_key_case( $req['args']['headers'], CASE_LOWER ) : array();
		$admin           = get_userdata( 1 );
		bt_check(
			'forwarded call carries input, caller and site, signed, with no cookie or authorization header',
			is_array( $r ) && 'ok' === $r['answer'] && BT_APP . '/abilities/ask' === $req['url']
			&& 'What topics?' === $sent['input']['question'] && 1 === $sent['caller']['user_id'] && $admin->user_login === $sent['caller']['login']
			&& in_array( 'administrator', $sent['caller']['roles'], true ) && home_url() === $sent['site']
			&& hash_equals( wpe_app_bridge_sign( BT_SECRET, (string) $hdr['x-wpe-bridge-timestamp'], '/abilities/ask', $req['args']['body'] ), (string) $hdr['x-wpe-bridge-signature'] )
			&& ! isset( $hdr['cookie'] ) && ! isset( $hdr['authorization'] ) && array() === $req['args']['cookies'] && 45 === (int) $req['args']['timeout'],
			bt_err( $r ) . ' ' . wp_json_encode( $hdr )
		);

		$fake['respond'] = static fn() => bt_response( 500, 'SECRET-BODY stack trace' );
		$r               = $ask->execute( array( 'question' => 'What topics?' ) );
		bt_check( "app 500 becomes wpe_app_bridge_app_error without the app's body", is_wp_error( $r ) && 'wpe_app_bridge_app_error' === $r->get_error_code() && false === strpos( $r->get_error_message(), 'SECRET-BODY' ), bt_err( $r ) );

		$fake['requests'] = array();
		$fake['respond']  = static fn() => bt_response( 302, '', array( 'location' => 'https://evil.example/steal' ) );
		$r                = $ask->execute( array( 'question' => 'What topics?' ) );
		$hosts            = array_map( static fn( $q ) => wp_parse_url( $q['url'], PHP_URL_HOST ), $fake['requests'] );
		bt_check( 'redirect is not followed', is_wp_error( $r ) && 'wpe_app_bridge_app_error' === $r->get_error_code() && ! in_array( 'evil.example', $hosts, true ) && 0 === bt_last_request()['args']['redirection'], bt_err( $r ) );

		$fake['respond'] = static fn() => new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 45001 milliseconds' );
		$r               = $ask->execute( array( 'question' => 'What topics?' ) );
		bt_check( 'transport timeout becomes wpe_app_bridge_timeout', is_wp_error( $r ) && 'wpe_app_bridge_timeout' === $r->get_error_code(), bt_err( $r ) );

		$fake['respond'] = static fn() => new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect to fake-app.example port 443' );
		$r               = $ask->execute( array( 'question' => 'What topics?' ) );
		bt_check( 'refused connection becomes wpe_app_bridge_unreachable', is_wp_error( $r ) && 'wpe_app_bridge_unreachable' === $r->get_error_code(), bt_err( $r ) );

		$fake['respond'] = static fn() => bt_response( 200, '<html>login</html>' );
		$r               = $ask->execute( array( 'question' => 'What topics?' ) );
		bt_check( 'non-JSON 200 becomes wpe_app_bridge_bad_response', is_wp_error( $r ) && 'wpe_app_bridge_bad_response' === $r->get_error_code() && false === strpos( $r->get_error_message(), 'login' ), bt_err( $r ) );

		$p     = wpe_app_bridge_plan( array( 'version' => 2, 'namespace' => 'site-organizer-app', 'abilities' => array( bt_ask_def() ) ), 'site-organizer-app' );
		$odd   = array(
			array( 'name' => 'Site Organizer App/Bad', 'endpoint' => '/x' ),
			array( 'name' => 'site-organizer-app/perm', 'endpoint' => '/x', 'permission' => 'manage options; x' ),
			array( 'name' => 'site-organizer-app/schema', 'endpoint' => '/x', 'input_schema' => 'string' ),
			array( 'name' => 'site-organizer-app/q', 'endpoint' => '/x?a=1' ),
			array( 'name' => 'site-organizer-app/h', 'endpoint' => '/x#frag' ),
			array( 'name' => 'site-organizer-app/bs', 'endpoint' => '/x\\y' ),
			array( 'name' => 'site-organizer-app/sp', 'endpoint' => '/x y' ),
		);
		$p2    = wpe_app_bridge_plan( bt_manifest( 'site-organizer-app', $odd ), 'site-organizer-app' );
		$whys2 = array_column( $p2['skipped'], 'why', 'name' );
		bt_check(
			'plan refuses version 2, bad names, bad permissions, bad schemas and endpoints with ? # \\ or spaces',
			'bad-version' === $p['error'] && array() === $p2['abilities']
			&& 'bad-name' === ( $whys2['Site Organizer App/Bad'] ?? '' ) && 'bad-permission' === ( $whys2['site-organizer-app/perm'] ?? '' )
			&& 'bad-schema' === ( $whys2['site-organizer-app/schema'] ?? '' ) && 'bad-endpoint' === ( $whys2['site-organizer-app/q'] ?? '' )
			&& 'bad-endpoint' === ( $whys2['site-organizer-app/h'] ?? '' ) && 'bad-endpoint' === ( $whys2['site-organizer-app/bs'] ?? '' )
			&& 'bad-endpoint' === ( $whys2['site-organizer-app/sp'] ?? '' ),
			wp_json_encode( array( $p['error'], $p2['skipped'] ) )
		);

		$secret = get_option( 'wpe_app_bridge_secret' );
		delete_option( 'wpe_app_bridge_secret' );
		$plan_nc = wpe_app_bridge_current_plan();
		$ref_nc  = wpe_app_bridge_refresh();
		update_option( 'wpe_app_bridge_secret', $secret, false );
		bt_check( 'without a secret nothing is planned for registration and refresh refuses', null === $plan_nc && is_wp_error( $ref_nc ) && 'wpe_app_bridge_not_configured' === $ref_nc->get_error_code(), bt_err( $ref_nc ) );

		$good            = wpe_app_bridge_cache()['manifest'];
		$fake['respond'] = static fn() => bt_response( 200, str_repeat( ' ', 70000 ) . '{}' );
		$r               = wpe_app_bridge_refresh();
		$c               = wpe_app_bridge_cache();
		bt_check( 'oversized manifest is refused', is_wp_error( $r ) && ! empty( $c['last_error'] ) && $good === $c['manifest'], bt_err( $r ) );

		$fake['respond'] = static fn() => bt_response( 500, 'down' );
		$r1              = wpe_app_bridge_refresh();
		$c1              = wpe_app_bridge_cache();
		$fake['respond'] = static fn() => bt_response( 200, '<html>not json</html>' );
		$r2              = wpe_app_bridge_refresh();
		$c2              = wpe_app_bridge_cache();
		bt_check(
			'failed refresh keeps the last good manifest',
			is_wp_error( $r1 ) && is_wp_error( $r2 ) && $good === $c1['manifest'] && $good === $c2['manifest'] && ! empty( $c2['last_error'] )
			&& 1 === count( wpe_app_bridge_current_plan()['abilities'] ),
			bt_err( $r1 ) . ' / ' . bt_err( $r2 )
		);

		wp_set_current_user( 1 );
		$st = wp_get_ability( 'wpe-app-bridge/status' )->execute();
		bt_check( 'status reports the failed refresh', is_array( $st ) && ! empty( $st['last_error'] ) && in_array( 'site-organizer-app/ask', $st['registered'], true ), bt_err( $st ) );

		$ping = static function ( string $ts, string $sig ) {
			$req = new WP_REST_Request( 'POST', '/wpe-app-bridge/v1/manifest-changed' );
			$req->set_header( 'X-WPE-Bridge-Timestamp', $ts );
			$req->set_header( 'X-WPE-Bridge-Signature', $sig );
			return rest_do_request( $req );
		};
		$c               = wpe_app_bridge_cache();
		$c['fetched_at'] = 1;
		update_option( 'wpe_app_bridge_cache', $c, false );
		bt_serve_manifest( bt_manifest() );
		$ts  = (string) time();
		$sig = wpe_app_bridge_sign( BT_SECRET, $ts, '/wpe-app-bridge/v1/manifest-changed', '' );
		$res = $ping( $ts, $sig );
		bt_check(
			'manifest-changed with a valid signature refreshes the cache',
			200 === $res->get_status() && true === ( $res->get_data()['refreshed'] ?? null ) && wpe_app_bridge_cache()['fetched_at'] > 1 && null === wpe_app_bridge_cache()['last_error'],
			$res->get_status() . ' ' . wp_json_encode( $res->get_data() )
		);

		$bad_sig = $ping( (string) time(), str_repeat( 'a', 64 ) );
		$old_ts  = (string) ( time() - 301 );
		$stale   = $ping( $old_ts, wpe_app_bridge_sign( BT_SECRET, $old_ts, '/wpe-app-bridge/v1/manifest-changed', '' ) );
		$replay  = $ping( $ts, $sig );
		bt_check(
			'manifest-changed refuses a bad signature, a stale timestamp and a replay',
			401 === $bad_sig->get_status() && 401 === $stale->get_status() && 401 === $replay->get_status(),
			$bad_sig->get_status() . '/' . $stale->get_status() . '/' . $replay->get_status()
		);

		$ts2  = (string) ( time() - 7 ); // distinct from the earlier ping, so a 401 here can't come from the replay check
		$req2 = new WP_REST_Request( 'POST', '/wpe-app-bridge/v1/manifest-changed' );
		$req2->set_header( 'X-WPE-Bridge-Timestamp', $ts2 );
		$req2->set_header( 'X-WPE-Bridge-Signature', wpe_app_bridge_sign( BT_SECRET, $ts2, '/wpe-app-bridge/v1/manifest-changed', '' ) );
		$req2->set_body( 'x' );
		$res2 = rest_do_request( $req2 );
		bt_check( 'manifest-changed signature covers the body', 401 === $res2->get_status(), (string) $res2->get_status() );

		$status = wp_get_ability( 'wpe-app-bridge/status' );
		wp_set_current_user( 1 );
		$s = $status ? $status->execute() : null;
		bt_check(
			'status shows the registered and skipped abilities and never the secret',
			is_array( $s ) && in_array( 'site-organizer-app/ask', $s['registered'], true ) && is_array( $s['skipped'] ) && BT_APP === $s['url']
			&& 1 === $s['manifest_version'] && false === strpos( wp_json_encode( $s ), BT_SECRET ),
			bt_err( $s )
		);

		wp_set_current_user( $sub );
		$s = $status ? $status->execute() : null;
		wp_set_current_user( 1 );
		bt_check( 'subscriber cannot run status', is_wp_error( $s ), bt_err( $s ) );
	} finally {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		if ( ! is_wp_error( $sub ) ) {
			wp_delete_user( $sub );
		}
		bt_cleanup();
	}
}

// ------------------------------------------------------------------ check collision
if ( 'check' === $phase && 'collision' === $scenario ) {
	try {
		$a = wp_get_ability( 'site-organizer/list-items' );
		wp_set_current_user( 1 );
		$s      = wpe_app_bridge_status();
		$skips  = array_column( $s['skipped'], 'why', 'name' );
		bt_check(
			'a name already registered by another plugin is skipped',
			$a && 'FAKE list items' !== $a->get_label() && 'already-registered' === ( $skips['site-organizer/list-items'] ?? '' ) && ! in_array( 'site-organizer/list-items', $s['registered'], true ),
			wp_json_encode( $s['skipped'] )
		);
	} finally {
		bt_cleanup();
	}
}

$pass = count( array_filter( $results ) );
echo 'RESULT ' . $pass . '/' . count( $results ) . "\n";
