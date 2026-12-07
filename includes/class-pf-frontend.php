<?php
/**
 * The studio as a standalone web page on the site, at /forge (setting: page_path).
 *
 * The request is caught before WordPress looks for a post, so no page needs to exist, any
 * capitalisation works (/Forge, /forge/), and the theme is not used. Visitors who are not
 * logged in get Forge's own login screen. Access comes from Forge classes (see PF_Users).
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
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		$action = isset( $_GET['pf'] ) ? sanitize_key( wp_unslash( $_GET['pf'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification

		// Choosing a password from an invitation link works whether or not someone is logged in.
		if ( 'setpw' === $action ) {
			self::setpw_screen();
			exit;
		}
		if ( 'POST' === $_SERVER['REQUEST_METHOD'] && isset( $_POST['pf_login'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			self::handle_login();
			exit;
		}
		if ( ! is_user_logged_in() ) {
			self::login_screen();
			exit;
		}
		if ( ! PF_Users::can( 'studio' ) ) {
			status_header( 403 );
			self::shell( self::card( 'No access yet', '<p>Your login works, but you haven\'t been given access to Panel Forge. Ask the person who runs it.</p><p><a class="button" href="' . esc_url( wp_logout_url( self::url() ) ) . '">Log out</a></p>' ), false );
			exit;
		}
		update_user_meta( get_current_user_id(), 'pf_last_seen', current_time( 'mysql' ) );
		status_header( 200 );
		self::shell( '<div id="pf-app"><p>Loading Panel Forge…</p></div>', true );
		exit;
	}

	private static function card( $title, $inner ) {
		return '<div class="pf-login"><div class="pf-login-brand">✦ Panel Forge</div><section class="pf-login-card"><h1>' . esc_html( $title ) . '</h1>' . $inner . '</section></div>';
	}

	private static function login_screen( $error = '' ) {
		$user = isset( $_GET['user'] ) ? sanitize_user( wp_unslash( $_GET['user'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( isset( $_GET['pf_login'] ) && 'failed' === $_GET['pf_login'] ) { // phpcs:ignore WordPress.Security.NonceVerification
			$error = 'That username or password did not work. Check them and try again.';
		}
		if ( isset( $_GET['pf_login'] ) && 'expired' === $_GET['pf_login'] ) { // phpcs:ignore WordPress.Security.NonceVerification
			$error = 'That link has already been used or has run out. Ask for a new one.';
		}
		$o  = $error ? '<p class="pf-login-err" role="alert">' . esc_html( $error ) . '</p>' : '';
		$o .= '<form method="post" action="' . esc_url( self::url() ) . '"><input type="hidden" name="pf_login" value="1">';
		$o .= '<label for="pf-u">Username</label><input id="pf-u" name="log" type="text" value="' . esc_attr( $user ) . '" autocomplete="username" autocapitalize="none" required' . ( $user ? '' : ' autofocus' ) . '>';
		$o .= '<label for="pf-p">Password</label><input id="pf-p" name="pwd" type="password" autocomplete="current-password" required' . ( $user ? ' autofocus' : '' ) . '>';
		$o .= '<button type="submit" class="button button-primary">Log in</button></form>';
		$o .= '<p class="pf-login-help">Forgot your password? Ask the person who runs Panel Forge for a new link.</p>';
		self::shell( self::card( 'Log in', $o ), false );
	}

	private static function handle_login() {
		$creds = array(
			'user_login'    => isset( $_POST['log'] ) ? sanitize_user( wp_unslash( $_POST['log'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification
			'user_password' => isset( $_POST['pwd'] ) ? (string) wp_unslash( $_POST['pwd'] ) : '', // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput
			'remember'      => true,
		);
		$u = wp_signon( $creds, is_ssl() );
		if ( is_wp_error( $u ) ) {
			wp_safe_redirect( add_query_arg( array( 'pf_login' => 'failed', 'user' => rawurlencode( $creds['user_login'] ) ), self::url() ) );
			exit;
		}
		wp_safe_redirect( self::url() );
		exit;
	}

	private static function setpw_screen() {
		$login = isset( $_REQUEST['login'] ) ? sanitize_user( wp_unslash( $_REQUEST['login'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$key   = isset( $_REQUEST['key'] ) ? preg_replace( '/[^a-zA-Z0-9]/', '', wp_unslash( $_REQUEST['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput
		$u     = PF_Users::check_link( $login, $key );
		if ( is_wp_error( $u ) ) {
			wp_safe_redirect( add_query_arg( array( 'pf_login' => 'expired', 'user' => rawurlencode( $login ) ), self::url() ) );
			exit;
		}
		$error = '';
		if ( 'POST' === $_SERVER['REQUEST_METHOD'] ) {
			$p1 = isset( $_POST['pass1'] ) ? (string) wp_unslash( $_POST['pass1'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput
			$p2 = isset( $_POST['pass2'] ) ? (string) wp_unslash( $_POST['pass2'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput
			if ( strlen( $p1 ) < 8 ) {
				$error = 'Your password needs at least 8 characters.';
			} elseif ( $p1 !== $p2 ) {
				$error = 'The two passwords don\'t match.';
			} else {
				PF_Users::quiet( true );
				reset_password( $u, $p1 ); // Also uses up the link.
				PF_Users::quiet( false );
				wp_set_current_user( $u->ID );
				wp_set_auth_cookie( $u->ID, true, is_ssl() );
				wp_safe_redirect( self::url() );
				exit;
			}
		}
		$o  = '<p class="pf-login-help">Hi ' . esc_html( $u->display_name ) . '. Your username is <strong>' . esc_html( $u->user_login ) . '</strong>. Choose a password of at least 8 characters.</p>';
		$o .= $error ? '<p class="pf-login-err" role="alert">' . esc_html( $error ) . '</p>' : '';
		$o .= '<form method="post" action="' . esc_url( add_query_arg( array( 'pf' => 'setpw', 'login' => rawurlencode( $u->user_login ), 'key' => $key ), self::url() ) ) . '">';
		$o .= '<input type="text" name="username" value="' . esc_attr( $u->user_login ) . '" autocomplete="username" hidden>';
		$o .= '<label for="pf-p1">New password</label><input id="pf-p1" name="pass1" type="password" autocomplete="new-password" minlength="8" required autofocus>';
		$o .= '<label for="pf-p2">Type it again</label><input id="pf-p2" name="pass2" type="password" autocomplete="new-password" minlength="8" required>';
		$o .= '<button type="submit" class="button button-primary">Save password and open Panel Forge</button></form>';
		self::shell( self::card( 'Choose your password', $o ), false );
	}

	/** Print a minimal, theme-free HTML page. */
	private static function shell( $body, $with_app ) {
		wp_register_style( 'panel-forge', PF_URL . 'assets/studio.css', array(), PF_VERSION );
		if ( $with_app ) {
			wp_register_script( 'panel-forge', PF_URL . 'assets/studio.js', array( 'wp-api-fetch' ), PF_VERSION, true );
			wp_localize_script( 'panel-forge', 'PanelForge', array(
				'root'         => esc_url_raw( rest_url( PF_Rest::NS ) ),
				'nonce'        => wp_create_nonce( 'wp_rest' ),
				'canManage'    => PF_Users::can( 'settings' ),
				'canMembers'   => PF_Users::can( 'members' ),
				'canUpload'    => PF_Users::can( 'studio' ),
				'userId'       => get_current_user_id(),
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
		if ( ! PF_Users::can( 'studio' ) ) {
			return;
		}
		add_menu_page( 'Panel Forge', 'Panel Forge', 'read', 'panel-forge', '__return_null', 'dashicons-book-alt', 26 );
		$submenu['panel-forge'] = array( array( 'Open Panel Forge', 'read', self::url() ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		if ( isset( $_GET['page'] ) && 'panel-forge' === $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification
			wp_safe_redirect( self::url() );
			exit;
		}
	}

	public static function admin_bar( $bar ) {
		if ( PF_Users::can( 'studio' ) ) {
			$bar->add_node( array( 'id' => 'panel-forge', 'title' => 'Panel Forge', 'href' => self::url() ) );
		}
	}
}
