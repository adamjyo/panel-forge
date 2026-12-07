<?php
/**
 * Admin menu and the single-page studio app.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PF_Admin {

	public static function menu() {
		add_menu_page( 'Panel Forge', 'Panel Forge', 'edit_posts', 'panel-forge', array( __CLASS__, 'render' ), 'dashicons-book-alt', 26 );
		add_submenu_page( 'panel-forge', 'Studio', 'Studio', 'edit_posts', 'panel-forge', array( __CLASS__, 'render' ) );
		add_submenu_page( 'panel-forge', 'Panel Forge settings', 'Settings', 'manage_options', 'panel-forge-settings', array( __CLASS__, 'render' ) );
	}

	public static function enqueue( $hook ) {
		if ( false === strpos( (string) $hook, 'panel-forge' ) ) {
			return;
		}
		wp_enqueue_media();
		wp_enqueue_style( 'panel-forge', PF_URL . 'assets/studio.css', array(), PF_VERSION );
		wp_enqueue_script( 'panel-forge', PF_URL . 'assets/studio.js', array( 'wp-api-fetch' ), PF_VERSION, true );
		wp_localize_script( 'panel-forge', 'PanelForge', array(
			'root'         => esc_url_raw( rest_url( PF_Rest::NS ) ),
			'nonce'        => wp_create_nonce( 'wp_rest' ),
			'screen'       => ( false !== strpos( (string) $hook, 'settings' ) ) ? 'settings' : 'studio',
			'canManage'    => current_user_can( 'manage_options' ),
			'version'      => PF_VERSION,
			'settingsUrl'  => admin_url( 'admin.php?page=panel-forge-settings' ),
			'aspectRatios' => PF_Settings::aspect_ratios(),
		) );
	}

	public static function render() {
		echo '<div class="wrap pf-wrap"><div id="pf-app"><p>Loading Panel Forge…</p></div></div>';
	}
}
