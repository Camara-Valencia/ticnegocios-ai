<?php
/**
 * Pantalla de confirmación de las plantillas IA.
 *
 * Las plantillas "Partner Full v5" y "Testing Migration" ejecutan procesos con IA
 * (llamadas a OpenAI, escritura de posts y medios) al cargarse. Para que una simple
 * visita, un rastreador o un enlace no las disparen, solo se ejecutan tras un POST
 * con nonce desde esta pantalla, y solo para administradores.
 *
 * Variables globales: $GLOBALS['ticn_ia_plantilla'] (fichero) y $GLOBALS['ticn_ia_plantilla_nombre'].
 */

defined( 'ABSPATH' ) || exit;

if ( ! current_user_can( 'manage_options' ) ) {
	wp_die( esc_html__( 'No tienes permisos para ver esta página.', 'ticnegocios-ia' ), '', array( 'response' => 403 ) );
}

nocache_headers();
get_header();
?>
<main style="max-width:640px;margin:60px auto;padding:0 16px;font-family:system-ui,sans-serif;">
	<h1><?php echo esc_html( $GLOBALS['ticn_ia_plantilla_nombre'] ?? '' ); ?></h1>
	<p>
		<?php esc_html_e( 'Esta página ejecuta un proceso con IA: hace llamadas a OpenAI (consume tokens) y puede crear o modificar contenidos y medios.', 'ticnegocios-ia' ); ?>
	</p>
	<p><?php esc_html_e( '¿Quieres ejecutarlo ahora?', 'ticnegocios-ia' ); ?></p>
	<form method="post" action="">
		<?php wp_nonce_field( 'ticn_ia_ejecutar_' . ( $GLOBALS['ticn_ia_plantilla'] ?? '' ), 'ticn_ia_nonce' ); ?>
		<input type="hidden" name="ticn_ia_ejecutar" value="1">
		<button type="submit" class="button button-primary"><?php esc_html_e( 'Ejecutar proceso', 'ticnegocios-ia' ); ?></button>
	</form>
</main>
<?php
get_footer();
