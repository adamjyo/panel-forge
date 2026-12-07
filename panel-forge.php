<?php
/**
 * Plugin Name:       Panel Forge – AI Comic Book Creator
 * Description:       A comic studio page on your site (yoursite.com/forge): keep a comic series bible, let Claude write consistent page prompts, draw pages with Google's Nano Banana (Gemini image) models using your reference images, review and redraw pages, and assemble the issue into a PDF.
 * Version:           0.4.0
 * Update URI:        https://github.com/adamjyo/panel-forge
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            Adam
 * License:           GPL-2.0-or-later
 * Text Domain:       panel-forge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PF_VERSION', '0.4.0' );
define( 'PF_FILE', __FILE__ );
define( 'PF_DIR', plugin_dir_path( __FILE__ ) );
define( 'PF_URL', plugin_dir_url( __FILE__ ) );

require_once PF_DIR . 'includes/class-pf-settings.php';
require_once PF_DIR . 'includes/class-pf-store.php';
require_once PF_DIR . 'includes/class-pf-images.php';
require_once PF_DIR . 'includes/class-pf-claude.php';
require_once PF_DIR . 'includes/class-pf-gemini.php';
require_once PF_DIR . 'includes/class-pf-prompts.php';
require_once PF_DIR . 'includes/class-pf-pdf.php';
require_once PF_DIR . 'includes/class-pf-rest.php';
require_once PF_DIR . 'includes/class-pf-users.php';
require_once PF_DIR . 'includes/class-pf-frontend.php';
require_once PF_DIR . 'includes/class-pf-updater.php';

PF_Updater::init();
PF_Frontend::init();

add_action( 'init', array( 'PF_Store', 'register_post_types' ) );
add_action( 'rest_api_init', array( 'PF_Rest', 'register_routes' ) );

register_activation_hook( __FILE__, function () {
	PF_Store::register_post_types();
	flush_rewrite_rules();
} );
