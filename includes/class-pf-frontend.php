<?php
/**
 * The studio as a standalone web page on the site, at /forge (setting: page_path).
 *
 * The request is caught before WordPress looks for a post, so no page needs to exist, any
 * capitalisation works (/Forge, /forge/), and the theme is not used. Visitors who are not
 * logged in are sent to the login screen and back.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PF_Frontend {

	public static function init() {
		add_filter( 'do_parse_request', array( __CLASS__, 'maybe_render' ), 1, 3 );
		add_shortcode( 'panel_forge', array( __CLASS__, 'shortcode' ) );
		add_action( 'admin_menu', array( __CLASS__, 'admin_link' ) );
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 80 );
	}

	public static function path() {
		$p = trim( (string) PF_Settings::get( 'page_path' ), '/' );
		return '' !== $p ? $p : 'forge';
	}

	public static function url() {
		return home_url( '/' . self::path() . '/' );
	}

	/** True when the current request is for the studio page. */
	public static function is_studio_request() {
		if ( isset( $_GET['panel_forge'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return true;
		}
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$home = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		if ( '' !== $home && '/' !== $home && 0 === stripos( $path, rtrim( $home, '/' ) ) ) {
			$path = substr( $path, strlen( rtrim( $home, '/' ) ) );
		}
		$path = trim( preg_replace( '#^/index\.php#i', '', $path ), '/' );
		return 0 === strcasecmp( rawurldecode( $path ), self::path() );
	}

	public static function maybe_render( $do, $wp = null, $extra = null ) {
		if ( ! self::is_studio_request() ) {
			return $do;
		}
		if ( ! is_user_logged_in() ) {
			wp_safe_redirect( wp_login_url( self::url() ) );
			exit;
		}
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		if ( ! current_user_can( 'edit_posts' ) ) {
			status_header( 403 );
			self::shell( '<p class="pf-denied">Your account can\'t use Panel Forge. Ask the site owner for Editor or Author access.</p>', false );
			exit;
		}
		status_header( 200 );
		self::shell( '<div id="pf-app"><p>Loading Panel Forge…</p></div>', true );
		exit;
	}

	/** Print a minimal, theme-free HTML page. */
	private static function shell( $body, $with_app ) {
		wp_register_style( 'panel-forge', PF_URL . 'assets/studio.css', array(), PF_VERSION );
		if ( $with_app ) {
			wp_register_script( 'panel-forge', PF_URL . 'assets/studio.js', array( 'wp-api-fetch' ), PF_VERSION, true );
			wp_localize_script( 'panel-forge', 'PanelForge', array(
				'root'         => esc_url_raw( rest_url( PF_Rest::NS ) ),
				'nonce'        => wp_create_nonce( 'wp_rest' ),
				'canManage'    => current_user_can( 'manage_options' ),
				'canUpload'    => current_user_can( 'upload_files' ),
				'version'      => PF_VERSION,
				'aspectRatios' => PF_Settings::aspect_ratios(),
				'siteUrl'      => home_url( '/' ),
				'siteName'     => get_bloginfo( 'name' ),
				'logoutUrl'    => wp_logout_url( home_url( '/' ) ),
				'userName'     => wp_get_current_user()->display_name,
			) );
		}
		?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Panel Forge · <?php echo esc_html( get_bloginfo( 'name' ) ); ?></title>
<?php wp_print_styles( array( 'panel-forge' ) ); ?>
</head>
<body class="pf-body">
<?php echo $body; // phpcs:ignore WordPress.Security.EscapeOutput -- fixed markup above. ?>
<?php
if ( $with_app ) {
	wp_print_scripts( array( 'panel-forge' ) );
}
?>
</body>
</html>
		<?php
	}

	public static function shortcode() {
		return '<a class="pf-open-link" href="' . esc_url( self::url() ) . '">Open Panel Forge</a>';
	}

	/** The old wp-admin entry now just leads to the page. */
	public static function admin_link() {
		global $submenu;
		add_menu_page( 'Panel Forge', 'Panel Forge', 'edit_posts', 'panel-forge', '__return_null', 'dashicons-book-alt', 26 );
		$submenu['panel-forge'] = array( array( 'Open Panel Forge', 'edit_posts', self::url() ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		if ( isset( $_GET['page'] ) && 'panel-forge' === $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification
			wp_safe_redirect( self::url() );
			exit;
		}
	}

	public static function admin_bar( $bar ) {
		if ( current_user_can( 'edit_posts' ) ) {
			$bar->add_node( array( 'id' => 'panel-forge', 'title' => 'Panel Forge', 'href' => self::url() ) );
		}
	}
}
