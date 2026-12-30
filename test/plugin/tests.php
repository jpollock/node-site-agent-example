<?php
/**
 * Contract tests for wordpress/site-organizer.php, run on a local WordPress site with `wp eval-file` from the repo root.
 * Part 1 uses the knowledge-hub profile (registering its post types and taxonomy if the site lacks them); part 2 uses
 * wordpress-basic. Creates its own temporary items, users and proposals, and deletes them all at the end.
 * Prints PASS/FAIL per case and a final "RESULT n/m".
 */

global $results, $made;
$results = array();
$made    = array( 'posts' => array(), 'users' => array(), 'terms' => array() );

// Part 1 profile: knowledge-hub, from the repo. The site may not have its types, so register them for this run.
$GLOBALS['so_profile'] = json_decode( file_get_contents( getcwd() . '/profiles/knowledge-hub.json' ), true );
add_filter( 'site_organizer_profile', static fn() => $GLOBALS['so_profile'] );
foreach ( array( 'entry', 'deck' ) as $pt ) {
	if ( ! post_type_exists( $pt ) ) {
		register_post_type( $pt, array( 'public' => true, 'label' => $pt ) );
	}
}
if ( ! taxonomy_exists( 'topic' ) ) {
	register_taxonomy( 'topic', array( 'entry', 'deck' ), array( 'public' => true ) );
}

/** ACF when the site has it, post meta otherwise (the plugin does the same). */
function so_get( string $field, int $id ) {
	return function_exists( 'get_field' ) ? get_field( $field, $id, false ) : get_post_meta( $id, $field, true );
}
function so_set( string $field, $value, int $id ): void {
	function_exists( 'update_field' ) ? update_field( $field, $value, $id ) : update_post_meta( $id, $field, $value );
}

function so_check( string $name, bool $ok, string $detail = '' ): void {
	global $results;
	$results[] = $ok;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $ok || '' === $detail ? '' : "  ({$detail})" ) . "\n";
}

function so_run( string $ability, $input = null ) {
	$a = function_exists( 'wp_get_ability' ) ? wp_get_ability( $ability ) : null;
	if ( ! $a ) {
		return new WP_Error( 'missing_ability', "ability {$ability} not registered" );
	}
	return $a->execute( $input );
}

function so_err( $r ): string {
	return is_wp_error( $r ) ? $r->get_error_code() . ': ' . $r->get_error_message() : wp_json_encode( $r );
}

$before_proposals = count( get_posts( array( 'post_type' => 'organizer_proposal', 'post_status' => 'any', 'numberposts' => -1 ) ) );
$prev_decided     = get_option( 'site_organizer_decided', null );

try {
	// ---- Fixtures: three temporary items owned by user 1, an agent user and a subscriber.
	wp_set_current_user( 1 );
	$mk = static function ( string $title, string $audience ) use ( &$made ) {
		$id = wp_insert_post( array( 'post_type' => 'entry', 'post_status' => 'publish', 'post_title' => $title, 'post_content' => "<p>{$title} body text.</p>", 'post_author' => 1 ) );
		update_post_meta( $id, 'audience', $audience );
		$made['posts'][] = $id;
		return $id;
	};
	$a = $mk( 'SO test item A', 'internal' );
	$b = $mk( 'SO test item B', 'internal' );
	$p = $mk( 'SO test item personal', 'personal' );

	$agent = wp_insert_user( array( 'user_login' => 'organizer-agent-test', 'user_pass' => wp_generate_password( 24 ), 'user_email' => 'organizer-agent-test@example.invalid', 'role' => 'site_organizer' ) );
	$sub   = wp_insert_user( array( 'user_login' => 'organizer-sub-test', 'user_pass' => wp_generate_password( 24 ), 'user_email' => 'organizer-sub-test@example.invalid', 'role' => 'subscriber' ) );
	foreach ( array( $agent, $sub ) as $u ) {
		if ( ! is_wp_error( $u ) ) {
			$made['users'][] = $u;
		}
	}
	so_check( 'site_organizer role exists', ! is_wp_error( $agent ) && in_array( 'site_organizer', get_userdata( $agent )->roles ?? array(), true ), so_err( $agent ) );

	// ---- list-items
	wp_set_current_user( is_wp_error( $agent ) ? 0 : $agent );
	$list = so_run( 'site-organizer/list-items' );
	$ids  = is_array( $list ) ? array_column( $list['items'] ?? array(), 'id' ) : array();
	$pi   = is_array( $list ) ? ( array_values( array_filter( $list['items'], static fn( $i ) => $i['id'] === $p ) )[0] ?? null ) : null;
	so_check( 'list-items as the agent returns personal and shared items with text', in_array( $a, $ids, true ) && $pi && 'personal' === $pi['audience'] && str_contains( $pi['text'], 'body text' ) && true === $pi['author_is_owner'] && '' !== $pi['path'], so_err( $list ) );
	so_check( 'list-items has terms, decided, today and the profile', is_array( $list ) && isset( $list['terms']['topics'], $list['decided']['rejected'], $list['today'], $list['profile']['fields']['dek'] ), so_err( $list ) );
	so_check( 'list-items never returns shared_with', is_array( $list ) && ! str_contains( wp_json_encode( $list ), 'shared_with' ) );

	wp_set_current_user( is_wp_error( $sub ) ? 0 : $sub );
	$r = so_run( 'site-organizer/list-items' );
	so_check( 'list-items as subscriber is forbidden', is_wp_error( $r ), so_err( $r ) );

	wp_set_current_user( 1 );
	$r = so_run( 'site-organizer/list-items' );
	so_check( 'list-items as administrator is forbidden (agent role only)', is_wp_error( $r ) && ! get_role( 'administrator' )->has_cap( 'site_organizer_read' ), so_err( is_wp_error( $r ) ? $r : array( 'items' => count( $r['items'] ?? array() ) ) ) );

	// ---- submit-proposal
	$sugg = static fn( array $s ) => $s + array( 'reason' => 'test reason', 'evidence' => array( 'test' ), 'status' => 'open' );
	$run1 = array(
		'run_id'      => '2099-01-01-aaaa',
		'run_date'    => '2099-01-01',
		'summary'     => 'Test proposal one',
		'stats'       => array( 'items' => 3 ),
		'suggestions' => array(
			$sugg( array( 'key' => "add-ref:{$a}:{$b}", 'type' => 'add-ref', 'item_id' => $a, 'field' => 'refs', 'current' => false, 'proposed' => $b ) ),
			$sugg( array( 'key' => "set-dek:{$a}:00000001", 'type' => 'set-dek', 'item_id' => $a, 'field' => 'dek', 'current' => '', 'proposed' => 'A one-line summary.' ) ),
			$sugg( array( 'key' => "set-dek:{$b}:00000002", 'type' => 'set-dek', 'item_id' => $b, 'field' => 'dek', 'current' => '', 'proposed' => 'B summary.' ) ),
			$sugg( array( 'key' => 'structure:hub-item:00000003', 'type' => 'structure', 'kind' => 'hub-item', 'items' => array( $a, $b ), 'title' => 'A hub' ) ),
		),
	);
	wp_set_current_user( is_wp_error( $agent ) ? 0 : $agent );
	$sub1 = so_run( 'site-organizer/submit-proposal', $run1 );
	$pid  = is_array( $sub1 ) ? (int) $sub1['id'] : 0;
	$post = $pid ? get_post( $pid ) : null;
	if ( $pid ) {
		$made['posts'][] = $pid;
	}
	so_check( 'submit-proposal stores private organizer_proposal', $post && 'organizer_proposal' === $post->post_type && 'private' === $post->post_status && (int) $post->post_author === (int) $agent, so_err( $sub1 ) );

	$dup = so_run( 'site-organizer/submit-proposal', $run1 );
	so_check( 'submit-proposal refuses duplicate run_date', is_wp_error( $dup ) && 'site_organizer_duplicate_run' === $dup->get_error_code(), so_err( $dup ) );

	$bad = so_run( 'site-organizer/submit-proposal', array( 'run_date' => '2099-01-02', 'run_id' => 'x' ) + array( 'summary' => '', 'stats' => array(), 'suggestions' => array( $sugg( array( 'key' => "set-audience:{$a}:1", 'type' => 'set-audience', 'item_id' => $a, 'field' => 'audience', 'current' => 'internal', 'proposed' => 'personal' ) ) ) ) );
	$bad_id = is_array( $bad ) ? (int) $bad['id'] : 0;
	if ( $bad_id ) {
		$made['posts'][] = $bad_id;
	}
	$bad_kept = $bad_id ? count( json_decode( get_post( $bad_id )->post_content, true )['suggestions'] ?? array() ) : -1;
	so_check( 'submit-proposal drops out-of-scope suggestions', 0 === $bad_kept, so_err( $bad ) . " kept={$bad_kept}" );

	// ---- review abilities: forbidden for the agent
	$g = so_run( 'site-organizer/get-proposal', array( 'id' => $pid ) );
	so_check( 'get-proposal as the agent is forbidden', is_wp_error( $g ), so_err( $g ) );

	// ---- apply, reject, undo as the admin
	wp_set_current_user( 1 );
	$lp = so_run( 'site-organizer/list-proposals' );
	$lp1 = is_array( $lp ) ? ( array_values( array_filter( $lp['proposals'], static fn( $x ) => $x['id'] === $pid ) )[0] ?? null ) : null;
	so_check( 'list-proposals as admin shows counts', $lp1 && 4 === $lp1['counts']['open'] && array_key_exists( 'last_request', $lp ), so_err( $lp ) );
	$gp = so_run( 'site-organizer/get-proposal', array( 'id' => $pid ) );
	so_check( 'get-proposal as admin groups suggestions', is_array( $gp ) && 2 === count( $gp['groups']['metadata'] ?? array() ) && 1 === count( $gp['groups']['relationships'] ?? array() ) && 1 === count( $gp['groups']['structure'] ?? array() ), so_err( $gp ) );

	$ap = so_run( 'site-organizer/apply-suggestions', array( 'id' => $pid, 'keys' => array( "add-ref:{$a}:{$b}" ) ) );
	$refs = array_map( 'intval', (array) so_get( 'refs', $a ) );
	$doc  = json_decode( get_post( $pid )->post_content, true );
	$s0   = $doc['suggestions'][0] ?? array();
	so_check( 'apply adds ref and records before/after', in_array( $b, $refs, true ) && 'applied' === ( $s0['status'] ?? '' ) && array_key_exists( 'before', $s0 ) && array_key_exists( 'after', $s0 ) && in_array( "add-ref:{$a}:{$b}", get_option( 'site_organizer_decided' )['applied'] ?? array(), true ), so_err( $ap ) );

	so_set( 'dek', 'Changed by the owner', $a );
	$st = so_run( 'site-organizer/apply-suggestions', array( 'id' => $pid, 'keys' => array( "set-dek:{$a}:00000001" ) ) );
	so_check( 'apply marks stale', is_array( $st ) && in_array( "set-dek:{$a}:00000001", $st['stale'] ?? array(), true ) && 'Changed by the owner' === so_get( 'dek', $a ), so_err( $st ) );

	$st2 = so_run( 'site-organizer/apply-suggestions', array( 'id' => $pid, 'keys' => array( 'structure:hub-item:00000003' ) ) );
	so_check( 'apply refuses structure suggestion', is_array( $st2 ) && in_array( 'structure:hub-item:00000003', $st2['refused'] ?? array(), true ), so_err( $st2 ) );

	// A forged proposal with an audience change, written directly (bypassing submit's checks).
	$forged = wp_insert_post( array( 'post_type' => 'organizer_proposal', 'post_status' => 'private', 'post_title' => 'forged', 'post_author' => 1, 'post_content' => wp_slash( wp_json_encode( array( 'run_id' => 'f', 'run_date' => '2099-01-09', 'summary' => '', 'stats' => array(), 'suggestions' => array( $sugg( array( 'key' => "set-audience:{$a}:1", 'type' => 'set-audience', 'item_id' => $a, 'field' => 'audience', 'current' => 'internal', 'proposed' => 'personal' ) ) ) ) ) ) ) );
	$made['posts'][] = $forged;
	$fa = so_run( 'site-organizer/apply-suggestions', array( 'id' => $forged, 'keys' => array( "set-audience:{$a}:1" ) ) );
	so_check( 'apply refuses audience field', is_array( $fa ) && in_array( "set-audience:{$a}:1", $fa['refused'] ?? array(), true ) && 'internal' === get_post_meta( $a, 'audience', true ), so_err( $fa ) );

	$rj = so_run( 'site-organizer/reject-suggestions', array( 'id' => $pid, 'keys' => array( "set-dek:{$b}:00000002" ) ) );
	so_check( 'reject adds key to decided', is_array( $rj ) && in_array( "set-dek:{$b}:00000002", get_option( 'site_organizer_decided' )['rejected'] ?? array(), true ), so_err( $rj ) );

	$ud = so_run( 'site-organizer/undo-suggestions', array( 'id' => $pid, 'keys' => array( "add-ref:{$a}:{$b}" ) ) );
	$refs = array_map( 'intval', (array) so_get( 'refs', $a ) );
	so_check( 'undo restores before', is_array( $ud ) && in_array( "add-ref:{$a}:{$b}", $ud['undone'] ?? array(), true ) && ! in_array( $b, $refs, true ), so_err( $ud ) );

	// Undo after a later edit: apply a dek on B in a fresh proposal, edit it, then undo.
	wp_set_current_user( $agent );
	$run2 = array( 'run_id' => '2099-01-03-bbbb', 'run_date' => '2099-01-03', 'summary' => 'two', 'stats' => array(), 'suggestions' => array( $sugg( array( 'key' => "set-dek:{$b}:00000004", 'type' => 'set-dek', 'item_id' => $b, 'field' => 'dek', 'current' => '', 'proposed' => 'B line.' ) ) ) );
	$sub2 = so_run( 'site-organizer/submit-proposal', $run2 );
	$pid2 = is_array( $sub2 ) ? (int) $sub2['id'] : 0;
	if ( $pid2 ) {
		$made['posts'][] = $pid2;
	}
	wp_set_current_user( 1 );
	so_run( 'site-organizer/apply-suggestions', array( 'id' => $pid2, 'keys' => array( "set-dek:{$b}:00000004" ) ) );
	$applied_ok = 'B line.' === so_get( 'dek', $b );
	so_set( 'dek', 'Edited later', $b );
	$ud2 = so_run( 'site-organizer/undo-suggestions', array( 'id' => $pid2, 'keys' => array( "set-dek:{$b}:00000004" ) ) );
	so_check( 'undo refuses after later edit', $applied_ok && is_array( $ud2 ) && in_array( "set-dek:{$b}:00000004", $ud2['stale'] ?? array(), true ) && 'Edited later' === so_get( 'dek', $b ), so_err( $ud2 ) );

	// ---- server-side value checks (review fix: the plugin must not trust the app)
	$mk_shared = static function ( string $title, string $with ) use ( $mk ) {
		$id = $mk( $title, 'shared' );
		update_post_meta( $id, 'shared_with', $with );
		return $id;
	};
	$s1 = $mk_shared( 'SO test shared one', "x@example.invalid\ny@example.invalid" );
	$s2 = $mk_shared( 'SO test shared two', 'z@example.invalid' );
	$s3 = $mk_shared( 'SO test shared three', "Y@example.invalid, x@example.invalid" );
	$c  = $mk( 'SO test item C', 'internal' );

	wp_set_current_user( is_wp_error( $agent ) ? 0 : $agent );
	$list2 = so_run( 'site-organizer/list-items' );
	$by    = array();
	foreach ( ( is_array( $list2 ) ? $list2['items'] : array() ) as $it ) {
		$by[ $it['id'] ] = $it;
	}
	$k1 = $by[ $s1 ]['share_key'] ?? '';
	so_check( 'list-items gives a share_key per share group, never addresses', '' !== $k1 && $k1 === ( $by[ $s3 ]['share_key'] ?? null ) && $k1 !== ( $by[ $s2 ]['share_key'] ?? null ) && ! str_contains( wp_json_encode( $by[ $s1 ] ?? array() ), '@' ), wp_json_encode( array( $k1, $by[ $s2 ]['share_key'] ?? null, $by[ $s3 ]['share_key'] ?? null ) ) );

	$kept_of = static function ( $r ) use ( &$made ) {
		if ( ! is_array( $r ) ) {
			return -1;
		}
		$made['posts'][] = (int) $r['id'];
		return array_column( json_decode( get_post( (int) $r['id'] )->post_content, true )['suggestions'] ?? array(), 'key' );
	};
	$long = str_repeat( 'x', 200 );
	$r3   = so_run( 'site-organizer/submit-proposal', array( 'run_id' => 'v', 'run_date' => '2099-02-01', 'summary' => 'value checks', 'stats' => array(), 'suggestions' => array(
		$sugg( array( 'key' => "add-ref:{$a}:{$p}", 'type' => 'add-ref', 'item_id' => $a, 'field' => 'refs', 'current' => false, 'proposed' => $p ) ),
		$sugg( array( 'key' => "add-ref:{$s1}:{$s2}", 'type' => 'add-ref', 'item_id' => $s1, 'field' => 'refs', 'current' => false, 'proposed' => $s2 ) ),
		$sugg( array( 'key' => "add-ref:{$s1}:{$s3}", 'type' => 'add-ref', 'item_id' => $s1, 'field' => 'refs', 'current' => false, 'proposed' => $s3 ) ),
		$sugg( array( 'key' => "set-topics:{$a}:00000009", 'type' => 'set-topics', 'item_id' => $a, 'field' => 'topics', 'current' => array(), 'proposed' => array( 'so-no-such-topic' ) ) ),
		$sugg( array( 'key' => "set-dek:{$a}:0000000a", 'type' => 'set-dek', 'item_id' => $a, 'field' => 'dek', 'current' => '', 'proposed' => $long ) ),
		$sugg( array( 'key' => "set-expires:{$a}:0000000b", 'type' => 'set-expires', 'item_id' => $a, 'field' => 'expires', 'current' => '', 'proposed' => 'soon' ) ),
		$sugg( array( 'key' => "add-ref:{$a}:{$c}", 'type' => 'add-ref', 'item_id' => $a, 'field' => 'refs', 'current' => false, 'proposed' => $c ) ),
	) ) );
	$k3 = $kept_of( $r3 );
	so_check( 'submit drops ref to a more restricted item', is_array( $k3 ) && ! in_array( "add-ref:{$a}:{$p}", $k3, true ), wp_json_encode( $k3 ) . ' ' . so_err( $r3 ) );
	so_check( 'submit drops ref between different share groups, keeps same group', is_array( $k3 ) && ! in_array( "add-ref:{$s1}:{$s2}", $k3, true ) && in_array( "add-ref:{$s1}:{$s3}", $k3, true ), wp_json_encode( $k3 ) );
	so_check( 'submit drops unknown topic slug and creates no term', is_array( $k3 ) && ! in_array( "set-topics:{$a}:00000009", $k3, true ) && ! term_exists( 'so-no-such-topic', 'topic' ), wp_json_encode( $k3 ) );
	so_check( 'submit drops bad dek and bad expires', is_array( $k3 ) && ! in_array( "set-dek:{$a}:0000000a", $k3, true ) && ! in_array( "set-expires:{$a}:0000000b", $k3, true ), wp_json_encode( $k3 ) );

	// Audience narrowed after the proposal: apply must refuse.
	wp_set_current_user( 1 );
	update_post_meta( $c, 'audience', 'personal' );
	$ap = so_run( 'site-organizer/apply-suggestions', array( 'id' => is_array( $r3 ) ? (int) $r3['id'] : 0, 'keys' => array( "add-ref:{$a}:{$c}" ) ) );
	so_check( 'apply refuses ref when the target became more restricted', is_array( $ap ) && ! in_array( "add-ref:{$a}:{$c}", $ap['applied'] ?? array(), true ) && ! in_array( $c, array_map( 'intval', (array) so_get( 'refs', $a ) ), true ), so_err( $ap ) );

	// ---- privacy of proposals
	$rest = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/organizer_proposal' ) );
	$q    = new WP_Query( array( 's' => 'Test proposal one', 'post_type' => 'any', 'post_status' => array( 'publish', 'private' ), 'fields' => 'ids' ) );
	so_check( 'organizer_proposal not in REST or search', 404 === $rest->get_status() && ! in_array( $pid, $q->posts, true ), 'rest=' . $rest->get_status() );

	so_check( 'organizer_proposal not offered to the knowledge base', ! in_array( 'organizer_proposal', (array) apply_filters( 'wpe/ai/knowledgebase/indexed_post_types', array() ), true ) );
	// ---- Profile checks: the never-edit rules hold whatever a profile says.
	$hub_raw = json_decode( file_get_contents( getcwd() . '/profiles/knowledge-hub.json' ), true );
	$with    = static fn( array $extra ) => array_merge( $hub_raw, array( 'fields' => array_merge( $hub_raw['fields'], $extra ) ) );
	$bad_profiles = array(
		'a field that writes the audience'    => $with( array( 'aud2' => array( 'kind' => 'text', 'meta' => 'audience' ) ) ),
		'a field that writes the reader list' => $with( array( 'readers' => array( 'kind' => 'text', 'meta' => 'shared_with' ) ) ),
		'a reserved field name'               => $with( array( 'title' => array( 'kind' => 'text' ) ) ),
		'two fields in one place'             => $with( array( 'dek2' => array( 'kind' => 'text', 'meta' => 'dek' ) ) ),
		'an unknown kind'                     => $with( array( 'mood' => array( 'kind' => 'feelings' ) ) ),
		'a clashing type name'                => $with( array( 'ref2' => array( 'kind' => 'relations', 'types' => array( 'add' => 'add-ref', 'remove' => 'remove-ref2' ) ) ) ),
	);
	foreach ( $bad_profiles as $why => $bp ) {
		so_check( "profile refused: {$why}", is_string( site_organizer_check_profile( $bp ) ) );
	}
	$basic_raw = json_decode( file_get_contents( getcwd() . '/profiles/wordpress-basic.json' ), true );
	so_check( 'both shipped profiles pass the check', is_array( site_organizer_check_profile( $hub_raw ) ) && is_array( site_organizer_check_profile( $basic_raw ) ) );

	// ---- Part 2: the wordpress-basic profile on ordinary posts.
	$GLOBALS['so_profile'] = $basic_raw;
	wp_set_current_user( 1 );
	$author2 = wp_insert_user( array( 'user_login' => 'organizer-author-test', 'user_pass' => wp_generate_password( 24 ), 'user_email' => 'organizer-author-test@example.invalid', 'role' => 'editor' ) );
	if ( ! is_wp_error( $author2 ) ) {
		$made['users'][] = $author2;
	}
	$cat = wp_insert_term( 'Organizer test category', 'category' );
	$cat_slug = '';
	if ( ! is_wp_error( $cat ) ) {
		$made['terms'][] = array( (int) $cat['term_id'], 'category' );
		$cat_slug        = get_term( (int) $cat['term_id'], 'category' )->slug;
	}
	$mkp = static function ( string $title ) use ( &$made, $author2 ) {
		$id = wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => $title, 'post_content' => "<p>{$title} body text.</p>", 'post_author' => is_wp_error( $author2 ) ? 1 : $author2 ) );
		$made['posts'][] = $id;
		return $id;
	};
	$x = $mkp( 'SO basic post X' );
	$y = $mkp( 'SO basic post Y' );

	wp_set_current_user( is_wp_error( $agent ) ? 0 : $agent );
	$lb = so_run( 'site-organizer/list-items' );
	$xi = is_array( $lb ) ? ( array_values( array_filter( $lb['items'], static fn( $i ) => $i['id'] === $x ) )[0] ?? null ) : null;
	so_check( 'basic: list-items has the profile fields and no audience', $xi && '' === $xi['summary'] && array() === $xi['related'] && is_array( $xi['categories'] ) && '' === $xi['reviewed'] && ! array_key_exists( 'audience', $xi ) && false === $xi['author_is_owner'], so_err( $xi ?? $lb ) );
	so_check( 'basic: list-items has category and tag terms', is_array( $lb ) && in_array( $cat_slug, array_column( $lb['terms']['categories'] ?? array(), 'slug' ), true ) && isset( $lb['terms']['tags'] ) && 'wordpress-basic' === ( $lb['profile']['name'] ?? '' ), so_err( $lb ) );

	$rb = so_run( 'site-organizer/submit-proposal', array( 'run_id' => 'b', 'run_date' => '2099-03-01', 'summary' => 'basic', 'stats' => array(), 'suggestions' => array(
		$sugg( array( 'key' => "set-summary:{$x}:000000b1", 'type' => 'set-summary', 'item_id' => $x, 'field' => 'summary', 'current' => '', 'proposed' => 'X in one sentence.' ) ),
		$sugg( array( 'key' => "add-related:{$x}:{$y}", 'type' => 'add-related', 'item_id' => $x, 'field' => 'related', 'current' => false, 'proposed' => $y ) ),
		$sugg( array( 'key' => "set-categories:{$x}:000000b2", 'type' => 'set-categories', 'item_id' => $x, 'field' => 'categories', 'current' => $xi['categories'] ?? array(), 'proposed' => array( $cat_slug ) ) ),
		$sugg( array( 'key' => "set-reviewed:{$x}:000000b3", 'type' => 'set-reviewed', 'item_id' => $x, 'field' => 'reviewed', 'current' => '', 'proposed' => '2099-01-01' ) ),
		$sugg( array( 'key' => "set-tags:{$x}:000000b4", 'type' => 'set-tags', 'item_id' => $x, 'field' => 'tags', 'current' => array(), 'proposed' => array( 'so-no-such-tag' ) ) ),
		$sugg( array( 'key' => "set-summary:{$y}:000000b5", 'type' => 'set-summary', 'item_id' => $y, 'field' => 'summary', 'current' => '', 'proposed' => str_repeat( 'y', 301 ) ) ),
	) ) );
	$kb = $kept_of( $rb );
	so_check( 'basic: submit keeps summary, related and categories on another author\'s post', is_array( $kb ) && 3 === count( $kb ) && in_array( "add-related:{$x}:{$y}", $kb, true ), wp_json_encode( $kb ) . ' ' . so_err( $rb ) );
	so_check( 'basic: submit drops the read-only field, an unknown tag and a long summary', is_array( $kb ) && ! in_array( "set-reviewed:{$x}:000000b3", $kb, true ) && ! in_array( "set-tags:{$x}:000000b4", $kb, true ) && ! term_exists( 'so-no-such-tag', 'post_tag' ) && ! in_array( "set-summary:{$y}:000000b5", $kb, true ), wp_json_encode( $kb ) );

	wp_set_current_user( 1 );
	$rid = is_array( $rb ) ? (int) $rb['id'] : 0;
	$gb  = so_run( 'site-organizer/get-proposal', array( 'id' => $rid ) );
	so_check( 'basic: get-proposal puts add-related under relationships', is_array( $gb ) && 1 === count( $gb['groups']['relationships'] ?? array() ) && 2 === count( $gb['groups']['metadata'] ?? array() ), so_err( $gb ) );
	$ab = so_run( 'site-organizer/apply-suggestions', array( 'id' => $rid, 'keys' => $kb ) );
	clean_post_cache( $x );
	so_check( 'basic: apply writes the excerpt, the related meta and the category', is_array( $ab ) && 3 === count( $ab['applied'] ?? array() ) && 'X in one sentence.' === get_post_field( 'post_excerpt', $x ) && in_array( $y, array_map( 'intval', (array) get_post_meta( $x, 'related_posts', true ) ), true ) && has_term( $cat_slug, 'category', $x ), so_err( $ab ) );
	$ub = so_run( 'site-organizer/undo-suggestions', array( 'id' => $rid, 'keys' => array( "set-summary:{$x}:000000b1" ) ) );
	clean_post_cache( $x );
	so_check( 'basic: undo restores the excerpt', is_array( $ub ) && in_array( "set-summary:{$x}:000000b1", $ub['undone'] ?? array(), true ) && '' === get_post_field( 'post_excerpt', $x ), so_err( $ub ) );
	// ---- Review fixes: excerpt-only writes, plain text only, no password-protected posts.
	wp_set_current_user( 1 );
	$body_before = get_post_field( 'post_content', $x );
	$z           = $mkp( 'SO basic post Z (protected)' );
	wp_update_post( array( 'ID' => $z, 'post_password' => 'secret' ) );
	wp_set_current_user( is_wp_error( $agent ) ? 0 : $agent );
	$lz  = so_run( 'site-organizer/list-items' );
	$rz  = so_run( 'site-organizer/submit-proposal', array( 'run_id' => 'z', 'run_date' => '2099-03-02', 'summary' => 'fixes', 'stats' => array(), 'suggestions' => array(
		$sugg( array( 'key' => "set-summary:{$y}:000000c1", 'type' => 'set-summary', 'item_id' => $y, 'field' => 'summary', 'current' => '', 'proposed' => 'Y <script>alert(1)</script>' ) ),
		$sugg( array( 'key' => "set-summary:{$z}:000000c2", 'type' => 'set-summary', 'item_id' => $z, 'field' => 'summary', 'current' => '', 'proposed' => 'Z summary.' ) ),
		$sugg( array( 'key' => "add-related:{$y}:{$z}", 'type' => 'add-related', 'item_id' => $y, 'field' => 'related', 'current' => false, 'proposed' => $z ) ),
		$sugg( array( 'key' => "set-summary:{$y}:000000c3", 'type' => 'set-summary', 'item_id' => $y, 'field' => 'summary', 'current' => '', 'proposed' => 'Y & friends.' ) ),
	) ) );
	$kz = $kept_of( $rz );
	so_check( 'list-items leaves out password-protected posts', is_array( $lz ) && ! in_array( $z, array_column( $lz['items'], 'id' ), true ), so_err( $lz ) );
	so_check( 'submit drops markup in text, and protected posts as items or link targets', is_array( $kz ) && array( "set-summary:{$y}:000000c3" ) === $kz, wp_json_encode( $kz ) );
	wp_set_current_user( 1 );
	so_run( 'site-organizer/apply-suggestions', array( 'id' => is_array( $rz ) ? (int) $rz['id'] : 0, 'keys' => array( "set-summary:{$y}:000000c3" ) ) );
	clean_post_cache( $y );
	so_check( 'an excerpt write leaves the post body alone', 'Y & friends.' === get_post_field( 'post_excerpt', $y ) && $body_before === get_post_field( 'post_content', $x ) && str_contains( get_post_field( 'post_content', $y ), 'body text' ) );
} finally {
	// ---- Clean up everything this run made.
	wp_set_current_user( 1 );
	foreach ( array_unique( $made['posts'] ) as $id ) {
		wp_delete_post( $id, true );
	}
	foreach ( $made['terms'] as $t ) {
		wp_delete_term( $t[0], $t[1] );
	}
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( $made['users'] as $u ) {
		wp_delete_user( $u, 1 );
	}
	if ( null === $prev_decided ) {
		delete_option( 'site_organizer_decided' );
	} else {
		update_option( 'site_organizer_decided', $prev_decided, false );
	}
	$after = count( get_posts( array( 'post_type' => 'organizer_proposal', 'post_status' => 'any', 'numberposts' => -1 ) ) );
	echo "cleanup: proposals before={$before_proposals} after={$after}\n";
}

$pass = count( array_filter( $results ) );
echo 'RESULT ' . $pass . '/' . count( $results ) . "\n";
