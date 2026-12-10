<?php
/**
 * Ciclo de vida del plugin: activación y desactivación.
 * La desinstalación (borrado de opciones y, si se pide, de tablas) está en uninstall.php.
 */

defined( 'ABSPATH' ) || exit;

/** Hooks de cron que programa el plugin (los de ajustes y los puntuales del módulo 5). */
function ticn_ia_hooks_cron_del_plugin() {
	$hooks = array( 'mod5_llenar_relacionados', 'ia_revisar_inactividad_diaria' );
	foreach ( ticn_ia_crons() as $def ) {
		$hooks[] = $def['hook'];
	}
	return array_unique( $hooks );
}

/** Ejecuta $callback en cada sitio de la red (o solo en el actual si no es activación de red). */
function ticn_ia_en_cada_sitio( $network_wide, callable $callback ) {
	if ( is_multisite() && $network_wide ) {
		foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $blog_id ) {
			switch_to_blog( $blog_id );
			$callback();
			restore_current_blog();
		}
		return;
	}
	$callback();
}

/** Activación: crea las tablas y programa las tareas según los ajustes de cada sitio. */
function ticn_ia_activar( $network_wide = false ) {
	ticn_ia_en_cada_sitio( $network_wide, function () {
		// Fuerza que init vuelva a crear/actualizar las tablas y a programar los crons.
		delete_option( 'ticn_ia_jobs_db_version' );
		delete_option( 'ticn_ia_embeddings_db_version' );
		delete_option( 'ticn_ia_cron_firmas' );
		if ( class_exists( 'BackgroundJobQueue' ) ) {
			BackgroundJobQueue::create_table();
		}
		if ( function_exists( 'crear_tabla_embeddings_mysql' ) ) {
			crear_tabla_embeddings_mysql();
		}
	} );
}

/** Desactivación: quita todas las tareas programadas (antes seguían en WP-Cron sin nadie que las atendiera). */
function ticn_ia_desactivar( $network_wide = false ) {
	ticn_ia_en_cada_sitio( $network_wide, function () {
		foreach ( ticn_ia_hooks_cron_del_plugin() as $hook ) {
			wp_unschedule_hook( $hook );
		}
		delete_option( 'ticn_ia_cron_firmas' );
	} );
}

