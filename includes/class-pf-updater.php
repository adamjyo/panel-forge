<?php
/**
 * Self-updates from GitHub releases.
 *
 * Each release on github.com/adamjyo/panel-forge carries a panel-forge.zip asset (built by
 * .github/workflows/release.yml when a v* tag is pushed). WordPress learns about a newer release
 * through the normal plugin update check, and installs it automatically when "Auto-update from
 * GitHub" is on. The repository is public, so no token is
 * needed; a token in settings is still used if one is saved (for a private repository).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PF_Updater {

	const REPO      = 'adamjyo/panel-forge';
	const ASSET     = 'panel-forge.zip';
	const TRANSIENT = 'pf_github_release';

	public static function init() {
		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'inject_update' ) );
		add_filter( 'plugins_api', array( __CLASS__, 'plugin_info' ), 20, 3 );
		add_filter( 'upgrader_pre_download', array( __CLASS__, 'download' ), 10, 3 );
		add_filter( 'auto_update_plugin', array( __CLASS__, 'auto_update' ), 10, 2 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'flush' ), 10, 0 );
	}

	public static function basename() {
		return plugin_basename( PF_FILE );
	}

	private static function headers() {
		$h = array(
			'Accept'               => 'application/vnd.github+json',
			'X-GitHub-Api-Version' => '2022-11-28',
			'User-Agent'           => 'panel-forge-updater',
		);
		$token = PF_Settings::get( 'github_token' );
		if ( $token ) {
			$h['Authorization'] = 'Bearer ' . $token;
		}
		return $h;
	}

	/**
	 * Latest release info, cached for 6 hours.
	 *
	 * @return array|WP_Error version, tag, notes, url, package, published
	 */
	public static function latest( $force = false ) {
		if ( ! $force ) {
			$cached = get_site_transient( self::TRANSIENT );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		$res = wp_remote_get( 'https://api.github.com/repos/' . self::REPO . '/releases/latest', array(
			'timeout' => 15,
			'headers' => self::headers(),
		) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = wp_remote_retrieve_response_code( $res );
		$json = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== $code || ! is_array( $json ) ) {
			$msg = ( 404 === $code ) ? 'No release found on GitHub (or the repository is private and needs a token in settings).' : 'GitHub returned HTTP ' . $code . '.';
			$err = new WP_Error( 'pf_github', $msg );
			// Cache failures briefly so a bad token doesn't slow down every admin page.
			set_site_transient( self::TRANSIENT, array( 'error' => $msg ), HOUR_IN_SECONDS );
			return $err;
		}
		$package = '';
		foreach ( (array) ( isset( $json['assets'] ) ? $json['assets'] : array() ) as $a ) {
			if ( isset( $a['name'] ) && self::ASSET === $a['name'] ) {
				// The API asset URL works for private repos (with the token); the browser URL only for public ones.
				$package = PF_Settings::get( 'github_token' ) ? $a['url'] : $a['browser_download_url'];
			}
		}
		$info = array(
			'version'   => ltrim( (string) $json['tag_name'], 'vV' ),
			'tag'       => (string) $json['tag_name'],
			'notes'     => isset( $json['body'] ) ? (string) $json['body'] : '',
			'url'       => isset( $json['html_url'] ) ? $json['html_url'] : 'https://github.com/' . self::REPO,
			'package'   => $package,
			'published' => isset( $json['published_at'] ) ? $json['published_at'] : '',
		);
		set_site_transient( self::TRANSIENT, $info, 6 * HOUR_IN_SECONDS );
		return $info;
	}

	public static function flush() {
		delete_site_transient( self::TRANSIENT );
	}

	private static function item( array $info ) {
		return (object) array(
			'id'            => 'github.com/' . self::REPO,
			'slug'          => 'panel-forge',
			'plugin'        => self::basename(),
			'new_version'   => $info['version'],
			'url'           => $info['url'],
			'package'       => $info['package'],
			'icons'         => array(),
			'banners'       => array(),
			'tested'        => get_bloginfo( 'version' ),
			'requires_php'  => '7.4',
		);
	}

	public static function inject_update( $transient ) {
		if ( ! is_object( $transient ) ) {
			return $transient;
		}
		$info = self::latest();
		if ( is_wp_error( $info ) || empty( $info['version'] ) ) {
			return $transient;
		}
		$item = self::item( $info );
		if ( $info['package'] && version_compare( $info['version'], PF_VERSION, '>' ) ) {
			$transient->response[ self::basename() ] = $item;
		} else {
			// Listing it as "no update" lets WordPress show the auto-update toggle for this plugin.
			$item->new_version = PF_VERSION;
			$transient->no_update[ self::basename() ] = $item;
		}
		return $transient;
	}

	public static function plugin_info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || 'panel-forge' !== $args->slug ) {
			return $result;
		}
		$info = self::latest();
		if ( is_wp_error( $info ) || empty( $info['version'] ) ) {
			return $result;
		}
		return (object) array(
			'name'          => 'Panel Forge – AI Comic Book Creator',
			'slug'          => 'panel-forge',
			'version'       => $info['version'],
			'author'        => 'Adam',
			'homepage'      => $info['url'],
			'requires'      => '6.3',
			'requires_php'  => '7.4',
			'last_updated'  => $info['published'],
			'download_link' => $info['package'],
			'sections'      => array(
				'description' => 'Keep a comic series bible, write pages with Claude, draw them with Nano Banana, review, and build the PDF.',
				'changelog'   => '<h4>' . esc_html( $info['tag'] ) . '</h4>' . wpautop( esc_html( $info['notes'] ) ),
			),
		);
	}

	/**
	 * Private release assets need the token, and GitHub answers with a redirect to a signed
	 * storage URL that must be fetched without it. Download it ourselves in two steps.
	 */
	public static function download( $reply, $package, $upgrader ) {
		$prefix = 'https://api.github.com/repos/' . self::REPO . '/releases/assets/';
		if ( false !== $reply || 0 !== strpos( (string) $package, $prefix ) ) {
			return $reply;
		}
		$headers           = self::headers();
		$headers['Accept'] = 'application/octet-stream';
		$res = wp_remote_get( $package, array(
			'timeout'     => 30,
			'redirection' => 0,
			'headers'     => $headers,
		) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code     = wp_remote_retrieve_response_code( $res );
		$location = wp_remote_retrieve_header( $res, 'location' );
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( $code >= 300 && $code < 400 && $location ) {
			return download_url( $location, 300 );
		}
		if ( 200 === $code ) {
			$tmp = wp_tempnam( 'panel-forge.zip' );
			file_put_contents( $tmp, wp_remote_retrieve_body( $res ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			return $tmp;
		}
		return new WP_Error( 'pf_github_download', 'Could not download the update from GitHub (HTTP ' . $code . '). Try again later, or install the zip from the GitHub release by hand.' );
	}

	public static function auto_update( $update, $item ) {
		if ( isset( $item->plugin ) && self::basename() === $item->plugin && PF_Settings::get( 'auto_update' ) ) {
			return true;
		}
		return $update;
	}

	/**
	 * Installed vs latest version, from the cached release info (or a fresh check when $force).
	 */
	public static function status( $force = false ) {
		$info = self::latest( $force );
		$out  = array(
			'installed' => PF_VERSION,
			'checked'   => true,
		);
		if ( is_wp_error( $info ) || ! empty( $info['error'] ) ) {
			$out['error'] = is_wp_error( $info ) ? $info->get_error_message() : $info['error'];
			return $out;
		}
		return $out + array(
			'latest'    => $info['version'],
			'available' => version_compare( $info['version'], PF_VERSION, '>' ),
			'has_zip'   => (bool) $info['package'],
			'url'       => $info['url'],
			'published' => $info['published'],
			'notes'     => $info['notes'],
		);
	}

	/** Force a fresh check; used by the settings screen. */
	public static function check_now() {
		self::flush();
		$out = self::status( true );
		delete_site_transient( 'update_plugins' );
		if ( ! function_exists( 'wp_update_plugins' ) ) {
			require_once ABSPATH . WPINC . '/update.php';
		}
		wp_update_plugins();
		return $out;
	}

	/**
	 * Install the latest release now, from the studio's Update now button. Uses WordPress's own
	 * plugin upgrader (the same path as Dashboard -> Updates), and leaves the plugin active.
	 */
	public static function install_now() {
		$status = self::check_now();
		if ( ! empty( $status['error'] ) ) {
			return new WP_Error( 'pf_update', $status['error'] );
		}
		if ( empty( $status['available'] ) ) {
			return new WP_Error( 'pf_update', 'You already have the latest version (' . PF_VERSION . ').' );
		}
		if ( empty( $status['has_zip'] ) ) {
			return new WP_Error( 'pf_update', 'Version ' . $status['latest'] . ' has no panel-forge.zip yet. The build may still be running; try again in a few minutes.' );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		if ( ! WP_Filesystem() ) {
			return new WP_Error( 'pf_update', 'WordPress cannot write to the plugins folder on this server without FTP details. Use Dashboard -> Updates instead.' );
		}
		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = new Plugin_Upgrader( $skin );
		// bulk_upgrade keeps the plugin active, unlike the single-plugin upgrade().
		$result = $upgrader->bulk_upgrade( array( self::basename() ) );
		$one    = is_array( $result ) && isset( $result[ self::basename() ] ) ? $result[ self::basename() ] : $result;
		if ( is_wp_error( $one ) ) {
			return $one;
		}
		if ( $skin->get_errors()->has_errors() ) {
			return new WP_Error( 'pf_update', $skin->get_error_messages() );
		}
		if ( ! $one ) {
			return new WP_Error( 'pf_update', 'The update did not install. Try Dashboard -> Updates.' );
		}
		return array(
			'installed' => $status['latest'],
			'previous'  => PF_VERSION,
			'updated'   => true,
		);
	}
}
