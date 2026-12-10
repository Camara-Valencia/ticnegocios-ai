<?php

defined( 'ABSPATH' ) || exit; // [ticn-ia] sin acceso directo

// Registrar endpoints personalizados al inicializar la API REST
add_action('rest_api_init', function() {
    register_rest_route('custom/v1', '/crear-usuario', array(
        'methods'  => 'POST',
        'callback' => 'custom_crear_usuario_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request) && validar_rol_administrador($request);
        }
    ));

    register_rest_route('custom/v1', '/editar-usuario/(?P<id>\d+)', array(
        'methods'  => 'POST',
        'callback' => 'custom_editar_usuario_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request) && validar_rol_administrador($request);
        }
    ));

    register_rest_route('custom/v1', '/eliminar-usuario/(?P<id>\d+)', array(
        'methods'  => 'DELETE',
        'callback' => 'custom_eliminar_usuario_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request) && validar_rol_administrador($request);
        }
    ));

    // Nuevo endpoint para listar usuarios
    register_rest_route('custom/v1', '/listar-usuarios', array(
        'methods'  => 'GET',
        'callback' => 'custom_listar_usuarios_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request) && validar_rol_administrador($request);
        }
    ));

    // Endpoint para listar páginas con template landing
    register_rest_route('custom/v1', '/listar-landings', array(
        'methods'  => 'GET',
        'callback' => 'custom_listar_paginas_landing_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));

    // Endpoint para listar categorías de tecnologia y opciones ACF
    register_rest_route('custom/v1', '/listar-categorias-y-opciones', array(
        'methods'  => 'GET',
        'callback' => 'custom_listar_categorias_y_opciones_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));

    // Endpoint para obtener configuraciones de ACF Theme Options
    register_rest_route('custom/v1', '/obtener-configuraciones', array(
        'methods'  => 'GET',
        'callback' => 'custom_obtener_configuraciones_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));

    // Endpoint para guardar configuraciones de ACF Theme Options
    register_rest_route('custom/v1', '/guardar-configuraciones', array(
        'methods'  => 'POST',
        'callback' => 'custom_guardar_configuraciones_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));

    // Endpoint para listar logs
    register_rest_route('custom/v1', '/listar-logs', array(
        'methods'  => 'GET',
        'callback' => 'custom_listar_logs_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));

    // Endpoint para obtener un log individual
    register_rest_route('custom/v1', '/obtener-log/(?P<id>\d+)', array(
        'methods'  => 'GET',
        'callback' => 'custom_obtener_log_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));

    // Nuevo endpoint para reestablecer contraseña (NO requiere autenticación)
    register_rest_route('custom/v1', '/reestablecer-contrasena', array(
        'methods'  => 'POST',
        'callback' => 'custom_reestablecer_contrasena_endpoint',
        'permission_callback' => function () {
            return true;
        }
    ));

    // Endpoint para validar token de reestablecer contraseña (NO requiere autenticación)
    register_rest_route('custom/v1', '/validar-token-reestablecer', array(
        'methods'  => 'POST',
        'callback' => 'custom_validar_token_reestablecer_endpoint',
        'permission_callback' => function () {
            return true;
        }
    ));

    // Endpoint para solo validar token (NO requiere autenticación)
    register_rest_route('custom/v1', '/validar-token', array(
        'methods'  => 'POST',
        'callback' => 'custom_validar_token_endpoint',
        'permission_callback' => function () {
            return true;
        }
    ));

    // Endpoint para generar enlace de reestablecer contraseña (requiere autenticación)
    register_rest_route('custom/v1', '/generar-enlace-reestablecer', array(
        'methods'  => 'POST',
        'callback' => 'custom_generar_enlace_reestablecer_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));

    // Endpoint para eliminar landing (requiere autenticación)
    register_rest_route('custom/v1', '/eliminar-landing/(?P<id>\d+)', array(
        'methods'  => 'DELETE',
        'callback' => 'custom_eliminar_landing_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));

    // Endpoint para publicar landing (requiere autenticación)
    register_rest_route('custom/v1', '/publicar-landing/(?P<id>\d+)', array(
        'methods'  => 'POST',
        'callback' => 'custom_publicar_landing_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));

    register_rest_route('audit/v1', '/propuestas', array(
        'methods' => 'GET',
        'callback' => 'generar_propuestas_ia_full',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));

    // Endpoint para obtener propuesta de fusión por ID del post de auditoría
    register_rest_route('custom/v1', '/obtener-propuesta-fusion/(?P<id>\d+)', array(
        'methods'  => 'GET',
        'callback' => 'custom_obtener_propuesta_fusion_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));

    // Endpoint para listar todos los posts con su estado
    register_rest_route('custom/v1', '/listar-posts-con-estado', array(
        'methods'  => 'GET',
        'callback' => 'custom_listar_posts_con_estado_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));
    
    // Endpoint para desechar propuesta de auditoría
    register_rest_route('custom/v1', '/desechar-propuesta/(?P<id>\d+)', array(
        'methods'  => 'DELETE',
        'callback' => 'custom_desechar_propuesta_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));
    
    // Endpoint para aprobar auditoría de tipo fusión vía API
    register_rest_route('custom/v1', '/aprobar-auditoria-fusion', array(
        'methods'  => 'POST',
        'callback' => 'custom_aprobar_auditoria_fusion_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));
    
    // Endpoint para configurar cronjob de auditoría (activar/desactivar)
    register_rest_route('custom/v1', '/configurar-cron-auditoria', array(
        'methods'  => 'POST',
        'callback' => 'custom_configurar_cron_auditoria_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request) && validar_rol_administrador($request);
        }
    ));
    
    // Endpoint para generar landing con IA
    register_rest_route('custom/v1', '/generar-landing', array(
        'methods'  => 'POST',
        'callback' => 'custom_generar_landing_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));
    
    // Endpoint para obtener tokens consumidos
    register_rest_route('custom/v1', '/obtener-tokens-consumidos', array(
        'methods'  => 'GET',
        'callback' => 'custom_obtener_tokens_consumidos_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));

    // Endpoint para obtener tokens consumidos
    register_rest_route('custom/v1', '/actualizar-prompts', array(
        'methods'  => 'POST',
        'callback' => 'custom_actualizar_prompts_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));
    
    // =========================================================================
    // ENDPOINTS ASÍNCRONOS (JOBS EN SEGUNDO PLANO)
    // =========================================================================
    
    // Endpoint para generar landing de forma asíncrona
    register_rest_route('custom/v1', '/generar-landing-async', array(
        'methods'  => 'POST',
        'callback' => 'custom_generar_landing_async_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));

    // Endpoint para generar contenido (módulo 6) de forma asíncrona
    register_rest_route('custom/v1', '/generar-contenido-async', array(
        'methods'  => 'POST',
        'callback' => 'custom_generar_contenido_async_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));
    
    // Endpoint para listar los contenidos generados (módulo 6)
    register_rest_route('custom/v1', '/listar-contenidos-ia', array(
        'methods'  => 'GET',
        'callback' => 'custom_listar_contenidos_ia_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));
    
    // Endpoint para listar los contenidos automáticos pendientes (módulo 5)
    register_rest_route('custom/v1', '/listar-contenidos-mod5', array(
        'methods'  => 'GET',
        'callback' => 'custom_listar_contenidos_mod5_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));
    
    // Endpoint para auditoría de contenidos de forma asíncrona
    register_rest_route('custom/v1', '/generar-auditoria-async', array(
        'methods'  => 'POST',
        'callback' => 'custom_generar_auditoria_async_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));
    
    // Endpoint para consultar el estado de un job
    register_rest_route('custom/v1', '/estado-job/(?P<id>\d+)', array(
        'methods'  => 'GET',
        'callback' => 'custom_estado_job_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));
    
    // Endpoint para listar todos los jobs
    register_rest_route('custom/v1', '/listar-jobs', array(
        'methods'  => 'GET',
        'callback' => 'custom_listar_jobs_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));

    // Endpoint para eliminar un contenido generado por IA
    register_rest_route('custom/v1', '/eliminar-contenido-ia/(?P<id>\d+)', array(
        'methods'  => 'DELETE',
        'callback' => 'custom_eliminar_contenido_ia_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));

    // Endpoint para programar la publicación de un contenido generado por IA
    register_rest_route('custom/v1', '/programar-contenido-ia/(?P<id>\d+)', array(
        'methods'  => 'POST',
        'callback' => 'custom_programar_contenido_ia_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));

    // Endpoint para publicar directamente un contenido generado por IA
    register_rest_route('custom/v1', '/publicar-contenido-ia/(?P<id>\d+)', array(
        'methods'  => 'POST',
        'callback' => 'custom_publicar_contenido_ia_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));

    // Endpoint para listar contenidos IA inactivos (panel de inactividad)
    register_rest_route('custom/v1', '/listar-contenidos-inactivos', array(
        'methods'  => 'GET',
        'callback' => 'custom_listar_contenidos_inactivos_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));

    // Endpoint para ejecutar manualmente el proceso de inactividad (eliminar vencidos + marcar nuevos)
    register_rest_route('custom/v1', '/ejecutar-proceso-inactividad', array(
        'methods'  => 'POST',
        'callback' => 'custom_ejecutar_proceso_inactividad_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request) && validar_rol_administrador($request);
        }
    ));

    // Endpoint para reactivar manualmente un contenido marcado como inactivo
    register_rest_route('custom/v1', '/reactivar-contenido-ia/(?P<id>\d+)', array(
        'methods'  => 'POST',
        'callback' => 'custom_reactivar_contenido_ia_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));

    // ── MÓDULO 3: Análisis Predictivo de Tendencias ──────────────────────────

    // Lanzar análisis async de tendencias
    register_rest_route('custom/v1', '/mod3/lanzar-analisis', array(
        'methods'  => 'POST',
        'callback' => 'mod3_lanzar_analisis_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request) && validar_rol_administrador($request);
        }
    ));

    // Listar propuestas detectadas (con filtro por estado)
    register_rest_route('custom/v1', '/mod3/propuestas', array(
        'methods'  => 'GET',
        'callback' => 'mod3_listar_propuestas_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));

    // Obtener detalle de una propuesta
    register_rest_route('custom/v1', '/mod3/propuesta/(?P<id>\d+)', array(
        'methods'  => 'GET',
        'callback' => 'mod3_obtener_propuesta_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));

    // Aprobar propuesta y lanzar generación de contenido (Módulo 6)
    register_rest_route('custom/v1', '/mod3/aprobar/(?P<id>\d+)', array(
        'methods'  => 'POST',
        'callback' => 'mod3_aprobar_propuesta_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request) && validar_rol_administrador($request);
        }
    ));

    // Programar contenido de una propuesta (Módulo 3)
    register_rest_route('custom/v1', '/mod3/programar/(?P<id>\d+)', array(
        'methods'  => 'POST',
        'callback' => 'mod3_programar_propuesta_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request) && validar_rol_administrador($request);
        }
    ));

    // Editar programación de paquete editorial
    register_rest_route('custom/v1', '/mod3/editar-programacion/(?P<id>\d+)', array(
        'methods'  => 'POST',
        'callback' => 'mod3_editar_programacion_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request) && validar_rol_administrador($request);
        }
    ));

    // Descartar propuesta
    register_rest_route('custom/v1', '/mod3/descartar/(?P<id>\d+)', array(
        'methods'  => 'DELETE',
        'callback' => 'mod3_descartar_propuesta_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request) && validar_rol_administrador($request);
        }
    ));

    // Obtener configuración del módulo (pesos de scoring, etc.)
    register_rest_route('custom/v1', '/mod3/config', array(
        'methods'  => 'GET',
        'callback' => 'mod3_obtener_config_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));

    // Guardar configuración del módulo
    register_rest_route('custom/v1', '/mod3/config', array(
        'methods'  => 'POST',
        'callback' => 'mod3_guardar_config_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request) && validar_rol_administrador($request);
        }
    ));
    
    register_rest_route('custom/v1', '/mod4/listar-solicitudes', array(
        'methods'  => 'GET',
        'callback' => 'mod4_listar_solicitudes_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));

    // ── MÓDULO 4: Informes de Madurez Digital ────────────────────────────────

    // Generar informe con IA de forma asíncrona
    register_rest_route('custom/v1', '/mod4/generar-informe-async', array(
        'methods'  => 'POST',
        'callback' => 'mod4_generar_informe_async_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));

    // Listar informes generados
    register_rest_route('custom/v1', '/mod4/listar-informes', array(
        'methods'  => 'GET',
        'callback' => 'mod4_listar_informes_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));

    // Obtener detalle de un informe
    register_rest_route('custom/v1', '/mod4/obtener-informe/(?P<id>\d+)', array(
        'methods'  => 'GET',
        'callback' => 'mod4_obtener_informe_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));

    // Eliminar un informe
    register_rest_route('custom/v1', '/mod4/eliminar-informe/(?P<id>\d+)', array(
        'methods'  => 'DELETE',
        'callback' => 'mod4_eliminar_informe_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));

    // Sustituir el PDF de un informe
    register_rest_route('custom/v1', '/mod4/sustituir-informe/(?P<id>\d+)', array(
        'methods'  => 'POST',
        'callback' => 'mod4_sustituir_informe_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));

    // Enviar informe por correo
    register_rest_route('custom/v1', '/mod4/enviar-informe/(?P<id>\d+)', array(
        'methods'  => 'POST',
        'callback' => 'mod4_enviar_informe_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));

    // Comentarios de una solicitud (GET listar, POST crear)
    register_rest_route('custom/v1', '/mod4/comentarios-solicitud/(?P<id>\d+)', array(
        'methods'  => 'GET',
        'callback' => 'mod4_get_comentarios_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));
    register_rest_route('custom/v1', '/mod4/comentarios-solicitud/(?P<id>\d+)', array(
        'methods'  => 'POST',
        'callback' => 'mod4_post_comentario_endpoint',
        'permission_callback' => function ($request) {
            return validar_jwt_auth($request);
        }
    ));
});