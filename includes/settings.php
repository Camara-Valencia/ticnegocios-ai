<?php
/**
 * Ajustes del plugin: módulos, tareas programadas (cron) y parámetros generales.
 *
 * Todo se guarda en una única opción por sitio: `ticn_ia_settings`.
 * Página: Ajustes → TIC Negocios IA (capacidad manage_options).
 */

defined( 'ABSPATH' ) || exit;

const TICN_IA_OPTION = 'ticn_ia_settings';

/* -------------------------------------------------------------------------
 * Definiciones
 * ---------------------------------------------------------------------- */

/** Módulos opcionales: clave => [etiqueta, descripción]. El núcleo (backoffice) siempre está activo. */
function ticn_ia_modulos() {
	return array(
		'tendencias' => array( 'Módulo 3 · Tendencias', 'Análisis de tendencias (Google Trends + RSS) y CPT "propuesta-tendencia". Rutas /custom/v1/mod3/*.' ),
		'informes'   => array( 'Módulo 4 · Informes de madurez', 'CPT "informe-madurez", generación y envío de informes. Rutas /custom/v1/mod4/*.' ),
		'embeddings' => array( 'Módulo 5 · Embeddings y relacionados', 'Calcula embeddings al publicar y rellena los contenidos relacionados (internos y RSS).' ),
		'generador'  => array( 'Módulo 6 · Generador de contenido', 'Generación de contenido con IA, programación de publicaciones y sistema de inactividad.' ),
		'plantillas' => array( 'Plantillas de página IA', 'Plantillas "Partner Full v5" y "Testing Migration".' ),
	);
}

/** Frecuencias disponibles: clave de schedule de WP => etiqueta. */
function ticn_ia_frecuencias() {
	return array(
		'every_minute'      => 'Cada minuto',
		'ticn_ia_2min'      => 'Cada 2 minutos',
		'ticn_ia_5min'      => 'Cada 5 minutos',
		'ticn_ia_10min'     => 'Cada 10 minutos',
		'ticn_ia_15min'     => 'Cada 15 minutos',
		'ticn_ia_30min'     => 'Cada 30 minutos',
		'hourly'            => 'Cada hora',
		'twicedaily'        => 'Dos veces al día',
		'daily'             => 'Una vez al día',
		'weekly'            => 'Una vez a la semana',
		'monthly'           => 'Una vez al mes',
	);
}

/**
 * Tareas programadas gestionadas por el plugin.
 * 'frecuencias' limita lo que se ofrece; 'usa_hora' indica si se respeta la hora de inicio;
 * 'modulo' (opcional) hace que la tarea solo exista si ese módulo está activo.
 */
function ticn_ia_crons() {
	return array(
		'auditoria'   => array(
			'hook'        => 'ejecutar_auditoria_diaria_hook',
			'label'       => 'Auditoría automática de contenidos',
			'desc'        => 'Analiza los artículos y genera propuestas de reescritura/fusión con IA.',
			'frecuencias' => array( 'hourly', 'twicedaily', 'daily', 'weekly' ),
			'usa_hora'    => true,
		),
		'inactividad' => array(
			'hook'        => 'cron_revisar_inactividad_diaria',
			'label'       => 'Revisión de inactividad',
			'desc'        => 'Marca como inactivos los borradores IA sin cambios y envía a la papelera los inactivos antiguos.',
			'frecuencias' => array( 'hourly', 'twicedaily', 'daily', 'weekly' ),
			'usa_hora'    => true,
			'modulo'      => 'generador',
		),
		'jobs'        => array(
			'hook'        => 'cron_procesar_jobs_background',
			'label'       => 'Cola de trabajos en segundo plano',
			'desc'        => 'Procesa las generaciones asíncronas (landings, contenidos, auditorías, tendencias, informes). Si se desactiva, esos trabajos se quedan en cola.',
			'frecuencias' => array( 'every_minute', 'ticn_ia_2min', 'ticn_ia_5min', 'ticn_ia_10min', 'ticn_ia_15min', 'ticn_ia_30min' ),
			'usa_hora'    => false,
		),
		'tokens'      => array(
			'hook'        => 'cron_resetear_tokens_diarios',
			'label'       => 'Reinicio del contador de tokens',
			'desc'        => 'Pone a 0 el contador de tokens consumidos (límite de consumo).',
			'frecuencias' => array( 'daily', 'weekly', 'monthly' ),
			'usa_hora'    => true,
		),
	);
}

/** Valores por defecto: reproducen el comportamiento que tenía el tema. */
function ticn_ia_defaults() {
	return array(
		'modulos'                  => array(
			'tendencias' => 1,
			'informes'   => 1,
			'embeddings' => 1,
			'generador'  => 1,
			'plantillas' => 1,
		),
		'cron_pausa'               => 0,
		'crons'                    => array(
			'auditoria'   => array( 'activo' => 1, 'frecuencia' => 'daily', 'hora' => 7 ),
			'inactividad' => array( 'activo' => 1, 'frecuencia' => 'daily', 'hora' => 3 ),
			'jobs'        => array( 'activo' => 1, 'frecuencia' => 'every_minute', 'hora' => 0 ),
			'tokens'      => array( 'activo' => 1, 'frecuencia' => 'monthly', 'hora' => 0 ),
		),
		'modelo_chat'              => 'gpt-4o-mini',
		'inactividad_dias'         => 5,
		'inactividad_dias_borrado' => 10,
		'tokens'                   => array(
			'bloquear'     => 1, // Comprobar el límite antes de cada llamada a OpenAI.
			'admin_exento' => 1, // Como hasta ahora: los administradores no tienen límite.
		),
		'acceso'                   => array(
			'roles' => array( 'administrator', 'editor' ), // Roles que pueden usar el backoffice IA (API REST).
		),
		'publicar'                 => array(
			'embeddings'   => 1,                          // Calcular embedding al publicar/actualizar.
			'relacionados' => 1,                          // Rellenar relacionados (traducción IA + RSS) tras el embedding.
			'tipos'        => array( 'post', 'tendencia' ), // Tipos de contenido que disparan la IA al publicar.
		),
	);
}

/* -------------------------------------------------------------------------
 * Lectura de ajustes
 * ---------------------------------------------------------------------- */

function ticn_ia_settings() {
	$saved    = get_option( TICN_IA_OPTION, array() );
	$saved    = is_array( $saved ) ? $saved : array();
	$settings = array_replace_recursive( ticn_ia_defaults(), $saved );
	// Las listas no se fusionan por índice: si hay valor guardado, manda el guardado.
	if ( isset( $saved['publicar']['tipos'] ) && is_array( $saved['publicar']['tipos'] ) ) {
		$settings['publicar']['tipos'] = array_values( $saved['publicar']['tipos'] );
	}
	if ( isset( $saved['acceso']['roles'] ) && is_array( $saved['acceso']['roles'] ) ) {
		$settings['acceso']['roles'] = array_values( $saved['acceso']['roles'] );
	}
	return $settings;
}

/** Lee un ajuste por ruta con puntos, p. ej. 'crons.jobs.frecuencia'. */
function ticn_ia_setting( $path, $default = null ) {
	$value = ticn_ia_settings();
	foreach ( explode( '.', $path ) as $key ) {
		if ( ! is_array( $value ) || ! array_key_exists( $key, $value ) ) {
			return $default;
		}
		$value = $value[ $key ];
	}
	return $value;
}

function ticn_ia_modulo_activo( $modulo ) {
	return (bool) ticn_ia_setting( 'modulos.' . $modulo, false );
}

function ticn_ia_modelo_chat() {
	$model = trim( (string) ticn_ia_setting( 'modelo_chat', 'gpt-4o-mini' ) );
	return $model !== '' ? $model : 'gpt-4o-mini';
}

/**
 * Clave de API de OpenAI.
 *
 * Se define en wp-config.php, fuera del repositorio:
 *     define( 'TICNEGOCIOS_OPENAI_KEY', 'sk-...' );
 * Si no está definida, se usan los campos de opciones de ACF que ya existían
 * (api_openai / openai_api_key). Devuelve '' si no hay ninguna.
 */
function ticn_ia_openai_key() {
	if ( defined( 'TICNEGOCIOS_OPENAI_KEY' ) && TICNEGOCIOS_OPENAI_KEY ) {
		return (string) TICNEGOCIOS_OPENAI_KEY;
	}
	if ( function_exists( 'get_field' ) ) {
		foreach ( array( 'api_openai', 'openai_api_key' ) as $campo ) {
			$key = get_field( $campo, 'option' );
			if ( ! empty( $key ) ) {
				return (string) $key;
			}
		}
	}
	return '';
}

add_action( 'admin_notices', function () {
	if ( ! current_user_can( 'manage_options' ) || ticn_ia_openai_key() !== '' ) {
		return;
	}
	echo '<div class="notice notice-error"><p><strong>TIC Negocios IA:</strong> falta la clave de OpenAI. Añade <code>define( \'TICNEGOCIOS_OPENAI_KEY\', \'sk-...\' );</code> en wp-config.php.</p></div>';
} );

function ticn_ia_dias_inactividad() {
	return max( 1, (int) ticn_ia_setting( 'inactividad_dias', 5 ) );
}

function ticn_ia_dias_borrado_inactivos() {
	return max( 1, (int) ticn_ia_setting( 'inactividad_dias_borrado', 10 ) );
}

/* -------------------------------------------------------------------------
 * IA al publicar contenido (módulo 5)
 * ---------------------------------------------------------------------- */

/** Tipos de contenido públicos que se pueden elegir (más los ya guardados, aunque hoy no estén registrados). */
function ticn_ia_tipos_publicables() {
	$tipos = array();
	if ( function_exists( 'get_post_types' ) ) {
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $name => $obj ) {
			if ( 'attachment' === $name ) {
				continue;
			}
			$tipos[ $name ] = $obj->labels->singular_name ?? $name;
		}
	}
	foreach ( array_merge( ticn_ia_defaults()['publicar']['tipos'], ticn_ia_publicar_tipos() ) as $name ) {
		if ( ! isset( $tipos[ $name ] ) ) {
			$tipos[ $name ] = $name;
		}
	}
	return $tipos;
}

/** Tipos de contenido que disparan la IA al publicar. */
function ticn_ia_publicar_tipos() {
	$tipos = ticn_ia_setting( 'publicar.tipos', array() );
	return is_array( $tipos ) ? $tipos : array();
}

/** ¿Se calcula el embedding al publicar/actualizar un contenido de este tipo? */
function ticn_ia_publicar_embeddings_activo( $post_type = null ) {
	if ( ! ticn_ia_modulo_activo( 'embeddings' ) || ! ticn_ia_setting( 'publicar.embeddings', false ) ) {
		return false;
	}
	return null === $post_type || in_array( $post_type, ticn_ia_publicar_tipos(), true );
}

/** ¿Se rellenan los relacionados (traducción IA + RSS) tras publicar? Requiere el embedding. */
function ticn_ia_publicar_relacionados_activo() {
	return ticn_ia_publicar_embeddings_activo() && (bool) ticn_ia_setting( 'publicar.relacionados', false );
}

/* -------------------------------------------------------------------------
 * Límite de tokens: se comprueba ANTES de cada llamada a OpenAI
 * ---------------------------------------------------------------------- */

/** Límite y consumo actuales (opciones ACF del backoffice). 0 = sin límite. */
function ticn_ia_tokens_estado() {
	$limite     = function_exists( 'get_field' ) ? (int) get_field( 'cantidad_maxima_de_token', 'option' ) : 0;
	$consumidos = function_exists( 'get_field' ) ? (int) get_field( 'tokens_consumidos', 'option' ) : 0;
	return array(
		'limite'     => max( 0, $limite ),
		'consumidos' => max( 0, $consumidos ),
	);
}

/**
 * Usuario al que se imputa la llamada: el que lanzó el job en segundo plano (los jobs
 * corren por cron sin sesión) o, si no hay job en curso, el usuario actual.
 */
function ticn_ia_usuario_contexto() {
	if ( isset( $GLOBALS['ticn_ia_usuario_contexto'] ) ) {
		return (int) $GLOBALS['ticn_ia_usuario_contexto'];
	}
	return get_current_user_id();
}

/**
 * Misma regla que verificar_limite_tokens(): solo el ROL administrator está exento.
 * Editores y demás roles tienen límite; un superadmin sin rol administrator en el sitio, también.
 */
function ticn_ia_usuario_es_admin( $user_id ) {
	$user = $user_id ? get_userdata( $user_id ) : false;
	return $user && in_array( 'administrator', (array) $user->roles, true );
}

/**
 * true si NO se puede llamar a OpenAI ahora por el límite de tokens.
 * Sin límite configurado (0 o vacío) nunca bloquea.
 */
function ticn_ia_limite_tokens_superado() {
	if ( ! ticn_ia_setting( 'tokens.bloquear', true ) ) {
		return false;
	}
	if ( ticn_ia_setting( 'tokens.admin_exento', true ) && ticn_ia_usuario_es_admin( ticn_ia_usuario_contexto() ) ) {
		return false;
	}
	$estado = ticn_ia_tokens_estado();
	return $estado['limite'] > 0 && $estado['consumidos'] >= $estado['limite'];
}

/**
 * Corta cualquier petición a api.openai.com (wp_remote_*) cuando se ha alcanzado el límite.
 * La llamada devuelve un WP_Error que el código existente ya trata como fallo de la API,
 * así que no se gasta ningún token y el job/endpoint termina con error.
 */
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	if ( false !== $pre || ! is_string( $url ) || strpos( $url, 'https://api.openai.com/' ) !== 0 ) {
		return $pre;
	}
	if ( ! ticn_ia_limite_tokens_superado() ) {
		return $pre;
	}

	$estado = ticn_ia_tokens_estado();
	$msg    = sprintf( 'Límite de tokens alcanzado (%d de %d). Llamada a OpenAI bloqueada.', $estado['consumidos'], $estado['limite'] );
	error_log( '[TIC Negocios IA] ' . $msg . ' URL: ' . $url );

	// Un registro por hora en el log del backoffice para no inundarlo.
	if ( function_exists( 'crear_log_accion' ) && ! get_transient( 'ticn_ia_log_limite_tokens' ) ) {
		set_transient( 'ticn_ia_log_limite_tokens', 1, HOUR_IN_SECONDS );
		crear_log_accion( 'IA: llamadas bloqueadas por límite de tokens', '', $msg, 'Sistema' );
	}

	return new WP_Error( 'ticn_ia_limite_tokens', $msg, array( 'status' => 429 ) );
}, 10, 3 );

/** true si todas las tareas automáticas están pausadas (ajuste o constante TICN_DISABLE_IA_CRON). */
function ticn_ia_crons_pausados() {
	return ( defined( 'TICN_DISABLE_IA_CRON' ) && TICN_DISABLE_IA_CRON ) || (bool) ticn_ia_setting( 'cron_pausa', false );
}

/* -------------------------------------------------------------------------
 * Cron: intervalos y sincronización
 * ---------------------------------------------------------------------- */

add_filter( 'cron_schedules', function ( $schedules ) {
	$extra = array(
		'every_minute'  => array( 60, 'Cada minuto' ),
		'ticn_ia_2min'  => array( 2 * MINUTE_IN_SECONDS, 'Cada 2 minutos' ),
		'ticn_ia_5min'  => array( 5 * MINUTE_IN_SECONDS, 'Cada 5 minutos' ),
		'ticn_ia_10min' => array( 10 * MINUTE_IN_SECONDS, 'Cada 10 minutos' ),
		'ticn_ia_15min' => array( 15 * MINUTE_IN_SECONDS, 'Cada 15 minutos' ),
		'ticn_ia_30min' => array( 30 * MINUTE_IN_SECONDS, 'Cada 30 minutos' ),
		'weekly'        => array( WEEK_IN_SECONDS, 'Una vez a la semana' ),
		'monthly'       => array( MONTH_IN_SECONDS, 'Una vez al mes' ),
	);
	foreach ( $extra as $key => $def ) {
		if ( ! isset( $schedules[ $key ] ) ) {
			$schedules[ $key ] = array( 'interval' => $def[0], 'display' => $def[1] );
		}
	}
	return $schedules;
} );

/** Primer timestamp de una tarea según su frecuencia y hora (zona horaria del sitio). */
function ticn_ia_cron_primer_timestamp( $frecuencia, $hora, $usa_hora ) {
	$tz    = wp_timezone();
	$ahora = new DateTime( 'now', $tz );

	if ( ! $usa_hora || in_array( $frecuencia, array( 'every_minute', 'ticn_ia_2min', 'ticn_ia_5min', 'ticn_ia_10min', 'ticn_ia_15min', 'ticn_ia_30min', 'hourly' ), true ) ) {
		return time() + 30;
	}

	$t = clone $ahora;
	if ( 'monthly' === $frecuencia ) {
		$t->modify( 'first day of next month' );
	} elseif ( 'weekly' === $frecuencia ) {
		$t->modify( 'next monday' );
	}
	$t->setTime( (int) $hora, 0, 0 );
	if ( $t <= $ahora ) {
		$t->modify( '+1 day' );
	}
	return $t->getTimestamp();
}

/** Firma de la configuración de una tarea, para saber si hay que reprogramarla. */
function ticn_ia_cron_firma( $conf ) {
	return $conf['frecuencia'] . '@' . (int) $conf['hora'];
}

/**
 * Deja el cron de WP igual que los ajustes: programa, reprograma o elimina cada tarea.
 * Se ejecuta en cada init (barato: solo lee la opción 'cron' ya cargada) y al guardar ajustes.
 */
function ticn_ia_cron_sync( $forzar = false ) {
	$settings = ticn_ia_settings();
	$firmas   = get_option( 'ticn_ia_cron_firmas', array() );
	$cambios  = false;

	foreach ( ticn_ia_crons() as $key => $def ) {
		$conf = $settings['crons'][ $key ];
		$hook = $def['hook'];

		$quiere = ! empty( $conf['activo'] )
			&& ! ticn_ia_crons_pausados()
			&& ( empty( $def['modulo'] ) || ticn_ia_modulo_activo( $def['modulo'] ) );

		if ( ! $quiere ) {
			if ( wp_next_scheduled( $hook ) ) {
				wp_clear_scheduled_hook( $hook );
			}
			continue;
		}

		$firma = ticn_ia_cron_firma( $conf );
		$ok    = wp_next_scheduled( $hook )
			&& wp_get_schedule( $hook ) === $conf['frecuencia']
			&& ( isset( $firmas[ $key ] ) && $firmas[ $key ] === $firma );

		if ( $ok && ! $forzar ) {
			continue;
		}

		wp_clear_scheduled_hook( $hook );
		wp_schedule_event( ticn_ia_cron_primer_timestamp( $conf['frecuencia'], $conf['hora'], $def['usa_hora'] ), $conf['frecuencia'], $hook );
		$firmas[ $key ] = $firma;
		$cambios        = true;
	}

	if ( $cambios ) {
		update_option( 'ticn_ia_cron_firmas', $firmas, false );
	}
}
add_action( 'init', 'ticn_ia_cron_sync', 20 );

add_action( 'update_option_' . TICN_IA_OPTION, function () {
	ticn_ia_cron_sync( true );
} );
add_action( 'add_option_' . TICN_IA_OPTION, function () {
	ticn_ia_cron_sync( true );
} );

/** Cambia solo el estado activo/inactivo de una tarea (lo usa el endpoint del backoffice). */
function ticn_ia_set_cron_activo( $key, $activo ) {
	$saved = get_option( TICN_IA_OPTION, array() );
	$saved = is_array( $saved ) ? $saved : array();
	$saved['crons'][ $key ]['activo'] = $activo ? 1 : 0;
	update_option( TICN_IA_OPTION, array_replace_recursive( ticn_ia_defaults(), $saved ) );
}

/* -------------------------------------------------------------------------
 * REST: quitar rutas cuyo módulo está desactivado
 * (sus callbacks no existen; así devuelven 404 en vez de un 500).
 * ---------------------------------------------------------------------- */

add_filter( 'rest_endpoints', function ( $endpoints ) {
	foreach ( $endpoints as $route => $handlers ) {
		if ( strpos( $route, '/custom/v1' ) !== 0 && strpos( $route, '/audit/v1' ) !== 0 ) {
			continue;
		}
		if ( ! is_array( $handlers ) ) {
			continue;
		}
		foreach ( $handlers as $i => $handler ) {
			if ( is_int( $i ) && isset( $handler['callback'] ) && ! is_callable( $handler['callback'] ) ) {
				unset( $endpoints[ $route ][ $i ] );
			}
		}
		$restantes = array_filter( array_keys( $endpoints[ $route ] ), 'is_int' );
		if ( empty( $restantes ) ) {
			unset( $endpoints[ $route ] );
		}
	}
	return $endpoints;
} );

/* -------------------------------------------------------------------------
 * REST: autorización por rol
 *
 * Todas las rutas custom/v1 y audit/v1 pasan por ticn_ia_rest_permiso():
 *  - 'publica': recuperación de contraseña y validación de token (antes de iniciar sesión).
 *  - 'admin'  : gestión de usuarios, crons y módulo 3 → solo rol Administrador.
 *  - resto    : backoffice → roles permitidos en ajustes (por defecto Administrador y Editor).
 * Sustituye a los permission_callback originales (y corrige que las rutas 'admin' quedaban
 * abiertas a visitantes anónimos).
 * ---------------------------------------------------------------------- */

/** Rutas que se pueden usar sin sesión (flujo de contraseña del backoffice). */
function ticn_ia_rest_rutas_publicas() {
	return array(
		'/custom/v1/reestablecer-contrasena',
		'/custom/v1/validar-token-reestablecer',
		'/custom/v1/validar-token',
	);
}

/** Rutas reservadas al rol Administrador (las que ya pedían validar_rol_administrador). */
function ticn_ia_rest_rutas_admin() {
	return array(
		'/custom/v1/crear-usuario',
		'/custom/v1/editar-usuario/(?P<id>\d+)',
		'/custom/v1/eliminar-usuario/(?P<id>\d+)',
		'/custom/v1/listar-usuarios',
		'/custom/v1/generar-enlace-reestablecer',
		'/custom/v1/configurar-cron-auditoria',
		'/custom/v1/ejecutar-proceso-inactividad',
		'/custom/v1/mod3/lanzar-analisis',
		'/custom/v1/mod3/aprobar/(?P<id>\d+)',
		'/custom/v1/mod3/programar/(?P<id>\d+)',
		'/custom/v1/mod3/editar-programacion/(?P<id>\d+)',
		'/custom/v1/mod3/descartar/(?P<id>\d+)',
		'/custom/v1/mod3/config',
	);
}

/** Roles con acceso al backoffice IA (ajuste; el Administrador siempre está incluido). */
function ticn_ia_rest_roles_permitidos() {
	$roles = ticn_ia_setting( 'acceso.roles', array() );
	$roles = is_array( $roles ) ? $roles : array();
	return array_values( array_unique( array_merge( array( 'administrator' ), $roles ) ) );
}

/** Nivel de acceso de una ruta: 'publica', 'admin' o 'backoffice'. */
function ticn_ia_rest_nivel( $route ) {
	if ( in_array( $route, ticn_ia_rest_rutas_publicas(), true ) ) {
		return 'publica';
	}
	if ( in_array( $route, ticn_ia_rest_rutas_admin(), true ) ) {
		return 'admin';
	}
	return 'backoffice';
}

/**
 * Comprueba sesión (JWT o cookie) y rol para una ruta del backoffice.
 * Devuelve true o un WP_Error con 401 (sin sesión) / 403 (rol no permitido).
 */
function ticn_ia_rest_permiso( $request, $nivel, $route = '' ) {
	$user_id = get_current_user_id();
	if ( ! $user_id ) {
		// Mantiene los mensajes de validar_jwt_auth() (cabecera ausente / token inválido).
		if ( function_exists( 'validar_jwt_auth' ) ) {
			$auth = validar_jwt_auth( $request );
			if ( is_wp_error( $auth ) ) {
				return $auth;
			}
		}
		return new WP_Error( 'rest_not_logged_in', 'Se requiere autenticación.', array( 'status' => 401 ) );
	}

	$user  = get_userdata( $user_id );
	$roles = $user ? (array) $user->roles : array();

	$permitidos = 'admin' === $nivel ? array( 'administrator' ) : ticn_ia_rest_roles_permitidos();
	if ( ! array_intersect( $roles, $permitidos ) ) {
		return new WP_Error(
			'rest_forbidden_role',
			'admin' === $nivel ? 'Esta acción solo está disponible para administradores.' : 'Tu rol no tiene acceso al backoffice de IA.',
			array( 'status' => 403 )
		);
	}

	// Multisite: las rutas que trabajan en el sitio principal (switch_to_blog) exigen el rol también allí.
	if ( $route && is_multisite() && ! is_main_site() && in_array( $route, ticn_ia_rest_rutas_sitio_principal(), true ) ) {
		if ( ! is_super_admin( $user_id ) && ! array_intersect( ticn_ia_roles_en_sitio( $user_id, get_main_site_id() ), $permitidos ) ) {
			return new WP_Error(
				'rest_forbidden_role',
				'Esta acción trabaja sobre el sitio principal y tu rol allí no tiene acceso.',
				array( 'status' => 403 )
			);
		}
	}
	return true;
}

/** Rutas cuyo callback hace switch_to_blog() al sitio principal. */
function ticn_ia_rest_rutas_sitio_principal() {
	return array(
		'/audit/v1/propuestas',
		'/custom/v1/obtener-propuesta-fusion/(?P<id>\d+)',
		'/custom/v1/listar-posts-con-estado',
		'/custom/v1/desechar-propuesta/(?P<id>\d+)',
		'/custom/v1/aprobar-auditoria-fusion',
	);
}

/** Roles de un usuario en otro sitio de la red, sin cambiar de sitio. */
function ticn_ia_roles_en_sitio( $user_id, $blog_id ) {
	global $wpdb;
	$caps = get_user_meta( (int) $user_id, $wpdb->get_blog_prefix( (int) $blog_id ) . 'capabilities', true );
	return is_array( $caps ) ? array_keys( array_filter( $caps ) ) : array();
}

add_filter( 'rest_endpoints', function ( $endpoints ) {
	foreach ( $endpoints as $route => $handlers ) {
		if ( ( strpos( $route, '/custom/v1/' ) !== 0 && strpos( $route, '/audit/v1/' ) !== 0 ) || ! is_array( $handlers ) ) {
			continue;
		}
		$nivel = ticn_ia_rest_nivel( $route );
		if ( 'publica' === $nivel ) {
			continue; // Conserva su permission_callback original.
		}
		foreach ( $handlers as $i => $handler ) {
			if ( ! is_int( $i ) || ! is_array( $handler ) ) {
				continue;
			}
			$endpoints[ $route ][ $i ]['permission_callback'] = function ( $request ) use ( $nivel, $route ) {
				return ticn_ia_rest_permiso( $request, $nivel, $route );
			};
		}
	}
	return $endpoints;
}, 20 );

/* -------------------------------------------------------------------------
 * Página de ajustes
 * ---------------------------------------------------------------------- */

add_action( 'admin_menu', function () {
	add_options_page( 'TIC Negocios IA', 'TIC Negocios IA', 'manage_options', 'ticnegocios-ia', 'ticn_ia_render_settings_page' );
} );

add_filter( 'plugin_action_links_' . plugin_basename( TICN_IA_DIR . 'ticnegocios-ia.php' ), function ( $links ) {
	array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=ticnegocios-ia' ) ) . '">Ajustes</a>' );
	return $links;
} );

add_action( 'admin_init', function () {
	register_setting( 'ticn_ia', TICN_IA_OPTION, array(
		'type'              => 'array',
		'sanitize_callback' => 'ticn_ia_sanitize_settings',
		'default'           => ticn_ia_defaults(),
	) );
} );

function ticn_ia_sanitize_settings( $input ) {
	$input = is_array( $input ) ? $input : array();
	$def   = ticn_ia_defaults();
	$out   = $def;

	foreach ( array_keys( ticn_ia_modulos() ) as $m ) {
		$out['modulos'][ $m ] = empty( $input['modulos'][ $m ] ) ? 0 : 1;
	}

	$out['cron_pausa'] = empty( $input['cron_pausa'] ) ? 0 : 1;

	foreach ( ticn_ia_crons() as $key => $c ) {
		$in   = isset( $input['crons'][ $key ] ) ? $input['crons'][ $key ] : array();
		$freq = isset( $in['frecuencia'] ) ? sanitize_key( $in['frecuencia'] ) : $def['crons'][ $key ]['frecuencia'];
		if ( ! in_array( $freq, $c['frecuencias'], true ) ) {
			$freq = $def['crons'][ $key ]['frecuencia'];
		}
		$out['crons'][ $key ] = array(
			'activo'     => empty( $in['activo'] ) ? 0 : 1,
			'frecuencia' => $freq,
			'hora'       => isset( $in['hora'] ) ? min( 23, max( 0, (int) $in['hora'] ) ) : $def['crons'][ $key ]['hora'],
		);
	}

	$model              = isset( $input['modelo_chat'] ) ? preg_replace( '/[^A-Za-z0-9._:-]/', '', $input['modelo_chat'] ) : '';
	$out['modelo_chat'] = $model !== '' ? $model : $def['modelo_chat'];

	$out['inactividad_dias']         = isset( $input['inactividad_dias'] ) ? min( 365, max( 1, (int) $input['inactividad_dias'] ) ) : $def['inactividad_dias'];
	$out['inactividad_dias_borrado'] = isset( $input['inactividad_dias_borrado'] ) ? min( 365, max( 1, (int) $input['inactividad_dias_borrado'] ) ) : $def['inactividad_dias_borrado'];

	$out['tokens'] = array(
		'bloquear'     => empty( $input['tokens']['bloquear'] ) ? 0 : 1,
		'admin_exento' => empty( $input['tokens']['admin_exento'] ) ? 0 : 1,
	);

	$roles_validos = function_exists( 'wp_roles' ) ? array_keys( wp_roles()->get_names() ) : array( 'administrator', 'editor' );
	$roles         = isset( $input['acceso']['roles'] ) && is_array( $input['acceso']['roles'] ) ? array_map( 'sanitize_key', $input['acceso']['roles'] ) : array();
	$out['acceso'] = array(
		// El Administrador siempre tiene acceso, aunque se desmarque.
		'roles' => array_values( array_unique( array_merge( array( 'administrator' ), array_intersect( $roles, $roles_validos ) ) ) ),
	);

	$tipos_validos = array_keys( ticn_ia_tipos_publicables() );
	$tipos         = isset( $input['publicar']['tipos'] ) && is_array( $input['publicar']['tipos'] ) ? array_map( 'sanitize_key', $input['publicar']['tipos'] ) : array();
	$out['publicar'] = array(
		'embeddings'   => empty( $input['publicar']['embeddings'] ) ? 0 : 1,
		'relacionados' => empty( $input['publicar']['relacionados'] ) ? 0 : 1,
		'tipos'        => array_values( array_intersect( $tipos, $tipos_validos ) ),
	);

	return $out;
}

function ticn_ia_render_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$s     = ticn_ia_settings();
	$n     = TICN_IA_OPTION;
	$freqs = ticn_ia_frecuencias();
	$fmt   = get_option( 'date_format' ) . ' H:i';
	?>
	<div class="wrap">
		<h1>TIC Negocios IA</h1>

		<?php if ( defined( 'TICN_DISABLE_IA_CRON' ) && TICN_DISABLE_IA_CRON ) : ?>
			<div class="notice notice-warning"><p><strong>TICN_DISABLE_IA_CRON</strong> está definida en wp-config.php: todas las tareas automáticas están detenidas, independientemente de lo que se configure aquí.</p></div>
		<?php endif; ?>
		<?php if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) : ?>
			<div class="notice notice-info"><p>WP-Cron interno está desactivado (<code>DISABLE_WP_CRON</code>): las tareas solo se ejecutan con la frecuencia con la que el servidor llame a <code>wp-cron.php</code>.</p></div>
		<?php endif; ?>

		<form method="post" action="options.php">
			<?php settings_fields( 'ticn_ia' ); ?>

			<h2 class="title">Módulos</h2>
			<p>El núcleo (backoffice, auditorías, landings, usuarios y logs) siempre está activo. Al desactivar un módulo dejan de cargarse su código, sus rutas REST (devuelven 404) y sus tipos de contenido; los datos no se borran.</p>
			<table class="form-table" role="presentation"><tbody>
			<?php foreach ( ticn_ia_modulos() as $key => $m ) : ?>
				<tr>
					<th scope="row"><?php echo esc_html( $m[0] ); ?></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( "{$n}[modulos][{$key}]" ); ?>" value="1" <?php checked( ! empty( $s['modulos'][ $key ] ) ); ?>> Activo</label>
						<p class="description"><?php echo esc_html( $m[1] ); ?></p>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody></table>

			<h2 class="title">Tareas programadas</h2>
			<table class="form-table" role="presentation"><tbody>
				<tr>
					<th scope="row">Pausar todas</th>
					<td><label><input type="checkbox" name="<?php echo esc_attr( "{$n}[cron_pausa]" ); ?>" value="1" <?php checked( ! empty( $s['cron_pausa'] ) ); ?>> Detener todas las tareas automáticas de IA (sin llamadas a OpenAI ni correos)</label></td>
				</tr>
			</tbody></table>

			<table class="widefat striped" style="max-width:1100px">
				<thead><tr><th>Tarea</th><th>Activa</th><th>Frecuencia</th><th>Hora de inicio</th><th>Próxima ejecución</th></tr></thead>
				<tbody>
				<?php foreach ( ticn_ia_crons() as $key => $c ) :
					$conf = $s['crons'][ $key ];
					$next = wp_next_scheduled( $c['hook'] );
					$modulo_off = ! empty( $c['modulo'] ) && ! ticn_ia_modulo_activo( $c['modulo'] );
					?>
					<tr>
						<td><strong><?php echo esc_html( $c['label'] ); ?></strong><br><span class="description"><?php echo esc_html( $c['desc'] ); ?></span><br><code><?php echo esc_html( $c['hook'] ); ?></code></td>
						<td><input type="checkbox" name="<?php echo esc_attr( "{$n}[crons][{$key}][activo]" ); ?>" value="1" <?php checked( ! empty( $conf['activo'] ) ); ?>></td>
						<td>
							<select name="<?php echo esc_attr( "{$n}[crons][{$key}][frecuencia]" ); ?>">
								<?php foreach ( $c['frecuencias'] as $f ) : ?>
									<option value="<?php echo esc_attr( $f ); ?>" <?php selected( $conf['frecuencia'], $f ); ?>><?php echo esc_html( $freqs[ $f ] ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
						<td>
							<?php if ( $c['usa_hora'] ) : ?>
								<select name="<?php echo esc_attr( "{$n}[crons][{$key}][hora]" ); ?>">
									<?php for ( $h = 0; $h < 24; $h++ ) : ?>
										<option value="<?php echo (int) $h; ?>" <?php selected( (int) $conf['hora'], $h ); ?>><?php echo esc_html( sprintf( '%02d:00', $h ) ); ?></option>
									<?php endfor; ?>
								</select>
								<p class="description">No aplica a "Cada hora".</p>
							<?php else : ?>
								—
							<?php endif; ?>
						</td>
						<td>
							<?php
							if ( $modulo_off ) {
								echo 'Módulo desactivado';
							} elseif ( $next ) {
								echo esc_html( wp_date( $fmt, $next ) );
							} else {
								echo 'No programada';
							}
							?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<h2 class="title">Inteligencia artificial</h2>
			<table class="form-table" role="presentation"><tbody>
				<tr>
					<th scope="row"><label for="ticn-ia-modelo">Modelo de chat (OpenAI)</label></th>
					<td>
						<input type="text" id="ticn-ia-modelo" class="regular-text" list="ticn-ia-modelos" name="<?php echo esc_attr( "{$n}[modelo_chat]" ); ?>" value="<?php echo esc_attr( $s['modelo_chat'] ); ?>">
						<datalist id="ticn-ia-modelos"><option value="gpt-4o-mini"><option value="gpt-4o"><option value="gpt-4.1-mini"><option value="gpt-4.1"></datalist>
						<p class="description">Se usa en todas las llamadas de texto (auditorías, landings, generador, tendencias, informes, plantillas). Los modelos de embeddings no cambian, porque los vectores guardados dejarían de ser comparables.</p>
					</td>
				</tr>
				<tr>
					<th scope="row">Clave de OpenAI y prompts</th>
					<td><p class="description">La clave de OpenAI se define en <code>wp-config.php</code> (<code>TICNEGOCIOS_OPENAI_KEY</code>). Los prompts y la clave de Pexels se gestionan desde el backoffice.</p></td>
				</tr>
			</tbody></table>

			<h2 class="title">Acceso al backoffice IA (API REST)</h2>
			<table class="form-table" role="presentation"><tbody>
				<tr>
					<th scope="row">Roles con acceso</th>
					<td>
						<fieldset>
						<?php
						$nombres_roles = function_exists( 'wp_roles' ) ? wp_roles()->get_names() : array( 'administrator' => 'Administrator', 'editor' => 'Editor' );
						foreach ( $nombres_roles as $rol => $nombre_rol ) :
							$es_admin = 'administrator' === $rol;
							?>
							<label style="display:inline-block;min-width:220px;margin:0 12px 6px 0">
								<input type="checkbox" name="<?php echo esc_attr( "{$n}[acceso][roles][]" ); ?>" value="<?php echo esc_attr( $rol ); ?>" <?php checked( $es_admin || in_array( $rol, ticn_ia_rest_roles_permitidos(), true ) ); ?> <?php disabled( $es_admin ); ?>>
								<?php echo esc_html( translate_user_role( $nombre_rol ) ); ?> <code><?php echo esc_html( $rol ); ?></code>
							</label>
						<?php endforeach; ?>
						</fieldset>
						<p class="description">Pueden usar las rutas <code>custom/v1</code> y <code>audit/v1</code> del backoffice (generar contenido, auditorías, landings, informes, prompts...). Por defecto, Administrador y Editor, los dos roles que crea el backoffice. El Administrador siempre tiene acceso.</p>
						<p class="description">Siempre solo Administrador: gestión de usuarios, configuración del cron de auditoría, proceso de inactividad y acciones del módulo 3. Sin sesión: solo la recuperación de contraseña y la validación de token.</p>
					</td>
				</tr>
			</tbody></table>

			<h2 class="title">Límite de tokens</h2>
			<?php $te = ticn_ia_tokens_estado(); ?>
			<p>
				Consumo actual: <strong><?php echo esc_html( number_format_i18n( $te['consumidos'] ) ); ?></strong>
				de <strong><?php echo $te['limite'] > 0 ? esc_html( number_format_i18n( $te['limite'] ) ) : 'sin límite'; ?></strong> tokens.
				El límite y el contador se gestionan en el backoffice (opciones ACF <code>cantidad_maxima_de_token</code> y <code>tokens_consumidos</code>); el contador se reinicia con la tarea "Reinicio del contador de tokens".
			</p>
			<table class="form-table" role="presentation"><tbody>
				<tr>
					<th scope="row">Comprobar antes de llamar</th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( "{$n}[tokens][bloquear]" ); ?>" value="1" <?php checked( ! empty( $s['tokens']['bloquear'] ) ); ?>> Bloquear cualquier llamada a OpenAI cuando se haya alcanzado el límite</label>
						<p class="description">Se aplica a todas las llamadas del plugin (backoffice, jobs, crons, al publicar y plantillas). La llamada que cruza el límite se completa; las siguientes se bloquean sin gastar tokens.</p>
					</td>
				</tr>
				<tr>
					<th scope="row">Administradores</th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( "{$n}[tokens][admin_exento]" ); ?>" value="1" <?php checked( ! empty( $s['tokens']['admin_exento'] ) ); ?>> Los usuarios con rol Administrador no tienen límite</label>
						<p class="description">Como hasta ahora: solo el rol Administrador está exento; editores y demás roles tienen límite. En los trabajos en segundo plano cuenta el usuario que los lanzó. Las tareas automáticas (crons, al publicar) no tienen usuario y siempre respetan el límite.</p>
					</td>
				</tr>
			</tbody></table>

			<h2 class="title">IA al publicar contenido</h2>
			<p>Llamadas a OpenAI que se lanzan solas al publicar o actualizar un contenido (módulo 5).<?php echo ticn_ia_modulo_activo( 'embeddings' ) ? '' : ' <strong>El módulo 5 está desactivado: no se ejecuta nada de esto.</strong>'; ?></p>
			<table class="form-table" role="presentation"><tbody>
				<tr>
					<th scope="row">Embeddings</th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( "{$n}[publicar][embeddings]" ); ?>" value="1" <?php checked( ! empty( $s['publicar']['embeddings'] ) ); ?>> Calcular el embedding al publicar/actualizar (1 llamada a OpenAI por guardado)</label>
						<p class="description">Necesario para los contenidos relacionados y las recomendaciones por similitud. La generación en lote desde el backoffice sigue disponible aunque esto esté desactivado.</p>
					</td>
				</tr>
				<tr>
					<th scope="row">Relacionados automáticos</th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( "{$n}[publicar][relacionados]" ); ?>" value="1" <?php checked( ! empty( $s['publicar']['relacionados'] ) ); ?>> Rellenar los relacionados tras publicar (traducción con OpenAI + noticias RSS + imágenes)</label>
						<p class="description">Requiere los embeddings. Solo se ejecuta si el contenido aún no tiene relacionados.</p>
					</td>
				</tr>
				<tr>
					<th scope="row">Tipos de contenido</th>
					<td>
						<fieldset>
						<?php foreach ( ticn_ia_tipos_publicables() as $pt => $label ) : ?>
							<label style="display:inline-block;min-width:220px;margin:0 12px 6px 0"><input type="checkbox" name="<?php echo esc_attr( "{$n}[publicar][tipos][]" ); ?>" value="<?php echo esc_attr( $pt ); ?>" <?php checked( in_array( $pt, $s['publicar']['tipos'], true ) ); ?>> <?php echo esc_html( $label ); ?> <code><?php echo esc_html( $pt ); ?></code></label>
						<?php endforeach; ?>
						</fieldset>
						<p class="description">Por defecto, Entradas (<code>post</code>) y Tendencias (<code>tendencia</code>), que son los tipos que admite el campo de relacionados internos.</p>
					</td>
				</tr>
			</tbody></table>

			<h2 class="title">Inactividad de contenidos IA</h2>
			<table class="form-table" role="presentation"><tbody>
				<tr>
					<th scope="row"><label for="ticn-ia-inact">Marcar como inactivo tras</label></th>
					<td><input type="number" min="1" max="365" id="ticn-ia-inact" class="small-text" name="<?php echo esc_attr( "{$n}[inactividad_dias]" ); ?>" value="<?php echo (int) $s['inactividad_dias']; ?>"> días sin cambios en el borrador</td>
				</tr>
				<tr>
					<th scope="row"><label for="ticn-ia-borrado">Enviar a la papelera tras</label></th>
					<td><input type="number" min="1" max="365" id="ticn-ia-borrado" class="small-text" name="<?php echo esc_attr( "{$n}[inactividad_dias_borrado]" ); ?>" value="<?php echo (int) $s['inactividad_dias_borrado']; ?>"> días en estado inactivo</td>
				</tr>
			</tbody></table>

			<?php submit_button(); ?>
		</form>
		<?php
		if ( function_exists( 'ticn_ia_render_herramientas' ) ) {
			ticn_ia_render_herramientas();
		}
		?>
	</div>
	<?php
}

/* -------------------------------------------------------------------------
 * Log del plugin
 * ---------------------------------------------------------------------- */

/**
 * Sustituye a error_log() en el código del plugin (antes había ~390 llamadas, algunas con
 * prompts, respuestas de la IA y payloads completos en el log del servidor en producción).
 *
 * - Con WP_DEBUG (o la constante TICN_IA_LOG en true): se registra todo, recortado a 4.000 caracteres.
 * - Sin WP_DEBUG: solo los errores (mensajes con "error", "fall", "excepción", "✗", "⚠", "bloquead"),
 *   recortados a 300 caracteres. El resto (trazas, prompts, respuestas) no se escribe.
 * - TICN_IA_LOG en false: no se registra nada.
 */
function ticn_ia_log( $mensaje ) {
	$mensaje = is_scalar( $mensaje ) ? (string) $mensaje : print_r( $mensaje, true );
	$detalle = defined( 'TICN_IA_LOG' ) ? (bool) TICN_IA_LOG : ( defined( 'WP_DEBUG' ) && WP_DEBUG );
	if ( defined( 'TICN_IA_LOG' ) && ! TICN_IA_LOG ) {
		return false;
	}
	if ( ! $detalle ) {
		if ( ! preg_match( '/error|fall|excepci|✗|⚠|bloquead/iu', $mensaje ) ) {
			return false;
		}
		$mensaje = mb_substr( $mensaje, 0, 300 );
	} else {
		$mensaje = mb_substr( $mensaje, 0, 4000 );
	}
	return error_log( $mensaje ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
}
