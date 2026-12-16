<?php
/**
 * Plugin Name: Nodo Reservas
 * Description: Agenda de horas con varios profesionales y servicios. La hora se paga en el checkout de WooCommerce y solo queda confirmada cuando el pago se aprueba.
 * Version: 2.3.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * Author: NodoPixel
 * Text Domain: nodo-reservas
 */

defined( 'ABSPATH' ) || exit;

define( 'NRES_VERSION', '2.3.0' );
define( 'NRES_FILE', __FILE__ );
define( 'NRES_DIR', plugin_dir_path( __FILE__ ) );
define( 'NRES_URL', plugin_dir_url( __FILE__ ) );

require_once NRES_DIR . 'includes/class-nres-datos.php';
require_once NRES_DIR . 'includes/class-nres-iconos.php';
require_once NRES_DIR . 'includes/class-nres-agenda.php';
require_once NRES_DIR . 'includes/class-nres-reservas.php';
require_once NRES_DIR . 'includes/class-nres-correos.php';
require_once NRES_DIR . 'includes/class-nres-woo.php';
require_once NRES_DIR . 'includes/class-nres-front.php';

// Compatibilidad declarada: pedidos HPOS y checkout por bloques.
add_action( 'before_woocommerce_init', function () {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
	}
} );

register_activation_hook( __FILE__, function () {
	// Versión anterior con otro nombre: se apaga para que no haya dos agendas tomando horas.
	foreach ( (array) get_option( 'active_plugins', array() ) as $p ) {
		if ( '/ama-reservas.php' === substr( $p, -17 ) ) {
			deactivate_plugins( $p );
		}
	}
	NRES_Datos::instalar();
	if ( ! wp_next_scheduled( 'nres_tareas' ) ) {
		wp_schedule_event( time() + 300, 'hourly', 'nres_tareas' );
	}
} );

register_deactivation_hook( __FILE__, function () {
	wp_clear_scheduled_hook( 'nres_tareas' );
} );

add_action( 'plugins_loaded', function () {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', function () {
			echo '<div class="notice notice-error"><p><strong>Nodo Reservas</strong> necesita WooCommerce activo para poder cobrar las horas.</p></div>';
		} );
		return;
	}

	if ( get_option( 'nres_db' ) !== NRES_VERSION ) {
		NRES_Datos::instalar();
	}

	NRES_Reservas::iniciar();
	NRES_Correos::iniciar();
	NRES_Woo::iniciar();
	NRES_Front::iniciar();

	if ( is_admin() ) {
		require_once NRES_DIR . 'includes/class-nres-importar.php';
		require_once NRES_DIR . 'includes/class-nres-admin.php';
		NRES_Admin::iniciar();
	}
} );
