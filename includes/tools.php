<?php
/**
 * Herramientas de administración (sustituye a tools/admin-rss-cache.php, que cargaba wp-load.php
 * con una ruta rota y borraba la caché con un simple GET, sin nonce).
 *
 * Caché de feeds RSS fallidos (transient `failed_rss_feeds`): se ve y se limpia desde
 * Ajustes → TIC Negocios IA → Herramientas.
 */

defined( 'ABSPATH' ) || exit;

/** Feeds marcados como fallidos: [ ['url' => …, 'hasta' => timestamp], … ] */
function ticn_ia_rss_feeds_fallidos() {
	$feeds = get_transient( 'failed_rss_feeds' );
	$out   = array();
	foreach ( is_array( $feeds ) ? $feeds : array() as $url => $expiry ) {
		$out[] = array( 'url' => (string) $url, 'hasta' => (int) $expiry );
	}
	return $out;
}

/** Limpia la caché (POST + nonce + manage_options). */
add_action( 'admin_post_ticn_ia_limpiar_rss', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Acceso denegado', '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'ticn_ia_limpiar_rss' );
	delete_transient( 'failed_rss_feeds' );
	wp_safe_redirect( add_query_arg( array( 'page' => 'ticnegocios-ia', 'ticn_ia_rss' => 'limpio' ), admin_url( 'options-general.php' ) ) );
	exit;
} );

/** Bloque "Herramientas" al final de la página de ajustes. */
function ticn_ia_render_herramientas() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$feeds = ticn_ia_rss_feeds_fallidos();
	?>
	<h2>Herramientas</h2>
	<h3>Caché de feeds RSS fallidos</h3>
	<?php if ( isset( $_GET['ticn_ia_rss'] ) ) : ?>
		<div class="notice notice-success inline"><p>Caché de feeds fallidos limpiada.</p></div>
	<?php endif; ?>
	<p>Los feeds que fallan se dejan de consultar durante un tiempo. Limpia la caché para volver a intentarlo ya.</p>
	<?php if ( ! $feeds ) : ?>
		<p><em>No hay feeds marcados como fallidos.</em></p>
	<?php else : ?>
		<table class="widefat striped" style="max-width:900px">
			<thead><tr><th>Feed</th><th>Bloqueado hasta</th></tr></thead>
			<tbody>
			<?php foreach ( $feeds as $f ) : ?>
				<tr>
					<td><?php echo esc_html( $f['url'] ); ?></td>
					<td><?php echo esc_html( wp_date( 'Y-m-d H:i', $f['hasta'] ) . ' (' . human_time_diff( time(), $f['hasta'] ) . ')' ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:12px">
		<input type="hidden" name="action" value="ticn_ia_limpiar_rss">
		<?php wp_nonce_field( 'ticn_ia_limpiar_rss' ); ?>
		<?php submit_button( 'Limpiar caché de feeds fallidos', 'secondary', 'submit', false ); ?>
	</form>
	<?php
}
