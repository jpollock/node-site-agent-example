<?php
/**
 * Plugin Name: Site organizer (companion)
 * Description: The WordPress side of the site organizer agent. A read-only agent role, private proposals, abilities
 *              for the agent (list items, submit a proposal) and for the site owner (list, show, apply, reject, undo),
 *              a daily WP-Cron ping that wakes the Node app, and an email when a proposal arrives. What the organizer
 *              may change comes from the site profile (see docs/profiles.md).
 * Version: 1.0.0
 * License: MIT
 *
 * Scope rule, enforced here and in the app: suggestions may change only the fields the site profile marks editable,
 * on published items of the profile's content types (and, with scope.owner_only, only items the owner wrote).
 * Never content, titles, status, or who can see an item. Structure ideas are suggest-only. Applying happens only
 * through the admin-only abilities.
 */

defined( 'ABSPATH' ) || exit;

const SITE_ORGANIZER_VERSION = '1.0.0';
const SITE_ORGANIZER_KINDS   = array( 'terms', 'relations', 'relation', 'text', 'date' );
// Item keys the organizer sends or reads itself; no profile field may use them.
const SITE_ORGANIZER_RESERVED = array( 'id', 'type', 'title', 'path', 'text', 'modified', 'audience', 'share_key', 'author_is_owner', 'visitors', 'content', 'status', 'slug', 'author', 'password' );

// ---------------------------------------------------------------------------------------------------------------
// Role, capability and the private proposal type.
// ---------------------------------------------------------------------------------------------------------------

add_action(
	'init',
	static function (): void {
		// The agent can read the items (through list-items) and write only its own proposals (through submit-proposal).
		if ( ! get_role( 'site_organizer' ) ) {
			add_role( 'site_organizer', 'Site organizer agent', array( 'read' => true, 'site_organizer_read' => true ) );
		}
		// list-items is for the agent role only: administrators don't get the capability.
		$admin = get_role( 'administrator' );
		if ( $admin && $admin->has_cap( 'site_organizer_read' ) ) {
			$admin->remove_cap( 'site_organizer_read' );
		}

		$admin_only = array_fill_keys(
			array( 'edit_post', 'read_post', 'delete_post', 'edit_posts', 'edit_others_posts', 'publish_posts', 'read_private_posts', 'delete_posts', 'delete_private_posts', 'delete_others_posts', 'edit_private_posts', 'create_posts' ),
			'manage_options'
		);
		register_post_type(
			'organizer_proposal',
			array(
				'label'               => 'Organizer proposals',
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'show_ui'             => true,
				'show_in_menu'        => true,
				'show_in_rest'        => false,
				'show_in_nav_menus'   => false,
				'query_var'           => false,
				'rewrite'             => false,
				'supports'            => array( 'title' ),
				'map_meta_cap'        => false,
				'capabilities'        => $admin_only,
			)
		);

		site_organizer_maybe_schedule();
	}
);

// Never offer proposals to the WP Engine AI knowledge base, whatever other plugins add.
add_filter(
	'wpe/ai/knowledgebase/indexed_post_types',
	static fn( $types ) => array_values( array_diff( (array) $types, array( 'organizer_proposal' ) ) ),
	PHP_INT_MAX
);

// ---------------------------------------------------------------------------------------------------------------
// The site profile: which content, which fields, which audience rules. Same rules as lib/profile.mjs.
// ---------------------------------------------------------------------------------------------------------------

/**
 * Loads the profile: the `site_organizer_profile` filter if it returns an array, else the option of the same name,
 * which is a profile name (looked up in site-organizer/profiles/ next to this file) or an absolute path to a JSON file.
 * Default: wordpress-basic.
 *
 * @return array|WP_Error The checked profile.
 */
function site_organizer_profile() {
	$raw = apply_filters( 'site_organizer_profile', null );
	if ( ! is_array( $raw ) ) {
		$opt  = (string) get_option( 'site_organizer_profile', 'wordpress-basic' );
		$path = ( str_ends_with( $opt, '.json' ) && path_is_absolute( $opt ) ) ? $opt : __DIR__ . '/site-organizer/profiles/' . sanitize_file_name( $opt ) . '.json';
		$json = is_readable( $path ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions
		$raw  = false === $json ? null : json_decode( $json, true );
		if ( ! is_array( $raw ) ) {
			return new WP_Error( 'site_organizer_bad_profile', 'The site profile could not be read: ' . basename( $path ), array( 'status' => 500 ) );
		}
	}
	$checked = site_organizer_check_profile( $raw );
	return is_string( $checked ) ? new WP_Error( 'site_organizer_bad_profile', "The site profile is not usable: {$checked}", array( 'status' => 500 ) ) : $checked;
}

/** Checks a profile and fills defaults. Returns the profile, or a string saying what's wrong. */
function site_organizer_check_profile( array $p ) {
	$name_re = '/^[a-z][a-z0-9_]*$/';
	if ( empty( $p['name'] ) || ! is_string( $p['name'] ) ) {
		return 'profile needs a name';
	}
	if ( empty( $p['content'] ) || ! is_array( $p['content'] ) ) {
		return 'profile needs at least one content type';
	}
	foreach ( $p['content'] as $c ) {
		if ( ! is_array( $c ) || empty( $c['post_type'] ) || ! is_string( $c['post_type'] ) ) {
			return 'each content entry needs a post_type';
		}
	}
	if ( empty( $p['fields'] ) || ! is_array( $p['fields'] ) || array_is_list( $p['fields'] ) ) {
		return 'profile needs fields';
	}

	$aud = $p['audience'] ?? null;
	if ( null !== $aud ) {
		if ( ! is_array( $aud ) || empty( $aud['meta'] ) || empty( $aud['order'] ) || ! is_array( $aud['order'] ) ) {
			return 'audience needs meta and order';
		}
		$aud['default'] = $aud['default'] ?? $aud['order'][0];
		if ( ! in_array( $aud['default'], $aud['order'], true ) ) {
			return 'audience default must be in order';
		}
		if ( isset( $aud['grouped'] ) && ( ! in_array( $aud['grouped'], $aud['order'], true ) || empty( $aud['group_meta'] ) ) ) {
			return 'audience grouped must be in order and needs group_meta';
		}
	}
	// Keys no field may write: the audience and its reader list, deck-style body meta, and the visitor counter.
	$body_keys = array();
	foreach ( $p['content'] as $c ) {
		if ( isset( $c['body_meta'] ) && ! is_string( $c['body_meta'] ) ) {
			return 'body_meta must be a meta key';
		}
		if ( ! empty( $c['body_meta'] ) ) {
			$body_keys[] = $c['body_meta'];
		}
	}
	$visitors  = is_string( $p['signals']['visitors'] ?? null ) ? $p['signals']['visitors'] : null;
	$forbidden = array_values( array_filter( array_merge( array( $aud['meta'] ?? null, $aud['group_meta'] ?? null, $visitors ), $body_keys ) ) );
	if ( $aud && array_intersect( $body_keys, array_filter( array( $aud['meta'], $aud['group_meta'] ?? null ) ) ) ) {
		return "body_meta can't be an audience key";
	}
	$primaries = array();
	foreach ( $p['fields'] as $f ) {
		if ( is_array( $f ) && isset( $f['primary'] ) ) {
			$primaries[] = (string) $f['primary'];
		}
	}

	$storage = array();
	foreach ( $p['fields'] as $name => $f ) {
		if ( ! is_string( $name ) || ! preg_match( $name_re, $name ) ) {
			return "field name {$name} must be lower case letters, digits and _";
		}
		if ( in_array( $name, SITE_ORGANIZER_RESERVED, true ) || in_array( $name, $forbidden, true ) ) {
			return "field {$name} is reserved";
		}
		if ( ! is_array( $f ) || ! in_array( $f['kind'] ?? '', SITE_ORGANIZER_KINDS, true ) ) {
			return "field {$name} has an unknown kind";
		}
		$f['editable'] = false !== ( $f['editable'] ?? true );
		$f['label']    = $f['label'] ?? str_replace( '_', ' ', $name );
		if ( 'terms' === $f['kind'] ) {
			if ( empty( $f['taxonomy'] ) || ! is_string( $f['taxonomy'] ) ) {
				return "terms field {$name} needs a taxonomy";
			}
			if ( isset( $f['primary'] ) && ( ! preg_match( $name_re, (string) $f['primary'] ) || in_array( $f['primary'], SITE_ORGANIZER_RESERVED, true ) || in_array( $f['primary'], $forbidden, true ) || isset( $p['fields'][ $f['primary'] ] ) ) ) {
				return "field {$name} has a bad primary key";
			}
		} else {
			if ( isset( $f['source'] ) && ! ( 'text' === $f['kind'] && 'excerpt' === $f['source'] ) ) {
				return "field {$name}: only a text field can use source excerpt";
			}
			$f['meta'] = $f['meta'] ?? $name;
			if ( ! is_string( $f['meta'] ) || in_array( $f['meta'], $forbidden, true ) || in_array( $f['meta'], SITE_ORGANIZER_RESERVED, true ) || in_array( $f['meta'], $primaries, true ) || str_starts_with( $f['meta'], '_' ) ) {
				return "field {$name} would write a reserved key";
			}
		}
		if ( 'text' === $f['kind'] ) {
			$f['max'] = $f['max'] ?? 160;
			if ( ! is_int( $f['max'] ) || $f['max'] < 1 ) {
				return "text field {$name} needs a positive max";
			}
		}
		if ( 'date' === $f['kind'] ) {
			$f['format'] = $f['format'] ?? 'date';
			if ( ! in_array( $f['format'], array( 'date', 'period' ), true ) ) {
				return "date field {$name} has an unknown format";
			}
			$f['future'] = true === ( $f['future'] ?? false );
		}
		$key = 'terms' === $f['kind'] ? "tax:{$f['taxonomy']}" : ( 'excerpt' === ( $f['source'] ?? '' ) ? 'excerpt' : "meta:{$f['meta']}" );
		if ( isset( $storage[ $key ] ) ) {
			return "two fields write the same place ({$key})";
		}
		$storage[ $key ]     = true;
		$p['fields'][ $name ] = $f;
	}

	if ( isset( $p['grouping'] ) && 'terms' !== ( $p['fields'][ $p['grouping'] ]['kind'] ?? '' ) ) {
		return 'grouping must name a terms field';
	}
	if ( isset( $p['series'] ) && 'relation' !== ( $p['fields'][ $p['series'] ]['kind'] ?? '' ) ) {
		return 'series must name a relation field';
	}
	$p['scope']    = array( 'owner_only' => true === ( $p['scope']['owner_only'] ?? false ) );
	$p['signals']  = array( 'visitors' => is_string( $p['signals']['visitors'] ?? null ) ? $p['signals']['visitors'] : null );
	$p['caps']     = array( 'field' => min( 15, (int) ( $p['caps']['field'] ?? 15 ) ), 'structure' => min( 3, (int) ( $p['caps']['structure'] ?? 3 ) ) );
	$p['audience'] = $aud;

	$types = site_organizer_types( $p );
	return is_string( $types ) ? $types : $p;
}

/**
 * The suggestion types a profile allows: type => [field, op, kind, spec, of?]. Only editable fields get types.
 * field is the item key the suggestion changes (for a primary term, the primary key).
 *
 * @return array|string The types, or a string saying what's wrong.
 */
function site_organizer_types( array $p ) {
	$types = array();
	$add   = static function ( string $type, array $entry ) use ( &$types ) {
		if ( ! preg_match( '/^[a-z][a-z0-9-]*$/', $type ) || 'structure' === $type ) {
			return "bad suggestion type {$type}";
		}
		if ( isset( $types[ $type ] ) ) {
			return "suggestion type {$type} is used twice";
		}
		$types[ $type ] = $entry;
		return null;
	};
	foreach ( $p['fields'] as $name => $f ) {
		if ( empty( $f['editable'] ) ) {
			continue;
		}
		$t    = (array) ( $f['types'] ?? array() );
		$dash = str_replace( '_', '-', $name );
		$err  = null;
		if ( 'terms' === $f['kind'] ) {
			$err = $add( $t['set'] ?? "set-{$dash}", array( 'field' => $name, 'op' => 'set', 'kind' => 'terms', 'spec' => $f ) );
			if ( ! $err && ! empty( $f['primary'] ) ) {
				$err = $add( $t['primary'] ?? "set-primary-{$dash}", array( 'field' => $f['primary'], 'op' => 'primary', 'kind' => 'terms', 'spec' => $f, 'of' => $name ) );
			}
		} elseif ( 'relations' === $f['kind'] ) {
			$err = $add( $t['add'] ?? "add-{$dash}", array( 'field' => $name, 'op' => 'add', 'kind' => 'relations', 'spec' => $f ) )
				?? $add( $t['remove'] ?? "remove-{$dash}", array( 'field' => $name, 'op' => 'remove', 'kind' => 'relations', 'spec' => $f ) );
		} else {
			$err = $add( $t['set'] ?? "set-{$dash}", array( 'field' => $name, 'op' => 'set', 'kind' => $f['kind'], 'spec' => $f ) );
		}
		if ( $err ) {
			return $err;
		}
	}
	return $types;
}

function site_organizer_structure_kinds( array $p ): array {
	$kinds = array();
	if ( ! empty( $p['series'] ) ) {
		$kinds[] = 'new-series';
	}
	if ( ! empty( $p['grouping'] ) ) {
		array_push( $kinds, 'merge-topics', 'split-topic' );
	}
	$kinds[] = 'hub-item';
	return $kinds;
}

function site_organizer_content_types( array $p ): array {
	return array_values( array_map( static fn( $c ) => (string) $c['post_type'], $p['content'] ) );
}

/** The profile as the app sees it: without group_meta, so the app never learns where reader lists live. */
function site_organizer_public_profile( array $p ): array {
	if ( is_array( $p['audience'] ) ) {
		unset( $p['audience']['group_meta'] );
	}
	return $p;
}

// ---------------------------------------------------------------------------------------------------------------
// Reading items and their live field values.
// ---------------------------------------------------------------------------------------------------------------

function site_organizer_owner_id(): int {
	return (int) get_option( 'site_organizer_owner_id', 1 );
}

function site_organizer_decided(): array {
	$d = get_option( 'site_organizer_decided', array() );
	return array(
		'rejected' => array_values( (array) ( $d['rejected'] ?? array() ) ),
		'applied'  => array_values( (array) ( $d['applied'] ?? array() ) ),
	);
}

function site_organizer_save_decided( array $d ): void {
	update_option( 'site_organizer_decided', array( 'rejected' => array_values( array_unique( $d['rejected'] ) ), 'applied' => array_values( array_unique( $d['applied'] ) ) ), false );
}

function site_organizer_terms_of( int $id, string $taxonomy ): array {
	$slugs = wp_get_post_terms( $id, $taxonomy, array( 'fields' => 'slugs' ) );
	$slugs = is_wp_error( $slugs ) ? array() : array_map( 'strval', $slugs );
	sort( $slugs );
	return $slugs;
}

/** Raw stored value of a non-terms field: ACF (unformatted) when the profile says so and ACF is active, else post meta. */
function site_organizer_raw( array $f, int $id ) {
	if ( 'excerpt' === ( $f['source'] ?? '' ) ) {
		return (string) get_post_field( 'post_excerpt', $id, 'raw' );
	}
	if ( ! empty( $f['acf'] ) && function_exists( 'get_field' ) ) {
		return get_field( $f['meta'], $id, false );
	}
	return get_post_meta( $id, $f['meta'], true );
}

/** A field's whole value in canonical form, by type entry (for before/after records and undo). */
function site_organizer_value( array $t, int $id ) {
	$f = $t['spec'];
	if ( 'primary' === $t['op'] ) {
		return (int) get_post_meta( $id, $t['field'], true );
	}
	switch ( $t['kind'] ) {
		case 'terms':
			return site_organizer_terms_of( $id, $f['taxonomy'] );
		case 'relations':
			return array_values( array_map( 'intval', array_filter( (array) site_organizer_raw( $f, $id ) ) ) );
		case 'relation':
			$v = site_organizer_raw( $f, $id );
			return (int) ( is_array( $v ) ? ( $v[0] ?? 0 ) : $v );
		default:
			return (string) site_organizer_raw( $f, $id );
	}
}

function site_organizer_write( array $t, int $id, $value ): void {
	$f = $t['spec'];
	if ( 'primary' === $t['op'] ) {
		update_post_meta( $id, $t['field'], (int) $value );
		return;
	}
	if ( 'terms' === $t['kind'] ) {
		wp_set_object_terms( $id, array_map( 'strval', (array) $value ), $f['taxonomy'] );
		return;
	}
	if ( 'excerpt' === ( $f['source'] ?? '' ) ) {
		// Only the excerpt column: wp_update_post would re-save (and re-filter) the whole post, body included.
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_excerpt' => (string) $value ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_post_cache( $id );
		return;
	}
	if ( 'relations' === $t['kind'] ) {
		$value = array_values( array_unique( array_map( 'intval', (array) $value ) ) );
	} elseif ( 'relation' === $t['kind'] ) {
		$value = (int) $value;
	} else {
		$value = (string) $value;
	}
	if ( ! empty( $f['acf'] ) && function_exists( 'update_field' ) ) {
		update_field( $f['meta'], ( 'relation' === $t['kind'] && ! $value ) ? '' : $value, $id );
	} else {
		update_post_meta( $id, $f['meta'], $value );
	}
}

/** A field's value for the item list, by field name. */
function site_organizer_field_for_item( array $f, int $id ) {
	return site_organizer_value( array( 'op' => 'set', 'kind' => $f['kind'], 'spec' => $f, 'field' => '' ), $id );
}

function site_organizer_audience_of( array $p, int $id ): string {
	$a = $p['audience'];
	return $a ? (string) ( get_post_meta( $id, $a['meta'], true ) ?: $a['default'] ) : '';
}

/** A stable, opaque key for who a grouped item is shared with (never the addresses). Empty otherwise. */
function site_organizer_share_key( array $p, int $id ): string {
	$a = $p['audience'];
	if ( ! $a || ! isset( $a['grouped'] ) || $a['grouped'] !== site_organizer_audience_of( $p, $id ) ) {
		return '';
	}
	$emails = preg_split( '/[\r\n,]+/', (string) get_post_meta( $id, $a['group_meta'], true ) );
	$emails = array_values( array_unique( array_filter( array_map( static fn( $e ) => strtolower( trim( (string) $e ) ), (array) $emails ) ) ) );
	sort( $emails );
	// Keyed with a site secret, so the app (and the model) can compare keys but can't confirm a guessed address.
	return substr( hash_hmac( 'sha256', implode( ',', $emails ), wp_salt( 'auth' ) ), 0, 16 );
}

/** Would a link from $source to $target show $target to people who can't see it? Checked live, at submit and at apply. */
function site_organizer_link_ok( array $p, int $source, int $target ): bool {
	$a = $p['audience'];
	if ( ! $a ) {
		return true;
	}
	$rank = static function ( string $v ) use ( $a ): int {
		$r = array_search( $v, $a['order'], true );
		return false === $r ? count( $a['order'] ) : (int) $r;
	};
	$as = site_organizer_audience_of( $p, $source );
	$at = site_organizer_audience_of( $p, $target );
	if ( $rank( $at ) > $rank( $as ) ) {
		return false;
	}
	return ! ( isset( $a['grouped'] ) && $a['grouped'] === $as && $a['grouped'] === $at && site_organizer_share_key( $p, $source ) !== site_organizer_share_key( $p, $target ) );
}

/** Server-side value rules (same as the app's): the plugin never trusts what it's sent. */
function site_organizer_value_ok( array $p, array $t, int $item_id, $proposed ): bool {
	$f = $t['spec'];
	if ( 'primary' === $t['op'] ) {
		return get_term( (int) $proposed, $f['taxonomy'] ) instanceof WP_Term;
	}
	switch ( $t['kind'] ) {
		case 'terms':
			if ( ! is_array( $proposed ) || ! $proposed ) {
				return false;
			}
			foreach ( $proposed as $slug ) {
				if ( ! is_string( $slug ) || ! term_exists( $slug, $f['taxonomy'] ) ) {
					return false;
				}
			}
			return true;
		case 'relations':
			$target = get_post( (int) $proposed );
			if ( ! $target || ! in_array( $target->post_type, site_organizer_content_types( $p ), true ) || (int) $target->ID === $item_id || '' !== $target->post_password ) {
				return false;
			}
			return 'remove' === $t['op'] || ( 'publish' === $target->post_status && site_organizer_link_ok( $p, $item_id, (int) $target->ID ) );
		case 'relation':
			if ( 0 === (int) $proposed ) {
				return true;
			}
			$target = get_post( (int) $proposed );
			$types  = ! empty( $f['target_type'] ) ? array( $f['target_type'] ) : site_organizer_content_types( $p );
			return $target && in_array( $target->post_type, $types, true ) && 'publish' === $target->post_status && '' === $target->post_password && (int) $target->ID !== $item_id && site_organizer_link_ok( $p, $item_id, (int) $target->ID );
		case 'text':
			// Plain text only: a value sanitize_text_field would change (markup, line breaks) is refused, not cleaned.
			return is_string( $proposed ) && '' !== trim( $proposed ) && mb_strlen( trim( $proposed ) ) <= $f['max'] && trim( $proposed ) === sanitize_text_field( $proposed );
		case 'date':
			$re = 'period' === $f['format'] ? '/^\d{4}-(\d{2}|Q[1-4])$/' : '/^\d{4}-\d{2}-\d{2}$/';
			return is_string( $proposed ) && 1 === preg_match( $re, $proposed ) && ( ! $f['future'] || $proposed > gmdate( 'Y-m-d' ) );
	}
	return false;
}

function site_organizer_is_target( array $p, $post ): bool {
	return $post instanceof WP_Post
		&& in_array( $post->post_type, site_organizer_content_types( $p ), true )
		&& 'publish' === $post->post_status
		&& '' === $post->post_password
		&& ( ! $p['scope']['owner_only'] || (int) $post->post_author === site_organizer_owner_id() );
}

/** The live value in the same shape the app puts in `current` (links: presence of the proposed ID). */
function site_organizer_live_value( array $t, int $id, $proposed ) {
	if ( 'add' === $t['op'] || 'remove' === $t['op'] ) {
		return in_array( (int) $proposed, site_organizer_value( $t, $id ), true );
	}
	return site_organizer_value( $t, $id );
}

function site_organizer_same( $a, $b ): bool {
	if ( is_array( $a ) && is_array( $b ) ) {
		$a = array_map( 'strval', $a );
		$b = array_map( 'strval', $b );
		sort( $a );
		sort( $b );
	}
	return wp_json_encode( $a ) === wp_json_encode( $b );
}

function site_organizer_item( array $p, WP_Post $post ): array {
	$id   = (int) $post->ID;
	$body = '';
	foreach ( $p['content'] as $c ) {
		if ( $c['post_type'] === $post->post_type && ! empty( $c['body_meta'] ) ) {
			$body = (string) get_post_meta( $id, $c['body_meta'], true );
		}
	}
	$body = '' !== $body ? $body : (string) $post->post_content;
	$text = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $body ) ) );
	$item = array(
		'id'              => $id,
		'type'            => $post->post_type,
		'title'           => html_entity_decode( get_the_title( $post ), ENT_QUOTES ),
		'path'            => (string) wp_parse_url( get_permalink( $post ), PHP_URL_PATH ),
		'author_is_owner' => (int) $post->post_author === site_organizer_owner_id(),
		'modified'        => mysql2date( 'c', $post->post_modified_gmt, false ),
	);
	if ( $p['audience'] ) {
		$item['audience']  = site_organizer_audience_of( $p, $id );
		$item['share_key'] = site_organizer_share_key( $p, $id );
	}
	foreach ( $p['fields'] as $name => $f ) {
		$item[ $name ] = site_organizer_field_for_item( $f, $id );
		if ( 'terms' === $f['kind'] && ! empty( $f['primary'] ) ) {
			$item[ $f['primary'] ] = (int) get_post_meta( $id, $f['primary'], true );
		}
	}
	if ( $p['signals']['visitors'] ) {
		$item['visitors'] = (int) get_post_meta( $id, $p['signals']['visitors'], true );
	}
	$item['text'] = mb_substr( $text, 0, 4000 );
	return $item;
}

// ---------------------------------------------------------------------------------------------------------------
// Proposals: storage and validation.
// ---------------------------------------------------------------------------------------------------------------

function site_organizer_doc( int $id ): ?array {
	$post = get_post( $id );
	if ( ! $post || 'organizer_proposal' !== $post->post_type ) {
		return null;
	}
	$doc = json_decode( $post->post_content, true );
	return is_array( $doc ) ? $doc : null;
}

/** Writes proposal JSON without kses touching it (the agent user has no unfiltered_html). */
function site_organizer_store( array $postarr ) {
	$had = has_filter( 'content_save_pre', 'wp_filter_post_kses' );
	if ( $had ) {
		remove_filter( 'content_save_pre', 'wp_filter_post_kses' );
	}
	$r = empty( $postarr['ID'] ) ? wp_insert_post( $postarr, true ) : wp_update_post( $postarr, true );
	if ( $had ) {
		add_filter( 'content_save_pre', 'wp_filter_post_kses' );
	}
	return $r;
}

function site_organizer_save_doc( int $id, array $doc ): void {
	site_organizer_store( array( 'ID' => $id, 'post_content' => wp_slash( wp_json_encode( $doc, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) ) );
}

function site_organizer_resolve_id( array $input ): int {
	if ( ! empty( $input['id'] ) ) {
		return (int) $input['id'];
	}
	$latest = get_posts( array( 'post_type' => 'organizer_proposal', 'post_status' => 'private', 'numberposts' => 1, 'orderby' => 'date', 'order' => 'DESC', 'fields' => 'ids' ) );
	return (int) ( $latest[0] ?? 0 );
}

/** Server-side re-check of what the app submitted: same allowlist and caps as the app. Returns [kept, dropped]. */
function site_organizer_filter_suggestions( array $p, array $suggestions ): array {
	$types  = site_organizer_types( $p );
	$kinds  = site_organizer_structure_kinds( $p );
	$kept   = array();
	$keys   = array();
	$counts = array( 'field' => 0, 'structure' => 0 );
	$drop   = 0;
	foreach ( $suggestions as $s ) {
		$s    = (array) $s;
		$type = (string) ( $s['type'] ?? '' );
		$key  = (string) ( $s['key'] ?? '' );
		if ( '' === $key || isset( $keys[ $key ] ) ) {
			++$drop;
			continue;
		}
		if ( 'structure' === $type ) {
			$items = array_map( 'intval', (array) ( $s['items'] ?? array() ) );
			if ( ! in_array( $s['kind'] ?? '', $kinds, true ) || ! $items || $counts['structure'] >= $p['caps']['structure'] ) {
				++$drop;
				continue;
			}
			$clean = array( 'key' => $key, 'type' => 'structure', 'kind' => $s['kind'], 'items' => $items, 'title' => sanitize_text_field( (string) ( $s['title'] ?? '' ) ) );
			++$counts['structure'];
		} else {
			$t    = $types[ $type ] ?? null;
			$item = get_post( (int) ( $s['item_id'] ?? 0 ) );
			if ( ! $t || ( $s['field'] ?? '' ) !== $t['field'] || ! site_organizer_is_target( $p, $item ) || ! site_organizer_value_ok( $p, $t, (int) $item->ID, $s['proposed'] ?? null ) || $counts['field'] >= $p['caps']['field'] ) {
				++$drop;
				continue;
			}
			$clean = array( 'key' => $key, 'type' => $type, 'item_id' => (int) $item->ID, 'field' => $t['field'], 'current' => $s['current'] ?? null, 'proposed' => $s['proposed'] ?? null );
			++$counts['field'];
		}
		$clean['reason']   = sanitize_textarea_field( (string) ( $s['reason'] ?? '' ) );
		$clean['evidence'] = array_map( 'sanitize_text_field', array_map( 'strval', array_slice( (array) ( $s['evidence'] ?? array() ), 0, 8 ) ) );
		$clean['status']   = 'open';
		$keys[ $key ]      = true;
		$kept[]            = $clean;
	}
	return array( $kept, $drop );
}

function site_organizer_counts( array $doc ): array {
	$c = array( 'open' => 0, 'applied' => 0, 'rejected' => 0, 'stale' => 0, 'undone' => 0 );
	foreach ( (array) ( $doc['suggestions'] ?? array() ) as $s ) {
		$st = $s['status'] ?? 'open';
		if ( isset( $c[ $st ] ) ) {
			++$c[ $st ];
		}
	}
	return $c;
}

/** Is this suggestion type a link (relations or relation)? Unknown types count as not. */
function site_organizer_is_link( array $types, string $type ): bool {
	return isset( $types[ $type ] ) && in_array( $types[ $type ]['kind'], array( 'relations', 'relation' ), true );
}

function site_organizer_line( array $types, array $s ): string {
	if ( 'structure' === $s['type'] ) {
		return "Idea ({$s['kind']}): {$s['title']}";
	}
	$title = html_entity_decode( get_the_title( (int) $s['item_id'] ), ENT_QUOTES );
	$val   = is_array( $s['proposed'] ) ? implode( ', ', $s['proposed'] ) : (string) $s['proposed'];
	if ( site_organizer_is_link( $types, $s['type'] ) && (int) $s['proposed'] ) {
		$val = html_entity_decode( get_the_title( (int) $s['proposed'] ), ENT_QUOTES );
	}
	return "{$s['type']} on \"{$title}\": {$val}";
}

function site_organizer_email( array $p, int $id, array $doc ): bool {
	$types = site_organizer_types( $p );
	$types = is_array( $types ) ? $types : array();
	$site  = html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	$list  = (array) $doc['suggestions'];
	$n     = count( $list );
	$top   = array_map( static fn( $s ) => '- ' . site_organizer_line( $types, $s ), array_slice( $list, 0, 3 ) );
	$body  = "The site organizer has {$n} suggestion" . ( 1 === $n ? '' : 's' ) . " for {$site}.\n\n";
	$body .= ( $doc['summary'] ? $doc['summary'] . "\n\n" : '' ) . implode( "\n", $top ) . "\n\n";
	$body .= "Review it with an AI assistant connected to this site's abilities: \"Show me the latest organizer proposal.\"\n";
	$body .= 'Or in wp-admin: ' . admin_url( "post.php?post={$id}&action=edit" ) . "\n";
	$to    = (string) get_option( 'site_organizer_notify_email', get_option( 'admin_email' ) );
	return (bool) wp_mail( $to, "{$site}: {$n} suggestion" . ( 1 === $n ? '' : 's' ) . ' from the organizer', $body );
}

// ---------------------------------------------------------------------------------------------------------------
// Apply, reject, undo.
// ---------------------------------------------------------------------------------------------------------------

function site_organizer_act( array $input, string $action ) {
	$p = site_organizer_profile();
	if ( is_wp_error( $p ) ) {
		return $p;
	}
	$types = site_organizer_types( $p );
	$id    = site_organizer_resolve_id( $input );
	$doc   = $id ? site_organizer_doc( $id ) : null;
	if ( ! $doc ) {
		return new WP_Error( 'site_organizer_no_proposal', 'No organizer proposal found.', array( 'status' => 404 ) );
	}
	$want    = array_flip( array_map( 'strval', (array) ( $input['keys'] ?? array() ) ) );
	$decided = site_organizer_decided();
	$out     = array( 'id' => $id, 'applied' => array(), 'stale' => array(), 'refused' => array(), 'rejected' => array(), 'undone' => array(), 'not_found' => array() );
	$found   = array();
	foreach ( $doc['suggestions'] as $i => $s ) {
		$key = (string) ( $s['key'] ?? '' );
		if ( ! isset( $want[ $key ] ) ) {
			continue;
		}
		$found[ $key ] = true;
		$status        = $s['status'] ?? 'open';
		$type          = (string) ( $s['type'] ?? '' );

		if ( 'reject' === $action ) {
			if ( in_array( $status, array( 'open', 'stale' ), true ) ) {
				$doc['suggestions'][ $i ]['status'] = 'rejected';
				$decided['rejected'][]              = $key;
				$out['rejected'][]                  = $key;
			} else {
				$out['refused'][] = $key;
			}
			continue;
		}

		// Apply and undo: field suggestions of a type the profile allows, on a field it marks editable.
		$t    = $types[ $type ] ?? null;
		$post = get_post( (int) ( $s['item_id'] ?? 0 ) );
		if ( ! $t || ( $s['field'] ?? '' ) !== $t['field'] || ! site_organizer_is_target( $p, $post ) ) {
			$out['refused'][] = $key;
			continue;
		}
		$item_id = (int) $post->ID;

		if ( 'apply' === $action ) {
			if ( ! in_array( $status, array( 'open', 'stale' ), true ) || ! site_organizer_value_ok( $p, $t, $item_id, $s['proposed'] ?? null ) ) {
				$out['refused'][] = $key;
				continue;
			}
			if ( ! site_organizer_same( site_organizer_live_value( $t, $item_id, $s['proposed'] ), $s['current'] ) ) {
				$doc['suggestions'][ $i ]['status'] = 'stale';
				$out['stale'][]                     = $key;
				continue;
			}
			$before = site_organizer_value( $t, $item_id );
			if ( 'add' === $t['op'] ) {
				$after = array_values( array_unique( array_merge( $before, array( (int) $s['proposed'] ) ) ) );
			} elseif ( 'remove' === $t['op'] ) {
				$after = array_values( array_diff( $before, array( (int) $s['proposed'] ) ) );
			} else {
				$after = $s['proposed'];
			}
			site_organizer_write( $t, $item_id, $after );
			$doc['suggestions'][ $i ] = array_merge( $s, array( 'status' => 'applied', 'applied_at' => gmdate( 'c' ), 'before' => $before, 'after' => site_organizer_value( $t, $item_id ) ) );
			$decided['applied'][]     = $key;
			$out['applied'][]         = $key;
			continue;
		}

		// Undo: only if the field still holds what we wrote.
		if ( 'applied' !== $status ) {
			$out['refused'][] = $key;
			continue;
		}
		if ( ! site_organizer_same( site_organizer_value( $t, $item_id ), $s['after'] ?? null ) ) {
			$out['stale'][] = $key;
			continue;
		}
		site_organizer_write( $t, $item_id, $s['before'] );
		$doc['suggestions'][ $i ]['status']    = 'undone';
		$doc['suggestions'][ $i ]['undone_at'] = gmdate( 'c' );
		$decided['applied']                    = array_values( array_diff( $decided['applied'], array( $key ) ) );
		$decided['rejected'][]                 = $key; // An undone change shouldn't be proposed again.
		$out['undone'][]                       = $key;
	}
	$out['not_found'] = array_values( array_diff( array_keys( $want ), array_keys( $found ) ) );
	site_organizer_save_doc( $id, $doc );
	site_organizer_save_decided( $decided );
	return $out;
}

// ---------------------------------------------------------------------------------------------------------------
// Daily wake-up: WP-Cron pings the Node app (Headless apps have no scheduler of their own).
// ---------------------------------------------------------------------------------------------------------------

function site_organizer_maybe_schedule(): void {
	$ready = get_option( 'site_organizer_app_url' ) && get_option( 'site_organizer_run_token' );
	$next  = wp_next_scheduled( 'site_organizer_daily' );
	if ( $ready && ! $next ) {
		$t = strtotime( gmdate( 'Y-m-d' ) . ' 13:00:00 UTC' );
		wp_schedule_event( $t > time() ? $t : $t + DAY_IN_SECONDS, 'daily', 'site_organizer_daily' );
	} elseif ( ! $ready && $next ) {
		wp_clear_scheduled_hook( 'site_organizer_daily' );
	}
}

add_action(
	'site_organizer_daily',
	static function (): void {
		$url = rtrim( (string) get_option( 'site_organizer_app_url' ), '/' ) . '/run';
		$r   = wp_remote_post( $url, array( 'headers' => array( 'Authorization' => 'Bearer ' . get_option( 'site_organizer_run_token' ) ), 'timeout' => 15 ) );
		update_option( 'site_organizer_last_request', array( 'at' => gmdate( 'c' ), 'code' => is_wp_error( $r ) ? $r->get_error_code() : (int) wp_remote_retrieve_response_code( $r ) ), false );
	}
);

// ---------------------------------------------------------------------------------------------------------------
// Abilities.
// ---------------------------------------------------------------------------------------------------------------

add_action(
	'wp_abilities_api_categories_init',
	static function (): void {
		wp_register_ability_category( 'site-organizer', array( 'label' => 'Site organizer', 'description' => 'Proposals from the site organizer agent: metadata, relationship and structure suggestions to review, apply, reject or undo.' ) );
	}
);

add_action(
	'wp_abilities_api_init',
	static function (): void {
		$admin    = static fn() => current_user_can( 'manage_options' );
		$is_agent = static fn() => in_array( 'site_organizer', (array) wp_get_current_user()->roles, true );
		$keys_in  = array(
			'type'                 => 'object',
			'properties'           => array(
				'id'   => array( 'type' => 'integer', 'description' => 'Proposal ID. Default: the latest proposal.' ),
				'keys' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'minItems' => 1, 'description' => 'Suggestion keys from get-proposal.' ),
			),
			'required'             => array( 'keys' ),
			'additionalProperties' => false,
		);
		$meta     = static fn( bool $ro, bool $idem = true ) => array( 'annotations' => array( 'readonly' => $ro, 'destructive' => false, 'idempotent' => $idem ), 'show_in_rest' => true );
		$no_in    = array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false, 'default' => (object) array() );

		wp_register_ability(
			'site-organizer/list-items',
			array(
				'label'               => 'List items for the organizer',
				'description'         => 'For the organizer agent: every published item of the profile\'s content types with its metadata and plain text, plus the term lists, the site profile and the suggestion keys already applied or rejected.',
				'category'            => 'site-organizer',
				'input_schema'        => $no_in,
				'output_schema'       => array( 'type' => 'object' ),
				'permission_callback' => static fn() => $is_agent() && current_user_can( 'site_organizer_read' ),
				'execute_callback'    => static function () {
					$p = site_organizer_profile();
					if ( is_wp_error( $p ) ) {
						return $p;
					}
					$posts = get_posts( array( 'post_type' => site_organizer_content_types( $p ), 'post_status' => 'publish', 'has_password' => false, 'numberposts' => -1, 'orderby' => 'ID', 'order' => 'ASC' ) );
					$terms = array();
					foreach ( $p['fields'] as $name => $f ) {
						if ( 'terms' !== $f['kind'] ) {
							continue;
						}
						$list           = get_terms( array( 'taxonomy' => $f['taxonomy'], 'hide_empty' => false ) );
						$terms[ $name ] = is_wp_error( $list ) ? array() : array_values( array_map( static fn( $t ) => array( 'id' => (int) $t->term_id, 'slug' => $t->slug, 'name' => html_entity_decode( $t->name, ENT_QUOTES ), 'count' => (int) $t->count ), $list ) );
					}
					return array(
						'items'    => array_map( static fn( $post ) => site_organizer_item( $p, $post ), $posts ),
						'terms'    => $terms,
						'decided'  => site_organizer_decided(),
						'owner_id' => site_organizer_owner_id(),
						'today'    => gmdate( 'Y-m-d' ),
						'site'     => array( 'name' => html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
						'profile'  => site_organizer_public_profile( $p ),
					);
				},
				'meta'                => $meta( true ),
			)
		);

		wp_register_ability(
			'site-organizer/submit-proposal',
			array(
				'label'               => 'Submit an organizer proposal',
				'description'         => 'For the organizer agent only: store one run\'s proposal as a private post and email the site owner. One proposal per run date.',
				'category'            => 'site-organizer',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'run_id'      => array( 'type' => 'string' ),
						'run_date'    => array( 'type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$' ),
						'summary'     => array( 'type' => 'string' ),
						'stats'       => array( 'type' => 'object' ),
						'suggestions' => array( 'type' => 'array', 'items' => array( 'type' => 'object' ) ),
					),
					'required'   => array( 'run_id', 'run_date', 'suggestions' ),
				),
				'output_schema'       => array( 'type' => 'object' ),
				'permission_callback' => $is_agent,
				'execute_callback'    => static function ( $input ) {
					$p = site_organizer_profile();
					if ( is_wp_error( $p ) ) {
						return $p;
					}
					$input = (array) $input;
					$date  = (string) $input['run_date'];
					$dupe  = get_posts( array( 'post_type' => 'organizer_proposal', 'post_status' => 'any', 'numberposts' => 1, 'fields' => 'ids', 'meta_key' => '_organizer_run_date', 'meta_value' => $date ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
					if ( $dupe ) {
						return new WP_Error( 'site_organizer_duplicate_run', "A proposal for {$date} already exists.", array( 'status' => 409, 'id' => (int) $dupe[0] ) );
					}
					list( $kept, $dropped ) = site_organizer_filter_suggestions( $p, (array) $input['suggestions'] );
					$doc = array(
						'run_id'      => (string) $input['run_id'],
						'run_date'    => $date,
						'summary'     => sanitize_textarea_field( (string) ( $input['summary'] ?? '' ) ),
						'stats'       => array_merge( (array) ( $input['stats'] ?? array() ), array( 'server_dropped' => $dropped ) ),
						'suggestions' => $kept,
					);
					$id  = site_organizer_store(
						array(
							'post_type'    => 'organizer_proposal',
							'post_status'  => 'private',
							'post_author'  => get_current_user_id(),
							'post_title'   => sprintf( 'Organizer proposal %s (%d suggestions)', $date, count( $kept ) ),
							'post_content' => wp_slash( wp_json_encode( $doc, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ),
							'meta_input'   => array( '_organizer_run_date' => $date ),
						)
					);
					if ( is_wp_error( $id ) ) {
						return $id;
					}
					$emailed = $kept ? site_organizer_email( $p, (int) $id, $doc ) : false;
					return array( 'id' => (int) $id, 'kept' => count( $kept ), 'dropped' => $dropped, 'emailed' => $emailed );
				},
				'meta'                => $meta( false, false ),
			)
		);

		wp_register_ability(
			'site-organizer/list-proposals',
			array(
				'label'               => 'List organizer proposals',
				'description'         => 'The site organizer\'s proposals, newest first, with how many suggestions are open, applied, rejected, stale or undone, and when the site last woke the agent.',
				'category'            => 'site-organizer',
				'input_schema'        => array( 'type' => 'object', 'properties' => array( 'limit' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 10 ) ), 'additionalProperties' => false, 'default' => (object) array() ),
				'output_schema'       => array( 'type' => 'object' ),
				'permission_callback' => $admin,
				'execute_callback'    => static function ( $input = array() ) {
					$input = (array) $input;
					$ids   = get_posts( array( 'post_type' => 'organizer_proposal', 'post_status' => 'private', 'numberposts' => (int) ( $input['limit'] ?? 10 ), 'orderby' => 'date', 'order' => 'DESC', 'fields' => 'ids' ) );
					$out   = array();
					foreach ( $ids as $id ) {
						$doc   = site_organizer_doc( (int) $id ) ?? array();
						$out[] = array( 'id' => (int) $id, 'run_date' => $doc['run_date'] ?? '', 'summary' => $doc['summary'] ?? '', 'counts' => site_organizer_counts( $doc ) );
					}
					return array( 'proposals' => $out, 'last_request' => get_option( 'site_organizer_last_request', null ) );
				},
				'meta'                => $meta( true ),
			)
		);

		wp_register_ability(
			'site-organizer/get-proposal',
			array(
				'label'               => 'Show an organizer proposal',
				'description'         => 'One proposal from the site organizer (default: the latest), grouped into metadata, relationships and structure ideas. Each suggestion has a key, the item, the current and proposed value, a reason with evidence, and a status. Use the keys with apply-suggestions, reject-suggestions or undo-suggestions. Structure ideas can only be rejected; the site owner acts on them by hand.',
				'category'            => 'site-organizer',
				'input_schema'        => array( 'type' => 'object', 'properties' => array( 'id' => array( 'type' => 'integer' ) ), 'additionalProperties' => false, 'default' => (object) array() ),
				'output_schema'       => array( 'type' => 'object' ),
				'permission_callback' => $admin,
				'execute_callback'    => static function ( $input = array() ) {
					$p = site_organizer_profile();
					if ( is_wp_error( $p ) ) {
						return $p;
					}
					$types = site_organizer_types( $p );
					$id    = site_organizer_resolve_id( (array) $input );
					$doc   = $id ? site_organizer_doc( $id ) : null;
					if ( ! $doc ) {
						return new WP_Error( 'site_organizer_no_proposal', 'No organizer proposal found.', array( 'status' => 404 ) );
					}
					$groups = array( 'metadata' => array(), 'relationships' => array(), 'structure' => array() );
					foreach ( $doc['suggestions'] as $s ) {
						$s['summary'] = site_organizer_line( $types, $s );
						if ( isset( $s['item_id'] ) ) {
							$s['item_title'] = html_entity_decode( get_the_title( (int) $s['item_id'] ), ENT_QUOTES );
							$s['item_link']  = get_permalink( (int) $s['item_id'] );
						}
						$group              = 'structure' === $s['type'] ? 'structure' : ( site_organizer_is_link( $types, $s['type'] ) ? 'relationships' : 'metadata' );
						$groups[ $group ][] = $s;
					}
					return array( 'id' => $id, 'run_date' => $doc['run_date'], 'summary' => $doc['summary'], 'counts' => site_organizer_counts( $doc ), 'groups' => $groups );
				},
				'meta'                => $meta( true ),
			)
		);

		wp_register_ability(
			'site-organizer/apply-suggestions',
			array(
				'label'               => 'Apply organizer suggestions',
				'description'         => 'Apply suggestions from an organizer proposal by key. Each change is recorded with its before and after values so it can be undone. A suggestion whose item changed since it was proposed is marked stale and left alone. Structure ideas, and anything outside the fields the site profile marks editable, are refused.',
				'category'            => 'site-organizer',
				'input_schema'        => $keys_in,
				'output_schema'       => array( 'type' => 'object' ),
				'permission_callback' => $admin,
				'execute_callback'    => static fn( $input ) => site_organizer_act( (array) $input, 'apply' ),
				'meta'                => $meta( false ),
			)
		);

		wp_register_ability(
			'site-organizer/reject-suggestions',
			array(
				'label'               => 'Reject organizer suggestions',
				'description'         => 'Reject suggestions from an organizer proposal by key. The agent will not propose them again. Works for structure ideas too.',
				'category'            => 'site-organizer',
				'input_schema'        => $keys_in,
				'output_schema'       => array( 'type' => 'object' ),
				'permission_callback' => $admin,
				'execute_callback'    => static fn( $input ) => site_organizer_act( (array) $input, 'reject' ),
				'meta'                => $meta( false ),
			)
		);

		wp_register_ability(
			'site-organizer/undo-suggestions',
			array(
				'label'               => 'Undo applied organizer suggestions',
				'description'         => 'Restore the previous value for applied suggestions, by key. Refused (reported as stale) if the field was changed again after the suggestion was applied. Undone suggestions are not proposed again.',
				'category'            => 'site-organizer',
				'input_schema'        => $keys_in,
				'output_schema'       => array( 'type' => 'object' ),
				'permission_callback' => $admin,
				'execute_callback'    => static fn( $input ) => site_organizer_act( (array) $input, 'undo' ),
				'meta'                => $meta( false ),
			)
		);
	}
);
