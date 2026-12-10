<?php

defined( 'ABSPATH' ) || exit; // [ticn-ia] sin acceso directo
/**
 * Interruptor de las tareas automáticas de IA (auditoría diaria, inactividad y
 * cola de jobs en background). En wp-config.php:
 *     define( 'TICN_DISABLE_IA_CRON', true );
 * Deja de programarlas, no las ejecuta aunque ya estén en cola y borra los
 * eventos pendientes (sin llamadas a OpenAI ni correos de aviso).
 */
function ticn_ia_cron_disabled() {
    // Constante TICN_DISABLE_IA_CRON o "Pausar todas" en Ajustes → TIC Negocios IA.
    // La (des)programación de los eventos la hace ticn_ia_cron_sync() (includes/settings.php).
    return ticn_ia_crons_pausados();
}
/**
 * Genera un enlace de autologin de un solo uso.
 * Soporta destino 'preview' (ver borrador) o 'edit' (editar en wp-admin).
 */
function preparar_enlace_autologin($user_id, $post_id, $destino = 'preview') {
    // [ticn-ia] Solo para el usuario actual, el dueño del job en curso, o si lo pide un administrador.
    if (!ticn_ia_puede_crear_autologin($user_id)) {
        return '';
    }
    $token = bin2hex(random_bytes(32));
    set_transient('autologin_ticket_' . $token, array(
        'user_id' => (int) $user_id,
        'post_id' => (int) $post_id,
        'destino' => $destino,
    ), 300); // 5 minutos de validez

    return add_query_arg(['ejecutar_login' => $token], home_url('/'));
}

/**
 * Autologin en dos pasos:
 *
 * Paso 1 (?ejecutar_login=TOKEN):
 *   - Valida el token, establece la cookie de sesión en ESTA respuesta.
 *   - Guarda la URL de destino en un segundo transient.
 *   - Devuelve una página HTML mínima que redirige a ?autologin_go=TOKEN2.
 *   El navegador procesa Set-Cookie de esta respuesta ANTES de seguir el redirect JS.
 *
 * Paso 2 (?autologin_go=TOKEN2):
 *   - Es un request completamente nuevo → el navegador ya envía la cookie.
 *   - WordPress autentica al usuario con normalidad (lee la cookie).
 *   - Redirige directamente al destino final.
 */
add_action('init', function() {

    // ── PASO 1 ──────────────────────────────────────────────────────────────
    if (isset($_GET['ejecutar_login'])) {
        $raw_token = sanitize_text_field($_GET['ejecutar_login']);
        // El frontend a veces le concatena "?preview=true" a la fuerza, generando "token?preview=true"
        $token = explode('?', $raw_token)[0];
        $token = explode('&', $token)[0]; // por si acaso le concatenan "&preview=true"
        
        $data  = get_transient('autologin_ticket_' . $token);

        if (!$data) {
            wp_die('El enlace ha expirado. Genera uno nuevo desde la App.');
        }

        delete_transient('autologin_ticket_' . $token);

        $user_id = (int) $data['user_id'];
        $post_id = (int) $data['post_id'];
        $destino = isset($data['destino']) ? $data['destino'] : 'preview';

        $user = get_userdata($user_id);
        if (!$user) {
            wp_die('Usuario no encontrado.');
        }

        $user = get_user_by('id', $user_id);

        if ($user) {
            wp_set_current_user($user_id, $user->user_login);
            wp_set_auth_cookie($user_id);
            wp_set_current_user($user_id);
            do_action('wp_login', $user->user_login, $user);
        }

        // Establecer sesión: limpiar primero, luego setear la nueva cookie
        // nocache_headers();
        // wp_clear_auth_cookie();
        // wp_set_current_user($user_id);
        // wp_set_auth_cookie($user_id, true, is_ssl());

        // Construir URL de destino final
        if ($destino === 'edit') {
            $dest_url = admin_url('post.php?post=' . $post_id . '&action=edit');
        } else {
            $post_obj = get_post($post_id);
            if ($post_obj && in_array($post_obj->post_status, array('draft', 'pending', 'auto-draft'), true)) {
                // get_preview_post_link genera nonce válido para el usuario ya establecido
                $dest_url = get_preview_post_link($post_id);

                // Si falla, lo construimos manualmente
                if (empty($dest_url)) {
                    $dest_url = add_query_arg(
                        array(
                            'p' => $post_id,
                            'preview' => 'true',
                            'post_type' => $post_obj->post_type
                        ),
                        home_url('/')
                    );

                }
            } else {
                $dest_url = get_permalink($post_id);
            }
        }

        // Guardar destino en transient de paso 2 (30 segundos, solo para el redirect)
        $token2 = bin2hex(random_bytes(16));
        set_transient('autologin_dest_' . $token2, $dest_url, 30);

        $step2_url = add_query_arg(['autologin_go' => $token2], home_url('/'));
        $safe_step2 = esc_url($step2_url);

        // HTML mínimo: el navegador procesa Set-Cookie de esta respuesta y LUEGO ejecuta el JS
        echo '<!DOCTYPE html><html><head><meta charset="utf-8">';
        echo '<meta http-equiv="refresh" content="0;url=' . $safe_step2 . '">';
        echo '</head><body>';
        echo '<script>window.location.replace(' . wp_json_encode($step2_url) . ');</script>';
        echo '</body></html>';
        exit;
    }

    // ── PASO 2 ──────────────────────────────────────────────────────────────
    if (isset($_GET['autologin_go'])) {
        $token2   = sanitize_text_field($_GET['autologin_go']);
        $dest_url = get_transient('autologin_dest_' . $token2);

        if (!$dest_url) {
            wp_die('El enlace ha expirado.');
        }

        delete_transient('autologin_dest_' . $token2);

        nocache_headers();
        wp_redirect($dest_url);
        exit;
    }

}, 1); // Prioridad 1: antes de cualquier otro hook de init
/**
 * Función para validar autenticación JWT
 * 
 * Esta función verifica que el usuario esté autenticado mediante JWT.
 * El plugin JWT Authentication ya procesa el token automáticamente y establece
 * el usuario actual si el token es válido.
 * 
 * Además, si el token es válido, loguea automáticamente al usuario en WordPress
 * estableciendo la sesión y las cookies de autenticación.
 * 
 * @param WP_REST_Request $request
 * @return bool|WP_Error True si el usuario está autenticado, WP_Error si no
 */
function validar_jwt_auth($request) {
    // Verificar si hay un usuario autenticado (el plugin JWT ya lo establece automáticamente)
    $user_id = get_current_user_id();
    
    if ($user_id === 0) {
        // No hay usuario autenticado
        // Verificar si hay un header Authorization presente
        $auth_header = $request->get_header('Authorization');
        if (!$auth_header) {
            $auth_header = !empty($_SERVER['HTTP_AUTHORIZATION']) ? sanitize_text_field($_SERVER['HTTP_AUTHORIZATION']) : false;
            if (!$auth_header) {
                $auth_header = !empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) ? sanitize_text_field($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) : false;
            }
        }

        if (!$auth_header) {
            return new WP_Error(
                'jwt_auth_no_auth_header',
                'Authorization header no encontrado. Se requiere autenticación JWT.',
                array('status' => 401)
            );
        }

        // Hay header pero el usuario no está autenticado, el token es inválido
        return new WP_Error(
            'jwt_auth_invalid_token',
            'Token JWT inválido o expirado. Por favor, inicie sesión nuevamente.',
            array('status' => 401)
        );
    }
    
    // $token_autologin = get_field('token_autologin', 'user_'. $user_id);
    // if($token_autologin){
    //     $token_autologin = bin2hex(random_bytes(32));
    // }
    // // 2. Guardar en un transient por 3 minutos (tiempo suficiente para hacer click)
    // // Guardamos el ID del usuario y el ID del post
    // set_transient('autologin', array(
    //     'user_id' => $user_id,
    //     'token_autologin' => $token_autologin
    // ), 3 * MINUTE_IN_SECONDS);
    
    return true;
}

// add_action('init', function() {
//     $data = get_transient('autologin');
//     if($data && !is_user_logged_in()){
//         $user_id = $data['user_id'];
//         $token = $data['token_autologin'];

//         $token_user = get_field('token_autologin', 'user_'. $user_id);

//         if($token == $token_user){
//             delete_transient('autologin');
//             auto_login_usuario_wordpress($user_id);
//         }

//     }
// });

/**
 * Función para auto-loguear a un usuario en WordPress
 * 
 * Esta función establece la sesión de WordPress para el usuario,
 * lo que permite que quede logueado en el sistema después de acceder
 * a un endpoint de la API con un token JWT válido.
 * 
 * @param int $user_id ID del usuario a loguear
 * @return void
 */
function auto_login_usuario_wordpress($user_id) {
    // Verificar que el usuario existe
    $user = get_userdata($user_id);
    if (!$user) {
        return;
    }

    $current_user = wp_get_current_user();
    
    ticn_ia_log('Usuario encontrado: ' . $user->user_login);
    ticn_ia_log('Usuario actual: ' . $current_user->user_login);

    // Establecer el usuario actual
    wp_set_current_user($user_id, $user->user_login);
    
    // Establecer las cookies de autenticación de WordPress
    // El parámetro 'true' hace que la sesión sea persistente (remember me)
    wp_set_auth_cookie($user_id, true);
    
    // Disparar el hook de login de WordPress
    do_action('wp_login', $user->user_login, $user);
}

function validar_rol_administrador($request) {
    // CORREGIDO: antes devolvía true cuando NO había usuario (visitante anónimo) y, combinado con
    // validar_jwt_auth() (que devuelve un WP_Error, que en PHP vale true dentro de &&), dejaba las
    // rutas "solo admin" (crear-usuario, eliminar-usuario...) abiertas a cualquiera.
    // Ahora la autorización real la hace ticn_ia_rest_permiso() (includes/settings.php).
    $current_user = get_userdata(get_current_user_id());
    return $current_user && in_array('administrator', (array) $current_user->roles, true);
}

/**
 * Agregar user_role a la respuesta del endpoint JWT
 * 
 * Este filtro modifica la respuesta del endpoint /wp-json/jwt-auth/v1/token
 * para incluir el rol del usuario.
 * 
 * @param array $data Datos de la respuesta
 * @param WP_User $user Objeto del usuario
 * @return array Datos modificados con el rol del usuario
 */
function agregar_datos_extra_jwt_response($data, $user) {
    $data['user_id'] = $user->ID;
    // Obtener los roles del usuario
    if (isset($user->roles) && is_array($user->roles) && !empty($user->roles)) {
        // Obtener el primer rol (rol principal)
        $user_role = reset($user->roles);
        // Agregar el rol a la respuesta
        $data['user_role'] = $user_role;
    } else {
        // Si no hay roles, usar 'subscriber' como predeterminado
        $data['user_role'] = 'subscriber';
    }
    
    return $data;
}
add_filter('jwt_auth_token_before_dispatch', 'agregar_datos_extra_jwt_response', 10, 2);

/**
 * Función helper para crear logs de acciones del sistema
 * 
 * @param string $accion Descripción de la acción realizada
 * @param string $url URL relacionada con la acción (opcional)
 * @param string $categoria_utilizada Categoría o tecnología utilizada (opcional)
 * @param string $prompt_utilizado Prompt utilizado (opcional)
 * @return int|false ID del log creado o false si falla
 */
/**
 * Crear log de acción
 * 
 * @param string $accion Descripción de la acción
 * @param string $url URL relacionada (opcional)
 * @param string $categoria_utilizada Categoría utilizada (opcional)
 * @param string $prompt_utilizado Prompt utilizado (opcional)
 * @param int|null $user_id ID del usuario (opcional, si null usa el actual)
 * @return int|false ID del log creado o false si falla
 */
function crear_log_accion($accion, $url = '', $categoria_utilizada = '', $prompt_utilizado = '', $user_id = null) {
    // Obtener información del usuario actual (responsable)
    // Si se pasa user_id, usarlo; sino usar el actual
    if ($user_id === null) {
        $current_user_id = get_current_user_id();
    } else {
        $current_user_id = intval($user_id);
    }
    
    if ($current_user_id === 0) {
        // Si no hay usuario autenticado, no crear log
        return false;
    }
    
    $current_user = get_userdata($current_user_id);
    if (!$current_user) {
        return false;
    }
    
    // Obtener datos del responsable como texto
    $responsable_nombre = $current_user->display_name ?: ($current_user->first_name . ' ' . $current_user->last_name);
    $responsable_email = $current_user->user_email;
    $responsable_rol = '';
    if (!empty($current_user->roles) && is_array($current_user->roles)) {
        $responsable_rol = strtoupper(reset($current_user->roles));
    }
    
    // Crear el post de tipo log
    $log_post = array(
        'post_title'   => $accion,
        'post_content' => '',
        'post_status'  => 'publish',
        'post_type'    => 'log',
        'post_date'    => current_time('mysql'),
    );
    
    $log_id = wp_insert_post($log_post);
    
    if (is_wp_error($log_id) || $log_id === 0) {
        // Si falla la creación, loguear error pero no interrumpir el flujo
        if (defined('WP_DEBUG') && WP_DEBUG) {
            ticn_ia_log('Error al crear log: ' . (is_wp_error($log_id) ? $log_id->get_error_message() : 'ID inválido'));
        }
        return false;
    }
    
    // Guardar campos como meta fields (texto)
    update_field('accion', sanitize_text_field($accion), $log_id);
    $url = ticn_ia_redactar_url($url); // [ticn-ia] sin tokens de reset/autologin en los logs
    update_field('url', esc_url_raw($url), $log_id);
    update_field('responsable_nombre', sanitize_text_field($responsable_nombre), $log_id);
    update_field('responsable_email', sanitize_email($responsable_email), $log_id);
    update_field('responsable_rol', sanitize_text_field($responsable_rol), $log_id);
    update_field('categoria_utilizada', sanitize_text_field($categoria_utilizada), $log_id);
    update_field('prompt_utilizado', sanitize_textarea_field($prompt_utilizado), $log_id);
    
    // También guardar como post_meta por si acaso
    update_post_meta($log_id, 'accion', sanitize_text_field($accion));
    update_post_meta($log_id, 'url', esc_url_raw($url));
    update_post_meta($log_id, 'responsable_nombre', sanitize_text_field($responsable_nombre));
    update_post_meta($log_id, 'responsable_email', sanitize_email($responsable_email));
    update_post_meta($log_id, 'responsable_rol', sanitize_text_field($responsable_rol));
    update_post_meta($log_id, 'categoria_utilizada', sanitize_text_field($categoria_utilizada));
    update_post_meta($log_id, 'prompt_utilizado', sanitize_textarea_field($prompt_utilizado));
    
    return $log_id;
}

function get_fonts_search(){
    $texto_fuentes = <<<FUENTES
    LISTADO DE FUENTES PRIORITARIAS PARA LA REDACCIÓN:
    Debes basar el tono, la terminología y, cuando sea posible, los datos/ejemplos en las siguientes fuentes jerarquizadas:

    NIVEL 1: FUENTES INSTITUCIONALES (Alta Fiabilidad & Normativa)
    - Comisión Europea (Digital Europe / CORDIS): Para programas, ayudas y legislación IA/Ciberseguridad.
    - Acelera PYME (Red.es): Guías y herramientas oficiales para PYMEs españolas.
    - ENISA / Ministerio de Industria: Financiación e innovación.
    - INCIBE: Ciberseguridad oficial para ciudadanos y empresas.
    - Ministerio para la Transformación Digital: Estrategias nacionales.
    - Oficina AceleraPyme (Cámara Valencia): Para contexto local o casos de éxito territoriales.

    NIVEL 2: SECTORIALES Y TÉCNICAS (Prospectiva & Expertos)
    - OECD / Observatory of Digital Transformation: Impacto económico.
    - World Economic Forum (WEF): Tendencias macro y sociedad digital.
    - MIT Technology Review: Innovación profunda (ej. Blockchain, Gemelos Digitales).
    - Harvard Business Review (HBR): Estrategia de gestión del cambio.
    - EIT Digital: Casos europeos de transformación.

    NIVEL 3: EMPRESARIALES (Aplicabilidad Práctica)
    - Google (Think with Google): Analítica y consumo digital.
    - Microsoft Learn / AI Hub: Casos de productividad y automatización.
    - IBM Research: Computación cuántica, Cloud, Ciberseguridad industrial.
    - Informes Consultoras (PwC, Deloitte, Accenture): Estrategia TIC corporativa.
    - Blogs Marketing (HubSpot/Semrush): Para secciones de SEO o Inbound.

    NIVEL 4: ACADÉMICAS (Profundidad)
    - Universitat Politècnica de València (UPV) y Universitat de València (UV): Innovación local, papers sobre economía digital.
    - EU Publications (Open Access): Informes técnicos (ej. AI Watch).

    NIVEL 5: ACTUALIDAD (Simulación de datos dinámicos)
    - Redacta con un enfoque de "Noticia reciente" o "Tendencia actual", simulando la frescura que darían fuentes como Google News o Feeds RSS oficiales.
    FUENTES;

    $instrucciones_prompt = <<<INSTRUCCIONESPROMPT
        INSTRUCCIONES DE USO DE FUENTES:
        1. Si mencionas normativas o ayudas, cita o alinea el discurso con las fuentes de NIVEL 1.
        2. Para explicaciones técnicas complejas, usa el rigor del NIVEL 2 y 4.
        3. Para ejemplos de aplicación en negocio, usa el enfoque del NIVEL 3.
        4. Si el contenido permite un enfoque local (España/Valencia), prioriza menciones a Acelera PYME, UPV/UV o Cámara Valencia.
        INSTRUCCIONESPROMPT;

    $obj_return = array(
        'prompt' => $texto_fuentes,
        'instrucciones_prompt' => $instrucciones_prompt
    );

    return $obj_return;
}

/**
 * Función auxiliar para registrar tiempos de ejecución en los logs de WordPress
 * 
 * @param string $operacion Identificador de la operación (ej: "FASE 1 - Embeddings", "API OpenAI")
 * @param float $tiempo_segundos Tiempo transcurrido en segundos
 * @param string $info_contextual Información adicional contextual (opcional)
 * @return void
 */
function registrar_tiempo_ejecucion($operacion, $tiempo_segundos, $info_contextual = '') {
    // Formatear tiempo con 3 decimales
    $tiempo_formateado = number_format($tiempo_segundos, 3, '.', '') . 's';
    
    // Construir mensaje completo
    $mensaje = '[TIEMPO EJECUCIÓN] ' . $operacion . ': ' . $tiempo_formateado;
    if (!empty($info_contextual)) {
        $mensaje .= ' | ' . $info_contextual;
    }
    
    // Registrar en los logs de WordPress usando error_log
    ticn_ia_log($mensaje);
}

/*
    Crea usuario.
    Campos requeridos:
      - nombre_completo (nombre completo)
      - user_email
      - role ('administrator' o 'editor')
      - enviar_enlace (boolean, opcional): Si es true, se envía un correo con enlace para generar contraseña
      - user_pass (opcional): Requerido solo si enviar_enlace es false o no está presente
*/
function custom_crear_usuario_endpoint($request) {
    $params = $request->get_json_params();

    // Validar campos obligatorios básicos
    if (
        empty($params['nombre']) ||
        empty($params['email']) ||
        empty($params['rol'])
    ) {
        return new WP_Error('missing_fields', 'Los campos nombre, email y rol son obligatorios.', array('status' => 400));
    }

    // Verificar si se debe enviar enlace de generación de contraseña
    // Acepta: true, 'true', '1', 1
    $enviar_enlace = false;
    if (isset($params['enviarEnlaceContrasena'])) {
        $enviar_enlace = $params['enviarEnlaceContrasena'] === true 
            || $params['enviarEnlaceContrasena'] === 'true' 
            || $params['enviarEnlaceContrasena'] === '1' 
            || $params['enviarEnlaceContrasena'] === 1;
    }

    // Si no se envía enlace, el password es obligatorio
    if (!$enviar_enlace && empty($params['password'])) {
        return new WP_Error('missing_fields', 'El campo user_pass es obligatorio cuando enviar_enlace está deshabilitado.', array('status' => 400));
    }

    // Solo permitir roles: administrator o editor
    $role = sanitize_text_field($params['rol']);
    if ($role !== 'administrator' && $role !== 'editor') {
        return new WP_Error('invalid_role', 'El role debe ser "administrator" o "editor".', array('status' => 400));
    }

    // Validar formato de email
    $email = sanitize_email($params['email']);
    if (!is_email($email)) {
        return new WP_Error('invalid_email', 'El formato del email no es válido.', array('status' => 400));
    }

    // Verificar si el email ya existe
    if (email_exists($email)) {
        return new WP_Error('email_exists', 'El email ya está registrado.', array('status' => 400));
    }

    // Generar user_login a partir del nombre completo + email si necesario
    $user_login = strtolower(trim(preg_replace('/[^a-z0-9]/', '', remove_accents($params['nombre']))));
    if (strlen($user_login) < 4) {
        $user_login = strtolower(sanitize_user(current(explode('@', $email))));
    }
    // Asegurarse que sea único
    $original_user_login = $user_login;
    $i = 1;
    while (username_exists($user_login)) {
        $user_login = $original_user_login . $i;
        $i++;
    }

    // Descomponer nombre completo en nombre y apellido (opcional)
    $nombre_completo = trim($params['nombre']);
    $partes_nombre = explode(' ', $nombre_completo, 2);
    $first_name = isset($partes_nombre[0]) ? $partes_nombre[0] : '';
    $last_name = isset($partes_nombre[1]) ? $partes_nombre[1] : '';

    // Preparar datos del usuario
    $userdata = array(
        'user_login'    => $user_login,
        'user_email'    => $email,
        'role'          => $role,
        'first_name'    => sanitize_text_field($first_name),
        'last_name'     => sanitize_text_field($last_name),
        'display_name'  => $nombre_completo,
    );

    // Si no se envía enlace, agregar password directamente
    if (!$enviar_enlace) {
        $userdata['user_pass'] = $params['password'];
    } else {
        // Generar una contraseña temporal aleatoria (WordPress requiere password)
        // Esta contraseña será reemplazada cuando el usuario use el enlace
        $userdata['user_pass'] = wp_generate_password(20, true, true);
    }

    // Crear usuario
    $user_id = wp_insert_user($userdata);

    if (is_wp_error($user_id)) {
        return new WP_Error('cannot_create', $user_id->get_error_message(), array('status' => 400));
    }

    // Crear log de creación de usuario
    crear_log_accion(
        'Creó usuario: ' . $nombre_completo . ' (' . $email . ') con rol ' . $role,
        admin_url('user-edit.php?user_id=' . $user_id)
    );

    // Si se debe enviar enlace de generación de contraseña
    if ($enviar_enlace) {
        // Generar token único de 32 caracteres
        $token = bin2hex(random_bytes(32));
        
        // Establecer expiración (24 horas desde ahora)
        $expires_at = time() + (24 * 60 * 60); // 24 horas en segundos

        // Guardar token y expiración usando ACF
        update_field('password_reset_token', ticn_ia_hash_reset_token($token), 'user_' . $user_id); // [ticn-ia] solo el hash
        update_field('password_reset_token_expires', $expires_at, 'user_' . $user_id);

        // Obtener URL base del frontend
        $frontend_url = 'http://localhost:3000';
        if (defined('FRONTEND_URL') && constant('FRONTEND_URL')) {
            $frontend_url = constant('FRONTEND_URL');
        } elseif (get_option('frontend_url')) {
            $frontend_url = get_option('frontend_url');
        }
        $reset_url = $frontend_url . '/auth/change-password?token=' . urlencode($token);

        // Obtener datos del usuario creado
        $user = get_userdata($user_id);

        // Preparar contenido del correo para generación de contraseña inicial
        $asunto = 'Bienvenido - Genera tu contraseña';
        $contenido = '
            <html>
            <body style="font-family: Arial, sans-serif; line-height: 1.6; color: #333;">
                <div style="max-width: 600px; margin: 0 auto; padding: 20px;">
                    <h2 style="color: #333;">Bienvenido a ' . esc_html(get_bloginfo('name')) . '</h2>
                    <p>Hola ' . esc_html($nombre_completo) . ',</p>
                    <p>Tu cuenta ha sido creada exitosamente. Para completar tu registro, necesitas generar tu contraseña.</p>
                    <p>Haz clic en el siguiente enlace para generar tu contraseña:</p>
                    <p style="margin: 30px 0;">
                        <a href="' . esc_url($reset_url) . '" style="background-color: #0073aa; color: #ffffff; padding: 12px 24px; text-decoration: none; border-radius: 4px; display: inline-block;">Generar contraseña</a>
                    </p>
                    <p>O copia y pega este enlace en tu navegador:</p>
                    <p style="word-break: break-all; color: #0073aa;">' . esc_url($reset_url) . '</p>
                    <p><strong>Este enlace expirará en 24 horas.</strong></p>
                    <p style="margin-top: 30px; font-size: 12px; color: #666;">Si no solicitaste esta cuenta, puedes ignorar este correo de forma segura.</p>
                </div>
            </body>
            </html>
        ';

        // Enviar correo
        $resultado_correo = enviar_correo($email, $asunto, $contenido);

        // Crear log de envío de enlace de generación de contraseña inicial
        crear_log_accion(
            'Envió enlace de generación de contraseña inicial a usuario: ' . $nombre_completo . ' (' . $email . ')',
            '' // [ticn-ia] El enlace lleva el token de reset: no se guarda en el log.
        );

        // Si hubo un error al enviar el correo, loguear pero no fallar la creación del usuario
        if (is_wp_error($resultado_correo)) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                ticn_ia_log('Error al enviar correo de generación de contraseña para usuario ID: ' . $user_id . ' - ' . $resultado_correo->get_error_message());
            }
            
            return array(
                'success' => true,
                'user_id' => $user_id,
                'warning' => 'Usuario creado pero no se pudo enviar el correo con el enlace de generación de contraseña.',
            );
        }
    }

    return array(
        'success' => true,
        'user_id' => $user_id,
        'enviar_enlace' => $enviar_enlace,
    );
}

// Callback para editar usuarios
function custom_editar_usuario_endpoint($request) {
    $params = $request->get_json_params();
    $user_id = intval($request['id']);

    $user = get_userdata($user_id);
    if (!$user) {
        return new WP_Error('not_found', 'El usuario no existe.', array('status' => 404));
    }

    if (!current_user_can('edit_user', $user_id)) {
        return new WP_Error('forbidden', 'No tienes permisos para editar este usuario.', array('status' => 403));
    }

    $userdata = array('ID' => $user_id);

    // Solo editar los campos específicos: nombre_completo, user_email, role
    if (isset($params['nombre'])) {
        $nombre_completo = trim($params['nombre']);
        $partes_nombre = explode(' ', $nombre_completo, 2);
        $first_name = isset($partes_nombre[0]) ? $partes_nombre[0] : '';
        $last_name = isset($partes_nombre[1]) ? $partes_nombre[1] : '';
        $userdata['first_name'] = sanitize_text_field($first_name);
        $userdata['last_name'] = sanitize_text_field($last_name);
        $userdata['display_name'] = $nombre_completo;
    }
    if (isset($params['email'])) {
        $userdata['user_email'] = sanitize_email($params['email']);
    }
    if (isset($params['rol'])) {
        $role = sanitize_text_field($params['rol']);
        if ($role !== 'administrator' && $role !== 'editor') {
            return new WP_Error('invalid_role', 'El role debe ser "administrator" o "editor".', array('status' => 400));
        }
        $userdata['role'] = $role;
    }
    if (isset($params['password'])) {
        $userdata['user_pass'] = $params['password'];
    }
    // No permitir cambiar contraseña desde este endpoint (solo al crear)

    $result = wp_update_user($userdata);

    if (is_wp_error($result)) {
        return new WP_Error('cannot_edit', $result->get_error_message(), array('status' => 400));
    }

    // Obtener datos actualizados del usuario para el log
    $user_actualizado = get_userdata($user_id);
    $campos_modificados = array();
    if (isset($params['nombre'])) {
        $campos_modificados[] = 'nombre';
    }
    if (isset($params['email'])) {
        $campos_modificados[] = 'email';
    }
    if (isset($params['rol'])) {
        $campos_modificados[] = 'rol';
    }
    if (isset($params['password'])) {
        $campos_modificados[] = 'contraseña';
    }

    // Crear log de edición de usuario
    crear_log_accion(
        'Editó usuario: ' . $user_actualizado->display_name . ' (' . $user_actualizado->user_email . ') - Campos modificados: ' . implode(', ', $campos_modificados),
        admin_url('user-edit.php?user_id=' . $user_id)
    );

    return array(
        'success' => true,
        'user_id' => $user_id,
    );
}

// Callback para eliminar usuarios
function custom_eliminar_usuario_endpoint($request) {
    $loggeed_user_id = get_current_user_id();
    $logged_user = get_userdata($loggeed_user_id);

    $user_id = intval($request['id']);

    $user = get_userdata($user_id);
    if (!$user) {
        return new WP_Error('not_found', 'El usuario no existe.', array('status' => 404));
    }

    // Si el rol es editor que no se pueda eliminar
    if (in_array('editor', $logged_user->roles)) {
        return new WP_Error('forbidden', 'No puedes eliminar usuarios.', array('status' => 403));
    }
    
    // Si el rol es administrador que se pueda eliminar
    // if (in_array('administrator', $user->roles)) {
    //     return new WP_Error('forbidden', 'No puedes eliminar un usuario administrador.', array('status' => 403));
    // }

    // Guardar información del usuario antes de eliminarlo para el log
    $user_nombre = $user->display_name ?: ($user->first_name . ' ' . $user->last_name);
    $user_email = $user->user_email;
    $user_rol = '';
    if (!empty($user->roles) && is_array($user->roles)) {
        $user_rol = strtoupper(reset($user->roles));
    }

    require_once ABSPATH . 'wp-admin/includes/user.php';

    $result = wp_delete_user($user_id);

    if (!$result) {
        return new WP_Error('cannot_delete', 'No se pudo eliminar el usuario.', array('status' => 400));
    }

    // Crear log de eliminación de usuario (después de eliminar para tener los datos guardados)
    crear_log_accion(
        'Eliminó usuario: ' . $user_nombre . ' (' . $user_email . ') con rol ' . $user_rol,
        admin_url('users.php')
    );

    return array(
        'success' => true,
        'user_id' => $user_id,
    );
}

// Callback para eliminar landing
function custom_eliminar_landing_endpoint($request) {
    $current_user_id = get_current_user_id();
    $current_user = get_userdata($current_user_id);

    $landing_id = intval($request['id']);

    $post = get_post($landing_id);
    if (!$post || $post->post_type !== 'page') {
        return new WP_Error('not_found', 'La landing no existe.', array('status' => 404));
    }

    // Solo permitir eliminar landings si el usuario es administrador
    if (!in_array('administrator', $current_user->roles) && !in_array('editor', $current_user->roles)) {
        return new WP_Error('forbidden', 'No tienes permiso para eliminar landings.', array('status' => 403));
    }

    // (Opcional) Solo permitir eliminar si el template es landing (ejemplo: template-landing.php)
    $template = get_page_template_slug($landing_id);
    if ($template !== 'page-landing.php') {
        return new WP_Error('forbidden', 'Solo se pueden eliminar páginas con template de landing.', array('status' => 403));
    }

    $result = ticn_ia_borrar_post($landing_id, 'landing'); // [ticn-ia] a la papelera; antes borrado definitivo

    if (!$result) {
        return new WP_Error('cannot_delete', 'No se pudo eliminar la landing.', array('status' => 400));
    }

    return array(
        'success' => true,
        'landing_id' => $landing_id,
    );
}

// Callback para publicar landing
/**
 * Endpoint para publicar un landing cambiando su estado a 'publish'.
 * Parámetros:
 *   - id: int (ID del landing a publicar)
 * Retorna el mismo objeto que el listado de landings.
 */
function custom_publicar_landing_endpoint($request) {
    $landing_id = intval($request['id']);

    $post = get_post($landing_id);
    if (!$post || $post->post_type !== 'page') {
        return new WP_Error('not_found', 'La landing no existe.', array('status' => 404));
    }

    // Verificar que tiene el template correcto
    $template = get_page_template_slug($landing_id);
    if ($template !== 'page-landing.php') {
        return new WP_Error('forbidden', 'Solo se pueden publicar páginas con template de landing.', array('status' => 403));
    }

    // Si ya está publicado, retornar el objeto sin cambios
    if ($post->post_status === 'publish') {
        $author_data = get_userdata($post->post_author);
        return array(
            'success' => true,
            'landing' => array(
                'ID'           => $post->ID,
                'title'        => $post->post_title,
                'slug'         => $post->post_name,
                'status'       => $post->post_status,
                'date'         => $post->post_date,
                'modified'     => $post->post_modified,
                'author_id'    => $post->post_author,
                'menu_order'   => $post->menu_order,
                'permalink'    => get_permalink($post->ID),
                'edit_link'    => get_edit_post_link($post->ID),
                'author'       => $author_data ? $author_data->display_name : '',
                'author_role'  => $author_data ? $author_data->roles : array(),
            )
        );
    }

    // Publicar el landing
    $result = wp_update_post(array(
        'ID' => $landing_id,
        'post_status' => 'publish'
    ), true);

    if (is_wp_error($result)) {
        return new WP_Error('cannot_publish', 'No se pudo publicar la landing: ' . $result->get_error_message(), array('status' => 400));
    }

    if (!$result) {
        return new WP_Error('cannot_publish', 'No se pudo publicar la landing.', array('status' => 400));
    }

    // Obtener el post actualizado
    $post = get_post($landing_id);
    if (!$post) {
        return new WP_Error('not_found', 'La landing no existe después de publicar.', array('status' => 404));
    }

    $author_data = get_userdata($post->post_author);

    // Retornar el objeto con la misma estructura que el listado
    return array(
        'success' => true,
        'landing' => array(
            'ID'           => $post->ID,
            'title'        => $post->post_title,
            'slug'         => $post->post_name,
            'status'       => $post->post_status,
            'date'         => $post->post_date,
            'modified'     => $post->post_modified,
            'author_id'    => $post->post_author,
            'menu_order'   => $post->menu_order,
            'permalink'    => get_permalink($post->ID),
            'edit_link'    => get_edit_post_link($post->ID),
            'author'       => $author_data ? $author_data->display_name : '',
            'author_role'  => $author_data ? $author_data->roles : array(),
        )
    );
}

// Callback para listar usuarios
/**
 * Endpoint para listar usuarios con paginación, buscador y ordenamiento.
 * Parámetros GET:
 *   - page: int (número de página, empieza en 1)
 *   - per_page: int (usuarios por página)
 *   - search: string (busca en nombre, apellido, display_name o email)
 *   - orderby: string ('ID', 'user_login', 'user_email', 'display_name', etc)
 *   - order: string ('ASC' o 'DESC')
 */
function custom_listar_usuarios_endpoint($request) {
    $page     = max(1, intval($request->get_param('page')));
    $per_page = intval($request->get_param('per_page'));
    if ($per_page <= 0) $per_page = 10; // default 10 usuarios por página

    $search = $request->get_param('search');
    $orderby = $request->get_param('orderby');
    $order = strtoupper($request->get_param('order')) === 'DESC' ? 'DESC' : 'ASC';

    // Solo permitir ciertos valores en orderby
    $allowed_orderby = array('ID', 'user_login', 'user_email', 'display_name', 'user_nicename');
    if (!in_array($orderby, $allowed_orderby)) {
        $orderby = 'ID';
    }

    $args = array(
        'number' => $per_page,
        'paged' => $page,
        'orderby' => $orderby,
        'order'   => $order,
        'fields'  => array('ID', 'user_login', 'user_email', 'display_name', 'first_name', 'last_name', 'roles'),
    );

    if (!empty($search)) {
        // El search hace match en nombre, apellido, display_name y email
        $args['search']         = '*' . esc_attr($search) . '*';
        $args['search_columns'] = array('user_login','user_email','user_nicename','display_name','first_name','last_name');
    }

    $user_query = new WP_User_Query($args);
    $users = array();

    foreach ($user_query->get_results() as $user) {
        $roles = array();
        if (is_object($user)) {
            $user_data = get_userdata($user->ID);
            if ($user_data && isset($user_data->roles)) {
                $roles = $user_data->roles;
            }
        }

        $user_registered = '';
        if (is_object($user) && isset($user->user_registered)) {
            $user_registered = $user->user_registered;
        } else {
            $user_data = get_userdata($user->ID);
            if ($user_data && isset($user_data->user_registered)) {
                $user_registered = $user_data->user_registered;
            }
        }
        
        $users[] = array(
            'ID'             => $user->ID,
            'user_login'     => $user->user_login,
            'user_email'     => $user->user_email,
            'display_name'   => $user->display_name,
            'first_name'     => get_user_meta($user->ID, 'first_name', true),
            'last_name'      => get_user_meta($user->ID, 'last_name', true),
            'roles'          => $roles,
            'user_registered'=> $user_registered,
        );
    }

    // Contar total de usuarios para paginación
    $total_users = intval($user_query->get_total());

    return array(
        'success'     => true,
        'users'       => $users,
        'total_users' => $total_users,
        'total_pages' => $per_page > 0 ? ceil($total_users / $per_page) : 1,
        'page'        => $page,
        'per_page'    => $per_page,
    );
}

// Callback para listar páginas con template landing
/**
 * Endpoint para listar páginas con template landing con paginación y buscador.
 * Parámetros GET:
 *   - page: int (número de página, empieza en 1)
 *   - per_page: int (páginas por página)
 *   - search: string (busca en título y contenido)
 *   - orderby: string ('ID', 'title', 'date', 'modified', etc)
 *   - order: string ('ASC' o 'DESC')
 */
function custom_listar_paginas_landing_endpoint($request) {
    $page     = max(1, intval($request->get_param('page')));
    $per_page = intval($request->get_param('per_page'));
    $status = $request->get_param('estados') ?? 'any';
    $user_id = get_current_user_id();
    if ($per_page <= 0) $per_page = 10; // default 10 páginas por página

    $search = $request->get_param('search');
    $orderby = $request->get_param('orderby');
    $order = strtoupper($request->get_param('order')) === 'DESC' ? 'DESC' : 'ASC';

    // Solo permitir ciertos valores en orderby
    $allowed_orderby = array('ID', 'title', 'date', 'modified', 'menu_order');
    if (!in_array($orderby, $allowed_orderby)) {
        $orderby = 'ID';
    }

    $args = array(
        'post_type'      => 'page',
        'post_status'    => $status, // Incluir todas las páginas (publicadas, borradores, etc)
        'posts_per_page' => $per_page,
        'paged'          => $page,
        'orderby'        => $orderby,
        'order'          => $order,
        'meta_query'     => array(
            array(
                'key'     => '_wp_page_template',
                'value'   => 'page-landing.php',
                'compare' => '='
            )
        )
    );

    // Agregar búsqueda si se proporciona
    if (!empty($search)) {
        $args['s'] = sanitize_text_field($search);
    }

    $query = new WP_Query($args);
    $landings = array();

    foreach ($query->get_posts() as $post) {
        $landings[] = array(
            'ID'           => $post->ID,
            'title'        => $post->post_title,
            'slug'         => $post->post_name,
            'status'       => $post->post_status,
            'date'         => $post->post_date,
            'modified'     => $post->post_modified,
            'author_id'    => $post->post_author,
            'menu_order'   => $post->menu_order,
            'permalink'    => $post->post_status == "draft" ? preparar_enlace_autologin($user_id, $post->ID, 'preview') : get_permalink($post->ID),
            'edit_link'    => $post->post_status == "draft" ? preparar_enlace_autologin($user_id, $post->ID, 'edit') : get_edit_post_link($post->ID),
            'author'       => get_userdata($post->post_author)->display_name,
            'author_role'  => get_userdata($post->post_author)->roles,
        );
    }

    // Contar total de páginas para paginación
    $total_pages_count = intval($query->found_posts);

    return array(
        'success'        => true,
        'landings'       => $landings,
        'total_pages'    => $per_page > 0 ? ceil($total_pages_count / $per_page) : 1,
        'total'          => $total_pages_count,
        'page'           => $page,
        'per_page'       => $per_page,
    );
}

// Callback para listar categorías de tecnologia con subcategorías y opciones ACF
/**
 * Endpoint para listar categorías de tecnologia con sus subcategorías y opciones de campos ACF.
 * Retorna:
 *   - tecnologias: array de categorías con sus subcategorías
 *   - segmentacion_de_usuarios: array de opciones del campo ACF
 *   - intencion_de_usuario: array de opciones del campo ACF
 */
function custom_listar_categorias_y_opciones_endpoint($request) {
    // Obtener todas las categorías de tecnologia (jerárquicas)
    $tecnologias = get_terms(array(
        'taxonomy'   => 'tecnologia',
        'hide_empty' => false,
        'orderby'    => 'name',
        'order'      => 'ASC',
    ));

    // Si hay error, retornar vacío
    if (is_wp_error($tecnologias)) {
        $tecnologias = array();
    }

    // Organizar categorías con sus subcategorías
    $categorias_organizadas = array();
    $subcategorias_map = array();

    // Primero, separar categorías principales (sin parent) y subcategorías
    foreach ($tecnologias as $term) {
        if ($term->parent == 0) {
            // Es una categoría principal
            $categorias_organizadas[] = array(
                'ID'           => $term->term_id,
                'name'         => $term->name,
                'slug'         => $term->slug,
                'description'  => $term->description,
                'count'        => $term->count,
                'subcategorias' => array(),
            );
        } else {
            // Es una subcategoría
            if (!isset($subcategorias_map[$term->parent])) {
                $subcategorias_map[$term->parent] = array();
            }
            $subcategorias_map[$term->parent][] = array(
                'ID'          => $term->term_id,
                'name'        => $term->name,
                'slug'        => $term->slug,
                'description' => $term->description,
                'count'       => $term->count,
            );
        }
    }

    // Agregar subcategorías a sus categorías principales
    foreach ($categorias_organizadas as &$categoria) {
        if (isset($subcategorias_map[$categoria['ID']])) {
            $categoria['subcategorias'] = $subcategorias_map[$categoria['ID']];
        }
    }

    // Obtener opciones del campo ACF segmentacion_de_usuarios
    $field_segmentacion = acf_get_field('segmentacion_de_usuarios');
    // Si no se encuentra por name, intentar por key
    if (!$field_segmentacion) {
        $field_segmentacion = acf_get_field('field_68cb440459877');
    }
    $opciones_segmentacion = array();
    if ($field_segmentacion && isset($field_segmentacion['choices'])) {
        foreach ($field_segmentacion['choices'] as $value => $label) {
            $opciones_segmentacion[] = array(
                'value' => $value,
                'label' => $label,
            );
        }
    }

    // Obtener opciones del campo ACF intencion_de_usuario
    $field_intencion = acf_get_field('intencion_de_usuario');
    // Si no se encuentra por name, intentar por key
    if (!$field_intencion) {
        $field_intencion = acf_get_field('field_68cc6201597f9');
    }
    $opciones_intencion = array();
    if ($field_intencion && isset($field_intencion['choices'])) {
        foreach ($field_intencion['choices'] as $value => $label) {
            $opciones_intencion[] = array(
                'value' => $value,
                'label' => $label,
            );
        }
    }

    return array(
        'success'                  => true,
        'tecnologias'              => $categorias_organizadas,
        'segmentacion_de_usuarios' => $opciones_segmentacion,
        'intencion_de_usuario'     => $opciones_intencion,
    );
}

// Callback para obtener configuraciones de ACF Theme Options
/**
 * Endpoint para obtener las configuraciones de los campos ACF de Theme Options.
 * Retorna los valores de los campos prompt_modulo_1, prompt_modulo_2, prompt_modulo_3
 */
function custom_obtener_configuraciones_endpoint($request) {
    // Obtener valores de los campos ACF de options page
    // El menu_slug de la options page es "configuracion-de-promps"
    $configuraciones = array(
        'prompts' => [],
        'tokens' => get_field('cantidad_maxima_de_token','option'),
    );

    if(get_field('prompt_modulo_1','option')) {
        $configuraciones['prompts'][] = array(
            'prompt' => [
                'key' => 'prompt_modulo_1',
                'value' => get_field('prompt_modulo_1','option'),
            ]
        );
    }

    if(get_field('prompt_modulo_2','option')) {
        $configuraciones['prompts'][] = array(
            'prompt' => [
                'key' => 'prompt_modulo_2',
                'value' => get_field('prompt_modulo_2','option'),
            ]
        );
    }

    if(get_field('prompt_modulo_3','option')) {
        $configuraciones['prompts'][] = array(
            'prompt' => [
                'key' => 'prompt_modulo_3',
                'value' => get_field('prompt_modulo_3','option'),
            ]
        );
    }
    if(get_field('prompt_modulo_6','option')) {
        $configuraciones['prompts'][] = array(
            'prompt' => [
                'key' => 'prompt_modulo_6',
                'value' => get_field('prompt_modulo_6','option'),
            ]
        );
    }

    if(get_field('system_prompt_informe_de_recomendaciones','option')) {
        $configuraciones['prompts'][] = array(
            'prompt' => [
                'key' => 'system_prompt_informe_de_recomendaciones',
                'value' => get_field('system_prompt_informe_de_recomendaciones','option'),
            ]
        );
    }
    if(get_field('system_prompt_informe_de_estrategia_digital','option')) {
        $configuraciones['prompts'][] = array(
            'prompt' => [
                'key' => 'system_prompt_informe_de_estrategia_digital',
                'value' => get_field('system_prompt_informe_de_estrategia_digital','option'),
            ]
        );
    }
    if(get_field('system_prompt_plan_de_transformacion_digital','option')) {
        $configuraciones['prompts'][] = array(
            'prompt' => [
                'key' => 'system_prompt_plan_de_transformacion_digital',
                'value' => get_field('system_prompt_plan_de_transformacion_digital','option'),
            ]
        );
    }

    return array(
        'success' => true,
        'configuraciones' => $configuraciones,
    );
}

// Callback para guardar configuraciones de ACF Theme Options
/**
 * Endpoint para guardar las configuraciones de los campos ACF de Theme Options.
 * Parámetros POST:
 *   - prompt_modulo_1: string (opcional)
 *   - prompt_modulo_2: string (opcional)
 *   - prompt_modulo_3: string (opcional)
 *   - maximo_propuestas_pendientes: int (opcional)
 */
function custom_guardar_configuraciones_endpoint($request) {
    $params = $request->get_json_params();
    $menu_slug = 'option';
    
    if(empty($params)) {
        return array(
            'success' => false,
            'message' => 'No se proporcionaron prompts'
        );
    }
    
    // [ticn-ia] Antes se escribía cualquier opción ACF recibida (tokens_consumidos, pexels_api_key…).
    // Ahora solo los prompts conocidos, como texto y con longitud acotada.
    $errores = array();
    if (isset($params['prompts'])) {
        if (!is_array($params['prompts'])) {
            return new WP_Error('invalid_prompts', 'prompts debe ser un objeto clave → texto.', array('status' => 400));
        }
        $permitidas = ticn_ia_claves_prompts();
        foreach ($params['prompts'] as $key => $value) {
            if (!in_array($key, $permitidas, true)) {
                $errores[] = 'Clave no permitida: ' . sanitize_key($key);
                continue;
            }
            if (!is_scalar($value)) {
                $errores[] = $key . ' debe ser texto';
                continue;
            }
            update_field($key, ticn_ia_sanear_prompt($value), 'option');
        }
    }

    // [ticn-ia] El límite de tokens y el máximo de propuestas solo los cambia un administrador.
    $es_admin = ticn_ia_current_user_es_admin();
    if (!$es_admin && (isset($params['tokens']) || isset($params['maximo_propuestas_pendientes']))) {
        return new WP_Error('forbidden', 'Solo un administrador puede cambiar el límite de tokens o el máximo de propuestas.', array('status' => 403));
    }
    
    if (isset($params['maximo_propuestas_pendientes'])) {
        $valor = intval($params['maximo_propuestas_pendientes']);
        // Validar que sea un número válido (mínimo 1, máximo 50)
        if ($valor >= 1 && $valor <= 50) {
            update_field('maximo_propuestas_pendientes', $valor, $menu_slug);
        } else {
            $errores[] = 'maximo_propuestas_pendientes debe estar entre 1 y 50';
        }
    }

    if (isset($params['tokens'])) {
        $valor = max(0, intval($params['tokens']));
        
        update_field('cantidad_maxima_de_token', $valor, $menu_slug);
    }

    // Obtener los valores actualizados para retornarlos
    $configuraciones = array(
        'prompt_modulo_1' => get_field('prompt_modulo_1', $menu_slug),
        'prompt_modulo_2' => get_field('prompt_modulo_2', $menu_slug),
        'prompt_modulo_3' => get_field('prompt_modulo_3', $menu_slug),
        'maximo_propuestas_pendientes' => get_field('maximo_propuestas_pendientes', $menu_slug),
        'tokens' => get_field('cantidad_maxima_de_token', $menu_slug),
    );

    return array(
        'success' => true, // como antes: el frontend no espera false por avisos; los detalles van en 'errores'
        'message' => empty($errores) ? 'Configuraciones actualizadas correctamente.' : 'Algunas configuraciones no se guardaron.',
        'errores' => $errores,
        'configuraciones' => $configuraciones,
    );
}

// Callback para listar logs
/**
 * Endpoint para listar logs con paginación y buscador.
 * Parámetros GET:
 *   - page: int (número de página, empieza en 1)
 *   - per_page: int (logs por página)
 *   - search: string (busca en acción, responsable, categoría, etc)
 *   - orderby: string ('ID', 'date', 'title', etc)
 *   - order: string ('ASC' o 'DESC')
 */
function custom_listar_logs_endpoint($request) {
    $page     = max(1, intval($request->get_param('page')));
    $per_page = intval($request->get_param('per_page'));
    if ($per_page <= 0) $per_page = 10; // default 10 logs por página

    $search = $request->get_param('search');
    $orderby = $request->get_param('orderby');
    $order = strtoupper($request->get_param('order')) === 'DESC' ? 'ASC' : 'DESC';

    // Solo permitir ciertos valores en orderby
    $allowed_orderby = array('ID', 'date', 'title', 'modified');
    if (!in_array($orderby, $allowed_orderby)) {
        $orderby = 'date';
    }

    $args = array(
        'post_type'      => 'log',
        'post_status'    => 'publish',
        'posts_per_page' => $per_page,
        'paged'          => $page,
        'orderby'        => $orderby,
        'order'          => $order,
    );

    // Agregar búsqueda si se proporciona
    if (!empty($search)) {
        $search_term = sanitize_text_field($search);
        // Buscar en meta fields usando meta_query
        $args['meta_query'] = array(
            'relation' => 'OR',
            array(
                'key'     => 'accion',
                'value'   => $search_term,
                'compare' => 'LIKE'
            ),
            array(
                'key'     => 'responsable_nombre',
                'value'   => $search_term,
                'compare' => 'LIKE'
            ),
            array(
                'key'     => 'responsable_email',
                'value'   => $search_term,
                'compare' => 'LIKE'
            ),
            array(
                'key'     => 'categoria_utilizada',
                'value'   => $search_term,
                'compare' => 'LIKE'
            ),
            array(
                'key'     => 'prompt_utilizado',
                'value'   => $search_term,
                'compare' => 'LIKE'
            ),
        );
    }

    $query = new WP_Query($args);
    $logs = array();

    foreach ($query->get_posts() as $post) {
        // Obtener todos los campos como texto (no relaciones)
        $logs[] = array(
            'ID'                  => $post->ID,
            'fecha'                => $post->post_date,
            'fecha_formateada'     => date_i18n('d \d\e F \d\e Y, H:i', strtotime($post->post_date)),
            'accion'               => get_field('accion', $post->ID) ?: get_post_meta($post->ID, 'accion', true) ?: '',
            'url'                  => ticn_ia_redactar_url(get_field('url', $post->ID) ?: get_post_meta($post->ID, 'url', true) ?: ''),
            'responsable_nombre'   => get_field('responsable_nombre', $post->ID) ?: get_post_meta($post->ID, 'responsable_nombre', true) ?: '',
            'responsable_email'    => get_field('responsable_email', $post->ID) ?: get_post_meta($post->ID, 'responsable_email', true) ?: '',
            'responsable_rol'      => get_field('responsable_rol', $post->ID) ?: get_post_meta($post->ID, 'responsable_rol', true) ?: '',
            'categoria_utilizada'  => get_field('categoria_utilizada', $post->ID) ?: get_post_meta($post->ID, 'categoria_utilizada', true) ?: '',
            'prompt_utilizado'     => get_field('prompt_utilizado', $post->ID) ?: get_post_meta($post->ID, 'prompt_utilizado', true) ?: '',
        );
    }

    // Contar total de logs para paginación
    $total_logs_count = intval($query->found_posts);

    return array(
        'success'        => true,
        'logs'           => $logs,
        'total_pages'    => $per_page > 0 ? ceil($total_logs_count / $per_page) : 1,
        'total'          => $total_logs_count,
        'page'           => $page,
        'per_page'       => $per_page,
    );
}

// Callback para obtener un log individual
/**
 * Endpoint para obtener un log individual por ID.
 * Parámetros GET:
 *   - id: int (ID del log)
 */
function custom_obtener_log_endpoint($request) {
    $log_id = intval($request['id']);

    $post = get_post($log_id);

    if (!$post || $post->post_type !== 'log') {
        return new WP_Error('not_found', 'El log no existe.', array('status' => 404));
    }

    // Obtener todos los campos como texto (no relaciones)
    $log = array(
        'ID'                  => $post->ID,
        'fecha'                => $post->post_date,
        'fecha_formateada'     => date_i18n('d \d\e F \d\e Y, H:i', strtotime($post->post_date)),
        'accion'               => get_field('accion', $post->ID) ?: get_post_meta($post->ID, 'accion', true) ?: '',
        'url'                  => ticn_ia_redactar_url(get_field('url', $post->ID) ?: get_post_meta($post->ID, 'url', true) ?: ''),
        'responsable_nombre'   => get_field('responsable_nombre', $post->ID) ?: get_post_meta($post->ID, 'responsable_nombre', true) ?: '',
        'responsable_email'    => get_field('responsable_email', $post->ID) ?: get_post_meta($post->ID, 'responsable_email', true) ?: '',
        'responsable_rol'      => get_field('responsable_rol', $post->ID) ?: get_post_meta($post->ID, 'responsable_rol', true) ?: '',
        'categoria_utilizada'  => get_field('categoria_utilizada', $post->ID) ?: get_post_meta($post->ID, 'categoria_utilizada', true) ?: '',
        'prompt_utilizado'     => get_field('prompt_utilizado', $post->ID) ?: get_post_meta($post->ID, 'prompt_utilizado', true) ?: '',
    );

    return array(
        'success' => true,
        'log'     => $log,
    );
}

/**
 * Función para enviar correos electrónicos usando wp_mail
 * 
 * @param string $destinatario Email del destinatario
 * @param string $asunto Asunto del correo
 * @param string $contenido Contenido del correo (puede ser HTML)
 * @return bool|WP_Error True si se envió correctamente, WP_Error si hubo un error
 */
function enviar_correo($destinatario, $asunto, $contenido) {
    // Validar parámetros
    if (empty($destinatario) || empty($asunto) || empty($contenido)) {
        return new WP_Error('missing_params', 'Todos los parámetros son obligatorios: destinatario, asunto y contenido.', array('status' => 400));
    }

    // Sanitizar email
    $destinatario = sanitize_email($destinatario);
    
    // Validar formato de email
    if (!is_email($destinatario)) {
        return new WP_Error('invalid_email', 'El email del destinatario no es válido.', array('status' => 400));
    }

    // Configurar headers para HTML
    $headers = array('Content-Type: text/html; charset=UTF-8');

    // Enviar correo usando wp_mail
    $enviado = wp_mail($destinatario, $asunto, $contenido, $headers);

    ticn_ia_log( $enviado ? 'Enviado: true' : 'Enviado: false' );

    if (!$enviado) {
        return new WP_Error('email_failed', 'No se pudo enviar el correo electrónico.', array('status' => 500));
    }

    return true;
}

// Callback para reestablecer contraseña
/**
 * Endpoint para generar token de reestablecer contraseña.
 * Parámetros POST:
 *   - email: string (Email del usuario)
 * Retorna:
 *   - success: bool
 *   - message: string
 */
function custom_reestablecer_contrasena_endpoint($request) {
    $params = $request->get_json_params();
    
    // Mensaje genérico por seguridad (no revelar si el email existe o no)
    $mensaje_generico = 'Si el email existe, recibirás un correo con las instrucciones para reestablecer tu contraseña.';
    
    if (empty($params['email'])) {
        return new WP_Error('missing_fields', 'El campo email es obligatorio.', array('status' => 400));
    }

    $email = sanitize_email($params['email']);

    // [ticn-ia] Límite de solicitudes: 5 por IP cada 15 min y 3 por email cada hora.
    // Al superar el del email se responde igual que siempre, para no revelar si existe.
    if (!ticn_ia_limitar_intentos('reset_ip', ticn_ia_ip_cliente(), 5, 15 * MINUTE_IN_SECONDS)) {
        return ticn_ia_demasiados_intentos();
    }
    if (!ticn_ia_limitar_intentos('reset_email', strtolower($email), 3, HOUR_IN_SECONDS)) {
        return array('success' => true, 'message' => $mensaje_generico);
    }

    // Validar formato de email básico
    if (!is_email($email)) {
        // Por seguridad, retornar mensaje genérico incluso si el email no es válido
        return array(
            'success' => true,
            'message' => $mensaje_generico, // [ticn-ia] sin sufijo: antes revelaba si el email existía
        );
    }

    // Buscar usuario por email
    $user = get_user_by('email', $email);
    if (!$user) {
        // Por seguridad, no revelar si el email existe o no
        return array(
            'success' => true,
            'message' => $mensaje_generico, // [ticn-ia] sin sufijo: antes revelaba si el email existía
        );
    }

    $user_id = $user->ID;

    // Generar token único de 32 caracteres
    $token = bin2hex(random_bytes(32));
    
    // Establecer expiración (24 horas desde ahora)
    $expires_at = time() + (24 * 60 * 60); // 24 horas en segundos

    // Guardar token y expiración usando ACF
    update_field('password_reset_token', ticn_ia_hash_reset_token($token), 'user_' . $user_id); // [ticn-ia] solo el hash
    update_field('password_reset_token_expires', $expires_at, 'user_' . $user_id);

    // Obtener URL base del frontend (puede configurarse en opciones de WordPress)
    // Por defecto usa http://localhost:3000, pero puede configurarse con una constante o opción
    $frontend_url = 'http://localhost:3000';
    if (defined('FRONTEND_URL') && constant('FRONTEND_URL')) {
        $frontend_url = constant('FRONTEND_URL');
    } elseif (get_option('frontend_url')) {
        $frontend_url = get_option('frontend_url');
    }
    $reset_url = $frontend_url . '/auth/change-password?token=' . urlencode($token);

    // Preparar contenido del correo
    $asunto = 'Reestablecer contraseña';
    $contenido = '
        <html>
        <body style="font-family: Arial, sans-serif; line-height: 1.6; color: #333;">
            <div style="max-width: 600px; margin: 0 auto; padding: 20px;">
                <h2 style="color: #333;">Reestablecer contraseña</h2>
                <p>Hola ' . esc_html($user->display_name) . ',</p>
                <p>Hemos recibido una solicitud para reestablecer tu contraseña. Si no fuiste tú, ignora este correo.</p>
                <p>Para reestablecer tu contraseña, haz clic en el siguiente enlace:</p>
                <p style="margin: 30px 0;">
                    <a href="' . esc_url($reset_url) . '" style="background-color: #0073aa; color: #ffffff; padding: 12px 24px; text-decoration: none; border-radius: 4px; display: inline-block;">Reestablecer contraseña</a>
                </p>
                <p>O copia y pega este enlace en tu navegador:</p>
                <p style="word-break: break-all; color: #0073aa;">' . esc_url($reset_url) . '</p>
                <p><strong>Este enlace expirará en 24 horas.</strong></p>
                <p style="margin-top: 30px; font-size: 12px; color: #666;">Si no solicitaste este cambio, puedes ignorar este correo de forma segura.</p>
            </div>
        </body>
        </html>
    ';

    // Enviar correo
    $resultado_correo = enviar_correo($email, $asunto, $contenido);

    // Si hubo un error al enviar el correo, retornar error pero no revelar información sensible
    if (is_wp_error($resultado_correo)) {
        // Log del error para debugging (solo en modo debug)
        if (defined('WP_DEBUG') && WP_DEBUG) {
            ticn_ia_log('Error al enviar correo de reestablecimiento: ' . $resultado_correo->get_error_message());
        }
        
        // Por seguridad, no revelar el error específico al usuario
        return array(
            'success' => false,
            'message' => "Error al enviar correo de reestablecimiento",
        );
    }

    return array(
        'success' => true,
        'message' => $mensaje_generico, // [ticn-ia] sin sufijo: antes revelaba si el email existía
    );
}

// Callback para validar token de reestablecer contraseña
/**
 * Endpoint para validar token y reestablecer contraseña.
 * Parámetros POST:
 *   - token: string (token de reestablecer contraseña)
 *   - new_password: string (nueva contraseña)
 * Retorna:
 *   - success: bool
 *   - message: string
 */
function custom_validar_token_reestablecer_endpoint($request) {
    $params = $request->get_json_params();

    // Validar campos requeridos
    if (empty($params['token']) || empty($params['new_password'])) {
        return new WP_Error('missing_fields', 'Los campos token y new_password son obligatorios.', array('status' => 400));
    }

    $token = sanitize_text_field($params['token']);
    $new_password = $params['new_password'];

    // [ticn-ia] Límite de intentos por IP (10 cada 15 min).
    if (!ticn_ia_limitar_intentos('reset_validar', ticn_ia_ip_cliente(), 10, 15 * MINUTE_IN_SECONDS)) {
        return ticn_ia_demasiados_intentos();
    }

    // Buscar usuario que tiene este token usando WP_User_Query
    // ACF guarda los campos en user meta, así que podemos buscarlos ahí
    $args = array(
        'meta_query' => array(
            array(
                'key'     => 'password_reset_token',
                'value'   => ticn_ia_hash_reset_token($token), // [ticn-ia] se guarda el hash
                'compare' => '='
            )
        ),
        'number' => 1
    );

    $user_query = new WP_User_Query($args);
    $users = $user_query->get_results();

    // Si no se encuentra ningún usuario con ese token
    if (empty($users)) {
        return new WP_Error('invalid_token', 'El token proporcionado no es válido.', array('status' => 400));
    }

    $user = $users[0];
    $user_id = $user->ID;

    // Obtener token guardado y expiración usando ACF
    $stored_token = get_field('password_reset_token', 'user_' . $user_id);
    $token_expires = get_field('password_reset_token_expires', 'user_' . $user_id);

    // Verificar que existe un token guardado
    if (empty($stored_token)) {
        return new WP_Error('no_token', 'No se ha solicitado reestablecer contraseña para este usuario.', array('status' => 400));
    }

    // Verificar que el token coincide
    if (!ticn_ia_reset_token_coincide($stored_token, $token)) {
        return new WP_Error('invalid_token', 'El token proporcionado no es válido.', array('status' => 400));
    }

    // Verificar que el token no haya expirado
    if (empty($token_expires) || time() > intval($token_expires)) {
        // Limpiar token expirado usando ACF
        update_field('password_reset_token', '', 'user_' . $user_id);
        update_field('password_reset_token_expires', '', 'user_' . $user_id);
        return new WP_Error('expired_token', 'El token ha expirado. Por favor, solicite un nuevo token.', array('status' => 400));
    }

    // Validar nueva contraseña (mínimo 6 caracteres)
    if (strlen($new_password) < 6) {
        return new WP_Error('weak_password', 'La contraseña debe tener al menos 6 caracteres.', array('status' => 400));
    }

    // Actualizar la contraseña del usuario
    $userdata = array(
        'ID' => $user_id,
        'user_pass' => $new_password,
    );

    $result = wp_update_user($userdata);

    if (is_wp_error($result)) {
        return new WP_Error('cannot_update', 'No se pudo actualizar la contraseña: ' . $result->get_error_message(), array('status' => 400));
    }

    // Eliminar token usado (solo puede usarse una vez) usando ACF
    update_field('password_reset_token', '', 'user_' . $user_id);
    update_field('password_reset_token_expires', '', 'user_' . $user_id);

    // [ticn-ia] Cerrar las sesiones abiertas: si alguien tenía la cuenta, la pierde.
    ticn_ia_cerrar_sesiones($user_id);

    return array(
        'success' => true,
        'message' => 'Contraseña actualizada correctamente.',
        'user_id' => $user_id,
    );
}

// Callback para solo validar token (sin cambiar contraseña)
/**
 * Endpoint para validar solo el token de reestablecer contraseña.
 * Parámetros POST:
 *   - token: string (token de reestablecer contraseña)
 * Retorna:
 *   - success: bool
 *   - valid: bool (si el token es válido)
 *   - message: string
 */
function custom_validar_token_endpoint($request) {
    $params = $request->get_json_params();

    // Validar campo requerido
    if (empty($params['token'])) {
        return new WP_Error('missing_fields', 'El campo token es obligatorio.', array('status' => 400));
    }

    $token = sanitize_text_field($params['token']);

    // [ticn-ia] Límite de intentos por IP (10 cada 15 min, compartido con validar-token-reestablecer).
    if (!ticn_ia_limitar_intentos('reset_validar', ticn_ia_ip_cliente(), 10, 15 * MINUTE_IN_SECONDS)) {
        return ticn_ia_demasiados_intentos();
    }

    // Buscar usuario que tiene este token usando WP_User_Query
    // ACF guarda los campos en user meta, así que podemos buscarlos ahí
    $args = array(
        'meta_query' => array(
            array(
                'key'     => 'password_reset_token',
                'value'   => ticn_ia_hash_reset_token($token), // [ticn-ia] se guarda el hash
                'compare' => '='
            )
        ),
        'number' => 1
    );

    $user_query = new WP_User_Query($args);
    $users = $user_query->get_results();

    // Si no se encuentra ningún usuario con ese token
    if (empty($users)) {
        return array(
            'success' => true,
            'valid' => false,
            'message' => 'El token no es válido.',
        );
    }

    $user = $users[0];
    $user_id = $user->ID;

    // Obtener token y expiración usando ACF
    $stored_token = get_field('password_reset_token', 'user_' . $user_id);
    $token_expires = get_field('password_reset_token_expires', 'user_' . $user_id);

    // Verificar que existe un token guardado
    if (empty($stored_token)) {
        return array(
            'success' => true,
            'valid' => false,
            'message' => 'No se ha solicitado reestablecer contraseña para este usuario.',
        );
    }

    // Verificar que el token coincide
    if (!ticn_ia_reset_token_coincide($stored_token, $token)) {
        return array(
            'success' => true,
            'valid' => false,
            'message' => 'El token proporcionado no es válido.',
        );
    }

    // Verificar que el token no haya expirado
    if (empty($token_expires) || time() > intval($token_expires)) {
        return array(
            'success' => true,
            'valid' => false,
            'message' => 'El token ha expirado. Por favor, solicite un nuevo token.',
        );
    }

    // Token válido
    return array(
        'success' => true,
        'valid' => true,
        'message' => 'El token es válido.',
        'user_id' => $user_id,
    );
}

// Callback para generar enlace de reestablecer contraseña
/**
 * Endpoint para generar enlace de reestablecer contraseña para un usuario.
 * Este endpoint se usa desde la modal de editar usuario.
 * Parámetros POST:
 *   - user_id: int (ID del usuario)
 * Retorna:
 *   - success: bool
 *   - reset_url: string (URL completa con el token)
 *   - token: string (token generado)
 *   - expires_at: string (fecha de expiración)
 */
function custom_generar_enlace_reestablecer_endpoint($request) {
    $params = $request->get_json_params();
    
    if (empty($params['user_id'])) {
        return new WP_Error('missing_fields', 'El campo user_id es obligatorio.', array('status' => 400));
    }

    $user_id = intval($params['user_id']);

    // Verificar que el usuario existe
    $user = get_userdata($user_id);
    if (!$user) {
        return new WP_Error('not_found', 'El usuario no existe.', array('status' => 404));
    }

    // [ticn-ia] Solo usuarios de este sitio, y un superadmin solo lo puede pedir otro superadmin.
    if (is_multisite() && !is_user_member_of_blog($user_id)) {
        return new WP_Error('not_found', 'El usuario no existe.', array('status' => 404));
    }
    if (is_multisite() && is_super_admin($user_id) && !is_super_admin()) {
        return new WP_Error('forbidden', 'No puedes generar este enlace.', array('status' => 403));
    }

    // Generar token único de 32 caracteres
    $token = bin2hex(random_bytes(32));
    
    // Establecer expiración (24 horas desde ahora)
    $expires_at = time() + (24 * 60 * 60); // 24 horas en segundos
    $expires_at_formatted = date('Y-m-d H:i:s', $expires_at);

    // Guardar token y expiración usando ACF
    update_field('password_reset_token', ticn_ia_hash_reset_token($token), 'user_' . $user_id); // [ticn-ia] solo el hash
    update_field('password_reset_token_expires', $expires_at, 'user_' . $user_id);

    // Obtener URL base del frontend
    $frontend_url = 'http://localhost:3000';
    if (defined('FRONTEND_URL') && constant('FRONTEND_URL')) {
        $frontend_url = constant('FRONTEND_URL');
    } elseif (get_option('frontend_url')) {
        $frontend_url = get_option('frontend_url');
    }
    $reset_url = $frontend_url . '/auth/change-password?token=' . urlencode($token);

    // Preparar contenido del correo
    $asunto = 'Reestablecer contraseña';
    $contenido = '
        <html>
        <body style="font-family: Arial, sans-serif; line-height: 1.6; color: #333;">
            <div style="max-width: 600px; margin: 0 auto; padding: 20px;">
                <h2 style="color: #333;">Reestablecer contraseña</h2>
                <p>Hola ' . esc_html($user->display_name) . ',</p>
                <p>Se ha generado un enlace para reestablecer tu contraseña. Si no solicitaste este cambio, ignora este correo.</p>
                <p>Para reestablecer tu contraseña, haz clic en el siguiente enlace:</p>
                <p style="margin: 30px 0;">
                    <a href="' . esc_url($reset_url) . '" style="background-color: #0073aa; color: #ffffff; padding: 12px 24px; text-decoration: none; border-radius: 4px; display: inline-block;">Reestablecer contraseña</a>
                </p>
                <p>O copia y pega este enlace en tu navegador:</p>
                <p style="word-break: break-all; color: #0073aa;">' . esc_url($reset_url) . '</p>
                <p><strong>Este enlace expirará en 24 horas.</strong></p>
                <p style="margin-top: 30px; font-size: 12px; color: #666;">Si no solicitaste este cambio, puedes ignorar este correo de forma segura.</p>
            </div>
        </body>
        </html>
    ';

    // Enviar correo
    $resultado_correo = enviar_correo($user->user_email, $asunto, $contenido);

    // Crear log de envío de enlace de reestablecer contraseña
    crear_log_accion(
        'Envió enlace de reestablecer contraseña a usuario: ' . $user->display_name . ' (' . $user->user_email . ')',
        '' // [ticn-ia] El enlace lleva el token de reset: no se guarda en el log.
    );

    // Si hubo un error al enviar el correo, loguear pero retornar el enlace de todas formas
    if (is_wp_error($resultado_correo)) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            ticn_ia_log('Error al enviar correo de reestablecimiento para usuario ID: ' . $user_id . ' - ' . $resultado_correo->get_error_message());
        }
        
        return array(
            'success' => true,
            'warning' => 'El enlace se generó correctamente pero no se pudo enviar el correo electrónico.',
        );
    }

    return array(
        'success' => true,
        'message' => 'Enlace generado y correo enviado correctamente.',
    );
}

/**
 * Función auxiliar para obtener el tipo/categoría de un post
 */
function obtener_tipo_post($post_id) {
    // Intentar obtener de taxonomía "tecnologia" primero
    $tecnologias = get_the_terms($post_id, 'tecnologia');
    if ($tecnologias && !is_wp_error($tecnologias) && !empty($tecnologias)) {
        return $tecnologias[0]->name;
    }
    
    // Si no hay tecnologia, intentar categorías
    $categorias = get_the_category($post_id);
    if ($categorias && !empty($categorias)) {
        return $categorias[0]->name;
    }
    
    // Si no hay nada, retornar "Sin categoría"
    return 'Sin categoría';
}

/**
 * Función auxiliar para formatear fecha en español
 */
function formatear_fecha_espanol($fecha) {
    $meses = array(
        1 => 'enero', 2 => 'febrero', 3 => 'marzo', 4 => 'abril',
        5 => 'mayo', 6 => 'junio', 7 => 'julio', 8 => 'agosto',
        9 => 'septiembre', 10 => 'octubre', 11 => 'noviembre', 12 => 'diciembre'
    );
    
    $timestamp = strtotime($fecha);
    $dia = date('j', $timestamp);
    $mes = $meses[(int)date('n', $timestamp)];
    $anio = date('Y', $timestamp);
    
    return $dia . ' de ' . $mes . ' de ' . $anio;
}


function obtener_propuesta($post_id) {
    $args = array(
        'post_type' => 'auditoria-de-articul',
        'post_status' => 'publish',
        'numberposts' => 1,
        'meta_query' => array(
            'relation' => 'OR',
            array(
                'key' => 'publicacion_relacionada',
                'value' => $post_id,
                'compare' => '='
            ),
            array(
                'key' => 'publicaciones_relacionadas',
                'value' => $post_id,
                'compare' => 'LIKE'
            )
        )
    );
    $query = new WP_Query($args);
    if ($query->have_posts()) {
        $post = $query->posts[0];
        $object = new stdClass();
        $object->tipo = get_field('tipo_de_accion', $post->ID);
        $object->id = $post->ID;
        $object->titulo = $post->post_title;
        $object->url = get_permalink($post->ID);
        $object->url_editar = get_edit_post_link($post->ID, 'raw');
        $object->publicacion_relacionada = get_field('publicacion_relacionada', $post->ID);
        $object->publicaciones_relacionadas = get_field('publicaciones_relacionadas', $post->ID);
        return $object;
    }
    return null;
}

/**
 * Endpoint para listar todos los posts con su estado
 * Parámetros GET:
 *   - page: int (número de página, empieza en 1) - opcional
 *   - per_page: int (posts por página) - opcional, si no se especifica devuelve todos
 *   - search: string (busca en título y contenido) - opcional
 *   - orderby: string ('ID', 'title', 'date', 'modified', etc) - opcional, default 'date'
 *   - order: string ('ASC' o 'DESC') - opcional, default 'DESC'
 *   - sin_estado: bool (true para filtrar solo posts sin analizar/sin analizar) - opcional
 */
/**
 * Endpoint para listar todos los posts con su estado
 * Parámetros GET:
 *   - page: int (número de página, empieza en 1) - opcional
 *   - per_page: int (posts por página) - opcional, si no se especifica devuelve todos
 *   - search: string (busca en título y contenido) - opcional
 *   - orderby: string ('ID', 'title', 'date', 'modified', etc) - opcional, default 'date'
 *   - order: string ('ASC' o 'DESC') - opcional, default 'DESC'
 *   - solo_con_estado: bool (true para filtrar solo posts con estado asignado) - opcional
 */
function custom_listar_posts_con_estado_endpoint($request) {
    $page     = intval($request->get_param('page'));
    $per_page = intval($request->get_param('per_page'));
    
    // Si no se especifica per_page, devolver todos los posts
    $use_pagination = $per_page > 0;
    if (!$use_pagination) {
        $per_page = -1;
        $page = 1;
    } else {
        $page = max(1, $page);
    }

    $search = $request->get_param('search');
    $orderby = $request->get_param('orderby');
    $estatus = $request->get_param('estados');
    $fechaInicio = $request->get_param('fecha_inicio');
    $fechaFin = $request->get_param('fecha_fin');

    $order = strtoupper($request->get_param('order')) === 'ASC' ? 'ASC' : 'DESC';
    $solo_con_estado = filter_var($request->get_param('solo_con_estado'), FILTER_VALIDATE_BOOLEAN);

    // Solo permitir ciertos valores en orderby
    $allowed_orderby = array('ID', 'title', 'date', 'modified', 'menu_order');
    if (!in_array($orderby, $allowed_orderby)) {
        $orderby = 'date';
    }

    switch_to_blog(get_main_site_id());

    $args = array(
        'post_type'      => array('post', 'tendencia'),
        'post_status'    => 'publish',
        'posts_per_page' => $per_page,
        'paged'          => $page,
        'orderby'        => $orderby,
        'order'          => $order,
    );

    // Filtrar por estado (taxonomía estado-de-auditoria)
    if (!empty($estatus)) {
        // Los estados vienen como string separado por comas, convertir a array
        $estados_array = array_map('trim', explode(',', $estatus));
        $estados_array = array_map('sanitize_text_field', $estados_array);
        $estados_array = array_filter($estados_array); // Eliminar valores vacíos
        $estados_array = array_values($estados_array); // Reindexar el array
        
        if (!empty($estados_array)) {
            $args['tax_query'] = array(
                'relation' => 'OR',
            );
            foreach ($estados_array as $estado) {
                if($estado === 'sin-analizar') {
                    $args['tax_query'][] = array(
                        'taxonomy' => 'estado-de-auditoria',
                        'operator' => 'NOT EXISTS'
                    );
                }else{
                    $args['tax_query'][] = array(
                        'taxonomy' => 'estado-de-auditoria',
                        'field'    => 'slug',
                        'terms'    => $estado,
                        'operator' => 'IN' // Buscar posts que tengan cualquiera de estos estados
                    );
                }
            }
        }
    } else if ($solo_con_estado) {
        // Solo filtrar por estado si se pasa el parámetro solo_con_estado
        $args['tax_query'] = array(
            'relation' => 'AND',
            array(
                'taxonomy' => 'estado-de-auditoria',
                'operator' => 'EXISTS'
            ),
            array(
                'taxonomy' => 'estado-de-auditoria',
                'field'    => 'slug',
                'terms'    => array('vigente'),
                'operator' => 'NOT IN'
            )
        );
    }

    // Filtrar por rango de fechas
    $date_query = array();
    
    // Si no viene fechaInicio, usar fecha muy antigua por defecto
    $fecha_inicio_filtro = !empty($fechaInicio) ? sanitize_text_field($fechaInicio) : '2000-01-01';
    
    // Si no viene fechaFin, usar fecha actual
    $fecha_fin_filtro = !empty($fechaFin) ? sanitize_text_field($fechaFin) : current_time('Y-m-d');
    
    // Solo aplicar filtro de fechas si al menos una viene especificada
    if (!empty($fechaInicio) || !empty($fechaFin)) {
        $date_query[] = array(
            'after'     => $fecha_inicio_filtro,
            'before'    => $fecha_fin_filtro,
            'inclusive' => true,
        );
        
        $args['date_query'] = $date_query;
    }

    // Agregar búsqueda si se proporciona
    if (!empty($search)) {
        $args['s'] = sanitize_text_field($search);
    }

    $query = new WP_Query($args);
    
    $posts = array();

    foreach ($query->get_posts() as $post) {
        // Obtener el estado de la taxonomía "estado-de-auditoria"
        $estados = wp_get_post_terms($post->ID, 'estado-de-auditoria');
        $estado = 'sin analizar';
        
        if (!empty($estados) && !is_wp_error($estados)) {
            $estado_term = $estados[0];
            $estado = $estado_term->slug;
        }

        // Obtener temática usando la función existente
        $tematica = obtener_tipo_post($post->ID);

        $propuesta = obtener_propuesta($post->ID);

        $posts[] = array(
            'id' => $post->ID,
            'titulo' => $post->post_title,
            'tematica' => $tematica,
            'publicado' => $post->post_date,
            'url_editar' => get_edit_post_link($post->ID, 'raw'),
            'estado' => $estado,
            'url' => get_permalink($post->ID),
            'propuesta' => $propuesta
        );
    }

    restore_current_blog();

    // Si no se usa paginación, retornar directamente el array
    if (!$use_pagination) {
        return $posts;
    }

    // Si se usa paginación, retornar con metadata
    $total_posts = intval($query->found_posts);

    return array(
        'success'        => true,
        'posts'          => $posts,
        'total_posts'    => $total_posts,
        'total_pages'    => $per_page > 0 ? ceil($total_posts / $per_page) : 1,
        'page'           => $page,
        'per_page'       => $per_page,
    );
}

/**
 * Endpoint para obtener propuesta de fusión por ID del post de auditoría
 */
function custom_obtener_propuesta_fusion_endpoint($request) {
    $id = isset($request['id']) ? intval($request['id']) : 0;
    
    if (!$id) {
        return new WP_Error('missing_id', 'El ID del post de auditoría es requerido', array('status' => 400));
    }
    
    switch_to_blog(get_main_site_id());
    
    // Obtener el post de auditoría
    $post_auditoria = get_post($id);
    
    if (!$post_auditoria || $post_auditoria->post_type !== 'auditoria-de-articul') {
        restore_current_blog();
        return new WP_Error('post_not_found', 'Post de auditoría no encontrado', array('status' => 404));
    }
    
    // Verificar que sea una propuesta de fusión
    $tipo_accion = get_field('tipo_de_accion', $id);
    
    if ($tipo_accion !== 'Fusion') {
        restore_current_blog();
        return new WP_Error('invalid_type', 'Este post no es una propuesta de fusión', array('status' => 400));
    }
    
    // Obtener los IDs de los posts relacionados
    $publicaciones_relacionadas = get_field('publicaciones_relacionadas', $id);
    
    if (empty($publicaciones_relacionadas) || !is_array($publicaciones_relacionadas)) {
        restore_current_blog();
        return new WP_Error('no_related_posts', 'No se encontraron publicaciones relacionadas', array('status' => 404));
    }
    
    // Asegurar que sea un array de IDs
    if (!is_array($publicaciones_relacionadas)) {
        $publicaciones_relacionadas = array($publicaciones_relacionadas);
    }
    
    // Construir el array de artículos
    $articulos = array();
    
    foreach ($publicaciones_relacionadas as $post_id) {
        $post_id = intval($post_id);
        $post = get_post($post_id);
        
        if (!$post) {
            continue;
        }
        
        // Obtener el estado de la taxonomía
        $estados = wp_get_post_terms($post_id, 'estado-de-auditoria');
        $estado = 'sin analizar';
        
        if (!empty($estados) && !is_wp_error($estados)) {
            $estado_term = $estados[0];
            $estado = $estado_term->slug;
        }
        
        // Obtener extracto o primeros caracteres del contenido
        $texto = '';
        if (!empty($post->post_excerpt)) {
            $texto = $post->post_excerpt;
        } else {
            $contenido_limpio = wp_strip_all_tags($post->post_content);
            $texto = mb_substr($contenido_limpio, 0, 150);
            if (mb_strlen($contenido_limpio) > 150) {
                $texto .= '...';
            }
        }
        
        $articulos[] = array(
            'id' => $post_id,
            'tipo' => obtener_tipo_post($post_id),
            'titulo' => $post->post_title,
            'texto' => $texto,
            'fecha' => formatear_fecha_espanol($post->post_date),
            'estado' => $estado,
            'selected' => true, // Por defecto todos seleccionados
            'url' => get_edit_post_link($post_id, 'raw')
        );
    }
    
    restore_current_blog();
    
    return array(
        'success' => true,
        'id' => $id,
        'propuesta' => array(
            'articulos' => $articulos
        )
    );
}

/**
 * Verifica si se ha alcanzado el límite diario de tokens.
 * Retorna true si todavía se pueden consumir tokens, false si se excedió.
 * 
 * @param int|null $user_id ID del usuario (opcional, si null usa el actual)
 * @return bool
 */
function verificar_limite_tokens($user_id = null) {
    // Si no se especifica user_id, usar el actual
    if ($user_id === null) {
        $user_id = get_current_user_id();
    }
    
    // Verificar si es admin
    $user = get_userdata($user_id);
    if ($user && in_array('administrator', $user->roles)) {
        return true;
    }
    
    $limite = get_field('cantidad_maxima_de_token', 'option');
    if (empty($limite)) return true;
    
    $consumidos = get_field('tokens_consumidos', 'option');
    if (empty($consumidos)) $consumidos = 0;
    
    // Si consumidos es mayor o igual al límite, bloquear
    if (intval($consumidos) >= intval($limite)) {
        return false;
    }
    
    return true;
}

/**
 * Registra el consumo de tokens sumándolo al total diario.
 * 
 * @param int $tokens_usados Cantidad de tokens consumidos
 * @param int|null $user_id ID del usuario (opcional)
 * @return bool True si aún hay tokens disponibles, false si se excedió el límite
 */
function registrar_consumo_tokens($tokens_usados, $user_id = null) {
    if (!$tokens_usados || $tokens_usados <= 0) return true;
    
    $consumidos = get_field('tokens_consumidos', 'option');
    if (empty($consumidos)) $consumidos = 0;
    
    $consumidos += $tokens_usados;
    ticn_ia_log('Consumidos: ' . $consumidos);
    update_field('tokens_consumidos', $consumidos, 'option');

    return verificar_limite_tokens($user_id);
}

/**
 * Resetea el contador de tokens mensual a 0.
 */
function resetear_tokens_diarios() {
    update_field('tokens_consumidos', 0, 'option');
    crear_log_accion('Sistema: Reseteo mensual de tokens', '', 'Contador reseteado a 0');
}
add_action('cron_resetear_tokens_diarios', 'resetear_tokens_diarios');

// Registrar intervalo personalizado 'monthly'
add_filter('cron_schedules', function($schedules) {
    if (!isset($schedules['monthly'])) {
        $schedules['monthly'] = array(
            'interval' => MONTH_IN_SECONDS,
            'display'  => __('Una vez al mes')
        );
    }
    return $schedules;
});

// La programación de 'cron_resetear_tokens_diarios' la hace ticn_ia_cron_sync() según los ajustes.

function generar_propuestas_ia_full($request) {
    // 1. CONFIGURACIÓN CRÍTICA
    // Aumentamos el tiempo máximo de ejecución a 5 minutos para evitar errores de timeout
    // al procesar textos largos.
    set_time_limit(300);
    
    // Inicio de medición de tiempo total
    $tiempo_inicio_total = microtime(true);
    
    // Extraer user_id si viene de un job en background
    $params = $request->get_json_params();
    if (empty($params)) {
        $params = $request->get_body_params();
    }
    // [ticn-ia] _job_user_id solo vale dentro de un job en segundo plano (antes permitía suplantar usuarios).
    $user_id = ticn_ia_job_user_id_param($params);

    $user_id_to_log = $user_id;
    
    // VERIFICACIÓN DE LÍMITE DE TOKENS
    if (!verificar_limite_tokens($user_id)) {
        crear_log_accion('Auditoría IA: Bloqueado por límite de tokens', '', 'Se ha alcanzado el límite diario.', '', $user_id);
        return new WP_Error('token_limit_exceeded', 'Se ha alcanzado el límite diario de tokens de OpenAI.', array('status' => 429));
    }

    // VERIFICACIÓN DE LÍMITE DE PROPUESTAS PENDIENTES
    // Antes de ejecutar la auditoría, verificar que no haya demasiadas propuestas sin responder
    ticn_ia_log('puede ejecutar auditoria: ' . puede_ejecutar_auditoria());
    if (!puede_ejecutar_auditoria()) {
        $pendientes = contar_propuestas_pendientes();
        $limite = get_field('maximo_propuestas_pendientes', 'option');
        if (empty($limite) || !is_numeric($limite)) {
            $limite = 5;
        }
        
        // Crear log de bloqueo
        crear_log_accion(
            'Auditoría IA: Ejecución bloqueada por exceso de propuestas pendientes',
            '',
            "Propuestas pendientes: {$pendientes} | Límite: {$limite}",
            'Solicitud manual bloqueada',
            $user_id_to_log
        );
        
        return new WP_Error(
            'too_many_pending',
            "No se puede ejecutar la auditoría. Hay {$pendientes} propuestas pendientes de revisión (límite: {$limite}). Por favor, apruebe o deseche las propuestas existentes antes de generar nuevas.",
            array('status' => 429) // 429 Too Many Requests
        );
    }
    
    $api_key = ticn_ia_openai_key(); 
    
    // IMPORTANTE: Baja el número de posts a 5 para pruebas iniciales con texto completo
    // para no sobrecargar la memoria de tu servidor.
    switch_to_blog(get_main_site_id());
    
    // Obtener directamente máximo 5 posts que NO tengan estado en la taxonomía "estado-de-auditoria"
    $posts = get_posts(array(
        'numberposts' => 5,
        'post_status' => 'publish',
        'post_type' => array('post', 'tendencia'),
        'orderby' => 'date',
        'order' => 'ASC',
        'tax_query' => array(
            array(
                'taxonomy' => 'estado-de-auditoria',
                'operator' => 'NOT EXISTS'
            )
        )
    ));
    
    if (empty($posts)) {
        restore_current_blog();
        return [
            'success' => true,
            'informe' => [
                'reescritura' => [],
                'fusion' => []
            ],
            'message' => 'No hay posts sin analizar asignado para analizar.'
        ];
    }
    
    // LOG: Inicio del proceso de auditoría
    crear_log_accion(
        'Auditoría IA: Inicio del proceso',
        '',
        'Posts a analizar: ' . count($posts),
        'GPT-4o-mini - Análisis de contenido completo',
        $user_id_to_log
    );
    
    $reescritura = [];
    $fusion_grupos = []; // Array para agrupar posts duplicados
    $procesados_ids = [];
    $vectores = [];
    $textos_limpios = []; // Cacheamos el texto limpio para no procesarlo dos veces

    // --- FASE 1: PREPARACIÓN Y EMBEDDINGS (TEXTO COMPLETO) ---
    $tiempo_inicio_fase1 = microtime(true);
    $inputs = [];
    
    // Medir tiempo de limpieza de textos
    $tiempo_inicio_limpieza = microtime(true);
    foreach ($posts as $p) {
        // Limpiamos todo el HTML y saltos de línea dobles para compactar
        $clean_text = wp_strip_all_tags($p->post_content);
        $clean_text = preg_replace('/\s+/', ' ', $clean_text);
        
        // GUARDARRAÍL DE SEGURIDAD DE OPENAI: 
        // El modelo text-embedding-3-small tiene un límite de ~8191 tokens.
        // Cortamos a 30,000 caracteres (aprox 7500 tokens) para evitar error 400 Bad Request
        // pero asegurando que se analiza el 99% del post.
        $final_text = mb_substr($clean_text, 0, 30000);
        
        $textos_limpios[$p->ID] = $final_text; // Guardamos para usar luego
        
        // Concatenamos Título + Texto Completo
        $inputs[] = $p->post_title . ' : ' . $final_text;
    }
    $tiempo_limpieza = microtime(true) - $tiempo_inicio_limpieza;
    registrar_tiempo_ejecucion(
        'FASE 1 - Limpieza de textos',
        $tiempo_limpieza,
        'Posts procesados: ' . count($posts)
    );

    // Llamada a OpenAI Embeddings
    $tiempo_inicio_api_embeddings = microtime(true);
    $response_emb = wp_remote_post('https://api.openai.com/v1/embeddings', array(
        'headers' => ['Authorization' => 'Bearer ' . $api_key, 'Content-Type' => 'application/json'],
        'body'    => json_encode(['input' => $inputs, 'model' => 'text-embedding-3-small']),
        'timeout' => 60 // Esperamos hasta 60 segs solo para recibir los vectores
    ));
    $tiempo_api_embeddings = microtime(true) - $tiempo_inicio_api_embeddings;
    registrar_tiempo_ejecucion(
        'FASE 1 - API OpenAI Embeddings',
        $tiempo_api_embeddings,
        'Posts procesados: ' . count($posts)
    );

    if (is_wp_error($response_emb)) {
        return ['success' => false, 'error' => 'Error conectando con OpenAI: ' . $response_emb->get_error_message()];
    }
    
    // Procesamiento de respuesta de embeddings
    $tiempo_inicio_procesamiento = microtime(true);
    $body_emb = wp_remote_retrieve_body($response_emb);
    $data_emb = json_decode($body_emb, true);

    // Registrar consumo de tokens (Embeddings)
    if (isset($data_emb['usage']['total_tokens'])) {
        if (!registrar_consumo_tokens($data_emb['usage']['total_tokens'], $user_id_to_log)) {
            return ['success' => false, 'error' => 'Se ha alcanzado el límite diario de tokens de OpenAI.'];
        }
    }

    if (isset($data_emb['error'])) {
        return ['success' => false, 'error_api' => $data_emb['error']['message']];
    }

    foreach ($data_emb['data'] as $index => $item) {
        $vectores[$posts[$index]->ID] = $item['embedding'];
    }
    $tiempo_procesamiento = microtime(true) - $tiempo_inicio_procesamiento;
    registrar_tiempo_ejecucion(
        'FASE 1 - Procesamiento respuesta embeddings',
        $tiempo_procesamiento,
        'Vectores procesados: ' . count($vectores)
    );
    
    // Tiempo total FASE 1
    $tiempo_fase1 = microtime(true) - $tiempo_inicio_fase1;
    registrar_tiempo_ejecucion(
        'FASE 1 - Total (Preparación y Embeddings)',
        $tiempo_fase1,
        'Posts procesados: ' . count($posts)
    );

    // --- FASE 2: COMPARAR VECTORES Y AGRUPAR DUPLICADOS ---
    $tiempo_inicio_fase2 = microtime(true);
    $count = count($posts);
    $grupos_duplicados = []; // Array para agrupar IDs duplicados
    
    // Medir tiempo de comparación de vectores
    $tiempo_inicio_comparacion = microtime(true);
    for ($i = 0; $i < $count; $i++) {
        $id_A = $posts[$i]->ID;
        if (in_array($id_A, $procesados_ids)) continue;

        $grupo_actual = [$id_A]; // Grupo que incluye este post
        
        for ($j = $i + 1; $j < $count; $j++) {
            $id_B = $posts[$j]->ID;
            if (in_array($id_B, $procesados_ids)) continue;

            $similitud = calcular_similitud_coseno($vectores[$id_A], $vectores[$id_B]);

            // Umbral ajustado: Al comparar textos completos, la similitud suele bajar un poco 
            // por el "ruido". Un 0.85 en texto completo es MUY alto.
            if ($similitud > 0.85) { 
                if (!in_array($id_B, $grupo_actual)) {
                    $grupo_actual[] = $id_B;
                }
                $procesados_ids[] = $id_B;
            }
        }
        
        // Si encontramos duplicados, agregar el grupo
        if (count($grupo_actual) > 1) {
            $grupos_duplicados[] = $grupo_actual;
            $procesados_ids[] = $id_A;
        }
    }
    $tiempo_comparacion = microtime(true) - $tiempo_inicio_comparacion;
    registrar_tiempo_ejecucion(
        'FASE 2 - Comparación de vectores (similitud coseno)',
        $tiempo_comparacion,
        'Grupos duplicados encontrados: ' . count($grupos_duplicados)
    );

    // Construir grupos de fusión y crear posts de auditoría
    foreach ($grupos_duplicados as $grupo_ids) {
        $articulos_grupo = [];
        $primer_post = null;
        
        foreach ($grupo_ids as $post_id) {
            $post = get_post($post_id);
            if (!$post) continue;
            
            // Guardar el primer post para crear el post de auditoría
            if (!$primer_post) {
                $primer_post = $post;
            }
            
            // Asignar estado "duplicado" a la taxonomía
            $term_duplicado = get_term_by('slug', 'duplicado', 'estado-de-auditoria');
            if (!$term_duplicado) {
                // Crear término si no existe
                $term_result = wp_insert_term('Duplicado', 'estado-de-auditoria', array('slug' => 'duplicado'));
                if (!is_wp_error($term_result)) {
                    $term_duplicado = get_term($term_result['term_id'], 'estado-de-auditoria');
                }
            }
            if ($term_duplicado) {
                wp_set_post_terms($post_id, array($term_duplicado->term_id), 'estado-de-auditoria');
            }
            
            $articulos_grupo[] = [
                'id' => $post->ID,
                'tipo' => obtener_tipo_post($post->ID),
                'titulo' => $post->post_title,
                'fecha' => formatear_fecha_espanol($post->post_date),
                'estado' => 'duplicado'
            ];
        }
        
        // Crear post de auditoría para el grupo completo (usando el primer post como base)
        $auditoria_id = null;
        if ($primer_post && !empty($grupo_ids)) {
            $auditoria_id = crear_post_auditoria($primer_post->ID, 'Fusion', null, $grupo_ids);
            
            // Generar contenido nuevo fusionando los posts duplicados
            if ($auditoria_id && count($grupo_ids) > 1) {
                // Combinar contenido de todos los posts del grupo para generar contenido fusionado
                $contenidos_combinados = '';
                $titulos_combinados = array();
                $imagenes_fusion = array();
                
                foreach ($grupo_ids as $post_id_fusion) {
                    $post_fusion = get_post($post_id_fusion);
                    if ($post_fusion) {
                        $titulos_combinados[] = $post_fusion->post_title;
                        $contenidos_combinados .= "\n\n--- CONTENIDO DE: " . $post_fusion->post_title . " ---\n\n";
                        $contenidos_combinados .= wp_strip_all_tags($post_fusion->post_content);
                        
                        // Extraer imágenes de cada post del grupo
                        $imagenes_post = extraer_imagenes_del_contenido($post_fusion->post_content);
                        if (!empty($imagenes_post)) {
                            // Evitar duplicados al combinar imágenes
                            foreach ($imagenes_post as $img) {
                                $is_duplicate = false;
                                foreach ($imagenes_fusion as $existing) {
                                    if ($existing['url'] === $img['url']) {
                                        $is_duplicate = true;
                                        break;
                                    }
                                }
                                if (!$is_duplicate) {
                                    $imagenes_fusion[] = $img;
                                }
                            }
                        }
                    }
                }
                
                // Si no hay imágenes en los contenidos, buscar una imagen en la web y añadirla a WordPress
                if (empty($imagenes_fusion) && $primer_post) {
                    $imagen_web = obtener_o_buscar_imagen_para_contenido($primer_post->ID, $primer_post->post_title);
                    if ($imagen_web) {
                        $imagenes_fusion = array($imagen_web);
                    }
                }
                
                // Generar contenido fusionado y vigente con información de imágenes
                $tiempo_inicio_generacion_fusion = microtime(true);
                $contenido_fusionado = generar_contenido_fusionado(
                    $primer_post->post_title,
                    $titulos_combinados,
                    $contenidos_combinados,
                    $api_key,
                    $imagenes_fusion
                );
                $tiempo_generacion_fusion = microtime(true) - $tiempo_inicio_generacion_fusion;
                registrar_tiempo_ejecucion(
                    'FASE 2 - Generación contenido fusionado',
                    $tiempo_generacion_fusion,
                    'Post ID: ' . $auditoria_id . ' | Posts fusionados: ' . count($grupo_ids)
                );
                
                if ($contenido_fusionado) {
                    // Extraer el título del h1 generado por la IA
                    $titulo_extraido = extraer_titulo_h1($contenido_fusionado);
                    
                    // Limpiar el contenido: eliminar h1 y fechas de actualización
                    $contenido_limpio = limpiar_contenido_ia($contenido_fusionado);
                    
                    // Reemplazar placeholders de URLs de imágenes con URLs reales
                    $contenido_con_urls_reales = reemplazar_urls_imagenes_en_contenido($contenido_limpio, $imagenes_fusion);
                    
                    // Verificar si el contenido generado tiene imágenes, si no, insertarlas
                    $contenido_con_imagenes = insertar_imagenes_en_contenido($contenido_con_urls_reales, $imagenes_fusion, $titulo_extraido ? $titulo_extraido : $primer_post->post_title);
                    
                    // Actualizar el título y contenido del post de auditoría
                    $update_data = array(
                        'ID' => $auditoria_id,
                        'post_content' => $contenido_con_imagenes
                    );
                    
                    // Si se extrajo un título del h1, actualizar el título del post
                    if ($titulo_extraido) {
                        $update_data['post_title'] = $titulo_extraido;
                    }
                    
                    wp_update_post($update_data);
                    
                    // LOG: Creación de post de auditoría por fusión
                    crear_log_accion(
                        'Auditoría IA: Fusión de ' . count($grupo_ids) . ' artículos - ' . ($titulo_extraido ? $titulo_extraido : $primer_post->post_title),
                        get_edit_post_link($auditoria_id),
                        'Estado: Duplicado',
                        'GPT-4o-mini con prompt_modulo_3',
                        $user_id_to_log
                    );
                    
                    // Analizar contenido y asignar taxonomías y campos ACF automáticamente
                    $tiempo_inicio_taxonomias_fusion = microtime(true);
                    $titulo_para_analisis = $titulo_extraido ? $titulo_extraido : $primer_post->post_title;
                    $sugerencias = analizar_contenido_para_taxonomias($titulo_para_analisis, $contenido_limpio, $api_key);
                    $tiempo_taxonomias_fusion = microtime(true) - $tiempo_inicio_taxonomias_fusion;
                    registrar_tiempo_ejecucion(
                        'FASE 2 - Análisis taxonomías (Fusión)',
                        $tiempo_taxonomias_fusion,
                        'Post ID: ' . $auditoria_id
                    );
                    
                    if ($sugerencias) {
                        asignar_taxonomias_y_acf_automatico($auditoria_id, $sugerencias);
                        
                        // LOG: Asignación de taxonomías y campos ACF
                        $taxonomias_asignadas = array();
                        if (!empty($sugerencias['tecnologia'])) {
                            $taxonomias_asignadas[] = 'Tecnología: ' . implode(', ', array_column($sugerencias['tecnologia'], 'name'));
                        }
                        if (!empty($sugerencias['nivel_de_complejidad'])) {
                            $taxonomias_asignadas[] = 'Nivel: ' . implode(', ', array_column($sugerencias['nivel_de_complejidad'], 'name'));
                        }
                        if (!empty($sugerencias['eje_estrategico'])) {
                            $taxonomias_asignadas[] = 'Eje: ' . implode(', ', array_column($sugerencias['eje_estrategico'], 'name'));
                        }
                        if (!empty($sugerencias['tiempo_estimado_de_consumo'])) {
                            $taxonomias_asignadas[] = 'Tiempo: ' . implode(', ', array_column($sugerencias['tiempo_estimado_de_consumo'], 'name'));
                        }
                        
                        // crear_log_accion(
                        //     'Auditoría IA: Asignación automática de taxonomías (Fusión)',
                        //     get_edit_post_link($auditoria_id),
                        //     !empty($taxonomias_asignadas) ? implode(' | ', $taxonomias_asignadas) : 'Sin taxonomías',
                        //     'Análisis de contenido con GPT-4o-mini'
                        // );
                    }
                }
            }
        }
        
        if (!empty($articulos_grupo)) {
            $fusion_grupos[] = [
                'articulos' => $articulos_grupo,
                'accion' => 'Ver propuesta de fusión',
                'id' => $auditoria_id,
                'url' => $auditoria_id ? get_edit_post_link($auditoria_id) : '#'
            ];
        }
    }
    
    // Tiempo total FASE 2
    $tiempo_fase2 = microtime(true) - $tiempo_inicio_fase2;
    registrar_tiempo_ejecucion(
        'FASE 2 - Total (Comparación vectores y generación fusionado)',
        $tiempo_fase2,
        'Grupos procesados: ' . count($fusion_grupos)
    );

    $analisis_full = [];

    // --- FASE 3: AUDITORÍA DE CONTENIDO (FULL TEXT) ---
    $tiempo_inicio_fase3 = microtime(true);
    foreach ($posts as $p) {
        if (in_array($p->ID, $procesados_ids)) continue; 
        if (count($reescritura) >= 5) break; 

        // Usamos el texto limpio que guardamos antes
        $texto_analisis = $textos_limpios[$p->ID];
        
        // Medir tiempo de consulta GPT (la función interna también registrará su tiempo)
        $tiempo_inicio_audit_post = microtime(true);
        $analisis = consultar_gpt_audit_full($p->post_title, $texto_analisis, $api_key);
        $tiempo_audit_post = microtime(true) - $tiempo_inicio_audit_post;
        registrar_tiempo_ejecucion(
            'FASE 3 - Consulta GPT Audit (por post)',
            $tiempo_audit_post,
            'Post ID: ' . $p->ID . ' | Estado: ' . ($analisis['estado'] ?? 'N/A')
        );
        
        $analisis_full[] = $analisis;
        if ($analisis['estado'] !== 'Vigente') {
            // Mapear estados de GPT a slugs de taxonomía
            $estado_slug = 'redundante';
            if ($analisis['estado'] === 'Desactualizado') {
                $estado_slug = 'desactualizado';
            } elseif ($analisis['estado'] === 'Mejorable') {
                $estado_slug = 'mejorable';
            }
            
            // Obtener o crear término de estado
            $term_estado = get_term_by('slug', $estado_slug, 'estado-de-auditoria');
            if (!$term_estado) {
                // Crear término si no existe
                $term_nombre = ucfirst($estado_slug);
                $term_result = wp_insert_term($term_nombre, 'estado-de-auditoria', array('slug' => $estado_slug));
                if (!is_wp_error($term_result)) {
                    $term_estado = get_term($term_result['term_id'], 'estado-de-auditoria');
                }
            }
            
            // Asignar estado al post original
            if ($term_estado) {
                wp_set_post_terms($p->ID, array($term_estado->term_id), 'estado-de-auditoria');
            }
            
            // Crear post de auditoría para reescritura
            $auditoria_id = crear_post_auditoria($p->ID, 'Reescribir', $p->ID, null);
            
            // Si se creó el post de auditoría, generar contenido nuevo vigente
            if ($auditoria_id) {
                // Extraer imágenes del contenido original antes de generar el nuevo contenido
                $imagenes_originales = extraer_imagenes_del_contenido($p->post_content);
                
                // Si no hay imágenes en el contenido, buscar una imagen en la web y añadirla a WordPress
                if (empty($imagenes_originales)) {
                    $imagen_web = obtener_o_buscar_imagen_para_contenido($p->ID, $p->post_title);
                    if ($imagen_web) {
                        $imagenes_originales = array($imagen_web);
                    }
                }
                
                // Generar contenido nuevo con información de imágenes disponibles
                // La función interna también registrará su tiempo
                $tiempo_inicio_generacion_vigente = microtime(true);
                $contenido_nuevo = generar_contenido_vigente($p->post_title, $p->post_content, $analisis['estado'], $analisis['razon'], $api_key, $imagenes_originales);
                $tiempo_generacion_vigente = microtime(true) - $tiempo_inicio_generacion_vigente;
                registrar_tiempo_ejecucion(
                    'FASE 3 - Generación contenido vigente (por post)',
                    $tiempo_generacion_vigente,
                    'Post ID: ' . $p->ID . ' | Auditoría ID: ' . $auditoria_id
                );
                
                if ($contenido_nuevo) {
                    // Extraer el título del h1 generado por la IA
                    $titulo_extraido = extraer_titulo_h1($contenido_nuevo);
                    
                    // Limpiar el contenido: eliminar h1 y fechas de actualización
                    $contenido_limpio = limpiar_contenido_ia($contenido_nuevo);
                    
                    // Reemplazar placeholders de URLs de imágenes con URLs reales
                    $contenido_con_urls_reales = reemplazar_urls_imagenes_en_contenido($contenido_limpio, $imagenes_originales);
                    
                    // Verificar si el contenido generado tiene imágenes, si no, insertarlas
                    $contenido_con_imagenes = insertar_imagenes_en_contenido($contenido_con_urls_reales, $imagenes_originales, $titulo_extraido ? $titulo_extraido : $p->post_title);
                    
                    // Actualizar el título y contenido del post de auditoría
                    $tiempo_inicio_bd = microtime(true);
                    $update_data = array(
                        'ID' => $auditoria_id,
                        'post_content' => $contenido_con_imagenes
                    );
                    
                    // Si se extrajo un título del h1, actualizar el título del post
                    if ($titulo_extraido) {
                        $update_data['post_title'] = $titulo_extraido;
                    }
                    
                    wp_update_post($update_data);
                    $tiempo_bd = microtime(true) - $tiempo_inicio_bd;
                    registrar_tiempo_ejecucion(
                        'FASE 3 - Operaciones BD (actualizar post)',
                        $tiempo_bd,
                        'Post ID: ' . $auditoria_id
                    );
                    
                    // LOG: Creación de post de auditoría por reescritura
                    crear_log_accion(
                        'Auditoría IA: Reescritura - ' . ($titulo_extraido ? $titulo_extraido : $p->post_title),
                        get_edit_post_link($auditoria_id),
                        'Estado: ' . ucfirst($estado_slug),
                        'GPT-4o-mini con prompt_modulo_3',
                        $user_id_to_log
                    );
                    
                    // Analizar contenido y asignar taxonomías y campos ACF automáticamente
                    // La función interna también registrará su tiempo
                    $tiempo_inicio_taxonomias_reescritura = microtime(true);
                    $titulo_para_analisis = $titulo_extraido ? $titulo_extraido : $p->post_title;
                    $sugerencias = analizar_contenido_para_taxonomias($titulo_para_analisis, $contenido_limpio, $api_key);
                    $tiempo_taxonomias_reescritura = microtime(true) - $tiempo_inicio_taxonomias_reescritura;
                    registrar_tiempo_ejecucion(
                        'FASE 3 - Análisis taxonomías (Reescritura)',
                        $tiempo_taxonomias_reescritura,
                        'Post ID: ' . $auditoria_id
                    );
                    
                    if ($sugerencias) {
                        asignar_taxonomias_y_acf_automatico($auditoria_id, $sugerencias);
                        
                        // LOG: Asignación de taxonomías y campos ACF
                        $taxonomias_asignadas = array();
                        if (!empty($sugerencias['tecnologia'])) {
                            $taxonomias_asignadas[] = 'Tecnología: ' . implode(', ', array_column($sugerencias['tecnologia'], 'name'));
                        }
                        if (!empty($sugerencias['nivel_de_complejidad'])) {
                            $taxonomias_asignadas[] = 'Nivel: ' . implode(', ', array_column($sugerencias['nivel_de_complejidad'], 'name'));
                        }
                        if (!empty($sugerencias['eje_estrategico'])) {
                            $taxonomias_asignadas[] = 'Eje: ' . implode(', ', array_column($sugerencias['eje_estrategico'], 'name'));
                        }
                        if (!empty($sugerencias['tiempo_estimado_de_consumo'])) {
                            $taxonomias_asignadas[] = 'Tiempo: ' . implode(', ', array_column($sugerencias['tiempo_estimado_de_consumo'], 'name'));
                        }
                        
                        // crear_log_accion(
                        //     'Auditoría IA: Asignación automática de taxonomías',
                        //     get_edit_post_link($auditoria_id),
                        //     !empty($taxonomias_asignadas) ? implode(' | ', $taxonomias_asignadas) : 'Sin taxonomías',
                        //     'Análisis de contenido con GPT-4o-mini'
                        // );
                    }
                }
            }
            
            // Mapear para respuesta
            $estado_reescritura = $estado_slug;
            
            $reescritura[] = [
                'id' => $p->ID,
                'tipo' => obtener_tipo_post($p->ID),
                'titulo' => $p->post_title,
                'fecha' => formatear_fecha_espanol($p->post_date),
                'estado' => $estado_reescritura,
                'url' => $auditoria_id ? get_edit_post_link($auditoria_id) : '#'
            ];
        } else {
            // Si es vigente, asignar estado "vigente"
            $term_vigente = get_term_by('slug', 'vigente', 'estado-de-auditoria');
            if (!$term_vigente) {
                $term_result = wp_insert_term('Vigente', 'estado-de-auditoria', array('slug' => 'vigente'));
                if (!is_wp_error($term_result)) {
                    $term_vigente = get_term($term_result['term_id'], 'estado-de-auditoria');
                }
            }
            if ($term_vigente) {
                wp_set_post_terms($p->ID, array($term_vigente->term_id), 'estado-de-auditoria');
            }
        }
    }
    
    // Tiempo total FASE 3
    $tiempo_fase3 = microtime(true) - $tiempo_inicio_fase3;
    registrar_tiempo_ejecucion(
        'FASE 3 - Total (Auditoría de contenido)',
        $tiempo_fase3,
        'Posts procesados: ' . count($reescritura)
    );

    // LOG: Finalización del proceso de auditoría
    $total_reescrituras = count($reescritura);
    $total_fusiones = count($fusion_grupos);
    $total_procesados = $total_reescrituras + $total_fusiones;
    
    crear_log_accion(
        'Auditoría IA: Proceso finalizado',
        '',
        'Posts procesados: ' . $total_procesados . ' (Reescritos: ' . $total_reescrituras . ', Fusionados: ' . $total_fusiones . ')',
        'GPT-4o-mini - Auditoría completa',
        $user_id_to_log
    );
    
    // Registrar tiempo total de ejecución
    $tiempo_total = microtime(true) - $tiempo_inicio_total;
    registrar_tiempo_ejecucion(
        'Tiempo Total Ejecución',
        $tiempo_total,
        'Posts procesados: ' . $total_procesados . ' (Reescritos: ' . $total_reescrituras . ', Fusionados: ' . $total_fusiones . ')'
    );
    
    restore_current_blog();

    return [
        'success' => true,
        'analisis' => $analisis_full,
        'informe' => [
            'reescritura' => $reescritura,
            'fusion' => $fusion_grupos
        ]
    ];
}

/**
 * Función auxiliar para crear post de auditoría
 * 
 * @param int $post_id_origen ID del post original
 * @param string $tipo_accion "Reescribir" o "Fusion"
 * @param int|null $publicacion_relacionada_id ID del post relacionado (solo para Reescribir)
 * @param array|null $publicaciones_relacionadas_ids Array de IDs de posts (solo para Fusion)
 * @return int|false ID del post de auditoría creado o false si falla
 */
function crear_post_auditoria($post_id_origen, $tipo_accion, $publicacion_relacionada_id = null, $publicaciones_relacionadas_ids = null) {
    $post_origen = get_post($post_id_origen);
    if (!$post_origen) {
        return false;
    }
    
    // Crear nuevo post en el post type "auditoria-de-articul"
    // Duplicar el contenido completo del post original
    $auditoria_post = array(
        'post_title'   => 'Auditoría: ' . $post_origen->post_title,
        'post_content' => $post_origen->post_content, // Duplicar contenido completo
        'post_excerpt' => $post_origen->post_excerpt, // Duplicar extracto si existe
        'post_status'  => 'publish',
        'post_type'    => 'auditoria-de-articul',
        'post_date'    => current_time('mysql'),
    );
    
    $auditoria_id = wp_insert_post($auditoria_post);
    
    if (is_wp_error($auditoria_id) || $auditoria_id === 0) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            ticn_ia_log('Error al crear post de auditoría: ' . (is_wp_error($auditoria_id) ? $auditoria_id->get_error_message() : 'ID inválido'));
        }
        return false;
    }
    
    // Duplicar imagen destacada si existe
    $thumbnail_id = get_post_thumbnail_id($post_id_origen);
    if ($thumbnail_id) {
        set_post_thumbnail($auditoria_id, $thumbnail_id);
    }
    
    // Duplicar metadatos comunes (opcional, según necesidades)
    $meta_keys_to_copy = array('_thumbnail_id');
    foreach ($meta_keys_to_copy as $meta_key) {
        $meta_value = get_post_meta($post_id_origen, $meta_key, true);
        if ($meta_value !== '') {
            update_post_meta($auditoria_id, $meta_key, $meta_value);
        }
    }
    
    // Asignar campos ACF
    // El campo tipo_de_accion acepta "Reescribir" o "Fusion" según el JSON
    update_field('tipo_de_accion', $tipo_accion, $auditoria_id);
    
    if ($tipo_accion === 'Reescribir' && $publicacion_relacionada_id) {
        // Para reescribir, asignar un solo post ID
        update_field('publicacion_relacionada', intval($publicacion_relacionada_id), $auditoria_id);
    } elseif ($tipo_accion === 'Fusion' && $publicaciones_relacionadas_ids && is_array($publicaciones_relacionadas_ids)) {
        // Para fusión, asignar array de IDs
        // ACF post_object con multiple=1 espera un array de IDs
        $ids_array = array_map('intval', $publicaciones_relacionadas_ids);
        update_field('publicaciones_relacionadas', $ids_array, $auditoria_id);
    }
    
    return $auditoria_id;
}

// Función auxiliar para similitud (se mantiene igual)
function calcular_similitud_coseno($vecA, $vecB) {
    $dotProduct = 0; $normA = 0; $normB = 0;
    foreach ($vecA as $key => $val) {
        $dotProduct += $val * $vecB[$key];
        $normA += $val * $val;
        $normB += $vecB[$key] * $vecB[$key];
    }
    return ($normA * $normB) == 0 ? 0 : $dotProduct / (sqrt($normA) * sqrt($normB));
}

// Función auxiliar para consultar GPT con texto completo
function consultar_gpt_audit_full($titulo, $contenido, $api_key) {
    // Medir tiempo de preparación del prompt
    $tiempo_inicio_preparacion = microtime(true);
    $sistem_prompt = get_field('prompt_modulo_2','option');
    
    // Validación: contenido vacío o insuficiente
    if (empty($contenido) || mb_strlen(trim($contenido)) < 100) {
        return ['estado' => 'Mejorable', 'razon' => 'Contenido vacío o insuficiente'];
    }
    
    // Limitamos el contenido para el PROMPT del Chat.
    // Aunque GPT-4o-mini acepta 128k tokens, enviarlos todos es lento y caro.
    // Enviamos los primeros 15,000 caracteres (suficiente para entender el contexto profundo).
    $contenido_prompt = mb_substr($contenido, 0, 15000);

    $prompt = "Actúa como Auditor SEO. Analiza el siguiente post completo:
    
    TÍTULO: $titulo
    CONTENIDO: $contenido_prompt
    
    Reglas:
    1. Si detectas fechas antiguas (ej: 'lo mejor de 2018') o si el contenido no es relevante para la fecha actual, marca como Desactualizado.
    2. Si el contenido es corto o superficial, marca como Mejorable.
    3. Si el título NO tiene coherencia o relación directa con el contenido principal o el contenido es simple y no tiene información relevante, marca como Mejorable.
    4. Responde SOLO JSON: {estado: 'Vigente'|'Mejorable'|'Desactualizado', razon: 'texto breve'}";

    $body = [
        'model' => ticn_ia_modelo_chat(),
        'messages' => [
            ['role' => 'system', 'content' => 'Eres un sistema backend que responde solo JSON.'],
            ['role' => 'system', 'content' => $sistem_prompt],
            ['role' => 'user', 'content' => $prompt]
        ],
        'response_format' => ['type' => 'json_object']
    ];
    $tiempo_preparacion = microtime(true) - $tiempo_inicio_preparacion;
    registrar_tiempo_ejecucion(
        'consultar_gpt_audit_full - Preparación prompt',
        $tiempo_preparacion,
        'Título: ' . mb_substr($titulo, 0, 50)
    );

    // Medir tiempo de llamada a API
    $tiempo_inicio_api = microtime(true);
    $response = wp_remote_post('https://api.openai.com/v1/chat/completions', array(
        'headers' => ['Authorization' => 'Bearer ' . $api_key, 'Content-Type' => 'application/json'],
        'body'    => json_encode($body),
        'timeout' => 45 // Mayor timeout para respuestas largas
    ));
    $tiempo_api = microtime(true) - $tiempo_inicio_api;
    registrar_tiempo_ejecucion(
        'consultar_gpt_audit_full - API OpenAI Chat Completions',
        $tiempo_api,
        'Título: ' . mb_substr($titulo, 0, 50)
    );

    if (is_wp_error($response)) return ['estado' => 'Error', 'razon' => 'Fallo API'];
    
    // Medir tiempo de procesamiento de respuesta
    $tiempo_inicio_procesamiento = microtime(true);
    $raw = json_decode(wp_remote_retrieve_body($response), true);
    
    // Registrar consumo de tokens (Chat Audit)
    if (isset($raw['usage']['total_tokens'])) {
        if (!registrar_consumo_tokens($raw['usage']['total_tokens'])) {
            return ['success' => false, 'error' => 'Se ha alcanzado el límite diario de tokens de OpenAI.'];
        }
    }
    // Manejo de errores básicos de respuesta
    if (!isset($raw['choices'][0]['message']['content'])) return ['estado' => 'Error', 'razon' => 'Respuesta invalida'];
    
    $resultado = json_decode($raw['choices'][0]['message']['content'], true);
    $tiempo_procesamiento = microtime(true) - $tiempo_inicio_procesamiento;
    registrar_tiempo_ejecucion(
        'consultar_gpt_audit_full - Procesamiento respuesta',
        $tiempo_procesamiento,
        'Estado: ' . ($resultado['estado'] ?? 'N/A')
    );
    
    return $resultado;
}

/**
 * Función auxiliar para generar contenido nuevo vigente usando GPT
 * 
 * @param string $titulo Título del post original
 * @param string $contenido_original Contenido original del post
 * @param string $estado_actual Estado actual detectado (Desactualizado, Mejorable, etc)
 * @param string $razon Razón del estado
 * @param string $api_key API key de OpenAI
 * @param array $imagenes_disponibles Array opcional con información de imágenes disponibles
 * @return string|false Contenido nuevo generado o false si falla
 */
function generar_contenido_vigente($titulo, $contenido_original, $estado_actual, $razon, $api_key, $imagenes_disponibles = array()) {
    // Medir tiempo de preparación del prompt
    $tiempo_inicio_preparacion = microtime(true);
    // Obtener prompt de generación de contenido (prompt_modulo_3)
    $sistem_prompt = get_field('prompt_modulo_3', 'option');
    if (empty($sistem_prompt)) {
        $sistem_prompt = 'Eres un experto redactor de contenido web que mejora artículos para hacerlos vigentes, actualizados y de alta calidad.';
    }
    
    // Limitar contenido original para el prompt (primeros 20,000 caracteres)
    $contenido_prompt = mb_substr($contenido_original, 0, 20000);

    $fuente_prompt = get_fonts_search();

    $texto_fuentes = $fuente_prompt['prompt'];
    $texto_instrucciones_prompt = $fuente_prompt['instrucciones_prompt'];
    
    // Preparar información de imágenes para el prompt
    $info_imagenes = '';
    if (!empty($imagenes_disponibles) && is_array($imagenes_disponibles)) {
        $info_imagenes = "\n\nIMÁGENES DISPONIBLES DEL CONTENIDO ORIGINAL:\n";
        $info_imagenes .= "El artículo original contiene las siguientes imágenes que DEBES usar en el contenido reescrito. IMPORTANTE: Usa las URLs EXACTAS proporcionadas:\n\n";
        
        foreach ($imagenes_disponibles as $index => $imagen) {
            $info_imagenes .= "IMAGEN " . ($index + 1) . ":\n";
            $info_imagenes .= "URL: " . $imagen['url'] . "\n";
            if (!empty($imagen['alt'])) {
                $info_imagenes .= "Texto alternativo (alt): " . $imagen['alt'] . "\n";
            }
            if (!empty($imagen['caption'])) {
                $info_imagenes .= "Caption: " . $imagen['caption'] . "\n";
            }
            $info_imagenes .= "\n";
        }
        
        $info_imagenes .= "INSTRUCCIONES CRÍTICAS SOBRE IMÁGENES:\n";
        $info_imagenes .= "- DEBES usar las URLs EXACTAS proporcionadas arriba en el atributo src de las etiquetas <img>\n";
        $info_imagenes .= "- NO uses placeholders como 'URL', 'URL_DE_LA_IMAGEN', '[URL]' o similares\n";
        $info_imagenes .= "- Incluye las imágenes existentes en el contenido reescrito cuando sea apropiado y relevante\n";
        $info_imagenes .= "- Usa el formato de bloques de Gutenberg para imágenes: <!-- wp:image --><figure class=\"wp-block-image\"><img src=\"URL_REAL_AQUI\" alt=\"TEXTO_ALT\" /></figure><!-- /wp:image -->\n";
        $info_imagenes .= "- Coloca las imágenes estratégicamente dentro del contenido para mejorar la experiencia de lectura\n";
        $info_imagenes .= "- Mantén los textos alternativos (alt) de las imágenes cuando sea posible\n";
        $info_imagenes .= "- Ejemplo correcto: <img src=\"" . (!empty($imagenes_disponibles[0]['url']) ? $imagenes_disponibles[0]['url'] : '') . "\" alt=\"Descripción\" />\n";
    }
    
    $prompt = <<<PROMPT
        Necesito que reescribas y actualices el siguiente artículo para convertirlo en contenido vigente y de alta calidad, optimizado para SEO.

        TÍTULO ORIGINAL: $titulo

        CONTENIDO ORIGINAL:
        $contenido_prompt

        ESTADO ACTUAL: $estado_actual
        RAZÓN: $razon $info_imagenes

        === POLÍTICA DE FUENTES Y VERACIDAD (CRÍTICO) ===
        $texto_fuentes

        $texto_instrucciones_prompt

        INSTRUCCIONES DE SEO Y ESTRUCTURA HTML:
        1. Mantén el mismo tema y estructura general del artículo original
        2. Actualiza fechas, estadísticas y referencias a datos actuales
        3. Mejora la calidad del contenido haciéndolo más completo y útil
        4. Mantén el tono y estilo del original
        5. Asegúrate de que el contenido sea vigente y relevante para la fecha actual

        ESTRUCTURA DE BLOQUES DE GUTENBERG OBLIGATORIA:
        - El contenido DEBE estar en formato de bloques de Gutenberg usando comentarios HTML de bloques
        - El contenido debe tener UNA SOLA etiqueta <h1> con el título principal (o similar al título original)
        - Usa <h2> para secciones principales (mínimo 2-3 secciones)
        - Usa <h3> para subsecciones dentro de cada <h2>
        - Usa <p> para todos los párrafos de texto
        - Usa <ul> y <li> para listas cuando sea apropiado
        - Usa <strong> o <b> para palabras clave importantes
        - Usa <em> o <i> para énfasis cuando sea necesario
        - Mantén una jerarquía lógica: h1 > h2 > h3
        - Cada sección debe tener al menos 2-3 párrafos de contenido
        - El contenido total debe tener mínimo 800-1000 palabras

        FORMATO DE BLOQUES GUTENBERG (OBLIGATORIO):
        Cada elemento HTML debe estar envuelto en comentarios de bloques de Gutenberg:
        - Para párrafos: <!-- wp:paragraph --><p>texto</p><!-- /wp:paragraph -->
        - Para h1: <!-- wp:heading {"level":1} --><h1>Título</h1><!-- /wp:heading -->
        - Para h2: <!-- wp:heading {"level":2} --><h2>Subtítulo</h2><!-- /wp:heading -->
        - Para h3: <!-- wp:heading {"level":3} --><h3>Sub-subtítulo</h3><!-- /wp:heading -->
        - Para listas: <!-- wp:list --><ul><li>Item</li></ul><!-- /wp:list -->
        - Para texto en negrita dentro de párrafos: <strong>texto</strong> o <b>texto</b>
        - Para texto en cursiva: <em>texto</em> o <i>texto</i>

        EJEMPLO DE FORMATO CORRECTO:
        <!-- wp:heading {"level":1} -->
        <h1>Título Principal</h1>
        <!-- /wp:heading -->

        <!-- wp:paragraph -->
        <p>Este es el primer párrafo del contenido.</p>
        <!-- /wp:paragraph -->

        <!-- wp:heading {"level":2} -->
        <h2>Primera Sección</h2>
        <!-- /wp:heading -->

        <!-- wp:paragraph -->
        <p>Contenido de la primera sección con <strong>palabras clave importantes</strong>.</p>
        <!-- /wp:paragraph -->

        REGLAS DE SEO:
        - Incluye palabras clave relevantes de forma natural en los títulos y párrafos
        - Usa sinónimos y variaciones de las palabras clave principales
        - Crea contenido único y valioso, no duplicado
        - Asegúrate de que el contenido responda a la intención de búsqueda del usuario
        - Incluye información actualizada y relevante

        IMPORTANTE:
        - Responde SOLO con el contenido reescrito en formato de bloques de Gutenberg
        - NO incluyas explicaciones, comentarios fuera de los bloques ni texto fuera del formato
        - El contenido debe estar completo y listo para publicar en Gutenberg
        - Mantén la estructura del contenido original pero mejorada
        - TODOS los elementos HTML deben estar envueltos en comentarios de bloques de Gutenberg
    PROMPT;

    $body = [
        'model' => ticn_ia_modelo_chat(),
        'messages' => [
            ['role' => 'system', 'content' => 'Eres un redactor experto que mejora contenido web. Responde solo con el contenido reescrito en HTML.'],
            ['role' => 'system', 'content' => $sistem_prompt],
            ['role' => 'user', 'content' => $prompt]
        ],
        'temperature' => 0.7
    ];
    $tiempo_preparacion = microtime(true) - $tiempo_inicio_preparacion;
    registrar_tiempo_ejecucion(
        'generar_contenido_vigente - Preparación prompt',
        $tiempo_preparacion,
        'Título: ' . mb_substr($titulo, 0, 50) . ' | Imágenes: ' . count($imagenes_disponibles)
    );

    // Medir tiempo de llamada a API
    $tiempo_inicio_api = microtime(true);
    $response = wp_remote_post('https://api.openai.com/v1/chat/completions', array(
        'headers' => ['Authorization' => 'Bearer ' . $api_key, 'Content-Type' => 'application/json'],
        'body'    => json_encode($body),
        'timeout' => 90 // Mayor timeout para generación de contenido
    ));
    $tiempo_api = microtime(true) - $tiempo_inicio_api;
    registrar_tiempo_ejecucion(
        'generar_contenido_vigente - API OpenAI Chat Completions',
        $tiempo_api,
        'Título: ' . mb_substr($titulo, 0, 50)
    );

    if (is_wp_error($response)) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            ticn_ia_log('Error al generar contenido vigente: ' . $response->get_error_message());
        }
        return false;
    }
    
    $raw = json_decode(wp_remote_retrieve_body($response), true);

    // Registrar consumo de tokens (Contenido Vigente)
    if (isset($raw['usage']['total_tokens'])) {
        if (!registrar_consumo_tokens($raw['usage']['total_tokens'])) {
            return ['success' => false, 'error' => 'Se ha alcanzado el límite diario de tokens de OpenAI.'];
        }
    }
    
    // Manejo de errores básicos de respuesta
    if (!isset($raw['choices'][0]['message']['content'])) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            ticn_ia_log('Error: Respuesta inválida al generar contenido vigente');
        }
        return false;
    }
    
    $contenido_generado = $raw['choices'][0]['message']['content'];
    
    // Medir tiempo de limpieza y validación
    $tiempo_inicio_validacion = microtime(true);
    // Limpiar y validar el contenido generado
    $contenido_generado = trim($contenido_generado);
    
    // Eliminar marcadores de código markdown (```html al inicio y ``` al final)
    $contenido_generado = preg_replace('/^```html\s*/i', '', $contenido_generado);
    $contenido_generado = preg_replace('/^```\s*/i', '', $contenido_generado);
    $contenido_generado = preg_replace('/\s*```\s*$/i', '', $contenido_generado);
    $contenido_generado = trim($contenido_generado);
    
    // Si el contenido está vacío o es muy corto, retornar false
    if (empty($contenido_generado) || strlen($contenido_generado) < 100) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            ticn_ia_log('Error: Contenido generado demasiado corto o vacío');
        }
        return false;
    }
    $tiempo_validacion = microtime(true) - $tiempo_inicio_validacion;
    registrar_tiempo_ejecucion(
        'generar_contenido_vigente - Limpieza y validación',
        $tiempo_validacion,
        'Longitud contenido: ' . strlen($contenido_generado) . ' caracteres'
    );
    
    return $contenido_generado;
}

/**
 * Función auxiliar para generar contenido fusionado y vigente a partir de múltiples posts
 * 
 * @param string $titulo_principal Título principal del post
 * @param array $titulos_combinados Array de títulos de los posts a fusionar
 * @param string $contenidos_combinados Contenido combinado de todos los posts
 * @param string $api_key API key de OpenAI
 * @return string|false Contenido fusionado generado o false si falla
 */
function generar_contenido_fusionado($titulo_principal, $titulos_combinados, $contenidos_combinados, $api_key, $imagenes_disponibles = array()) {
    // Medir tiempo de preparación del prompt
    $tiempo_inicio_preparacion = microtime(true);
    // Obtener prompt de generación de contenido (prompt_modulo_3)
    $sistem_prompt = get_field('prompt_modulo_3', 'option');
    if (empty($sistem_prompt)) {
        $sistem_prompt = 'Eres un experto redactor de contenido web que fusiona artículos similares en un único contenido vigente y de alta calidad.';
    }
    
    // Limitar contenido combinado para el prompt (primeros 25,000 caracteres)
    $contenido_prompt = mb_substr($contenidos_combinados, 0, 25000);

    $fuente_prompt = get_fonts_search();

    $texto_fuentes = $fuente_prompt['prompt'];
    $texto_instrucciones_prompt = $fuente_prompt['instrucciones_prompt'];

    $lista_titulos = implode(', ', $titulos_combinados);
    
    // Preparar información de imágenes para el prompt
    $info_imagenes = '';
    if (!empty($imagenes_disponibles) && is_array($imagenes_disponibles)) {
        $info_imagenes = "\n\nIMÁGENES DISPONIBLES DE LOS ARTÍCULOS ORIGINALES:\n";
        $info_imagenes .= "Los artículos originales contienen las siguientes imágenes que DEBES usar en el contenido fusionado. IMPORTANTE: Usa las URLs EXACTAS proporcionadas:\n\n";
        
        foreach ($imagenes_disponibles as $index => $imagen) {
            $info_imagenes .= "IMAGEN " . ($index + 1) . ":\n";
            $info_imagenes .= "URL: " . $imagen['url'] . "\n";
            if (!empty($imagen['alt'])) {
                $info_imagenes .= "Texto alternativo (alt): " . $imagen['alt'] . "\n";
            }
            if (!empty($imagen['caption'])) {
                $info_imagenes .= "Caption: " . $imagen['caption'] . "\n";
            }
            $info_imagenes .= "\n";
        }
        
        $info_imagenes .= "INSTRUCCIONES CRÍTICAS SOBRE IMÁGENES:\n";
        $info_imagenes .= "- DEBES usar las URLs EXACTAS proporcionadas arriba en el atributo src de las etiquetas <img>\n";
        $info_imagenes .= "- NO uses placeholders como 'URL', 'URL_DE_LA_IMAGEN', '[URL]' o similares\n";
        $info_imagenes .= "- Incluye las imágenes existentes en el contenido fusionado cuando sea apropiado y relevante\n";
        $info_imagenes .= "- Usa el formato de bloques de Gutenberg para imágenes: <!-- wp:image --><figure class=\"wp-block-image\"><img src=\"URL_REAL_AQUI\" alt=\"TEXTO_ALT\" /></figure><!-- /wp:image -->\n";
        $info_imagenes .= "- Coloca las imágenes estratégicamente dentro del contenido para mejorar la experiencia de lectura\n";
        $info_imagenes .= "- Mantén los textos alternativos (alt) de las imágenes cuando sea posible\n";
        $info_imagenes .= "- Ejemplo correcto: <img src=\"" . (!empty($imagenes_disponibles[0]['url']) ? $imagenes_disponibles[0]['url'] : '') . "\" alt=\"Descripción\" />\n";
    }
    
    $prompt = <<<PROMPT
        Necesito que fusiones los siguientes artículos similares en un único contenido vigente, completo y de alta calidad, optimizado para SEO.

        TÍTULO PRINCIPAL: $titulo_principal

        ARTÍCULOS A FUSIONAR:
        $lista_titulos

        CONTENIDO DE LOS ARTÍCULOS:
        $contenido_prompt $info_imagenes

        === POLÍTICA DE FUENTES Y VERACIDAD (CRÍTICO) ===
        $texto_fuentes

        $texto_instrucciones_prompt

        INSTRUCCIONES DE FUSIÓN:
        1. Fusiona el mejor contenido de todos los artículos en uno solo
        2. Elimina información duplicada y redundante
        3. Mantén solo la información más actualizada y relevante
        4. Actualiza fechas, estadísticas y referencias a datos actuales
        5. Crea una estructura coherente y bien organizada
        6. Asegúrate de que el contenido sea vigente y relevante para la fecha actual

        ESTRUCTURA DE BLOQUES DE GUTENBERG OBLIGATORIA:
        - El contenido DEBE estar en formato de bloques de Gutenberg usando comentarios HTML de bloques
        - El contenido debe tener UNA SOLA etiqueta <h1> con el título principal
        - Usa <h2> para secciones principales (mínimo 3-4 secciones bien definidas)
        - Usa <h3> para subsecciones dentro de cada <h2>
        - Usa <p> para todos los párrafos de texto
        - Usa <ul> y <li> para listas cuando sea apropiado
        - Usa <strong> o <b> para palabras clave importantes
        - Usa <em> o <i> para énfasis cuando sea necesario
        - Mantén una jerarquía lógica: h1 > h2 > h3
        - Cada sección debe tener al menos 3-4 párrafos de contenido sustancial
        - El contenido total debe tener mínimo 1200-1500 palabras (ya que fusiona múltiples artículos)

        FORMATO DE BLOQUES GUTENBERG (OBLIGATORIO):
        Cada elemento HTML debe estar envuelto en comentarios de bloques de Gutenberg:
        - Para párrafos: <!-- wp:paragraph --><p>texto</p><!-- /wp:paragraph -->
        - Para h1: <!-- wp:heading {"level":1} --><h1>Título</h1><!-- /wp:heading -->
        - Para h2: <!-- wp:heading {"level":2} --><h2>Subtítulo</h2><!-- /wp:heading -->
        - Para h3: <!-- wp:heading {"level":3} --><h3>Sub-subtítulo</h3><!-- /wp:heading -->
        - Para listas: <!-- wp:list --><ul><li>Item</li></ul><!-- /wp:list -->
        - Para texto en negrita dentro de párrafos: <strong>texto</strong> o <b>texto</b>
        - Para texto en cursiva: <em>texto</em> o <i>texto</i>

        EJEMPLO DE FORMATO CORRECTO:
        <!-- wp:heading {"level":1} -->
        <h1>Título Principal</h1>
        <!-- /wp:heading -->

        <!-- wp:paragraph -->
        <p>Este es el primer párrafo del contenido fusionado.</p>
        <!-- /wp:paragraph -->

        <!-- wp:heading {"level":2} -->
        <h2>Primera Sección</h2>
        <!-- /wp:heading -->

        <!-- wp:paragraph -->
        <p>Contenido de la primera sección con <strong>palabras clave importantes</strong>.</p>
        <!-- /wp:paragraph -->

        REGLAS DE SEO:
        - Incluye palabras clave relevantes de forma natural en los títulos y párrafos
        - Usa sinónimos y variaciones de las palabras clave principales
        - Crea contenido único y valioso, combinando lo mejor de cada artículo
        - Asegúrate de que el contenido responda a la intención de búsqueda del usuario
        - Incluye información actualizada y relevante
        - Evita contenido duplicado o redundante

        IMPORTANTE:
        - Responde SOLO con el contenido fusionado en formato de bloques de Gutenberg
        - NO incluyas explicaciones, comentarios fuera de los bloques ni texto fuera del formato
        - El contenido debe estar completo y listo para publicar en Gutenberg
        - Crea una estructura lógica y bien organizada
        - TODOS los elementos HTML deben estar envueltos en comentarios de bloques de Gutenberg
    PROMPT;

    $body = [
        'model' => ticn_ia_modelo_chat(),
        'messages' => [
            ['role' => 'system', 'content' => 'Eres un redactor experto que fusiona contenido web. Responde solo con el contenido fusionado en formato de bloques de Gutenberg usando comentarios HTML de bloques.'],
            ['role' => 'system', 'content' => $sistem_prompt],
            ['role' => 'user', 'content' => $prompt]
        ],
        'temperature' => 0.7
    ];
    $tiempo_preparacion = microtime(true) - $tiempo_inicio_preparacion;
    registrar_tiempo_ejecucion(
        'generar_contenido_fusionado - Preparación prompt',
        $tiempo_preparacion,
        'Título: ' . mb_substr($titulo_principal, 0, 50) . ' | Artículos: ' . count($titulos_combinados) . ' | Imágenes: ' . count($imagenes_disponibles)
    );

    // Medir tiempo de llamada a API
    $tiempo_inicio_api = microtime(true);
    $response = wp_remote_post('https://api.openai.com/v1/chat/completions', array(
        'headers' => ['Authorization' => 'Bearer ' . $api_key, 'Content-Type' => 'application/json'],
        'body'    => json_encode($body),
        'timeout' => 90 // Mayor timeout para generación de contenido
    ));
    $tiempo_api = microtime(true) - $tiempo_inicio_api;
    registrar_tiempo_ejecucion(
        'generar_contenido_fusionado - API OpenAI Chat Completions',
        $tiempo_api,
        'Título: ' . mb_substr($titulo_principal, 0, 50)
    );

    if (is_wp_error($response)) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            ticn_ia_log('Error al generar contenido fusionado: ' . $response->get_error_message());
        }
        return false;
    }
    
    $raw = json_decode(wp_remote_retrieve_body($response), true);
    
    // Registrar consumo de tokens (Contenido Fusionado)
    if (isset($raw['usage']['total_tokens'])) {
        if (!registrar_consumo_tokens($raw['usage']['total_tokens'])) {
            return ['success' => false, 'error' => 'Se ha alcanzado el límite diario de tokens de OpenAI.'];
        }
    }
    
    // Manejo de errores básicos de respuesta
    if (!isset($raw['choices'][0]['message']['content'])) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            ticn_ia_log('Error: Respuesta inválida al generar contenido fusionado');
        }
        return false;
    }
    
    $contenido_generado = $raw['choices'][0]['message']['content'];
    
    // Medir tiempo de limpieza y validación
    $tiempo_inicio_validacion = microtime(true);
    // Limpiar y validar el contenido generado
    $contenido_generado = trim($contenido_generado);
    
    // Eliminar marcadores de código markdown (```html al inicio y ``` al final)
    $contenido_generado = preg_replace('/^```html\s*/i', '', $contenido_generado);
    $contenido_generado = preg_replace('/^```\s*/i', '', $contenido_generado);
    $contenido_generado = preg_replace('/\s*```\s*$/i', '', $contenido_generado);
    $contenido_generado = trim($contenido_generado);
    
    // Si el contenido está vacío o es muy corto, retornar false
    if (empty($contenido_generado) || strlen($contenido_generado) < 100) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            ticn_ia_log('Error: Contenido fusionado generado demasiado corto o vacío');
        }
        return false;
    }
    $tiempo_validacion = microtime(true) - $tiempo_inicio_validacion;
    registrar_tiempo_ejecucion(
        'generar_contenido_fusionado - Limpieza y validación',
        $tiempo_validacion,
        'Longitud contenido: ' . strlen($contenido_generado) . ' caracteres'
    );
    
    return $contenido_generado;
}

/**
 * Función auxiliar para extraer el título del primer h1 en el contenido HTML
 * 
 * @param string $contenido_html Contenido HTML con etiquetas h1
 * @return string|false Título extraído del h1 o false si no se encuentra
 */
function extraer_titulo_h1($contenido_html) {
    // Buscar el primer h1 en el contenido
    if (preg_match('/<h1[^>]*>(.*?)<\/h1>/is', $contenido_html, $matches)) {
        $titulo = $matches[1];
        // Limpiar el título de etiquetas HTML internas y espacios
        $titulo = wp_strip_all_tags($titulo);
        $titulo = trim($titulo);
        
        // Si el título no está vacío, retornarlo
        if (!empty($titulo)) {
            return $titulo;
        }
    }
    
    return false;
}

/**
 * Función auxiliar para limpiar el contenido generado por IA
 * Elimina el h1 y las fechas de actualización
 * 
 * @param string $contenido_html Contenido HTML generado por IA
 * @return string Contenido limpio sin h1 ni fechas
 */
function limpiar_contenido_ia($contenido_html) {
    // Eliminar el primer h1 del contenido (ya que se usa para el título del post)
    // Incluir también los comentarios de bloque de Gutenberg que lo envuelven
    $contenido_html = preg_replace('/<!--\s*wp:heading\s*\{[^}]*"level":\s*1[^}]*\}\s*-->.*?<!--\s*\/wp:heading\s*-->/is', '', $contenido_html, 1);
    // También eliminar h1 sin comentarios de bloque (por si acaso)
    $contenido_html = preg_replace('/<h1[^>]*>.*?<\/h1>/is', '', $contenido_html, 1);
    
    // Eliminar líneas que contengan "Última actualización" o variaciones
    $patrones_fecha = array(
        '/<!--\s*wp:paragraph\s*-->.*?[Úu]ltima\s+actualizaci[oó]n[^<]*<!--\s*\/wp:paragraph\s*-->/is',
        '/<!--\s*wp:paragraph\s*-->.*?[Aa]ctualizado\s+[^<]*<!--\s*\/wp:paragraph\s*-->/is',
        '/<!--\s*wp:paragraph\s*-->.*?[Ff]echa\s+de\s+actualizaci[oó]n[^<]*<!--\s*\/wp:paragraph\s*-->/is',
        '/<p[^>]*>.*?[Úu]ltima\s+actualizaci[oó]n[^<]*<\/p>/is',
        '/<p[^>]*>.*?[Aa]ctualizado\s+[^<]*<\/p>/is',
        '/<p[^>]*>.*?[Ff]echa\s+de\s+actualizaci[oó]n[^<]*<\/p>/is',
        '/<div[^>]*>.*?[Úu]ltima\s+actualizaci[oó]n[^<]*<\/div>/is',
        '/<span[^>]*>.*?[Úu]ltima\s+actualizaci[oó]n[^<]*<\/span>/is',
        // También buscar sin etiquetas HTML (texto plano)
        '/.*?[Úu]ltima\s+actualizaci[oó]n[^\n]*\n?/i',
        '/.*?[Aa]ctualizado\s+[^\n]*\n?/i',
    );
    
    foreach ($patrones_fecha as $patron) {
        $contenido_html = preg_replace($patron, '', $contenido_html);
    }
    
    // Limpiar espacios múltiples y saltos de línea excesivos
    $contenido_html = preg_replace('/\n{3,}/', "\n\n", $contenido_html);
    
    // Eliminar espacios en blanco y saltos de línea al inicio
    $contenido_html = preg_replace('/^[\s\n\r]+/', '', $contenido_html);
    
    // Asegurar que el contenido comience con un comentario de bloque válido de Gutenberg
    // Si no comienza con un comentario de bloque, buscar el primer bloque válido
    if (!preg_match('/^<!--\s*wp:/', $contenido_html)) {
        // Buscar el primer comentario de bloque válido
        if (preg_match('/(<!--\s*wp:[^>]+-->.*?<!--\s*\/wp:[^>]+-->)/s', $contenido_html, $matches)) {
            // Encontrar la posición del primer bloque válido
            $posicion = strpos($contenido_html, $matches[1]);
            if ($posicion > 0) {
                // Eliminar todo lo que esté antes del primer bloque válido
                $contenido_html = substr($contenido_html, $posicion);
            }
        }
    }
    
    // Limpiar espacios finales
    $contenido_html = trim($contenido_html);
    
    return $contenido_html;
}

/**
 * Función auxiliar para extraer todas las imágenes del contenido HTML
 * 
 * @param string $contenido_html Contenido HTML del post
 * @return array Array de imágenes con información (url, alt, title, caption, attachment_id)
 */
function extraer_imagenes_del_contenido($contenido_html) {
    $imagenes = array();
    
    if (empty($contenido_html)) {
        return $imagenes;
    }
    
    // Extraer imágenes de bloques de Gutenberg wp:image
    $pattern_gutenberg = '/<!--\s*wp:image[^>]*-->.*?<!--\s*\/wp:image\s*-->/is';
    preg_match_all($pattern_gutenberg, $contenido_html, $gutenberg_matches);
    
    foreach ($gutenberg_matches[0] as $block) {
        // Extraer img tag dentro del bloque
        if (preg_match('/<img[^>]+>/i', $block, $img_match)) {
            $img_tag = $img_match[0];
            
            // Extraer src
            preg_match('/src=["\']([^"\']+)["\']/i', $img_tag, $src_match);
            $src = isset($src_match[1]) ? $src_match[1] : '';
            
            // Extraer alt
            preg_match('/alt=["\']([^"\']*)["\']/i', $img_tag, $alt_match);
            $alt = isset($alt_match[1]) ? $alt_match[1] : '';
            
            // Extraer title
            preg_match('/title=["\']([^"\']*)["\']/i', $img_tag, $title_match);
            $title = isset($title_match[1]) ? $title_match[1] : '';
            
            // Extraer caption del figure
            preg_match('/<figcaption[^>]*>(.*?)<\/figcaption>/is', $block, $caption_match);
            $caption = isset($caption_match[1]) ? wp_strip_all_tags($caption_match[1]) : '';
            
            if (!empty($src)) {
                // Convertir URL relativa a absoluta si es necesario
                if (strpos($src, 'http') !== 0) {
                    $src = site_url($src);
                }
                
                // Obtener attachment_id si la imagen está en la biblioteca de WordPress
                $attachment_id = attachment_url_to_postid($src);
                
                // Evitar duplicados
                $is_duplicate = false;
                foreach ($imagenes as $existing) {
                    if ($existing['url'] === $src) {
                        $is_duplicate = true;
                        break;
                    }
                }
                
                if (!$is_duplicate) {
                    $imagenes[] = array(
                        'url' => $src,
                        'alt' => $alt,
                        'title' => $title,
                        'caption' => $caption,
                        'attachment_id' => $attachment_id ? $attachment_id : null
                    );
                }
            }
        }
    }
    
    // Extraer imágenes de etiquetas <img> simples (no en bloques de Gutenberg)
    preg_match_all('/<img[^>]+>/i', $contenido_html, $img_matches);
    
    foreach ($img_matches[0] as $img_tag) {
        // Verificar que no esté dentro de un bloque de Gutenberg ya procesado
        $img_pos = strpos($contenido_html, $img_tag);
        $is_in_gutenberg_block = false;
        
        // Verificar si está dentro de un bloque wp:image
        $before_img = substr($contenido_html, max(0, $img_pos - 500), 500);
        $after_img = substr($contenido_html, $img_pos, 500);
        
        if (strpos($before_img, '<!-- wp:image') !== false || strpos($after_img, '<!-- /wp:image -->') !== false) {
            $is_in_gutenberg_block = true;
        }
        
        if (!$is_in_gutenberg_block) {
            // Extraer src
            preg_match('/src=["\']([^"\']+)["\']/i', $img_tag, $src_match);
            $src = isset($src_match[1]) ? $src_match[1] : '';
            
            // Extraer alt
            preg_match('/alt=["\']([^"\']*)["\']/i', $img_tag, $alt_match);
            $alt = isset($alt_match[1]) ? $alt_match[1] : '';
            
            // Extraer title
            preg_match('/title=["\']([^"\']*)["\']/i', $img_tag, $title_match);
            $title = isset($title_match[1]) ? $title_match[1] : '';
            
            if (!empty($src)) {
                // Convertir URL relativa a absoluta si es necesario
                if (strpos($src, 'http') !== 0) {
                    $src = site_url($src);
                }
                
                // Obtener attachment_id si la imagen está en la biblioteca de WordPress
                $attachment_id = attachment_url_to_postid($src);
                
                // Evitar duplicados
                $is_duplicate = false;
                foreach ($imagenes as $existing) {
                    if ($existing['url'] === $src) {
                        $is_duplicate = true;
                        break;
                    }
                }
                
                if (!$is_duplicate) {
                    $imagenes[] = array(
                        'url' => $src,
                        'alt' => $alt,
                        'title' => $title,
                        'caption' => '',
                        'attachment_id' => $attachment_id ? $attachment_id : null
                    );
                }
            }
        }
    }
    
    return $imagenes;
}

/**
 * Función auxiliar para obtener imagen destacada o por defecto
 * 
 * @param int $post_id ID del post original
 * @param string $titulo Título del post para búsqueda relacionada
 * @return array|null Array con información de imagen o null si no hay imagen
 */
function obtener_imagen_para_contenido($post_id, $titulo = '') {
    // Primero intentar obtener la imagen destacada
    $thumbnail_id = get_post_thumbnail_id($post_id);
    
    if ($thumbnail_id) {
        $thumbnail_url = wp_get_attachment_image_url($thumbnail_id, 'full');
        $thumbnail_alt = get_post_meta($thumbnail_id, '_wp_attachment_image_alt', true);
        
        if ($thumbnail_url) {
            return array(
                'url' => $thumbnail_url,
                'alt' => !empty($thumbnail_alt) ? $thumbnail_alt : $titulo,
                'title' => get_the_title($thumbnail_id),
                'caption' => wp_get_attachment_caption($thumbnail_id),
                'attachment_id' => $thumbnail_id
            );
        }
    }
    
    // Si no hay imagen destacada, buscar imágenes relacionadas por categorías o tags
    $categories = wp_get_post_categories($post_id);
    $tags = wp_get_post_tags($post_id);
    
    if (!empty($categories) || !empty($tags)) {
        $args = array(
            'post_type' => 'attachment',
            'post_mime_type' => 'image',
            'posts_per_page' => 1,
            'post_status' => 'inherit',
            'orderby' => 'rand'
        );
        
        // Buscar por categorías si existen
        if (!empty($categories)) {
            $args['tax_query'] = array(
                array(
                    'taxonomy' => 'category',
                    'field' => 'term_id',
                    'terms' => $categories
                )
            );
        }
        
        $related_images = get_posts($args);
        
        if (!empty($related_images)) {
            $attachment_id = $related_images[0]->ID;
            $image_url = wp_get_attachment_image_url($attachment_id, 'full');
            $image_alt = get_post_meta($attachment_id, '_wp_attachment_image_alt', true);
            
            if ($image_url) {
                return array(
                    'url' => $image_url,
                    'alt' => !empty($image_alt) ? $image_alt : $titulo,
                    'title' => get_the_title($attachment_id),
                    'caption' => wp_get_attachment_caption($attachment_id),
                    'attachment_id' => $attachment_id
                );
            }
        }
    }
    
    // Si no hay ninguna imagen, retornar null
    return null;
}

/**
 * Función auxiliar para buscar una imagen en la web usando API de Pexels
 * 
 * @param string $titulo Título del post para generar keywords de búsqueda
 * @param string $keywords Keywords adicionales para la búsqueda (opcional)
 * @return string|false URL de la imagen encontrada o false si falla
 */
function buscar_imagen_en_web($titulo, $keywords = '') {
    // Extraer keywords del título (eliminar palabras comunes)
    $palabras_comunes = array('el', 'la', 'los', 'las', 'un', 'una', 'de', 'del', 'en', 'por', 'para', 'con', 'sin', 'sobre', 'entre', 'hasta', 'desde', 'durante', 'mediante', 'según', 'como', 'que', 'cual', 'cuales', 'quien', 'quienes', 'donde', 'cuando', 'porque', 'a', 'al', 'y', 'o', 'pero', 'si', 'no', 'es', 'son', 'fue', 'ser', 'estar', 'tener', 'hacer', 'poder', 'deber');
    
    $palabras_titulo = explode(' ', strtolower($titulo));
    $keywords_busqueda = array();
    
    foreach ($palabras_titulo as $palabra) {
        $palabra_limpia = preg_replace('/[^a-záéíóúñü]/', '', $palabra);
        if (!empty($palabra_limpia) && strlen($palabra_limpia) > 3 && !in_array($palabra_limpia, $palabras_comunes)) {
            $keywords_busqueda[] = $palabra_limpia;
        }
    }
    
    // Limitar a 3-5 palabras clave más relevantes
    $keywords_busqueda = array_slice($keywords_busqueda, 0, 5);
    
    // Si no hay keywords del título, usar keywords proporcionadas o título completo
    if (empty($keywords_busqueda)) {
        $keywords_busqueda = !empty($keywords) ? explode(' ', $keywords) : array($titulo);
    }
    
    $query = implode(' ', $keywords_busqueda);
    
    // Intentar con Pexels API primero (requiere API key pero es más confiable)
    // Verificar si hay API key configurada en opciones
    $pexels_api_key = get_field('pexels_api_key', 'option');
    
    if (!empty($pexels_api_key)) {
        $pexels_url = 'https://api.pexels.com/v1/search?query=' . urlencode($query) . '&per_page=1&orientation=landscape';
        
        $response = wp_remote_get($pexels_url, array(
            'timeout' => 15,
            'headers' => array(
                'Authorization' => $pexels_api_key
            )
        ));
        
        if (is_wp_error($response)) {
            ticn_ia_log('[Búsqueda imagen web] Error al buscar imagen en Pexels API - Query: ' . $query . ' | Error: ' . $response->get_error_message());
        } else {
            $body = json_decode(wp_remote_retrieve_body($response), true);
            if (!empty($body['photos'][0]['src']['large'])) {
                return $body['photos'][0]['src']['large'];
            } else {
                ticn_ia_log('[Búsqueda imagen web] Pexels API no encontró imágenes - Query: ' . $query . ' | Respuesta: ' . (isset($body['total_results']) ? 'Total resultados: ' . $body['total_results'] : 'Sin resultados'));
            }
        }
    }
    
    // Si Pexels no está configurado o falla, usar Unsplash Source API (gratuita, sin autenticación)
    // Unsplash Source redirige a una imagen aleatoria basada en keywords
    $unsplash_url = 'https://source.unsplash.com/1600x900/?' . urlencode($query);
    
    // Verificar que la URL es accesible haciendo una petición HEAD
    $response = wp_remote_head($unsplash_url, array(
        'timeout' => 15,
        'redirection' => 5
    ));
    
    if (is_wp_error($response)) {
        ticn_ia_log('[Búsqueda imagen web] Error al buscar imagen en Unsplash Source - Query: ' . $query . ' | URL: ' . $unsplash_url . ' | Error: ' . $response->get_error_message());
    } else {
        $response_code = wp_remote_retrieve_response_code($response);
        // Unsplash Source redirige (302) a la imagen real, así que aceptamos códigos 200 y 302
        if ($response_code === 200 || $response_code === 302) {
            // Obtener la URL final después de la redirección
            $location = wp_remote_retrieve_header($response, 'location');
            if (!empty($location)) {
                return $location;
            }
            return $unsplash_url;
        } else {
            ticn_ia_log('[Búsqueda imagen web] Unsplash Source retornó código de error - Query: ' . $query . ' | URL: ' . $unsplash_url . ' | Código HTTP: ' . $response_code);
        }
    }
    
    // Si todo falla, retornar false
    ticn_ia_log('[Búsqueda imagen web] No se pudo encontrar imagen en la web - Título: ' . $titulo . ' | Query: ' . $query . ' | Se intentó Pexels y Unsplash');
    return false;
}

/**
 * Función auxiliar para descargar y añadir una imagen a WordPress
 * 
 * @param string $url_imagen URL de la imagen a descargar
 * @param string $titulo_post Título del post para usar como nombre y alt
 * @param string $alt_text Texto alternativo personalizado (opcional)
 * @return array|false Array con información de la imagen o false si falla
 */
function descargar_y_añadir_imagen_wordpress($url_imagen, $titulo_post, $alt_text = '') {
    if (empty($url_imagen)) {
        ticn_ia_log('[Descarga imagen web] Error: URL de imagen vacía - Título post: ' . $titulo_post . ' | No se puede descargar imagen sin URL');
        return false;
    }
    
    // Si es una URL de Unsplash Source, necesitamos seguir la redirección para obtener la URL real
    if (strpos($url_imagen, 'source.unsplash.com') !== false) {
        // Hacer una petición GET para seguir la redirección y obtener la URL final
        $response = wp_remote_get($url_imagen, array(
            'timeout' => 15,
            'redirection' => 5
        ));
        
        if (is_wp_error($response)) {
            ticn_ia_log('[Descarga imagen web] Error al obtener redirección de Unsplash - URL: ' . $url_imagen . ' | Error: ' . $response->get_error_message());
        } else {
            // Obtener la URL final después de todas las redirecciones
            $final_url = wp_remote_retrieve_header($response, 'location');
            if (empty($final_url)) {
                // Si no hay header location, usar la URL de la respuesta
                $response_url = wp_remote_retrieve_header($response, 'x-final-url');
                if (!empty($response_url)) {
                    $url_imagen = $response_url;
                } else {
                    // Intentar obtener la URL real desde el body si es necesario
                    // Por ahora, usar la URL original y dejar que download_url maneje la redirección
                    ticn_ia_log('[Descarga imagen web] Advertencia: No se pudo obtener URL final de Unsplash - URL original: ' . $url_imagen . ' | Se intentará descargar directamente');
                }
            } else {
                $url_imagen = $final_url;
            }
        }
    }
    
    // Usar media_sideload_image de WordPress que maneja automáticamente la descarga
    require_once(ABSPATH . 'wp-admin/includes/file.php');
    require_once(ABSPATH . 'wp-admin/includes/media.php');
    require_once(ABSPATH . 'wp-admin/includes/image.php');
    
    // Descargar la imagen (download_url maneja redirecciones automáticamente)
    $tmp = download_url($url_imagen, 30);
    
    if (is_wp_error($tmp)) {
        $error_message = $tmp->get_error_message();
        ticn_ia_log('[Descarga imagen web] Error al descargar imagen desde la web - Título post: ' . $titulo_post . ' | URL: ' . $url_imagen . ' | Error: ' . $error_message);
        return false;
    }
    
    // Obtener la extensión del archivo desde la URL o usar jpg por defecto
    $extension = 'jpg';
    $parsed_url = parse_url($url_imagen);
    if (!empty($parsed_url['path'])) {
        $path_info = pathinfo($parsed_url['path']);
        if (!empty($path_info['extension'])) {
            $extension = strtolower($path_info['extension']);
            // Validar que sea una extensión de imagen válida
            $extensiones_validas = array('jpg', 'jpeg', 'png', 'gif', 'webp');
            if (!in_array($extension, $extensiones_validas)) {
                $extension = 'jpg';
            }
        }
    }
    
    // Preparar el nombre del archivo
    $filename = sanitize_file_name($titulo_post) . '.' . $extension;
    $filename = preg_replace('/[^a-z0-9\-_\.]/i', '-', $filename);
    $filename = preg_replace('/-+/', '-', $filename);
    
    // Obtener el directorio de uploads
    $upload_dir = wp_upload_dir();
    $file_array = array(
        'name' => $filename,
        'tmp_name' => $tmp
    );
    
    // Insertar la imagen como attachment
    $attachment_id = media_handle_sideload($file_array, 0);
    
    // Limpiar archivo temporal si aún existe
    if (file_exists($tmp)) {
        @unlink($tmp);
    }
    
    if (is_wp_error($attachment_id)) {
        $error_message = $attachment_id->get_error_message();
        ticn_ia_log('[Descarga imagen web] Error al añadir imagen descargada a WordPress - Título post: ' . $titulo_post . ' | Archivo: ' . $filename . ' | Error: ' . $error_message);
        return false;
    }
    
    // Establecer texto alternativo
    $alt_final = !empty($alt_text) ? $alt_text : $titulo_post;
    update_post_meta($attachment_id, '_wp_attachment_image_alt', $alt_final);
    
    // Obtener URL de la imagen
    $image_url = wp_get_attachment_image_url($attachment_id, 'full');
    
    if (!$image_url) {
        ticn_ia_log('[Descarga imagen web] Error al obtener URL de imagen añadida - Título post: ' . $titulo_post . ' | Attachment ID: ' . $attachment_id);
        return false;
    }
    
    return array(
        'url' => $image_url,
        'alt' => $alt_final,
        'title' => $titulo_post,
        'caption' => '',
        'attachment_id' => $attachment_id
    );
}

/**
 * Función auxiliar para obtener o buscar una imagen para el contenido
 * Busca imágenes en la web si no hay imágenes en el contenido
 * NO usa la imagen destacada del post
 * 
 * @param int $post_id ID del post original
 * @param string $titulo Título del post para búsqueda
 * @return array|null Array con información de imagen o null si no se encuentra
 */
function obtener_o_buscar_imagen_para_contenido($post_id, $titulo) {
    // NO usar la imagen destacada - buscar en la web directamente
    
    // Buscar imagen en la web basada en el título
    $url_imagen = buscar_imagen_en_web($titulo);
    
    if ($url_imagen) {
        // Descargar y añadir la imagen a WordPress
        $imagen_info = descargar_y_añadir_imagen_wordpress($url_imagen, $titulo);
        
        if ($imagen_info) {
            ticn_ia_log('[Descarga imagen web] Imagen descargada y añadida exitosamente - Título post: ' . $titulo . ' | Attachment ID: ' . $imagen_info['attachment_id'] . ' | URL origen: ' . $url_imagen);
            return $imagen_info;
        } else {
            ticn_ia_log('[Descarga imagen web] Error al descargar/añadir imagen encontrada - Título post: ' . $titulo . ' | URL encontrada: ' . $url_imagen);
        }
    }
    
    // Si falla la búsqueda, retornar null
    return null;
}

/**
 * Función auxiliar para insertar imágenes en el contenido generado
 * 
 * @param string $contenido_html Contenido HTML generado
 * @param array $imagenes Array de imágenes disponibles
 * @param string $titulo_post Título del post para usar como alt si es necesario
 * @return string Contenido HTML con imágenes insertadas
 */
function insertar_imagenes_en_contenido($contenido_html, $imagenes, $titulo_post = '') {
    // Verificar si el contenido ya tiene imágenes
    $tiene_imagenes = preg_match('/<img[^>]+>/i', $contenido_html) || 
                      preg_match('/<!--\s*wp:image/i', $contenido_html);
    
    // Si ya tiene imágenes, retornar el contenido sin modificar
    if ($tiene_imagenes) {
        return $contenido_html;
    }
    
    // Si no hay imágenes disponibles, intentar obtener una imagen por defecto
    if (empty($imagenes)) {
        return $contenido_html; // No hay imágenes para insertar
    }
    
    // Usar la primera imagen disponible
    $imagen = $imagenes[0];
    $url = $imagen['url'];
    $alt = !empty($imagen['alt']) ? $imagen['alt'] : $titulo_post;
    $caption = !empty($imagen['caption']) ? $imagen['caption'] : '';
    
    // Crear el bloque de imagen en formato Gutenberg
    $bloque_imagen = "\n\n<!-- wp:image -->\n";
    $bloque_imagen .= '<figure class="wp-block-image">';
    $bloque_imagen .= '<img src="' . esc_url($url) . '" alt="' . esc_attr($alt) . '" />';
    
    if (!empty($caption)) {
        $bloque_imagen .= '<figcaption>' . esc_html($caption) . '</figcaption>';
    }
    
    $bloque_imagen .= '</figure>';
    $bloque_imagen .= "\n<!-- /wp:image -->\n\n";
    
    // Buscar el mejor lugar para insertar la imagen (después del primer párrafo o primera sección)
    // Intentar insertar después del primer bloque de párrafo
    $pattern_parrafo = '/(<!--\s*wp:paragraph\s*-->.*?<!--\s*\/wp:paragraph\s*-->)/is';
    
    if (preg_match($pattern_parrafo, $contenido_html, $matches, PREG_OFFSET_CAPTURE)) {
        $posicion = $matches[0][1] + strlen($matches[0][0]);
        $contenido_html = substr_replace($contenido_html, $bloque_imagen, $posicion, 0);
    } else {
        // Si no hay párrafos, intentar después del primer heading
        $pattern_heading = '/(<!--\s*wp:heading[^>]*-->.*?<!--\s*\/wp:heading\s*-->)/is';
        
        if (preg_match($pattern_heading, $contenido_html, $matches, PREG_OFFSET_CAPTURE)) {
            $posicion = $matches[0][1] + strlen($matches[0][0]);
            $contenido_html = substr_replace($contenido_html, $bloque_imagen, $posicion, 0);
        } else {
            // Si no hay párrafos ni headings, insertar al inicio después del primer bloque válido
            if (preg_match('/^(<!--\s*wp:[^>]+-->.*?<!--\s*\/wp:[^>]+-->)/is', $contenido_html, $matches)) {
                $posicion = strlen($matches[0]);
                $contenido_html = substr_replace($contenido_html, $bloque_imagen, $posicion, 0);
            } else {
                // Último recurso: agregar al inicio
                $contenido_html = $bloque_imagen . $contenido_html;
            }
        }
    }
    
    return $contenido_html;
}

/**
 * Función auxiliar para reemplazar placeholders de URLs de imágenes en el contenido generado
 * 
 * @param string $contenido_html Contenido HTML generado por IA
 * @param array $imagenes_disponibles Array de imágenes con información (url, alt, etc.)
 * @return string Contenido HTML con URLs reales reemplazadas
 */
function reemplazar_urls_imagenes_en_contenido($contenido_html, $imagenes_disponibles) {
    if (empty($imagenes_disponibles) || !is_array($imagenes_disponibles)) {
        return $contenido_html;
    }
    
    // Si no hay imágenes disponibles, no hacer nada
    if (empty($imagenes_disponibles[0]['url'])) {
        return $contenido_html;
    }
    
    // Buscar todas las etiquetas img en el contenido
    $pattern_img = '/<img([^>]+)>/i';
    preg_match_all($pattern_img, $contenido_html, $img_matches, PREG_OFFSET_CAPTURE);
    
    if (empty($img_matches[0])) {
        return $contenido_html;
    }
    
    $indice_imagen = 0;
    $offset_ajuste = 0;
    
    foreach ($img_matches[0] as $match) {
        $img_tag_completo = $match[0];
        $img_attrs = $img_matches[1][$indice_imagen][0];
        $posicion = $match[1] + $offset_ajuste;
        
        // Extraer el src actual
        preg_match('/src=["\']([^"\']+)["\']/i', $img_tag_completo, $src_match);
        $src_actual = isset($src_match[1]) ? $src_match[1] : '';
        
        // Verificar si el src es un placeholder o no es una URL válida
        $es_placeholder = false;
        $patrones_placeholder = array(
            '/^URL_DE_LA_IMAGEN$/i',
            '/^URL$/i',
            '/^\[URL\]$/i',
            '/^\{URL\}$/i',
            '/^URL\d+$/i',
            '/^placeholder/i',
            '/^#/i'
        );
        
        foreach ($patrones_placeholder as $patron) {
            if (preg_match($patron, $src_actual)) {
                $es_placeholder = true;
                break;
            }
        }
        
        // También verificar si no es una URL válida (no comienza con http o /)
        if (!$es_placeholder && !empty($src_actual)) {
            if (!preg_match('/^(https?:\/\/|\/)/i', $src_actual)) {
                $es_placeholder = true;
            }
        }
        
        // Si es un placeholder o está vacío, reemplazar con URL real
        if ($es_placeholder || empty($src_actual)) {
            // Obtener la imagen disponible (usar la siguiente disponible o la primera si se agotaron)
            if ($indice_imagen < count($imagenes_disponibles)) {
                $imagen_a_usar = $imagenes_disponibles[$indice_imagen];
            } else {
                $imagen_a_usar = $imagenes_disponibles[0]; // Usar la primera si se agotaron
            }
            
            $url_real = $imagen_a_usar['url'];
            
            // Reemplazar el src en el tag img
            $nuevo_img_tag = preg_replace(
                '/src=["\'][^"\']*["\']/i',
                'src="' . esc_attr($url_real) . '"',
                $img_tag_completo
            );
            
            // Si no tenía src, agregarlo
            if (!preg_match('/src=/i', $nuevo_img_tag)) {
                $nuevo_img_tag = str_replace('<img', '<img src="' . esc_attr($url_real) . '"', $nuevo_img_tag);
            }
            
            // Reemplazar en el contenido
            $contenido_html = substr_replace($contenido_html, $nuevo_img_tag, $posicion, strlen($img_tag_completo));
            
            // Ajustar offset para las siguientes búsquedas
            $offset_ajuste += strlen($nuevo_img_tag) - strlen($img_tag_completo);
            
            $indice_imagen++;
        }
    }
    
    return $contenido_html;
}

/**
 * Endpoint para desechar una propuesta de auditoría
 * Elimina permanentemente el post de auditoría
 * 
 * Parámetros:
 *   - id: int (ID del post de auditoría a eliminar)
 */
function custom_desechar_propuesta_endpoint($request) {
    $post_id = intval($request->get_param('id'));
    
    if (!$post_id) {
        return new WP_Error(
            'invalid_id',
            'ID de propuesta no válido',
            array('status' => 400)
        );
    }
    
    // Verificar permisos
    if (!current_user_can('delete_post', $post_id)) {
        return new WP_Error(
            'insufficient_permissions',
            'No tiene permisos para eliminar esta propuesta',
            array('status' => 403)
        );
    }
    
    switch_to_blog(get_main_site_id());
    
    // Verificar que el post existe y es del tipo correcto
    $post = get_post($post_id);
    
    if (!$post) {
        restore_current_blog();
        return new WP_Error(
            'post_not_found',
            'Propuesta no encontrada',
            array('status' => 404)
        );
    }
    
    /**
     * Limpiar el estado de auditoría de todos los posts relacionados
     * Aplica tanto para propuestas de tipo Reescritura como de Fusión.
     */
    $relacionados_ids = array();

    if (function_exists('get_field')) {
        // Post relacionado único (Reescritura)
        $publicacion_relacionada = get_field('publicacion_relacionada', $post_id);

        if (!empty($publicacion_relacionada)) {
            if (is_array($publicacion_relacionada)) {
                $relacionados_ids = array_merge($relacionados_ids, $publicacion_relacionada);
            } else {
                $relacionados_ids[] = $publicacion_relacionada;
            }
        }

        // Posts relacionados múltiples (Fusión)
        $publicaciones_relacionadas = get_field('publicaciones_relacionadas', $post_id);

        if (!empty($publicaciones_relacionadas)) {
            if (!is_array($publicaciones_relacionadas)) {
                $publicaciones_relacionadas = array($publicaciones_relacionadas);
            }
            $relacionados_ids = array_merge($relacionados_ids, $publicaciones_relacionadas);
        }
    }

    // Normalizar IDs a enteros únicos y válidos
    $relacionados_ids = array_values(array_unique(array_filter(array_map('intval', $relacionados_ids), function ($id) {
        return $id > 0;
    })));

    // Limpiar la taxonomía estado-de-auditoria de todos los posts relacionados
    if (!empty($relacionados_ids)) {
        foreach ($relacionados_ids as $post_rel_id) {
            wp_set_post_terms($post_rel_id, array(), 'estado-de-auditoria', false);
        }
    }
    
    if ($post->post_type !== 'auditoria-de-articul') {
        restore_current_blog();
        return new WP_Error(
            'invalid_post_type',
            'El post especificado no es una propuesta de auditoría',
            array('status' => 400)
        );
    }
    
    // [ticn-ia] A la papelera (antes: borrado definitivo)
    $deleted = ticn_ia_borrar_post($post_id, 'propuesta_auditoria');
    
    restore_current_blog();
    
    if (!$deleted) {
        return new WP_Error(
            'delete_failed',
            'Error al eliminar la propuesta',
            array('status' => 500)
        );
    }
    
    return array(
        'success' => true,
        'message' => 'Propuesta desechada exitosamente',
        'post_id' => $post_id
    );
}

/**
 * Endpoint para aprobar una auditoría de tipo fusión
 * 
 * Parámetros (JSON POST body):
 *  - auditoria_id: int (ID del post de auditoría, tipo 'auditoria-de-articul')
 *  - post_ids: array<int> (IDs de posts originales que SÍ participarán en la fusión)
 */
function custom_aprobar_auditoria_fusion_endpoint($request) {
    $auditoria_id = intval($request->get_param('auditoria_id'));
    $post_ids     = $request->get_param('post_ids');
    $publicar_fecha_actual = $request->get_param('publicar_fecha_actual');
    
    if (!$auditoria_id) {
        return new WP_Error(
            'invalid_auditoria_id',
            'ID de auditoría no válido',
            array('status' => 400)
        );
    }
    
    if (!is_array($post_ids) || empty($post_ids)) {
        return new WP_Error(
            'invalid_post_ids',
            'Debe proporcionar un array de IDs de posts relacionados',
            array('status' => 400)
        );
    }
    
    // Normalizar y sanear los IDs recibidos
    $post_ids = array_values(array_unique(array_filter(array_map('intval', (array) $post_ids), function ($id) {
        return $id > 0;
    })));
    
    if (empty($post_ids)) {
        return new WP_Error(
            'invalid_post_ids',
            'Los IDs de posts relacionados proporcionados no son válidos',
            array('status' => 400)
        );
    }
    
    if (!function_exists('aa_ejecutar_aprobacion_auditoria')) {
        return new WP_Error(
            'auditoria_function_unavailable',
            'La funcionalidad de aprobación de auditorías no está disponible en este sitio',
            array('status' => 500)
        );
    }
    
    // Ejecutar la lógica de aprobación solo para tipo "Fusion"
    $resultado = aa_ejecutar_aprobacion_auditoria($auditoria_id, array(
        'solo_fusion'     => true,
        'fusion_post_ids' => $post_ids,
        'publicar_fecha_actual' => $publicar_fecha_actual,
    ));
    
    if (is_wp_error($resultado)) {
        return $resultado;
    }

    /**
     * Añadir información de la URL del post fusionado final al resultado
     */
    $post_final_id  = 0;
    $post_final_url = null;

    if (!empty($resultado['post_mantenido_id'])) {
        $post_final_id = intval($resultado['post_mantenido_id']);
    } elseif (!empty($resultado['post_original_id'])) {
        $post_final_id = intval($resultado['post_original_id']);
    }

    if ($post_final_id > 0) {
        // Intentar obtener la URL del post en el sitio principal (multisite-safe)
        if (function_exists('get_main_site_id') && function_exists('switch_to_blog') && function_exists('restore_current_blog')) {
            $current_blog_id = get_current_blog_id();
            $main_blog_id    = get_main_site_id();

            if ($current_blog_id !== $main_blog_id) {
                switch_to_blog($main_blog_id);
                $post_final_url = get_permalink($post_final_id);
                restore_current_blog();
            } else {
                $post_final_url = get_permalink($post_final_id);
            }
        } else {
            // Entorno sin multisite
            $post_final_url = get_permalink($post_final_id);
        }
    }

    $resultado['post_final_id']  = $post_final_id;
    $resultado['post_final_url'] = $post_final_url;
    
    return $resultado;
}

/**
 * Función auxiliar para obtener todos los términos disponibles de taxonomías y opciones ACF
 * Retorna un array con todos los términos que la IA puede asignar
 * 
 * @return array Array con términos de taxonomías y opciones ACF
 */
function obtener_taxonomias_y_opciones_acf_disponibles() {
    $datos = array();
    
    // Obtener términos de taxonomía tecnologia
    $tecnologias = get_terms(array(
        'taxonomy'   => 'tecnologia',
        'hide_empty' => false,
        'orderby'    => 'name',
        'order'      => 'ASC',
    ));
    
    if (!is_wp_error($tecnologias) && !empty($tecnologias)) {
        $datos['tecnologia'] = array();
        foreach ($tecnologias as $term) {
            $datos['tecnologia'][] = array(
                'id'   => $term->term_id,
                'slug' => $term->slug,
                'name' => $term->name
            );
        }
    }
    
    // Obtener términos de taxonomía nivel-de-complejidad
    $niveles = get_terms(array(
        'taxonomy'   => 'nivel-de-complejidad',
        'hide_empty' => false,
        'orderby'    => 'name',
        'order'      => 'ASC',
    ));
    
    if (!is_wp_error($niveles) && !empty($niveles)) {
        $datos['nivel-de-complejidad'] = array();
        foreach ($niveles as $term) {
            $datos['nivel-de-complejidad'][] = array(
                'id'   => $term->term_id,
                'slug' => $term->slug,
                'name' => $term->name
            );
        }
    }
    
    // Obtener términos de taxonomía eje-estrategico
    $ejes = get_terms(array(
        'taxonomy'   => 'eje-estrategico',
        'hide_empty' => false,
        'orderby'    => 'name',
        'order'      => 'ASC',
    ));
    
    if (!is_wp_error($ejes) && !empty($ejes)) {
        $datos['eje-estrategico'] = array();
        foreach ($ejes as $term) {
            $datos['eje-estrategico'][] = array(
                'id'   => $term->term_id,
                'slug' => $term->slug,
                'name' => $term->name
            );
        }
    }
    
    // Obtener términos de taxonomía tiempo-estimado-de-consumo
    $tiempos = get_terms(array(
        'taxonomy'   => 'tiempo-estimado-de-consumo',
        'hide_empty' => false,
        'orderby'    => 'name',
        'order'      => 'ASC',
    ));
    
    if (!is_wp_error($tiempos) && !empty($tiempos)) {
        $datos['tiempo-estimado-de-consumo'] = array();
        foreach ($tiempos as $term) {
            $datos['tiempo-estimado-de-consumo'][] = array(
                'id'   => $term->term_id,
                'slug' => $term->slug,
                'name' => $term->name
            );
        }
    }
    
    // Obtener opciones del campo ACF segmentacion_de_usuarios
    $field_segmentacion = acf_get_field('segmentacion_de_usuarios');
    if (!$field_segmentacion) {
        $field_segmentacion = acf_get_field('field_68cb440459877');
    }
    if ($field_segmentacion && isset($field_segmentacion['choices'])) {
        $datos['segmentacion_de_usuarios'] = array();
        foreach ($field_segmentacion['choices'] as $value => $label) {
            $datos['segmentacion_de_usuarios'][] = array(
                'value' => $value,
                'label' => $label
            );
        }
    }
    
    // Obtener opciones del campo ACF intencion_de_usuario
    $field_intencion = acf_get_field('intencion_de_usuario');
    if (!$field_intencion) {
        $field_intencion = acf_get_field('field_68cc6201597f9');
    }
    if ($field_intencion && isset($field_intencion['choices'])) {
        $datos['intencion_de_usuario'] = array();
        foreach ($field_intencion['choices'] as $value => $label) {
            $datos['intencion_de_usuario'][] = array(
                'value' => $value,
                'label' => $label
            );
        }
    }
    
    return $datos;
}

/**
 * Función para analizar contenido y obtener sugerencias de taxonomías y campos ACF mediante GPT
 * 
 * @param string $titulo Título del contenido generado
 * @param string $contenido Contenido HTML generado
 * @param string $api_key API key de OpenAI
 * @return array|false Array con sugerencias o false si falla
 */
function analizar_contenido_para_taxonomias($titulo, $contenido, $api_key, $category_taxonomy = '') {
    // Medir tiempo de obtención de taxonomías disponibles
    $tiempo_inicio_obtencion = microtime(true);
    // Obtener términos y opciones disponibles
    $datos_disponibles = obtener_taxonomias_y_opciones_acf_disponibles();
    $tiempo_obtencion = microtime(true) - $tiempo_inicio_obtencion;
    registrar_tiempo_ejecucion(
        'analizar_contenido_para_taxonomias - Obtención taxonomías disponibles',
        $tiempo_obtencion,
        'Título: ' . mb_substr($titulo, 0, 50)
    );
    
    if (empty($datos_disponibles)) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            ticn_ia_log('No hay taxonomías u opciones ACF disponibles para asignar');
        }
        return false;
    }
    
    // Medir tiempo de preparación del prompt
    $tiempo_inicio_preparacion = microtime(true);
    // Preparar el contenido para análisis (limitar a 10,000 caracteres)
    $contenido_limpio = wp_strip_all_tags($contenido);
    $contenido_limpio = preg_replace('/\s+/', ' ', $contenido_limpio);
    $contenido_analisis = mb_substr($contenido_limpio, 0, 10000);
    
    // Construir listas de opciones disponibles para el prompt
    $tecnologias_lista = '';
    if (!empty($datos_disponibles['tecnologia'])) {
        $tecnologias_lista = implode(', ', array_column($datos_disponibles['tecnologia'], 'name'));
    }
    
    $niveles_lista = '';
    if (!empty($datos_disponibles['nivel-de-complejidad'])) {
        $niveles_lista = implode(', ', array_column($datos_disponibles['nivel-de-complejidad'], 'name'));
    }
    
    $ejes_lista = '';
    if (!empty($datos_disponibles['eje-estrategico'])) {
        $ejes_lista = implode(', ', array_column($datos_disponibles['eje-estrategico'], 'name'));
    }
    
    $tiempos_lista = '';
    if (!empty($datos_disponibles['tiempo-estimado-de-consumo'])) {
        $tiempos_lista = implode(', ', array_column($datos_disponibles['tiempo-estimado-de-consumo'], 'name'));
    }
    
    $segmentacion_lista = '';
    if (!empty($datos_disponibles['segmentacion_de_usuarios'])) {
        $segmentacion_lista = implode(', ', array_column($datos_disponibles['segmentacion_de_usuarios'], 'label'));
    }
    
    $intencion_lista = '';
    if (!empty($datos_disponibles['intencion_de_usuario'])) {
        $intencion_lista = implode(', ', array_column($datos_disponibles['intencion_de_usuario'], 'label'));
    }

    // Obtener términos de la taxonomía de categoría específica del CPT (opcional)
    $categoria_opcion_prompt = '';
    $categoria_json_field    = '';
    if (!empty($category_taxonomy) && taxonomy_exists($category_taxonomy)) {
        $cat_terms = get_terms(array(
            'taxonomy'   => $category_taxonomy,
            'hide_empty' => false,
            'orderby'    => 'name',
            'order'      => 'ASC',
        ));
        if (!is_wp_error($cat_terms) && !empty($cat_terms)) {
            $datos_disponibles[$category_taxonomy] = array();
            foreach ($cat_terms as $ct) {
                $datos_disponibles[$category_taxonomy][] = array(
                    'id'   => $ct->term_id,
                    'slug' => $ct->slug,
                    'name' => $ct->name,
                );
            }
            $cat_lista = implode(', ', wp_list_pluck($cat_terms, 'name'));
            $categoria_opcion_prompt = "\n\n7. CATEGORÍA (selecciona 1-2 que mejor clasifiquen este contenido):\n{$cat_lista}";
            $categoria_json_field    = "    \"categoria\": [\"nombre\"],\n";
        }
    }

    // Crear el prompt para GPT
    $prompt = <<<PROMPT
Analiza el siguiente contenido y sugiere qué taxonomías y campos de usuario asignar basándote en el tema, enfoque y público objetivo del artículo.

TÍTULO: $titulo

CONTENIDO:
$contenido_analisis

OPCIONES DISPONIBLES:

1. TECNOLOGÍA (selecciona 1-3 más relevantes):
$tecnologias_lista

2. NIVEL DE COMPLEJIDAD (selecciona 1-2 más adecuados):
$niveles_lista

3. EJE ESTRATÉGICO (selecciona 1-2 más relevantes):
$ejes_lista

4. TIEMPO ESTIMADO DE CONSUMO (selecciona 1-2 más adecuados según la longitud y complejidad del contenido):
$tiempos_lista

5. SEGMENTACIÓN DE USUARIOS (selecciona hasta 3 perfiles a los que más les interesaría este contenido):
$segmentacion_lista

6. INTENCIÓN DE USUARIO (selecciona hasta 3 intenciones que este contenido satisface):
$intencion_lista$categoria_opcion_prompt

INSTRUCCIONES:
- Analiza el contenido cuidadosamente
- Selecciona SOLO las opciones que realmente apliquen
- Para tecnología: identifica las tecnologías específicas mencionadas o relacionadas
- Para nivel de complejidad: evalúa si es contenido básico, intermedio o avanzado
- Para eje estratégico: identifica el objetivo estratégico del contenido
- Para tiempo estimado de consumo: evalúa cuánto tiempo tomaría leer/consumir este contenido según su longitud y complejidad
- Para segmentación: piensa en qué tipo de empresa o profesional se beneficiaría más
- Para intención: identifica qué busca lograr el usuario que lea este contenido
- Para categoría (si aplica): selecciona la que mejor describa el tema principal del contenido

FORMATO DE RESPUESTA (JSON estricto):
{
$categoria_json_field    "tecnologia": ["nombre1", "nombre2"],
    "nivel_de_complejidad": ["nombre1"],
    "eje_estrategico": ["nombre1"],
    "tiempo_estimado_de_consumo": ["nombre1"],
    "segmentacion_de_usuarios": ["opcion1", "opcion2"],
    "intencion_de_usuario": ["opcion1", "opcion2"]
}

IMPORTANTE:
- Responde SOLO con JSON válido
- Usa EXACTAMENTE los nombres tal como aparecen en las listas (respeta mayúsculas, acentos, caracteres especiales)
- NO inventes opciones que no estén en las listas
- Si no hay ninguna opción adecuada para algún campo, usa un array vacío []
PROMPT;

    $body = array(
        'model' => ticn_ia_modelo_chat(),
        'messages' => array(
            array('role' => 'system', 'content' => 'Eres un sistema experto en clasificación de contenido. Respondes solo con JSON válido.'),
            array('role' => 'user', 'content' => $prompt)
        ),
        'temperature' => 0.3 // Baja temperatura para respuestas más consistentes
    );
    $tiempo_preparacion = microtime(true) - $tiempo_inicio_preparacion;
    registrar_tiempo_ejecucion(
        'analizar_contenido_para_taxonomias - Preparación prompt',
        $tiempo_preparacion,
        'Título: ' . mb_substr($titulo, 0, 50)
    );
    
    // Medir tiempo de llamada a API
    $tiempo_inicio_api = microtime(true);
    $response = wp_remote_post('https://api.openai.com/v1/chat/completions', array(
        'headers' => array(
            'Authorization' => 'Bearer ' . $api_key,
            'Content-Type' => 'application/json'
        ),
        'body'    => json_encode($body),
        'timeout' => 60
    ));
    $tiempo_api = microtime(true) - $tiempo_inicio_api;
    registrar_tiempo_ejecucion(
        'analizar_contenido_para_taxonomias - API OpenAI Chat Completions',
        $tiempo_api,
        'Título: ' . mb_substr($titulo, 0, 50)
    );
    
    if (is_wp_error($response)) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            ticn_ia_log('Error al analizar contenido para taxonomías: ' . $response->get_error_message());
        }
        return false;
    }
    
    // Medir tiempo de procesamiento de respuesta
    $tiempo_inicio_procesamiento = microtime(true);
    $raw = json_decode(wp_remote_retrieve_body($response), true);
    
    // Registrar consumo de tokens (Taxonomías)
    if (isset($raw['usage']['total_tokens'])) {
        if (!registrar_consumo_tokens($raw['usage']['total_tokens'])) {
            return ['success' => false, 'error' => 'Se ha alcanzado el límite diario de tokens de OpenAI.'];
        }
    }
    
    if (!isset($raw['choices'][0]['message']['content'])) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            ticn_ia_log('Error: Respuesta inválida al analizar contenido para taxonomías');
        }
        return false;
    }
    
    $contenido_respuesta = trim($raw['choices'][0]['message']['content']);
    
    // Limpiar posibles marcadores de código markdown
    $contenido_respuesta = preg_replace('/^```json\s*/i', '', $contenido_respuesta);
    $contenido_respuesta = preg_replace('/^```\s*/i', '', $contenido_respuesta);
    $contenido_respuesta = preg_replace('/\s*```\s*$/i', '', $contenido_respuesta);
    $contenido_respuesta = trim($contenido_respuesta);
    
    // Decodificar JSON
    $sugerencias = json_decode($contenido_respuesta, true);
    
    if (json_last_error() !== JSON_ERROR_NONE) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            ticn_ia_log('Error al decodificar JSON de taxonomías: ' . json_last_error_msg());
            ticn_ia_log('Contenido recibido: ' . $contenido_respuesta);
        }
        return false;
    }
    
    // Validar y normalizar las sugerencias
    $sugerencias_validadas = array(
        'tecnologia' => array(),
        'nivel_de_complejidad' => array(),
        'eje_estrategico' => array(),
        'tiempo_estimado_de_consumo' => array(),
        'segmentacion_de_usuarios' => array(),
        'intencion_de_usuario' => array(),
        'categoria' => array(),
    );
    
    // Validar tecnología
    if (!empty($sugerencias['tecnologia']) && is_array($sugerencias['tecnologia'])) {
        foreach (array_slice($sugerencias['tecnologia'], 0, 3) as $nombre) {
            $term = buscar_termino_por_nombre($nombre, $datos_disponibles['tecnologia']);
            if ($term) {
                $sugerencias_validadas['tecnologia'][] = $term;
            }
        }
    }
    
    // Validar nivel de complejidad
    if (!empty($sugerencias['nivel_de_complejidad']) && is_array($sugerencias['nivel_de_complejidad'])) {
        foreach (array_slice($sugerencias['nivel_de_complejidad'], 0, 2) as $nombre) {
            $term = buscar_termino_por_nombre($nombre, $datos_disponibles['nivel-de-complejidad']);
            if ($term) {
                $sugerencias_validadas['nivel_de_complejidad'][] = $term;
            }
        }
    }
    
    // Validar eje estratégico
    if (!empty($sugerencias['eje_estrategico']) && is_array($sugerencias['eje_estrategico'])) {
        foreach (array_slice($sugerencias['eje_estrategico'], 0, 2) as $nombre) {
            $term = buscar_termino_por_nombre($nombre, $datos_disponibles['eje-estrategico']);
            if ($term) {
                $sugerencias_validadas['eje_estrategico'][] = $term;
            }
        }
    }
    
    // Validar tiempo estimado de consumo
    if (!empty($sugerencias['tiempo_estimado_de_consumo']) && is_array($sugerencias['tiempo_estimado_de_consumo'])) {
        foreach (array_slice($sugerencias['tiempo_estimado_de_consumo'], 0, 2) as $nombre) {
            $term = buscar_termino_por_nombre($nombre, $datos_disponibles['tiempo-estimado-de-consumo']);
            if ($term) {
                $sugerencias_validadas['tiempo_estimado_de_consumo'][] = $term;
            }
        }
    }
    
    // Validar segmentación de usuarios
    if (!empty($sugerencias['segmentacion_de_usuarios']) && is_array($sugerencias['segmentacion_de_usuarios'])) {
        foreach (array_slice($sugerencias['segmentacion_de_usuarios'], 0, 3) as $label) {
            $opcion = buscar_opcion_acf_por_label($label, $datos_disponibles['segmentacion_de_usuarios']);
            if ($opcion) {
                $sugerencias_validadas['segmentacion_de_usuarios'][] = $opcion['value'];
            }
        }
    }
    
    // Validar intención de usuario
    if (!empty($sugerencias['intencion_de_usuario']) && is_array($sugerencias['intencion_de_usuario'])) {
        foreach (array_slice($sugerencias['intencion_de_usuario'], 0, 3) as $label) {
            $opcion = buscar_opcion_acf_por_label($label, $datos_disponibles['intencion_de_usuario']);
            if ($opcion) {
                $sugerencias_validadas['intencion_de_usuario'][] = $opcion['value'];
            }
        }
    }

    // Validar categoría del CPT (si se pasó $category_taxonomy)
    if (!empty($category_taxonomy) && !empty($datos_disponibles[$category_taxonomy]) && !empty($sugerencias['categoria']) && is_array($sugerencias['categoria'])) {
        foreach (array_slice($sugerencias['categoria'], 0, 2) as $nombre) {
            $term = buscar_termino_por_nombre($nombre, $datos_disponibles[$category_taxonomy]);
            if ($term) {
                $sugerencias_validadas['categoria'][] = $term;
            }
        }
    }

    $tiempo_procesamiento = microtime(true) - $tiempo_inicio_procesamiento;
    registrar_tiempo_ejecucion(
        'analizar_contenido_para_taxonomias - Procesamiento respuesta JSON',
        $tiempo_procesamiento,
        'Taxonomías asignadas: ' . (count($sugerencias_validadas['tecnologia']) + count($sugerencias_validadas['nivel_de_complejidad']) + count($sugerencias_validadas['eje_estrategico']) + count($sugerencias_validadas['tiempo_estimado_de_consumo']))
    );
    
    return $sugerencias_validadas;
}

/**
 * Función auxiliar para buscar un término por nombre (case-insensitive, flexible)
 * 
 * @param string $nombre Nombre a buscar
 * @param array $terminos Array de términos disponibles
 * @return array|false Término encontrado o false
 */
function buscar_termino_por_nombre($nombre, $terminos) {
    if (empty($terminos) || empty($nombre)) {
        return false;
    }
    
    $nombre_limpio = strtolower(trim($nombre));
    
    foreach ($terminos as $term) {
        if (strtolower($term['name']) === $nombre_limpio) {
            return $term;
        }
    }
    
    // Búsqueda más flexible si no se encuentra exacto
    foreach ($terminos as $term) {
        if (strpos(strtolower($term['name']), $nombre_limpio) !== false) {
            return $term;
        }
    }
    
    return false;
}

/**
 * Función auxiliar para buscar una opción ACF por label (case-insensitive, flexible)
 * 
 * @param string $label Label a buscar
 * @param array $opciones Array de opciones disponibles
 * @return array|false Opción encontrada o false
 */
function buscar_opcion_acf_por_label($label, $opciones) {
    if (empty($opciones) || empty($label)) {
        return false;
    }
    
    $label_limpio = strtolower(trim($label));
    
    foreach ($opciones as $opcion) {
        if (strtolower($opcion['label']) === $label_limpio) {
            return $opcion;
        }
    }
    
    // Búsqueda más flexible si no se encuentra exacto
    foreach ($opciones as $opcion) {
        if (strpos(strtolower($opcion['label']), $label_limpio) !== false) {
            return $opcion;
        }
    }
    
    return false;
}

/**
 * Función para asignar taxonomías y campos ACF a un post de auditoría
 * 
 * @param int $post_id ID del post de auditoría
 * @param array $sugerencias Array con sugerencias de taxonomías y campos ACF
 * @return bool True si se asignó correctamente, false si hubo errores
 */
function asignar_taxonomias_y_acf_automatico($post_id, $sugerencias) {
    if (!$post_id || empty($sugerencias)) {
        return false;
    }
    
    $resultado = true;
    
    // Asignar taxonomía tecnologia
    if (!empty($sugerencias['tecnologia'])) {
        $term_ids = array_column($sugerencias['tecnologia'], 'id');
        $result = wp_set_post_terms($post_id, $term_ids, 'tecnologia', false);
        if (is_wp_error($result)) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                ticn_ia_log('Error al asignar taxonomía tecnologia: ' . $result->get_error_message());
            }
            $resultado = false;
        }
    }
    
    // Asignar taxonomía nivel-de-complejidad
    if (!empty($sugerencias['nivel_de_complejidad'])) {
        $term_ids = array_column($sugerencias['nivel_de_complejidad'], 'id');
        $result = wp_set_post_terms($post_id, $term_ids, 'nivel-de-complejidad', false);
        if (is_wp_error($result)) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                ticn_ia_log('Error al asignar taxonomía nivel-de-complejidad: ' . $result->get_error_message());
            }
            $resultado = false;
        }
    }
    
    // Asignar taxonomía eje-estrategico
    if (!empty($sugerencias['eje_estrategico'])) {
        $term_ids = array_column($sugerencias['eje_estrategico'], 'id');
        $result = wp_set_post_terms($post_id, $term_ids, 'eje-estrategico', false);
        if (is_wp_error($result)) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                ticn_ia_log('Error al asignar taxonomía eje-estrategico: ' . $result->get_error_message());
            }
            $resultado = false;
        }
    }
    
    // Asignar taxonomía tiempo-estimado-de-consumo
    if (!empty($sugerencias['tiempo_estimado_de_consumo'])) {
        $term_ids = array_column($sugerencias['tiempo_estimado_de_consumo'], 'id');
        $result = wp_set_post_terms($post_id, $term_ids, 'tiempo-estimado-de-consumo', false);
        if (is_wp_error($result)) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                ticn_ia_log('Error al asignar taxonomía tiempo-estimado-de-consumo: ' . $result->get_error_message());
            }
            $resultado = false;
        }
    }
    
    // Asignar campo ACF segmentacion_de_usuarios
    if (!empty($sugerencias['segmentacion_de_usuarios'])) {
        $valores = $sugerencias['segmentacion_de_usuarios'];
        $result = update_field('segmentacion_de_usuarios', $valores, $post_id);
        if (!$result) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                ticn_ia_log('Error al asignar campo ACF segmentacion_de_usuarios');
            }
            $resultado = false;
        }
    }
    
    // Asignar campo ACF intencion_de_usuario
    if (!empty($sugerencias['intencion_de_usuario'])) {
        $valores = $sugerencias['intencion_de_usuario'];
        $result = update_field('intencion_de_usuario', $valores, $post_id);
        if (!$result) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                ticn_ia_log('Error al asignar campo ACF intencion_de_usuario');
            }
            $resultado = false;
        }
    }
    
    return $resultado;
}

// ============================================================================
// FUNCIONES PARA CRONJOB DE AUDITORÍA AUTOMATIZADA
// ============================================================================

/**
 * Cuenta el número de propuestas de auditoría pendientes (sin responder)
 * Una propuesta se considera pendiente si es un post de tipo 'auditoria-de-articul'
 * con estado 'publish' (que no ha sido aprobado ni eliminado)
 * 
 * @return int Número de propuestas pendientes
 */
function contar_propuestas_pendientes() {
    switch_to_blog(get_main_site_id());
    
    $args = array(
        'post_type'      => 'auditoria-de-articul',
        'post_status'    => 'publish',
        'posts_per_page' => -1,
        'fields'         => 'ids', // Solo IDs para mayor eficiencia
        'no_found_rows'  => true,  // No necesitamos paginación
    );
    
    $query = new WP_Query($args);
    $count = $query->post_count;
    
    restore_current_blog();
    
    return $count;
}

/**
 * Verifica si se puede ejecutar una nueva auditoría
 * Compara el número de propuestas pendientes contra el límite configurado
 * 
 * @return bool True si puede ejecutar, False si hay demasiadas propuestas pendientes
 */
function puede_ejecutar_auditoria() {
    // Obtener el límite configurado desde ACF Options
    $limite = get_field('maximo_propuestas_pendientes', 'option');

    ticn_ia_log('limite: ' . $limite);
    
    // Si no está configurado o no es válido, usar 5 como default
    if (empty($limite) || !is_numeric($limite) || $limite < 1) {
        $limite = 5;
    }
    
    // Contar propuestas pendientes
    $pendientes = contar_propuestas_pendientes();

    ticn_ia_log('pendientes: ' . $pendientes);
    
    // Retornar true solo si hay menos propuestas que el límite
    return ($pendientes < $limite);
}

/**
 * Envía notificación por email sobre el resultado de la auditoría
 * 
 * @param string $tipo Tipo de notificación: 'exito' o 'bloqueado'
 * @param array $datos Datos adicionales para el email
 * @return bool True si se envió, False si falló
 */
function enviar_notificacion_auditoria($tipo, $datos = array()) {
    // Obtener email de administrador
    $admin_email = get_option('admin_email');
    
    if (empty($admin_email)) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            ticn_ia_log('No se pudo enviar notificación de auditoría: email de administrador no configurado');
        }
        return false;
    }
    
    $site_name = get_bloginfo('name');
    $site_url = get_site_url();
    
    // Preparar contenido según el tipo
    if ($tipo === 'exito') {
        $asunto = "[{$site_name}] Auditoría de Contenidos Completada";
        
        $total_reescrituras = isset($datos['reescritura']) ? count($datos['reescritura']) : 0;
        $total_fusiones = isset($datos['fusion']) ? count($datos['fusion']) : 0;
        $total_procesados = $total_reescrituras + $total_fusiones;
        
        // Contar propuestas pendientes totales (incluyendo las recién generadas)
        $propuestas_pendientes_totales = contar_propuestas_pendientes();
        $propuestas_pendientes_anteriores = $propuestas_pendientes_totales - $total_procesados;
        
        // Construir mensaje de propuestas pendientes
        $mensaje_pendientes = '';
        if ($propuestas_pendientes_anteriores > 0) {
            $mensaje_pendientes = "
                <div class='summary' style='background-color: #fff3cd; border-left: 4px solid #ffc107;'>
                    <h3 style='color: #856404;'>📋 Propuestas Pendientes</h3>
                    <p>Recuerda que tienes <strong>{$propuestas_pendientes_anteriores} propuesta(s) anterior(es)</strong> pendiente(s) de revisión.</p>
                    <p>Total de propuestas sin responder: <strong>{$propuestas_pendientes_totales}</strong></p>
                </div>
            ";
        }
        
        $contenido = "
        <html>
        <head>
            <style>
                body { font-family: Arial, sans-serif; line-height: 1.6; color: #333; }
                .container { max-width: 600px; margin: 0 auto; padding: 20px; }
                .header { background-color: #0073aa; color: white; padding: 20px; text-align: center; }
                .content { background-color: #f9f9f9; padding: 20px; margin-top: 20px; }
                .summary { background-color: white; padding: 15px; margin: 15px 0; border-left: 4px solid #0073aa; }
                .summary h3 { margin-top: 0; color: #0073aa; }
                .button { display: inline-block; padding: 10px 20px; background-color: #0073aa; color: white; text-decoration: none; border-radius: 5px; margin-top: 15px; }
                .footer { text-align: center; margin-top: 20px; font-size: 12px; color: #666; }
            </style>
        </head>
        <body>
            <div class='container'>
                <div class='header'>
                    <h2>✅ Auditoría de Contenidos Completada</h2>
                </div>
                <div class='content'>
                    <p><strong>Se ha completado la auditoría automática de contenidos.</strong></p>
                    
                    <div class='summary'>
                        <h3>Resumen de Resultados</h3>
                        <p><strong>Total de propuestas generadas:</strong> {$total_procesados}</p>
                        <ul>
                            <li><strong>Propuestas de reescritura:</strong> {$total_reescrituras}</li>
                            <li><strong>Propuestas de fusión:</strong> {$total_fusiones}</li>
                        </ul>
                    </div>
                    
                    {$mensaje_pendientes}
                    
                    <p>Las nuevas propuestas están listas para revisión en el panel de auditorías.</p>
                    
                    <a href='{$site_url}/wp-admin/edit.php?post_type=auditoria-de-articul' class='button'>Ver Propuestas</a>
                </div>
                <div class='footer'>
                    <p>Este es un mensaje automático del sistema de auditoría de {$site_name}</p>
                    <p><a href='{$site_url}'>{$site_url}</a></p>
                </div>
            </div>
        </body>
        </html>
        ";
        
    } elseif ($tipo === 'bloqueado') {
        $asunto = "[{$site_name}] Auditoría Bloqueada - Demasiadas Propuestas Pendientes";
        
        $pendientes = isset($datos['pendientes']) ? $datos['pendientes'] : 0;
        $limite = isset($datos['limite']) ? $datos['limite'] : 5;
        
        $contenido = "
        <html>
        <head>
            <style>
                body { font-family: Arial, sans-serif; line-height: 1.6; color: #333; }
                .container { max-width: 600px; margin: 0 auto; padding: 20px; }
                .header { background-color: #d63638; color: white; padding: 20px; text-align: center; }
                .content { background-color: #f9f9f9; padding: 20px; margin-top: 20px; }
                .warning { background-color: #fff3cd; padding: 15px; margin: 15px 0; border-left: 4px solid #ffc107; }
                .warning h3 { margin-top: 0; color: #856404; }
                .button { display: inline-block; padding: 10px 20px; background-color: #0073aa; color: white; text-decoration: none; border-radius: 5px; margin-top: 15px; }
                .footer { text-align: center; margin-top: 20px; font-size: 12px; color: #666; }
            </style>
        </head>
        <body>
            <div class='container'>
                <div class='header'>
                    <h2>⚠️ Auditoría No Ejecutada</h2>
                </div>
                <div class='content'>
                    <p><strong>La auditoría automática no se ejecutó debido a que hay demasiadas propuestas pendientes de revisión.</strong></p>
                    
                    <div class='warning'>
                        <h3>Propuestas Pendientes</h3>
                        <p><strong>Propuestas sin responder:</strong> {$pendientes}</p>
                        <p><strong>Límite configurado:</strong> {$limite}</p>
                        <p>Por favor, revise y procese las propuestas existentes antes de generar nuevas auditorías.</p>
                    </div>
                    
                    <p>Para que el sistema continúe generando auditorías automáticas, apruebe o deseche las propuestas pendientes.</p>
                    
                    <a href='{$site_url}/wp-admin/edit.php?post_type=auditoria-de-articul' class='button'>Revisar Propuestas</a>
                </div>
                <div class='footer'>
                    <p>Este es un mensaje automático del sistema de auditoría de {$site_name}</p>
                    <p><a href='{$site_url}'>{$site_url}</a></p>
                </div>
            </div>
        </body>
        </html>
        ";
    } else {
        return false;
    }
    
    // Enviar correo usando la función existente
    $resultado = enviar_correo($admin_email, $asunto, $contenido);
    
    return !is_wp_error($resultado);
}

/**
 * Callback para el cronjob de auditoría diaria
 * Se ejecuta diariamente a las 7am
 */
function ejecutar_auditoria_diaria_callback() {
    if (ticn_ia_cron_disabled()) return; // Interruptor TICN_DISABLE_IA_CRON (wp-config)
    // Verificar si puede ejecutar la auditoría
    $puede_ejecutar = puede_ejecutar_auditoria();

    ticn_ia_log('Puede ejecutar auditoría: ' . $puede_ejecutar);
    
    if (!$puede_ejecutar) {
        // Hay demasiadas propuestas pendientes, no ejecutar
        $pendientes = contar_propuestas_pendientes();
        $limite = get_field('maximo_propuestas_pendientes', 'option');
        if (empty($limite) || !is_numeric($limite)) {
            $limite = 5;
        }
        
        // Crear log de bloqueo
        crear_log_accion(
            'Auditoría IA: Ejecución bloqueada por exceso de propuestas pendientes',
            '',
            "Propuestas pendientes: {$pendientes} | Límite: {$limite}",
            'Cronjob automático'
        );
        
        // Enviar notificación de bloqueo
        enviar_notificacion_auditoria('bloqueado', array(
            'pendientes' => $pendientes,
            'limite' => $limite
        ));
        
        return;
    }
    
    // Puede ejecutar, proceder con la auditoría
    // Simular un request vacío para la función generar_propuestas_ia_full
    $request = new WP_REST_Request('POST', '/ticnegocios/v1/generar-propuestas-ia-full');
    
    // Ejecutar la auditoría
    $resultado = generar_propuestas_ia_full($request);
    
    if (is_wp_error($resultado)) {
        // Error al ejecutar
        crear_log_accion(
            'Auditoría IA: Error en ejecución automática',
            '',
            'Error: ' . $resultado->get_error_message(),
            'Cronjob automático'
        );
        return;
    }
    
    // Éxito - crear log y enviar notificación
    $total_reescrituras = isset($resultado['informe']['reescritura']) ? count($resultado['informe']['reescritura']) : 0;
    $total_fusiones = isset($resultado['informe']['fusion']) ? count($resultado['informe']['fusion']) : 0;
    $total_procesados = $total_reescrituras + $total_fusiones;
    
    crear_log_accion(
        'Auditoría IA: Ejecución automática completada',
        admin_url('edit.php?post_type=auditoria-de-articul'),
        "Procesados: {$total_procesados} | Reescrituras: {$total_reescrituras} | Fusiones: {$total_fusiones}",
        'Cronjob automático - GPT-4o-mini'
    );
    
    // Enviar notificación de éxito
    enviar_notificacion_auditoria('exito', array(
        'reescritura' => $resultado['informe']['reescritura'],
        'fusion' => $resultado['informe']['fusion']
    ));
}

// Registrar el hook del cronjob
add_action('ejecutar_auditoria_diaria_hook', 'ejecutar_auditoria_diaria_callback');

// [ticn-ia] calcular_proximo_7am() y programar_auditoria_automatica() eliminadas (código muerto):
// la programación de 'ejecutar_auditoria_diaria_hook' la hace ticn_ia_cron_sync() según los ajustes.

/**
 * Endpoint para configurar el cronjob de auditoría (activar/desactivar)
 * 
 * POST /wp-json/ticnegocios/v1/configurar-cron-auditoria
 * Parámetros:
 *   - activar: bool (true para activar, false para desactivar)
 */
function custom_configurar_cron_auditoria_endpoint($request) {
    $activar = $request->get_param('activar');
    
    if (!is_bool($activar)) {
        return new WP_Error(
            'invalid_parameter',
            'El parámetro "activar" debe ser un booleano (true o false)',
            array('status' => 400)
        );
    }
    
    // Se guarda en Ajustes → TIC Negocios IA; ticn_ia_cron_sync() (re)programa el evento
    // con la frecuencia y hora configuradas allí.
    ticn_ia_set_cron_activo('auditoria', $activar);
    ticn_ia_cron_sync(true);

    $timestamp = wp_next_scheduled('ejecutar_auditoria_diaria_hook');

    if ($activar && !$timestamp) {
        return new WP_Error(
            'schedule_failed',
            ticn_ia_crons_pausados()
                ? 'La auditoría se ha marcado como activa, pero las tareas automáticas están pausadas (ajustes o TICN_DISABLE_IA_CRON).'
                : 'Error al programar el cronjob de auditoría',
            array('status' => 500)
        );
    }

    if ($activar) {
        return array(
            'success' => true,
            'message' => 'Cronjob de auditoría activado exitosamente',
            'estado' => 'activo',
            'proxima_ejecucion' => wp_date('Y-m-d H:i:s', $timestamp)
        );
    }

    return array(
        'success' => true,
        'message' => 'Cronjob de auditoría desactivado exitosamente',
        'estado' => 'inactivo'
    );
}

/**
 * Genera un título para landing page usando IA
 * 
 * @param string $tecnologia Tecnología principal relacionada
 * @param array $subtecnologia Array de subtecnologías relacionadas
 * @param array $segmentacion_de_usuarios Array de segmentación de usuarios objetivo
 * @param array $objetivo_usuario Array de términos del objetivo del usuario
 * @param string $prompt Prompt personalizado o contexto adicional
 * @param string $api_key API key de OpenAI
 * @return string|WP_Error Título generado o WP_Error si falla
 */
function generar_titulo_landing_ia($tecnologia, $subtecnologia, $segmentacion_de_usuarios, $objetivo_usuario, $prompt, $api_key) {
    // Construir el prompt para generar el título
    $prompt_titulo = "Eres un experto en marketing digital y creación de títulos para landing pages.\n\n";
    $prompt_titulo .= "Necesito que generes un título atractivo, SEO-friendly y profesional para una landing page.\n\n";
    
    // Agregar información de tecnología si existe
    if (!empty($tecnologia)) {
        $prompt_titulo .= "Tecnología principal: {$tecnologia}\n";
    }
    
    // Agregar subtecnologías si existen
    if (!empty($subtecnologia) && is_array($subtecnologia) && count($subtecnologia) > 0) {
        $subtecnologia_texto = implode(', ', array_filter($subtecnologia));
        $prompt_titulo .= "Subtecnologías relacionadas: {$subtecnologia_texto}\n";
    }
    
    // Agregar segmentación de usuarios si existe
    if (!empty($segmentacion_de_usuarios) && is_array($segmentacion_de_usuarios) && count($segmentacion_de_usuarios) > 0) {
        $segmentacion_texto = implode(', ', array_filter($segmentacion_de_usuarios));
        $prompt_titulo .= "Segmentación de usuarios objetivo: {$segmentacion_texto}\n";
    }
    
    // Agregar objetivos del usuario si existen
    if (!empty($objetivo_usuario) && is_array($objetivo_usuario) && count($objetivo_usuario) > 0) {
        $objetivo_texto = implode(', ', array_filter($objetivo_usuario));
        $prompt_titulo .= "Objetivos del usuario: {$objetivo_texto}\n";
    }
    
    // Agregar prompt personalizado si existe
    if (!empty($prompt)) {
        $prompt_titulo .= "\nContexto adicional o instrucciones específicas: {$prompt}\n";
    }
    
    $prompt_titulo .= "\nINSTRUCCIONES:\n";
    $prompt_titulo .= "1. Genera un título atractivo y profesional (máximo 60 caracteres)\n";
    $prompt_titulo .= "2. El título debe ser SEO-friendly y contener palabras clave relevantes\n";
    $prompt_titulo .= "3. Debe ser claro, conciso y orientado a la acción\n";
    $prompt_titulo .= "4. Debe reflejar el valor principal de la landing page\n";
    $prompt_titulo .= "5. Responde SOLO con el título, sin explicaciones adicionales\n";
    $prompt_titulo .= "6. NO incluyas comillas, puntos finales ni caracteres especiales innecesarios\n";

    $fuente_prompt = get_fonts_search();

    
    $texto_fuentes = $fuente_prompt['prompt'];
    $texto_instrucciones_prompt = $fuente_prompt['instrucciones_prompt'];

    $prompt_titulo .= "=== POLÍTICA DE FUENTES Y VERACIDAD (CRÍTICO) ===\n\n";
    $prompt_titulo .= $texto_fuentes;
    $prompt_titulo .= $texto_instrucciones_prompt;
    
    // Llamar a OpenAI
    $body = array(
        'model' => ticn_ia_modelo_chat(),
        'messages' => array(
            array('role' => 'system', 'content' => 'Eres un experto en creación de títulos para landing pages. Responde solo con el título, sin explicaciones ni formato adicional.'),
            array('role' => 'user', 'content' => $prompt_titulo)
        ),
        'temperature' => 0.8
    );
    
    $response = wp_remote_post('https://api.openai.com/v1/chat/completions', array(
        'headers' => array(
            'Authorization' => 'Bearer ' . $api_key,
            'Content-Type' => 'application/json'
        ),
        'body' => json_encode($body),
        'timeout' => 30
    ));
    
    if (is_wp_error($response)) {
        return new WP_Error('api_error', 'Error al llamar a la API de OpenAI para generar título: ' . $response->get_error_message(), array('status' => 500));
    }
    
    $raw = json_decode(wp_remote_retrieve_body($response), true);
    
    if (!isset($raw['choices'][0]['message']['content'])) {
        return new WP_Error('invalid_response', 'Respuesta inválida de la API de OpenAI al generar título.', array('status' => 500));
    }
    
    ticn_ia_log('Respuesta IA ' . json_encode($raw));

    if (isset($raw['usage']['total_tokens'])) {
        if (!registrar_consumo_tokens($raw['usage']['total_tokens'])) {
            return ['success' => false, 'error' => 'Se ha alcanzado el límite diario de tokens de OpenAI.'];
        }
    }
    
    $titulo_generado = trim($raw['choices'][0]['message']['content']);
    
    // Limpiar posibles comillas o caracteres especiales
    $titulo_generado = trim($titulo_generado, '"\'');
    $titulo_generado = trim($titulo_generado);
    
    // Validar que el título no esté vacío
    if (empty($titulo_generado)) {
        return new WP_Error('empty_title', 'No se pudo generar un título válido.', array('status' => 500));
    }
    
    return $titulo_generado;
}

/**
 * Endpoint para generar landing con contenido generado por IA
 * 
 * Parámetros POST:
 *   - titulo: string (opcional) - Título del landing. Si no se proporciona, se generará automáticamente con IA
 *   - plantilla: string (requerido) - Nombre de la plantilla (ej: "page-landing.php")
 *   - tecnologia: string (opcional) - Tecnología principal relacionada
 *   - subtecnologia: array (opcional) - Array de subtecnologías relacionadas
 *   - segmentacion_de_usuarios: array (opcional) - Array de segmentación de usuarios objetivo
 *   - objetivo_usuario: array (opcional) - Array de términos del objetivo del usuario a considerar
 *   - prompt: string (opcional) - Prompt personalizado o contexto adicional para la generación
 *   - contexto: string (opcional) - Información adicional para la generación (deprecated, usar 'prompt')
 *   - modulos_a_generar: array (opcional) - Array de nombres de módulos a generar. Si no se especifica, genera todos
 *   - tematica: array (opcional) - Array de términos de temática a considerar en la generación
 *   - perfil_usuario: array (opcional) - Array de términos del perfil de usuario a considerar
 * 
 * @param WP_REST_Request $request
 * @return array|WP_Error
 */
function custom_generar_landing_endpoint($request) {
    set_time_limit(300); // Aumentar timeout para procesamiento de IA
    
    // Intentar obtener parámetros de JSON primero (requests HTTP normales)
    // Si está vacío, usar body_params (para mocks de jobs en segundo plano)
    $params = $request->get_json_params();
    if (empty($params)) {
        $params = $request->get_body_params();
    }
    
    // Extraer user_id si viene de un job en background
    // [ticn-ia] _job_user_id solo vale dentro de un job en segundo plano (antes permitía suplantar usuarios).
    $user_id = ticn_ia_job_user_id_param($params);
    if (is_array($params)) {
        unset($params['_job_user_id']); // Eliminar del array de params
    }
    
    $user_id_to_log = $user_id;

    if(!verificar_limite_tokens($user_id)){
        return new WP_Error('token_limit_exceeded', 'Has alcanzado el límite de tokens diarios.', array('status' => 429));
    }
    
    // Validar parámetros requeridos
    if (empty($params['plantilla'])) {
        return new WP_Error('missing_fields', 'El campo "plantilla" es obligatorio.', array('status' => 400));
    }
    
    $titulo = isset($params['titulo']) && !empty($params['titulo']) ? sanitize_text_field($params['titulo']) : '';
    $plantilla = sanitize_text_field($params['plantilla']);
    
    // Procesar nuevo parámetro 'prompt' (tiene prioridad sobre 'contexto' si ambos están presentes)
    $prompt = isset($params['prompt']) && !empty($params['prompt']) 
        ? sanitize_textarea_field($params['prompt']) 
        : (isset($params['contexto']) ? sanitize_textarea_field($params['contexto']) : '');
    
    $contexto = $prompt; // Mantener compatibilidad con código existente que usa $contexto
    
    // Procesar nuevos parámetros
    $tecnologia = isset($params['tecnologia']) && !empty($params['tecnologia']) ? sanitize_text_field($params['tecnologia']) : '';
    
    $subtecnologia = array();
    if (isset($params['subtecnologia']) && is_array($params['subtecnologia']) && !empty($params['subtecnologia'])) {
        $subtecnologia = array_map('sanitize_text_field', array_filter($params['subtecnologia']));
    }
    
    $segmentacion_de_usuarios = array();
    if (isset($params['segmentacion_de_usuarios']) && is_array($params['segmentacion_de_usuarios']) && !empty($params['segmentacion_de_usuarios'])) {
        $segmentacion_de_usuarios = array_map('sanitize_text_field', array_filter($params['segmentacion_de_usuarios']));
    }
    
    $modulos_a_generar = isset($params['modulos_a_generar']) && is_array($params['modulos_a_generar']) 
        ? array_map('sanitize_text_field', $params['modulos_a_generar']) 
        : null;
    
    // Procesar parámetros de contexto (arrays opcionales)
    $tematica = array();
    if (isset($params['tematica']) && is_array($params['tematica']) && !empty($params['tematica'])) {
        $tematica = array_map('sanitize_text_field', array_filter($params['tematica']));
    }
    
    $perfil_usuario = array();
    if (isset($params['perfil_usuario']) && is_array($params['perfil_usuario']) && !empty($params['perfil_usuario'])) {
        $perfil_usuario = array_map('sanitize_text_field', array_filter($params['perfil_usuario']));
    }
    
    // Si segmentacion_de_usuarios está presente pero perfil_usuario no, usar segmentacion_de_usuarios
    if (empty($perfil_usuario) && !empty($segmentacion_de_usuarios)) {
        $perfil_usuario = $segmentacion_de_usuarios;
    }
    
    $objetivo_usuario = array();
    if (isset($params['objetivo_usuario']) && is_array($params['objetivo_usuario']) && !empty($params['objetivo_usuario'])) {
        $objetivo_usuario = array_map('sanitize_text_field', array_filter($params['objetivo_usuario']));
    }
    
    // Procesar taxonomías adicionales para filtrado de noticias externas
    $niveles_de_complejidad = array();
    if (isset($params['nivel_de_complejidad']) && is_array($params['nivel_de_complejidad']) && !empty($params['nivel_de_complejidad'])) {
        $niveles_de_complejidad = array_map('sanitize_text_field', array_filter($params['nivel_de_complejidad']));
    }
    
    $ejes_estrategicos = array();
    if (isset($params['eje_estrategico']) && is_array($params['eje_estrategico']) && !empty($params['eje_estrategico'])) {
        $ejes_estrategicos = array_map('sanitize_text_field', array_filter($params['eje_estrategico']));
    }
    
    $tiempos_de_consumo = array();
    if (isset($params['tiempo_estimado_de_consumo']) && is_array($params['tiempo_estimado_de_consumo']) && !empty($params['tiempo_estimado_de_consumo'])) {
        $tiempos_de_consumo = array_map('sanitize_text_field', array_filter($params['tiempo_estimado_de_consumo']));
    }
    
   $intenciones_de_usuario = array();
    if (isset($params['intencion_de_usuario']) && is_array($params['intencion_de_usuario']) && !empty($params['intencion_de_usuario'])) {
        $intenciones_de_usuario = array_map('sanitize_text_field', array_filter($params['intencion_de_usuario']));
    }
    
    // Obtener API key de OpenAI (necesaria para generar título si no se proporciona)
    $api_key = ticn_ia_openai_key();
    
    // Generar título con IA si no se proporciona
    if (empty($titulo)) {
        $titulo_generado = generar_titulo_landing_ia($tecnologia, $subtecnologia, $segmentacion_de_usuarios, $objetivo_usuario, $prompt, $api_key);
        
        if (is_wp_error($titulo_generado)) {
            // Si falla la generación, usar un título por defecto
            $titulo = 'Landing Page Generada';
        } else {
            $titulo = sanitize_text_field($titulo_generado);
        }
    }
    
    // [ticn-ia] Solo nombres de plantilla del tema: sin "../" ni rutas absolutas (antes permitía sondear ficheros).
    if (!is_string($plantilla) || validate_file($plantilla) !== 0 || !preg_match('/^[A-Za-z0-9_\-\/]+\.php$/', $plantilla)) {
        return new WP_Error('invalid_template', 'Nombre de plantilla no válido.', array('status' => 400));
    }

    // Validar que la plantilla existe
    $template_path = locate_template($plantilla);
    if (empty($template_path)) {
        return new WP_Error('template_not_found', 'La plantilla especificada no existe.', array('status' => 404));
    }
    
    // Detectar módulos del flexible content
    $modulos_info = detectar_modulos_flexible_content($plantilla);
    
    if (is_wp_error($modulos_info)) {
        return $modulos_info;
    }
    
    if (empty($modulos_info['modulos'])) {
        return new WP_Error('no_modules_found', 'No se encontraron módulos de flexible content para esta plantilla.', array('status' => 404));
    }
    
    // Filtrar módulos si se especificó una lista
    $modulos_a_procesar = $modulos_info['modulos'];
    if ($modulos_a_generar !== null && !empty($modulos_a_generar)) {
        $modulos_a_procesar = array_filter($modulos_a_procesar, function($modulo) use ($modulos_a_generar) {
            return in_array($modulo['name'], $modulos_a_generar);
        });
        
        if (empty($modulos_a_procesar)) {
            return new WP_Error('modules_not_found', 'Los módulos especificados no existen en esta plantilla.', array('status' => 404));
        }
    }
    
    // Crear la página
    $post_data = array(
        'post_title'   => $titulo,
        'post_status'  => 'draft', // Crear como borrador inicialmente
        'post_type'    => 'page',
        'post_author'  => $user_id ? $user_id : get_current_user_id(),
    );
    
    $post_id = wp_insert_post($post_data);
    
    if (is_wp_error($post_id) || $post_id === 0) {
        return new WP_Error('create_failed', 'Error al crear la página.', array('status' => 500));
    }
    
    // Asignar template e identificar como generado por IA
    update_post_meta($post_id, '_wp_page_template', $plantilla);
    update_post_meta($post_id, '_generado_por_ia', '1');
    update_post_meta($post_id, '_ia_tipo_contenido', 'Landing');
    
    // Generar contenido para cada módulo
    $modulos_generados = array();
    $contenido_flexible = array();
    
    // Rastreo global de posts asignados para evitar duplicados entre módulos
    $posts_asignados_globales = array();
    
    foreach ($modulos_a_procesar as $index => $modulo) {
        ticn_ia_log('[Generar landing] Procesando módulo ' . ($index + 1) . '/' . count($modulos_a_procesar) . ': ' . (isset($modulo['name']) ? $modulo['name'] : 'sin nombre'));
        ticn_ia_log('[Generar landing] Posts asignados hasta ahora: ' . count($posts_asignados_globales) . ' - IDs: ' . implode(', ', array_slice($posts_asignados_globales, 0, 10)));
        
        $contenido_modulo = generar_contenido_modulo_ia(
            $modulo, 
            $contexto, 
            $tematica, 
            $perfil_usuario, 
            $objetivo_usuario, 
            $titulo, 
            $api_key, 
            $tecnologia, 
            $subtecnologia, 
            $posts_asignados_globales,
            $niveles_de_complejidad,
            $ejes_estrategicos,
            $tiempos_de_consumo,
            $intenciones_de_usuario
        );
        
        // Extraer posts asignados del módulo y agregarlos al rastreo global
        if (is_array($contenido_modulo) && isset($contenido_modulo['posts_asignados'])) {
            $posts_del_modulo = $contenido_modulo['posts_asignados'];
            $posts_asignados_globales = array_merge($posts_asignados_globales, $posts_del_modulo);
            $posts_asignados_globales = array_unique($posts_asignados_globales);
            // Remover la clave posts_asignados del contenido antes de continuar
            unset($contenido_modulo['posts_asignados']);
            ticn_ia_log('[Generar landing] Posts del módulo agregados al rastreo global: ' . count($posts_del_modulo) . ' nuevos');
        }
        
        if (is_wp_error($contenido_modulo)) {
            // Si falla un módulo, continuar con los demás pero registrar el error
            $modulos_generados[] = array(
                'nombre' => $modulo['name'],
                'label' => $modulo['label'],
                'contenido_generado' => false,
                'error' => $contenido_modulo->get_error_message()
            );
            continue;
        }
        
        // Validar que el módulo tenga contenido válido antes de agregarlo
        // Si tiene repeaters vacíos o campos post_object vacíos críticos, no agregar el módulo
        if (!validar_modulo_tiene_contenido($contenido_modulo, $modulo)) {
            ticn_ia_log('[Generar landing] Módulo "' . $modulo['name'] . '" eliminado por estar vacío o sin contenido válido');
            $modulos_generados[] = array(
                'nombre' => $modulo['name'],
                'label' => $modulo['label'],
                'contenido_generado' => false,
                'error' => 'Módulo eliminado por estar vacío o sin contenido válido'
            );
            continue;
        }
        
        // Construir estructura del flexible content para ACF
        $row_data = array(
            'acf_fc_layout' => $modulo['name']
        );
        
        // Agregar los campos generados
        foreach ($contenido_modulo as $field_name => $field_value) {
            $row_data[$field_name] = $field_value;
        }
        
        $contenido_flexible[] = $row_data;
        
        $modulos_generados[] = array(
            'nombre' => $modulo['name'],
            'label' => $modulo['label'],
            'contenido_generado' => true,
            'campos' => array_keys($contenido_modulo)
        );
    }
    
    // Guardar el contenido flexible en ACF
    if (!empty($contenido_flexible)) {
        $field_name = $modulos_info['field_name'];
        $guardado = guardar_contenido_flexible_content($post_id, $field_name, $contenido_flexible);
        
        if (is_wp_error($guardado)) {
            // Si falla el guardado, eliminar la página creada
            wp_delete_post($post_id, true);
            return $guardado;
        }
    }

    // Crear log de la acción
    crear_log_accion(
        'Landing generada con IA: ' . $titulo,
        get_permalink($post_id),
        'Plantilla: ' . $plantilla . ' | Módulos: ' . count($modulos_generados),
        'Generación automática con OpenAI GPT-4o-mini',
        $user_id_to_log
    );

    // Generar link de previsualización para borrador
    $preview_url = preparar_enlace_autologin($user_id_to_log ?: get_current_user_id(), $post_id);
    if (empty($preview_url)) {
        // Si get_preview_post_link no funciona, construir manualmente
        $preview_url = add_query_arg(
            array(
                'p' => $post_id,
                'preview' => 'true'
            ),
            home_url('/')
        );
    }
    
    return array(
        'success' => true,
        'landing_id' => $post_id,
        'post_id'    => $post_id,
        'titulo' => $titulo,
        'plantilla' => $plantilla,
        'modulos_generados' => $modulos_generados,
        'total_modulos' => count($modulos_generados),
        'status' => 'draft',
        'url' => get_permalink($post_id),
        'preview_url' => $preview_url,
        'edit_url' => admin_url('post.php?post=' . $post_id . '&action=edit')
    );
}

/**
 * Detecta los módulos del flexible content asociados a una plantilla
 * 
 * @param string $template_name Nombre de la plantilla
 * @return array|WP_Error Array con información de módulos o WP_Error si falla
 */
function detectar_modulos_flexible_content($template_name) {
    // Obtener todos los grupos de campos ACF
    $field_groups = acf_get_field_groups();
    
    if (empty($field_groups)) {
        return new WP_Error('no_field_groups', 'No se encontraron grupos de campos ACF.', array('status' => 404));
    }
    
    // Buscar grupos asociados a páginas
    $page_field_groups = array();
    
    foreach ($field_groups as $group) {
        if (empty($group['location']) || !is_array($group['location'])) {
            continue;
        }
        
        // Verificar si el grupo está asociado a páginas o al template específico
        foreach ($group['location'] as $location_rules) {
            foreach ($location_rules as $rule) {
                // Buscar reglas de page_template o post_type page
                if (isset($rule['param']) && 
                    ($rule['param'] === 'page_template' || $rule['param'] === 'post_type') &&
                    isset($rule['operator']) && isset($rule['value'])) {
                    
                    // Si es page_template y coincide con nuestra plantilla
                    if ($rule['param'] === 'page_template' && 
                        $rule['operator'] === '==' && 
                        $rule['value'] === $template_name) {
                        $page_field_groups[] = $group;
                        break 2;
                    }
                    
                    // Si es post_type page (puede estar asociado a todas las páginas)
                    if ($rule['param'] === 'post_type' && 
                        $rule['operator'] === '==' && 
                        $rule['value'] === 'page') {
                        $page_field_groups[] = $group;
                        break 2;
                    }
                }
            }
        }
    }
    
    if (empty($page_field_groups)) {
        return new WP_Error('no_field_groups_for_template', 'No se encontraron grupos de campos ACF para esta plantilla.', array('status' => 404));
    }
    
    // Buscar campo flexible_content en los grupos encontrados
    $flexible_field = null;
    $field_name = null;
    
    foreach ($page_field_groups as $group) {
        $fields = acf_get_fields($group);
        
        if (empty($fields)) {
            continue;
        }
        
        // Buscar campo flexible_content
        foreach ($fields as $field) {
            if ($field['type'] === 'flexible_content' && !empty($field['layouts'])) {
                $flexible_field = $field;
                $field_name = $field['name'];
                break 2;
            }
        }
    }
    
    if (empty($flexible_field)) {
        return new WP_Error('no_flexible_content', 'No se encontró un campo flexible_content para esta plantilla.', array('status' => 404));
    }
    
    // Extraer información de los módulos/layouts
    $modulos = array();
    
    foreach ($flexible_field['layouts'] as $layout_key => $layout) {
        $modulos[] = array(
            'key' => $layout_key,
            'name' => $layout['name'],
            'label' => isset($layout['label']) ? $layout['label'] : $layout['name'],
            'sub_fields' => isset($layout['sub_fields']) ? $layout['sub_fields'] : array()
        );
    }
    
    return array(
        'field_name' => $field_name,
        'field_key' => $flexible_field['key'],
        'modulos' => $modulos
    );
}

/**
 * Genera contenido para un módulo usando IA
 * 
 * @param array $modulo Información del módulo
 * @param string $contexto Contexto adicional para la generación
 * @param array $tematica Array de términos de temática (solo se usa si no está vacío)
 * @param array $perfil_usuario Array de términos del perfil de usuario (solo se usa si no está vacío)
 * @param array $objetivo_usuario Array de términos del objetivo del usuario (solo se usa si no está vacío)
 * @param string $titulo_landing Título del landing
 * @param string $api_key API key de OpenAI
 * @param string $tecnologia Tecnología principal (opcional)
 * @param array $subtecnologia Array de subtecnologías (opcional)
 * @param array $posts_excluidos Array de IDs de posts ya asignados en otros módulos (opcional)
 * @param array $niveles_de_complejidad Array de términos de nivel de complejidad (opcional)
 * @param array $ejes_estrategicos Array de términos de ejes estratégicos (opcional)
 * @param array $tiempos_de_consumo Array de términos de tiempo de consumo (opcional)
 * @param array $intenciones_de_usuario Array de términos de intenciones de usuario (opcional)
 * @return array|WP_Error Array con contenido generado o WP_Error si falla. Incluye clave 'posts_asignados' con IDs asignados
 */
function generar_contenido_modulo_ia($modulo, $contexto, $tematica, $perfil_usuario, $objetivo_usuario, $titulo_landing, $api_key, $tecnologia = '', $subtecnologia = array(), $posts_excluidos = array(), $niveles_de_complejidad = array(), $ejes_estrategicos = array(), $tiempos_de_consumo = array(), $intenciones_de_usuario = array()) {
    ticn_ia_log('=== INICIO generar_contenido_modulo_ia ===');
    ticn_ia_log('Módulo: ' . (isset($modulo['name']) ? $modulo['name'] : 'sin nombre') . ' - Label: ' . (isset($modulo['label']) ? $modulo['label'] : 'sin label'));
    ticn_ia_log('Sub_fields count: ' . (isset($modulo['sub_fields']) && is_array($modulo['sub_fields']) ? count($modulo['sub_fields']) : 0));
    
    // Construir prompt basado en los campos del módulo
    $campos_info = array();
    $prompt_campos = '';
    
    // Array para almacenar campos post_object que se procesarán después
    $campos_post_object = array();
    // Array para almacenar repeaters que tienen post_object dentro
    $repeaters_con_post_object = array();
    // Array para rastrear posts asignados en este módulo
    $posts_asignados_modulo = array();
    
    if (!empty($modulo['sub_fields']) && is_array($modulo['sub_fields'])) {
        foreach ($modulo['sub_fields'] as $sub_field) {
            $tipo = isset($sub_field['type']) ? $sub_field['type'] : 'text';
            $label = isset($sub_field['label']) ? $sub_field['label'] : $sub_field['name'];
            $name = isset($sub_field['name']) ? $sub_field['name'] : '';
            
            ticn_ia_log('  Analizando campo: ' . $name . ' - Tipo: ' . $tipo);
            
            // Si es un repeater, verificar si tiene post_object dentro
            if ($tipo === 'repeater') {
                ticn_ia_log('    Campo ' . $name . ' es REPEATER');
                $repeater_sub_fields = isset($sub_field['sub_fields']) ? $sub_field['sub_fields'] : array();
                ticn_ia_log('    Repeater ' . $name . ' tiene ' . count($repeater_sub_fields) . ' sub_fields');
                
                foreach ($repeater_sub_fields as $repeater_sub_field) {
                    $repeater_sub_tipo = isset($repeater_sub_field['type']) ? $repeater_sub_field['type'] : '';
                    $repeater_sub_name = isset($repeater_sub_field['name']) ? $repeater_sub_field['name'] : '';
                    ticn_ia_log('      Sub_field: ' . $repeater_sub_name . ' - Tipo: ' . $repeater_sub_tipo);
                    
                    if ($repeater_sub_tipo === 'post_object') {
                        ticn_ia_log('    ✓ REPEATER ' . $name . ' tiene POST_OBJECT dentro: ' . $repeater_sub_name);
                        $repeaters_con_post_object[] = $sub_field;
                        break; // Ya encontramos que tiene post_object, no necesitamos seguir
                    }
                }
                // Los repeaters se procesan después, no incluirlos en el prompt
                continue;
            }
            
            // Si es un campo post_object, guardarlo para procesarlo después y no incluirlo en el prompt
            if ($tipo === 'post_object') {
                ticn_ia_log('    Campo ' . $name . ' es POST_OBJECT directo');
                $campos_post_object[] = $sub_field;
                continue; // Saltar este campo del prompt de generación
            }
            
            $campos_info[] = array(
                'name' => $name,
                'type' => $tipo,
                'label' => $label
            );
            
            // Agregar al prompt información sobre el campo
            $tipo_descripcion = obtener_descripcion_tipo_campo($tipo);
            $linea_campo = "- Campo '{$label}' ({$name}): {$tipo_descripcion}";
            
            // Agregar instrucciones del campo ACF (IMPORTANTE: estas pueden contener cualquier tipo de instrucción)
            $instrucciones_campo = array();
            $restricciones_tecnicas = array();
            
            // Las instrucciones del campo ACF tienen prioridad y deben respetarse exactamente como están
            if (!empty($sub_field['instructions'])) {
                $instrucciones_campo[] = trim($sub_field['instructions']);
            }
            
            // Agregar restricciones técnicas según el tipo de campo (complementan las instrucciones)
            if ($tipo === 'text' || $tipo === 'textarea') {
                if (isset($sub_field['maxlength']) && !empty($sub_field['maxlength'])) {
                    $restricciones_tecnicas[] = "Máximo {$sub_field['maxlength']} caracteres";
                }
                if (isset($sub_field['minlength']) && !empty($sub_field['minlength'])) {
                    $restricciones_tecnicas[] = "Mínimo {$sub_field['minlength']} caracteres";
                }
            }
            
            if ($tipo === 'number') {
                if (isset($sub_field['min']) && $sub_field['min'] !== '') {
                    $restricciones_tecnicas[] = "Valor mínimo: {$sub_field['min']}";
                }
                if (isset($sub_field['max']) && $sub_field['max'] !== '') {
                    $restricciones_tecnicas[] = "Valor máximo: {$sub_field['max']}";
                }
            }
            
            // Agregar si es requerido
            if (isset($sub_field['required']) && $sub_field['required']) {
                $restricciones_tecnicas[] = "Campo requerido";
            }
            
            // Agregar placeholder si existe
            if (!empty($sub_field['placeholder'])) {
                $restricciones_tecnicas[] = "Ejemplo/placeholder: {$sub_field['placeholder']}";
            }
            
            // Agregar opciones si es select, checkbox o radio
            if (in_array($tipo, array('select', 'checkbox', 'radio')) && !empty($sub_field['choices']) && is_array($sub_field['choices'])) {
                $opciones = implode(', ', array_keys($sub_field['choices']));
                $restricciones_tecnicas[] = "Opciones disponibles: {$opciones}";
            }
            
            // Construir la línea completa con todas las instrucciones
            // Las instrucciones del campo ACF se muestran primero y de forma destacada
            if (!empty($instrucciones_campo)) {
                $linea_campo .= "\n  ⚠️ INSTRUCCIONES DEL CAMPO (RESPETAR ESTRICTAMENTE): " . implode(' ', $instrucciones_campo);
            }
            
            // Las restricciones técnicas se agregan después
            if (!empty($restricciones_tecnicas)) {
                $linea_campo .= "\n  Restricciones técnicas: " . implode('. ', $restricciones_tecnicas);
            }
            
            $prompt_campos .= $linea_campo . "\n";
        }
    }

    $fuente_prompt = get_fonts_search();

    $texto_fuentes = $fuente_prompt['prompt'];
    $texto_instrucciones_prompt = $fuente_prompt['instrucciones_prompt'];
    
    // Construir el prompt principal
    $prompt = "Eres un experto creador de contenido para landing pages.\n\n";
    $prompt .= "Necesito generar contenido para el módulo: {$modulo['label']}\n\n";
    $prompt .= "Título del Landing: {$titulo_landing}\n\n";
    
    // Agregar contexto adicional si existe
    if (!empty($contexto)) {
        $prompt .= "Contexto adicional: {$contexto}\n\n";
    }
    
    // Agregar temática si existe y no está vacío
    if (!empty($tematica) && is_array($tematica)) {
        $tematica_texto = implode(', ', $tematica);
        $prompt .= "TEMÁTICA A CONSIDERAR: {$tematica_texto}\n";
        $prompt .= "El contenido debe estar relacionado con estas temáticas y reflejar estos temas de manera relevante.\n\n";
    }
    
    // Agregar perfil de usuario si existe y no está vacío
    if (!empty($perfil_usuario) && is_array($perfil_usuario)) {
        $perfil_texto = implode(', ', $perfil_usuario);
        $prompt .= "PERFIL DEL USUARIO OBJETIVO: {$perfil_texto}\n";
        $prompt .= "El contenido debe estar dirigido a este perfil de usuario, usando un tono y lenguaje apropiado para ellos.\n\n";
    }
    
    // Agregar objetivo del usuario si existe y no está vacío
    if (!empty($objetivo_usuario) && is_array($objetivo_usuario)) {
        $objetivo_texto = implode(', ', $objetivo_usuario);
        $prompt .= "OBJETIVO DEL USUARIO: {$objetivo_texto}\n";
        $prompt .= "El contenido debe ayudar al usuario a alcanzar estos objetivos y ser relevante para sus necesidades.\n\n";
    }

    $prompt .= "=== POLÍTICA DE FUENTES Y VERACIDAD (CRÍTICO) ===\n\n";
    $prompt .= $texto_fuentes;
    $prompt .= $texto_instrucciones_prompt;
    $prompt .= "\n\n";
    
    $prompt .= "Campos que necesito completar:\n{$prompt_campos}\n";

    $prompt .= "INSTRUCCIONES GENERALES:\n";
    $prompt .= "1. RESPETA ESTRICTAMENTE todas las instrucciones específicas de cada campo tal como están escritas. Las instrucciones del campo pueden contener cualquier tipo de requisito, restricción o guía (límites de caracteres, formato específico, estilo de escritura, tono, estructura, etc.). Debes seguir estas instrucciones exactamente como están definidas, sin modificarlas ni interpretarlas libremente.\n";
    $prompt .= "2. Genera contenido relevante y de alta calidad para cada campo\n";
    $prompt .= "3. El contenido debe ser coherente con el título del landing y el contexto proporcionado\n";
    
    // Agregar instrucciones específicas según los parámetros de contexto
    $num_instruccion = 4;
    if (!empty($tematica)) {
        $prompt .= "{$num_instruccion}. El contenido debe estar alineado con la temática especificada\n";
        $num_instruccion++;
    }
    if (!empty($perfil_usuario)) {
        $prompt .= "{$num_instruccion}. El contenido debe estar dirigido al perfil de usuario especificado\n";
        $num_instruccion++;
    }
    if (!empty($objetivo_usuario)) {
        $prompt .= "{$num_instruccion}. El contenido debe ayudar a alcanzar los objetivos del usuario especificados\n";
        $num_instruccion++;
    }
    
    $prompt .= "{$num_instruccion}. Para campos de texto, genera contenido completo y bien estructurado, respetando los límites de caracteres especificados\n";
    $num_instruccion++;
    $prompt .= "{$num_instruccion}. Para campos de texto largo (textarea), genera contenido extenso y detallado, respetando los límites de caracteres\n";
    $num_instruccion++;
    $prompt .= "{$num_instruccion}. Para campos de imagen, proporciona una descripción detallada o términos de búsqueda que describan la imagen que se necesita (ejemplo: 'persona usando laptop en oficina moderna', 'icono de tecnología', etc.). Esta descripción se usará para buscar y descargar la imagen automáticamente\n";
    $num_instruccion++;
    $prompt .= "{$num_instruccion}. Para campos select/checkbox/radio, usa SOLO una de las opciones disponibles especificadas\n";
    $num_instruccion++;
    $prompt .= "{$num_instruccion}. Responde SOLO con un JSON válido donde cada clave es el 'name' del campo y el valor es el contenido generado\n";
    $num_instruccion++;
    $prompt .= "{$num_instruccion}. NO incluyas explicaciones fuera del JSON\n\n";
    $prompt .= "Ejemplo de formato JSON esperado:\n";
    $prompt .= "{\n";
    $prompt .= '  "nombre_campo_1": "contenido generado",\n';
    $prompt .= '  "nombre_campo_2": "contenido generado"\n';
    $prompt .= "}\n";
    
    // Usar prompt_modulo_1 de ACF como system prompt si existe
    $sistem_prompt_landing = get_field('prompt_modulo_1', 'option');
    if (empty($sistem_prompt_landing)) {
        $sistem_prompt_landing = 'Eres un experto creador de contenido web. Responde solo con JSON válido sin explicaciones adicionales.';
    }

    // Llamar a OpenAI
    $body = array(
        'model' => ticn_ia_modelo_chat(),
        'messages' => array(
            array('role' => 'system', 'content' => $sistem_prompt_landing),
            array('role' => 'user', 'content' => $prompt)
        ),
        'response_format' => array('type' => 'json_object'),
        'temperature' => 0.7
    );

    $response = wp_remote_post('https://api.openai.com/v1/chat/completions', array(
        'headers' => array(
            'Authorization' => 'Bearer ' . $api_key,
            'Content-Type' => 'application/json'
        ),
        'body' => json_encode($body),
        'timeout' => 60
    ));
    
    if (is_wp_error($response)) {
        return new WP_Error('api_error', 'Error al llamar a la API de OpenAI: ' . $response->get_error_message(), array('status' => 500));
    }
    
    $raw = json_decode(wp_remote_retrieve_body($response), true);
    
    if (!isset($raw['choices'][0]['message']['content'])) {
        return new WP_Error('invalid_response', 'Respuesta inválida de la API de OpenAI.', array('status' => 500));
    }

    if (isset($raw['usage']['total_tokens'])) {
        if (!registrar_consumo_tokens($raw['usage']['total_tokens'])) {
            return ['success' => false, 'error' => 'Se ha alcanzado el límite diario de tokens de OpenAI.'];
        }
    }
    
    $contenido_json = trim($raw['choices'][0]['message']['content']);
    
    // Limpiar posibles marcadores de código markdown
    $contenido_json = preg_replace('/^```json\s*/i', '', $contenido_json);
    $contenido_json = preg_replace('/^```\s*/i', '', $contenido_json);
    $contenido_json = preg_replace('/\s*```\s*$/i', '', $contenido_json);
    $contenido_json = trim($contenido_json);
    
    // Decodificar JSON
    $contenido_generado = json_decode($contenido_json, true);
    
    if (json_last_error() !== JSON_ERROR_NONE) {
        return new WP_Error('json_error', 'Error al decodificar JSON: ' . json_last_error_msg(), array('status' => 500));
    }
    
    if (empty($contenido_generado) || !is_array($contenido_generado)) {
        return new WP_Error('empty_content', 'No se generó contenido válido.', array('status' => 500));
    }
    
    // Procesar campos de imagen: buscar, descargar y añadir imágenes a WordPress
    // Buscar el campo de título en el módulo para usarlo como palabras clave para imágenes
    $titulo_modulo = '';
    if (!empty($modulo['sub_fields']) && is_array($modulo['sub_fields'])) {
        // Buscar campos comunes de título (titulo, title, titulo_modulo, etc.)
        $nombres_titulo_posibles = array('titulo', 'title', 'titulo_modulo', 'titulo_seccion', 'titulo_formulario', 'titulo_principal');
        
        foreach ($modulo['sub_fields'] as $sub_field) {
            $name_titulo = isset($sub_field['name']) ? strtolower($sub_field['name']) : '';
            if (in_array($name_titulo, $nombres_titulo_posibles) && isset($contenido_generado[$sub_field['name']])) {
                $titulo_modulo = trim($contenido_generado[$sub_field['name']]);
                ticn_ia_log('[Generación módulo IA] Título del módulo encontrado en campo ' . $sub_field['name'] . ': ' . $titulo_modulo);
                break;
            }
        }
        
        // Si no se encontró con nombres comunes, buscar cualquier campo de tipo texto que contenga "titulo" en el nombre
        if (empty($titulo_modulo)) {
            foreach ($modulo['sub_fields'] as $sub_field) {
                $name_titulo = isset($sub_field['name']) ? strtolower($sub_field['name']) : '';
                $tipo_titulo = isset($sub_field['type']) ? $sub_field['type'] : '';
                
                // Buscar campos de texto que contengan "titulo" en el nombre
                if (strpos($name_titulo, 'titulo') !== false && 
                    in_array($tipo_titulo, array('text', 'textarea', 'wysiwyg')) &&
                    isset($contenido_generado[$sub_field['name']])) {
                    $titulo_modulo = trim($contenido_generado[$sub_field['name']]);
                    ticn_ia_log('[Generación módulo IA] Título del módulo encontrado en campo ' . $sub_field['name'] . ': ' . $titulo_modulo);
                    break;
                }
            }
        }
    }
    
    // Si no se encontró título del módulo, usar el título del landing como fallback
    if (empty($titulo_modulo)) {
        $titulo_modulo = $titulo_landing;
        ticn_ia_log('[Generación módulo IA] No se encontró título del módulo, usando título del landing: ' . $titulo_modulo);
    }
    
    if (!empty($modulo['sub_fields']) && is_array($modulo['sub_fields'])) {
        foreach ($modulo['sub_fields'] as $sub_field) {
            $tipo = isset($sub_field['type']) ? $sub_field['type'] : 'text';
            $name = isset($sub_field['name']) ? $sub_field['name'] : '';
            
            // Si es un campo de imagen y hay contenido generado para este campo
            if ($tipo === 'image' && !empty($name) && isset($contenido_generado[$name])) {
                $descripcion_imagen = trim($contenido_generado[$name]);
                
                if (!empty($descripcion_imagen)) {
                    // Buscar imagen en la web usando la descripción generada por la IA
                    // Combinar descripción con título del módulo para mejor búsqueda
                    $query_busqueda = $descripcion_imagen . ' ' . $titulo_modulo;
                    ticn_ia_log('[Generación módulo IA] Buscando imagen con query: ' . $query_busqueda);
                    $url_imagen = buscar_imagen_en_web($query_busqueda);
                    
                    if ($url_imagen) {
                        // Descargar y añadir la imagen a WordPress
                        // Usar la descripción como alt text
                        $titulo_imagen = $titulo_modulo . ' - ' . $descripcion_imagen;
                        $imagen_info = descargar_y_añadir_imagen_wordpress($url_imagen, $titulo_imagen, $descripcion_imagen);
                        
                        if ($imagen_info && !empty($imagen_info['attachment_id'])) {
                            // Reemplazar la descripción con el attachment_id para el campo ACF
                            $contenido_generado[$name] = $imagen_info['attachment_id'];
                            ticn_ia_log('[Generación módulo IA] ✓ Imagen descargada y asignada al campo ' . $name);
                        } else {
                            // Si falla la descarga, dejar vacío (ACF espera attachment_id o vacío)
                            ticn_ia_log('[Generación módulo IA] Error al descargar imagen para campo ' . $name . ' - Descripción: ' . $descripcion_imagen);
                            $contenido_generado[$name] = '';
                        }
                    } else {
                        // Si no se encuentra imagen, dejar vacío
                        ticn_ia_log('[Generación módulo IA] No se encontró imagen para campo ' . $name . ' - Descripción: ' . $descripcion_imagen);
                        $contenido_generado[$name] = '';
                    }
                }
            }
        }
    }
    
    ticn_ia_log('=== DESPUÉS DE GENERAR CONTENIDO CON IA ===');
    ticn_ia_log('Repeaters con post_object detectados: ' . count($repeaters_con_post_object));
    ticn_ia_log('Campos post_object directos detectados: ' . count($campos_post_object));
    ticn_ia_log('Contenido generado keys: ' . implode(', ', array_keys($contenido_generado)));
    
    // Primero inicializar repeaters con post_object si están vacíos
    if (!empty($repeaters_con_post_object) && is_array($repeaters_con_post_object)) {
        ticn_ia_log('=== INICIALIZANDO REPEATERS CON POST_OBJECT ===');
        foreach ($repeaters_con_post_object as $repeater_field) {
            $repeater_name = isset($repeater_field['name']) ? $repeater_field['name'] : '';
            
            if (empty($repeater_name)) {
                ticn_ia_log('  Repeater sin nombre, saltando');
                continue;
            }
            
            ticn_ia_log('  Procesando repeater: ' . $repeater_name);
            $existe = isset($contenido_generado[$repeater_name]);
            $es_array = $existe && is_array($contenido_generado[$repeater_name]);
            $tiene_contenido = $es_array && !empty($contenido_generado[$repeater_name]);
            
            ticn_ia_log('    Existe: ' . ($existe ? 'Sí' : 'No'));
            ticn_ia_log('    Es array: ' . ($es_array ? 'Sí' : 'No'));
            ticn_ia_log('    Tiene contenido: ' . ($tiene_contenido ? 'Sí (' . count($contenido_generado[$repeater_name]) . ' filas)' : 'No'));
            
            // Si el repeater no existe o está vacío, inicializarlo con filas vacías
            if (!$existe || !$es_array || !$tiene_contenido) {
                // Generar 5 filas vacías para llenar con post_object
                $num_filas = 5;
                $contenido_generado[$repeater_name] = array();
                
                for ($i = 0; $i < $num_filas; $i++) {
                    $contenido_generado[$repeater_name][] = array();
                }
                
                ticn_ia_log('    ✓ INICIALIZADO repeater "' . $repeater_name . '" con ' . $num_filas . ' filas vacías');
            } else {
                ticn_ia_log('    Repeater "' . $repeater_name . '" ya tiene ' . count($contenido_generado[$repeater_name]) . ' filas');
            }
        }
    } else {
        ticn_ia_log('  No hay repeaters con post_object para inicializar');
    }
    
    // DETECTAR Y PROCESAR POSTS EXTERNOS PARA SWIPER_POSTS
    ticn_ia_log('=== DETECTANDO MÓDULO SWIPER_POSTS CON POSTS EXTERNOS ===');
    $es_swiper_posts = isset($modulo['name']) && $modulo['name'] === 'swiper_posts';
    $tipo_post_externo = false;
    
    if ($es_swiper_posts) {
        ticn_ia_log('  Módulo swiper_posts detectado, verificando tipo_post');
        // Verificar si existe el campo tipo_post en el contenido generado
        if (isset($contenido_generado['tipo_post'])) {
            $tipo_post_externo = $contenido_generado['tipo_post'] === 'Posts Externos';
            ticn_ia_log('    tipo_post: ' . $contenido_generado['tipo_post'] . ' - Es Posts Externos: ' . ($tipo_post_externo ? 'Sí' : 'No'));
        } else {
            ticn_ia_log('    tipo_post no encontrado en contenido generado, verificando sub_fields');
            // Buscar el campo tipo_post en los sub_fields
            foreach ($modulo['sub_fields'] as $sub_field) {
                if (isset($sub_field['name']) && $sub_field['name'] === 'tipo_post') {
                    // Usar el valor por defecto o Posts Externos por defecto para la IA
                    $tipo_post_externo = true;
                    $contenido_generado['tipo_post'] = 'Posts Externos';
                    ticn_ia_log('    Campo tipo_post encontrado, seteando a Posts Externos por defecto');
                    break;
                }
            }
        }

        // Forzando posts externos
        $tipo_post_externo = true;
    }
    
    // Si es swiper_posts con Posts Externos, obtener noticias externas
    if ($es_swiper_posts && $tipo_post_externo) {
        ticn_ia_log('  === OBTENIENDO NOTICIAS EXTERNAS PARA SWIPER_POSTS ===');
        
        // Preparar arrays de términos para el filtrado IA
        // Obtener términos completos desde la BD si es necesario
        $tecnologias_terminos = array();
        if (!empty($tecnologia)) {
            $tech_term = is_numeric($tecnologia) ? get_term_by('id', $tecnologia, 'tecnologia') : get_term_by('slug', $tecnologia, 'tecnologia');
            if ($tech_term && !is_wp_error($tech_term)) {
                $tecnologias_terminos[] = $tech_term;
            }
        }
        if (!empty($subtecnologia)) {
            foreach ($subtecnologia as $sub) {
                $sub_term = is_numeric($sub) ? get_term_by('id', $sub, 'tecnologia') : get_term_by('slug', $sub, 'tecnologia');
                if ($sub_term && !is_wp_error($sub_term)) {
                    $tecnologias_terminos[] = $sub_term;
                }
            }
        }
        
        // Parámetros para obtener noticias externas
        $params_noticias = array(
            'tecnologia' => $tecnologias_terminos,
            'nivel_de_complejidad' => $niveles_de_complejidad,
            'eje_estrategico' => $ejes_estrategicos,
            'tiempo_estimado_de_consumo' => $tiempos_de_consumo,
            'segmentacion_de_usuarios' => $perfil_usuario,
            'intencion_de_usuario' => !empty($intenciones_de_usuario) ? $intenciones_de_usuario : $objetivo_usuario,
            'contexto' => $contexto,
            'tematica' => $tematica,
            'limite' => 10,
            'cache_tiempo' => 3600,
            'api_key' => $api_key
        );
        
        ticn_ia_log('    Params: ' . print_r($params_noticias, true));
        
        // Obtener noticias externas
        $noticias_externas = obtener_noticias_externas($params_noticias);
        
        ticn_ia_log('    Noticias obtenidas: ' . count($noticias_externas));
        
        if (!empty($noticias_externas)) {
            // Construir el repeater posts_externos
            $posts_externos_data = array();
            
            foreach ($noticias_externas as $noticia) {
                // Descargar o buscar imagen
                $imagen_id = '';
                
                // OPCIÓN 1: Si la noticia trae imagen_url del RSS, intentar descargarla
                if (!empty($noticia['imagen_url'])) {
                    $titulo_imagen = 'Noticia externa - ' . $noticia['titulo'];
                    $imagen_info = descargar_y_añadir_imagen_wordpress($noticia['imagen_url'], $titulo_imagen, $noticia['titulo']);
                    
                    if ($imagen_info && !empty($imagen_info['attachment_id'])) {
                        $imagen_id = $imagen_info['attachment_id'];
                        ticn_ia_log('      ✓ Imagen del RSS descargada: ' . $noticia['titulo']);
                    } else {
                        ticn_ia_log('      ✗ Error al descargar imagen del RSS: ' . $noticia['titulo']);
                    }
                }
                
                // OPCIÓN 2: Si no hay imagen o falló la descarga, buscar una imagen relacionada
                if (empty($imagen_id)) {
                    ticn_ia_log('      🔍 Buscando imagen para noticia sin imagen: ' . substr($noticia['titulo'], 0, 60));
                    
                    // Construir query de búsqueda combinando título y descripción
                    $search_query = $noticia['titulo'];
                    if (!empty($noticia['descripcion'])) {
                        $search_query .= ' ' . substr($noticia['descripcion'], 0, 100);
                    }
                    
                    // Buscar imagen en la web
                    $url_imagen = buscar_imagen_en_web($search_query);
                    
                    if ($url_imagen) {
                        $titulo_imagen = 'Noticia externa - ' . $noticia['titulo'];
                        $imagen_info = descargar_y_añadir_imagen_wordpress($url_imagen, $titulo_imagen, $noticia['titulo']);
                        
                        if ($imagen_info && !empty($imagen_info['attachment_id'])) {
                            $imagen_id = $imagen_info['attachment_id'];
                            ticn_ia_log('      ✓ Imagen buscada y descargada: ' . $noticia['titulo']);
                        } else {
                            ticn_ia_log('      ✗ Error al descargar imagen buscada: ' . $noticia['titulo']);
                        }
                    } else {
                        ticn_ia_log('      ✗ No se encontró imagen para buscar: ' . $noticia['titulo']);
                    }
                }
                
                // Si aún no hay imagen, log final
                if (empty($imagen_id)) {
                    ticn_ia_log('      ⚠️ Noticia sin imagen final: ' . $noticia['titulo']);
                }
                
                // Estructura del repeater item (imagen, titulo, fuente)
                $post_externo_item = array(
                    'imagen' => $imagen_id, // attachment_id o vacío si realmente no se pudo obtener
                    'titulo' => $noticia['titulo'],
                    'fuente' => array(
                        'title' => $noticia['fuente_nombre'],
                        'url' => $noticia['url'],
                        'target' => '_blank'
                    )
                );
                
                $posts_externos_data[] = $post_externo_item;
            }
            
            // Asignar el repeater posts_externos al contenido generado
            $contenido_generado['posts_externos'] = $posts_externos_data;
            ticn_ia_log('    ✓ Repeater posts_externos creado con ' . count($posts_externos_data) . ' items');
            
            // Asegurarse de NO procesar el repeater 'posts' (posts internos)
            // Limpiar campos post_object relacionados para evitar procesamiento
            $campos_post_object_filtrados = array();
            foreach ($campos_post_object as $po_field) {
                if (isset($po_field['name']) && $po_field['name'] !== 'post') {
                    $campos_post_object_filtrados[] = $po_field;
                }
            }
            $campos_post_object = $campos_post_object_filtrados;

            $contenido_generado['tipo_post'] = 'Posts Externos';
            
            ticn_ia_log('    Campos post_object filtrados (excluidos posts internos): ' . count($campos_post_object));
        } else {
            ticn_ia_log('    ✗ No se obtuvieron noticias externas, módulo puede quedar vacío');
        }
    }
    
    // Procesar campos post_object: filtrar por categorías y seleccionar posts más adecuados
    ticn_ia_log('=== PROCESANDO POST_OBJECT DIRECTOS ===');
    if (!empty($campos_post_object) && is_array($campos_post_object)) {
        ticn_ia_log('  Total post_object directos: ' . count($campos_post_object));
        foreach ($campos_post_object as $sub_field) {
            $name = isset($sub_field['name']) ? $sub_field['name'] : '';
            
            if (empty($name)) {
                ticn_ia_log('    Post_object sin nombre, saltando');
                continue;
            }
            
            ticn_ia_log('  Procesando post_object directo: ' . $name);
            
            // Obtener configuración del campo antes de procesar
            $multiple = isset($sub_field['multiple']) && $sub_field['multiple'] == 1;
            
            // Procesar el campo post_object
            $posts_seleccionados = procesar_campo_post_object(
                $sub_field,
                $tecnologia,
                $subtecnologia,
                $tematica,
                $perfil_usuario,
                $objetivo_usuario,
                $contexto,
                $titulo_landing,
                $api_key,
                $posts_excluidos
            );
            
            ticn_ia_log('    Posts seleccionados para ' . $name . ': ' . print_r($posts_seleccionados, true));
            
            // Agregar los IDs de posts seleccionados al contenido generado
            if (!empty($posts_seleccionados)) {
                // Convertir a array si es un solo ID
                $posts_array = is_array($posts_seleccionados) ? $posts_seleccionados : array($posts_seleccionados);
                
                // Agregar posts asignados al rastreo del módulo
                foreach ($posts_array as $post_id) {
                    if (!in_array($post_id, $posts_asignados_modulo)) {
                        $posts_asignados_modulo[] = $post_id;
                    }
                }
                
                // Si el campo permite múltiples selecciones, usar array, sino usar el primer elemento
                if ($multiple) {
                    $contenido_generado[$name] = $posts_seleccionados;
                } else {
                    $contenido_generado[$name] = is_array($posts_seleccionados) ? $posts_seleccionados[0] : $posts_seleccionados;
                }
                ticn_ia_log('    ✓ Post_object ' . $name . ' actualizado con valor: ' . print_r($contenido_generado[$name], true));
            } else {
                // Si no se encontraron posts, dejar vacío
                $contenido_generado[$name] = $multiple ? array() : '';
                ticn_ia_log('    ✗ No se encontraron posts para ' . $name);
            }
        }
    } else {
        ticn_ia_log('  No hay post_object directos para procesar');
    }
    
    // Procesar repeaters con post_object dentro de forma recursiva
    ticn_ia_log('=== PROCESANDO REPEATERS CON POST_OBJECT (RECURSIVO) ===');
    ticn_ia_log('Contenido antes de procesar repeaters: ' . print_r(array_keys($contenido_generado), true));
    
    $resultado_repeaters = procesar_repeaters_con_post_object(
        $contenido_generado,
        $modulo['sub_fields'],
        $tecnologia,
        $subtecnologia,
        $tematica,
        $perfil_usuario,
        $objetivo_usuario,
        $contexto,
        $titulo_landing,
        $api_key,
        $posts_excluidos
    );
    
    $contenido_generado = $resultado_repeaters['contenido'];
    
    // Agregar posts asignados de repeaters al rastreo del módulo
    if (!empty($resultado_repeaters['posts_asignados'])) {
        foreach ($resultado_repeaters['posts_asignados'] as $post_id) {
            if (!in_array($post_id, $posts_asignados_modulo)) {
                $posts_asignados_modulo[] = $post_id;
            }
        }
    }
    
    // También extraer posts asignados directamente del contenido generado (por si acaso)
    foreach ($contenido_generado as $key => $value) {
        if ($key === 'posts_asignados') {
            continue; // Saltar la clave que agregaremos después
        }
        
        if (is_numeric($value) || is_int($value)) {
            if (!in_array($value, $posts_asignados_modulo)) {
                $posts_asignados_modulo[] = $value;
            }
        } elseif (is_array($value)) {
            // Si es un repeater o array de posts
            foreach ($value as $item) {
                if (is_numeric($item) || is_int($item)) {
                    if (!in_array($item, $posts_asignados_modulo)) {
                        $posts_asignados_modulo[] = $item;
                    }
                } elseif (is_array($item)) {
                    // Si es una fila de repeater
                    foreach ($item as $campo_valor) {
                        if (is_numeric($campo_valor) || is_int($campo_valor)) {
                            if (!in_array($campo_valor, $posts_asignados_modulo)) {
                                $posts_asignados_modulo[] = $campo_valor;
                            }
                        } elseif (is_array($campo_valor)) {
                            foreach ($campo_valor as $post_id) {
                                if (is_numeric($post_id) || is_int($post_id)) {
                                    if (!in_array($post_id, $posts_asignados_modulo)) {
                                        $posts_asignados_modulo[] = $post_id;
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
    }
    
    ticn_ia_log('=== FIN generar_contenido_modulo_ia ===');
    ticn_ia_log('Posts asignados en este módulo: ' . count($posts_asignados_modulo) . ' - IDs: ' . implode(', ', array_slice($posts_asignados_modulo, 0, 10)));
    
    // Agregar posts asignados al resultado para rastreo global
    $contenido_generado['posts_asignados'] = $posts_asignados_modulo;
    ticn_ia_log('Contenido final keys: ' . implode(', ', array_keys($contenido_generado)));
    foreach ($contenido_generado as $key => $value) {
        if (is_array($value)) {
            ticn_ia_log('  ' . $key . ': array con ' . count($value) . ' elementos');
            if (count($value) > 0 && is_array($value[0])) {
                ticn_ia_log('    Primera fila keys: ' . implode(', ', array_keys($value[0])));
            }
        } else {
            ticn_ia_log('  ' . $key . ': ' . (is_numeric($value) ? 'ID ' . $value : (empty($value) ? 'vacío' : 'texto')));
        }
    }
    
    return $contenido_generado;
}

/**
 * Procesa un campo post_object filtrando posts por categorías y seleccionando los más adecuados
 * 
 * @param array $sub_field Objeto del campo ACF post_object
 * @param string $tecnologia Tecnología principal
 * @param array $subtecnologia Array de subtecnologías
 * @param array $tematica Array de temáticas
 * @param array $perfil_usuario Array de perfiles de usuario
 * @param array $objetivo_usuario Array de objetivos de usuario
 * @param string $contexto Contexto adicional
 * @param string $titulo_landing Título del landing
 * @param string $api_key API key de OpenAI
 * @return array Array de IDs de posts seleccionados
 */
function procesar_campo_post_object($sub_field, $tecnologia, $subtecnologia, $tematica, $perfil_usuario, $objetivo_usuario, $contexto, $titulo_landing, $api_key, $posts_excluidos = array()) {
    // Obtener configuración del campo
    $post_types_campo = isset($sub_field['post_type']) ? $sub_field['post_type'] : array();
    $taxonomy_campo = isset($sub_field['taxonomy']) ? $sub_field['taxonomy'] : array();
    $multiple = isset($sub_field['multiple']) && $sub_field['multiple'] == 1;
    $field_name = isset($sub_field['name']) ? $sub_field['name'] : 'desconocido';
    
    ticn_ia_log('[Procesar post_object] Campo: ' . $field_name . ' - Post types configurados: ' . print_r($post_types_campo, true));
    
    // Validar y preparar post_types del campo ACF
    if (empty($post_types_campo)) {
        // Si está vacío, usar todos los post_types disponibles
        if (function_exists('acf_get_post_types')) {
            $post_types_campo = acf_get_post_types();
        } else {
            $post_types_campo = array('post', 'page');
        }
        ticn_ia_log('[Procesar post_object] Campo ' . $field_name . ' no tiene post_type configurado, usando todos los disponibles');
    }
    
    // Convertir a array si es string
    if (is_string($post_types_campo)) {
        $post_types_campo = array($post_types_campo);
    }
    
    // Validar que los post_types existen
    $post_types_validos = array();
    foreach ($post_types_campo as $post_type) {
        if (post_type_exists($post_type)) {
            $post_types_validos[] = $post_type;
        } else {
            ticn_ia_log('[Procesar post_object] Post type "' . $post_type . '" no existe para el campo ' . $field_name);
        }
    }
    
    if (empty($post_types_validos)) {
        ticn_ia_log('[Procesar post_object] No se encontraron post_types válidos para el campo ' . $field_name);
        return array();
    }
    
    ticn_ia_log('[Procesar post_object] Campo ' . $field_name . ' - Post types válidos: ' . print_r($post_types_validos, true));
    
    // Mapear taxonomías según cada post_type
    $post_type_taxonomy_map = array(
        'post' => 'category',
        'guia' => 'categoria-guia',
        'guia-o-manual-practi' => 'categoria-guia',
        'caso-de-exito' => 'categoria-casos-de-exito',
        'infografia' => 'categoria-infografia',
        'informe-o-estudio' => 'categoria-informe',
        'podcast' => 'categoria-podcast',
        'recurso' => 'categoria-recursos',
        'tendencia' => 'categoria-tendencia',
        'video' => 'categoria-video',
        'webinar' => 'categoria-webinar',
    );
    
    // Construir WP_Query con filtros
    ticn_ia_log('[Procesar post_object] Construyendo WP_Query para campo ' . $field_name);
    ticn_ia_log('[Procesar post_object] Tecnología: ' . ($tecnologia ? $tecnologia : 'ninguna'));
    ticn_ia_log('[Procesar post_object] Subtecnologías: ' . print_r($subtecnologia, true));
    ticn_ia_log('[Procesar post_object] Temática: ' . print_r($tematica, true));
    
    $tax_query = array('relation' => 'AND');
    
    // Función helper para determinar si un valor es term_id o slug
    $es_term_id = function($valor) {
        return is_numeric($valor) || (is_string($valor) && ctype_digit($valor));
    };
    
    // Filtrar por taxonomía tecnologia si existe
    if (!empty($tecnologia)) {
        // Determinar si es term_id o slug
        $es_id = $es_term_id($tecnologia);
        $field_tipo = $es_id ? 'term_id' : 'slug';
        $terms_value = $es_id ? intval($tecnologia) : sanitize_title($tecnologia);
        
        $tax_query[] = array(
            'taxonomy' => 'tecnologia',
            'field' => $field_tipo,
            'terms' => $terms_value,
            'operator' => 'IN'
        );
        ticn_ia_log('[Procesar post_object] Filtro tecnología agregado: ' . $terms_value . ' (tipo: ' . $field_tipo . ')');
    }
    
    // Filtrar por subtecnologías si existen
    if (!empty($subtecnologia) && is_array($subtecnologia)) {
        // Determinar si son term_ids o slugs
        $todos_son_ids = true;
        foreach ($subtecnologia as $sub) {
            if (!$es_term_id($sub)) {
                $todos_son_ids = false;
                break;
            }
        }
        
        $field_tipo = $todos_son_ids ? 'term_id' : 'slug';
        if ($todos_son_ids) {
            $subtecnologia_terms = array_map('intval', $subtecnologia);
        } else {
            $subtecnologia_terms = array_map('sanitize_title', $subtecnologia);
        }
        
        $tax_query[] = array(
            'taxonomy' => 'tecnologia',
            'field' => $field_tipo,
            'terms' => $subtecnologia_terms,
            'operator' => 'IN'
        );
        ticn_ia_log('[Procesar post_object] Filtro subtecnologías agregado: ' . print_r($subtecnologia_terms, true) . ' (tipo: ' . $field_tipo . ')');
    }
    
    // Filtrar por temática si existe (verificar si el post_type tiene esta taxonomía)
    if (!empty($tematica) && is_array($tematica)) {
        // Verificar si existe taxonomía 'tematica'
        if (taxonomy_exists('tematica')) {
            // Determinar si son term_ids o slugs
            $todos_son_ids = true;
            foreach ($tematica as $tem) {
                if (!$es_term_id($tem)) {
                    $todos_son_ids = false;
                    break;
                }
            }
            
            $field_tipo = $todos_son_ids ? 'term_id' : 'slug';
            if ($todos_son_ids) {
                $tematica_terms = array_map('intval', $tematica);
            } else {
                $tematica_terms = array_map('sanitize_title', $tematica);
            }
            
            $tax_query[] = array(
                'taxonomy' => 'tematica',
                'field' => $field_tipo,
                'terms' => $tematica_terms,
                'operator' => 'IN'
            );
            ticn_ia_log('[Procesar post_object] Filtro temática agregado: ' . print_r($tematica_terms, true) . ' (tipo: ' . $field_tipo . ')');
        } else {
            ticn_ia_log('[Procesar post_object] Taxonomía "tematica" no existe');
        }
    }
    
    // Verificar si hay filtros de taxonomía para aplicar
    $tiene_filtros_taxonomia = count($tax_query) > 1; // Más que solo 'relation'
    
    if (!$tiene_filtros_taxonomia) {
        ticn_ia_log('[Procesar post_object] ✗ No hay filtros de taxonomía disponibles para campo ' . $field_name);
        ticn_ia_log('[Procesar post_object] Retornando array vacío - El módulo será eliminado');
        return array();
    }
    
    // Excluir posts ya asignados en otros módulos
    if (!empty($posts_excluidos)) {
        ticn_ia_log('[Procesar post_object] Excluyendo ' . count($posts_excluidos) . ' posts ya asignados: ' . implode(', ', array_slice($posts_excluidos, 0, 10)));
    }
    
    // INTENTO 1: Buscar con relación AND (todos los filtros deben cumplirse)
    ticn_ia_log('[Procesar post_object] === INTENTO 1: Búsqueda con filtros AND ===');
    
    // Agregar aleatoriedad al ordenamiento inicial para variar resultados entre landings
    // Usar 'rand' con seed basado en título del landing para mantener consistencia dentro del mismo landing
    $seed_random = crc32($titulo_landing . $field_name . time()); // Agregar time() para variar entre generaciones
    srand($seed_random);
    
    $query_args_and = array(
        'post_type' => $post_types_validos,
        'post_status' => 'publish',
        'posts_per_page' => 50, // Limitar para no analizar demasiados
        'orderby' => 'rand', // Orden aleatorio para variar resultados
        'tax_query' => $tax_query, // Ya tiene 'relation' => 'AND'
    );
    
    // Agregar exclusión de posts ya asignados
    if (!empty($posts_excluidos)) {
        $query_args_and['post__not_in'] = $posts_excluidos;
    }
    
    ticn_ia_log('[Procesar post_object] Query args AND: ' . print_r($query_args_and, true));
    $query = new WP_Query($query_args_and);
    ticn_ia_log('[Procesar post_object] Query AND ejecutada - Posts encontrados: ' . $query->found_posts);
    
    // INTENTO 2: Si no hay resultados con AND, intentar con OR
    if (!$query->have_posts()) {
        ticn_ia_log('[Procesar post_object] ✗ No se encontraron posts con filtros AND');
        ticn_ia_log('[Procesar post_object] === INTENTO 2: Búsqueda con filtros OR ===');
        
        // Cambiar relación a OR
        $tax_query_or = $tax_query;
        $tax_query_or['relation'] = 'OR';
        
        // Usar seed diferente para variar aún más cuando se usa OR
        $seed_random_or = crc32($titulo_landing . $field_name . 'OR' . time());
        srand($seed_random_or);
        
        $query_args_or = array(
            'post_type' => $post_types_validos,
            'post_status' => 'publish',
            'posts_per_page' => 50, // Limitar para no analizar demasiados
            'orderby' => 'rand', // Orden aleatorio para variar resultados
            'tax_query' => $tax_query_or,
        );
        
        // Agregar exclusión de posts ya asignados
        if (!empty($posts_excluidos)) {
            $query_args_or['post__not_in'] = $posts_excluidos;
        }
        
        ticn_ia_log('[Procesar post_object] Query args OR: ' . print_r($query_args_or, true));
        $query = new WP_Query($query_args_or);
        ticn_ia_log('[Procesar post_object] Query OR ejecutada - Posts encontrados: ' . $query->found_posts);
        
        // INTENTO 3: Si aún no hay resultados, buscar por campos ACF
        if (!$query->have_posts()) {
            ticn_ia_log('[Procesar post_object] ✗ No se encontraron posts con filtros OR');
            ticn_ia_log('[Procesar post_object] === INTENTO 3: Búsqueda por campos ACF ===');
            
            // Verificar si hay valores en perfil_usuario para buscar por segmentacion_de_usuarios
            if (!empty($perfil_usuario) && is_array($perfil_usuario)) {
                ticn_ia_log('[Procesar post_object] Buscando por segmentacion_de_usuarios: ' . print_r($perfil_usuario, true));
                
                // INTENTO 3A: Buscar con AND (el post debe tener TODOS los valores)
                ticn_ia_log('[Procesar post_object] === INTENTO 3A: ACF con relación AND ===');
                $meta_query_and = array(
                    'relation' => 'AND'
                );
                
                foreach ($perfil_usuario as $perfil) {
                    // Buscar el valor en el campo serializado (puede estar como valor individual o en array)
                    $meta_query_and[] = array(
                        'key' => 'segmentacion_de_usuarios',
                        'value' => serialize($perfil),
                        'compare' => 'LIKE'
                    );
                }
                
                // Usar seed diferente para variar cuando se usa ACF
                $seed_random_acf = crc32($titulo_landing . $field_name . 'ACF' . time());
                srand($seed_random_acf);
                
                $query_args_acf_and = array(
                    'post_type' => $post_types_validos,
                    'post_status' => 'publish',
                    'posts_per_page' => 50,
                    'orderby' => 'rand', // Orden aleatorio para variar resultados
                    'meta_query' => $meta_query_and,
                );
                
                // Agregar exclusión de posts ya asignados
                if (!empty($posts_excluidos)) {
                    $query_args_acf_and['post__not_in'] = $posts_excluidos;
                }
                
                ticn_ia_log('[Procesar post_object] Query args ACF AND: ' . print_r($query_args_acf_and, true));
                $query = new WP_Query($query_args_acf_and);
                ticn_ia_log('[Procesar post_object] Query ACF AND ejecutada - Posts encontrados: ' . $query->found_posts);
                
                // INTENTO 3B: Si no hay resultados con AND, intentar con OR
                if (!$query->have_posts()) {
                    ticn_ia_log('[Procesar post_object] ✗ No se encontraron posts con ACF AND');
                    ticn_ia_log('[Procesar post_object] === INTENTO 3B: ACF con relación OR ===');
                    
                    $meta_query_or = array(
                        'relation' => 'OR'
                    );
                    
                    foreach ($perfil_usuario as $perfil) {
                        // Buscar el valor en el campo serializado (puede estar como valor individual o en array)
                        $meta_query_or[] = array(
                            'key' => 'segmentacion_de_usuarios',
                            'value' => serialize($perfil),
                            'compare' => 'LIKE'
                        );
                        // También buscar como valor directo (por si ACF lo guarda diferente)
                        $meta_query_or[] = array(
                            'key' => 'segmentacion_de_usuarios',
                            'value' => $perfil,
                            'compare' => '='
                        );
                    }
                    
                    // Usar seed diferente para variar cuando se usa ACF OR
                    $seed_random_acf_or = crc32($titulo_landing . $field_name . 'ACFOR' . time());
                    srand($seed_random_acf_or);
                    
                    $query_args_acf_or = array(
                        'post_type' => $post_types_validos,
                        'post_status' => 'publish',
                        'posts_per_page' => 50,
                        'orderby' => 'rand', // Orden aleatorio para variar resultados
                        'meta_query' => $meta_query_or,
                    );
                    
                    // Agregar exclusión de posts ya asignados
                    if (!empty($posts_excluidos)) {
                        $query_args_acf_or['post__not_in'] = $posts_excluidos;
                    }
                    
                    ticn_ia_log('[Procesar post_object] Query args ACF OR: ' . print_r($query_args_acf_or, true));
                    $query = new WP_Query($query_args_acf_or);
                    ticn_ia_log('[Procesar post_object] Query ACF OR ejecutada - Posts encontrados: ' . $query->found_posts);
                    
                    if (!$query->have_posts()) {
                        ticn_ia_log('[Procesar post_object] ✗✗✗ No se encontraron posts ni con taxonomías ni con ACF para campo ' . $field_name);
                        ticn_ia_log('[Procesar post_object] Retornando array vacío - El módulo será eliminado');
                        return array();
                    } else {
                        ticn_ia_log('[Procesar post_object] ✓ Encontrados ' . count($query->posts) . ' posts con filtros ACF OR');
                    }
                } else {
                    ticn_ia_log('[Procesar post_object] ✓ Encontrados ' . count($query->posts) . ' posts con filtros ACF AND');
                }
            } else {
                ticn_ia_log('[Procesar post_object] ✗✗ No hay valores en perfil_usuario para buscar por ACF');
                ticn_ia_log('[Procesar post_object] Retornando array vacío - El módulo será eliminado');
                return array();
            }
        } else {
            ticn_ia_log('[Procesar post_object] ✓ Encontrados ' . count($query->posts) . ' posts con filtros OR');
        }
    } else {
        ticn_ia_log('[Procesar post_object] ✓ Encontrados ' . count($query->posts) . ' posts con filtros AND');
    }
    
    ticn_ia_log('[Procesar post_object] Analizando ' . count($query->posts) . ' posts para campo ' . $field_name);
    
    // Analizar adecuación de cada post
    ticn_ia_log('[Procesar post_object] Iniciando análisis de adecuación para ' . count($query->posts) . ' posts');
    $posts_con_scores = array();
    $post_index = 0;
    
    foreach ($query->posts as $post) {
        $post_index++;
        ticn_ia_log('[Procesar post_object] Analizando post ' . $post_index . '/' . count($query->posts) . ': ID=' . $post->ID . ' - Título: ' . $post->post_title);
        
        $analisis = analizar_adecuacion_post_ia(
            $post->ID,
            $contexto,
            $titulo_landing,
            $tecnologia,
            $subtecnologia,
            $tematica,
            $perfil_usuario,
            $objetivo_usuario,
            $api_key
        );
        
        if (!is_wp_error($analisis) && isset($analisis['score'])) {
            $score = intval($analisis['score']);
            ticn_ia_log('[Procesar post_object] Post ID ' . $post->ID . ' - Score: ' . $score);
            $posts_con_scores[] = array(
                'post_id' => $post->ID,
                'score' => $score,
                'justificacion' => isset($analisis['justificacion']) ? $analisis['justificacion'] : ''
            );
        } else {
            // Si falla el análisis, asignar score mínimo para no perder el post
            $error_msg = is_wp_error($analisis) ? $analisis->get_error_message() : 'Error desconocido';
            ticn_ia_log('[Procesar post_object] ✗ Error analizando post ID ' . $post->ID . ': ' . $error_msg);
            $posts_con_scores[] = array(
                'post_id' => $post->ID,
                'score' => 0,
                'justificacion' => 'Error en análisis: ' . $error_msg
            );
        }
    }
    
    ticn_ia_log('[Procesar post_object] Análisis completado. Posts con scores: ' . count($posts_con_scores));
    
    // Ordenar por score (mayor a menor) primero
    usort($posts_con_scores, function($a, $b) {
        return $b['score'] - $a['score'];
    });
    
    // Agregar aleatoriedad: agrupar por rangos de score y mezclar dentro de cada rango
    // Esto asegura que posts con scores similares se seleccionen aleatoriamente
    $posts_agrupados_por_rango = array(
        'alto' => array(),      // 80-100
        'medio_alto' => array(), // 60-79
        'medio' => array(),      // 40-59
        'bajo' => array()        // 1-39
    );
    
    foreach ($posts_con_scores as $post_con_score) {
        $score = $post_con_score['score'];
        if ($score >= 80) {
            $posts_agrupados_por_rango['alto'][] = $post_con_score;
        } elseif ($score >= 60) {
            $posts_agrupados_por_rango['medio_alto'][] = $post_con_score;
        } elseif ($score >= 40) {
            $posts_agrupados_por_rango['medio'][] = $post_con_score;
        } elseif ($score > 0) {
            $posts_agrupados_por_rango['bajo'][] = $post_con_score;
        }
    }
    
    // Mezclar aleatoriamente dentro de cada rango
    shuffle($posts_agrupados_por_rango['alto']);
    shuffle($posts_agrupados_por_rango['medio_alto']);
    shuffle($posts_agrupados_por_rango['medio']);
    shuffle($posts_agrupados_por_rango['bajo']);
    
    // Reconstruir array manteniendo el orden de rangos pero aleatorio dentro de cada rango
    $posts_con_scores = array_merge(
        $posts_agrupados_por_rango['alto'],
        $posts_agrupados_por_rango['medio_alto'],
        $posts_agrupados_por_rango['medio'],
        $posts_agrupados_por_rango['bajo']
    );
    
    ticn_ia_log('[Procesar post_object] Posts ordenados por score y mezclados aleatoriamente dentro de rangos');
    ticn_ia_log('[Procesar post_object] Top 3 scores después de mezclar:');
    for ($i = 0; $i < min(3, count($posts_con_scores)); $i++) {
        ticn_ia_log('[Procesar post_object]   ' . ($i + 1) . '. Post ID ' . $posts_con_scores[$i]['post_id'] . ' - Score: ' . $posts_con_scores[$i]['score']);
    }
    
    // Seleccionar posts según configuración
    $posts_seleccionados = array();
    
    if ($multiple) {
        // Verificar si hay más de 2 post_types configurados
        $num_post_types = count($post_types_validos);
        
        if ($num_post_types > 2) {
            // Si hay más de 2 post_types, seleccionar máximo 2 posts por post_type
            ticn_ia_log('[Procesar post_object] Campo múltiple con ' . $num_post_types . ' post_types - Seleccionando máximo 2 posts por post_type');
            
            // Agrupar posts por post_type
            $posts_por_tipo = array();
            foreach ($posts_con_scores as $post_con_score) {
                $post_id = $post_con_score['post_id'];
                $post = get_post($post_id);
                
                if ($post && $post_con_score['score'] > 0) {
                    $post_type = $post->post_type;
                    
                    if (!isset($posts_por_tipo[$post_type])) {
                        $posts_por_tipo[$post_type] = array();
                    }
                    
                    // Solo agregar si aún no se han seleccionado 2 de este tipo
                    if (count($posts_por_tipo[$post_type]) < 2) {
                        $posts_por_tipo[$post_type][] = $post_id;
                    }
                }
            }
            
            // Combinar posts seleccionados de todos los tipos
            foreach ($posts_por_tipo as $post_type => $posts_del_tipo) {
                $posts_seleccionados = array_merge($posts_seleccionados, $posts_del_tipo);
                ticn_ia_log('[Procesar post_object]   Post type ' . $post_type . ': ' . count($posts_del_tipo) . ' posts seleccionados');
            }
            
            ticn_ia_log('[Procesar post_object] Total posts seleccionados: ' . count($posts_seleccionados) . ' (máximo 2 por cada uno de ' . $num_post_types . ' post_types)');
        } else {
            // Si hay 2 o menos post_types, seleccionar top 10 posts normalmente
            $limite = min(10, count($posts_con_scores));
            ticn_ia_log('[Procesar post_object] Campo múltiple con ' . $num_post_types . ' post_types - Seleccionando top ' . $limite . ' (máximo 10)');
            for ($i = 0; $i < $limite; $i++) {
                if ($posts_con_scores[$i]['score'] > 0) { // Solo incluir si tiene score positivo
                    $posts_seleccionados[] = $posts_con_scores[$i]['post_id'];
                    ticn_ia_log('[Procesar post_object]   ✓ Post ID ' . $posts_con_scores[$i]['post_id'] . ' seleccionado (score: ' . $posts_con_scores[$i]['score'] . ')');
                } else {
                    ticn_ia_log('[Procesar post_object]   ✗ Post ID ' . $posts_con_scores[$i]['post_id'] . ' descartado (score: 0)');
                }
            }
        }
    } else {
        // Seleccionar solo el mejor post
        ticn_ia_log('[Procesar post_object] Campo único - Seleccionando mejor post');
        if (!empty($posts_con_scores) && $posts_con_scores[0]['score'] > 0) {
            $posts_seleccionados[] = $posts_con_scores[0]['post_id'];
            ticn_ia_log('[Procesar post_object]   ✓ Post ID ' . $posts_con_scores[0]['post_id'] . ' seleccionado (score: ' . $posts_con_scores[0]['score'] . ')');
        } else {
            ticn_ia_log('[Procesar post_object]   ✗ No hay posts con score > 0');
        }
    }
    
    ticn_ia_log('[Procesar post_object] Total posts seleccionados para campo ' . $field_name . ': ' . count($posts_seleccionados));
    ticn_ia_log('[Procesar post_object] IDs seleccionados: ' . print_r($posts_seleccionados, true));
    
    return $posts_seleccionados;
}

/**
 * Obtiene posts filtrados para un repeater (una sola filtración para distribuir entre filas)
 * Similar a procesar_campo_post_object pero retorna todos los posts con scores para distribución
 * 
 * @param array $post_object_field Configuración del campo post_object
 * @param string $tecnologia Tecnología principal
 * @param array $subtecnologia Array de subtecnologías
 * @param array $tematica Array de temáticas
 * @param array $perfil_usuario Array de perfiles de usuario
 * @param array $objetivo_usuario Array de objetivos de usuario
 * @param string $contexto Contexto adicional
 * @param string $titulo_landing Título del landing
 * @param string $api_key API key de OpenAI
 * @return array Array de posts con estructura array('post_id' => X, 'score' => Y) ordenados por score
 */
function obtener_posts_filtrados_para_repeater($post_object_field, $tecnologia, $subtecnologia, $tematica, $perfil_usuario, $objetivo_usuario, $contexto, $titulo_landing, $api_key, $posts_excluidos = array()) {
    // Obtener configuración del campo
    $post_types_campo = isset($post_object_field['post_type']) ? $post_object_field['post_type'] : array();
    $field_name = isset($post_object_field['name']) ? $post_object_field['name'] : 'desconocido';
    
    ticn_ia_log('[Obtener posts para repeater] Campo: ' . $field_name);
    
    // Validar y preparar post_types del campo ACF
    if (empty($post_types_campo)) {
        if (function_exists('acf_get_post_types')) {
            $post_types_campo = acf_get_post_types();
        } else {
            $post_types_campo = array('post', 'page');
        }
    }
    
    // Convertir a array si es string
    if (is_string($post_types_campo)) {
        $post_types_campo = array($post_types_campo);
    }
    
    // Validar que los post_types existen
    $post_types_validos = array();
    foreach ($post_types_campo as $post_type) {
        if (post_type_exists($post_type)) {
            $post_types_validos[] = $post_type;
        }
    }
    
    if (empty($post_types_validos)) {
        ticn_ia_log('[Obtener posts para repeater] No se encontraron post_types válidos');
        return array();
    }
    
    // Construir tax_query con filtros
    $tax_query = array('relation' => 'AND');
    
    // Función helper para determinar si un valor es term_id o slug
    $es_term_id = function($valor) {
        return is_numeric($valor) || (is_string($valor) && ctype_digit($valor));
    };
    
    // Filtrar por taxonomía tecnologia si existe
    if (!empty($tecnologia)) {
        $es_id = $es_term_id($tecnologia);
        $field_tipo = $es_id ? 'term_id' : 'slug';
        $terms_value = $es_id ? intval($tecnologia) : sanitize_title($tecnologia);
        
        $tax_query[] = array(
            'taxonomy' => 'tecnologia',
            'field' => $field_tipo,
            'terms' => $terms_value,
            'operator' => 'IN'
        );
    }
    
    // Filtrar por subtecnologías si existen
    if (!empty($subtecnologia) && is_array($subtecnologia)) {
        $todos_son_ids = true;
        foreach ($subtecnologia as $sub) {
            if (!$es_term_id($sub)) {
                $todos_son_ids = false;
                break;
            }
        }
        
        $field_tipo = $todos_son_ids ? 'term_id' : 'slug';
        if ($todos_son_ids) {
            $subtecnologia_terms = array_map('intval', $subtecnologia);
        } else {
            $subtecnologia_terms = array_map('sanitize_title', $subtecnologia);
        }
        
        $tax_query[] = array(
            'taxonomy' => 'tecnologia',
            'field' => $field_tipo,
            'terms' => $subtecnologia_terms,
            'operator' => 'IN'
        );
    }
    
    // Filtrar por temática si existe
    if (!empty($tematica) && is_array($tematica)) {
        if (taxonomy_exists('tematica')) {
            $todos_son_ids = true;
            foreach ($tematica as $tem) {
                if (!$es_term_id($tem)) {
                    $todos_son_ids = false;
                    break;
                }
            }
            
            $field_tipo = $todos_son_ids ? 'term_id' : 'slug';
            if ($todos_son_ids) {
                $tematica_terms = array_map('intval', $tematica);
            } else {
                $tematica_terms = array_map('sanitize_title', $tematica);
            }
            
            $tax_query[] = array(
                'taxonomy' => 'tematica',
                'field' => $field_tipo,
                'terms' => $tematica_terms,
                'operator' => 'IN'
            );
        }
    }
    
    // Verificar si hay filtros de taxonomía
    $tiene_filtros_taxonomia = count($tax_query) > 1;
    
    if (!$tiene_filtros_taxonomia) {
        ticn_ia_log('[Obtener posts para repeater] ✗ No hay filtros de taxonomía disponibles');
        return array();
    }
    
    // Excluir posts ya asignados en otros módulos
    if (!empty($posts_excluidos)) {
        ticn_ia_log('[Obtener posts para repeater] Excluyendo ' . count($posts_excluidos) . ' posts ya asignados');
    }
    
    // INTENTO 1: Buscar con relación AND
    ticn_ia_log('[Obtener posts para repeater] === INTENTO 1: Búsqueda con filtros AND ===');
    
    // Agregar aleatoriedad al ordenamiento inicial
    $field_name_repeater = isset($post_object_field['name']) ? $post_object_field['name'] : 'repeater';
    $seed_random = crc32($titulo_landing . $field_name_repeater . time()); // Agregar time() para variar entre generaciones
    srand($seed_random);
    
    $query_args_and = array(
        'post_type' => $post_types_validos,
        'post_status' => 'publish',
        'posts_per_page' => 50,
        'orderby' => 'rand', // Orden aleatorio para variar resultados
        'tax_query' => $tax_query,
    );
    
    // Agregar exclusión de posts ya asignados
    if (!empty($posts_excluidos)) {
        $query_args_and['post__not_in'] = $posts_excluidos;
    }
    
    $query = new WP_Query($query_args_and);
    ticn_ia_log('[Obtener posts para repeater] Query AND - Posts encontrados: ' . $query->found_posts);
    
    // INTENTO 2: Si no hay resultados con AND, intentar con OR
    if (!$query->have_posts()) {
        ticn_ia_log('[Obtener posts para repeater] === INTENTO 2: Búsqueda con filtros OR ===');
        
        $tax_query_or = $tax_query;
        $tax_query_or['relation'] = 'OR';
        
            // Usar seed diferente para variar cuando se usa OR
            $seed_random_or = crc32($titulo_landing . $field_name_repeater . 'OR' . time());
            srand($seed_random_or);
        
        $query_args_or = array(
            'post_type' => $post_types_validos,
            'post_status' => 'publish',
            'posts_per_page' => 50,
            'orderby' => 'rand', // Orden aleatorio para variar resultados
            'tax_query' => $tax_query_or,
        );
        
        // Agregar exclusión de posts ya asignados
        if (!empty($posts_excluidos)) {
            $query_args_or['post__not_in'] = $posts_excluidos;
        }
        
        $query = new WP_Query($query_args_or);
        ticn_ia_log('[Obtener posts para repeater] Query OR - Posts encontrados: ' . $query->found_posts);
        
        // INTENTO 3: Si aún no hay resultados, buscar por campos ACF
        if (!$query->have_posts()) {
            ticn_ia_log('[Obtener posts para repeater] === INTENTO 3: Búsqueda por campos ACF ===');
            
            if (!empty($perfil_usuario) && is_array($perfil_usuario)) {
                // INTENTO 3A: Buscar con AND (el post debe tener TODOS los valores)
                ticn_ia_log('[Obtener posts para repeater] === INTENTO 3A: ACF con relación AND ===');
                $meta_query_and = array('relation' => 'AND');
                
                foreach ($perfil_usuario as $perfil) {
                    $meta_query_and[] = array(
                        'key' => 'segmentacion_de_usuarios',
                        'value' => serialize($perfil),
                        'compare' => 'LIKE'
                    );
                }
                
                // Usar seed diferente para variar cuando se usa ACF
                $seed_random_acf = crc32($titulo_landing . $field_name_repeater . 'ACF' . time());
                srand($seed_random_acf);
                
                $query_args_acf_and = array(
                    'post_type' => $post_types_validos,
                    'post_status' => 'publish',
                    'posts_per_page' => 50,
                    'orderby' => 'rand', // Orden aleatorio para variar resultados
                    'meta_query' => $meta_query_and,
                );
                
                // Agregar exclusión de posts ya asignados
                if (!empty($posts_excluidos)) {
                    $query_args_acf_and['post__not_in'] = $posts_excluidos;
                }
                
                $query = new WP_Query($query_args_acf_and);
                ticn_ia_log('[Obtener posts para repeater] Query ACF AND - Posts encontrados: ' . $query->found_posts);
                
                // INTENTO 3B: Si no hay resultados con AND, intentar con OR
                if (!$query->have_posts()) {
                    ticn_ia_log('[Obtener posts para repeater] ✗ No se encontraron posts con ACF AND');
                    ticn_ia_log('[Obtener posts para repeater] === INTENTO 3B: ACF con relación OR ===');
                    
                    $meta_query_or = array('relation' => 'OR');
                    
                    foreach ($perfil_usuario as $perfil) {
                        $meta_query_or[] = array(
                            'key' => 'segmentacion_de_usuarios',
                            'value' => serialize($perfil),
                            'compare' => 'LIKE'
                        );
                        $meta_query_or[] = array(
                            'key' => 'segmentacion_de_usuarios',
                            'value' => $perfil,
                            'compare' => '='
                        );
                    }
                    
                    // Usar seed diferente para variar cuando se usa ACF OR
                    $seed_random_acf_or = crc32($titulo_landing . $field_name_repeater . 'ACFOR' . time());
                    srand($seed_random_acf_or);
                    
                    $query_args_acf_or = array(
                        'post_type' => $post_types_validos,
                        'post_status' => 'publish',
                        'posts_per_page' => 50,
                        'orderby' => 'rand', // Orden aleatorio para variar resultados
                        'meta_query' => $meta_query_or,
                    );
                    
                    // Agregar exclusión de posts ya asignados
                    if (!empty($posts_excluidos)) {
                        $query_args_acf_or['post__not_in'] = $posts_excluidos;
                    }
                    
                    $query = new WP_Query($query_args_acf_or);
                    ticn_ia_log('[Obtener posts para repeater] Query ACF OR - Posts encontrados: ' . $query->found_posts);
                    
                    if (!$query->have_posts()) {
                        ticn_ia_log('[Obtener posts para repeater] ✗✗✗ No se encontraron posts en ningún intento');
                        return array();
                    } else {
                        ticn_ia_log('[Obtener posts para repeater] ✓ Encontrados posts con ACF OR');
                    }
                } else {
                    ticn_ia_log('[Obtener posts para repeater] ✓ Encontrados posts con ACF AND');
                }
            } else {
                ticn_ia_log('[Obtener posts para repeater] ✗ No hay valores en perfil_usuario para buscar por ACF');
                return array();
            }
        }
    }
    
    // Analizar posts en lotes para optimizar rendimiento
    ticn_ia_log('[Obtener posts para repeater] Analizando ' . count($query->posts) . ' posts en lotes');
    $posts_con_scores = array();
    
    // Dividir posts en lotes de 15 para análisis masivo
    $tamano_lote = 15;
    $lotes = array_chunk($query->posts, $tamano_lote);
    $total_lotes = count($lotes);
    
    ticn_ia_log('[Obtener posts para repeater] Dividiendo en ' . $total_lotes . ' lotes de máximo ' . $tamano_lote . ' posts');
    
    foreach ($lotes as $indice_lote => $posts_lote) {
        $num_lote = $indice_lote + 1;
        ticn_ia_log('[Obtener posts para repeater] Procesando lote ' . $num_lote . '/' . $total_lotes . ' (' . count($posts_lote) . ' posts)');
        
        $analisis_lote = analizar_adecuacion_posts_lote_ia(
            $posts_lote,
            $contexto,
            $titulo_landing,
            $tecnologia,
            $subtecnologia,
            $tematica,
            $perfil_usuario,
            $objetivo_usuario,
            $api_key
        );
        
        if (!is_wp_error($analisis_lote) && is_array($analisis_lote)) {
            foreach ($analisis_lote as $resultado) {
                if (isset($resultado['post_id']) && isset($resultado['score'])) {
                    $posts_con_scores[] = array(
                        'post_id' => intval($resultado['post_id']),
                        'score' => intval($resultado['score']),
                        'justificacion' => isset($resultado['justificacion']) ? $resultado['justificacion'] : ''
                    );
                }
            }
        } else {
            $error_msg = is_wp_error($analisis_lote) ? $analisis_lote->get_error_message() : 'Error desconocido';
            ticn_ia_log('[Obtener posts para repeater] ✗ Error analizando lote ' . $num_lote . ': ' . $error_msg);
            
            // Asignar score 0 a todos los posts del lote con error
            foreach ($posts_lote as $post) {
                $posts_con_scores[] = array(
                    'post_id' => $post->ID,
                    'score' => 0,
                    'justificacion' => 'Error en análisis de lote: ' . $error_msg
                );
            }
        }
    }
    
    ticn_ia_log('[Obtener posts para repeater] Análisis completado. Total posts con score: ' . count($posts_con_scores));
    
    // Ordenar por score (mayor a menor) primero
    usort($posts_con_scores, function($a, $b) {
        return $b['score'] - $a['score'];
    });
    
    // Filtrar solo posts con score positivo
    $posts_filtrados = array();
    foreach ($posts_con_scores as $post_con_score) {
        if ($post_con_score['score'] > 0) {
            $posts_filtrados[] = $post_con_score;
        }
    }
    
    // Agregar aleatoriedad: agrupar por rangos de score y mezclar dentro de cada rango
    $posts_agrupados_por_rango = array(
        'alto' => array(),      // 80-100
        'medio_alto' => array(), // 60-79
        'medio' => array(),      // 40-59
        'bajo' => array()        // 1-39
    );
    
    foreach ($posts_filtrados as $post_con_score) {
        $score = $post_con_score['score'];
        if ($score >= 80) {
            $posts_agrupados_por_rango['alto'][] = $post_con_score;
        } elseif ($score >= 60) {
            $posts_agrupados_por_rango['medio_alto'][] = $post_con_score;
        } elseif ($score >= 40) {
            $posts_agrupados_por_rango['medio'][] = $post_con_score;
        } else {
            $posts_agrupados_por_rango['bajo'][] = $post_con_score;
        }
    }
    
    // Mezclar aleatoriamente dentro de cada rango
    shuffle($posts_agrupados_por_rango['alto']);
    shuffle($posts_agrupados_por_rango['medio_alto']);
    shuffle($posts_agrupados_por_rango['medio']);
    shuffle($posts_agrupados_por_rango['bajo']);
    
    // Reconstruir array manteniendo el orden de rangos pero aleatorio dentro de cada rango
    $posts_filtrados = array_merge(
        $posts_agrupados_por_rango['alto'],
        $posts_agrupados_por_rango['medio_alto'],
        $posts_agrupados_por_rango['medio'],
        $posts_agrupados_por_rango['bajo']
    );
    
    ticn_ia_log('[Obtener posts para repeater] Posts ordenados por score y mezclados aleatoriamente dentro de rangos');
    
    // Si hay más de 2 post_types, limitar a máximo 2 posts por post_type
    $num_post_types = count($post_types_validos);
    if ($num_post_types > 2) {
        ticn_ia_log('[Obtener posts para repeater] Más de 2 post_types detectados (' . $num_post_types . ') - Limitando a máximo 2 posts por post_type');
        
        // Agrupar posts por post_type
        $posts_por_tipo = array();
        $posts_filtrados_por_tipo = array();
        
        foreach ($posts_filtrados as $post_con_score) {
            $post_id = $post_con_score['post_id'];
            $post = get_post($post_id);
            
            if ($post) {
                $post_type = $post->post_type;
                
                if (!isset($posts_por_tipo[$post_type])) {
                    $posts_por_tipo[$post_type] = array();
                }
                
                // Solo agregar si aún no se han seleccionado 2 de este tipo
                if (count($posts_por_tipo[$post_type]) < 2) {
                    $posts_por_tipo[$post_type][] = $post_con_score;
                    $posts_filtrados_por_tipo[] = $post_con_score;
                }
            }
        }
        
        // Log de distribución por tipo
        foreach ($posts_por_tipo as $post_type => $posts_del_tipo) {
            ticn_ia_log('[Obtener posts para repeater]   Post type ' . $post_type . ': ' . count($posts_del_tipo) . ' posts');
        }
        
        $posts_filtrados = $posts_filtrados_por_tipo;
        ticn_ia_log('[Obtener posts para repeater] Total posts después de limitar por tipo: ' . count($posts_filtrados));
    } else {
        ticn_ia_log('[Obtener posts para repeater] Total posts con score positivo: ' . count($posts_filtrados));
    }
    
    return $posts_filtrados;
}

/**
 * Analiza la adecuación de múltiples posts al contexto usando IA en una sola llamada
 * 
 * @param array $posts Array de objetos WP_Post a analizar
 * @param string $contexto Contexto del landing
 * @param string $titulo_landing Título del landing
 * @param string $tecnologia Tecnología principal
 * @param array $subtecnologia Array de subtecnologías
 * @param array $tematica Array de temáticas
 * @param array $perfil_usuario Array de perfiles de usuario
 * @param array $objetivo_usuario Array de objetivos de usuario
 * @param string $api_key API key de OpenAI
 * @return array|WP_Error Array de resultados con score y justificación para cada post o WP_Error si falla
 */
function analizar_adecuacion_posts_lote_ia($posts, $contexto, $titulo_landing, $tecnologia, $subtecnologia, $tematica, $perfil_usuario, $objetivo_usuario, $api_key) {
    if (empty($posts) || !is_array($posts)) {
        return new WP_Error('invalid_posts', 'No se proporcionaron posts para analizar.', array('status' => 400));
    }
    
    // Construir información de contexto del landing (común para todos los posts)
    $contexto_landing = "=== INFORMACIÓN DEL LANDING PAGE ===\n";
    $contexto_landing .= "Título: {$titulo_landing}\n";
    
    if (!empty($contexto)) {
        $contexto_landing .= "Contexto: {$contexto}\n";
    }
    
    if (!empty($tecnologia)) {
        $contexto_landing .= "Tecnología principal: {$tecnologia}\n";
    }
    
    if (!empty($subtecnologia) && is_array($subtecnologia)) {
        $contexto_landing .= "Subtecnologías: " . implode(', ', $subtecnologia) . "\n";
    }
    
    if (!empty($tematica) && is_array($tematica)) {
        $contexto_landing .= "Temáticas: " . implode(', ', $tematica) . "\n";
    }
    
    if (!empty($perfil_usuario) && is_array($perfil_usuario)) {
        $contexto_landing .= "Perfil de usuario objetivo: " . implode(', ', $perfil_usuario) . "\n";
    }
    
    if (!empty($objetivo_usuario) && is_array($objetivo_usuario)) {
        $contexto_landing .= "Objetivos del usuario: " . implode(', ', $objetivo_usuario) . "\n";
    }
    
    // Construir lista de posts a analizar
    $posts_info = "\n=== POSTS A ANALIZAR ===\n";
    $posts_info .= "Analiza los siguientes " . count($posts) . " posts:\n\n";
    
    $post_ids_map = array(); // Para mapear índices a IDs
    
    foreach ($posts as $indice => $post) {
        $post_id = is_object($post) ? $post->ID : $post;
        $post_obj = is_object($post) ? $post : get_post($post_id);
        
        if (!$post_obj) {
            continue;
        }
        
        $post_ids_map[$indice] = $post_id;
        
        // Obtener categorías/taxonomías asignadas
        $categorias_post = array();
        $taxonomies = get_object_taxonomies($post_obj->post_type);
        
        foreach ($taxonomies as $taxonomy) {
            $terms = get_the_terms($post_id, $taxonomy);
            if ($terms && !is_wp_error($terms)) {
                foreach ($terms as $term) {
                    $categorias_post[] = $term->name;
                }
            }
        }
        
        $categorias_texto = !empty($categorias_post) ? implode(', ', $categorias_post) : 'Sin categorías';
        
        $posts_info .= "POST #{$indice}:\n";
        $posts_info .= "  ID: {$post_id}\n";
        $posts_info .= "  Título: {$post_obj->post_title}\n";
        $posts_info .= "  Categorías: {$categorias_texto}\n";
        $posts_info .= "  Tipo: {$post_obj->post_type}\n\n";
    }
    
    // Construir prompt para OpenAI
    $prompt = "Eres un experto en análisis de contenido web.\n\n";
    $prompt .= "Necesito que evalúes qué tan adecuados son varios posts para un landing page específico basándote SOLO en el título y categorías de cada post.\n\n";
    $prompt .= $contexto_landing;
    $prompt .= $posts_info;
    $prompt .= "\n=== TAREA ===\n";
    $prompt .= "Para CADA post, evalúa qué tan adecuado es para el landing page descrito arriba.\n";
    $prompt .= "Considera:\n";
    $prompt .= "1. Relevancia temática\n";
    $prompt .= "2. Coherencia con el contexto del landing\n";
    $prompt .= "3. Alineación con la tecnología/temática objetivo\n";
    $prompt .= "4. Relevancia para el perfil y objetivos del usuario\n";
    $prompt .= "5. Calidad y pertinencia del contenido\n\n";
    $prompt .= "Responde SOLO con un JSON válido con este formato:\n";
    $prompt .= "{\n";
    $prompt .= '  "posts": [' . "\n";
    $prompt .= '    {' . "\n";
    $prompt .= '      "indice": 0,' . "\n";
    $prompt .= '      "post_id": 123,' . "\n";
    $prompt .= '      "score": 85,' . "\n";
    $prompt .= '      "justificacion": "Breve explicación"' . "\n";
    $prompt .= '    }' . "\n";
    $prompt .= '  ]' . "\n";
    $prompt .= "}\n\n";
    $prompt .= "El score debe ser un número del 0 al 100, donde:\n";
    $prompt .= "- 0-30: Poco adecuado\n";
    $prompt .= "- 31-60: Moderadamente adecuado\n";
    $prompt .= "- 61-80: Muy adecuado\n";
    $prompt .= "- 81-100: Extremadamente adecuado\n\n";
    $prompt .= "IMPORTANTE: Debes incluir TODOS los posts en la respuesta, en el mismo orden (#0, #1, #2, etc.).\n";
    
    // Llamar a OpenAI API
    $body = array(
        'model' => ticn_ia_modelo_chat(),
        'messages' => array(
            array('role' => 'system', 'content' => 'Eres un experto en análisis de contenido web. Responde solo con JSON válido sin explicaciones adicionales.'),
            array('role' => 'user', 'content' => $prompt)
        ),
        'response_format' => array('type' => 'json_object'),
        'temperature' => 0.3
    );
    
    $response = wp_remote_post('https://api.openai.com/v1/chat/completions', array(
        'headers' => array(
            'Authorization' => 'Bearer ' . $api_key,
            'Content-Type' => 'application/json'
        ),
        'body' => json_encode($body),
        'timeout' => 60 // Aumentado para análisis de múltiples posts
    ));
    
    if (is_wp_error($response)) {
        ticn_ia_log('[Analizar lote de posts] Error al llamar a OpenAI: ' . $response->get_error_message());
        return new WP_Error('api_error', 'Error al llamar a la API de OpenAI: ' . $response->get_error_message(), array('status' => 500));
    }
    
    $raw = json_decode(wp_remote_retrieve_body($response), true);
    
    if (!isset($raw['choices'][0]['message']['content'])) {
        ticn_ia_log('[Analizar lote de posts] Respuesta inválida de OpenAI');
        return new WP_Error('invalid_response', 'Respuesta inválida de la API de OpenAI.', array('status' => 500));
    }
    
    $contenido_json = trim($raw['choices'][0]['message']['content']);

    if (isset($raw['usage']['total_tokens'])) {
        if (!registrar_consumo_tokens($raw['usage']['total_tokens'])){
            return new WP_Error('token_limit', 'Se ha alcanzado el límite diario de tokens de OpenAI.', array('status' => 429));
        }
    }
    
    // Limpiar posibles marcadores de código markdown
    $contenido_json = preg_replace('/^```json\s*/i', '', $contenido_json);
    $contenido_json = preg_replace('/^```\s*/i', '', $contenido_json);
    $contenido_json = preg_replace('/\s*```\s*$/i', '', $contenido_json);
    $contenido_json = trim($contenido_json);
    
    // Decodificar JSON
    $resultado = json_decode($contenido_json, true);
    
    if (json_last_error() !== JSON_ERROR_NONE) {
        ticn_ia_log('[Analizar lote de posts] Error al decodificar JSON: ' . json_last_error_msg());
        ticn_ia_log('[Analizar lote de posts] JSON recibido: ' . $contenido_json);
        return new WP_Error('json_error', 'Error al decodificar JSON: ' . json_last_error_msg(), array('status' => 500));
    }
    
    if (empty($resultado) || !is_array($resultado) || !isset($resultado['posts']) || !is_array($resultado['posts'])) {
        ticn_ia_log('[Analizar lote de posts] Respuesta JSON inválida o sin array de posts');
        return new WP_Error('invalid_result', 'Respuesta JSON inválida o sin array de posts.', array('status' => 500));
    }
    
    // Procesar resultados
    $resultados_procesados = array();
    
    foreach ($resultado['posts'] as $post_resultado) {
        if (!isset($post_resultado['indice']) || !isset($post_resultado['score'])) {
            continue; // Saltar resultados incompletos
        }
        
        $indice = intval($post_resultado['indice']);
        
        // Validar que el índice existe en nuestro mapeo
        if (!isset($post_ids_map[$indice])) {
            continue;
        }
        
        $post_id = $post_ids_map[$indice];
        $score = intval($post_resultado['score']);
        $score = max(0, min(100, $score)); // Asegurar que esté entre 0 y 100
        
        $resultados_procesados[] = array(
            'post_id' => $post_id,
            'score' => $score,
            'justificacion' => isset($post_resultado['justificacion']) ? $post_resultado['justificacion'] : ''
        );
    }
    
    ticn_ia_log('[Analizar lote de posts] Procesados ' . count($resultados_procesados) . ' de ' . count($posts) . ' posts');
    
    return $resultados_procesados;
}


/**
 * Analiza la adecuación de un post al contexto usando IA
 * 
 * @param int $post_id ID del post a analizar
 * @param string $contexto Contexto del landing
 * @param string $titulo_landing Título del landing
 * @param string $tecnologia Tecnología principal
 * @param array $subtecnologia Array de subtecnologías
 * @param array $tematica Array de temáticas
 * @param array $perfil_usuario Array de perfiles de usuario
 * @param array $objetivo_usuario Array de objetivos de usuario
 * @param string $api_key API key de OpenAI
 * @return array|WP_Error Array con score y justificación o WP_Error si falla
 */
function analizar_adecuacion_post_ia($post_id, $contexto, $titulo_landing, $tecnologia, $subtecnologia, $tematica, $perfil_usuario, $objetivo_usuario, $api_key) {
    // Obtener información del post
    $post = get_post($post_id);
    
    if (!$post) {
        return new WP_Error('post_not_found', 'El post no existe.', array('status' => 404));
    }
    
    $titulo_post = $post->post_title;
    
    // Obtener categorías/taxonomías asignadas
    $categorias_post = array();
    $taxonomies = get_object_taxonomies($post->post_type);
    
    foreach ($taxonomies as $taxonomy) {
        $terms = get_the_terms($post_id, $taxonomy);
        if ($terms && !is_wp_error($terms)) {
            foreach ($terms as $term) {
                $categorias_post[] = $term->name;
            }
        }
    }
    
    $categorias_texto = !empty($categorias_post) ? implode(', ', $categorias_post) : 'Sin categorías';
    
    // Construir prompt para OpenAI
    $prompt = "Eres un experto en análisis de contenido web.\n\n";
    $prompt .= "Necesito que evalúes qué tan adecuado es un post para un landing page específico basándote SOLO en el título del post.\n\n";
    $prompt .= "=== INFORMACIÓN DEL LANDING PAGE ===\n";
    $prompt .= "Título: {$titulo_landing}\n";
    
    if (!empty($contexto)) {
        $prompt .= "Contexto: {$contexto}\n";
    }
    
    if (!empty($tecnologia)) {
        $prompt .= "Tecnología principal: {$tecnologia}\n";
    }
    
    if (!empty($subtecnologia) && is_array($subtecnologia)) {
        $prompt .= "Subtecnologías: " . implode(', ', $subtecnologia) . "\n";
    }
    
    if (!empty($tematica) && is_array($tematica)) {
        $prompt .= "Temáticas: " . implode(', ', $tematica) . "\n";
    }
    
    if (!empty($perfil_usuario) && is_array($perfil_usuario)) {
        $prompt .= "Perfil de usuario objetivo: " . implode(', ', $perfil_usuario) . "\n";
    }
    
    if (!empty($objetivo_usuario) && is_array($objetivo_usuario)) {
        $prompt .= "Objetivos del usuario: " . implode(', ', $objetivo_usuario) . "\n";
    }
    
    $prompt .= "\n=== INFORMACIÓN DEL POST ===\n";
    $prompt .= "Título: {$titulo_post}\n";
    $prompt .= "Categorías: {$categorias_texto}\n";
    
    $prompt .= "\n=== TAREA ===\n";
    $prompt .= "Evalúa qué tan adecuado es este post para el landing page descrito arriba.\n";
    $prompt .= "Considera:\n";
    $prompt .= "1. Relevancia temática\n";
    $prompt .= "2. Coherencia con el contexto del landing\n";
    $prompt .= "3. Alineación con la tecnología/temática objetivo\n";
    $prompt .= "4. Relevancia para el perfil y objetivos del usuario\n";
    $prompt .= "5. Calidad y pertinencia del contenido\n\n";
    $prompt .= "Responde SOLO con un JSON válido con este formato:\n";
    $prompt .= "{\n";
    $prompt .= '  "score": 85,\n';
    $prompt .= '  "justificacion": "Breve explicación de por qué este score"\n';
    $prompt .= "}\n";
    $prompt .= "\nEl score debe ser un número del 0 al 100, donde:\n";
    $prompt .= "- 0-30: Poco adecuado\n";
    $prompt .= "- 31-60: Moderadamente adecuado\n";
    $prompt .= "- 61-80: Muy adecuado\n";
    $prompt .= "- 81-100: Extremadamente adecuado\n";
    
    // Llamar a OpenAI API
    $body = array(
        'model' => ticn_ia_modelo_chat(),
        'messages' => array(
            array('role' => 'system', 'content' => 'Eres un experto en análisis de contenido web. Responde solo con JSON válido sin explicaciones adicionales.'),
            array('role' => 'user', 'content' => $prompt)
        ),
        'response_format' => array('type' => 'json_object'),
        'temperature' => 0.3
    );
    
    $response = wp_remote_post('https://api.openai.com/v1/chat/completions', array(
        'headers' => array(
            'Authorization' => 'Bearer ' . $api_key,
            'Content-Type' => 'application/json'
        ),
        'body' => json_encode($body),
        'timeout' => 30
    ));
    
    if (is_wp_error($response)) {
        ticn_ia_log('[Analizar adecuación post] Error al llamar a OpenAI: ' . $response->get_error_message());
        return new WP_Error('api_error', 'Error al llamar a la API de OpenAI: ' . $response->get_error_message(), array('status' => 500));
    }
    
    $raw = json_decode(wp_remote_retrieve_body($response), true);
    
    if (!isset($raw['choices'][0]['message']['content'])) {
        ticn_ia_log('[Analizar adecuación post] Respuesta inválida de OpenAI');
        return new WP_Error('invalid_response', 'Respuesta inválida de la API de OpenAI.', array('status' => 500));
    }
    
    $contenido_json = trim($raw['choices'][0]['message']['content']);

    if (isset($raw['usage']['total_tokens'])) {
        if (!registrar_consumo_tokens($raw['usage']['total_tokens'])){
            return ['success' => false, 'error' => 'Se ha alcanzado el límite diario de tokens de OpenAI.'];
        }
    }
    
    // Limpiar posibles marcadores de código markdown
    $contenido_json = preg_replace('/^```json\s*/i', '', $contenido_json);
    $contenido_json = preg_replace('/^```\s*/i', '', $contenido_json);
    $contenido_json = preg_replace('/\s*```\s*$/i', '', $contenido_json);
    $contenido_json = trim($contenido_json);
    
    // Decodificar JSON
    $resultado = json_decode($contenido_json, true);
    
    if (json_last_error() !== JSON_ERROR_NONE) {
        ticn_ia_log('[Analizar adecuación post] Error al decodificar JSON: ' . json_last_error_msg());
        return new WP_Error('json_error', 'Error al decodificar JSON: ' . json_last_error_msg(), array('status' => 500));
    }
    
    if (empty($resultado) || !is_array($resultado) || !isset($resultado['score'])) {
        ticn_ia_log('[Analizar adecuación post] Respuesta JSON inválida o sin score');
        return new WP_Error('invalid_result', 'Respuesta JSON inválida o sin score.', array('status' => 500));
    }
    
    // Validar y normalizar score
    $score = intval($resultado['score']);
    $score = max(0, min(100, $score)); // Asegurar que esté entre 0 y 100
    
    return array(
        'score' => $score,
        'justificacion' => isset($resultado['justificacion']) ? $resultado['justificacion'] : '',
        'post_id' => $post_id
    );
}

/**
 * Procesa recursivamente repeaters que contienen campos post_object
 * 
 * @param array $contenido_generado Contenido generado por la IA
 * @param array $sub_fields Array de sub_fields del módulo o repeater
 * @param string $tecnologia Tecnología principal
 * @param array $subtecnologia Array de subtecnologías
 * @param array $tematica Array de temáticas
 * @param array $perfil_usuario Array de perfiles de usuario
 * @param array $objetivo_usuario Array de objetivos de usuario
 * @param string $contexto Contexto adicional
 * @param string $titulo_landing Título del landing
 * @param string $api_key API key de OpenAI
 * @return array Contenido procesado con post_object llenos
 */
function procesar_repeaters_con_post_object($contenido_generado, $sub_fields, $tecnologia, $subtecnologia, $tematica, $perfil_usuario, $objetivo_usuario, $contexto, $titulo_landing, $api_key, $posts_excluidos = array()) {
    static $nivel = 0;
    $nivel++;
    $indent = str_repeat('  ', $nivel);
    
    ticn_ia_log($indent . '=== procesar_repeaters_con_post_object (nivel ' . $nivel . ') ===');
    ticn_ia_log($indent . 'Sub_fields count: ' . (is_array($sub_fields) ? count($sub_fields) : 0));
    ticn_ia_log($indent . 'Contenido keys disponibles: ' . implode(', ', array_keys($contenido_generado)));
    
    if (empty($sub_fields) || !is_array($sub_fields)) {
        ticn_ia_log($indent . 'No hay sub_fields, retornando contenido sin cambios');
        $nivel--;
        return array(
            'contenido' => $contenido_generado,
            'posts_asignados' => array()
        );
    }
    
    foreach ($sub_fields as $sub_field) {
        $tipo = isset($sub_field['type']) ? $sub_field['type'] : '';
        $name = isset($sub_field['name']) ? $sub_field['name'] : '';
        
        if (empty($name)) {
            ticn_ia_log($indent . 'Campo sin nombre, saltando');
            continue;
        }
        
        ticn_ia_log($indent . 'Procesando campo: ' . $name . ' - Tipo: ' . $tipo);
        
        // Para post_object, siempre procesar aunque no esté en contenido_generado
        // Para otros campos, solo procesar si están en contenido_generado
        if ($tipo !== 'post_object' && !isset($contenido_generado[$name])) {
            ticn_ia_log($indent . '  Campo ' . $name . ' no está en contenido_generado y no es post_object, saltando');
            continue;
        }
        
        // Inicializar campo si no existe (especialmente para post_object dentro de repeaters)
        if (!isset($contenido_generado[$name])) {
            $contenido_generado[$name] = '';
            ticn_ia_log($indent . '  Campo ' . $name . ' inicializado como vacío');
        }
        
        // Si es un repeater, procesar recursivamente
        if ($tipo === 'repeater') {
            ticn_ia_log($indent . '  Campo ' . $name . ' es REPEATER');
            $repeater_sub_fields = isset($sub_field['sub_fields']) ? $sub_field['sub_fields'] : array();
            ticn_ia_log($indent . '  Repeater tiene ' . count($repeater_sub_fields) . ' sub_fields');
            
            // Verificar si el repeater tiene post_object dentro
            $tiene_post_object = false;
            $post_object_field = null;
            foreach ($repeater_sub_fields as $repeater_sub_field) {
                $repeater_sub_tipo = isset($repeater_sub_field['type']) ? $repeater_sub_field['type'] : '';
                $repeater_sub_name = isset($repeater_sub_field['name']) ? $repeater_sub_field['name'] : '';
                ticn_ia_log($indent . '    Sub_field: ' . $repeater_sub_name . ' - Tipo: ' . $repeater_sub_tipo);
                
                if ($repeater_sub_tipo === 'post_object') {
                    $tiene_post_object = true;
                    $post_object_field = $repeater_sub_field;
                    ticn_ia_log($indent . '    ✓ Repeater tiene POST_OBJECT: ' . $repeater_sub_name);
                    break;
                }
            }
            
            $valor_repeater = isset($contenido_generado[$name]) ? $contenido_generado[$name] : null;
            $es_array = is_array($valor_repeater);
            $tiene_filas = $es_array && !empty($valor_repeater);
            
            ticn_ia_log($indent . '  Estado del repeater:');
            ticn_ia_log($indent . '    Existe: ' . (isset($contenido_generado[$name]) ? 'Sí' : 'No'));
            ticn_ia_log($indent . '    Es array: ' . ($es_array ? 'Sí' : 'No'));
            ticn_ia_log($indent . '    Tiene filas: ' . ($tiene_filas ? 'Sí (' . count($valor_repeater) . ')' : 'No'));
            
            // Si tiene post_object y el repeater está vacío o no existe, generar filas automáticamente
            if ($tiene_post_object && (!$es_array || !$tiene_filas)) {
                // Generar al menos 3-5 filas con post_object llenos
                $num_filas = 5;
                $contenido_generado[$name] = array();
                
                for ($i = 0; $i < $num_filas; $i++) {
                    $contenido_generado[$name][] = array();
                }
                
                ticn_ia_log($indent . '    ✓ INICIALIZADO repeater con ' . $num_filas . ' filas vacías');
            }
            
            // Si no es array, inicializarlo
            if (!is_array($contenido_generado[$name])) {
                $contenido_generado[$name] = array();
                ticn_ia_log($indent . '    Convertido a array vacío');
            }
            
            $total_filas = count($contenido_generado[$name]);
            ticn_ia_log($indent . '  Total filas del repeater: ' . $total_filas);
            
            // Si tiene post_object, hacer filtración única al inicio y distribuir posts
            if ($tiene_post_object && $post_object_field) {
                ticn_ia_log($indent . '  === FILTRACIÓN ÚNICA PARA REPEATER CON POST_OBJECT ===');
                
                // 1. Obtener pool de posts filtrados (UNA SOLA VEZ)
                $posts_pool = obtener_posts_filtrados_para_repeater(
                    $post_object_field,
                    $tecnologia,
                    $subtecnologia,
                    $tematica,
                    $perfil_usuario,
                    $objetivo_usuario,
                    $contexto,
                    $titulo_landing,
                    $api_key,
                    $posts_excluidos
                );
                
                ticn_ia_log($indent . '  Posts obtenidos en pool: ' . count($posts_pool));
                
                if (empty($posts_pool)) {
                    ticn_ia_log($indent . '  ✗ No se encontraron posts, repeater quedará vacío');
                } else {
                    // 2. Obtener configuración del post_object
                    $multiple = isset($post_object_field['multiple']) && $post_object_field['multiple'] == 1;
                    $post_object_name = isset($post_object_field['name']) ? $post_object_field['name'] : '';
                    $max_posts_por_fila = $multiple ? 10 : 1; // Máximo 10 si es múltiple, 1 si es único
                    
                    ticn_ia_log($indent . '  Configuración post_object:');
                    ticn_ia_log($indent . '    Nombre: ' . $post_object_name);
                    ticn_ia_log($indent . '    Múltiple: ' . ($multiple ? 'Sí' : 'No'));
                    ticn_ia_log($indent . '    Max posts por fila: ' . $max_posts_por_fila);
                    
                    // 3. Calcular distribución para TODAS las filas
                    $indice_post = 0;
                    $total_posts_disponibles = count($posts_pool);
                    
                    // 4. Asignar posts a TODAS las filas del repeater de una vez
                    foreach ($contenido_generado[$name] as $fila_index => $fila) {
                        if (!is_array($fila)) {
                            $contenido_generado[$name][$fila_index] = array();
                            $fila = array();
                        }
                        
                        // Calcular cuántos posts asignar a esta fila
                        $posts_para_fila = array();
                        $posts_asignados = 0;
                        
                        while ($posts_asignados < $max_posts_por_fila && $indice_post < $total_posts_disponibles) {
                            $posts_para_fila[] = $posts_pool[$indice_post]['post_id'];
                            $indice_post++;
                            $posts_asignados++;
                        }
                        
                        // Asignar posts a la fila
                        if (!empty($posts_para_fila)) {
                            if ($multiple) {
                                $contenido_generado[$name][$fila_index][$post_object_name] = $posts_para_fila;
                            } else {
                                $contenido_generado[$name][$fila_index][$post_object_name] = $posts_para_fila[0];
                            }
                            
                            // Agregar posts asignados a posts_excluidos para evitar duplicados
                            foreach ($posts_para_fila as $post_id) {
                                if (!in_array($post_id, $posts_excluidos)) {
                                    $posts_excluidos[] = $post_id;
                                }
                            }
                            
                            ticn_ia_log($indent . '    Fila ' . ($fila_index + 1) . ': Asignados ' . count($posts_para_fila) . ' posts');
                        } else {
                            ticn_ia_log($indent . '    Fila ' . ($fila_index + 1) . ': Sin posts asignados (pool agotado)');
                        }
                    }
                    
                    ticn_ia_log($indent . '  ✓ Distribución completada. Posts asignados: ' . $indice_post . ' de ' . $total_posts_disponibles);
                }
            }
            
            $filas_procesadas = array();
            ticn_ia_log($indent . '  Procesando ' . $total_filas . ' filas del repeater para otros campos');
            
            // Procesar cada fila del repeater para otros campos (no post_object)
            foreach ($contenido_generado[$name] as $fila_index => $fila) {
                ticn_ia_log($indent . '  --- Fila ' . ($fila_index + 1) . ' de ' . $total_filas . ' ---');
                
                if (!is_array($fila)) {
                    $fila = array();
                    ticn_ia_log($indent . '    Fila no era array, convertida a array vacío');
                }
                
                ticn_ia_log($indent . '    Fila antes de procesar: ' . print_r($fila, true));
                
                // Si el post_object ya fue asignado en la distribución, crear una copia de sub_fields sin el post_object
                $sub_fields_para_procesar = $repeater_sub_fields;
                if ($tiene_post_object && $post_object_field) {
                    $post_object_name = isset($post_object_field['name']) ? $post_object_field['name'] : '';
                    // Filtrar el post_object de los sub_fields para que no se procese nuevamente
                    $sub_fields_para_procesar = array_filter($repeater_sub_fields, function($sub_field) use ($post_object_name) {
                        return isset($sub_field['name']) && $sub_field['name'] !== $post_object_name;
                    });
                    $sub_fields_para_procesar = array_values($sub_fields_para_procesar); // Reindexar
                    ticn_ia_log($indent . '    Post_object ya asignado, procesando solo otros campos (' . count($sub_fields_para_procesar) . ' campos)');
                }
                
                $resultado_fila = procesar_repeaters_con_post_object(
                    $fila,
                    $sub_fields_para_procesar,
                    $tecnologia,
                    $subtecnologia,
                    $tematica,
                    $perfil_usuario,
                    $objetivo_usuario,
                    $contexto,
                    $titulo_landing,
                    $api_key,
                    $posts_excluidos
                );
                
                $fila_procesada = $resultado_fila['contenido'];
                
                // Agregar posts asignados de la fila al rastreo
                if (!empty($resultado_fila['posts_asignados'])) {
                    foreach ($resultado_fila['posts_asignados'] as $post_id) {
                        if (!in_array($post_id, $posts_excluidos)) {
                            $posts_excluidos[] = $post_id;
                        }
                    }
                }
                
                ticn_ia_log($indent . '    Fila después de procesar: ' . print_r($fila_procesada, true));
                
                // Verificar si la fila tiene contenido válido
                $fila_valida = false;
                $tiene_post_object = false;
                $post_object_valido = false;
                
                // Primero verificar si hay post_object en los sub_fields
                foreach ($repeater_sub_fields as $repeater_sub_field) {
                    $repeater_sub_tipo = isset($repeater_sub_field['type']) ? $repeater_sub_field['type'] : '';
                    if ($repeater_sub_tipo === 'post_object') {
                        $tiene_post_object = true;
                        break;
                    }
                }
                
                // Si hay post_object, la fila solo es válida si tiene post_object con valor
                if ($tiene_post_object) {
                    foreach ($repeater_sub_fields as $repeater_sub_field) {
                        $repeater_sub_name = isset($repeater_sub_field['name']) ? $repeater_sub_field['name'] : '';
                        $repeater_sub_tipo = isset($repeater_sub_field['type']) ? $repeater_sub_field['type'] : '';
                        
                        if ($repeater_sub_tipo === 'post_object' && !empty($repeater_sub_name)) {
                            $valor_post_object = isset($fila_procesada[$repeater_sub_name]) ? $fila_procesada[$repeater_sub_name] : '';
                            
                            // Verificar que tenga un valor válido (ID numérico o array de IDs)
                            $es_valido = false;
                            if (!empty($valor_post_object)) {
                                if (is_numeric($valor_post_object) || is_int($valor_post_object)) {
                                    $es_valido = true;
                                } elseif (is_array($valor_post_object) && !empty($valor_post_object)) {
                                    $es_valido = true;
                                }
                            }
                            
                            if ($es_valido) {
                                $post_object_valido = true;
                                $fila_valida = true;
                                break;
                            }
                        }
                    }
                } else {
                    // Si no hay post_object, la fila es válida si tiene cualquier contenido no vacío
                    foreach ($fila_procesada as $campo_valor) {
                        if ($campo_valor !== '' && $campo_valor !== null && $campo_valor !== array()) {
                            $fila_valida = true;
                            break;
                        }
                    }
                }
                
                // Solo agregar filas válidas
                ticn_ia_log($indent . '    Fila válida: ' . ($fila_valida ? 'SÍ' : 'NO'));
                if ($fila_valida) {
                    $filas_procesadas[] = $fila_procesada;
                    ticn_ia_log($indent . '    ✓ Fila agregada a filas_procesadas');
                } else {
                    ticn_ia_log($indent . '    ✗ Fila descartada (sin contenido válido)');
                }
            }
            
            // Actualizar el repeater con solo las filas válidas
            ticn_ia_log($indent . '  Total filas válidas: ' . count($filas_procesadas) . ' de ' . $total_filas);
            
            // Si el repeater tiene post_object y quedó vacío, eliminar el repeater completamente
            if ($tiene_post_object && empty($filas_procesadas)) {
                ticn_ia_log($indent . '  ✗✗ Repeater ' . $name . ' quedó vacío (tenía post_object pero ninguna fila válida)');
                ticn_ia_log($indent . '  Eliminando repeater ' . $name . ' del contenido');
                unset($contenido_generado[$name]);
            } else {
                $contenido_generado[$name] = $filas_procesadas;
                ticn_ia_log($indent . '  ✓ Repeater ' . $name . ' actualizado con ' . count($filas_procesadas) . ' filas');
            }
        }
        // Si es un post_object directo (dentro de un repeater o no), procesarlo solo si no tiene valor válido
        elseif ($tipo === 'post_object') {
            ticn_ia_log($indent . '  Campo ' . $name . ' es POST_OBJECT');
            
            // Verificar si ya tiene un valor válido (puede haber sido asignado en distribución de repeater)
            $valor_actual = isset($contenido_generado[$name]) ? $contenido_generado[$name] : '';
            
            ticn_ia_log($indent . '    Valor actual: ' . print_r($valor_actual, true));
            ticn_ia_log($indent . '    Es numérico: ' . (is_numeric($valor_actual) ? 'Sí' : 'No'));
            ticn_ia_log($indent . '    Es array: ' . (is_array($valor_actual) ? 'Sí' : 'No'));
            ticn_ia_log($indent . '    Está vacío: ' . (empty($valor_actual) ? 'Sí' : 'No'));
            
            // Verificar si ya tiene un valor válido (numérico o array de IDs)
            $tiene_valor_valido = false;
            if (!empty($valor_actual)) {
                if (is_numeric($valor_actual) || is_int($valor_actual)) {
                    $tiene_valor_valido = true;
                } elseif (is_array($valor_actual) && !empty($valor_actual)) {
                    // Verificar que todos los elementos sean numéricos
                    $todos_numericos = true;
                    foreach ($valor_actual as $val) {
                        if (!is_numeric($val) && !is_int($val)) {
                            $todos_numericos = false;
                            break;
                        }
                    }
                    $tiene_valor_valido = $todos_numericos;
                }
            }
            
            ticn_ia_log($indent . '    Tiene valor válido: ' . ($tiene_valor_valido ? 'SÍ' : 'NO'));
            
            // Solo procesar si no tiene valor válido (no fue asignado previamente en distribución)
            if (!$tiene_valor_valido) {
                $post_types_campo = isset($sub_field['post_type']) ? $sub_field['post_type'] : 'ninguno';
                ticn_ia_log($indent . '    Procesando post_object: ' . $name);
                ticn_ia_log($indent . '    Post types configurados: ' . print_r($post_types_campo, true));
                
                $posts_seleccionados = procesar_campo_post_object(
                    $sub_field,
                    $tecnologia,
                    $subtecnologia,
                    $tematica,
                    $perfil_usuario,
                    $objetivo_usuario,
                    $contexto,
                    $titulo_landing,
                    $api_key,
                    $posts_excluidos
                );
                
                ticn_ia_log($indent . '    Posts seleccionados: ' . print_r($posts_seleccionados, true));
                
                if (!empty($posts_seleccionados)) {
                    $multiple = isset($sub_field['multiple']) && $sub_field['multiple'] == 1;
                    if ($multiple) {
                        $contenido_generado[$name] = $posts_seleccionados;
                    } else {
                        $contenido_generado[$name] = is_array($posts_seleccionados) ? $posts_seleccionados[0] : $posts_seleccionados;
                    }
                    ticn_ia_log($indent . '    ✓ Post_object ' . $name . ' actualizado con valor: ' . print_r($contenido_generado[$name], true));
                } else {
                    // Si no se encontraron posts, dejar vacío
                    $multiple = isset($sub_field['multiple']) && $sub_field['multiple'] == 1;
                    $contenido_generado[$name] = $multiple ? array() : '';
                    ticn_ia_log($indent . '    ✗ No se encontraron posts para ' . $name);
                }
            } else {
                ticn_ia_log($indent . '    Post_object ' . $name . ' ya tiene valor válido (asignado previamente), saltando procesamiento');
            }
        }
    }
    
    $nivel--;
    ticn_ia_log($indent . '=== FIN procesar_repeaters_con_post_object (nivel ' . ($nivel + 1) . ') ===');
    ticn_ia_log($indent . 'Retornando contenido con keys: ' . implode(', ', array_keys($contenido_generado)));
    
    // Extraer posts asignados del contenido para rastreo
    $posts_asignados_repeaters = array();
    
    // Recopilar posts asignados de posts_excluidos que fueron agregados durante el procesamiento
    // Estos son posts que se asignaron en este nivel pero no estaban en el array inicial
    $posts_nuevos_en_este_nivel = array_diff($posts_excluidos, array());
    
    foreach ($contenido_generado as $key => $value) {
        if (is_array($value)) {
            // Si es un repeater, buscar post_objects dentro
            foreach ($value as $fila) {
                if (is_array($fila)) {
                    foreach ($fila as $campo_valor) {
                        if (is_numeric($campo_valor) || is_int($campo_valor)) {
                            if (!in_array($campo_valor, $posts_asignados_repeaters)) {
                                $posts_asignados_repeaters[] = $campo_valor;
                            }
                        } elseif (is_array($campo_valor)) {
                            foreach ($campo_valor as $post_id) {
                                if (is_numeric($post_id) || is_int($post_id)) {
                                    if (!in_array($post_id, $posts_asignados_repeaters)) {
                                        $posts_asignados_repeaters[] = $post_id;
                                    }
                                }
                            }
                        }
                    }
                }
            }
        } elseif (is_numeric($value) || is_int($value)) {
            // Si es un post_object directo
            if (!in_array($value, $posts_asignados_repeaters)) {
                $posts_asignados_repeaters[] = $value;
            }
        } elseif (is_array($value) && !empty($value)) {
            // Si es un array de posts
            foreach ($value as $post_id) {
                if (is_numeric($post_id) || is_int($post_id)) {
                    if (!in_array($post_id, $posts_asignados_repeaters)) {
                        $posts_asignados_repeaters[] = $post_id;
                    }
                }
            }
        }
    }
    
    ticn_ia_log($indent . 'Posts asignados en repeaters: ' . count($posts_asignados_repeaters));
    
    return array(
        'contenido' => $contenido_generado,
        'posts_asignados' => $posts_asignados_repeaters
    );
}

/**
 * Valida que un módulo tenga contenido válido antes de agregarlo al flexible content
 * 
 * @param array $contenido_modulo Contenido generado para el módulo
 * @param array $modulo Información del módulo con sus sub_fields
 * @return bool True si el módulo tiene contenido válido, False si debe eliminarse
 */
function validar_modulo_tiene_contenido($contenido_modulo, $modulo) {
    ticn_ia_log('[Validar módulo] === INICIO validar_modulo_tiene_contenido ===');
    ticn_ia_log('[Validar módulo] Módulo: ' . (isset($modulo['name']) ? $modulo['name'] : 'sin nombre'));
    
    if (empty($contenido_modulo) || !is_array($contenido_modulo)) {
        ticn_ia_log('[Validar módulo] ✗ Contenido vacío o no es array');
        return false;
    }
    
    ticn_ia_log('[Validar módulo] Contenido keys: ' . implode(', ', array_keys($contenido_modulo)));
    
    // Si no tiene sub_fields, validar que tenga al menos algún contenido
    if (empty($modulo['sub_fields']) || !is_array($modulo['sub_fields'])) {
        $tiene_contenido = !empty($contenido_modulo);
        ticn_ia_log('[Validar módulo] Sin sub_fields - Tiene contenido: ' . ($tiene_contenido ? 'Sí' : 'No'));
        return $tiene_contenido;
    }
    
    $tiene_contenido_valido = false;
    $repeaters_vacios = array();
    $post_objects_vacios = array();
    
    foreach ($modulo['sub_fields'] as $sub_field) {
        $tipo = isset($sub_field['type']) ? $sub_field['type'] : '';
        $name = isset($sub_field['name']) ? $sub_field['name'] : '';
        
        ticn_ia_log('[Validar módulo] Validando campo: ' . $name . ' - Tipo: ' . $tipo);
        
        if (empty($name)) {
            continue;
        }
        
        // Si el campo no existe en contenido_modulo, verificar si es crítico
        if (!isset($contenido_modulo[$name])) {
            // Si es un repeater con post_object o un post_object directo, es crítico
            if ($tipo === 'repeater') {
                $repeater_sub_fields = isset($sub_field['sub_fields']) ? $sub_field['sub_fields'] : array();
                foreach ($repeater_sub_fields as $repeater_sub_field) {
                    $repeater_sub_tipo = isset($repeater_sub_field['type']) ? $repeater_sub_field['type'] : '';
                    if ($repeater_sub_tipo === 'post_object') {
                        $repeaters_vacios[] = $name;
                        ticn_ia_log('[Validar módulo] ✗ Repeater ' . $name . ' no existe y tiene post_object');
                        break;
                    }
                }
            } elseif ($tipo === 'post_object') {
                $post_objects_vacios[] = $name;
                ticn_ia_log('[Validar módulo] ✗ Post_object ' . $name . ' no existe');
            }
            continue;
        }
        
        $valor = $contenido_modulo[$name];
        
        // Si es un repeater, validar que tenga al menos una fila válida
        if ($tipo === 'repeater') {
            ticn_ia_log('[Validar módulo]   Repeater ' . $name . ' - Valor: ' . (is_array($valor) ? 'array con ' . count($valor) . ' elementos' : 'no array'));
            
            if (is_array($valor) && !empty($valor)) {
                // Verificar que al menos una fila tenga contenido válido
                $repeater_sub_fields = isset($sub_field['sub_fields']) ? $sub_field['sub_fields'] : array();
                $tiene_post_object = false;
                
                // Verificar si tiene post_object
                foreach ($repeater_sub_fields as $repeater_sub_field) {
                    $repeater_sub_tipo = isset($repeater_sub_field['type']) ? $repeater_sub_field['type'] : '';
                    if ($repeater_sub_tipo === 'post_object') {
                        $tiene_post_object = true;
                        break;
                    }
                }
                
                $filas_validas = 0;
                foreach ($valor as $fila_index => $fila) {
                    if (!is_array($fila)) {
                        continue;
                    }
                    
                    $fila_valida = false;
                    foreach ($repeater_sub_fields as $repeater_sub_field) {
                        $repeater_sub_name = isset($repeater_sub_field['name']) ? $repeater_sub_field['name'] : '';
                        $repeater_sub_tipo = isset($repeater_sub_field['type']) ? $repeater_sub_field['type'] : '';
                        
                        if ($repeater_sub_tipo === 'post_object') {
                            // Para post_object, debe tener valor válido
                            $valor_post_object = isset($fila[$repeater_sub_name]) ? $fila[$repeater_sub_name] : '';
                            if (!empty($valor_post_object) && (is_numeric($valor_post_object) || (is_array($valor_post_object) && !empty($valor_post_object)))) {
                                $fila_valida = true;
                                break;
                            }
                        } else {
                            // Para otros campos, cualquier valor cuenta
                            if (isset($fila[$repeater_sub_name]) && $fila[$repeater_sub_name] !== '' && $fila[$repeater_sub_name] !== null) {
                                $fila_valida = true;
                            }
                        }
                    }
                    
                    if ($fila_valida) {
                        $filas_validas++;
                    }
                }
                
                ticn_ia_log('[Validar módulo]   Repeater ' . $name . ' tiene ' . $filas_validas . ' filas válidas de ' . count($valor));
                
                if ($filas_validas > 0) {
                    $tiene_contenido_valido = true;
                } elseif ($tiene_post_object) {
                    // Si tiene post_object pero ninguna fila válida, es crítico
                    $repeaters_vacios[] = $name;
                    ticn_ia_log('[Validar módulo]   ✗ Repeater ' . $name . ' tiene post_object pero ninguna fila válida');
                }
            } else {
                // Repeater vacío - verificar si tiene post_object
                $repeater_sub_fields = isset($sub_field['sub_fields']) ? $sub_field['sub_fields'] : array();
                foreach ($repeater_sub_fields as $repeater_sub_field) {
                    $repeater_sub_tipo = isset($repeater_sub_field['type']) ? $repeater_sub_field['type'] : '';
                    if ($repeater_sub_tipo === 'post_object') {
                        $repeaters_vacios[] = $name;
                        ticn_ia_log('[Validar módulo]   ✗ Repeater ' . $name . ' está vacío y tiene post_object');
                        break;
                    }
                }
            }
        }
        // Si es un post_object, debe tener valor
        elseif ($tipo === 'post_object') {
            ticn_ia_log('[Validar módulo]   Post_object ' . $name . ' - Valor: ' . print_r($valor, true));
            
            if (!empty($valor) && (is_numeric($valor) || (is_array($valor) && !empty($valor)))) {
                $tiene_contenido_valido = true;
                ticn_ia_log('[Validar módulo]   ✓ Post_object ' . $name . ' tiene valor válido');
            } else {
                $post_objects_vacios[] = $name;
                ticn_ia_log('[Validar módulo]   ✗ Post_object ' . $name . ' está vacío');
            }
        }
        // Para otros campos, cualquier valor no vacío cuenta
        else {
            if ($valor !== '' && $valor !== null && $valor !== array()) {
                $tiene_contenido_valido = true;
                ticn_ia_log('[Validar módulo]   ✓ Campo ' . $name . ' tiene contenido');
            }
        }
    }
    
    // Si hay repeaters o post_objects vacíos críticos, el módulo no es válido
    if (!empty($repeaters_vacios) || !empty($post_objects_vacios)) {
        ticn_ia_log('[Validar módulo] ✗ Módulo tiene campos críticos vacíos:');
        ticn_ia_log('[Validar módulo]   Repeaters vacíos: ' . implode(', ', $repeaters_vacios));
        ticn_ia_log('[Validar módulo]   Post_objects vacíos: ' . implode(', ', $post_objects_vacios));
        ticn_ia_log('[Validar módulo] ✗✗ MÓDULO SERÁ ELIMINADO');
        return false;
    }
    
    ticn_ia_log('[Validar módulo] Resultado final: ' . ($tiene_contenido_valido ? 'VÁLIDO' : 'INVÁLIDO'));
    ticn_ia_log('[Validar módulo] === FIN validar_modulo_tiene_contenido ===');
    
    return $tiene_contenido_valido;
}

/**
 * Obtiene una descripción del tipo de campo para el prompt
 * 
 * @param string $tipo Tipo de campo ACF
 * @return string Descripción del tipo
 */
function obtener_descripcion_tipo_campo($tipo) {
    $descripciones = array(
        'text' => 'Campo de texto corto',
        'textarea' => 'Campo de texto largo',
        'wysiwyg' => 'Editor de texto enriquecido (HTML)',
        'image' => 'Campo de imagen (proporciona descripción de la imagen)',
        'url' => 'Campo de URL',
        'email' => 'Campo de email',
        'number' => 'Campo numérico',
        'date' => 'Campo de fecha',
        'select' => 'Campo de selección',
        'checkbox' => 'Campo de casillas de verificación',
        'radio' => 'Campo de botones de opción',
        'true_false' => 'Campo booleano (true/false)',
        'link' => 'Campo de enlace',
        'file' => 'Campo de archivo',
        'oembed' => 'Campo de video embebido',
        'google_map' => 'Campo de mapa de Google',
        'repeater' => 'Campo repetidor (genera contenido para varios elementos)',
        'flexible_content' => 'Campo de contenido flexible',
        'group' => 'Grupo de campos',
        'post_object' => 'Campo de objeto de post (selección de posts)'
    );
    
    return isset($descripciones[$tipo]) ? $descripciones[$tipo] : 'Campo personalizado';
}

/**
 * Guarda el contenido flexible en ACF
 * 
 * @param int $post_id ID del post
 * @param string $field_name Nombre del campo flexible_content
 * @param array $contenido_flexible Array con el contenido a guardar
 * @return bool|WP_Error True si se guardó correctamente o WP_Error si falla
 */
function guardar_contenido_flexible_content($post_id, $field_name, $contenido_flexible) {
    if (empty($post_id) || empty($field_name) || empty($contenido_flexible)) {
        return new WP_Error('invalid_params', 'Parámetros inválidos para guardar contenido.', array('status' => 400));
    }
    
    // [ticn-ia] La salida de la IA se sanea antes de guardarla (ACF no aplica kses).
    $contenido_flexible = ticn_ia_sanear_salida_ia($contenido_flexible);

    // Usar update_field de ACF para guardar el flexible content
    $resultado = update_field($field_name, $contenido_flexible, $post_id);
    
    if ($resultado === false) {
        return new WP_Error('save_failed', 'Error al guardar el contenido flexible en ACF.', array('status' => 500));
    }
    
    return true;
}

/**
 * Mapea nombres de fuentes de get_fonts_search() a URLs de RSS feeds y APIs
 * 
 * @return array Array asociativo [nombre_fuente => ['url' => string, 'nivel' => int, 'tipo' => 'rss|api']]
 */
function mapear_fuentes_a_feeds() {
    // Leer fuentes desde ACF (opción gestionable desde WP Admin)
    $fuentes_acf = get_field('fuentes_externas_rss', 'option');
    if (!empty($fuentes_acf) && is_array($fuentes_acf)) {
        $fuentes = array();
        foreach ($fuentes_acf as $fuente) {
            if (empty($fuente['activa'])) continue;
            $nombre = trim($fuente['nombre'] ?? '');
            $url    = trim($fuente['url']    ?? '');
            if (empty($nombre) || empty($url)) continue;
            $categorias = array_filter(array_map('trim', explode(',', $fuente['categorias'] ?? '')));
            $fuentes[$nombre] = array(
                'url'        => $url,
                'nivel'      => intval($fuente['nivel'] ?? 3),
                'tipo'       => 'rss',
                'categorias' => array_values($categorias),
            );
        }
        if (!empty($fuentes)) {
            return apply_filters('ticnegocios_fuentes_externas', $fuentes);
        }
    }

    // Fallback: lista hardcodeada por defecto
    $fuentes = array(
        // Comisión Europea
        'Comisión Europea' => array(
            'url' => 'https://ec.europa.eu/newsroom/dae/rss.cfm',
            'nivel' => 1,
            'tipo' => 'rss',
            'categorias' => array('institucional', 'normativa', 'ayudas')
        ),
        'INCIBE' => array(
            'url' => 'https://www.incibe.es/rss/todas',
            'nivel' => 1,
            'tipo' => 'rss',
            'categorias' => array('ciberseguridad', 'institucional')
        ),
        'Red.es' => array(
            'url' => 'https://red.es/rss/redes/rss.xml',
            'nivel' => 1,
            'tipo' => 'rss',
            'categorias' => array('transformacion-digital', 'institucional')
        ),
        'ONTSI' => array(
            'url' => 'https://www.ontsi.red.es/rss',
            'nivel' => 1,
            'tipo' => 'rss',
            'categorias' => array('sociedad-informacion', 'datos')
        ),
        'Acelera PYME' => array(
            'url' => 'https://acelerapyme.es/feed',
            'nivel' => 1,
            'tipo' => 'rss',
            'categorias' => array('pymes', 'transformacion-digital')
        ),
        
        // NIVEL 2: FUENTES SECTORIALES
        'AMETIC' => array(
            'url' => 'https://ametic.es/es/feed',
            'nivel' => 2,
            'tipo' => 'rss',
            'categorias' => array('sector-tecnologico', 'asociaciones')
        ),
        'DigitalES' => array(
            'url' => 'https://www.digitales.es/feed/',
            'nivel' => 2,
            'tipo' => 'rss',
            'categorias' => array('digitalizacion', 'tic')
        ),
        
        // NIVEL 3: FUENTES EMPRESARIALES/TECNOLÓGICAS
        'Cisco Blogs' => array(
            'url' => 'https://blogs.cisco.com/feed',
            'nivel' => 3,
            'tipo' => 'rss',
            'categorias' => array('redes', 'ciberseguridad', 'cloud')
        ),
        'Microsoft News' => array(
            'url' => 'https://news.microsoft.com/feed/',
            'nivel' => 3,
            'tipo' => 'rss',
            'categorias' => array('cloud', 'ia', 'software')
        ),
        'IBM Think' => array(
            'url' => 'https://www.ibm.com/blogs/think/feed/',
            'nivel' => 3,
            'tipo' => 'rss',
            'categorias' => array('ia', 'cloud', 'quantum')
        ),
        'Google Cloud Blog' => array(
            'url' => 'https://cloud.google.com/blog/rss/',
            'nivel' => 3,
            'tipo' => 'rss',
            'categorias' => array('cloud', 'ia', 'datos')
        ),
        'AWS News' => array(
            'url' => 'https://aws.amazon.com/es/blogs/aws/feed/',
            'nivel' => 3,
            'tipo' => 'rss',
            'categorias' => array('cloud', 'infraestructura')
        ),
        
        // NIVEL 4: FUENTES ACADÉMICAS Y ANÁLISIS
        'MIT Technology Review' => array(
            'url' => 'https://www.technologyreview.com/feed/',
            'nivel' => 4,
            'tipo' => 'rss',
            'categorias' => array('innovacion', 'investigacion', 'tendencias')
        ),
        'Gartner Newsroom' => array(
            'url' => 'https://www.gartner.com/en/newsroom/rss',
            'nivel' => 4,
            'tipo' => 'rss',
            'categorias' => array('analisis', 'tendencias', 'investigacion')
        ),
        'TechCrunch' => array(
            'url' => 'https://techcrunch.com/feed/',
            'nivel' => 4,
            'tipo' => 'rss',
            'categorias' => array('startups', 'innovacion', 'tecnologia')
        ),
        
        // NIVEL 5: ACTUALIDAD
        'Google News Technology' => array(
            'url' => 'https://news.google.com/rss/search?q=technology&hl=es&gl=ES&ceid=ES:es',
            'nivel' => 5,
            'tipo' => 'rss',
            'categorias' => array('actualidad', 'noticias')
        ),
        'El País Tecnología' => array(
            'url' => 'https://feeds.elpais.com/mrss-s/pages/ep/site/elpais.com/section/tecnologia/portada',
            'nivel' => 5,
            'tipo' => 'rss',
            'categorias' => array('actualidad', 'tecnologia')
        ),
        'Computing' => array(
            'url' => 'https://www.computing.es/feed/',
            'nivel' => 5,
            'tipo' => 'rss',
            'categorias' => array('actualidad', 'tic', 'empresas')
        ),
        'Silicon Week' => array(
            'url' => 'https://www.siliconweek.com/feed/',
            'nivel' => 5,
            'tipo' => 'rss',
            'categorias' => array('actualidad', 'tecnologia')
        )
    );

    return apply_filters('ticnegocios_fuentes_externas', $fuentes);
}

/**
 * Siembra el repeater ACF con las fuentes por defecto si está vacío.
 * Se ejecuta una sola vez en admin_init.
 */
add_action('admin_init', function() {
    if (!function_exists('get_field') || !function_exists('update_field')) return;
    $existing = get_field('fuentes_externas_rss', 'option');
    if (!empty($existing)) return;

    $defaults = array(
        array('activa' => 1, 'nombre' => 'Comisión Europea',       'url' => 'https://ec.europa.eu/newsroom/dae/rss.cfm',                                              'nivel' => 1, 'categorias' => 'institucional, normativa, ayudas'),
        array('activa' => 1, 'nombre' => 'INCIBE',                  'url' => 'https://www.incibe.es/rss/todas',                                                        'nivel' => 1, 'categorias' => 'ciberseguridad, institucional'),
        array('activa' => 1, 'nombre' => 'Red.es',                  'url' => 'https://red.es/rss/redes/rss.xml',                                                       'nivel' => 1, 'categorias' => 'transformacion-digital, institucional'),
        array('activa' => 1, 'nombre' => 'ONTSI',                   'url' => 'https://www.ontsi.red.es/rss',                                                           'nivel' => 1, 'categorias' => 'sociedad-informacion, datos'),
        array('activa' => 1, 'nombre' => 'Acelera PYME',            'url' => 'https://acelerapyme.es/feed',                                                            'nivel' => 1, 'categorias' => 'pymes, transformacion-digital'),
        array('activa' => 1, 'nombre' => 'AMETIC',                  'url' => 'https://ametic.es/es/feed',                                                              'nivel' => 2, 'categorias' => 'sector-tecnologico, asociaciones'),
        array('activa' => 1, 'nombre' => 'DigitalES',               'url' => 'https://www.digitales.es/feed/',                                                         'nivel' => 2, 'categorias' => 'digitalizacion, tic'),
        array('activa' => 1, 'nombre' => 'Cisco Blogs',             'url' => 'https://blogs.cisco.com/feed',                                                           'nivel' => 3, 'categorias' => 'redes, ciberseguridad, cloud'),
        array('activa' => 1, 'nombre' => 'Microsoft News',          'url' => 'https://news.microsoft.com/feed/',                                                       'nivel' => 3, 'categorias' => 'cloud, ia, software'),
        array('activa' => 1, 'nombre' => 'IBM Think',               'url' => 'https://www.ibm.com/blogs/think/feed/',                                                  'nivel' => 3, 'categorias' => 'ia, cloud, quantum'),
        array('activa' => 1, 'nombre' => 'Google Cloud Blog',       'url' => 'https://cloud.google.com/blog/rss/',                                                     'nivel' => 3, 'categorias' => 'cloud, ia, datos'),
        array('activa' => 1, 'nombre' => 'AWS News',                'url' => 'https://aws.amazon.com/es/blogs/aws/feed/',                                              'nivel' => 3, 'categorias' => 'cloud, infraestructura'),
        array('activa' => 1, 'nombre' => 'MIT Technology Review',   'url' => 'https://www.technologyreview.com/feed/',                                                  'nivel' => 4, 'categorias' => 'innovacion, investigacion, tendencias'),
        array('activa' => 1, 'nombre' => 'Gartner Newsroom',        'url' => 'https://www.gartner.com/en/newsroom/rss',                                                'nivel' => 4, 'categorias' => 'analisis, tendencias, investigacion'),
        array('activa' => 1, 'nombre' => 'TechCrunch',              'url' => 'https://techcrunch.com/feed/',                                                           'nivel' => 4, 'categorias' => 'startups, innovacion, tecnologia'),
        array('activa' => 1, 'nombre' => 'Google News Technology',  'url' => 'https://news.google.com/rss/search?q=technology&hl=es&gl=ES&ceid=ES:es',               'nivel' => 5, 'categorias' => 'actualidad, noticias'),
        array('activa' => 1, 'nombre' => 'El País Tecnología',      'url' => 'https://feeds.elpais.com/mrss-s/pages/ep/site/elpais.com/section/tecnologia/portada',   'nivel' => 5, 'categorias' => 'actualidad, tecnologia'),
        array('activa' => 1, 'nombre' => 'Computing',               'url' => 'https://www.computing.es/feed/',                                                         'nivel' => 5, 'categorias' => 'actualidad, tic, empresas'),
        array('activa' => 1, 'nombre' => 'Silicon Week',            'url' => 'https://www.siliconweek.com/feed/',                                                      'nivel' => 5, 'categorias' => 'actualidad, tecnologia'),
    );

    update_field('fuentes_externas_rss', $defaults, 'option');
});

/**
 * Obtiene noticias de un feed RSS específico
 * 
 * @param string $feed_url URL del feed RSS
 * @param string $nombre_fuente Nombre de la fuente
 * @param int $nivel Nivel de la fuente (1-5)
 * @param int $limite Límite de noticias a obtener (default: 10)
 * @return array Array de noticias formateadas
 */
function obtener_feed_rss_fuente($feed_url, $nombre_fuente, $nivel, $limite = 10) {
    $noticias = array();
    
    // Verificar si este feed ha fallado recientemente
    $failed_feeds_cache_key = 'failed_rss_feeds';
    $failed_feeds = get_transient($failed_feeds_cache_key);
    if (!$failed_feeds) {
        $failed_feeds = array();
    }
    
    // Si este feed ha fallado recientemente, no intentar de nuevo
    if (isset($failed_feeds[$feed_url]) && $failed_feeds[$feed_url] > time()) {
        ticn_ia_log('[RSS] Feed de ' . $nombre_fuente . ' está en caché de fallos, saltando...');
        return array();
    }
    
    // Usar fetch_feed de WordPress (SimplePie)
    require_once(ABSPATH . 'wp-includes/feed.php');
    
    // Obtener feed con timeout de 10 segundos
    $feed = fetch_feed($feed_url);
    
    if (is_wp_error($feed)) {
        ticn_ia_log('[RSS] Error al obtener feed de ' . $nombre_fuente . ': ' . $feed->get_error_message());
        
        // Cachear este feed como fallido por 24 horas
        $failed_feeds[$feed_url] = time() + (24 * HOUR_IN_SECONDS);
        set_transient($failed_feeds_cache_key, $failed_feeds, 7 * DAY_IN_SECONDS);
        
        return array();
    }
    
    // Limitar items
    $maxitems = $feed->get_item_quantity($limite);
    $rss_items = $feed->get_items(0, $maxitems);
    
    if (empty($rss_items)) {
        ticn_ia_log('[RSS] No se encontraron items en feed de ' . $nombre_fuente);
        return array();
    }
    
    foreach ($rss_items as $item) {
        $titulo = $item->get_title();
        $descripcion = $item->get_description();
        $link = $item->get_permalink();
        $fecha = $item->get_date('Y-m-d H:i:s');
        
        // Obtener imagen si está disponible
        $imagen_url = '';
        if ($enclosure = $item->get_enclosure()) {
            $imagen_url = $enclosure->get_link();
        } else {
            // Intentar extraer imagen de contenido
            $content = $item->get_content();
            if (preg_match('/<img[^>]+src=[\'"]([^\'"]+)[\'"][^>]*>/i', $content, $matches)) {
                $imagen_url = $matches[1];
            }
        }
        
        // Limpiar descripción de HTML
        $descripcion_limpia = wp_strip_all_tags($descripcion);
        $descripcion_limpia = mb_substr($descripcion_limpia, 0, 250);
        
        $noticias[] = array(
            'titulo' => $titulo,
            'descripcion' => $descripcion_limpia,
            'url' => $link,
            'imagen_url' => $imagen_url,
            'fecha_publicacion' => $fecha,
            'fuente_nombre' => $nombre_fuente,
            'nivel_fuente' => $nivel,
            'es_externa' => true
        );
    }
    
    ticn_ia_log('[RSS] Obtenidas ' . count($noticias) . ' noticias de ' . $nombre_fuente);
    return $noticias;
}

/**
 * Filtra noticias externas usando análisis semántico con IA
 * Evalúa las noticias contra múltiples taxonomías del sistema
 * 
 * @param array $noticias Array de noticias externas
 * @param array $parametros Parámetros de filtrado con taxonomías:
 *   - tecnologia: array de términos de tecnología
 *   - nivel_de_complejidad: array de términos de nivel
 *   - eje_estrategico: array de términos de eje
 *   - tiempo_estimado_de_consumo: array de términos de tiempo
 *   - segmentacion_de_usuarios: array de términos de segmentación
 *   - intencion_de_usuario: array de términos de intención
 *   - contexto: string contexto general del landing
 *   - tematica: string o array temáticas
 * @param string $api_key API key de OpenAI
 * @return array Noticias filtradas y ordenadas por relevancia
 */
function filtrar_noticias_por_parametros($noticias, $parametros = array(), $api_key = '') {
    if (empty($noticias)) {
        ticn_ia_log('[Filtrar Noticias IA] No hay noticias para filtrar');
        return array();
    }
    
    if (empty($api_key)) {
        ticn_ia_log('[Filtrar Noticias IA] No hay API key, retornando todas las noticias sin filtrar');
        return $noticias;
    }
    
    ticn_ia_log('[Filtrar Noticias IA] Iniciando filtrado IA para ' . count($noticias) . ' noticias');
    
    // Obtener TODAS las taxonomías disponibles del sistema
    $taxonomias_disponibles = array(
        'tecnologia' => get_terms(array('taxonomy' => 'tecnologia', 'hide_empty' => false)),
        'nivel_de_complejidad' => get_terms(array('taxonomy' => 'nivel-de-complejidad', 'hide_empty' => false)),
        'eje_estrategico' => get_terms(array('taxonomy' => 'eje-estrategico', 'hide_empty' => false)),
        'tiempo_estimado_de_consumo' => get_terms(array('taxonomy' => 'tiempo-estimado-de-consumo', 'hide_empty' => false)),
        'segmentacion_de_usuarios' => get_terms(array('taxonomy' => 'segmentacion-de-usuarios', 'hide_empty' => false)),
        'intencion_de_usuario' => get_terms(array('taxonomy' => 'intencion-de-usuario', 'hide_empty' => false))
    );
    
    // Construir listas de términos para el prompt (convertidas a strings)
    $listas_taxonomias = array();
    foreach ($taxonomias_disponibles as $tax_key => $terms) {
        $nombres_terminos = array();
        if (!is_wp_error($terms) && !empty($terms)) {
            foreach ($terms as $term) {
                $nombres_terminos[] = $term->name;
            }
        }
        // Convertir a string para evitar warnings en el prompt
        $listas_taxonomias[$tax_key] = !empty($nombres_terminos) 
            ? implode(', ', $nombres_terminos) 
            : 'No disponible';
    }
    
    // Construir contexto de filtrado basado en parámetros seleccionados
    $criterios_seleccionados = "CRITERIOS DE FILTRADO SELECCIONADOS POR EL USUARIO:\n\n";
    
    if (!empty($parametros['tecnologia'])) {
        $criterios_seleccionados .= "Tecnologías relevantes:\n";
        foreach ($parametros['tecnologia'] as $term) {
            $criterios_seleccionados .= "- " . (is_object($term) ? $term->name : $term) . "\n";
        }
        $criterios_seleccionados .= "\n";
    }
    
    if (!empty($parametros['nivel_de_complejidad'])) {
        $criterios_seleccionados .= "Niveles de complejidad:\n";
        foreach ($parametros['nivel_de_complejidad'] as $term) {
            $criterios_seleccionados .= "- " . (is_object($term) ? $term->name : $term) . "\n";
        }
        $criterios_seleccionados .= "\n";
    }
    
    if (!empty($parametros['eje_estrategico'])) {
        $criterios_seleccionados .= "Ejes estratégicos:\n";
        foreach ($parametros['eje_estrategico'] as $term) {
            $criterios_seleccionados .= "- " . (is_object($term) ? $term->name : $term) . "\n";
        }
        $criterios_seleccionados .= "\n";
    }
    
    if (!empty($parametros['tiempo_estimado_de_consumo'])) {
        $criterios_seleccionados .= "Tiempos de consumo:\n";
        foreach ($parametros['tiempo_estimado_de_consumo'] as $term) {
            $criterios_seleccionados .= "- " . (is_object($term) ? $term->name : $term) . "\n";
        }
        $criterios_seleccionados .= "\n";
    }
    
    if (!empty($parametros['segmentacion_de_usuarios'])) {
        $criterios_seleccionados .= "Perfiles de usuario:\n";
        foreach ($parametros['segmentacion_de_usuarios'] as $term) {
            $criterios_seleccionados .= "- " . (is_object($term) ? $term->name : $term) . "\n";
        }
        $criterios_seleccionados .= "\n";
    }
    
    if (!empty($parametros['intencion_de_usuario'])) {
        $criterios_seleccionados .= "Intenciones de usuario:\n";
        foreach ($parametros['intencion_de_usuario'] as $term) {
            $criterios_seleccionados .= "- " . (is_object($term) ? $term->name : $term) . "\n";
        }
        $criterios_seleccionados .= "\n";
    }
    
    // Contexto adicional
    $contexto_adicional = "";
    if (!empty($parametros['contexto'])) {
        $contexto_adicional .= "Contexto del landing: " . $parametros['contexto'] . "\n";
    }
    if (!empty($parametros['tematica'])) {
        $tematica_text = is_array($parametros['tematica']) ? implode(', ', $parametros['tematica']) : $parametros['tematica'];
        $contexto_adicional .= "Temática: " . $tematica_text . "\n";
    }
    
    // Procesar noticias en lotes (5 por lote para balance entre velocidad y análisis profundo)
    $lote_size = 5;
    $noticias_filtradas = array();
    
    for ($i = 0; $i < count($noticias); $i += $lote_size) {
        $lote = array_slice($noticias, $i, $lote_size);
        
        // Construir texto de noticias para análisis
        $noticias_texto = "";
        foreach ($lote as $idx => $noticia) {
            $noticias_texto .= "═══ NOTICIA " . ($idx + 1) . " ═══\n";
            $noticias_texto .= "Título: " . $noticia['titulo'] . "\n";
            $noticias_texto .= "Descripción: " . $noticia['descripcion'] . "\n";
            $noticias_texto .= "Fuente: " . $noticia['fuente_nombre'] . "\n";
            $noticias_texto .= "Fecha: " . $noticia['fecha_publicacion'] . "\n\n";
        }
        
        $prompt = <<<PROMPT
Eres un experto analista de contenido tecnológico empresarial. Debes analizar noticias y determinar su relevancia SEMÁNTICA basándote en criterios específicos.

{$contexto_adicional}

{$criterios_seleccionados}

TAXONOMÍAS COMPLETAS DEL SISTEMA:

1. TECNOLOGÍA:
{$listas_taxonomias['tecnologia']}

2. NIVEL DE COMPLEJIDAD:
{$listas_taxonomias['nivel_de_complejidad']}

3. EJE ESTRATÉGICO:
{$listas_taxonomias['eje_estrategico']}

4. TIEMPO ESTIMADO DE CONSUMO:
{$listas_taxonomias['tiempo_estimado_de_consumo']}

5. SEGMENTACIÓN DE USUARIOS:
{$listas_taxonomias['segmentacion_de_usuarios']}

6. INTENCIÓN DE USUARIO:
{$listas_taxonomias['intencion_de_usuario']}

NOTICIAS A ANALIZAR:
{$noticias_texto}

INSTRUCCIONES CRÍTICAS:

1. Analiza el SIGNIFICADO SEMÁNTICO, no solo palabras exactas:
   - "protección de datos" → relevante para "ciberseguridad"
   - "machine learning" → relevante para "inteligencia artificial"  
   - "transformación digital empresarial" → relevante para "digitalización"
   - "infraestructura en la nube" → relevante para "cloud computing"

2. Evalúa cada noticia contra los criterios seleccionados por el usuario

3. Para cada noticia determina:
   - Si es RELEVANTE para los criterios (true/false)
   - Score de relevancia (0-100) basado en qué tan bien coincide
   - Las taxonomías que mejor la describen de TODAS las disponibles

Responde SOLO con JSON válido:
{
  "noticias": [
    {
      "noticia_numero": 1,
      "relevante": true,
      "score_relevancia": 85,
      "tecnologias": ["Nombre exacto de taxonomía"],
      "nivel_complejidad": ["Nombre exacto"],
      "eje_estrategico": ["Nombre exacto"],
      "tiempo_consumo": ["Nombre exacto"],
      "segmentacion_usuarios": ["Nombre exacto"],
      "intencion_usuario": ["Nombre exacto"],
      "razon": "Explicación breve de la relevancia semántica"
    }
  ]
}
PROMPT;
        
        // Llamada a OpenAI
        $body = array(
            'model' => ticn_ia_modelo_chat(),
            'messages' => array(
                array('role' => 'system', 'content' => 'Eres un experto analista de contenido tecnológico. Analiza semánticamente y responde solo con JSON válido.'),
                array('role' => 'user', 'content' => $prompt)
            ),
            'response_format' => array('type' => 'json_object'),
            'temperature' => 0.2
        );
        
        $response = wp_remote_post('https://api.openai.com/v1/chat/completions', array(
            'headers' => array(
                'Authorization' => 'Bearer ' . $api_key,
                'Content-Type' => 'application/json'
            ),
            'body' => json_encode($body),
            'timeout' => 60
        ));
        
        if (is_wp_error($response)) {
            ticn_ia_log('[Filtrar Noticias IA] Error en API: ' . $response->get_error_message());
            continue;
        }
        
        $raw = json_decode(wp_remote_retrieve_body($response), true);
        
        if (!isset($raw['choices'][0]['message']['content'])) {
            ticn_ia_log('[Filtrar Noticias IA] Respuesta inválida de OpenAI');
            continue;
        }
        
        // Registrar consumo de tokens
        if (isset($raw['usage']['total_tokens'])) {
            registrar_consumo_tokens($raw['usage']['total_tokens']);
        }
        
        // Parsear resultado
        $analisis = json_decode($raw['choices'][0]['message']['content'], true);
        
        if (empty($analisis['noticias'])) {
            ticn_ia_log('[Filtrar Noticias IA] No se pudo parsear análisis');
            continue;
        }
        
        // Procesar resultados del análisis
        foreach ($analisis['noticias'] as $resultado) {
            $noticia_idx = $resultado['noticia_numero'] - 1;
            
            if (!isset($lote[$noticia_idx])) {
                continue;
            }
            
            // Solo incluir noticias relevantes con score mínimo de 40
            if ($resultado['relevante'] && $resultado['score_relevancia'] >= 40) {
                $noticia = $lote[$noticia_idx];
                $noticia['relevancia'] = $resultado['score_relevancia'];
                $noticia['taxonomias_ia'] = array(
                    'tecnologias' => $resultado['tecnologias'] ?? array(),
                    'nivel_complejidad' => $resultado['nivel_complejidad'] ?? array(),
                    'eje_estrategico' => $resultado['eje_estrategico'] ?? array(),
                    'tiempo_consumo' => $resultado['tiempo_consumo'] ?? array(),
                    'segmentacion_usuarios' => $resultado['segmentacion_usuarios'] ?? array(),
                    'intencion_usuario' => $resultado['intencion_usuario'] ?? array()
                );
                $noticia['razon_relevancia'] = $resultado['razon'] ?? '';
                
                $noticias_filtradas[] = $noticia;
                
                ticn_ia_log('[Filtrar Noticias IA] ✓ Relevante (score: ' . $resultado['score_relevancia'] . '): ' . substr($noticia['titulo'], 0, 60));
            } else {
                ticn_ia_log('[Filtrar Noticias IA] ✗ No relevante: ' . substr($lote[$noticia_idx]['titulo'], 0, 60));
            }
        }
        
        // Pausa para no saturar API
        usleep(300000); // 0.3 segundos
    }
    
    // Ordenar por relevancia descendente
    usort($noticias_filtradas, function($a, $b) {
        return $b['relevancia'] - $a['relevancia'];
    });
    
    ticn_ia_log('[Filtrar Noticias IA] ✓✓ Filtradas ' . count($noticias_filtradas) . ' de ' . count($noticias) . ' noticias usando IA semántica');
    
    return $noticias_filtradas;
}

/**
 * Traduce noticias al español usando IA
 * 
 * @param array $noticias Array de noticias a traducir
 * @param string $api_key API key de OpenAI
 * @return array Noticias con títulos y descripciones traducidos
 */
function traducir_noticias_a_espanol($noticias, $api_key) {
    if (empty($noticias) || empty($api_key)) {
        return $noticias;
    }
    
    $noticias_traducidas = array();
    $batch_size = 5; // Traducir 5 noticias por lote para optimizar
    $batches = array_chunk($noticias, $batch_size);
    
    ticn_ia_log('[Traducción] Procesando ' . count($batches) . ' lotes de noticias');
    
    foreach ($batches as $batch_index => $batch) {
        // Preparar texto para traducción
        $textos_para_traducir = array();
        foreach ($batch as $index => $noticia) {
            $textos_para_traducir[] = array(
                'id' => $index,
                'titulo' => $noticia['titulo'],
                'descripcion' => isset($noticia['descripcion']) ? $noticia['descripcion'] : ''
            );
        }
        
        // Construir prompt para traducción en lote
        $prompt = "Traduce los siguientes títulos y descripciones de noticias al español. Si ya están en español, devuélvelos sin cambios. Mantén el tono profesional y técnico.\n\n";
        $prompt .= "Devuelve SOLO un array JSON válido con el formato exacto:\n";
        $prompt .= "[\n";
        $prompt .= "  {\"id\": 0, \"titulo\": \"título traducido\", \"descripcion\": \"descripción traducida\"},\n";
        $prompt .= "  {\"id\": 1, \"titulo\": \"título traducido\", \"descripcion\": \"descripción traducida\"}\n";
        $prompt .= "]\n\n";
        $prompt .= "Noticias a traducir:\n\n";
        
        foreach ($textos_para_traducir as $item) {
            $prompt .= "ID: " . $item['id'] . "\n";
            $prompt .= "TÍTULO: " . $item['titulo'] . "\n";
            $prompt .= "DESCRIPCIÓN: " . $item['descripcion'] . "\n\n";
        }
        
        // Llamar a OpenAI
        $response = wp_remote_post('https://api.openai.com/v1/chat/completions', array(
            'timeout' => 30,
            'headers' => array(
                'Authorization' => 'Bearer ' . $api_key,
                'Content-Type' => 'application/json',
            ),
            'body' => json_encode(array(
                'model' => ticn_ia_modelo_chat(),
                'messages' => array(
                    array(
                        'role' => 'system',
                        'content' => 'Eres un traductor profesional especializado en tecnología. Traduce con precisión manteniendo términos técnicos apropiados en español.'
                    ),
                    array(
                        'role' => 'user',
                        'content' => $prompt
                    )
                ),
                'temperature' => 0.3
            ))
        ));
        
        if (is_wp_error($response)) {
            ticn_ia_log('[Traducción] Error en lote ' . ($batch_index + 1) . ': ' . $response->get_error_message());
            // Si falla, mantener originales
            $noticias_traducidas = array_merge($noticias_traducidas, $batch);
            continue;
        }
        
        $body = json_decode(wp_remote_retrieve_body($response), true);
        
        if (isset($body['usage'])) {
            registrar_consumo_tokens($body['usage']['total_tokens']);
        }
        
        if (!isset($body['choices'][0]['message']['content'])) {
            ticn_ia_log('[Traducción] Respuesta inválida de OpenAI en lote ' . ($batch_index + 1));
            $noticias_traducidas = array_merge($noticias_traducidas, $batch);
            continue;
        }
        
        $respuesta_ia = trim($body['choices'][0]['message']['content']);
        
        // Limpiar respuesta (eliminar markdown si existe)
        $respuesta_ia = preg_replace('/^```json\s*/m', '', $respuesta_ia);
        $respuesta_ia = preg_replace('/\s*```$/m', '', $respuesta_ia);
        $respuesta_ia = trim($respuesta_ia);
        
        $traducciones = json_decode($respuesta_ia, true);
        
        if (!is_array($traducciones)) {
            ticn_ia_log('[Traducción] JSON inválido en lote ' . ($batch_index + 1) . ': ' . $respuesta_ia);
            $noticias_traducidas = array_merge($noticias_traducidas, $batch);
            continue;
        }
        
        // Aplicar traducciones
        foreach ($batch as $index => $noticia) {
            $traduccion_encontrada = false;
            foreach ($traducciones as $trad) {
                if (isset($trad['id']) && $trad['id'] == $index) {
                    $noticia['titulo'] = $trad['titulo'];
                    if (!empty($trad['descripcion'])) {
                        $noticia['descripcion'] = $trad['descripcion'];
                    }
                    $traduccion_encontrada = true;
                    ticn_ia_log('[Traducción] ✓ Traducida: ' . substr($noticia['titulo'], 0, 60));
                    break;
                }
            }
            
            if (!$traduccion_encontrada) {
                ticn_ia_log('[Traducción] ⚠️ No se encontró traducción para índice ' . $index . ', manteniendo original');
            }
            
            $noticias_traducidas[] = $noticia;
        }
    }
    
    return $noticias_traducidas;
}

/**
 * Obtiene noticias externas desde feeds RSS o APIs de las fuentes configuradas
 * 
 * @param array $params Parámetros de filtrado
 *   - tecnologia: array de términos de tecnología
 *   - nivel_de_complejidad: array de términos
 *   - eje_estrategico: array de términos
 *   - tiempo_estimado_de_consumo: array de términos
 *   - segmentacion_de_usuarios: array de términos
 *   - intencion_de_usuario: array de términos
 *   - contexto: string contexto
 *   - tematica: string|array temáticas
 *   - nivel_fuente: array de niveles (1,2,3,4,5)
 *   - limite: int número máximo de noticias
 *   - fuentes_especificas: array de nombres de fuentes
 *   - api_key: string API key de OpenAI
 * @return array Array de noticias formateadas
 */
function obtener_noticias_externas($params = array()) {
    $defaults = array(
        'tecnologia' => array(),
        'nivel_de_complejidad' => array(),
        'eje_estrategico' => array(),
        'tiempo_estimado_de_consumo' => array(),
        'segmentacion_de_usuarios' => array(),
        'intencion_de_usuario' => array(),
        'contexto' => '',
        'tematica' => '',
        'nivel_fuente' => array(1, 2, 3, 4, 5), // Todos los niveles por defecto
        'limite' => 10,
        'fuentes_especificas' => array(),
        'cache_tiempo' => 3600, // 1 hora de caché por defecto
        'api_key' => ''
    );
    
    $params = wp_parse_args($params, $defaults);
    
    ticn_ia_log('[Noticias Externas] Iniciando obtención de noticias con params: ' . print_r($params, true));
    
    // Generar clave de caché basada en parámetros
    $cache_key = 'noticias_externas_' . md5(serialize($params));
    
    // Intentar obtener desde caché
    $noticias_cached = get_transient($cache_key);
    if ($noticias_cached !== false && !empty($noticias_cached)) {
        ticn_ia_log('[Noticias Externas] Noticias obtenidas desde caché (' . count($noticias_cached) . ' items)');
        return $noticias_cached;
    }
    
    // Obtener mapeo de fuentes
    $fuentes = mapear_fuentes_a_feeds();
    
    if (empty($fuentes)) {
        ticn_ia_log('[Noticias Externas] No hay fuentes configuradas');
        return array();
    }
    
    // Filtrar fuentes por nivel si se especificó
    $fuentes_filtradas = array();
    
    foreach ($fuentes as $nombre => $config) {
        // Filtrar por nivel
        if (!in_array($config['nivel'], $params['nivel_fuente'])) {
            continue;
        }
        
        // Filtrar por fuentes específicas si se indicó
        if (!empty($params['fuentes_especificas']) && !in_array($nombre, $params['fuentes_especificas'])) {
            continue;
        }
        
        $fuentes_filtradas[$nombre] = $config;
    }
    
    if (empty($fuentes_filtradas)) {
        ticn_ia_log('[Noticias Externas] No hay fuentes que cumplan los filtros');
        return array();
    }
    
    ticn_ia_log('[Noticias Externas] Procesando ' . count($fuentes_filtradas) . ' fuentes');
    
    // Obtener noticias de cada fuente
    $todas_noticias = array();
    $noticias_por_fuente = ceil($params['limite'] * 2 / count($fuentes_filtradas)); // Obtener más para filtrar
    
    foreach ($fuentes_filtradas as $nombre => $config) {
        if ($config['tipo'] === 'rss') {
            $noticias_fuente = obtener_feed_rss_fuente(
                $config['url'],
                $nombre,
                $config['nivel'],
                $noticias_por_fuente
            );
            
            $todas_noticias = array_merge($todas_noticias, $noticias_fuente);
        }
        // TODO: Implementar otros tipos (API) en el futuro
    }
    
    if (empty($todas_noticias)) {
        ticn_ia_log('[Noticias Externas] No se obtuvieron noticias de ninguna fuente');
        return array();
    }
    
    ticn_ia_log('[Noticias Externas] Total noticias obtenidas antes de filtrar con IA: ' . count($todas_noticias));
    
    // Filtrar con IA usando taxonomías
    if (!empty($params['api_key'])) {
        $parametros_filtrado = array(
            'tecnologia' => $params['tecnologia'],
            'nivel_de_complejidad' => $params['nivel_de_complejidad'],
            'eje_estrategico' => $params['eje_estrategico'],
            'tiempo_estimado_de_consumo' => $params['tiempo_estimado_de_consumo'],
            'segmentacion_de_usuarios' => $params['segmentacion_de_usuarios'],
            'intencion_de_usuario' => $params['intencion_de_usuario'],
            'contexto' => $params['contexto'],
            'tematica' => $params['tematica']
        );
        
        $todas_noticias = filtrar_noticias_por_parametros(
            $todas_noticias,
            $parametros_filtrado,
            $params['api_key']
        );
        
        ticn_ia_log('[Noticias Externas] Noticias después de filtrado IA: ' . count($todas_noticias));
    } else {
        ticn_ia_log('[Noticias Externas] Sin API key, no se filtrará con IA');
    }
    
    // Traducir noticias al español si hay API key
    if (!empty($params['api_key']) && !empty($todas_noticias)) {
        ticn_ia_log('[Traducción Noticias] Iniciando traducción de ' . count($todas_noticias) . ' noticias al español');
        $todas_noticias = traducir_noticias_a_espanol($todas_noticias, $params['api_key']);
        ticn_ia_log('[Traducción Noticias] Traducción completada');
    }
    
    // Ordenar por fecha (más reciente primero) y luego por relevancia
    usort($todas_noticias, function($a, $b) {
        // Primero por relevancia si existe
        if (isset($a['relevancia']) && isset($b['relevancia'])) {
            if ($b['relevancia'] != $a['relevancia']) {
                return $b['relevancia'] - $a['relevancia'];
            }
        }
        
        // Luego por fecha
        $fecha_a = strtotime($a['fecha_publicacion']);
        $fecha_b = strtotime($b['fecha_publicacion']);
        return $fecha_b - $fecha_a;
    });
    
    // Limitar al número solicitado
    $noticias_limitadas = array_slice($todas_noticias, 0, $params['limite']);
    
    // Guardar en caché
    set_transient($cache_key, $noticias_limitadas, $params['cache_tiempo']);
    
    ticn_ia_log('[Noticias Externas] Retornando ' . count($noticias_limitadas) . ' noticias (después de filtrar y limitar)');
    
    return $noticias_limitadas;
}

/**
 * Endpoint para obtener el estado de tokens consumidos
 * Retorna: tokens consumidos, límite, porcentaje de uso y si se alcanzó el límite
 */
function custom_obtener_tokens_consumidos_endpoint($request) {
    $limite = get_field('cantidad_maxima_de_token', 'option');
    $consumidos = get_field('tokens_consumidos', 'option');
    
    // Valores por defecto si no están configurados
    if (empty($limite) || !is_numeric($limite)) {
        $limite = 0;
    } else {
        $limite = intval($limite);
    }
    
    if (empty($consumidos) || !is_numeric($consumidos)) {
        $consumidos = 0;
    } else {
        $consumidos = intval($consumidos);
    }
    
    // Calcular porcentaje de uso
    $porcentaje_uso = 0;
    if ($limite > 0) {
        $porcentaje_uso = round(($consumidos / $limite) * 100, 2);
    }
    
    // Verificar si se alcanzó el límite
    $limite_alcanzado = ($limite > 0 && $consumidos >= $limite);
    
    return array(
        'success' => true,
        'tokens_consumidos' => number_format($consumidos, 0, ',', '.'),
        'limite_tokens' => number_format($limite, 0, ',', '.'),
        'porcentaje_uso' => $porcentaje_uso,
        'limite_alcanzado' => $limite_alcanzado,
        'tokens_disponibles' => number_format(max(0, $limite - $consumidos), 0, ',', '.')
    );
}

/**
 * ============================================================================
 * SISTEMA DE JOBS EN SEGUNDO PLANO
 * ============================================================================
 * 
 * Este sistema permite ejecutar operaciones largas (generación de landing,
 * auditoría de contenidos) en segundo plano mediante un cronjob.
 */

/**
 * Clase para gestionar la cola de jobs en segundo plano
 */
class BackgroundJobQueue {
    private static $table_name = 'background_jobs';
    
    /**
     * Crear la tabla de jobs
     */
    public static function create_table() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();
        $table = $wpdb->prefix . self::$table_name;
        
        $sql = "CREATE TABLE IF NOT EXISTS {$table} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            job_type VARCHAR(50) NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            params LONGTEXT NOT NULL,
            result LONGTEXT NULL,
            error_message TEXT NULL,
            user_id BIGINT(20) UNSIGNED NULL,
            created_at DATETIME NOT NULL,
            started_at DATETIME NULL,
            completed_at DATETIME NULL,
            PRIMARY KEY (id),
            KEY status (status),
            KEY job_type (job_type),
            KEY created_at (created_at)
        ) {$charset_collate};";
        
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);
    }
    
    /**
     * Crear un nuevo job
     * 
     * @param string $job_type Tipo de job ('landing_generation', 'content_audit')
     * @param array $params Parámetros del job
     * @param int|null $user_id ID del usuario (si null, usa el actual)
     * @return int|WP_Error ID del job creado o error
     */
    public static function create_job($job_type, $params, $user_id = null) {
        global $wpdb;
        $table = $wpdb->prefix . self::$table_name;
        
        if ($user_id === null) {
            $user_id = get_current_user_id();
        }
        
        $inserted = $wpdb->insert(
            $table,
            array(
                'job_type' => $job_type,
                'status' => 'pending',
                'params' => json_encode($params),
                'user_id' => $user_id,
                'created_at' => current_time('mysql')
            ),
            array('%s', '%s', '%s', '%d', '%s')
        );
        
        if ($inserted === false) {
            return new WP_Error('db_error', 'Error creando job en la base de datos');
        }
        
        return $wpdb->insert_id;
    }
    
    /**
     * Obtener job por ID
     * 
     * @param int $job_id ID del job
     * @return array|null Datos del job o null si no existe
     */
    public static function get_job($job_id) {
        global $wpdb;
        $table = $wpdb->prefix . self::$table_name;
        
        $job = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$table} WHERE id = %d",
            $job_id
        ), ARRAY_A);
        
        if ($job) {
            $job['params'] = json_decode($job['params'], true);
            if (!empty($job['result'])) {
                $job['result'] = json_decode($job['result'], true);
            }
        }
        
        return $job;
    }
    
    /**
     * Obtener jobs pendientes
     * 
     * @param int $limit Cantidad máxima de jobs a obtener
     * @return array Lista de jobs pendientes
     */
    public static function get_pending_jobs($limit = 1) {
        global $wpdb;
        $table = $wpdb->prefix . self::$table_name;
        
        $jobs = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} 
             WHERE status = 'pending' 
             ORDER BY created_at ASC 
             LIMIT %d",
            $limit
        ), ARRAY_A);
        
        foreach ($jobs as &$job) {
            $job['params'] = json_decode($job['params'], true);
        }
        
        return $jobs;
    }
    
    /**
     * Obtener todos los jobs con paginación y filtros
     * 
     * @param array $args Argumentos de consulta:
     *   - status: string|array - Filtrar por estado(s)
     *   - job_type: string|array - Filtrar por tipo(s) de job
     *   - user_id: int - Filtrar por usuario
     *   - page: int - Número de página (default: 1)
     *   - per_page: int - Jobs por página (default: 20)
     *   - order: string - 'ASC' o 'DESC' (default: 'DESC')
     * @return array Array con 'jobs', 'total', 'page', 'per_page', 'total_pages'
     */
    public static function get_all_jobs($args = array()) {
        global $wpdb;
        $table = $wpdb->prefix . self::$table_name;
        
        // Valores por defecto
        $defaults = array(
            'status' => null,
            'job_type' => null,
            'user_id' => null,
            'page' => 1,
            'per_page' => 20,
            'order' => 'DESC'
        );
        $args = wp_parse_args($args, $defaults);
        
        // Construir WHERE
        $where_clauses = array();
        $where_values = array();
        
        if (!empty($args['status'])) {
            if (is_array($args['status'])) {
                $placeholders = implode(',', array_fill(0, count($args['status']), '%s'));
                $where_clauses[] = "status IN ($placeholders)";
                $where_values = array_merge($where_values, $args['status']);
            } else {
                $where_clauses[] = "status = %s";
                $where_values[] = $args['status'];
            }
        }
        
        if (!empty($args['job_type'])) {
            if (is_array($args['job_type'])) {
                $placeholders = implode(',', array_fill(0, count($args['job_type']), '%s'));
                $where_clauses[] = "job_type IN ($placeholders)";
                $where_values = array_merge($where_values, $args['job_type']);
            } else {
                $where_clauses[] = "job_type = %s";
                $where_values[] = $args['job_type'];
            }
        }
        
        if (!empty($args['user_id'])) {
            $where_clauses[] = "user_id = %d";
            $where_values[] = $args['user_id'];
        }
        
        $where_sql = !empty($where_clauses) ? 'WHERE ' . implode(' AND ', $where_clauses) : '';
        
        // Contar total
        $count_sql = "SELECT COUNT(*) FROM {$table} {$where_sql}";
        if (!empty($where_values)) {
            $count_sql = $wpdb->prepare($count_sql, $where_values);
        }
        $total = (int) $wpdb->get_var($count_sql);
        
        // Calcular offset
        $page = max(1, (int) $args['page']);
        $per_page = max(1, (int) $args['per_page']);
        $offset = ($page - 1) * $per_page;
        
        // Orden
        $order = strtoupper($args['order']) === 'ASC' ? 'ASC' : 'DESC';
        
        // Obtener jobs
        $limit_sql = "SELECT * FROM {$table} {$where_sql} ORDER BY created_at {$order} LIMIT %d OFFSET %d";
        $limit_values = array_merge($where_values, array($per_page, $offset));
        $jobs = $wpdb->get_results($wpdb->prepare($limit_sql, $limit_values), ARRAY_A);
        
        // Decodificar JSON
        foreach ($jobs as &$job) {
            $job['params'] = json_decode($job['params'], true);
            if (!empty($job['result'])) {
                $job['result'] = json_decode($job['result'], true);
            }
        }
        
        return array(
            'jobs' => $jobs,
            'total' => $total,
            'page' => $page,
            'per_page' => $per_page,
            'total_pages' => ceil($total / $per_page)
        );
    }
    
    /**
     * Actualizar estado del job
     * 
     * @param int $job_id ID del job
     * @param string $status Nuevo estado ('pending', 'processing', 'completed', 'failed')
     * @param array $data Datos adicionales (result, error)
     * @return int|false Número de filas actualizadas o false si falla
     */
    public static function update_job_status($job_id, $status, $data = array()) {
        global $wpdb;
        $table = $wpdb->prefix . self::$table_name;
        
        $update_data = array('status' => $status);
        $update_format = array('%s');
        
        if ($status === 'processing') {
            $update_data['started_at'] = current_time('mysql');
            $update_format[] = '%s';
        } elseif ($status === 'completed' || $status === 'failed') {
            $update_data['completed_at'] = current_time('mysql');
            $update_format[] = '%s';
            
            if (isset($data['result'])) {
                $update_data['result'] = json_encode($data['result']);
                $update_format[] = '%s';
            }
            
            if (isset($data['error'])) {
                $update_data['error_message'] = $data['error'];
                $update_format[] = '%s';
            }
        }
        
        return $wpdb->update(
            $table,
            $update_data,
            array('id' => $job_id),
            $update_format,
            array('%d')
        );
    }

    /**
     * [ticn-ia] Reserva el job de forma atómica: solo pasa a 'processing' si seguía 'pending'.
     * Si dos ejecuciones del cron cogen el mismo job, solo una lo procesa.
     *
     * @return bool true si esta ejecución se ha quedado con el job.
     */
    public static function claim_job($job_id) {
        global $wpdb;
        $table = $wpdb->prefix . self::$table_name;
        $rows = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET status = 'processing', started_at = %s WHERE id = %d AND status = 'pending'",
            current_time('mysql'),
            $job_id
        ));
        return $rows === 1;
    }

    /**
     * [ticn-ia] Marca como fallidos los jobs que llevan demasiado tiempo en 'processing'
     * (PHP murió por timeout o error fatal y nunca llegó a cerrarlos).
     *
     * @return int Jobs marcados.
     */
    public static function fail_stuck_jobs($minutos = 30) {
        global $wpdb;
        $table  = $wpdb->prefix . self::$table_name;
        $limite = wp_date('Y-m-d H:i:s', time() - max(5, (int) $minutos) * MINUTE_IN_SECONDS); // misma hora local que current_time('mysql')
        return (int) $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET status = 'failed', completed_at = %s, error_message = %s WHERE status = 'processing' AND started_at < %s",
            current_time('mysql'),
            'Tiempo agotado: el proceso se interrumpió sin terminar.',
            $limite
        ));
    }

    /**
     * [ticn-ia] Borra los jobs terminados (completed/failed) más antiguos que $dias.
     *
     * @return int Jobs borrados.
     */
    public static function purge_old_jobs($dias = 30) {
        global $wpdb;
        $table  = $wpdb->prefix . self::$table_name;
        $limite = wp_date('Y-m-d H:i:s', time() - max(1, (int) $dias) * DAY_IN_SECONDS);
        return (int) $wpdb->query($wpdb->prepare(
            "DELETE FROM {$table} WHERE status IN ('completed','failed') AND COALESCE(completed_at, created_at) < %s",
            $limite
        ));
    }
}

// [ticn-ia] La tabla se crea/actualiza solo cuando cambia su versión (antes: dbDelta en cada petición).
add_action('init', function () {
    $version = '1';
    if (get_option('ticn_ia_jobs_db_version') !== $version) {
        BackgroundJobQueue::create_table();
        update_option('ticn_ia_jobs_db_version', $version, false);
    }
}, 5);

/**
 * ============================================================================
 * ENDPOINTS ASÍNCRONOS
 * ============================================================================
 */

/**
 * Endpoint para generar landing de forma asíncrona
 */
function custom_generar_landing_async_endpoint($request) {
    $params = $request->get_json_params();
    
    // Validar parámetros requeridos
    if (empty($params['plantilla'])) {
        return new WP_Error('missing_fields', 'El campo "plantilla" es obligatorio.', array('status' => 400));
    }
    
    // Crear job
    $job_id = BackgroundJobQueue::create_job('landing_generation', $params);
    
    if (is_wp_error($job_id)) {
        return $job_id;
    }
    
    return array(
        'success' => true,
        'job_id' => $job_id,
        'message' => 'Job de generación de landing creado. Use el endpoint /estado-job para consultar el progreso.'
    );
}

/**
 * Endpoint para auditoría de contenidos de forma asíncrona
 */
function custom_generar_auditoria_async_endpoint($request) {
    $params = $request->get_json_params();
    
    // Crear job (la auditoría no requiere parámetros obligatorios)
    $job_id = BackgroundJobQueue::create_job('content_audit', $params ?: array());
    
    if (is_wp_error($job_id)) {
        return $job_id;
    }
    
    return array(
        'success' => true,
        'job_id' => $job_id,
        'message' => 'Job de auditoría creado. Use el endpoint /estado-job para consultar el progreso.'
    );
}

/**
 * Endpoint para consultar el estado de un job
 */
function custom_estado_job_endpoint($request) {
    $job_id = isset($request['id']) ? intval($request['id']) : 0;
    
    if (!$job_id) {
        return new WP_Error('missing_id', 'El ID del job es requerido', array('status' => 400));
    }
    
    $job = BackgroundJobQueue::get_job($job_id);
    
    // [ticn-ia] Solo el dueño del job o un administrador (antes cualquier usuario del backoffice).
    if (!$job || !ticn_ia_puede_ver_job($job)) {
        return new WP_Error('job_not_found', 'Job no encontrado', array('status' => 404));
    }
    $job = ticn_ia_job_para_respuesta($job);
    
    // Preparar respuesta
    $response = array(
        'success' => true,
        'job_id' => $job['id'],
        'job_type' => $job['job_type'],
        'status' => $job['status'],
        'created_at' => $job['created_at'],
    );
    
    if ($job['status'] === 'processing') {
        $response['started_at'] = $job['started_at'];
        $response['message'] = 'El job se está procesando...';
    } elseif ($job['status'] === 'completed') {
        $response['completed_at'] = $job['completed_at'];
        $response['result'] = $job['result'];
        $response['message'] = 'Job completado exitosamente';
    } elseif ($job['status'] === 'failed') {
        $response['completed_at'] = $job['completed_at'];
        $response['error'] = $job['error_message'];
        $response['message'] = 'El job falló';
    } else {
        $response['message'] = 'Job pendiente de procesamiento';
    }
    
    return $response;
}

/**
 * Endpoint para listar todos los jobs
 */
function custom_listar_jobs_endpoint($request) {
    // Obtener parámetros de consulta
    $args = array(
        'page' => isset($request['page']) ? intval($request['page']) : 1,
        'per_page' => isset($request['per_page']) ? min(100, max(1, intval($request['per_page']))) : 20, // [ticn-ia] tope
        'order' => isset($request['order']) ? sanitize_text_field($request['order']) : 'DESC'
    );
    
    // Filtros opcionales
    if (!empty($request['status'])) {
        $status = $request['status'];
        if (is_string($status)) {
            $args['status'] = sanitize_text_field($status);
        } elseif (is_array($status)) {
            $args['status'] = array_map('sanitize_text_field', $status);
        }
    }
    
    if (!empty($request['job_type'])) {
        $job_type = $request['job_type'];
        if (is_string($job_type)) {
            $args['job_type'] = sanitize_text_field($job_type);
        } elseif (is_array($job_type)) {
            $args['job_type'] = array_map('sanitize_text_field', $job_type);
        }
    }
    
    if (!empty($request['user_id'])) {
        $args['user_id'] = intval($request['user_id']);
    }
    // [ticn-ia] Quien no es administrador solo ve sus propios jobs.
    if (!ticn_ia_current_user_es_admin()) {
        $args['user_id'] = get_current_user_id() ?: -1; // -1: sin sesión no ve nada
    }
    
    // Obtener jobs
    $result = BackgroundJobQueue::get_all_jobs($args);
    $result['jobs'] = array_map('ticn_ia_job_para_respuesta', (array) $result['jobs']);
    
    return array(
        'success' => true,
        'jobs' => $result['jobs'],
        'pagination' => array(
            'total' => $result['total'],
            'page' => $result['page'],
            'per_page' => $result['per_page'],
            'total_pages' => $result['total_pages']
        )
    );
}


/**
 * ============================================================================
 * PROCESADOR DE JOBS
 * ============================================================================
 */

/**
 * Procesar un job en segundo plano
 * 
 * @param array $job Datos del job
 */
function procesar_job_background($job) {
    $job_id = $job['id'];
    $job_type = $job['job_type'];
    
    ticn_ia_log("[Background Job] Procesando job #{$job_id} de tipo {$job_type}");
    
    // [ticn-ia] Reserva atómica: si otra ejecución ya lo cogió, no se procesa dos veces.
    if (!BackgroundJobQueue::claim_job($job_id)) {
        ticn_ia_log("[Background Job] Job #{$job_id} ya lo está procesando otra ejecución; se omite");
        return;
    }

    // Límite de tokens: imputar las llamadas al usuario que lanzó el job (el cron corre sin sesión).
    $ticn_ia_contexto_previo = $GLOBALS['ticn_ia_usuario_contexto'] ?? null;
    $GLOBALS['ticn_ia_usuario_contexto'] = (int) ($job['user_id'] ?? 0);

    try {
        $resultado = null;
        
        switch ($job_type) {
            case 'landing_generation':
                $resultado = ejecutar_generacion_landing_job($job);
                break;
                
            case 'content_audit':
                $resultado = ejecutar_auditoria_job($job);
                break;
                
            case 'generar_contenido_ia':
                if (!function_exists('ejecutar_generacion_contenido_job')) {
                    $resultado = new WP_Error('modulo_desactivado', 'El módulo "generador" está desactivado en Ajustes → TIC Negocios IA.');
                    break;
                }
                $resultado = ejecutar_generacion_contenido_job($job);
                break;

            case 'analisis_tendencias':
                if (!function_exists('mod3_ejecutar_analisis_tendencias_job')) {
                    $resultado = new WP_Error('modulo_desactivado', 'El módulo "tendencias" está desactivado en Ajustes → TIC Negocios IA.');
                    break;
                }
                $resultado = mod3_ejecutar_analisis_tendencias_job($job);
                break;

            case 'informe_madurez':
                if (!function_exists('mod4_procesar_job_informe_madurez')) {
                    $resultado = new WP_Error('modulo_desactivado', 'El módulo "informes" está desactivado en Ajustes → TIC Negocios IA.');
                    break;
                }
                $resultado = mod4_procesar_job_informe_madurez($job);
                break;

            default:
                throw new Exception("Tipo de job desconocido: {$job_type}");
        }
        
        if (is_wp_error($resultado)) {
            BackgroundJobQueue::update_job_status($job_id, 'failed', array(
                'error' => $resultado->get_error_message()
            ));
            ticn_ia_log("[Background Job] Job #{$job_id} falló: " . $resultado->get_error_message());
        } else {
            BackgroundJobQueue::update_job_status($job_id, 'completed', array(
                'result' => $resultado
            ));
            ticn_ia_log("[Background Job] Job #{$job_id} completado exitosamente");
        }

        // Verificar si todos los jobs de una propuesta de Módulo 3 han terminado
        $params_job = $job['params'] ?? array();
        $propuesta_id_mod3 = isset($params_job['propuesta_id']) ? (int) $params_job['propuesta_id'] : 0;
        if ($propuesta_id_mod3 && function_exists('mod3_verificar_completitud_propuesta')) {
            mod3_verificar_completitud_propuesta($propuesta_id_mod3);
        }

    } catch (Throwable $e) { // [ticn-ia] también Error (TypeError, etc.), no solo Exception
        BackgroundJobQueue::update_job_status($job_id, 'failed', array(
            'error' => $e->getMessage()
        ));
        ticn_ia_log("[Background Job] Job #{$job_id} falló con excepción: " . $e->getMessage());

        // Verificar completitud incluso si hay excepción
        $params_job = $job['params'] ?? array();
        $propuesta_id_mod3 = isset($params_job['propuesta_id']) ? (int) $params_job['propuesta_id'] : 0;
        if ($propuesta_id_mod3 && function_exists('mod3_verificar_completitud_propuesta')) {
            mod3_verificar_completitud_propuesta($propuesta_id_mod3);
        }
    } finally {
        if ($ticn_ia_contexto_previo === null) {
            unset($GLOBALS['ticn_ia_usuario_contexto']);
        } else {
            $GLOBALS['ticn_ia_usuario_contexto'] = $ticn_ia_contexto_previo;
        }
    }
}

/**
 * Ejecuta la generación de landing desde un job
 * 
 * @param array $job Datos completos del job
 * @return mixed Resultado de la operación
 */
function ejecutar_generacion_landing_job($job) {
    $params = $job['params'];

    // Incluir el user_id del job en los params para que la función lo use
    $params['_job_user_id'] = $job['user_id'];

    // Crear un objeto mock de WP_REST_Request
    $request = new WP_REST_Request('POST', '/generar-landing');
    $request->set_body_params($params);

    // Llamar a la función existente
    $resultado = custom_generar_landing_endpoint($request);

    // Si viene del Módulo 3 con descripcion_corta, guardarla como excerpt en el post creado
    $post_id_gen = !empty($resultado['post_id']) ? $resultado['post_id'] : (!empty($resultado['landing_id']) ? $resultado['landing_id'] : 0);
    
    if (!is_wp_error($resultado) && !empty($params['descripcion_corta']) && $post_id_gen) {
        wp_update_post(array(
            'ID'           => (int) $post_id_gen,
            'post_excerpt' => sanitize_textarea_field($params['descripcion_corta']),
        ));
    }

    return $resultado;
}

/**
 * Ejecuta la auditoría desde un job
 * 
 * @param array $job Datos completos del job
 * @return mixed Resultado de la operación
 */
function ejecutar_auditoria_job($job) {
    $params = $job['params'];
    
    // Incluir el user_id del job en los params para que la función lo use
    $params['_job_user_id'] = $job['user_id'];
    
    // Crear un objeto mock de WP_REST_Request
    $request = new WP_REST_Request('POST', '/generar-propuestas-ia-full');
    $request->set_body_params($params);
    
    // Llamar a la función existente
    return generar_propuestas_ia_full($request);
}

/**
 * ============================================================================
 * CRONJOB
 * ============================================================================
 */

/**
 * Procesar jobs pendientes de la cola
 */
function procesar_jobs_pendientes_cron() {
    if (ticn_ia_cron_disabled()) return; // Interruptor TICN_DISABLE_IA_CRON (wp-config)

    // [ticn-ia] Mantenimiento: cerrar jobs atascados y, una vez al día, purgar los antiguos.
    BackgroundJobQueue::fail_stuck_jobs((int) apply_filters('ticn_ia_jobs_minutos_atascado', 30));
    if (!get_transient('ticn_ia_jobs_purga')) {
        set_transient('ticn_ia_jobs_purga', 1, DAY_IN_SECONDS);
        BackgroundJobQueue::purge_old_jobs((int) apply_filters('ticn_ia_jobs_dias_conservar', 30));
    }

    // Procesar un job a la vez para evitar sobrecarga
    $jobs = BackgroundJobQueue::get_pending_jobs(1);
    
    if (empty($jobs)) {
        ticn_ia_log("[Background Job Cron] No hay jobs pendientes");
        return;
    }
    
    foreach ($jobs as $job) {
        procesar_job_background($job);
    }
}
add_action('cron_procesar_jobs_background', 'procesar_jobs_pendientes_cron');

// La programación de 'cron_procesar_jobs_background' la hace ticn_ia_cron_sync() según los ajustes.

// Registrar intervalo de 1 minuto
add_filter('cron_schedules', function($schedules) {
    if (!isset($schedules['every_minute'])) {
        $schedules['every_minute'] = array(
            'interval' => 60,
            'display'  => __('Cada minuto')
        );
    }
    return $schedules;
});


/**
 * Endpoint para listar solicitudes del módulo 4
 */
function mod4_listar_solicitudes_endpoint($request) {
    global $wpdb;

    // 1. Recoger parámetros de la Request
    $current_page   = $request->get_param('page') ? max(1, intval($request->get_param('page'))) : 1;
    $search_term    = $request->get_param('search') ? trim(sanitize_text_field($request->get_param('search'))) : '';
    $fecha_consulta = $request->get_param('fecha_consulta') ? sanitize_text_field($request->get_param('fecha_consulta')) : '';
    $fecha_inicio   = $request->get_param('fecha_inicio') ? sanitize_text_field($request->get_param('fecha_inicio')) : '';
    $fecha_fin      = $request->get_param('fecha_fin') ? sanitize_text_field($request->get_param('fecha_fin')) : '';
    
    $requested_per_page = $request->get_param('per_page') ? intval($request->get_param('per_page')) : 10;
    $per_page           = min(100, max(1, $requested_per_page)); 

    if (is_multisite()) {
        $site = get_site();
        $idsite = $site->blog_id;
    } else {
        $idsite = 1;
    }

    // 2. Filtro inicial en SQL (solo por estado y fecha de consulta opcional para aligerar la carga)
    $where_clauses = array("status != 'D'");
    $sql_params = array();

    if (!empty($fecha_consulta)) {
        $where_clauses[] = "txt_datos_consulta LIKE %s";
        $sql_params[] = '%' . $wpdb->esc_like($fecha_consulta) . '%';
    }

    if (!empty($fecha_inicio)) {
        $where_clauses[] = "fechaalta >= %s";
        $sql_params[] = $fecha_inicio . ' 00:00:00';
    }

    if (!empty($fecha_fin)) {
        $where_clauses[] = "fechaalta <= %s";
        $sql_params[] = $fecha_fin . ' 23:59:59';
    }

    $where_sql = implode(' AND ', $where_clauses);

    // Traemos los registros candidatos (sin paginar en SQL aún, ya que el buscador por texto reducirá la lista en PHP)
    $query = "SELECT * FROM tcns_alta_empresa WHERE $where_sql ORDER BY fechaalta DESC";
    if (!empty($sql_params)) {
        $query = $wpdb->prepare($query, $sql_params);
    }
    $all_results = $wpdb->get_results($query, ARRAY_A);

    // Función auxiliar para parsear el HTML y convertirlo en objeto limpio
    if (!function_exists('parse_html_fields_to_obj')) {
        function parse_html_fields_to_obj($html_content) {
            if (empty($html_content)) return (object) array();

            $dom = new DOMDocument();
            libxml_use_internal_errors(true);
            $dom->loadHTML('<?xml encoding="UTF-8">' . $html_content, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
            libxml_clear_errors();

            $xpath = new DOMXPath($dom);
            $b_tags = $xpath->query('//b');
            
            $data = array();

            foreach ($b_tags as $b) {
                $label = trim($b->nodeValue);
                if (empty($label)) continue;

                $value = '';
                $sibling = $b->nextSibling;
                
                while ($sibling) {
                    if ($sibling->nodeName === 'b' || $sibling->nodeName === 'div') {
                        break;
                    }
                    if ($sibling->nodeType === XML_TEXT_NODE) {
                        $value .= $sibling->nodeValue;
                    }
                    $sibling = $sibling->nextSibling;
                }

                $value = trim(html_entity_decode($value));
                
                $clean_key = strtolower($label);
                $clean_key = str_replace(
                    array('¿', '?', '(', ')', '.', ':', ',', 'á', 'é', 'í', 'ó', 'ú', 'ñ'), 
                    array('', '', '', '', '', '', '', 'a', 'e', 'i', 'o', 'u', 'n'), 
                    $clean_key
                );
                $clean_key = preg_replace('/\s+/', '_', trim($clean_key));

                if (!empty($clean_key)) {
                    $data[$clean_key] = sanitize_text_field($value);
                }
            }

            return !empty($data) ? (object) $data : (object) array();
        }
    }

    $filtered_formularios = array();

    // 3. Procesar y filtrar por texto usando PHP
    if (!empty($all_results)) {
        foreach ($all_results as $formulario) {
            
            if (function_exists('parsea_datos')) {
                $formulario = parsea_datos($formulario);
            }

            $html_empresa  = function_exists('get_txt_datos_empresa') ? get_txt_datos_empresa($formulario) : '';
            $html_consulta = function_exists('get_txt_datos_consulta') ? get_txt_datos_consulta($formulario) : '';

            $datos_empresa  = parse_html_fields_to_obj($html_empresa);
            $datos_consulta = parse_html_fields_to_obj($html_consulta);

            $origen     = function_exists('get_txt_datos_origen') ? strip_tags(get_txt_datos_origen($formulario)) : '';
            $fecha_alta = function_exists('cambiaft_a_normal') ? cambiaft_a_normal($formulario['fechaalta']) : $formulario['fechaalta'];
            $url_pdf    = WP_PLUGIN_URL . '/ticnegocio-formulario_ficha_empresa/files/' . $idsite . '/pdfs/' . $formulario['pdf_informacion'];

            $item = array(
                'id'             => intval($formulario['idempresadb']),
                'datos_empresa'  => $datos_empresa,
                'datos_consulta' => $datos_consulta,
                'origen'         => trim($origen),
                'fecha'          => $fecha_alta,
                'url_pdf'        => esc_url_raw($url_pdf)
            );

            // Si hay un término de búsqueda, verificamos si existe dentro del JSON limpio de datos_empresa o datos_consulta
            if (!empty($search_term)) {
                // Convertimos el item limpio a string plano (sin distinguir mayúsculas/minúsculas)
                $item_string = mb_strtolower(json_encode($item, JSON_UNESCAPED_UNICODE));
                $search_lower = mb_strtolower($search_term);

                // Si NO contiene el texto buscado, nos saltamos este registro
                if (strpos($item_string, $search_lower) === false) {
                    continue;
                }
            }

            $filtered_formularios[] = $item;
        }
    }

    // 4. Aplicar Paginación MANUAL en PHP sobre el array ya filtrado
    $total_records = count($filtered_formularios);
    $total_pages   = max(1, ceil($total_records / $per_page));
    $offset        = ($current_page - 1) * $per_page;

    // Extraemos solo el fragmento de registros de la página actual
    $paginated_formularios = array_slice($filtered_formularios, $offset, $per_page);

    // 5. Respuesta estructurada final
    return new WP_REST_Response(array(
        'page'       => $current_page,
        'pages'      => $total_pages,
        'propuestas' => $paginated_formularios,
        'success'    => true,
        'total'      => $total_records
    ), 200);
}