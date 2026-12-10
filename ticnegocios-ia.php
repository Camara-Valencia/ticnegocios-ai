<?php
/**
 * Plugin Name:       TIC Negocios IA
 * Description:       Funcionalidades de IA de TIC Negocios desacopladas del tema: backoffice REST (custom/v1, audit/v1), tendencias (mód. 3), informes de madurez (mód. 4), embeddings (mód. 5), generador de contenido (mód. 6) y plantillas de página con IA.
 * Version:           1.0.0
 * Author:            Helphumans
 * Requires PHP:      8.0
 * Text Domain:       ticnegocios-ia
 *
 * Código movido tal cual desde el tema "ticnegocios" (api/ y functions.php).
 * Depende de ACF Pro y del tema ticnegocios (plantillas de landing, CPT y campos de acf-json).
 */

defined( 'ABSPATH' ) || exit;

define( 'TICN_IA_VERSION', '1.0.0' );
define( 'TICN_IA_DIR', plugin_dir_path( __FILE__ ) );
define( 'TICN_IA_URL', plugin_dir_url( __FILE__ ) );

// Ajustes (Ajustes → TIC Negocios IA): módulos, tareas programadas y parámetros.
require TICN_IA_DIR . 'includes/settings.php';
require TICN_IA_DIR . 'includes/security.php';
require TICN_IA_DIR . 'includes/lifecycle.php';
require TICN_IA_DIR . 'includes/tools.php';

register_activation_hook( __FILE__, 'ticn_ia_activar' );
register_deactivation_hook( __FILE__, 'ticn_ia_desactivar' );

/**
 * Núcleo y módulos. Se cargan en plugins_loaded para poder comprobar antes que ACF está activo
 * (el código hace cientos de llamadas a get_field/update_field: sin ACF sería un error fatal).
 * Si plugins_loaded ya pasó (p. ej. durante la activación), se cargan en el momento.
 */
function ticn_ia_cargar() {
	static $cargado = false;
	if ( $cargado ) {
		return;
	}
	$cargado = true;

	if ( ! function_exists( 'get_field' ) || ! function_exists( 'update_field' ) ) {
		add_action( 'admin_notices', 'ticn_ia_aviso_sin_acf' );
		add_action( 'network_admin_notices', 'ticn_ia_aviso_sin_acf' );
		return;
	}

	// Tema antiguo (rama main) que aún trae api/: cargaría las mismas funciones y daría
	// "Cannot redeclare" (error fatal, web caída). En ese caso el plugin no carga su código.
	if ( ticn_ia_tema_con_api_antigua() ) {
		add_action( 'admin_notices', 'ticn_ia_aviso_tema_antiguo' );
		add_action( 'network_admin_notices', 'ticn_ia_aviso_tema_antiguo' );
		return;
	}

	// Núcleo: siempre activo (los módulos dependen de él).
	require TICN_IA_DIR . 'includes/endpoints.php';
	require TICN_IA_DIR . 'includes/functions.php';
	require TICN_IA_DIR . 'includes/analisis-taxonomias.php';

	// Módulos opcionales. Las rutas REST de un módulo desactivado se retiran en settings.php.
	if ( ticn_ia_modulo_activo( 'tendencias' ) ) {
		require TICN_IA_DIR . 'includes/module3_tendencias.php';
	}
	if ( ticn_ia_modulo_activo( 'informes' ) ) {
		require TICN_IA_DIR . 'includes/module4_informes.php';
	}
	if ( ticn_ia_modulo_activo( 'embeddings' ) ) {
		require TICN_IA_DIR . 'includes/module5_embeddings_db.php';
	}
	if ( ticn_ia_modulo_activo( 'generador' ) ) {
		require TICN_IA_DIR . 'includes/module6_generador.php';
	}
}

/** ¿El tema activo (o su padre) todavía incluye el código de IA en api/? */
function ticn_ia_tema_con_api_antigua() {
	foreach ( array_unique( array( get_template_directory(), get_stylesheet_directory() ) ) as $dir ) {
		if ( file_exists( $dir . '/api/functions.php' ) || file_exists( $dir . '/api/endpoints.php' ) ) {
			return true;
		}
	}
	return false;
}

function ticn_ia_aviso_tema_antiguo() {
	if ( current_user_can( 'activate_plugins' ) ) {
		echo '<div class="notice notice-error"><p><strong>TIC Negocios IA</strong>: el tema activo todavía incluye el código de IA en <code>api/</code>. Para evitar funciones duplicadas, el plugin no se ha cargado. Despliega el tema sin <code>api/</code> (rama <code>dev</code>) y el plugin se activará solo.</p></div>';
	}
}

function ticn_ia_aviso_sin_acf() {
	if ( current_user_can( 'activate_plugins' ) ) {
		echo '<div class="notice notice-error"><p><strong>TIC Negocios IA</strong>: necesita Advanced Custom Fields PRO activo. Las funciones de IA (rutas REST, tareas programadas y módulos) están desactivadas hasta que lo actives.</p></div>';
	}
}

if ( did_action( 'plugins_loaded' ) ) {
	ticn_ia_cargar();
} else {
	add_action( 'plugins_loaded', 'ticn_ia_cargar', 5 );
}

/**
 * Plantillas de página servidas desde el plugin.
 * Se mantienen las mismas claves de fichero que tenían en el tema, así las páginas
 * que ya las tenían asignadas (_wp_page_template) siguen funcionando sin tocarlas.
 */
function ticn_ia_page_templates() {
	if ( ! ticn_ia_modulo_activo( 'plantillas' ) || ! function_exists( 'get_field' ) ) {
		return array();
	}
	return array(
		'page-partner-full.php'      => 'Partner Full v5',
		'page-testing-migration.php' => 'Testing Migration',
	);
}

add_filter( 'theme_page_templates', function ( $templates ) {
	return array_merge( $templates, ticn_ia_page_templates() );
} );

add_filter( 'template_include', function ( $template ) {
	if ( ! is_page() ) {
		return $template;
	}

	$templates = ticn_ia_page_templates();
	$assigned  = get_page_template_slug( get_queried_object_id() );

	// Asignada por "Template Name" o, como antes en el tema, por slug (page-{slug}.php).
	$file = isset( $templates[ $assigned ] ) ? $assigned : '';
	if ( ! $file ) {
		$by_slug = 'page-' . get_post_field( 'post_name', get_queried_object_id() ) . '.php';
		if ( isset( $templates[ $by_slug ] ) ) {
			$file = $by_slug;
		}
	}

	if ( ! $file || ! file_exists( TICN_IA_DIR . 'templates/' . $file ) ) {
		return $template;
	}

	// Solo administradores: para el resto la página no existe.
	if ( ! current_user_can( 'manage_options' ) ) {
		return ticn_ia_template_404();
	}

	// El proceso solo se ejecuta tras confirmar (POST + nonce); una visita normal ve la confirmación.
	if ( ! ticn_ia_plantilla_confirmada( $file ) ) {
		$GLOBALS['ticn_ia_plantilla']        = $file;
		$GLOBALS['ticn_ia_plantilla_nombre'] = $templates[ $file ];
		return TICN_IA_DIR . 'templates/confirmar-ejecucion.php';
	}

	return TICN_IA_DIR . 'templates/' . $file;
}, 20 );

/** ¿La petición actual confirma la ejecución de la plantilla $file? */
function ticn_ia_plantilla_confirmada( $file ) {
	return 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' )
		&& ! empty( $_POST['ticn_ia_ejecutar'] )
		&& isset( $_POST['ticn_ia_nonce'] )
		&& wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['ticn_ia_nonce'] ) ), 'ticn_ia_ejecutar_' . $file );
}

/** Sirve el 404 del tema. */
function ticn_ia_template_404() {
	global $wp_query;
	$wp_query->set_404();
	status_header( 404 );
	nocache_headers();
	$t = get_404_template();
	return $t ? $t : get_index_template();
}
