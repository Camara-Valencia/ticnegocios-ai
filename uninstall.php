<?php
/**
 * Desinstalación del plugin TIC Negocios IA (Plugins → Borrar).
 *
 * Borra siempre: ajustes del plugin, firmas de cron, versiones de tablas, configuración del módulo 3,
 * límites de intentos y tareas programadas.
 *
 * NO borra por defecto los datos de trabajo: tablas `background_jobs` y `tic_embeddings`.
 * Para borrarlas también, añade a wp-config.php antes de desinstalar:
 *     define( 'TICN_IA_UNINSTALL_DROP_TABLES', true );
 *
 * Nunca borra contenidos (landings, informes, logs, propuestas…): los CPT y sus campos son del tema.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

function ticn_ia_uninstall_sitio() {
	global $wpdb;

	foreach ( array( 'ticn_ia_settings', 'ticn_ia_cron_firmas', 'ticn_ia_jobs_db_version', 'ticn_ia_embeddings_db_version', 'mod3_config' ) as $opcion ) {
		delete_option( $opcion );
	}

	// Transients del plugin (límites de intentos, purga de jobs).
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_ticn\\_ia\\_%' OR option_name LIKE '\\_transient\\_timeout\\_ticn\\_ia\\_%'" );

	foreach ( array( 'ejecutar_auditoria_diaria_hook', 'cron_revisar_inactividad_diaria', 'cron_procesar_jobs_background', 'cron_resetear_tokens_diarios', 'mod5_llenar_relacionados', 'ia_revisar_inactividad_diaria' ) as $hook ) {
		wp_unschedule_hook( $hook );
	}

	if ( defined( 'TICN_IA_UNINSTALL_DROP_TABLES' ) && TICN_IA_UNINSTALL_DROP_TABLES ) {
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}background_jobs" );
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}tic_embeddings" );
	}
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $blog_id ) {
		switch_to_blog( $blog_id );
		ticn_ia_uninstall_sitio();
		restore_current_blog();
	}
} else {
	ticn_ia_uninstall_sitio();
}
