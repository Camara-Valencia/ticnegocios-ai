<?php
/**
 * Endurecimiento de seguridad del plugin (críticos y altos de la revisión 2026-12-03).
 *
 * - Contexto de job: `_job_user_id` solo se respeta dentro de un job en segundo plano.
 * - Enlaces de autologin: solo para el usuario actual, el dueño del job o si lo pide un admin.
 * - Redacción de tokens (reset de contraseña y autologin) en logs y respuestas.
 * - Jobs visibles solo para su dueño (o administradores).
 * - Lista cerrada de opciones que puede escribir guardar-configuraciones.
 * - Adjuntos privados del módulo 4 (informes y anotaciones).
 * - Plantillas IA: solo administradores y con confirmación (nonce + POST).
 */

defined( 'ABSPATH' ) || exit;

/* -------------------------------------------------------------------------
 * Usuarios y contexto de job
 * ---------------------------------------------------------------------- */

/** ¿Se está ejecutando un job en segundo plano (procesar_job_background)? */
function ticn_ia_en_job() {
	return isset( $GLOBALS['ticn_ia_usuario_contexto'] );
}

/**
 * Usuario del job a partir de los parámetros internos.
 * `_job_user_id` solo lo ponen los propios jobs; si llega desde una petición REST externa
 * se ignora (antes permitía suplantar a cualquier usuario, incluido el administrador).
 *
 * @return int|null ID del dueño del job, o null fuera de un job.
 */
function ticn_ia_job_user_id_param( $params ) {
	if ( ! is_array( $params ) || ! isset( $params['_job_user_id'] ) || ! ticn_ia_en_job() ) {
		return null;
	}
	return (int) $GLOBALS['ticn_ia_usuario_contexto'];
}

/** ¿Es administrador (rol) el usuario actual? */
function ticn_ia_current_user_es_admin() {
	return ticn_ia_usuario_es_admin( get_current_user_id() );
}

/**
 * ¿Se puede crear un enlace de autologin para $user_id?
 * Solo para uno mismo, para el dueño del job en curso, o si lo pide un administrador.
 */
function ticn_ia_puede_crear_autologin( $user_id ) {
	$user_id = (int) $user_id;
	if ( $user_id <= 0 ) {
		return false;
	}
	if ( $user_id === get_current_user_id() ) {
		return true;
	}
	if ( ticn_ia_en_job() && $user_id === (int) $GLOBALS['ticn_ia_usuario_contexto'] ) {
		return true;
	}
	return ticn_ia_current_user_es_admin();
}

/* -------------------------------------------------------------------------
 * Redacción de secretos
 * ---------------------------------------------------------------------- */

/** Quita de una URL los parámetros que son credenciales (token de reset, autologin). */
function ticn_ia_redactar_url( $url ) {
	if ( ! is_string( $url ) || '' === $url ) {
		return $url;
	}
	if ( ! preg_match( '/[?&](token|ejecutar_login|autologin_go)=/i', $url ) ) {
		return $url;
	}
	return remove_query_arg( array( 'token', 'ejecutar_login', 'autologin_go' ), $url );
}

/** Elimina enlaces de autologin de una estructura (resultados de jobs ajenos). */
function ticn_ia_quitar_autologin( $data ) {
	if ( is_array( $data ) ) {
		foreach ( $data as $k => $v ) {
			$data[ $k ] = ticn_ia_quitar_autologin( $v );
		}
		return $data;
	}
	if ( is_string( $data ) && preg_match( '/[?&](ejecutar_login|autologin_go)=/i', $data ) ) {
		return '';
	}
	return $data;
}

/** Prepara un job para devolverlo por REST: si no es del usuario actual, sin enlaces de autologin. */
function ticn_ia_job_para_respuesta( $job ) {
	if ( ! is_array( $job ) ) {
		return $job;
	}
	if ( (int) ( $job['user_id'] ?? 0 ) !== get_current_user_id() ) {
		$job = ticn_ia_quitar_autologin( $job );
	}
	return $job;
}

/** ¿Puede el usuario actual ver este job? Dueño o administrador. */
function ticn_ia_puede_ver_job( $job ) {
	return is_array( $job ) && ( (int) ( $job['user_id'] ?? 0 ) === get_current_user_id() || ticn_ia_current_user_es_admin() );
}

/* -------------------------------------------------------------------------
 * guardar-configuraciones: lista cerrada de opciones
 * ---------------------------------------------------------------------- */

/** Opciones ACF que el backoffice puede escribir como "prompts". */
function ticn_ia_claves_prompts() {
	return array(
		'prompt_modulo_1',
		'prompt_modulo_2',
		'prompt_modulo_3',
		'prompt_modulo_6',
		'system_prompt_informe_de_recomendaciones',
		'system_prompt_informe_de_estrategia_digital',
		'system_prompt_plan_de_transformacion_digital',
	);
}

/** Normaliza un prompt: texto UTF-8 válido y longitud acotada (no se quitan etiquetas: pueden ser parte de la instrucción). */
function ticn_ia_sanear_prompt( $value ) {
	if ( ! is_scalar( $value ) ) {
		return '';
	}
	$value = wp_check_invalid_utf8( (string) $value );
	return mb_substr( $value, 0, 20000 );
}

/* -------------------------------------------------------------------------
 * Módulo 4: adjuntos privados y destinatarios del informe
 * ---------------------------------------------------------------------- */

const TICN_IA_META_PRIVADO = '_ticn_ia_privado';

/** Nombre de fichero no adivinable: base saneada + sufijo aleatorio. */
function ticn_ia_nombre_privado( $nombre ) {
	$info = pathinfo( (string) $nombre );
	$base = sanitize_file_name( $info['filename'] ?? 'archivo' );
	$ext  = isset( $info['extension'] ) ? '.' . strtolower( preg_replace( '/[^a-z0-9]/i', '', $info['extension'] ) ) : '';
	return $base . '-' . strtolower( wp_generate_password( 16, false, false ) ) . $ext;
}

function ticn_ia_marcar_adjunto_privado( $attachment_id ) {
	if ( $attachment_id && ! is_wp_error( $attachment_id ) ) {
		update_post_meta( (int) $attachment_id, TICN_IA_META_PRIVADO, 1 );
	}
}

/** Fuera del backoffice, los adjuntos privados no aparecen en /wp/v2/media. */
add_filter( 'rest_attachment_query', function ( $args ) {
	if ( current_user_can( 'edit_others_posts' ) ) {
		return $args;
	}
	$args['meta_query']   = isset( $args['meta_query'] ) && is_array( $args['meta_query'] ) ? $args['meta_query'] : array();
	$args['meta_query'][] = array(
		'key'     => TICN_IA_META_PRIVADO,
		'compare' => 'NOT EXISTS',
	);
	return $args;
} );

/** Un adjunto privado tampoco se puede leer por /wp/v2/media/{id}. */
add_filter( 'rest_prepare_attachment', function ( $response, $post ) {
	if ( get_post_meta( $post->ID, TICN_IA_META_PRIVADO, true ) && ! current_user_can( 'edit_post', $post->ID ) ) {
		return new WP_Error( 'rest_post_invalid_id', 'ID de entrada no válido.', array( 'status' => 404 ) );
	}
	return $response;
}, 10, 2 );

/** Ni su página de adjunto. */
add_action( 'template_redirect', function () {
	if ( is_attachment() && get_post_meta( get_queried_object_id(), TICN_IA_META_PRIVADO, true ) && ! current_user_can( 'edit_post', get_queried_object_id() ) ) {
		global $wp_query;
		$wp_query->set_404();
		status_header( 404 );
		nocache_headers();
	}
} );

/**
 * Destinatarios permitidos de un informe: el email de contacto guardado en el informe
 * (consultor_email) o el del propio usuario. Un administrador puede enviarlo a cualquier dirección.
 */
function ticn_ia_mod4_email_permitido( $post_id, $email ) {
	if ( ticn_ia_current_user_es_admin() ) {
		return true;
	}
	$permitidos = array();
	$guardado   = function_exists( 'get_field' ) ? get_field( 'consultor_email', $post_id ) : '';
	if ( is_string( $guardado ) && is_email( $guardado ) ) {
		$permitidos[] = strtolower( $guardado );
	}
	$yo = wp_get_current_user();
	if ( $yo && $yo->exists() && is_email( $yo->user_email ) ) {
		$permitidos[] = strtolower( $yo->user_email );
	}
	return in_array( strtolower( (string) $email ), $permitidos, true );
}

/**
 * ¿Puede el usuario actual borrar o sustituir este informe?
 * Todo el equipo puede verlos (listado compartido), pero solo el autor o un administrador los modifica.
 */
function ticn_ia_mod4_puede_modificar( $post ) {
	if ( ! $post ) {
		return false;
	}
	$uid = get_current_user_id();
	return $uid > 0 && ( (int) $post->post_author === $uid || ticn_ia_current_user_es_admin() );
}

/** Respuesta 403 común para modificaciones de informes ajenos. */
function ticn_ia_mod4_respuesta_prohibida() {
	return new WP_REST_Response( array( 'success' => false, 'message' => 'Solo el autor del informe o un administrador puede modificarlo.' ), 403 );
}

/* -------------------------------------------------------------------------
 * Restablecer contraseña (rutas públicas)
 * ---------------------------------------------------------------------- */

/**
 * Hash del token de restablecimiento. En la base de datos solo se guarda el hash:
 * quien lea user meta (copia de BD, otro plugin) no obtiene un token utilizable.
 */
function ticn_ia_hash_reset_token( $token ) {
	return hash_hmac( 'sha256', (string) $token, wp_salt( 'auth' ) );
}

/** ¿Coincide el token recibido con el hash guardado? (comparación en tiempo constante) */
function ticn_ia_reset_token_coincide( $guardado, $token ) {
	return is_string( $guardado ) && '' !== $guardado && hash_equals( $guardado, ticn_ia_hash_reset_token( $token ) );
}

/** IP del cliente. Solo REMOTE_ADDR: las cabeceras X-Forwarded-For las puede falsear cualquiera. */
function ticn_ia_ip_cliente() {
	$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : '';
	return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '0.0.0.0';
}

/**
 * Límite de intentos con transients. Devuelve true si aún se permite (y cuenta el intento).
 * Filtro `ticn_ia_limite_intentos` para ajustar ($max, $accion).
 */
function ticn_ia_limitar_intentos( $accion, $clave, $max, $ventana ) {
	$max = (int) apply_filters( 'ticn_ia_limite_intentos', $max, $accion );
	$key = 'ticn_ia_rl_' . md5( $accion . '|' . $clave );
	$n   = (int) get_transient( $key );
	if ( $n >= $max ) {
		return false;
	}
	set_transient( $key, $n + 1, $ventana );
	return true;
}

/** Respuesta 429 común. */
function ticn_ia_demasiados_intentos() {
	return new WP_Error( 'too_many_requests', 'Demasiados intentos. Espera unos minutos y vuelve a probar.', array( 'status' => 429 ) );
}

/** Cierra todas las sesiones abiertas del usuario (tras cambiar la contraseña). */
function ticn_ia_cerrar_sesiones( $user_id ) {
	if ( class_exists( 'WP_Session_Tokens' ) ) {
		WP_Session_Tokens::get_instance( (int) $user_id )->destroy_all();
	}
}

/* -------------------------------------------------------------------------
 * Contenido generado por IA (módulo 6): publicar y programar
 * ---------------------------------------------------------------------- */

/**
 * ¿Puede el usuario actual publicar o programar este contenido IA?
 * Debe estar marcado `_generado_por_ia` y el usuario necesita permiso de WordPress para editarlo y publicarlo.
 *
 * @return true|WP_Error
 */
function ticn_ia_puede_publicar_contenido_ia( $post ) {
	if ( ! $post ) {
		return new WP_Error( 'not_found', 'El contenido no existe.', array( 'status' => 404 ) );
	}
	if ( ! get_post_meta( $post->ID, '_generado_por_ia', true ) ) {
		return new WP_Error( 'forbidden', 'Este contenido no fue generado por IA.', array( 'status' => 403 ) );
	}
	$tipo = get_post_type_object( $post->post_type );
	$cap  = ( $tipo && isset( $tipo->cap->publish_posts ) ) ? $tipo->cap->publish_posts : 'publish_posts';
	if ( ! current_user_can( 'edit_post', $post->ID ) || ! current_user_can( $cap ) ) {
		return new WP_Error( 'forbidden', 'No tienes permiso para publicar este contenido.', array( 'status' => 403 ) );
	}
	return true;
}

/* -------------------------------------------------------------------------
 * Inactividad (módulo 6)
 * ---------------------------------------------------------------------- */

/** ¿Alguien tiene abierto el post en el editor ahora mismo? (mismo criterio que wp_check_post_lock) */
function ticn_ia_post_en_edicion( $post_id ) {
	$lock = get_post_meta( $post_id, '_edit_lock', true );
	if ( ! $lock ) {
		return false;
	}
	$time   = (int) explode( ':', $lock )[0];
	$window = (int) apply_filters( 'wp_check_post_lock_window', 150 );
	return $time && $time > time() - $window;
}

/**
 * ¿Se ha modificado el post después de marcarlo como inactivo? Compara en UTC.
 * Los valores antiguos de _ia_fecha_inactivacion se guardaron con current_time('timestamp')
 * (hora local): se tolera ese desfase restando el offset del sitio.
 */
function ticn_ia_modificado_tras_inactivar( $post ) {
	$marcado = (int) get_post_meta( $post->ID, '_ia_fecha_inactivacion', true );
	if ( ! $marcado ) {
		return false;
	}
	$modificado = strtotime( $post->post_modified_gmt . ' UTC' );
	$offset     = (int) ( (float) get_option( 'gmt_offset' ) * HOUR_IN_SECONDS );
	return $modificado && $modificado > min( $marcado, $marcado - $offset ) + 60; // ante la duda, no borrar
}

/* -------------------------------------------------------------------------
 * Tope de paginación en las rutas del backoffice
 * ---------------------------------------------------------------------- */

/**
 * `per_page` como máximo 100 en custom/v1 y audit/v1 (filtro `ticn_ia_max_per_page`).
 * Antes varios listados aceptaban cualquier valor y algunos crean 2 enlaces de autologin por fila.
 * Se ajusta el parámetro antes del callback, así la paginación que devuelve cada ruta sigue siendo coherente.
 */
add_filter( 'rest_request_before_callbacks', function ( $response, $handler, $request ) {
	$route = $request->get_route();
	if ( 0 !== strpos( $route, '/custom/v1/' ) && 0 !== strpos( $route, '/audit/v1/' ) ) {
		return $response;
	}
	$per_page = $request->get_param( 'per_page' );
	if ( null !== $per_page && '' !== $per_page ) {
		$max = max( 1, (int) apply_filters( 'ticn_ia_max_per_page', 100, $route ) );
		if ( (int) $per_page > $max ) {
			$request->set_param( 'per_page', $max );
		}
	}
	return $response;
}, 10, 3 );

/* -------------------------------------------------------------------------
 * Salida de la IA antes de guardarla en ACF
 * ---------------------------------------------------------------------- */

/**
 * Sanea recursivamente lo que devuelve la IA antes de guardarlo en campos ACF (landings).
 * - Claves de URL (url, link, href, enlace, *_url, *_link): esc_url_raw (quita javascript: y similares).
 * - Resto de textos: wp_kses_post (HTML de entrada permitido, sin <script>, on*=, iframes…).
 * - Números, booleanos e IDs: sin cambios.
 * ACF no aplica kses al guardar, y el texto lo genera un modelo al que se le pueden inyectar instrucciones
 * (por ejemplo desde los RSS externos que se le pasan como contexto).
 */
function ticn_ia_sanear_salida_ia( $valor, $clave = '' ) {
	if ( is_array( $valor ) ) {
		foreach ( $valor as $k => $v ) {
			$valor[ $k ] = ticn_ia_sanear_salida_ia( $v, is_string( $k ) ? $k : $clave );
		}
		return $valor;
	}
	if ( ! is_string( $valor ) ) {
		return $valor;
	}
	if ( 'acf_fc_layout' === $clave ) {
		return $valor; // lo pone el código (nombre del layout), no la IA
	}
	if ( preg_match( '/(^|_)(url|link|href|enlace)$/i', (string) $clave ) ) {
		return esc_url_raw( $valor );
	}
	return wp_kses_post( $valor );
}

/* -------------------------------------------------------------------------
 * Borrados desde el backoffice
 * ---------------------------------------------------------------------- */

/**
 * Borra un contenido desde el backoffice: a la papelera (recuperable 30 días por defecto).
 * Filtro `ticn_ia_borrado_definitivo` ($definitivo, $post_id, $contexto) para volver al borrado definitivo.
 *
 * @return WP_Post|false|null Lo mismo que wp_trash_post / wp_delete_post.
 */
function ticn_ia_borrar_post( $post_id, $contexto = '' ) {
	if ( apply_filters( 'ticn_ia_borrado_definitivo', false, $post_id, $contexto ) ) {
		return wp_delete_post( $post_id, true );
	}
	return wp_trash_post( $post_id );
}
