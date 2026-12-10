<?php

defined( 'ABSPATH' ) || exit; // [ticn-ia] sin acceso directo
/**
 * Módulo 4 — Informes de Madurez Digital
 *
 * Gestiona la generación asíncrona de informes PDF con IA a partir
 * de las solicitudes del formulario de alta empresa (tcns_alta_empresa).
 *
 * Post type utilizado: informe-madurez
 * Campos ACF necesarios:
 *   solicitud_id, tipo_informe, estado, job_id,
 *   nif_empresa, razon_social, sector, empleados, inicio_actividad, localidad,
 *   consultor_nombre, consultor_email, fecha_consulta, tematica, observaciones,
 *   anotaciones (repeater → file), pdf_final (file)
 */

// ─── Registro del post type ───────────────────────────────────────────────────

add_action('init', 'mod4_registrar_post_type_informe_madurez');
function mod4_registrar_post_type_informe_madurez() {
    if (post_type_exists('informe-madurez')) {
        return;
    }
    register_post_type('informe-madurez', array(
        'label'               => 'Informes de Madurez',
        'labels'              => array(
            'name'          => 'Informes de Madurez',
            'singular_name' => 'Informe de Madurez',
            'add_new_item'  => 'Añadir informe',
            'edit_item'     => 'Editar informe',
        ),
        'public'              => false,
        'show_ui'             => true,
        'show_in_menu'        => true,
        'supports'            => array('title', 'author'),
        'menu_icon'           => 'dashicons-media-document',
        'capability_type'     => 'post',
        'has_archive'         => false,
        'rewrite'             => false,
        'show_in_rest'        => false,
    ));
}


// ─── Helpers internos ─────────────────────────────────────────────────────────

/**
 * Obtiene una fila de tcns_alta_empresa por su ID.
 * Devuelve array asociativo o null.
 */
function mod4_obtener_solicitud_db(int $solicitud_id): ?array {
    global $wpdb;
    $row = $wpdb->get_row(
        $wpdb->prepare("SELECT * FROM tcns_alta_empresa WHERE idempresadb = %d AND status != 'D'", $solicitud_id),
        ARRAY_A
    );
    return $row ?: null;
}

/**
 * Extrae datos de empresa y consulta directamente de la fila tcns_alta_empresa.
 */
function mod4_parsear_solicitud(array $row): array {
    $empleados_labels = array(
        'mas_250'       => 'Más de 250 empleados',
        'entre_50_249'  => 'Entre 50 y 249 empleados',
        'entre_10_49'   => 'Entre 10 y 49 empleados',
        'menos_10'      => 'Menos de 10 empleados',
        'autonomo'      => 'Autónomo sin asalariados',
        'emprendedor'   => 'Emprendedor',
    );
    $actividad_labels = array(
        'menos_5'   => 'Menos de 5 años',
        'entre_5_10'=> 'Entre 5 y 10 años',
        'mas_10'    => 'Más de 10 años',
    );

    $datos_empresa = array(
        'nif_empresa'      => $row['nif_empresa']       ?? '',
        'razon_social'     => $row['razon_social']      ?? '',
        'sector'           => $row['sector']            ?? '',
        'empleados'        => $empleados_labels[$row['empleados'] ?? ''] ?? ($row['empleados'] ?? ''),
        'inicio_actividad' => $actividad_labels[$row['inicio_actividad'] ?? ''] ?? ($row['inicio_actividad'] ?? ''),
        'localidad'        => $row['localidad']         ?? '',
        'provincia'        => $row['provincia']         ?? '',
        'domicilio_social' => $row['domicilio_social']  ?? '',
        'codigo_postal'    => $row['codigo_postal']     ?? '',
        'email'            => $row['email']             ?? '',
        'pagina_web'       => $row['pagina_web']        ?? '',
    );

    $datos_consulta = array(
        'nombre'           => $row['nombre']            ?? '',
        'primer_apellido'  => $row['primer_apellido']   ?? '',
        'segundo_apellido' => $row['segundo_apellido']  ?? '',
        'cargo'            => $row['cargo']             ?? '',
        'email_contacto'   => $row['email_contacto']    ?? '',
        'fecha_consulta'   => $row['fecha_consulta']    ?? '',
        'tematica'         => $row['tematica']          ?? '',
        'observaciones'    => $row['observaciones']     ?? '',
        'presupuesto'      => $row['presupuesto']       ?? '',
        'fecha_inicio'     => $row['plazo']             ?? '',
        'asistentes'       => $row['asistentes']        ?? '',
    );

    return array(
        'datos_empresa'  => $datos_empresa,
        'datos_consulta' => $datos_consulta,
    );
}

/**
 * Construye el array de datos del informe para devolver al frontend.
 */
function mod4_serializar_informe(int $post_id): array {
    $post = get_post($post_id);
    if (!$post || $post->post_type !== 'informe-madurez') {
        return array();
    }

    $tipo_informe   = get_field('tipo_informe', $post_id)   ?: '';
    $estado         = get_field('estado', $post_id)         ?: 'pendiente';
    $job_id         = get_field('job_id', $post_id)         ?: 0;
    $solicitud_id   = get_field('solicitud_id', $post_id)   ?: 0;
    $razon_social   = get_field('razon_social', $post_id)   ?: '';
    $nif            = get_field('nif_empresa', $post_id)    ?: '';
    $sector         = get_field('sector', $post_id)         ?: '';
    $localidad      = get_field('localidad', $post_id)      ?: '';
    $consultor      = get_field('consultor_nombre', $post_id) ?: '';
    $email_empresa  = get_field('consultor_email', $post_id)  ?: '';
    $fecha_consulta = get_field('fecha_consulta', $post_id) ?: '';

    $pdf_final    = get_field('pdf_final', $post_id);
    $url_pdf      = '';
    if (!empty($pdf_final)) {
        $url_pdf = is_array($pdf_final) ? ($pdf_final['url'] ?? '') : wp_get_attachment_url($pdf_final);
    }

    $tipo_labels = array(
        'recomendaciones'       => 'Informe de Recomendaciones',
        'estrategia_digital'    => 'Informe de Estrategia Digital',
        'transformacion_digital'=> 'Plan de Transformación Digital',
    );

    // Autor del post
    $autor_obj   = get_user_by('id', $post->post_author);
    $autor_nombre = $autor_obj ? ($autor_obj->display_name ?: $autor_obj->user_login) : 'Sistema';
    $autor_rol    = '';
    if ($autor_obj) {
        $roles     = $autor_obj->roles;
        $autor_rol = !empty($roles) ? strtoupper($roles[0]) : '';
    }

    return array(
        'id'             => $post_id,
        'solicitud_id'   => intval($solicitud_id),
        'tipo_informe'   => $tipo_informe,
        'tipologia'      => $tipo_labels[$tipo_informe] ?? $tipo_informe,
        'estado'         => strtoupper($estado),
        'job_id'         => intval($job_id),
        'fecha_creacion' => get_the_date('c', $post_id),
        'url_pdf'        => $url_pdf,
        'autor'          => $autor_nombre,
        'autor_rol'      => $autor_rol,
        'datos_empresa'  => array(
            'razon_social'    => $razon_social,
            'nif_empresa'     => $nif,
            'sector'          => $sector,
            'localidad'       => $localidad,
            'email'           => $email_empresa,
            'fecha_consulta'  => $fecha_consulta,
            'consultor'       => $consultor,
        ),
    );
}

/**
 * Sube un archivo al media library de WordPress y devuelve el attachment ID.
 * $file_data debe tener las claves 'name' y 'tmp_name'.
 */
function mod4_subir_archivo_a_media(array $file_data, string $titulo = '', int $parent_id = 0): int|WP_Error {
    if (!function_exists('wp_handle_upload')) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
    }
    if (!function_exists('media_handle_upload')) {
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
    }

    $nombre_original = $file_data['name'] ?? '';
    // [ticn-ia] Nombre no adivinable: los informes contienen datos de empresas.
    $file_data['name'] = ticn_ia_nombre_privado($nombre_original);
    $overrides = array('test_form' => false);
    $uploaded  = wp_handle_upload($file_data, $overrides);

    if (isset($uploaded['error'])) {
        return new WP_Error('upload_error', $uploaded['error']);
    }

    $attachment = array(
        'post_mime_type' => $uploaded['type'],
        'post_title'     => sanitize_file_name($titulo ?: $nombre_original),
        'post_content'   => '',
        'post_status'    => 'inherit',
        'post_parent'    => $parent_id,
    );

    $attachment_id = wp_insert_attachment($attachment, $uploaded['file'], $parent_id);
    if (is_wp_error($attachment_id)) {
        return $attachment_id;
    }
    ticn_ia_marcar_adjunto_privado($attachment_id);

    require_once ABSPATH . 'wp-admin/includes/image.php';
    $metadata = wp_generate_attachment_metadata($attachment_id, $uploaded['file']);
    wp_update_attachment_metadata($attachment_id, $metadata);

    return $attachment_id;
}

/**
 * Extrae el texto plano de un archivo DOCX o PDF.
 * DOCX: descomprime el ZIP y lee word/document.xml.
 * PDF:  intenta pdftotext vía shell; si no está disponible, lee el stream crudo.
 */
function mod4_extraer_texto_archivo(string $file_path): string {
    $ext = strtolower(pathinfo($file_path, PATHINFO_EXTENSION));

    if ($ext === 'docx') {
        $zip = new ZipArchive();
        if ($zip->open($file_path) === true) {
            $xml = $zip->getFromName('word/document.xml');
            $zip->close();
            if ($xml !== false) {
                $text = strip_tags(str_replace(
                    array('</w:p>', '</w:tr>', '<w:br/>'),
                    array("\n", "\n", "\n"),
                    $xml
                ));
                return trim($text);
            }
        }
        return '';
    }

    if ($ext === 'pdf') {
        // Intentar pdftotext si está disponible
        if (function_exists('shell_exec') && !in_array('shell_exec', array_map('trim', explode(',', ini_get('disable_functions'))))) {
            $escaped = escapeshellarg($file_path);
            $text    = @shell_exec("pdftotext {$escaped} - 2>/dev/null");
            if (!empty($text)) {
                return trim($text);
            }
        }
        // Fallback: extrae texto ASCII del stream binario
        $content = @file_get_contents($file_path);
        if ($content === false) {
            return '';
        }
        $text = preg_replace('/[^\x20-\x7E\n\r\t]/', ' ', $content);
        $text = preg_replace('/\s{3,}/', "\n", $text);
        return trim($text);
    }

    return '';
}

/**
 * Llama a OpenAI para generar el contenido del informe.
 * Devuelve string con el texto generado o WP_Error.
 */
function mod4_invocar_ia_informe(string $tipo_informe, array $datos_empresa, array $datos_consulta, string $anotaciones_texto, string $comentarios_texto = ''): string|WP_Error {
    set_time_limit(0);

    $api_key = ticn_ia_openai_key();
    if (empty($api_key)) {
        return new WP_Error('no_api_key', 'No se ha configurado la clave de API de OpenAI.');
    }

    $razon_social   = $datos_empresa['razon_social']    ?? 'N/A';
    $sector         = $datos_empresa['sector']          ?? 'N/A';
    $empleados      = $datos_empresa['empleados']       ?? 'N/A';
    $localidad      = $datos_empresa['localidad']       ?? 'N/A';
    $pagina_web     = $datos_empresa['pagina_web']      ?? '';
    $tematica       = $datos_consulta['tematica']       ?? 'Transformación Digital';
    $observaciones  = $datos_consulta['observaciones']  ?? '';
    $presupuesto    = $datos_consulta['presupuesto']    ?? '';
    $fecha_inicio   = $datos_consulta['fecha_inicio']   ?? '';

    $web_line = $pagina_web ? "Página web de la empresa: {$pagina_web} (IMPORTANTE: analiza y basa tus recomendaciones web, SEO y presencia digital en esta URL real)" : '';

    $contexto_empresa = <<<EMPRESA
Empresa: {$razon_social}
Sector: {$sector}
Número de empleados: {$empleados}
Localidad: {$localidad}
{$web_line}
Temática de consultoría: {$tematica}
Observaciones del consultor: {$observaciones}
Presupuesto máximo: {$presupuesto}
Fecha estimada de inicio: {$fecha_inicio}
EMPRESA;

    $notas_bloque = '';
    if (!empty(trim($anotaciones_texto))) {
        $notas_bloque = "\n\n=== ANOTACIONES DE LA ENTREVISTA ===\n" . mb_substr($anotaciones_texto, 0, 8000);
    }

    $comentarios_bloque = '';
    if (!empty(trim($comentarios_texto))) {
        $comentarios_bloque = "\n\n=== COMENTARIOS INTERNOS DEL CONSULTOR ===\n(Observaciones y notas añadidas por el equipo consultor durante el seguimiento de esta empresa. Tenlas muy en cuenta para personalizar el informe.)\n" . mb_substr($comentarios_texto, 0, 3000);
    }

    switch ($tipo_informe) {
        case 'recomendaciones':
            $tipo_label  = 'Informe de Recomendaciones';
            $instruccion = <<<INSTR
Redacta un INFORME DE RECOMENDACIONES para la empresa. Estructura el informe con las siguientes secciones, usando EXACTAMENTE este formato para cada una:

[SECCION: Resumen Ejecutivo]
2-3 párrafos sobre la situación actual de la empresa, sus necesidades y el objetivo del informe.
[/SECCION]

[SECCION: Kit Digital]
Explica qué es el Kit Digital, cómo funciona (bono digital, agentes digitalizadores), requisitos y pasos para solicitarlo. Adapta la explicación al perfil de la empresa.
[/SECCION]

[SECCION: Agentes Digitalizadores Recomendados]
Lista al menos 3 proveedores tecnológicos recomendados con: nombre, descripción del servicio, por qué encaja con esta empresa, y datos de contacto ficticios de ejemplo.
[/SECCION]

[SECCION: Ayudas y Subvenciones Públicas]
Detalla las ayudas disponibles: Kit Digital, Xpande Digital, subvenciones autonómicas de la Comunitat Valenciana, CDTI. Indica importes, requisitos y cómo solicitarlas.
[/SECCION]

[SECCION: Próximos Pasos Recomendados]
Lista de 5-7 acciones concretas que la empresa debería ejecutar a corto plazo (en orden de prioridad).
[/SECCION]

Tono: profesional, claro y orientado a resultados. Escribe el contenido de cada sección en texto plano con párrafos y listas con guión (-).
INSTR;
            break;

        case 'estrategia_digital':
            $tipo_label  = 'Informe de Estrategia Digital';
            $instruccion = <<<INSTR
Redacta un INFORME DE ESTRATEGIA DIGITAL para la empresa. Usa EXACTAMENTE este formato de etiquetas:

[SECCION: Descripción]
Descripción detallada de la empresa: actividad principal, productos o servicios que ofrece, clientes objetivo, propuesta de valor diferencial y trayectoria.
[/SECCION]

[SECCION: Situación Actual]
Análisis de la situación digital actual: herramientas digitales en uso, presencia online (web, redes sociales), forma de captación de clientes, nivel de digitalización alcanzado y principales retos identificados.
[/SECCION]

[TITULO: ESTRATEGIA DIGITAL]

[SUBSECCION: Auditoría y optimización web]
Análisis de la web corporativa actual: estructura, diseño, velocidad de carga (PageSpeed Insights), SEO técnico y de contenidos, experiencia de usuario (UX). Acciones recomendadas con pasos concretos y priorizados.
[/SUBSECCION]

[SUBSECCION: LinkedIn como canal de referencia]
Estrategia de LinkedIn para esta empresa: tipo de contenido técnico a publicar, frecuencia recomendada, cómo usar las invitaciones mensuales para hacer crecer la página, campañas de LinkedIn Ads segmentadas, marca personal del equipo directivo.
[/SUBSECCION]

[SUBSECCION: Captación de leads y marketing de contenidos]
Estrategia de contenidos: blog técnico, guías o plantillas descargables como lead magnets, embudos de captación automatizados, plataformas de email marketing recomendadas (Brevo, Mailchimp, ActiveCampaign) y plan de seguimiento.
[/SUBSECCION]

[SUBSECCION: Herramientas de gestión interna y relación con clientes]
Recomendaciones de CRM (Zoho, HubSpot, Odoo) adaptadas al modelo de trabajo de la empresa, herramientas de gestión de proyectos (ClickUp, Trello, Notion), sistemas de seguimiento de bolsas de horas y soporte técnico. Ventajas y criterios de selección.
[/SUBSECCION]

[SUBSECCION: Estrategia de marketing digital]
Definición de buyer personas, diseño de funnels de captación, publicidad digital recomendada (Google Ads, Meta Ads, LinkedIn Ads), métricas clave (KPIs) a monitorizar y presupuesto orientativo.
[/SUBSECCION]

[SUBSECCION: Posibles alianzas y expansión comercial]
Sinergias con empresas del sector, participación en ferias y congresos técnicos, acuerdos con aceleradoras o viveros industriales, partnerships estratégicos y cómo monetizarlos.
[/SUBSECCION]

REGLAS DE FORMATO OBLIGATORIAS:
- Tono profesional y estratégico.
- Cada SECCION debe tener al menos 3-4 párrafos.
- Cada SUBSECCION debe incluir obligatoriamente: 1-2 párrafos de contexto + la línea exacta "Acciones recomendadas:" + una lista de al menos 4-6 acciones concretas con guión (-).
- Si hay herramientas o ejemplos, ponlos también en lista con guión (-).
- Escribe siempre en español. NO uses JSON, HTML ni explicaciones fuera de las etiquetas.
INSTR;
            break;

        case 'transformacion_digital':
        default:
            $tipo_label  = 'Plan de Transformación Digital';
            $instruccion = <<<INSTR
Redacta un PLAN DE TRANSFORMACIÓN DIGITAL completo y detallado para la empresa. Usa EXACTAMENTE este formato con los tags indicados. No añadas texto fuera de los tags.

[SECCION: Resumen Ejecutivo del Plan]
3-4 párrafos: contexto de la consultoría realizada por TICNegocios con la empresa, principales necesidades digitales identificadas, líneas estratégicas del plan y resultado esperado. Listado numerado de los 5-7 puntos clave identificados en la consultoría.
[/SECCION]

[TITULO: ANÁLISIS DE SITUACIÓN]

[SUBSECCION: Nivel de Madurez Digital]
Evaluación global del nivel de madurez (Incipiente / Emergente / Avanzado / Innovador) con justificación de 2-3 frases.

Análisis por las 5 áreas clave. Para cada área escribe el nombre en mayúsculas como subtítulo, el nivel asignado y 2-3 párrafos de justificación con lista de aspectos concretos observados:

ESTRATEGIA DIGITAL:
Nivel y análisis de la visión y planificación digital de la empresa.
- [aspectos concretos observados]

CLIENTES Y CANALES:
Nivel y análisis de canales de captación, comunicación y relación con clientes.
- [aspectos concretos observados]

PROCESOS INTERNOS:
Nivel y análisis de digitalización de procesos operativos y administrativos.
- [aspectos concretos observados]

PERSONAS Y CULTURA DIGITAL:
Nivel y análisis de competencias digitales del equipo y cultura de innovación.
- [aspectos concretos observados]

TECNOLOGÍAS Y SISTEMAS:
Nivel y análisis de herramientas y sistemas tecnológicos en uso.
- [aspectos concretos observados]
[/SUBSECCION]

[SUBSECCION: Análisis DAFO Estratégico]
Análisis DAFO completo con 4-5 puntos por cuadrante:

DEBILIDADES:
- [lista de debilidades internas]

AMENAZAS:
- [lista de amenazas del entorno]

FORTALEZAS:
- [lista de fortalezas internas]

OPORTUNIDADES:
- [lista de oportunidades del entorno]

ANÁLISIS CAME — acciones para cada cuadrante:

Corregir debilidades:
- [acciones]

Afrontar amenazas:
- [acciones]

Mantener fortalezas:
- [acciones]

Explotar oportunidades:
- [acciones]
[/SUBSECCION]

[TITULO: RECOMENDACIONES Y AUDITORÍA]

[SUBSECCION: Comunicación y Presencia Web]
Análisis de la web actual: UX/UI, velocidad y rendimiento (PageSpeed), salud SEO, estructura de contenidos, multilenguaje si aplica. 2-3 párrafos de diagnóstico.

Acciones recomendadas:
- [lista de 5-7 acciones concretas priorizadas con herramientas sugeridas]
[/SUBSECCION]

[SUBSECCION: Redes Sociales]
Diagnóstico de presencia en RRSS actuales: qué plataformas usa, frecuencia, tipo de contenido, engagement. 2 párrafos.

Plan de contenidos recomendado por plataforma (LinkedIn, Instagram, Facebook, TikTok según aplique): frecuencia, tipo de publicaciones, tono.

Acciones recomendadas:
- [lista de 4-6 acciones]
[/SUBSECCION]

[SUBSECCION: WhatsApp Business]
Situación actual del uso de WhatsApp para comunicaciones de empresa. Beneficios de WhatsApp Business para este tipo de negocio. 1-2 párrafos.

Acciones recomendadas:
- [lista de 4-5 acciones: perfil empresa, catálogo, respuestas automáticas, etiquetas, integración CRM]
[/SUBSECCION]

[SUBSECCION: Otras Acciones de Difusión]
Email marketing: estado actual y recomendaciones (herramienta, segmentación, newsletters).
Marketing de contenidos: blog, vídeo, podcast si aplica.
Publicidad digital: Google Ads, Meta Ads — cuándo y cómo.

Acciones recomendadas:
- [lista de 4-6 acciones]
[/SUBSECCION]

[SUBSECCION: Actividades de Captación]
Estrategia de captación online: lead magnets, formularios, landing pages, webinars, guías descargables. 2 párrafos.
Captación offline y networking: eventos, ferias, cámaras de comercio. 1 párrafo.

Acciones recomendadas:
- [lista de 4-6 acciones priorizadas]
[/SUBSECCION]

[SUBSECCION: Herramientas de Gestión Interna]
Diagnóstico de herramientas actuales: CRM, ERP, gestión documental, facturación, comunicación interna. 2 párrafos.

Recomendaciones con ejemplos de soluciones específicas:
- CRM: [herramienta recomendada + justificación]
- Gestión documental: [herramienta + justificación]
- Comunicación interna: [herramienta + justificación]
- Automatización de procesos: [herramienta + justificación]
- Si aplica, plataforma LMS para formación interna o de clientes: [herramienta + justificación]

Acciones recomendadas:
- [lista de 4-5 acciones de implantación]
[/SUBSECCION]

[TITULO: OTRAS IDEAS Y RECOMENDACIONES]

[SUBSECCION: Metodología de Trabajo Interna]
Recomendaciones sobre gestión de proyectos y metodologías ágiles adaptadas al tamaño y sector de la empresa. Herramientas concretas (Trello, Asana, Notion, ClickUp…). 2 párrafos + lista de acciones.

Acciones recomendadas:
- [lista de 3-4 acciones]
[/SUBSECCION]

[SUBSECCION: Ciberseguridad]
Diagnóstico del nivel de ciberseguridad actual. Principales riesgos para este tipo de empresa. Herramientas y buenas prácticas recomendadas. Mención al programa INCIBE y ayudas disponibles. 2 párrafos.

Acciones recomendadas:
- [lista de 4-5 acciones: contraseñas, 2FA, backups, antivirus, formación equipo]
[/SUBSECCION]

[SUBSECCION: Inteligencia Artificial y Tecnología de Interés]
Herramientas de IA aplicables al negocio de la empresa: generación de contenido, atención al cliente (chatbots), análisis de datos, automatización de tareas repetitivas. Ejemplos concretos con herramientas actuales (ChatGPT, Copilot, Gemini, etc.). 2 párrafos.

Otras tecnologías de interés para el sector (IoT, Big Data, automatización, etc.) si aplica. 1 párrafo.

Acciones recomendadas:
- [lista de 3-5 acciones de adopción de IA]
[/SUBSECCION]

[TITULO: CALENDARIO Y PLAN DE ACCIÓN]

[SECCION: Plan de Acción a 6 Meses]
Organiza las acciones en 3 bloques temporales. Para cada bloque lista las acciones por área:

PRIMER TRIMESTRE (Meses 1-3) — Acciones urgentes y de rápido impacto:
- Web: [acciones]
- RRSS y comunicación: [acciones]
- Herramientas de gestión: [acciones]
- Otros: [acciones]

SEGUNDO TRIMESTRE (Meses 4-6) — Consolidación y crecimiento:
- Web: [acciones]
- RRSS y comunicación: [acciones]
- Herramientas de gestión: [acciones]
- Otros: [acciones]

HORIZONTE 6-12 MESES — Proyectos estratégicos:
- [proyectos de mayor envergadura y visión a medio plazo]
[/SECCION]

[TITULO: AYUDAS PARA DIGITALIZAR E INNOVAR]

[SECCION: Ayudas Disponibles]
KIT DIGITAL:
Programa de subvenciones para pymes. Importes según segmento: Segmento A (10-49 empleados): hasta 12.000€; Segmento B (3-9 empleados): hasta 6.000€; Segmento C (0-2 empleados): hasta 2.000€. Soluciones financiables: sitio web y presencia en internet, comercio electrónico, gestión de RRSS, gestión de clientes (CRM), BI y analítica, ciberseguridad, factura electrónica, comunicaciones seguras. Cómo solicitarlo: acelerapyme.gob.es.

XPANDE DIGITAL:
Programa de la Cámara de Comercio para internacionalización digital. Para empresas con vocación exportadora. Ayudas de hasta 9.000€ (cofinanciado 50%). Incluye plan de marketing digital internacional.

SUBVENCIONES COMUNITAT VALENCIANA:
Mencionar las líneas de IVACE Digital, IVACE+i para digitalización e innovación de pymes valencianas. Enlace: ivace.es.

CDTI / NEOTEC:
Para proyectos de I+D+i con componente tecnológico. Préstamos parcialmente reembolsables. cdti.es.

PROGRAMA ACTIVA INDUSTRIA 4.0:
Para empresas industriales que quieran adoptar tecnologías de la Industria 4.0. Diagnóstico gratuito y apoyo a proyectos de transformación.
[/SECCION]

[TITULO: RECURSOS DE INTERÉS]

[SECCION: Recursos]
PORTAL TICNEGOCIOS:
Acceso a recursos, guías, herramientas y asesoramiento personalizado de la Oficina de Transformación Digital. tic-negocios.devhelphumans.digital

SKYLAB VALENCIA:
Espacio de innovación y emprendimiento digital de la Cámara de Comercio de Valencia. Talleres, formación y networking para empresas en transformación digital.

ACTIVA INDUSTRIA 4.0:
Red de centros de difusión de tecnología. Diagnósticos y proyectos piloto gratuitos para pymes industriales. activaindustria.es

INCIBE — CIBERSEGURIDAD:
Recursos gratuitos de ciberseguridad para empresas: guías, herramientas, línea de ayuda 017. incibe.es

ACELERA PYME:
Portal oficial del programa Kit Digital con catálogo de agentes digitalizadores homologados. acelerapyme.gob.es

Para más información sobre ayudas y subvenciones disponibles, contacta con TICNegocios en la Cámara de Comercio de Valencia.
[/SECCION]

Normas de formato:
- Usa listas con guión (-) para todas las enumeraciones de 3 o más elementos.
- Usa párrafos de texto fluido para análisis y diagnósticos.
- Los subtítulos dentro de subsecciones en MAYÚSCULAS seguidos de dos puntos.
- Contenido extenso y detallado, adaptado específicamente a la empresa según sus datos y las anotaciones del consultor.
INSTR;
            break;
    }

    $system_prompt = 'Eres un consultor experto en transformación digital de la Oficina de Transformación Digital de TICNegocios (Cámara de Comercio de Valencia). Redactas informes profesionales, rigurosos y personalizados para empresas. Responde siempre en español.';

    $acf_key_map = array(
        'recomendaciones'        => 'system_prompt_informe_de_recomendaciones',
        'estrategia_digital'     => 'system_prompt_informe_de_estrategia_digital',
        'transformacion_digital' => 'system_prompt_plan_de_transformacion_digital',
    );
    $acf_key = $acf_key_map[$tipo_informe] ?? '';
    if ($acf_key) {
        $custom_prompt = trim(get_field($acf_key, 'option') ?: '');
        if ($custom_prompt !== '') {
            $system_prompt .= "\n\n" . $custom_prompt;
        }
    }

    $user_prompt = <<<PROMPT
{$instruccion}

=== DATOS DE LA EMPRESA ===
{$contexto_empresa}{$notas_bloque}{$comentarios_bloque}

REGLA ESTRICTA: Responde SOLO con el contenido del informe usando las secciones indicadas. Sin JSON, sin código, sin explicaciones fuera del informe.
PROMPT;

    $body = array(
        'model'       => ticn_ia_modelo_chat(),
        'messages'    => array(
            array('role' => 'system', 'content' => $system_prompt),
            array('role' => 'user',   'content' => $user_prompt),
        ),
        'temperature' => 0.7,
        'max_tokens'  => $tipo_informe === 'transformacion_digital' ? 10000 : 4000,
    );

    $response = wp_remote_post('https://api.openai.com/v1/chat/completions', array(
        'headers' => array(
            'Authorization' => 'Bearer ' . $api_key,
            'Content-Type'  => 'application/json',
        ),
        'body'    => json_encode($body),
        'timeout' => 3600,
    ));

    if (is_wp_error($response)) {
        return new WP_Error('api_error', 'Error de conexión con OpenAI: ' . $response->get_error_message());
    }

    $raw = json_decode(wp_remote_retrieve_body($response), true);

    if (isset($raw['usage']['total_tokens']) && function_exists('registrar_consumo_tokens')) {
        registrar_consumo_tokens($raw['usage']['total_tokens'], get_current_user_id());
    }

    if (empty($raw['choices'][0]['message']['content'])) {
        $error_detalle = isset($raw['error']['message']) ? $raw['error']['message'] : 'Respuesta inesperada de OpenAI.';
        return new WP_Error('api_error', $error_detalle);
    }

    return $raw['choices'][0]['message']['content'];
}

/**
 * Parsea el texto de IA en secciones estructuradas con tipo:
 *   [TITULO: name]              → titulo_seccion (título de grupo, sin contenido)
 *   [SECCION: name]...[/SECCION]     → banner (caja azul con borde)
 *   [SUBSECCION: name]...[/SUBSECCION] → subseccion (encabezado azul inline)
 */
function mod4_parsear_secciones(string $texto): array {
    // Busca todos los tags de apertura con su posición (no depende de tags de cierre)
    $marcadores = array();

    preg_match_all('/\[(TITULO|SECCION|SUBSECCION):\s*(.*?)\]/s', $texto, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

    foreach ($matches as $m) {
        $tipo_tag = $m[1][0];
        $titulo   = trim($m[2][0]);
        $pos_ini  = $m[0][1];
        $pos_fin  = $pos_ini + strlen($m[0][0]);

        $tipo = match($tipo_tag) {
            'TITULO'    => 'titulo_seccion',
            'SECCION'   => 'banner',
            'SUBSECCION'=> 'subseccion',
            default     => 'banner',
        };

        $marcadores[] = array('tipo' => $tipo, 'titulo' => $titulo, 'tag_ini' => $pos_ini, 'tag_fin' => $pos_fin);
    }

    if (empty($marcadores)) {
        ticn_ia_log('[Mod4] parsear_secciones: sin tags encontrados. Primeros 300 chars: ' . substr($texto, 0, 300));
        return array(array('titulo' => 'Contenido del Informe', 'contenido' => trim($texto), 'tipo' => 'banner'));
    }

    $total   = count($marcadores);
    $result  = array();
    $len_tex = strlen($texto);

    for ($i = 0; $i < $total; $i++) {
        $m    = $marcadores[$i];
        $tipo = $m['tipo'];

        if ($tipo === 'titulo_seccion') {
            $result[] = array('titulo' => $m['titulo'], 'contenido' => '', 'tipo' => 'titulo_seccion');
            continue;
        }

        // Contenido: desde fin del tag de apertura hasta inicio del siguiente marcador (o fin del texto)
        $cont_ini  = $m['tag_fin'];
        $cont_fin  = isset($marcadores[$i + 1]) ? $marcadores[$i + 1]['tag_ini'] : $len_tex;
        $contenido = substr($texto, $cont_ini, $cont_fin - $cont_ini);

        // Eliminar tag de cierre si está presente al final
        $contenido = preg_replace('/\[\/(SECCION|SUBSECCION)\]\s*$/s', '', $contenido);
        $contenido = trim($contenido);

        $result[] = array('titulo' => $m['titulo'], 'contenido' => $contenido, 'tipo' => $tipo);
    }

    return $result;
}

/**
 * Convierte texto plano con saltos de línea a párrafos y listas HTML.
 */
function mod4_texto_a_html(string $texto): string {
    $lineas    = explode("\n", trim($texto));
    $html      = '';
    $en_lista  = false;
    foreach ($lineas as $linea) {
        $linea = trim($linea);
        if ($linea === '') {
            if ($en_lista) { $html .= '</ul>'; $en_lista = false; }
            continue;
        }
        // Detectar viñeta (-, •, *, 1., 2., etc.)
        if (preg_match('/^[-•*]\s+(.+)$/', $linea, $m) || preg_match('/^\d+\.\s+(.+)$/', $linea, $m)) {
            if (!$en_lista) { $html .= '<ul>'; $en_lista = true; }
            $html .= '<li>' . esc_html($m[1]) . '</li>';
        } else {
            if ($en_lista) { $html .= '</ul>'; $en_lista = false; }
            // Detectar subtítulo (línea corta en mayúsculas o terminada en :)
            if (strlen($linea) < 80 && (strtoupper($linea) === $linea || substr($linea, -1) === ':')) {
                $html .= '<p class="subtitulo">' . esc_html($linea) . '</p>';
            } else {
                $html .= '<p>' . esc_html($linea) . '</p>';
            }
        }
    }
    if ($en_lista) { $html .= '</ul>'; }
    return $html;
}

/**
 * Genera el HTML del informe según tipo. Devuelve string HTML completo.
 */
function mod4_construir_html_informe(string $tipo_informe, string $contenido_texto, string $razon_social, int $post_id): string {
    $tipo_labels = array(
        'recomendaciones'        => 'INFORME DE RECOMENDACIONES',
        'estrategia_digital'     => 'INFORME DE ESTRATEGIA DIGITAL',
        'transformacion_digital' => 'PLAN DE TRANSFORMACIÓN DIGITAL',
    );
    $tipo_label    = $tipo_labels[$tipo_informe] ?? 'INFORME';
    $secciones     = mod4_parsear_secciones($contenido_texto);

    $nif           = esc_html(get_field('nif_empresa', $post_id)    ?: '');
    $sector        = esc_html(get_field('sector', $post_id)         ?: '');
    $empleados     = esc_html(get_field('empleados', $post_id)      ?: '');
    $localidad     = esc_html(get_field('localidad', $post_id)      ?: '');
    $consultor     = esc_html(get_field('consultor_nombre', $post_id) ?: '');
    $email         = esc_html(get_field('consultor_email', $post_id)  ?: '');
    $fecha         = esc_html(get_field('fecha_consulta', $post_id)   ?: date('d/m/Y'));
    $razon_esc     = esc_html($razon_social);
    $mes_anio      = strtoupper(date_i18n('F Y'));

    // ─── CSS base compartido ──────────────────────────────────────────────
    $css_base = '
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: Arial, Helvetica, sans-serif; font-size: 11pt; color: #1C1F24; background: #fff; }
        @page { size: A4; margin: 20mm 18mm 20mm 18mm; }
        @media print { .no-print { display: none !important; } body { margin: 0; } }
        ul { padding-left: 20px; margin: 6px 0 10px; }
        li { margin-bottom: 4px; line-height: 1.5; }
        p  { margin: 0 0 8px; line-height: 1.6; }
        p.subtitulo { font-weight: bold; margin-top: 10px; }
        .page { page-break-after: always; padding: 0; }
        .page:last-child { page-break-after: avoid; }
        /* Botón imprimir */
        .btn-print {
            position: fixed; bottom: 24px; right: 24px; z-index: 9999;
            background: #38b6ff; color: #fff; border: none; border-radius: 8px;
            padding: 12px 22px; font-size: 14px; font-weight: bold; cursor: pointer;
            box-shadow: 0 4px 12px rgba(56,182,255,.4);
        }
        .btn-print:hover { background: #1a9fe0; }
    ';

    // ─── Variables de color por tipo ──────────────────────────────────────
    if ($tipo_informe === 'transformacion_digital') {
        $color_primario  = '#1a2a6c';
        $color_secundario = '#003b8e';
        $color_acento    = '#e8eaf6';
        $color_seccion   = '#1a2a6c';
        $color_header_txt = '#ffffff';
    } else {
        $color_primario   = '#38b6ff';
        $color_secundario = '#1a9fe0';
        $color_acento     = '#e8f6ff';
        $color_seccion    = '#38b6ff';
        $color_header_txt = '#ffffff';
    }

    // ─── LOGO inline (SVG simplificado TICNegocios) ───────────────────────
    $logo_tic = '<span style="display:inline-flex;align-items:center;gap:6px;">
        <svg width="28" height="28" viewBox="0 0 40 40" fill="none" xmlns="http://www.w3.org/2000/svg">
          <circle cx="20" cy="20" r="20" fill="' . $color_primario . '"/>
          <text x="20" y="26" text-anchor="middle" font-family="Arial" font-size="18" font-weight="bold" fill="#fff">C</text>
          <path d="M28 20 L34 20" stroke="#fff" stroke-width="2.5" stroke-linecap="round"/>
          <polygon points="33,17 37,20 33,23" fill="#fff"/>
        </svg>
        <span style="font-family:Arial;font-weight:bold;font-size:13pt;color:' . $color_primario . ';">Tecnología<br><span style="font-weight:normal;font-size:8pt;">para los negocios</span></span>
    </span>';

    $logo_camara = '<span style="font-family:Georgia,serif;font-size:14pt;color:#d4001a;font-weight:bold;letter-spacing:1px;">cámara<br><span style="font-size:9pt;color:#333;font-weight:normal;letter-spacing:0;">Valencia</span></span>';

    // ─── HEADER de página (pequeño, para páginas interiores) ─────────────
    $header_pagina = '
    <table width="100%" style="border-bottom:2px solid ' . $color_primario . ';padding-bottom:8px;margin-bottom:20px;">
      <tr>
        <td>' . $logo_tic . '</td>
        <td align="right">' . $logo_camara . '</td>
      </tr>
    </table>';

    // ─── FOOTER de página ─────────────────────────────────────────────────
    $footer_pagina = '
    <table width="100%" style="border-top:1px solid #ddd;margin-top:30px;padding-top:8px;">
      <tr>
        <td style="font-size:8pt;color:#888;">&#9679; Poeta Querol, 15 · 46002 Valencia</td>
        <td align="center" style="font-size:8pt;color:#888;">&#128222; 963 103 924</td>
        <td align="right" style="font-size:8pt;color:#888;">&#127760; ticnegocios.es</td>
      </tr>
    </table>';

    // ─── Sección de datos empresa ─────────────────────────────────────────
    $bloque_empresa = '
    <div style="background:' . $color_acento . ';border-left:5px solid ' . $color_primario . ';padding:14px 18px;margin-bottom:20px;border-radius:0 6px 6px 0;">
      <table width="100%"><tr>
        <td width="50%">
          <p><strong>Empresa:</strong> ' . $razon_esc . '</p>
          ' . ($nif ? '<p><strong>NIF/CIF:</strong> ' . $nif . '</p>' : '') . '
          ' . ($sector ? '<p><strong>Sector:</strong> ' . $sector . '</p>' : '') . '
          ' . ($localidad ? '<p><strong>Localidad:</strong> ' . $localidad . '</p>' : '') . '
        </td>
        <td width="50%">
          ' . ($consultor ? '<p><strong>Consultor:</strong> ' . $consultor . '</p>' : '') . '
          ' . ($fecha ? '<p><strong>Fecha consulta:</strong> ' . $fecha . '</p>' : '') . '
          ' . ($empleados ? '<p><strong>Empleados:</strong> ' . $empleados . '</p>' : '') . '
          ' . ($email ? '<p><strong>Email:</strong> ' . $email . '</p>' : '') . '
        </td>
      </tr></table>
    </div>';

    // ─── Construir secciones de contenido ─────────────────────────────────
    $html_secciones = '';
    foreach ($secciones as $sec) {
        $titulo_sec   = esc_html($sec['titulo']);
        $contenido_sec = mod4_texto_a_html($sec['contenido']);
        $html_secciones .= '
        <div style="margin-bottom:28px;">
          <div style="background:' . $color_seccion . ';color:' . $color_header_txt . ';padding:10px 16px;border-radius:4px 4px 0 0;margin-bottom:0;">
            <strong style="font-size:12pt;text-transform:uppercase;letter-spacing:.5px;">' . $titulo_sec . '</strong>
          </div>
          <div style="background:#fff;border:1px solid #ddd;border-top:none;padding:16px 18px;border-radius:0 0 4px 4px;">
            ' . $contenido_sec . '
          </div>
        </div>';
    }

    // ─── PORTADA ──────────────────────────────────────────────────────────
    if ($tipo_informe === 'transformacion_digital') {
        $portada = '
        <div class="page" style="background:linear-gradient(135deg,' . $color_primario . ' 0%,' . $color_secundario . ' 60%,#2c3e8a 100%);height:297mm;position:relative;display:flex;flex-direction:column;justify-content:flex-end;padding:50px 50px 60px;">
          <!-- Patrón decorativo -->
          <div style="position:absolute;top:40px;right:40px;width:220px;height:220px;opacity:.12;">
            <svg viewBox="0 0 200 200" xmlns="http://www.w3.org/2000/svg" width="220" height="220">
              <circle cx="100" cy="100" r="90" stroke="white" stroke-width="1" fill="none"/>
              <circle cx="100" cy="100" r="70" stroke="white" stroke-width="1" fill="none"/>
              <circle cx="100" cy="100" r="50" stroke="white" stroke-width="1" fill="none"/>
              <line x1="10" y1="100" x2="190" y2="100" stroke="white" stroke-width="0.5"/>
              <line x1="100" y1="10" x2="100" y2="190" stroke="white" stroke-width="0.5"/>
              <line x1="29" y1="29" x2="171" y2="171" stroke="white" stroke-width="0.5"/>
              <line x1="171" y1="29" x2="29" y2="171" stroke="white" stroke-width="0.5"/>
              <circle cx="100" cy="10" r="5" fill="white" opacity=".6"/>
              <circle cx="190" cy="100" r="5" fill="white" opacity=".6"/>
              <circle cx="100" cy="190" r="5" fill="white" opacity=".6"/>
              <circle cx="10" cy="100" r="5" fill="white" opacity=".6"/>
              <circle cx="29" cy="29" r="4" fill="white" opacity=".5"/>
              <circle cx="171" cy="29" r="4" fill="white" opacity=".5"/>
              <circle cx="171" cy="171" r="4" fill="white" opacity=".5"/>
              <circle cx="29" cy="171" r="4" fill="white" opacity=".5"/>
              <circle cx="100" cy="100" r="8" fill="white" opacity=".7"/>
            </svg>
          </div>
          <!-- Franjas decorativas -->
          <div style="position:absolute;top:0;left:0;width:12px;height:100%;background:rgba(255,255,255,.15);"></div>
          <div style="position:absolute;top:0;left:16px;width:6px;height:100%;background:rgba(255,255,255,.08);"></div>
          <!-- Título -->
          <div style="color:#fff;margin-bottom:40px;">
            <div style="font-size:36pt;font-weight:bold;line-height:1.1;text-transform:uppercase;letter-spacing:2px;">PLAN DE<br>TRANSFORMACIÓN<br>DIGITAL</div>
            <div style="width:80px;height:4px;background:#38b6ff;margin:20px 0;"></div>
            <div style="font-size:14pt;color:rgba(255,255,255,.85);margin-top:8px;">Empresa: <strong>' . $razon_esc . '</strong></div>
            ' . ($consultor ? '<div style="font-size:11pt;color:rgba(255,255,255,.7);margin-top:6px;">Consultores: ' . $consultor . '</div>' : '') . '
            <div style="font-size:11pt;color:rgba(255,255,255,.7);margin-top:6px;">' . $mes_anio . '</div>
          </div>
          <!-- Logos portada -->
          <div style="display:flex;gap:24px;align-items:center;">
            <div style="background:#fff;border-radius:6px;padding:8px 14px;display:inline-block;">' . $logo_tic . '</div>
            <div style="background:#fff;border-radius:6px;padding:8px 14px;display:inline-block;">' . $logo_camara . '</div>
          </div>
        </div>';
    } else {
        // Portada azul clara para Recomendaciones y Estrategia
        $portada = '
        <div class="page" style="padding:0;">
          ' . $header_pagina . '
          <!-- Banner de color -->
          <div style="background:' . $color_primario . ';padding:60px 40px 50px;margin:-20px -18mm 30px;text-align:center;">
            <div style="font-size:30pt;font-weight:bold;color:#fff;text-transform:uppercase;letter-spacing:3px;line-height:1.2;">' . $tipo_label . '</div>
          </div>
          <!-- Foto decorativa abstracta -->
          <div style="text-align:center;margin:0 0 30px;">
            <div style="width:100%;height:140px;background:linear-gradient(135deg,#e8f6ff 0%,#c8ebff 50%,#a8daff 100%);border-radius:6px;display:flex;align-items:center;justify-content:center;">
              <svg width="80" height="80" viewBox="0 0 80 80" fill="none" xmlns="http://www.w3.org/2000/svg">
                <rect x="5" y="20" width="70" height="45" rx="4" fill="none" stroke="' . $color_primario . '" stroke-width="2"/>
                <rect x="15" y="30" width="20" height="25" rx="2" fill="' . $color_primario . '" opacity=".3"/>
                <rect x="42" y="30" width="25" height="10" rx="2" fill="' . $color_primario . '" opacity=".3"/>
                <rect x="42" y="45" width="25" height="10" rx="2" fill="' . $color_primario . '" opacity=".3"/>
                <rect x="25" y="10" width="30" height="12" rx="3" fill="' . $color_primario . '" opacity=".4"/>
              </svg>
            </div>
          </div>
          <!-- Datos portada -->
          <div style="margin:0 0 20px;">
            <p style="font-size:12pt;"><strong>EMPRESA:</strong> ' . strtoupper($razon_esc) . '</p>
            ' . ($consultor ? '<p style="font-size:12pt;margin-top:4px;"><strong>CONSULTOR/A:</strong> ' . strtoupper($consultor) . '</p>' : '') . '
            <p style="font-size:12pt;margin-top:4px;"><strong>FECHA:</strong> ' . strtoupper($mes_anio) . '</p>
          </div>
          ' . $footer_pagina . '
        </div>';
    }

    // ─── Página 2: Datos empresa ──────────────────────────────────────────
    $pagina_empresa = '
    <div class="page" style="padding:0;">
      ' . $header_pagina . '
      <div style="background:' . $color_seccion . ';color:' . $color_header_txt . ';padding:12px 20px;border-radius:4px;margin-bottom:16px;">
        <strong style="font-size:14pt;text-transform:uppercase;letter-spacing:1px;">EMPRESA</strong>
      </div>
      ' . $bloque_empresa . '
      ' . $footer_pagina . '
    </div>';

    // ─── Páginas de contenido ─────────────────────────────────────────────
    // Dividir secciones en páginas de máx 3 secciones
    $chunks        = array_chunk($secciones, 3);
    $paginas_contenido = '';
    foreach ($chunks as $chunk) {
        $paginas_contenido .= '<div class="page" style="padding:0;">' . $header_pagina;
        foreach ($chunk as $sec) {
            $titulo_sec    = esc_html($sec['titulo']);
            $contenido_sec = mod4_texto_a_html($sec['contenido']);
            $paginas_contenido .= '
            <div style="margin-bottom:22px;">
              <div style="background:' . $color_seccion . ';color:' . $color_header_txt . ';padding:9px 16px;border-radius:4px 4px 0 0;">
                <strong style="font-size:11pt;text-transform:uppercase;letter-spacing:.5px;">' . $titulo_sec . '</strong>
              </div>
              <div style="background:#fff;border:1px solid #ddd;border-top:none;padding:14px 18px;border-radius:0 0 4px 4px;font-size:10.5pt;">
                ' . $contenido_sec . '
              </div>
            </div>';
        }
        $paginas_contenido .= $footer_pagina . '</div>';
    }

    // ─── Contraportada ────────────────────────────────────────────────────
    $contraportada = '
    <div class="page" style="background:' . $color_primario . ';height:297mm;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:30px;padding:40px;">
      <div style="background:#fff;border-radius:10px;padding:20px 30px;display:inline-block;">' . $logo_tic . '</div>
      <div style="background:#fff;border-radius:10px;padding:20px 30px;display:inline-block;">' . $logo_camara . '</div>
    </div>';

    // ─── Ensamblar documento ──────────────────────────────────────────────
    $html = '<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>' . $tipo_label . ' — ' . $razon_esc . '</title>
  <style>
    ' . $css_base . '
    h2 { font-size: 11.5pt; margin: 10px 0 6px; }
    h3 { font-size: 10.5pt; margin: 8px 0 4px; color: ' . $color_primario . '; }
    strong { font-weight: bold; }
    table { border-collapse: collapse; width: 100%; }
  </style>
</head>
<body>
  <button class="btn-print no-print" onclick="window.print()">🖨 Guardar como PDF</button>
  ' . $portada . '
  ' . $pagina_empresa . '
  ' . $paginas_contenido . '
  ' . $contraportada . '
</body>
</html>';

    return $html;
}

/**
 * Genera y guarda el informe PDF en la biblioteca de medios de WordPress.
 * Llama al endpoint local mpdf/pdf-informe-madurez.php vía cURL.
 * Devuelve el attachment ID o WP_Error.
 */
function mod4_generar_y_guardar_pdf(int $post_id, string $tipo_informe, string $contenido_texto, string $razon_social): int|WP_Error {
    if (!function_exists('wp_handle_upload')) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
    }
    if (!function_exists('wp_insert_attachment')) {
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
    }

    $tipo_labels = array(
        'recomendaciones'        => 'Informe de Recomendaciones',
        'estrategia_digital'     => 'Informe de Estrategia Digital',
        'transformacion_digital' => 'Plan de Transformacion Digital',
    );
    $tipo_label = $tipo_labels[$tipo_informe] ?? 'Informe';

    // Parsear secciones del texto IA
    $secciones = mod4_parsear_secciones($contenido_texto);

    // Recoger datos adicionales del post para el PDF
    $nif             = get_field('nif_empresa', $post_id)      ?: '';
    $sector          = get_field('sector', $post_id)           ?: '';
    $empleados       = get_field('empleados', $post_id)        ?: '';
    $localidad       = get_field('localidad', $post_id)        ?: '';
    $consultor       = get_field('consultor_nombre', $post_id) ?: '';
    $email           = get_field('consultor_email', $post_id)  ?: '';
    $fecha           = get_field('fecha_consulta', $post_id)   ?: date('d/m/Y');
    $observaciones   = get_field('observaciones', $post_id)    ?: '';
    $tematica        = get_field('tematica', $post_id)         ?: '';

    // Datos empresa adicionales: obtener de la fila original si hay solicitud_id
    $solicitud_id_pdf = intval(get_field('solicitud_id', $post_id) ?: 0);
    $telefono        = '';
    $nombre_contacto = '';
    $direccion       = '';
    if ($solicitud_id_pdf > 0) {
        $row_pdf = mod4_obtener_solicitud_db($solicitud_id_pdf);
        if ($row_pdf) {
            $telefono        = $row_pdf['telefono']        ?? '';
            $nombre_contacto = trim(
                ($row_pdf['nombre']           ?? '') . ' ' .
                ($row_pdf['primer_apellido']  ?? '') . ' ' .
                ($row_pdf['segundo_apellido'] ?? '')
            );
            $cp       = $row_pdf['codigo_postal']   ?? '';
            $dom      = $row_pdf['domicilio_social'] ?? '';
            $loc      = $row_pdf['localidad']        ?? $localidad;
            $prov     = $row_pdf['provincia']        ?? '';
            $partes   = array_filter([$dom, $cp, $loc, $prov]);
            $direccion = implode(', ', $partes);
        }
    }

    // Si observaciones vacío usar tematica como fallback
    if (empty($observaciones) && !empty($tematica)) {
        $observaciones = $tematica;
    }

    // URL del endpoint mPDF local
    $site_url  = get_site_url();
    $mpdf_url  = $site_url . '/mpdf/pdf-informe-madurez.php';

    // Llamar al endpoint por cURL
    $post_data = array(
        'tipo_informe'    => $tipo_informe,
        'razon_social'    => $razon_social,
        'nif'             => $nif,
        'sector'          => $sector,
        'empleados'       => $empleados,
        'localidad'       => $localidad,
        'consultor'       => $consultor,
        'email'           => $email,
        'fecha'           => $fecha,
        'telefono'        => $telefono,
        'nombre_contacto' => $nombre_contacto,
        'direccion'       => $direccion,
        'observaciones'   => $observaciones,
        'secciones'       => json_encode($secciones),
    );

    // [ticn-ia] wp_remote_post con verificación TLS (antes cURL con SSL_VERIFYPEER=false: los datos personales
    // viajaban sin comprobar el certificado). En un entorno con certificado autofirmado:
    //   add_filter('ticn_ia_mpdf_sslverify', '__return_false');
    // Se envía además la cabecera X-TICN-IA-Firma (HMAC del cuerpo) para que mpdf/pdf-informe-madurez.php
    // pueda rechazar peticiones que no vengan de WordPress (ver README del plugin).
    $mpdf_url  = apply_filters('ticn_ia_mpdf_url', $mpdf_url);
    $cuerpo    = http_build_query($post_data);
    $respuesta = wp_remote_post($mpdf_url, array(
        'timeout'     => 120,
        'redirection' => 3,
        'sslverify'   => (bool) apply_filters('ticn_ia_mpdf_sslverify', true),
        'headers'     => array(
            'Content-Type'    => 'application/x-www-form-urlencoded',
            'X-TICN-IA-Firma' => hash_hmac('sha256', $cuerpo, wp_salt('auth')),
        ),
        'body'        => $cuerpo,
    ));

    $pdf_content = is_wp_error($respuesta) ? false : wp_remote_retrieve_body($respuesta);
    $http_code   = is_wp_error($respuesta) ? 0 : (int) wp_remote_retrieve_response_code($respuesta);
    $curl_error  = is_wp_error($respuesta) ? $respuesta->get_error_message() : '';

    // Verificar que la respuesta es un PDF real
    $es_pdf = (
        $pdf_content !== false &&
        strlen($pdf_content) > 100 &&
        substr($pdf_content, 0, 4) === '%PDF' &&
        $http_code === 200
    );

    if (!$es_pdf) {
        ticn_ia_log('[Mod4] Error generando PDF via cURL. HTTP: ' . $http_code . ' | cURL error: ' . $curl_error . ' | Respuesta: ' . substr($pdf_content ?: '', 0, 200));
        return new WP_Error('pdf_error', 'No se pudo generar el PDF del informe.');
    }

    // Guardar el PDF en uploads
    $upload_dir = wp_upload_dir();
    $slug       = sanitize_title($razon_social . '-' . $tipo_informe . '-' . $post_id);
    $filename   = ticn_ia_nombre_privado($slug . '.pdf'); // [ticn-ia] antes predecible: razon-social-tipo-ID.pdf
    $filepath   = $upload_dir['path'] . '/' . $filename;

    if (file_put_contents($filepath, $pdf_content) === false) {
        return new WP_Error('write_error', 'No se pudo escribir el archivo PDF.');
    }

    $attachment = array(
        'post_mime_type' => 'application/pdf',
        'post_title'     => sanitize_text_field($tipo_label . ' - ' . $razon_social),
        'post_content'   => '',
        'post_status'    => 'inherit',
        'post_parent'    => $post_id,
    );

    $attachment_id = wp_insert_attachment($attachment, $filepath, $post_id);
    if (is_wp_error($attachment_id)) {
        return $attachment_id;
    }
    ticn_ia_marcar_adjunto_privado($attachment_id);

    require_once ABSPATH . 'wp-admin/includes/image.php';
    $metadata = wp_generate_attachment_metadata($attachment_id, $filepath);
    wp_update_attachment_metadata($attachment_id, $metadata);

    return $attachment_id;
}


// ─── Endpoint: Generar informe asíncrono ──────────────────────────────────────

function mod4_generar_informe_async_endpoint(WP_REST_Request $request): WP_REST_Response {
    $solicitud_id = intval($request->get_param('solicitud_id'));
    $tipo_informe = sanitize_text_field($request->get_param('tipo_informe') ?: '');

    $tipos_validos = array('recomendaciones', 'estrategia_digital', 'transformacion_digital');
    if ($solicitud_id <= 0) {
        return new WP_REST_Response(array('success' => false, 'message' => 'El parámetro solicitud_id es obligatorio.'), 400);
    }
    if (!in_array($tipo_informe, $tipos_validos, true)) {
        return new WP_REST_Response(array('success' => false, 'message' => 'Tipo de informe no válido.'), 400);
    }

    // Verificar que la solicitud existe
    $row = mod4_obtener_solicitud_db($solicitud_id);
    if (!$row) {
        return new WP_REST_Response(array('success' => false, 'message' => 'Solicitud no encontrada.'), 404);
    }

    $parsed      = mod4_parsear_solicitud($row);
    $datos_emp   = $parsed['datos_empresa'];
    $datos_con   = $parsed['datos_consulta'];
    $razon_social = $datos_emp['razon_social'] ?? ('Solicitud #' . $solicitud_id);

    // Subir archivos de anotaciones (si los hay)
    $attachment_ids = array();
    if (!empty($_FILES['anotaciones'])) {
        $files = $_FILES['anotaciones'];
        // Normalizar estructura (puede llegar como array múltiple)
        $count = is_array($files['name']) ? count($files['name']) : 1;
        for ($i = 0; $i < $count; $i++) {
            $file_data = is_array($files['name'])
                ? array('name' => $files['name'][$i], 'type' => $files['type'][$i], 'tmp_name' => $files['tmp_name'][$i], 'error' => $files['error'][$i], 'size' => $files['size'][$i])
                : $files;

            if ($file_data['error'] !== UPLOAD_ERR_OK) {
                continue;
            }

            $ext = strtolower(pathinfo($file_data['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, array('pdf', 'docx'), true)) {
                continue;
            }

            $att_id = mod4_subir_archivo_a_media($file_data, 'Anotación - ' . $razon_social);
            if (!is_wp_error($att_id)) {
                $attachment_ids[] = $att_id;
            }
        }
    }

    // Crear el post informe-madurez
    $current_user = wp_get_current_user();
    $post_id = wp_insert_post(array(
        'post_type'   => 'informe-madurez',
        'post_title'  => $razon_social . ' — ' . date('d/m/Y H:i'),
        'post_status' => 'publish',
        'post_author' => $current_user->ID,
    ));

    if (is_wp_error($post_id)) {
        return new WP_REST_Response(array('success' => false, 'message' => 'Error al crear el informe: ' . $post_id->get_error_message()), 500);
    }

    // Guardar campos ACF
    update_field('solicitud_id',     $solicitud_id,                  $post_id);
    update_field('tipo_informe',     $tipo_informe,                  $post_id);
    update_field('estado',           'pendiente',                    $post_id);
    update_field('nif_empresa',      $datos_emp['nif_empresa'] ?? '',   $post_id);
    update_field('razon_social',     $razon_social,                  $post_id);
    update_field('sector',           $datos_emp['sector'] ?? '',     $post_id);
    update_field('empleados',        $datos_emp['empleados'] ?? '',  $post_id);
    update_field('inicio_actividad', $datos_emp['inicio_actividad'] ?? '', $post_id);
    update_field('localidad',        $datos_emp['localidad'] ?? '',  $post_id);
    update_field('pagina_web',       $datos_emp['pagina_web'] ?? '', $post_id);

    $consultor_nombre = trim(
        ($datos_con['nombre'] ?? '') . ' ' .
        ($datos_con['primer_apellido'] ?? '') . ' ' .
        ($datos_con['segundo_apellido'] ?? '')
    );
    update_field('consultor_nombre', $consultor_nombre,                       $post_id);
    update_field('consultor_email',  $datos_con['email_contacto'] ?? '',      $post_id);
    update_field('fecha_consulta',   $datos_con['fecha_consulta'] ?? '',      $post_id);
    update_field('tematica',         $datos_con['tematica'] ?? '',            $post_id);
    update_field('observaciones',    $datos_con['observaciones'] ?? '',       $post_id);

    // Guardar anotaciones en el repeater ACF
    if (!empty($attachment_ids)) {
        $anotaciones_rows = array();
        foreach ($attachment_ids as $att_id) {
            $anotaciones_rows[] = array('archivo' => $att_id);
        }
        update_field('anotaciones', $anotaciones_rows, $post_id);
        // [ticn-ia] Las anotaciones se suben antes de crear el informe: se vinculan ahora.
        foreach ($attachment_ids as $att_id) {
            wp_update_post(array('ID' => (int) $att_id, 'post_parent' => (int) $post_id));
        }
    }

    // Crear job en la cola
    $job_params = array(
        'post_id'      => $post_id,
        'solicitud_id' => $solicitud_id,
        'tipo_informe' => $tipo_informe,
    );
    $job_id = BackgroundJobQueue::create_job('informe_madurez', $job_params, $current_user->ID);

    update_field('job_id', $job_id, $post_id);

    return new WP_REST_Response(array(
        'success'    => true,
        'informe_id' => $post_id,
        'job_id'     => $job_id,
        'message'    => 'El informe se está generando en segundo plano.',
    ), 200);
}


// ─── Endpoint: Listar informes ────────────────────────────────────────────────

function mod4_listar_informes_endpoint(WP_REST_Request $request): WP_REST_Response {
    $page     = max(1, intval($request->get_param('page') ?: 1));
    $per_page = min(100, max(1, intval($request->get_param('per_page') ?: 10)));
    $search   = sanitize_text_field($request->get_param('search') ?: '');

    $args = array(
        'post_type'      => 'informe-madurez',
        'post_status'    => 'publish',
        'posts_per_page' => $per_page,
        'paged'          => $page,
        'orderby'        => 'date',
        'order'          => 'DESC',
    );

    if (!empty($search)) {
        // Buscar por título o por razón social (campo ACF)
        $args['meta_query'] = array(
            'relation' => 'OR',
            array('key' => 'razon_social', 'value' => $search, 'compare' => 'LIKE'),
        );
        $args['s'] = $search;
    }

    $query   = new WP_Query($args);
    $informes = array();
    foreach ($query->posts as $post) {
        $informes[] = mod4_serializar_informe($post->ID);
    }

    return new WP_REST_Response(array(
        'success'  => true,
        'informes' => $informes,
        'total'    => $query->found_posts,
        'page'     => $page,
        'pages'    => $query->max_num_pages,
    ), 200);
}


// ─── Endpoint: Obtener informe ────────────────────────────────────────────────

function mod4_obtener_informe_endpoint(WP_REST_Request $request): WP_REST_Response {
    $post_id = intval($request->get_param('id'));
    $post    = get_post($post_id);
    if (!$post || $post->post_type !== 'informe-madurez') {
        return new WP_REST_Response(array('success' => false, 'message' => 'Informe no encontrado.'), 404);
    }
    return new WP_REST_Response(array(
        'success' => true,
        'informe' => mod4_serializar_informe($post_id),
    ), 200);
}


// ─── Endpoint: Eliminar informe ───────────────────────────────────────────────

function mod4_eliminar_informe_endpoint(WP_REST_Request $request): WP_REST_Response {
    $post_id = intval($request->get_param('id'));
    $post    = get_post($post_id);
    if (!$post || $post->post_type !== 'informe-madurez') {
        return new WP_REST_Response(array('success' => false, 'message' => 'Informe no encontrado.'), 404);
    }
    // [ticn-ia] Solo el autor o un administrador puede borrarlo.
    if (!ticn_ia_mod4_puede_modificar($post)) {
        return ticn_ia_mod4_respuesta_prohibida();
    }

    $result = wp_delete_post($post_id, true);
    if (!$result) {
        return new WP_REST_Response(array('success' => false, 'message' => 'No se pudo eliminar el informe.'), 500);
    }
    return new WP_REST_Response(array('success' => true, 'message' => 'Informe eliminado correctamente.'), 200);
}


// ─── Endpoint: Sustituir PDF del informe ──────────────────────────────────────

function mod4_sustituir_informe_endpoint(WP_REST_Request $request): WP_REST_Response {
    $post_id = intval($request->get_param('id'));
    $post    = get_post($post_id);
    if (!$post || $post->post_type !== 'informe-madurez') {
        return new WP_REST_Response(array('success' => false, 'message' => 'Informe no encontrado.'), 404);
    }
    // [ticn-ia] Solo el autor o un administrador puede sustituir el PDF.
    if (!ticn_ia_mod4_puede_modificar($post)) {
        return ticn_ia_mod4_respuesta_prohibida();
    }

    if (empty($_FILES['pdf'])) {
        return new WP_REST_Response(array('success' => false, 'message' => 'No se recibió ningún archivo.'), 400);
    }

    $file = $_FILES['pdf'];
    $ext  = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, array('pdf', 'docx'), true)) {
        return new WP_REST_Response(array('success' => false, 'message' => 'Solo se aceptan archivos PDF o DOCX.'), 400);
    }

    $razon_social = get_field('razon_social', $post_id) ?: 'Informe';
    $att_id       = mod4_subir_archivo_a_media($file, 'Informe PDF - ' . $razon_social, $post_id);
    if (is_wp_error($att_id)) {
        return new WP_REST_Response(array('success' => false, 'message' => $att_id->get_error_message()), 500);
    }

    update_field('pdf_final', $att_id, $post_id);
    update_field('estado',    'completado', $post_id);

    return new WP_REST_Response(array(
        'success'  => true,
        'message'  => 'Informe sustituido correctamente.',
        'url_pdf'  => wp_get_attachment_url($att_id),
        'informe'  => mod4_serializar_informe($post_id),
    ), 200);
}


// ─── Endpoint: Enviar informe por correo ──────────────────────────────────────

function mod4_enviar_informe_endpoint(WP_REST_Request $request): WP_REST_Response {
    $post_id = intval($request->get_param('id'));
    $post    = get_post($post_id);
    if (!$post || $post->post_type !== 'informe-madurez') {
        return new WP_REST_Response(array('success' => false, 'message' => 'Informe no encontrado.'), 404);
    }

    $pdf_final = get_field('pdf_final', $post_id);
    if (empty($pdf_final)) {
        return new WP_REST_Response(array('success' => false, 'message' => 'El informe aún no tiene PDF generado.'), 400);
    }

    // URL y ruta del PDF
    $pdf_id   = is_array($pdf_final) ? ($pdf_final['ID'] ?? 0) : intval($pdf_final);
    $pdf_path = $pdf_id ? get_attached_file($pdf_id) : '';
    $pdf_url  = $pdf_id ? wp_get_attachment_url($pdf_id) : (is_array($pdf_final) ? ($pdf_final['url'] ?? '') : '');

    // Email destino: parámetro de la request o email del consultor guardado
    $email_to = sanitize_email($request->get_param('email') ?: '');
    if (empty($email_to)) {
        $email_to = sanitize_email(get_field('consultor_email', $post_id) ?: '');
    }
    if (!is_email($email_to)) {
        return new WP_REST_Response(array('success' => false, 'message' => 'No se encontró un email válido para el envío.'), 400);
    }
    // [ticn-ia] Antes se podía enviar el informe (con datos de la empresa) a cualquier dirección.
    if (!ticn_ia_mod4_email_permitido($post_id, $email_to)) {
        return new WP_REST_Response(array('success' => false, 'message' => 'Solo se puede enviar al email de contacto del informe o al tuyo.'), 403);
    }

    $razon_social = get_field('razon_social', $post_id) ?: 'la empresa';
    $tipo_informe = get_field('tipo_informe', $post_id)  ?: '';
    $tipo_labels  = array(
        'recomendaciones'        => 'Informe de Recomendaciones',
        'estrategia_digital'     => 'Informe de Estrategia Digital',
        'transformacion_digital' => 'Plan de Transformación Digital',
    );
    $tipo_label = $tipo_labels[$tipo_informe] ?? 'Informe de Madurez Digital';

    $subject = "{$tipo_label} — {$razon_social}";
    $message = "Adjunto encontrarás el {$tipo_label} generado para {$razon_social}.\n\nSi no puedes abrir el adjunto, accede al informe en: {$pdf_url}\n\nAtentamente,\nTICNegocios — Cámara de Comercio de Valencia";

    $headers     = array('Content-Type: text/plain; charset=UTF-8');
    $attachments = (!empty($pdf_path) && file_exists($pdf_path)) ? array($pdf_path) : array();

    $sent = wp_mail($email_to, $subject, $message, $headers, $attachments);

    if (!$sent) {
        return new WP_REST_Response(array('success' => false, 'message' => 'No se pudo enviar el correo.'), 500);
    }
    return new WP_REST_Response(array('success' => true, 'message' => 'Informe enviado correctamente a ' . $email_to . '.'), 200);
}


// ─── Job processor ────────────────────────────────────────────────────────────

/**
 * Procesa un job de generación de informe de madurez.
 * Llamado desde procesar_job_background() en functions.php.
 */
function mod4_procesar_job_informe_madurez(array $job): array|WP_Error {
    $params   = $job['params'] ?? array();
    $post_id  = intval($params['post_id']  ?? 0);
    $tipo     = sanitize_text_field($params['tipo_informe'] ?? '');

    if (!$post_id) {
        return new WP_Error('invalid_params', 'post_id no válido en el job de informe_madurez.');
    }

    $post = get_post($post_id);
    if (!$post || $post->post_type !== 'informe-madurez') {
        return new WP_Error('post_not_found', "Post {$post_id} no encontrado o no es de tipo informe-madurez.");
    }

    // Marcar como generando
    update_field('estado', 'generando', $post_id);

    // Recuperar datos guardados en el post
    $solicitud_id  = intval(get_field('solicitud_id', $post_id) ?: 0);
    $razon_social  = get_field('razon_social', $post_id)   ?: 'Empresa';
    $datos_empresa = array(
        'razon_social'     => $razon_social,
        'nif_empresa'      => get_field('nif_empresa', $post_id)      ?: '',
        'sector'           => get_field('sector', $post_id)           ?: '',
        'empleados'        => get_field('empleados', $post_id)        ?: '',
        'inicio_actividad' => get_field('inicio_actividad', $post_id) ?: '',
        'localidad'        => get_field('localidad', $post_id)        ?: '',
        'pagina_web'       => get_field('pagina_web', $post_id)       ?: '',
    );
    $datos_consulta = array(
        'nombre'           => get_field('consultor_nombre', $post_id) ?: '',
        'email_contacto'   => get_field('consultor_email', $post_id)  ?: '',
        'fecha_consulta'   => get_field('fecha_consulta', $post_id)   ?: '',
        'tematica'         => get_field('tematica', $post_id)         ?: '',
        'observaciones'    => get_field('observaciones', $post_id)    ?: '',
    );

    // Extraer texto de archivos de anotaciones
    $anotaciones_texto = '';
    $anotaciones_rows  = get_field('anotaciones', $post_id);
    if (!empty($anotaciones_rows) && is_array($anotaciones_rows)) {
        foreach ($anotaciones_rows as $row) {
            $file_id   = is_array($row['archivo']) ? ($row['archivo']['ID'] ?? 0) : intval($row['archivo'] ?? 0);
            $file_path = $file_id ? get_attached_file($file_id) : '';
            if ($file_path && file_exists($file_path)) {
                $texto = mod4_extraer_texto_archivo($file_path);
                if (!empty($texto)) {
                    $anotaciones_texto .= "\n\n---\n" . $texto;
                }
            }
        }
    }

    // Cargar comentarios internos de la solicitud
    $comentarios_texto = '';
    if ($solicitud_id > 0) {
        $comentarios_opt = get_option('tcns_comentarios_sol_' . $solicitud_id, array());
        if (!empty($comentarios_opt) && is_array($comentarios_opt)) {
            $lineas = array();
            foreach ($comentarios_opt as $c) {
                $fecha  = !empty($c['fecha']) ? date('d/m/Y H:i', strtotime($c['fecha'])) : '';
                $autor  = sanitize_text_field($c['autor'] ?? 'Consultor');
                $texto  = sanitize_text_field($c['texto'] ?? '');
                if ($texto !== '') {
                    $lineas[] = "[{$fecha}] {$autor}: {$texto}";
                }
            }
            if (!empty($lineas)) {
                $comentarios_texto = implode("\n", $lineas);
            }
        }
    }

    // Generar contenido con IA
    $contenido = mod4_invocar_ia_informe($tipo, $datos_empresa, $datos_consulta, $anotaciones_texto, $comentarios_texto);
    if (is_wp_error($contenido)) {
        update_field('estado', 'error', $post_id);
        return $contenido;
    }

    // Generar y guardar PDF
    $pdf_attachment_id = mod4_generar_y_guardar_pdf($post_id, $tipo, $contenido, $razon_social);
    if (is_wp_error($pdf_attachment_id)) {
        update_field('estado', 'error', $post_id);
        return $pdf_attachment_id;
    }

    // Guardar PDF y marcar completado
    update_field('pdf_final', $pdf_attachment_id, $post_id);
    update_field('estado',    'completado',       $post_id);

    ticn_ia_log("[Mod4] Informe #{$post_id} generado correctamente. PDF attachment: {$pdf_attachment_id}");

    return array(
        'post_id'          => $post_id,
        'pdf_attachment_id'=> $pdf_attachment_id,
        'url_pdf'          => wp_get_attachment_url($pdf_attachment_id),
    );
}

// ─── Campo ACF comentarios_consultor (solo lectura, dinámico) ────────────────

add_filter('acf/load_value/name=comentarios_consultor', 'mod4_acf_cargar_comentarios', 10, 3);
function mod4_acf_cargar_comentarios($value, $post_id, $field) {
    if (get_post_type($post_id) !== 'informe-madurez') return $value;

    $solicitud_id = intval(get_field('solicitud_id', $post_id) ?: 0);
    if (!$solicitud_id) return array();

    $comentarios = get_option('tcns_comentarios_sol_' . $solicitud_id, array());
    if (empty($comentarios) || !is_array($comentarios)) return array();

    $filas = array();
    foreach ($comentarios as $c) {
        $texto = trim($c['texto'] ?? '');
        if ($texto === '') continue;
        $filas[] = array(
            'fecha' => !empty($c['fecha']) ? date('d/m/Y H:i', strtotime($c['fecha'])) : '',
            'autor' => $c['autor'] ?? 'Consultor',
            'texto' => $texto,
        );
    }
    return $filas;
}

// Evitar que WP sobreescriba los datos (solo lectura)
add_filter('acf/update_value/name=comentarios_consultor', '__return_false');

// Estilo readonly: deshabilitar inputs del repeater
add_action('acf/render_field/name=comentarios_consultor', function($field) {
    echo '<style>
        .acf-field-inf-comentarios-consultor input,
        .acf-field-inf-comentarios-consultor textarea {
            pointer-events: none;
            background: #f6f7f7 !important;
            color: #555;
        }
        .acf-field-inf-comentarios-consultor .acf-repeater .acf-row-handle,
        .acf-field-inf-comentarios-consultor .acf-repeater > table > tbody > tr > td.acf-row-handle { display: none; }
        .acf-field-inf-comentarios-consultor .acf-repeater .acf-button { display: none; }
    </style>';
});

// ─── Comentarios de solicitud ────────────────────────────────────────────────

function mod4_get_comentarios_endpoint($request) {
    $solicitud_id = (int) $request->get_param('id');
    if ($solicitud_id <= 0) {
        return new WP_Error('invalid_id', 'ID de solicitud inválido.', array('status' => 400));
    }

    $option_key   = 'tcns_comentarios_sol_' . $solicitud_id;
    $comentarios  = get_option($option_key, array());

    return rest_ensure_response(array(
        'success'     => true,
        'comentarios' => is_array($comentarios) ? $comentarios : array(),
    ));
}

function mod4_post_comentario_endpoint($request) {
    $solicitud_id = (int) $request->get_param('id');
    if ($solicitud_id <= 0) {
        return new WP_Error('invalid_id', 'ID de solicitud inválido.', array('status' => 400));
    }

    $body  = $request->get_json_params();
    $texto = isset($body['texto']) ? trim(sanitize_text_field($body['texto'])) : '';
    $autor = isset($body['autor']) ? trim(sanitize_text_field($body['autor'])) : '';

    if ($texto === '') {
        return new WP_Error('empty_text', 'El texto del comentario no puede estar vacío.', array('status' => 400));
    }
    if ($autor === '') {
        $current_user = wp_get_current_user();
        $autor        = $current_user->display_name ?: $current_user->user_login;
    }

    $nuevo = array(
        'autor' => $autor,
        'texto' => $texto,
        'fecha' => current_time('c'),
    );

    $option_key  = 'tcns_comentarios_sol_' . $solicitud_id;
    $comentarios = get_option($option_key, array());
    if (!is_array($comentarios)) {
        $comentarios = array();
    }
    $comentarios[] = $nuevo;
    update_option($option_key, $comentarios, false);

    return rest_ensure_response(array(
        'success'    => true,
        'comentario' => $nuevo,
    ));
}
