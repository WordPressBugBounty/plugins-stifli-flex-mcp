<?php
/**
 * Temporary shareable preview links for non-public posts.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class StifliFlexMcp_Preview_Links {

	const QUERY_VAR = 'sflmcp_preview';
	const EPOCH_PREFIX = 'sflmcp_preview_token_epoch_';

	private static $active_post_id = 0;

	public static function init() {
		add_action( 'pre_get_posts', array( __CLASS__, 'authorize_preview_query' ), 1 );
		add_filter( 'redirect_canonical', array( __CLASS__, 'disable_canonical_redirect' ), 10, 2 );
		add_action( 'template_redirect', array( __CLASS__, 'send_private_preview_headers' ), 0 );
		add_action( 'deleted_post', array( __CLASS__, 'cleanup_post' ) );
	}

	public static function create( $post_id, $ttl_minutes = 60 ) {
		$post_id = absint( $post_id );
		$post = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $post ) {
			return new WP_Error( 'post_not_found', 'Post not found.' );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error( 'permission_denied', 'You cannot share previews of this post.' );
		}
		if ( ! is_post_type_viewable( $post->post_type ) ) {
			return new WP_Error( 'unsupported_post_type', 'Preview links require a publicly viewable post type.' );
		}
		if ( 'publish' === $post->post_status ) {
			return new WP_Error( 'already_public', 'Published posts already have a public permalink.' );
		}
		if ( ! in_array( $post->post_status, array( 'draft', 'pending', 'future' ), true ) ) {
			return new WP_Error( 'unsupported_status', 'Preview links are limited to draft, pending, or scheduled posts.' );
		}

		$ttl_minutes = max( 5, min( 10080, absint( $ttl_minutes ) ) );
		$token = wp_generate_password( 48, false, false );
		$key = self::transient_key( $token );
		$expires_at = time() + ( $ttl_minutes * MINUTE_IN_SECONDS );
		$saved = set_transient(
			$key,
			array( 'post_id' => $post_id, 'expires_at' => $expires_at, 'issuer_id' => get_current_user_id(), 'epoch' => (string) get_option( self::EPOCH_PREFIX . $post_id, '' ) ),
			$ttl_minutes * MINUTE_IN_SECONDS
		);
		if ( ! $saved ) {
			return new WP_Error( 'preview_storage_failed', 'The preview token could not be stored.' );
		}

		$url = add_query_arg( self::QUERY_VAR, rawurlencode( $token ), get_permalink( $post_id ) );
		return array(
			'post_id' => $post_id,
			'preview_url' => $url,
			'expires_at' => gmdate( 'c', $expires_at ),
			'ttl_minutes' => $ttl_minutes,
		);
	}

	/** Revocation state is not post metadata: content undo must never restore access. */
	public static function revoke( $post_id ) {
		$post_id = absint( $post_id );
		if ( ! get_post( $post_id ) ) {
			return new WP_Error( 'post_not_found', 'Post not found.' );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error( 'permission_denied', 'You cannot revoke previews of this post.' );
		}
		$epoch = wp_generate_password( 48, false, false );
		$key = self::EPOCH_PREFIX . $post_id;
		update_option( $key, $epoch, false );
		if ( ! hash_equals( $epoch, (string) get_option( $key, '' ) ) ) {
			return new WP_Error( 'preview_storage_failed', 'Preview revocation could not be saved.' );
		}
		return array( 'post_id' => $post_id, 'revoked' => true, 'reversible' => false );
	}

	public static function cleanup_post( $post_id ) {
		delete_option( self::EPOCH_PREFIX . absint( $post_id ) );
	}

	public static function authorize_preview_query( $query ) {
		if ( is_admin() || ! $query->is_main_query() ) {
			return;
		}
		self::$active_post_id = 0;
		$data = self::get_request_data();
		if ( ! $data ) {
			return;
		}

		self::$active_post_id = (int) $data['post_id'];
		$post = get_post( self::$active_post_id );
		if ( ! $post || ! in_array( $post->post_status, array( 'draft', 'pending', 'future' ), true ) || ! is_post_type_viewable( $post->post_type ) ) {
			self::$active_post_id = 0;
			return;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}

		$query->set( 'p', self::$active_post_id );
		$query->set( 'page_id', 0 );
		$query->set( 'post_type', $post->post_type );
		$query->set( 'post_status', array( 'draft', 'pending', 'future' ) );
		$query->set( 'name', '' );
		$query->set( 'pagename', '' );
		$query->is_preview = true;
		$query->is_singular = true;
	}

	public static function disable_canonical_redirect( $redirect_url, $requested_url ) {
		return self::$active_post_id > 0 ? false : $redirect_url;
	}

	public static function send_private_preview_headers() {
		if ( self::$active_post_id <= 0 ) {
			return;
		}
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow, noarchive', true );
		header( 'Referrer-Policy: no-referrer', true );
	}

	private static function get_request_data() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- random bearer preview token is the authorization credential.
		$token = isset( $_GET[ self::QUERY_VAR ] ) && is_string( $_GET[ self::QUERY_VAR ] ) ? wp_unslash( $_GET[ self::QUERY_VAR ] ) : '';
		if ( ! preg_match( '/^[a-zA-Z0-9]{48}$/D', $token ) ) {
			return null;
		}
		$data = get_transient( self::transient_key( $token ) );
		if ( ! is_array( $data ) || empty( $data['post_id'] ) || empty( $data['expires_at'] ) || time() > (int) $data['expires_at'] ) {
			return null;
		}
		$epoch = (string) get_option( self::EPOCH_PREFIX . absint( $data['post_id'] ), '' );
		if ( ! hash_equals( $epoch, isset( $data['epoch'] ) ? (string) $data['epoch'] : '' ) ) {
			return null;
		}
		if ( isset( $data['issuer_id'] ) && ! user_can( (int) $data['issuer_id'], 'edit_post', (int) $data['post_id'] ) ) {
			return null;
		}
		return $data;
	}

	private static function transient_key( $token ) {
		return 'sflmcp_preview_' . hash( 'sha256', (string) $token );
	}
}
