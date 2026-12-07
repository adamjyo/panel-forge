<?php
/**
 * Forge users, modelled on the SongPress members tool.
 *
 * Forge has its own classes, separate from WordPress roles (user meta pf_class). WordPress
 * administrators are always Owners. Nobody is emailed: a Manager creates the login
 * (firstname.lastname), then either sets a password or makes a set-password link, and copies an
 * invitation to send however they like. New people get the WordPress role "subscriber", so they
 * can do nothing in wp-admin.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PF_Users {

	const META = 'pf_class';

	/** class => array( label, description, permissions ) */
	public static function classes() {
		return array(
			'owner'   => array( 'Owner', 'Everything, including Settings and API keys. WordPress administrators are always Owners.', array( 'studio', 'members', 'settings' ) ),
			'manager' => array( 'Manager', 'Everything in the studio, plus adding people, passwords and links.', array( 'studio', 'members' ) ),
			'creator' => array( 'Creator', 'Everything in the studio: bibles, scripts, drawing, review and PDFs.', array( 'studio' ) ),
		);
	}

	/** Classes a Manager can hand out (Owner comes only from being a WordPress administrator). */
	public static function assignable() {
		$c = self::classes();
		unset( $c['owner'] );
		return $c;
	}

	public static function is_wp_admin( $user_id ) {
		return user_can( $user_id, 'manage_options' );
	}

	public static function class_of( $user_id = 0 ) {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		if ( ! $user_id ) {
			return '';
		}
		if ( self::is_wp_admin( $user_id ) ) {
			return 'owner';
		}
		$c = (string) get_user_meta( $user_id, self::META, true );
		return isset( self::assignable()[ $c ] ) ? $c : '';
	}

	public static function can( $perm, $user_id = 0 ) {
		$class = self::class_of( $user_id );
		if ( '' === $class ) {
			return false;
		}
		return in_array( $perm, self::classes()[ $class ][2], true );
	}

	/** Never let WordPress email anyone while Forge creates or changes a login. */
	public static function quiet( $on ) {
		foreach ( array( 'wp_send_new_user_notification_to_user', 'wp_send_new_user_notification_to_admin', 'send_password_change_email', 'send_email_change_email' ) as $f ) {
			if ( $on ) {
				add_filter( $f, '__return_false', 99 );
			} else {
				remove_filter( $f, '__return_false', 99 );
			}
		}
		if ( $on ) {
			remove_action( 'after_password_reset', 'wp_password_change_notification' );
		} else {
			add_action( 'after_password_reset', 'wp_password_change_notification' );
		}
	}

	public static function make_login( $first, $last ) {
		$login = strtolower( trim( $first ) . ( '' !== trim( $last ) ? '.' . trim( $last ) : '' ) );
		$login = preg_replace( '/\s+/', '', sanitize_user( $login, true ) );
		return (string) $login;
	}

	public static function row( WP_User $u ) {
		return array(
			'id'       => $u->ID,
			'login'    => $u->user_login,
			'name'     => $u->display_name,
			'class'    => self::class_of( $u->ID ),
			'wp_admin' => self::is_wp_admin( $u->ID ),
			'me'       => get_current_user_id() === $u->ID,
			'last'     => (string) get_user_meta( $u->ID, 'pf_last_seen', true ),
		);
	}

	/** Everyone with Forge access: WordPress administrators and anyone given a class. */
	public static function list_rows() {
		$ids = get_users( array(
			'fields'     => 'ID',
			'meta_query' => array( array( 'key' => self::META, 'compare' => 'EXISTS' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery
		) );
		$ids = array_merge( $ids, get_users( array( 'role' => 'administrator', 'fields' => 'ID' ) ) );
		$rows = array();
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			$u = get_userdata( $id );
			if ( $u && '' !== self::class_of( $id ) ) {
				$rows[] = self::row( $u );
			}
		}
		usort( $rows, function ( $a, $b ) {
			return strcasecmp( $a['name'], $b['name'] );
		} );
		return $rows;
	}

	/** Address of the Forge login screen with the username filled in. */
	public static function login_link( $login ) {
		return add_query_arg( 'user', rawurlencode( $login ), PF_Frontend::url() );
	}

	/** One-time link where the person chooses their own password. Valid 7 days. */
	public static function setpw_link( WP_User $u ) {
		$key = get_password_reset_key( $u );
		if ( is_wp_error( $key ) ) {
			return $key;
		}
		return add_query_arg( array(
			'pf'    => 'setpw',
			'login' => rawurlencode( $u->user_login ),
			'key'   => $key,
		), PF_Frontend::url() );
	}

	public static function link_days() {
		return 7;
	}

	public static function invitation( WP_User $u, $password = '', $link = '' ) {
		$site = get_bloginfo( 'name' );
		if ( $link ) {
			return "You're invited to Panel Forge" . ( $site ? ' on ' . $site : '' ) . ".\nChoose your password here (link works once, for " . self::link_days() . " days):\n" . $link . "\nUsername: " . $u->user_login . "\nAfter that, log in at: " . PF_Frontend::url();
		}
		return "You're invited to Panel Forge" . ( $site ? ' on ' . $site : '' ) . ".\nOpen: " . self::login_link( $u->user_login ) . "\nUsername: " . $u->user_login . "\nPassword: " . $password;
	}

	/* ---------------- REST ---------------- */

	public static function rest_list() {
		$classes = array();
		foreach ( self::classes() as $k => $c ) {
			$classes[] = array( 'key' => $k, 'label' => $c[0], 'about' => $c[1], 'assignable' => 'owner' !== $k );
		}
		return rest_ensure_response( array( 'users' => self::list_rows(), 'classes' => $classes ) );
	}

	/**
	 * Create a login (or give an existing WordPress account Forge access).
	 * mode "password": set the given password, or make one when blank. mode "link": set-password link.
	 */
	public static function rest_create( WP_REST_Request $r ) {
		$first = sanitize_text_field( (string) $r->get_param( 'first' ) );
		$last  = sanitize_text_field( (string) $r->get_param( 'last' ) );
		$class = sanitize_key( (string) $r->get_param( 'class' ) );
		$mode  = 'link' === $r->get_param( 'mode' ) ? 'link' : 'password';
		$pass  = (string) $r->get_param( 'password' );
		if ( '' === $first ) {
			return new WP_Error( 'pf_bad', 'Enter a first name.', array( 'status' => 400 ) );
		}
		if ( ! isset( self::assignable()[ $class ] ) ) {
			return new WP_Error( 'pf_bad', 'Choose a class.', array( 'status' => 400 ) );
		}
		if ( 'password' === $mode && '' !== $pass && strlen( $pass ) < 8 ) {
			return new WP_Error( 'pf_bad', 'A password needs at least 8 characters.', array( 'status' => 400 ) );
		}
		$login = self::make_login( $first, $last );
		if ( '' === $login ) {
			return new WP_Error( 'pf_bad', 'That name cannot be turned into a username.', array( 'status' => 400 ) );
		}

		$existing = get_user_by( 'login', $login );
		if ( $existing ) {
			if ( self::is_wp_admin( $existing->ID ) ) {
				return new WP_Error( 'pf_bad', $login . ' is a WordPress administrator and already has full access.', array( 'status' => 400 ) );
			}
			if ( '' !== self::class_of( $existing->ID ) ) {
				return new WP_Error( 'pf_bad', $login . ' already has Forge access. Use the list below to change it.', array( 'status' => 400 ) );
			}
			// An account from elsewhere on the site (e.g. SongPress) gets Forge access and keeps its password,
			// unless a new password or link was asked for explicitly.
			update_user_meta( $existing->ID, self::META, $class );
			$out = array( 'user' => self::row( $existing ), 'existing' => true, 'invitation' => '' );
			if ( 'link' === $mode ) {
				$link = self::setpw_link( $existing );
				if ( ! is_wp_error( $link ) ) {
					$out['invitation'] = self::invitation( $existing, '', $link );
				}
			} elseif ( '' !== $pass ) {
				self::quiet( true );
				wp_set_password( $pass, $existing->ID );
				self::quiet( false );
				$out['invitation'] = self::invitation( $existing, $pass );
			} else {
				$out['invitation'] = "You're invited to Panel Forge.\nOpen: " . self::login_link( $existing->user_login ) . "\nUsername: " . $existing->user_login . "\nUse the same password you already have on this site.";
			}
			return rest_ensure_response( $out );
		}

		if ( 'link' === $mode || '' === $pass ) {
			$pass_to_set = wp_generate_password( 24, true, true );
		} else {
			$pass_to_set = $pass;
		}
		if ( 'password' === $mode && '' === $pass ) {
			$pass_to_set = wp_generate_password( 12, false );
		}
		self::quiet( true );
		$uid = wp_insert_user( array(
			'user_login'   => $login,
			'user_pass'    => $pass_to_set,
			'display_name' => trim( $first . ' ' . $last ),
			'first_name'   => $first,
			'last_name'    => $last,
			'role'         => 'subscriber',
		) );
		self::quiet( false );
		if ( is_wp_error( $uid ) ) {
			return new WP_Error( 'pf_bad', $uid->get_error_message(), array( 'status' => 400 ) );
		}
		update_user_meta( $uid, self::META, $class );
		$u = get_userdata( $uid );
		if ( 'link' === $mode ) {
			$link = self::setpw_link( $u );
			if ( is_wp_error( $link ) ) {
				return $link;
			}
			$inv = self::invitation( $u, '', $link );
		} else {
			$inv = self::invitation( $u, $pass_to_set );
		}
		return rest_ensure_response( array( 'user' => self::row( $u ), 'existing' => false, 'invitation' => $inv ) );
	}

	private static function target( WP_REST_Request $r ) {
		$u = get_userdata( (int) $r['id'] );
		if ( ! $u || '' === self::class_of( $u->ID ) ) {
			return new WP_Error( 'pf_not_found', 'That person has no Forge access.', array( 'status' => 404 ) );
		}
		return $u;
	}

	/** Change class ('' removes Forge access). Owners (WordPress administrators) can't be changed here. */
	public static function rest_update( WP_REST_Request $r ) {
		$u = self::target( $r );
		if ( is_wp_error( $u ) ) {
			return $u;
		}
		if ( self::is_wp_admin( $u->ID ) ) {
			return new WP_Error( 'pf_bad', 'WordPress administrators are always Owners.', array( 'status' => 400 ) );
		}
		$class = sanitize_key( (string) $r->get_param( 'class' ) );
		if ( '' === $class ) {
			delete_user_meta( $u->ID, self::META );
			return rest_ensure_response( array( 'removed' => true ) );
		}
		if ( ! isset( self::assignable()[ $class ] ) ) {
			return new WP_Error( 'pf_bad', 'Unknown class.', array( 'status' => 400 ) );
		}
		update_user_meta( $u->ID, self::META, $class );
		return rest_ensure_response( array( 'user' => self::row( $u ) ) );
	}

	/** Set a new password (blank makes one) and return the invitation to copy. */
	public static function rest_password( WP_REST_Request $r ) {
		$u = self::target( $r );
		if ( is_wp_error( $u ) ) {
			return $u;
		}
		if ( self::is_wp_admin( $u->ID ) && get_current_user_id() !== $u->ID && ! self::can( 'settings' ) ) {
			return new WP_Error( 'pf_bad', 'Only an Owner can change an Owner\'s password.', array( 'status' => 403 ) );
		}
		$pass = (string) $r->get_param( 'password' );
		if ( '' === $pass ) {
			$pass = wp_generate_password( 12, false );
		} elseif ( strlen( $pass ) < 8 ) {
			return new WP_Error( 'pf_bad', 'A password needs at least 8 characters.', array( 'status' => 400 ) );
		}
		self::quiet( true );
		wp_set_password( $pass, $u->ID );
		self::quiet( false );
		if ( get_current_user_id() === $u->ID ) {
			// wp_set_password logs the person out everywhere; keep the Manager signed in here.
			wp_set_auth_cookie( $u->ID, true );
		}
		return rest_ensure_response( array( 'invitation' => self::invitation( $u, $pass ) ) );
	}

	/** Make a set-password link and return the invitation to copy. */
	public static function rest_link( WP_REST_Request $r ) {
		$u = self::target( $r );
		if ( is_wp_error( $u ) ) {
			return $u;
		}
		if ( self::is_wp_admin( $u->ID ) && ! self::can( 'settings' ) ) {
			return new WP_Error( 'pf_bad', 'Only an Owner can make a link for an Owner.', array( 'status' => 403 ) );
		}
		$link = self::setpw_link( $u );
		if ( is_wp_error( $link ) ) {
			return $link;
		}
		return rest_ensure_response( array( 'invitation' => self::invitation( $u, '', $link ) ) );
	}

	/* ---------------- Set-password screen ---------------- */

	/** Our set-password links last 7 days. Applied only while Forge checks its own links. */
	public static function link_expiration() {
		return self::link_days() * DAY_IN_SECONDS;
	}

	/** @return WP_User|WP_Error */
	public static function check_link( $login, $key ) {
		add_filter( 'password_reset_expiration', array( __CLASS__, 'link_expiration' ) );
		$u = check_password_reset_key( $key, $login );
		remove_filter( 'password_reset_expiration', array( __CLASS__, 'link_expiration' ) );
		return $u;
	}
}
