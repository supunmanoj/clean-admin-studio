<?php
/**
 * Code & meta tags: site verification tags, extra meta tags, and code for the
 * head, the start of the body and the footer of every public page.
 *
 * Kept in its own option, apart from the other settings: it belongs to one
 * site, so it is not part of export, import or reset.
 */

defined( 'ABSPATH' ) || exit;

final class CAS_Code {

	const OPT = 'cas_code';

	private static $cache = null;

	public static function init() {
		add_action( 'wp_head', array( __CLASS__, 'meta' ), 1 );
		add_action( 'wp_head', array( __CLASS__, 'head' ), 10 );
		add_action( 'wp_body_open', array( __CLASS__, 'body' ), 1 );
		// Late, so code that relies on scripts loaded in the footer finds them.
		add_action( 'wp_footer', array( __CLASS__, 'footer' ), 100 );
		add_action( 'update_option_' . self::OPT, array( __CLASS__, 'changed' ), 10, 0 );
		add_action( 'add_option_' . self::OPT, array( __CLASS__, 'added' ), 10, 2 );
	}

	/** Verification services: key => array( meta name, label, where to find the code ). */
	public static function services() {
		return array(
			'google'    => array( 'google-site-verification', __( 'Google Search Console', 'clean-admin-studio' ) ),
			'bing'      => array( 'msvalidate.01', __( 'Bing Webmaster Tools', 'clean-admin-studio' ) ),
			'yandex'    => array( 'yandex-verification', __( 'Yandex Webmaster', 'clean-admin-studio' ) ),
			'pinterest' => array( 'p:domain_verify', __( 'Pinterest', 'clean-admin-studio' ) ),
			'facebook'  => array( 'facebook-domain-verification', __( 'Facebook (Meta)', 'clean-admin-studio' ) ),
		);
	}

	public static function defaults() {
		$d = array();
		foreach ( self::services() as $key => $service ) {
			$d[ 'v_' . $key ] = '';
		}
		return $d + array(
			'meta'       => '',
			'head'       => '',
			'body'       => '',
			'footer'     => '',
			'skip_staff' => 0,
		);
	}

	public static function data() {
		if ( null === self::$cache ) {
			$saved       = get_option( self::OPT, array() );
			$d           = self::defaults();
			self::$cache = array_merge( $d, is_array( $saved ) ? array_intersect_key( $saved, $d ) : array() );
		}
		return self::$cache;
	}

	public static function get( $key ) {
		$d = self::data();
		return isset( $d[ $key ] ) ? $d[ $key ] : '';
	}

	/** Only people WordPress trusts with raw HTML may change the code boxes. */
	public static function can_edit_code() {
		return current_user_can( 'unfiltered_html' );
	}

	/* ---------------------------------------------------------------------
	 * Saving
	 * ------------------------------------------------------------------ */

	/**
	 * Called by WordPress when the settings form is saved. A field that is not
	 * in the request keeps its saved value, so an older copy of the settings
	 * screen can never empty these boxes.
	 */
	public static function sanitize( $in ) {
		$out = self::data();
		if ( ! is_array( $in ) ) {
			return $out;
		}
		foreach ( self::services() as $key => $service ) {
			if ( array_key_exists( 'v_' . $key, $in ) ) {
				$out[ 'v_' . $key ] = self::clean_verify( $in[ 'v_' . $key ] );
			}
		}
		if ( array_key_exists( 'meta', $in ) ) {
			$out['meta'] = self::clean_meta( $in['meta'] );
		}
		if ( array_key_exists( 'skip_staff', $in ) || ! empty( $in['_form'] ) ) {
			$out['skip_staff'] = empty( $in['skip_staff'] ) ? 0 : 1;
		}
		if ( self::can_edit_code() ) {
			foreach ( array( 'head', 'body', 'footer' ) as $key ) {
				if ( array_key_exists( $key, $in ) ) {
					$out[ $key ] = self::clean_code( $in[ $key ] );
				}
			}
		}
		return $out;
	}

	/** Accepts the bare code or the whole tag a service hands out. */
	public static function clean_verify( $v ) {
		$v = is_string( $v ) ? trim( $v ) : '';
		if ( preg_match( '/content\s*=\s*["\']([^"\']*)["\']/i', $v, $m ) ) {
			$v = $m[1];
		}
		return substr( (string) preg_replace( '/[^A-Za-z0-9_\-.=:]/', '', wp_strip_all_tags( $v ) ), 0, 200 );
	}

	/**
	 * Keeps complete <meta> tags that describe the page (name, property or
	 * itemprop with a content) and nothing else: no scripts, no redirects.
	 */
	public static function clean_meta( $v ) {
		if ( ! is_string( $v ) || '' === trim( $v ) || ! preg_match_all( '/<meta\b[^>]*>/i', $v, $m ) ) {
			return '';
		}
		$allowed = array(
			'meta' => array(
				'name'     => true,
				'property' => true,
				'itemprop' => true,
				'content'  => true,
			),
		);
		$tags    = array();
		foreach ( $m[0] as $tag ) {
			$tag = trim( wp_kses( $tag, $allowed ) );
			if ( 0 === stripos( $tag, '<meta ' ) && preg_match( '/\scontent=/i', $tag ) && preg_match( '/\s(name|property|itemprop)=/i', $tag ) ) {
				$tags[] = $tag;
			}
		}
		return implode( "\n", array_unique( $tags ) );
	}

	/** Code is kept exactly as written; only the line endings are tidied. */
	public static function clean_code( $v ) {
		return is_string( $v ) ? trim( str_replace( array( "\r\n", "\r" ), "\n", $v ) ) : '';
	}

	/** The first save creates the option: with every box empty, nothing has changed for visitors. */
	public static function added( $option, $value ) {
		self::$cache = null;
		if ( is_array( $value ) && array_filter( $value ) ) {
			self::changed();
		}
	}

	/**
	 * After a change: page caches are emptied so visitors get the new code,
	 * and the check for tags already on the site is run again.
	 */
	public static function changed() {
		self::$cache = null;
		$purged      = false;
		if ( apply_filters( 'cas_code_purge_cache', true ) ) {
			try {
				$purged = self::purge();
			} catch ( \Throwable $e ) {
				$purged = false;
			}
		}
		if ( class_exists( 'CAS_Widgets' ) ) {
			CAS_Widgets::detect( true );
		}
		if ( $purged && function_exists( 'add_settings_error' ) ) {
			add_settings_error( 'cas', 'cas_code_saved', esc_html__( 'Settings saved. The page cache was cleared, so visitors get the new code and tags straight away.', 'clean-admin-studio' ), 'success' );
		}
		do_action( 'cas_code_changed' );
	}

	private static function purge() {
		$done = false;
		if ( function_exists( 'sg_cachepress_purge_everything' ) ) {
			sg_cachepress_purge_everything();
			$done = true;
		} elseif ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache();
			$done = true;
		}
		if ( has_action( 'litespeed_purge_all' ) ) {
			do_action( 'litespeed_purge_all' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- LiteSpeed Cache's own hook.
			$done = true;
		}
		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
			$done = true;
		}
		if ( function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();
			$done = true;
		}
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache();
			$done = true;
		}
		return $done;
	}

	/**
	 * Verification tags the theme or another plugin already prints on the
	 * home page (meta names), read from the stored site check.
	 */
	public static function found() {
		if ( ! class_exists( 'CAS_Widgets' ) ) {
			return array();
		}
		$d = CAS_Widgets::detect();
		if ( ! isset( $d['metas'] ) ) {
			$d = CAS_Widgets::detect( true );
		}
		return isset( $d['metas'] ) ? (array) $d['metas'] : array();
	}

	/* ---------------------------------------------------------------------
	 * Public site
	 * ------------------------------------------------------------------ */

	private static function on() {
		return ! is_admin() && ! CAS::safe_mode() && ! is_customize_preview();
	}

	private static function code_on() {
		if ( ! self::on() ) {
			return false;
		}
		return ! ( self::get( 'skip_staff' ) && is_user_logged_in() && current_user_can( 'edit_posts' ) );
	}

	public static function meta() {
		// The site check asks for the page without our tags, to see what others add.
		if ( ! self::on() || isset( $_GET['cas_ga_probe'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		foreach ( self::services() as $key => $service ) {
			$code = self::clean_verify( self::get( 'v_' . $key ) );
			if ( '' !== $code ) {
				echo '<meta name="' . esc_attr( $service[0] ) . '" content="' . esc_attr( $code ) . '" />' . "\n";
			}
		}
		$meta = self::clean_meta( self::get( 'meta' ) );
		if ( '' !== $meta ) {
			echo $meta . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput -- meta tags only, cleaned just above.
		}
	}

	private static function out( $key ) {
		$code = (string) self::get( $key );
		if ( '' !== $code ) {
			echo $code . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput -- code a trusted administrator chose to add.
		}
	}

	public static function head() {
		if ( self::code_on() ) {
			self::out( 'head' );
		}
	}

	public static function body() {
		if ( self::code_on() ) {
			self::out( 'body' );
		}
	}

	public static function footer() {
		if ( ! self::code_on() ) {
			return;
		}
		// A theme that never announces the start of the body: better late than never.
		if ( ! did_action( 'wp_body_open' ) ) {
			self::out( 'body' );
		}
		self::out( 'footer' );
	}
}
