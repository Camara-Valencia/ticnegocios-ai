<?php

defined( 'ABSPATH' ) || exit; // [ticn-ia] sin acceso directo

/**
 * MÓDULO 6: Generador de Contenidos a Demanda con Inteligencia Artificial
 */

/**
 * Endpoint para listar los contenidos generados por IA
 */
function custom_listar_contenidos_ia_endpoint($request) {
    $page     = max(1, intval($request->get_param('page')));
    $per_page = intval($request->get_param('per_page'));
    if ($per_page <= 0) $per_page = 20;

    $search  = $request->get_param('search');
    $estatus = $request->get_param('estado');

    $args = array(
        'post_type'      => array('post', 'page', 'articulos', 'recursos', 'guia', 'informe-o-estudio'),
        'posts_per_page' => $per_page,
        'paged'          => $page,
        'post_status'    => array('publish', 'draft', 'pending', 'future'),
        'meta_query'     => array(
            'relation' => 'AND',
            array(
                'key'     => '_generado_por_ia',
                'value'   => '1',
                'compare' => '='
            )
        )
    );

    // Aplicar filtro de estatus
    if (!empty($estatus)) {
        if ($estatus === 'publicado') {
            $args['post_status'] = 'publish';
        } elseif ($estatus === 'borradores' || $estatus === 'borrador') {
            $args['post_status'] = 'draft';
            $args['meta_query'][] = array(
                'key'     => '_ia_estado',
                'compare' => 'NOT EXISTS'
            );
        } elseif ($estatus === 'programado') {
            $args['post_status'] = 'future';
        } elseif ($estatus === 'inactivo') {
            $args['meta_query'][] = array(
                'key'     => '_ia_estado',
                'value'   => 'inactivo',
                'compare' => '='
            );
        }
    }

    if (!empty($search)) {
        $args['s'] = $search;
    }

    $user_id = get_current_user_id();
    $query = new WP_Query($args);
    $contenidos = array();

    if ($query->have_posts()) {
        foreach ($query->posts as $post) {
            $ia_estado = get_post_meta($post->ID, '_ia_estado', true);
            $estado_amigable = $post->post_status;

            if ($ia_estado === 'inactivo') {
                $estado_amigable = 'inactivo';
            } else {
                if($estado_amigable === 'draft') $estado_amigable = 'borrador';
                if($estado_amigable === 'publish') $estado_amigable = 'publicado';
                if($estado_amigable === 'future') $estado_amigable = 'programado';
            }
            
            // Obtener términos reales de la taxonomía 'tecnologia'
            $terms = wp_get_post_terms($post->ID, 'tecnologia', array('fields' => 'names'));
            $tematica_str = !is_wp_error($terms) && !empty($terms) ? implode(', ', $terms) : '';

            $contenidos[] = array(
                'id'         => $post->ID,
                'titulo'     => $post->post_title,
                'tipo'       => get_post_meta($post->ID, '_ia_tipo_contenido', true),
                'tematica'   => $tematica_str,
                'tematicas'  => !is_wp_error($terms) ? wp_get_post_terms($post->ID, 'tecnologia', array('fields' => 'all')) : array(),
                'fecha'      => $post->post_date,
                'estado'     => $estado_amigable,
                'url'        => ($post->post_status === 'draft')
                    ? preparar_enlace_autologin($user_id, $post->ID, 'preview')
                    : get_permalink($post->ID),
                'url_editar' => ($post->post_status === 'draft')
                    ? preparar_enlace_autologin($user_id, $post->ID, 'edit')
                    : get_edit_post_link($post->ID, 'raw')
            );
        }
    }

    return array(
        'success'    => true,
        'contenidos' => $contenidos,
        'total'      => $query->found_posts,
        'pages'      => $query->max_num_pages,
        'page'       => $page
    );
}

/**
 * Endpoint para listar los contenidos generados AUTÓMATICAMENTE (Módulo 5) pendientes de revisión
 */
function custom_listar_contenidos_mod5_endpoint($request) {
    $page     = max(1, intval($request->get_param('page')));
    $per_page = intval($request->get_param('per_page'));
    if ($per_page <= 0) $per_page = 20;

    $args = array(
        'post_type'      => array('post', 'page', 'articulos', 'recursos'),
        'posts_per_page' => $per_page,
        'paged'          => $page,
        'post_status'    => array('draft', 'pending'), // Solo inactivos/pendientes
        'meta_query'     => array(
            array(
                'key'     => '_ia_generado_automatico',
                'value'   => '1',
                'compare' => '='
            )
        )
    );

    $query = new WP_Query($args);
    $contenidos = array();

    if ($query->have_posts()) {
        foreach ($query->posts as $post) {
            $contenidos[] = array(
                'id'       => $post->ID,
                'titulo'   => $post->post_title,
                'tipo'     => get_post_meta($post->ID, '_ia_tipo_contenido', true) ?: 'Artículo Automático',
                'tematica' => get_post_meta($post->ID, '_ia_tematica_nombre', true) ?: 'Actualidad',
                'fecha'    => $post->post_date,
                'estado'   => 'inactivo', // Siempre inactivo/borrador para el carrusel
                'url'      => get_permalink($post->ID),
                'url_editar' => get_edit_post_link($post->ID, 'raw')
            );
        }
    }

    return array(
        'success'    => true,
        'contenidos' => $contenidos,
        'total'      => $query->found_posts,
        'pages'      => $query->max_num_pages,
        'page'       => $page
    );
}

/**
 * Endpoint Asíncrono para generar contenido (encola el trabajo)
 */
function custom_generar_contenido_async_endpoint($request) {
    if (!class_exists('BackgroundJobQueue')) {
        return new WP_Error('job_manager_missing', 'El gestor de jobs no está disponible.', array('status' => 500));
    }
    
    $params = $request->get_json_params();
    
    if (empty($params['tipo_contenido']) || empty($params['tematica'])) {
        return new WP_Error('missing_params', 'Faltan parámetros obligatorios (tipo_contenido, tematica)', array('status' => 400));
    }

    $user_id = get_current_user_id();
    
    // Crear el payload con los parámetros del generador
    $payload = array(
        'tipo_contenido'    => sanitize_text_field($params['tipo_contenido']),
        'tematica_id'       => intval($params['tematica']),
        'subtematicas'      => isset($params['subtematica']) ? array_map('intval', (array) $params['subtematica']) : array(),
        'nivel_profundidad' => sanitize_text_field($params['nivel_profundidad']),
        'tono_editorial'    => sanitize_text_field($params['tono_editorial']),
        'palabras_clave'    => sanitize_textarea_field($params['palabras_clave']),
        'user_id'           => $user_id
    );
    
    // Crear el job en background_jobs
    $job_id = BackgroundJobQueue::create_job('generar_contenido_ia', $payload, $user_id);
    
    if (!$job_id) {
        return new WP_Error('job_creation_failed', 'Error al crear el job de generación de contenido.', array('status' => 500));
    }
    
    crear_log_accion(
        'Inició generación de contenido IA (Job ID: ' . $job_id . ')',
        '',
        'Generador IA',
        json_encode($payload)
    );
    
    return array(
        'success' => true,
        'job_id'  => $job_id,
        'message' => 'Generación de contenido iniciada correctamente.'
    );
}

/**
 * Procesador en background del Job (Esta función será llamada por procesar_job_background en functions.php)
 * @param array $job
 * @return mixed array con el resultado o WP_Error
 */
function ejecutar_generacion_contenido_job($job) {
    if (!isset($job['params'])) return new WP_Error('missing_params', 'Parámetros del job faltantes');

    $payload = $job['params'];
    $payload['user_id'] = $job['user_id'];

    // Normalizar tipo para ramificar según el CPT de destino
    $tipo_norm = mb_strtolower(strtr($payload['tipo_contenido'] ?? '', ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u']));
    if ($tipo_norm === 'guia') {
        return ejecutar_generacion_guia_job($payload);
    }
    if (str_starts_with($tipo_norm, 'informe')) {
        return ejecutar_generacion_informe_job($payload);
    }

    try {
        $resultado = invocar_ia_para_contenido($payload);
        
        if (is_wp_error($resultado)) {
            return $resultado;
        }
        
        if (empty($resultado) || !is_array($resultado) || empty($resultado['titulo']) || empty($resultado['contenido_html'])) {
             return new WP_Error('invalid_response', 'El generador IA falló o retornó un contenido vacío.');
        }
        
        // Crear el post (borrador)
        $post_data = array(
            'post_title'   => sanitize_text_field($resultado['titulo']),
            'post_content' => wp_kses_post($resultado['contenido_html']),
            'post_excerpt' => sanitize_textarea_field($payload['descripcion_corta'] ?? ''),
            'post_status'  => 'draft',
            'post_author'  => $payload['user_id'],
            'post_type'    => 'post' // Cambiar a 'articulos' si existe ese CPT
        );
        
        $post_id = wp_insert_post($post_data, true);
        
        if (is_wp_error($post_id)) {
            return new WP_Error('post_creation_error', 'Error al crear el borrador en WordPress.');
        }
        
        // Guardar metadata
        update_post_meta($post_id, '_generado_por_ia', '1');
        update_post_meta($post_id, '_ia_tipo_contenido', $payload['tipo_contenido']);
        update_post_meta($post_id, '_ia_tematica_id', $payload['tematica_id']);

        // --- ASIGNAR TAXONOMÍAS BÁSICAS ---
        $terms = array_merge([$payload['tematica_id']], $payload['subtematicas']);
        $terms = array_unique(array_filter($terms));
        wp_set_post_terms($post_id, $terms, 'tecnologia');

        // --- ASIGNAR TAXONOMÍAS AVANZADAS MEDIANTE IA ---
        // Guía de auditoria de contenidos: utilizamos analizar_contenido_para_taxonomias
        // $api_key = get_field('api_openai', 'option');
        $api_key = ticn_ia_openai_key(); 
        if (!empty($api_key)) {
            $sugerencias = analizar_contenido_para_taxonomias(
                $resultado['titulo'],
                $resultado['contenido_html'],
                $api_key,
                'category'
            );

            if ($sugerencias) {
                if (!empty($sugerencias['categoria'])) {
                    $cat_ids = array_column($sugerencias['categoria'], 'id');
                    wp_set_object_terms($post_id, array_map('intval', $cat_ids), 'category', true);
                }
                if (!empty($sugerencias['nivel_de_complejidad'])) {
                    $term_ids = array_column($sugerencias['nivel_de_complejidad'], 'id');
                    wp_set_post_terms($post_id, $term_ids, 'nivel-de-complejidad', true);
                }
                if (!empty($sugerencias['eje_estrategico'])) {
                    $term_ids = array_column($sugerencias['eje_estrategico'], 'id');
                    wp_set_post_terms($post_id, $term_ids, 'eje-estrategico', true);
                }
                if (!empty($sugerencias['tiempo_estimado_de_consumo'])) {
                    $term_ids = array_column($sugerencias['tiempo_estimado_de_consumo'], 'id');
                    wp_set_post_terms($post_id, array_map('intval', $term_ids), 'tiempo-estimado-de-consumo', true);
                } else {
                    // Si la IA no pudo empatar el tiempo con una categoría existente, lo calculamos con la longitud.
                    // ~200 palabras por minuto.
                    $word_count = str_word_count(strip_tags($resultado['contenido_html']));
                    $minutos = max(1, ceil($word_count / 200));
                    $tiempo_str = $minutos . ' min';
                    
                    // Al pasar el array de strings con formato "X min", WordPress usará o creará el término.
                    // wp_set_post_terms($post_id, [$tiempo_str], 'tiempo-estimado-de-consumo', true);
                }
                // if (!empty($sugerencias['tecnologia'])) {
                //     $term_ids = array_column($sugerencias['tecnologia'], 'id');
                //     wp_set_post_terms($post_id, $term_ids, 'tecnologia', true);
                // }
                
                // Asignar campos ACF adicionales
                if (!empty($sugerencias['segmentacion_de_usuarios'])) {
                    update_field('segmentacion_de_usuarios', $sugerencias['segmentacion_de_usuarios'], $post_id);
                }
                if (!empty($sugerencias['intencion_de_usuario'])) {
                    update_field('intencion_de_usuario', $sugerencias['intencion_de_usuario'], $post_id);
                }
            }
        }

        // --- ASIGNAR IMAGEN DE PORTADA ---
        if (!empty($resultado['keyword_portada'])) {
            $pexels_api_key = get_field('pexels_api_key', 'option');
            if (!empty($pexels_api_key)) {
                $termino_busqueda = str_replace('_', ' ', $resultado['keyword_portada']);
                $pexels_response = wp_remote_get("https://api.pexels.com/v1/search?query=" . urlencode($termino_busqueda) . "&per_page=1&orientation=landscape", array(
                    'headers' => ['Authorization' => $pexels_api_key],
                    'timeout' => 15
                ));

                if (!is_wp_error($pexels_response)) {
                    $pex_data = json_decode(wp_remote_retrieve_body($pexels_response), true);
                    if (!empty($pex_data['photos'][0]['src']['large'])) {
                        $img_url_real = $pex_data['photos'][0]['src']['large'];
                        
                        // Usar función auxiliar de functions.php para descargar e insertar
                        $imagen_info = descargar_y_añadir_imagen_wordpress($img_url_real, $resultado['titulo']);
                        
                        if ($imagen_info && isset($imagen_info['attachment_id'])) {
                            set_post_thumbnail($post_id, $imagen_info['attachment_id']);
                        }
                    }
                }
            }
        }
        
        // Actualizar el estado del Job como finalizado y pasamos el permalink o url de edicion
        $job_result = array(
            'post_id' => $post_id,
            'url'     => get_permalink($post_id),
            'url_editar' => get_edit_post_link($post_id, 'raw')
        );
        
        return $job_result;
        
    } catch (Exception $e) {
        return new WP_Error('exception', $e->getMessage());
    }
}


/**
 * Procesador de informes/estudios: crea un post tipo 'informe-o-estudio' y rellena los ACF.
 * Se llama desde ejecutar_generacion_contenido_job() cuando tipo_contenido empieza por 'informe'.
 */
function ejecutar_generacion_informe_job($payload) {
    try {
        $resultado = invocar_ia_para_informe($payload);

        if (is_wp_error($resultado)) {
            return $resultado;
        }

        if (empty($resultado['titulo'])) {
            return new WP_Error('invalid_response', 'El generador IA no devolvió el título del informe.');
        }

        // Crear el post de tipo 'informe-o-estudio' (borrador)
        $post_data = array(
            'post_title'   => sanitize_text_field($resultado['titulo']),
            'post_content' => '',
            'post_excerpt' => sanitize_textarea_field($payload['descripcion_corta'] ?? ''),
            'post_status'  => 'draft',
            'post_author'  => $payload['user_id'],
            'post_type'    => 'informe-o-estudio',
        );

        $post_id = wp_insert_post($post_data, true);

        if (is_wp_error($post_id)) {
            return new WP_Error('post_creation_error', 'Error al crear el borrador de informe en WordPress.');
        }

        // --- CAMPOS SIMPLES ---
        if (!empty($resultado['titulo_simplificado'])) {
            update_field('titulo_simplificado', sanitize_text_field($resultado['titulo_simplificado']), $post_id);
        }
        update_field('tipo_de_documento', 'Interno', $post_id);

        // --- CONTENIDO FLEXIBLE ---
        // Construir el array de bloques en el orden: titulo_y_texto intercalado con estadisticas
        $bloques_fc = array();

        $bloques_tyt = $resultado['bloques_titulo_texto'] ?? array();
        $bloques_est = $resultado['bloques_estadisticas'] ?? array();

        // Intercalar: tyt, est, tyt, est...
        $total = max(count($bloques_tyt), count($bloques_est));
        for ($i = 0; $i < $total; $i++) {
            if (isset($bloques_tyt[$i])) {
                $bloques_fc[] = array(
                    'acf_fc_layout' => 'titulo_y_texto',
                    'titulo'        => sanitize_textarea_field($bloques_tyt[$i]['titulo']),
                    'texto'         => sanitize_textarea_field($bloques_tyt[$i]['texto']),
                );
            }
            if (isset($bloques_est[$i])) {
                $estadisticas_rows = array();
                foreach ($bloques_est[$i] as $stat) {
                    $estadisticas_rows[] = array(
                        'valor' => sanitize_text_field($stat['valor']),
                        'texto' => sanitize_textarea_field($stat['texto']),
                    );
                }
                $bloques_fc[] = array(
                    'acf_fc_layout' => 'estadisticas',
                    'estadisticas'  => $estadisticas_rows,
                );
            }
        }

        if (!empty($bloques_fc)) {
            // Usar la field KEY (no el nombre) para que ACF descomponga correctamente
            // el flexible content en meta keys individuales incluso en contexto de background job.
            update_field('field_690cc89bed508', $bloques_fc, $post_id);
        }

        // --- METADATA ---
        update_post_meta($post_id, '_generado_por_ia',   '1');
        update_post_meta($post_id, '_ia_tipo_contenido', $payload['tipo_contenido']);
        update_post_meta($post_id, '_ia_tematica_id',    $payload['tematica_id']);

        // --- TAXONOMÍAS ---
        $terms = array_unique(array_filter(array_merge([$payload['tematica_id']], $payload['subtematicas'] ?? [])));
        wp_set_post_terms($post_id, $terms, 'tecnologia');

        // --- CATEGORÍA (via IA) ---
        $api_key_inf = ticn_ia_openai_key();
        $partes_informe = array($resultado['titulo']);
        foreach ($resultado['bloques_titulo_texto'] ?? array() as $b) {
            $partes_informe[] = ($b['titulo'] ?? '') . ' ' . ($b['texto'] ?? '');
        }
        $contenido_informe = implode("\n", $partes_informe);
        $sug_inf = analizar_contenido_para_taxonomias($resultado['titulo'], $contenido_informe, $api_key_inf, 'categoria-informe');
        if ($sug_inf && !empty($sug_inf['categoria'])) {
            $cat_ids = array_column($sug_inf['categoria'], 'id');
            wp_set_object_terms($post_id, array_map('intval', $cat_ids), 'categoria-informe', true);
        }

        // --- IMAGEN DESTACADA DESDE PEXELS ---
        $pexels_api_key = get_field('pexels_api_key', 'option');
        if (!empty($pexels_api_key) && !empty($resultado['keyword_portada'])) {
            $termino = str_replace('_', ' ', $resultado['keyword_portada']);
            $pex = wp_remote_get("https://api.pexels.com/v1/search?query=" . urlencode($termino) . "&per_page=1&orientation=landscape", array(
                'headers' => ['Authorization' => $pexels_api_key],
                'timeout' => 15,
            ));
            if (!is_wp_error($pex)) {
                $pex_data = json_decode(wp_remote_retrieve_body($pex), true);
                if (!empty($pex_data['photos'][0]['src']['large'])) {
                    $img_info = descargar_y_añadir_imagen_wordpress($pex_data['photos'][0]['src']['large'], $resultado['titulo']);
                    if ($img_info && isset($img_info['attachment_id'])) {
                        set_post_thumbnail($post_id, $img_info['attachment_id']);
                    }
                }
            }
        }

        // --- CUERPO PDF (llamada dedicada para no competir tokens con campos cortos) ---
        ticn_ia_log('[cuerpo_pdf_informe] INICIO - post_id=' . $post_id . ' titulo=' . ($resultado['titulo'] ?? ''));
        $tematica_term_pdf_informe   = get_term($payload['tematica_id'] ?? 0);
        $tematica_nombre_pdf_informe = ($tematica_term_pdf_informe && !is_wp_error($tematica_term_pdf_informe))
            ? $tematica_term_pdf_informe->name
            : 'Tecnología';
        $estadisticas_ctx = '';
        if (!empty($resultado['bloques_estadisticas'])) {
            foreach ($resultado['bloques_estadisticas'] as $blk) {
                if (is_array($blk)) {
                    foreach ($blk as $stat) {
                        $estadisticas_ctx .= ($stat['valor'] ?? '') . ': ' . ($stat['texto'] ?? '') . "\n";
                    }
                }
            }
        }
        $cuerpo_html_informe = invocar_ia_para_cuerpo_pdf_informe(
            $resultado['titulo'] ?? '',
            $tematica_nombre_pdf_informe,
            $payload['palabras_clave'] ?? '',
            $estadisticas_ctx,
            $payload['user_id']
        );
        if (!empty($cuerpo_html_informe)) {
            update_field('cuerpo_del_pdf', wp_kses_post($cuerpo_html_informe), $post_id);
            ticn_ia_log('[cuerpo_pdf_informe] OK - ' . strlen($cuerpo_html_informe) . ' chars guardados en post_id=' . $post_id);
        } else {
            ticn_ia_log('[cuerpo_pdf_informe] VACIO - invocar_ia_para_cuerpo_pdf_informe devolvio string vacío para post_id=' . $post_id);
        }

        return array(
            'post_id'    => $post_id,
            'url'        => get_permalink($post_id),
            'url_editar' => get_edit_post_link($post_id, 'raw'),
        );

    } catch (Exception $e) {
        return new WP_Error('exception', $e->getMessage());
    }
}

/**
 * Llama a OpenAI con un prompt diseñado para generar los campos ACF de un informe/estudio.
 */
function invocar_ia_para_informe($payload) {
    set_time_limit(0);

    $api_key = ticn_ia_openai_key();

    $tematica_term   = get_term($payload['tematica_id']);
    $tematica_nombre = $tematica_term && !is_wp_error($tematica_term) ? $tematica_term->name : 'Tecnología';

    $sistem_prompt = get_field('prompt_modulo_6', 'option');
    if (empty($sistem_prompt)) {
        $sistem_prompt = 'Eres un redactor experto del portal TIC Negocios (Cámara de Comercio de Valencia). Tu objetivo es redactar informes y estudios sectoriales con datos rigurosos y accesibles. Responde en texto estructurado.';
    }
    $sistem_prompt = str_ireplace('JSON', 'texto estructurado', $sistem_prompt);

    $titulo_sugerido_line = !empty($payload['titulo_sugerido'])
        ? "\nTÍTULO SUGERIDO: {$payload['titulo_sugerido']} (úsalo como orientación, el título final debe ser propio)"
        : '';

    $guion_line = !empty($payload['palabras_clave'])
        ? "\n\nGUIÓN / PUNTOS CLAVE (subtemas y enfoques que DEBES desarrollar): {$payload['palabras_clave']}"
        : '';

    $fuente_prompt = get_fonts_search();
    $texto_fuentes = $fuente_prompt['prompt'];

    $prompt_user = <<<PROMPT
Necesito que redactes el contenido de un INFORME O ESTUDIO SECTORIAL para el portal TIC Negocios, con esta configuración:

TEMÁTICA: {$tematica_nombre}
NIVEL DE PROFUNDIDAD: {$payload['nivel_profundidad']}
TONO EDITORIAL: {$payload['tono_editorial']}{$titulo_sugerido_line}{$guion_line}

=== POLÍTICA DE FUENTES Y VERACIDAD ===
{$texto_fuentes}

INSTRUCCIONES GENERALES:
- El TÍTULO debe ser informativo y profesional, propio de un informe sectorial. No lo copies del guión.
- TÍTULO SIMPLIFICADO: versión corta del título (máximo 4 palabras) para mostrar en listados.
- Genera entre 1 y 2 bloques de TÍTULO Y TEXTO: cada uno con un titular de sección y un párrafo de análisis (100-200 palabras, texto plano sin HTML).
- Genera entre 1 y 2 bloques de ESTADÍSTICAS: cada uno con 2 o 3 cifras clave relevantes para el sector. El VALOR es la cifra destacada (p.ej: "3.7%", "1.5M", "25.000") y el TEXTO es la descripción breve de esa cifra (p.ej: "del PIB Nacional en 2024").
- PORTADA: una sola palabra en inglés para buscar la imagen destacada en Pexels.

DEVUELVE OBLIGATORIAMENTE en este formato exacto (sin JSON):

[TITULO]
Título completo del informe
[/TITULO]

[TITULO_SIMPLIFICADO]
Título corto (máx. 4 palabras)
[/TITULO_SIMPLIFICADO]

[PORTADA]
keyword_en_ingles
[/PORTADA]

[BLOQUE_TITULO_TEXTO]
TITULO: Titular de la sección de análisis
TEXTO: Párrafo de análisis del sector (texto plano, sin HTML)...
[/BLOQUE_TITULO_TEXTO]

[BLOQUE_TITULO_TEXTO]
TITULO: Segundo titular si procede
TEXTO: Segundo párrafo de análisis...
[/BLOQUE_TITULO_TEXTO]

[BLOQUE_ESTADISTICAS]
ESTADISTICA: 3.7% | del PIB Nacional en 2024
ESTADISTICA: 1.5M | de trabajadores empleados en el sector
ESTADISTICA: 25.000 | nuevas empresas creadas en el último año
[/BLOQUE_ESTADISTICAS]

[BLOQUE_ESTADISTICAS]
ESTADISTICA: 68% | de empresas con presencia digital activa
ESTADISTICA: 4 de cada 10 | PYMES adoptaron IA en 2024
[/BLOQUE_ESTADISTICAS]
PROMPT;

    $body = [
        'model'       => ticn_ia_modelo_chat(),
        'messages'    => [
            ['role' => 'system', 'content' => $sistem_prompt . ' NUNCA respondas con JSON. Usa SIEMPRE texto plano con los delimitadores indicados.'],
            ['role' => 'user',   'content' => $prompt_user . "\n\nREGLA ESTRICTA: Responde SOLO con las etiquetas indicadas. Sin JSON, sin código, sin texto extra fuera de los delimitadores."],
        ],
        'temperature' => 0.7,
    ];

    $response = wp_remote_post('https://api.openai.com/v1/chat/completions', array(
        'headers' => ['Authorization' => 'Bearer ' . $api_key, 'Content-Type' => 'application/json'],
        'body'    => json_encode($body),
        'timeout' => 3600,
    ));

    if (is_wp_error($response)) {
        return new WP_Error('api_error', 'Error de conexión con OpenAI (informe): ' . $response->get_error_message());
    }

    $raw = json_decode(wp_remote_retrieve_body($response), true);

    if (isset($raw['usage']['total_tokens'])) {
        if (!registrar_consumo_tokens($raw['usage']['total_tokens'], $payload['user_id'])) {
            return new WP_Error('token_limit', 'Se ha alcanzado el límite diario de tokens de OpenAI.');
        }
    }

    if (!isset($raw['choices'][0]['message']['content'])) {
        return new WP_Error('api_error', 'Respuesta inesperada de OpenAI (informe).');
    }

    $texto = $raw['choices'][0]['message']['content'];

    // --- Parsear campos simples ---
    $parsed = array(
        'titulo'              => '',
        'titulo_simplificado' => '',
        'keyword_portada'     => '',
        'bloques_titulo_texto' => array(),
        'bloques_estadisticas' => array(),
    );

    if (preg_match('/\[TITULO\]([\s\S]*?)\[\/TITULO\]/i', $texto, $m)) {
        $parsed['titulo'] = trim($m[1]);
    }
    if (preg_match('/\[TITULO_SIMPLIFICADO\]([\s\S]*?)\[\/TITULO_SIMPLIFICADO\]/i', $texto, $m)) {
        $parsed['titulo_simplificado'] = trim($m[1]);
    }
    if (preg_match('/\[PORTADA\]([\s\S]*?)\[\/PORTADA\]/i', $texto, $m)) {
        $parsed['keyword_portada'] = trim($m[1]);
    }

    // --- Parsear bloques TITULO_TEXTO (puede haber varios) ---
    if (preg_match_all('/\[BLOQUE_TITULO_TEXTO\]([\s\S]*?)\[\/BLOQUE_TITULO_TEXTO\]/i', $texto, $ms)) {
        foreach ($ms[1] as $bloque_raw) {
            $titulo_bloque = '';
            $texto_bloque  = '';
            if (preg_match('/^TITULO:\s*(.+)/m', $bloque_raw, $t)) {
                $titulo_bloque = trim($t[1]);
            }
            if (preg_match('/^TEXTO:\s*([\s\S]+)/m', $bloque_raw, $t)) {
                $texto_bloque = trim($t[1]);
            }
            if ($titulo_bloque || $texto_bloque) {
                $parsed['bloques_titulo_texto'][] = array(
                    'titulo' => $titulo_bloque,
                    'texto'  => $texto_bloque,
                );
            }
        }
    }

    // --- Parsear bloques ESTADISTICAS (puede haber varios) ---
    if (preg_match_all('/\[BLOQUE_ESTADISTICAS\]([\s\S]*?)\[\/BLOQUE_ESTADISTICAS\]/i', $texto, $ms)) {
        foreach ($ms[1] as $bloque_raw) {
            $stats = array();
            if (preg_match_all('/^ESTADISTICA:\s*(.+?)\|(.+)/m', $bloque_raw, $se)) {
                foreach ($se[1] as $idx => $val) {
                    $stats[] = array(
                        'valor' => trim($val),
                        'texto' => trim($se[2][$idx]),
                    );
                }
            }
            if (!empty($stats)) {
                $parsed['bloques_estadisticas'][] = $stats;
            }
        }
    }

    if (empty($parsed['titulo'])) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            ticn_ia_log('invocar_ia_para_informe - fallo al parsear: ' . substr($texto, 0, 500));
        }
        return new WP_Error('parsing_error', 'La IA no devolvió los delimitadores esperados para el informe.');
    }

    return $parsed;
}

/**
 * Llamada dedicada a OpenAI para generar el cuerpo estructurado del PDF de un informe/estudio.
 * Se ejecuta en segunda llamada separada para evitar competencia de tokens con los campos cortos.
 * Estructura basada en el PDF de Agroalimentación - Informes de Tendencias Tecnológicas (dic. 2025).
 */
function invocar_ia_para_cuerpo_pdf_informe($titulo, $tematica_nombre, $guion, $estadisticas_contexto, $user_id) {
    set_time_limit(0);
    ticn_ia_log('[cuerpo_pdf_informe] invocar_ia_para_cuerpo_pdf_informe START - titulo=' . $titulo);

    $api_key = ticn_ia_openai_key();

    $guion_context = !empty($guion) ? "\nPUNTOS CLAVE A DESARROLLAR: {$guion}" : '';
    $stats_context = !empty($estadisticas_contexto) ? "\nESTADÍSTICAS YA GENERADAS (úsalas en las secciones Economía y Datos):\n{$estadisticas_contexto}" : '';

    $prompt_user = <<<PROMPT
Eres un redactor experto del portal TIC Negocios (Cámara de Comercio de Valencia).

Genera el CUERPO COMPLETO de un informe de tendencias tecnológicas para el siguiente tema:

TÍTULO: {$titulo}
TEMÁTICA: {$tematica_nombre}{$guion_context}{$stats_context}

=== EJEMPLO EXACTO DE ESTRUCTURA A SEGUIR ===
El documento debe seguir EXACTAMENTE este patrón HTML, tal como aparece en nuestros informes publicados (el ejemplo usa el sector Agroalimentación como tema, tú usarás el tema indicado arriba):

<h2>MÁS SOSTENIBLE, DIGITAL Y CENTRADO EN EL CONSUMIDOR</h2>
<p>En 2025, el sector agroalimentario avanza hacia un modelo más eficiente, sostenible y tecnológicamente avanzado. La presión regulatoria, el impacto del cambio climático y la demanda de productos más seguros y responsables están acelerando la adopción de soluciones como la inteligencia artificial, el IoT, la agricultura de precisión o la trazabilidad digital.</p>
<p>Este proceso de transformación no solo mejora la productividad y el uso de recursos, sino que también responde a un consumidor que exige más transparencia, calidad y compromiso ambiental en toda la cadena alimentaria.</p>

<h2>Índice</h2>
<ol>
<li>Economía del sector</li>
<li>Datos</li>
<li>Grado de disrupción</li>
<li>Retos</li>
<li>Oportunidades</li>
<li>Casos de éxito</li>
<li>Conclusiones</li>
</ol>

<h2>1. Economía del sector</h2>
<p>El sector agroalimentario aportó 125.160 millones de euros al conjunto de la economía nacional, consolidándose como uno de los motores de empleo y generación de valor añadido del país.</p>
<ul>
<li><strong>8,6%</strong> — del Producto Interior Bruto (PIB) Nacional</li>
<li><strong>125.160 M€</strong> — Valor Añadido Bruto (VAB) del sector</li>
<li><strong>2,51 M</strong> — de ocupados (+1,4% respecto al año anterior)</li>
<li><strong>11,5%</strong> — del empleo total nacional generado por el sector</li>
</ul>

<h2>2. Datos</h2>
<p>En 2024, el sector agroalimentario español alcanzó un nuevo máximo histórico con 75.090 millones de euros en exportaciones, lo que representa un crecimiento del 5,8% interanual respecto a 2023. Este incremento consolida a España como uno de los líderes europeos en exportación de alimentos y bebidas, especialmente en frutas, hortalizas, aceite de oliva y productos cárnicos.</p>
<p>El sector registró en 2024 un saldo comercial positivo de 19.232 millones de euros, lo que supone un aumento del 21,2% respecto al año anterior. Este dato refleja el buen posicionamiento exterior del sector y su resiliencia frente al contexto inflacionario y geopolítico.</p>
<p>El valor añadido bruto (VAB) del sector agroalimentario español alcanzó en 2024 los 125.160 millones de euros, con un crecimiento del 3,9%, en contraste con la caída del 2,9% registrada de media en la Unión Europea. El dato confirma la competitividad de la cadena agroalimentaria española y su capacidad de adaptación en entornos cambiantes.</p>

<h2>3. Grado de disrupción</h2>
<p>En 2025, la transformación tecnológica del sector agroalimentario se consolida como un factor clave para garantizar su competitividad, sostenibilidad y resiliencia. La digitalización abarca todas las fases de la cadena de valor: desde la planificación de cultivos hasta la distribución final del producto, impulsando una integración vertical entre productores, transformadores y distribuidores.</p>
<p>Las tecnologías más disruptivas hoy en día son la biotecnología, la robótica, la inteligencia artificial y el Internet de las cosas (IoT), que están mejorando notablemente la eficiencia productiva y la capacidad de adaptación ante retos climáticos y de mercado. Aunque otras como la blockchain o la impresión 3D avanzan más lentamente, ya se vislumbran casos prácticos en trazabilidad alimentaria o innovación en productos funcionales.</p>

<h3>BIOTECNOLOGÍA</h3>
<p>La biotecnología se consolida como una herramienta clave en 2025, especialmente en la edición genética vegetal, el desarrollo de cultivos más resistentes al estrés hídrico y la mejora de la eficiencia en fertilizantes biológicos. Las grandes cooperativas y centros de investigación lideran su integración.</p>

<h3>INTELIGENCIA ARTIFICIAL</h3>
<p>La IA vive un momento de expansión en toda la cadena agroalimentaria. En el campo, se emplea para anticipar cosechas, prevenir enfermedades y ajustar insumos en tiempo real. En la industria, optimiza la logística y la calidad del producto final. Es una de las tecnologías con mayor crecimiento interanual en el sector.</p>

<h3>ROBÓTICA</h3>
<p>La robótica sigue avanzando en entornos industriales (packing, clasificado, logística), aunque su despliegue en campo abierto es más limitado por la complejidad de los entornos. Destacan las soluciones de robotización para recolección selectiva, ordeño automático y alimentación ganadera.</p>

<h3>IOT-5G</h3>
<p>El Internet de las Cosas es esencial para la agricultura de precisión. En 2025, miles de explotaciones cuentan con sensores para medir humedad, temperatura, clima o consumo hídrico. El 5G comienza a activarse en zonas piloto, con resultados prometedores.</p>

<h3>ANALÍTICA DE DATOS</h3>
<p>El análisis avanzado de datos es ya una herramienta común en el sector, integrada en plataformas de gestión agronómica y trazabilidad. Permite tomar decisiones informadas sobre riego, siembra, fertilización o previsiones de mercado.</p>

<h3>BLOCKCHAIN</h3>
<p>Aunque todavía en fase de adopción parcial, el blockchain empieza a aplicarse en proyectos de trazabilidad alimentaria para certificar el origen, la calidad o las prácticas sostenibles. Es clave en productos de alto valor añadido como el aceite de oliva virgen extra o el vino con D.O.</p>

<h2>4. Retos</h2>
<p>En 2025, el sector agroalimentario avanza hacia una digitalización cada vez más necesaria, pero también más compleja. A pesar del auge de soluciones tecnológicas como la inteligencia artificial, el IoT o la robótica, muchos actores —especialmente pequeñas y medianas explotaciones— se enfrentan a importantes barreras para su adopción efectiva. La competitividad del sector ya no depende solo de producir más, sino de hacerlo mejor, con menos recursos y mayor trazabilidad.</p>

<h3>1. Falta de conectividad en entornos rurales</h3>
<p>A pesar del avance de soluciones tecnológicas aplicadas al campo, muchas zonas rurales en España siguen sin una infraestructura de red adecuada. Esta carencia limita el despliegue de sensores, estaciones climáticas, maquinaria conectada y plataformas cloud que requieren conexión constante.</p>
<p>La llegada del 5G supone una gran oportunidad, pero su despliegue aún es parcial y no alcanza a todas las regiones agrícolas. Sin conectividad, la transformación digital del campo se queda en papel.</p>

<h3>2. Baja capacitación digital y falta de perfiles técnicos</h3>
<p>La digitalización no solo requiere tecnología, sino personas formadas capaces de integrarla y usarla correctamente. En 2025, uno de los mayores retos del sector es la brecha de competencias digitales, especialmente en explotaciones familiares o zonas rurales envejecidas.</p>
<p>Muchos agricultores no tienen acceso a formación especializada en herramientas como plataformas agronómicas, análisis de datos o gestión de cultivos por IA. La falta de técnicos cualificados también dificulta el soporte necesario para una transformación efectiva y sostenible.</p>

<h3>3. Dificultad para integrar tecnologías de forma coordinada</h3>
<p>En muchas explotaciones agroalimentarias, la adopción de tecnología ha sido fragmentada y sin una visión estratégica global. Se implantan sensores, ERPs o sistemas de trazabilidad de forma independiente, generando silos de información que no se comunican entre sí.</p>
<p>Esta desconexión tecnológica reduce el potencial de eficiencia, provoca duplicidades y dificulta la toma de decisiones basada en datos. La interoperabilidad y la visión 360° de la producción siguen siendo grandes pendientes en la digitalización del sector.</p>

<h3>4. Altos costes de implementación y dificultad para escalar</h3>
<p>Aunque muchas soluciones tecnológicas han demostrado su valor, el coste de entrada sigue siendo elevado para una gran parte del sector, especialmente para pequeñas y medianas explotaciones. Además, muchas herramientas están diseñadas para grandes superficies o producciones intensivas, lo que limita su escalabilidad a otros modelos productivos.</p>
<p>Sin financiación, modelos de negocio flexibles y soluciones adaptadas, la innovación tecnológica corre el riesgo de quedarse reservada solo para los grandes actores del sector.</p>

<h3>5. Fragmentación de la oferta y falta de adaptación al contexto local</h3>
<p>El ecosistema de innovación AgTech crece a buen ritmo en España, pero lo hace de forma muy fragmentada. Existen decenas de soluciones tecnológicas en el mercado, pero pocas están realmente diseñadas teniendo en cuenta la realidad agroclimática, operativa y cultural del campo español.</p>
<p>Además, muchas no se integran fácilmente entre sí ni con sistemas preexistentes, lo que genera fricciones y frena su adopción. Falta más colaboración entre desarrolladores, cooperativas, universidades y empresas para crear soluciones conectadas, abiertas y verdaderamente útiles.</p>

<h3>6. Resistencia al cambio cultural y necesidad de acompañamiento</h3>
<p>La tecnología no transforma por sí sola: necesita de una transformación organizativa y cultural. En 2025, uno de los grandes retos del sector sigue siendo la resistencia al cambio por parte de productores, técnicos o responsables de explotaciones.</p>
<p>Para que la innovación funcione, debe ir acompañada de un proceso de sensibilización, formación, soporte técnico y demostración práctica de beneficios.</p>

<h2>5. Oportunidades</h2>
<p>En un contexto marcado por la volatilidad climática, el aumento de los costes de producción y una mayor exigencia por parte de los consumidores, el sector agroalimentario encuentra en la tecnología una de sus principales palancas de competitividad y resiliencia. La transformación digital no solo ofrece respuestas a los desafíos actuales, sino que abre nuevas vías para aumentar el valor añadido, diversificar productos, reducir impactos ambientales y mejorar la eficiencia en toda la cadena.</p>

<h3>1. La consolidación de la agricultura de precisión y basada en datos</h3>
<p>El uso combinado de sensores, plataformas digitales, imágenes satelitales y predicción por IA permite a agricultores y técnicos tomar decisiones más precisas y en tiempo real.</p>
<p>Esta práctica no solo mejora el rendimiento de los cultivos, sino que reduce el consumo de agua, fertilizantes y fitosanitarios. La generalización de estas soluciones permite avanzar hacia una agricultura más sostenible, rentable y adaptada al cambio climático.</p>

<h3>2. La trazabilidad digital como valor añadido y ventaja comercial</h3>
<p>En un entorno donde los consumidores exigen más información y transparencia, la digitalización de la trazabilidad (a través de blockchain, sensores o etiquetas inteligentes) permite certificar el origen, la sostenibilidad o el tratamiento de cada producto.</p>
<p>Esto genera confianza, facilita el cumplimiento normativo y abre oportunidades de acceso a mercados más exigentes, como los ecológicos, gourmet o de exportación.</p>

<h3>3. Nuevos modelos de negocio basados en innovación alimentaria</h3>
<p>Las tecnologías emergentes como la impresión 3D de alimentos, los ingredientes funcionales, la fermentación de precisión o las proteínas alternativas están impulsando un nuevo ecosistema de startups foodtech y transformación agroindustrial.</p>
<p>España ya cuenta con casos de éxito en este campo y se posiciona como un país innovador en la creación de alimentos más saludables, sostenibles y personalizados.</p>

<h3>4. Automatización y robótica para afrontar la escasez de mano de obra</h3>
<p>El uso de robots para recolección, clasificación, ordeño o logística interna está creciendo, especialmente en sectores con alta estacionalidad o dificultad para cubrir puestos laborales.</p>
<p>Esta automatización permite mantener la productividad, reducir la carga física del trabajo agrícola y mejorar la calidad del producto final. Además, puede facilitar el relevo generacional al hacer el campo más atractivo y tecnificado.</p>

<h3>5. Fuerte apoyo público y fondos europeos para innovación rural</h3>
<p>La llegada de fondos del Plan Estratégico de la PAC y del PERTE Agroalimentario ha generado un contexto muy favorable para la adopción tecnológica.</p>
<p>En 2025, existen ayudas específicas para digitalización, sostenibilidad y modernización de explotaciones y cooperativas, lo que permite reducir las barreras económicas de entrada e impulsar ecosistemas rurales más conectados e innovadores.</p>

<h2>6. Casos de éxito</h2>
<p>La innovación en el sector agroalimentario español ha alcanzado un nuevo nivel en 2025. La integración estratégica de tecnologías como inteligencia artificial, IoT, análisis de datos y robótica está transformando no solo la producción sino también la gestión sostenible del agua, la eficiencia energética, la trazabilidad y la competitividad internacional. Estos ejemplos aportan evidencia de cómo la tecnología aplicada es ya un factor determinante para el futuro del agro.</p>

<h3>6.1 Primer Semestre 2025</h3>

<h3>INTELIGENCIA ARTIFICIAL</h3>
<p><em>Campo de Cartagena: regadío inteligente y agricultura sosteniblemente tecnificada</em></p>
<p>En 2025, el <strong>Campo de Cartagena</strong> se consolida como una de las zonas agrícolas más tecnificadas de Europa. Con más de 1.000 sensores desplegados y más de 72 millones de datos procesados al año, se ha convertido en la cuenca agraria más monitorizada del continente. Esta infraestructura permite aplicar modelos de inteligencia artificial para fertirrigación de precisión, reduciendo el uso de agua y optimizando el rendimiento.</p>
<p>La región genera más del 37% del PIB comarcal, da empleo a más de 47.000 personas y exporta el 70% de su producción. Su apuesta por tecnologías como el uso de aguas regeneradas y la colaboración con la UPCT —a través del programa Agroalnext— refuerzan un modelo de agricultura eficiente y exportadora.</p>

<h3>IoT + IA</h3>
<p><em>ALARAD (Ribera del Duero): IA, sensores y viticultura de precisión</em></p>
<p>El <strong>proyecto internacional ALARAD</strong> ha desarrollado una plataforma inteligente para viticultura de precisión que ya opera con éxito en los viñedos de <strong>Bodegas Bohórquez</strong> (D.O. Ribera del Duero). Mediante la integración de sensores IoT, teledetección e inteligencia artificial, el sistema permite monitorizar variables clave como el vigor del cultivo, el estado fisiológico o el pH del fruto.</p>
<p>El proyecto, fruto de una colaboración entre CT y KETI (Corea del Sur), incorpora modelos predictivos que anticipan la producción por hectárea y está diseñado para ser escalable y replicable en otros cultivos y territorios, incluso en zonas con conectividad limitada.</p>

<h3>BLOCKCHAIN</h3>
<p><em>Lidl – Trazabilidad con blockchain en el Aceite de Oliva Virgen Extra "Primera Cosecha"</em></p>
<p><strong>Lidl España</strong> ha introducido en 2025 su nueva referencia de AOVE llamada "Primera Cosecha", desarrollada dentro del proyecto Olivar Tradicional. Mediante una plataforma basada en tecnología blockchain, cada botella contiene un código QR que permite al consumidor acceder a un registro inmutable con información detallada sobre origen, método de cultivo, proceso de extracción y notas de cata.</p>
<p>El sistema fue desarrollado junto a la consultora tecnológica <strong>Izertis</strong> y se presentó oficialmente en Expoliva 2025 como un ejemplo de innovación aplicada a la trazabilidad agroalimentaria.</p>

<h3>6.2 Segundo Semestre 2025</h3>

<h3>IA + ANALÍTICA DE DATOS</h3>
<p><em>España refuerza liderazgo en IA aplicada al sistema agroalimentario</em></p>
<p>El <strong>Ministerio de Agricultura, Pesca y Alimentación</strong> destacó que España ha consolidado su papel como referente internacional en la aplicación de inteligencia artificial a la agroalimentación. Se subrayó el uso de IA para tareas como la detección de cultivos con riesgo de abandono, la actualización de capas de cultivo mediante imágenes satelitales y simulaciones predictivas de ayudas agrarias.</p>
<p>Se mencionó la existencia de más de 800 empresas de tecnología agraria en España y el apoyo a proyectos de innovación a través de fondos públicos que fomentan el uso de IA, robótica y macrodatos para mejorar procesos productivos y sostenibilidad del sector.</p>

<h3>IA PREDICTIVA + AGRICULTURA DE PRECISIÓN</h3>
<p><em>SmartDate, sistema de clasificación inteligente de frutas con IA</em></p>
<p>El sistema <strong>SmartDate</strong>, desarrollado en 2025, combina inteligencia artificial avanzada con sensores multiespectrales y aprendizaje reforzado para clasificar frutas según calidad y vida útil. Con más del 94% de precisión, este modelo reduce desperdicio, mejora la calidad del producto y establece un nuevo estándar para el control automatizado de cosecha y postcosecha mediante IA.</p>
<p>Aunque aún en fase de investigación aplicada, representa un caso avanzado de uso de IA para calidad de producto en agroindustria con potencial de escalado comercial.</p>

<h2>7. Conclusiones</h2>
<p>El sector agroalimentario español está inmerso en una transformación tecnológica profunda, orientada a mejorar la sostenibilidad, eficiencia y trazabilidad. En 2025, la digitalización no es una promesa futura, sino una necesidad operativa real para mantener la competitividad en un entorno cada vez más exigente y regulado.</p>
<p>Tecnologías como la inteligencia artificial, el IoT, la biotecnología, la robótica, la trazabilidad blockchain o la realidad aumentada ya se aplican en distintos eslabones de la cadena agroalimentaria. Su impacto se observa en áreas como la predicción de cultivos, la optimización del riego, la gestión de calidad, la reducción del uso de insumos o la mejora de la experiencia del operario en campo.</p>
<p>Los casos de éxito analizados —Campo de Cartagena, MARIPOSA, ALARAD, SpectralGeo, CARTADi, AgRimate o el proyecto blockchain de Lidl— reflejan cómo la innovación tecnológica ya está generando resultados tangibles en productividad, sostenibilidad, diferenciación comercial y reducción del impacto ambiental.</p>
<p>A pesar de los avances, el sector sigue enfrentando retos importantes: la falta de conectividad en zonas rurales, la escasa capacitación digital, los altos costes de implantación y la falta de interoperabilidad entre soluciones limitan su adopción a gran escala, especialmente en explotaciones pequeñas y medianas. La cooperación entre administraciones, cooperativas, universidades y empresas se ha consolidado como el modelo más eficaz para escalar soluciones tecnológicas y adaptarlas al territorio.</p>

=== FIN DEL EJEMPLO ===

INSTRUCCIONES:
- Replica EXACTAMENTE este patrón HTML para el tema indicado arriba: (1) titular en mayúsculas con <h2> que resume el estado del sector + 2 párrafos de presentación, (2) índice con <ol> (7 ítems), (3) 7 secciones con <h2> numerados.
- Sección 1 (Economía): párrafo + <ul><li><strong>CIFRA</strong> — descripción</li> con KPIs clave del sector.
- Sección 2 (Datos): exactamente 3 párrafos con datos cuantitativos del sector.
- Sección 3 (Grado de disrupción): 2 párrafos de contexto + grid de tecnologías con <h3>NOMBRE TECNOLOGÍA EN MAYÚSCULAS</h3><p>descripción</p> (4-6 tecnologías relevantes).
- Sección 4 (Retos): párrafo introductorio + exactamente 6 retos con <h3>N. Título reto</h3><p>párrafo 1</p><p>párrafo 2</p>.
- Sección 5 (Oportunidades): párrafo introductorio + exactamente 5 oportunidades con <h3>N. Título oportunidad</h3><p>párrafo 1</p><p>párrafo 2</p>.
- Sección 6 (Casos de éxito): párrafo introductorio + subsección <h3>6.1 Primer Semestre [año]</h3> con 3 casos y subsección <h3>6.2 Segundo Semestre [año]</h3> con 2 casos. Cada caso: <h3>ETIQUETA TECNOLOGÍA</h3><p><em>Título del caso</em></p><p><strong>Nombre empresa</strong> descripción...</p><p>párrafo 2...</p>.
- Sección 7 (Conclusiones): exactamente 4 párrafos.
- HTML semántico limpio: solo <p>, <h2>, <h3>, <strong>, <em>, <ul>, <ol>, <li>. Sin estilos inline, sin clases CSS, sin atributos HTML.
- Devuelve ÚNICAMENTE el HTML, sin explicaciones ni texto fuera del HTML.
PROMPT;

    $body = [
        'model'       => ticn_ia_modelo_chat(),
        'max_tokens'  => 12000,
        'messages'    => [
            ['role' => 'system', 'content' => 'Eres un redactor experto en informes de tendencias tecnológicas empresariales. Genera SOLO HTML semántico limpio para el cuerpo completo del informe. Sin estilos inline, sin clases CSS, sin markdown, sin explicaciones fuera del HTML.'],
            ['role' => 'user',   'content' => $prompt_user],
        ],
        'temperature' => 0.7,
    ];

    for ($intento = 1; $intento <= 2; $intento++) {
        $response = wp_remote_post('https://api.openai.com/v1/chat/completions', array(
            'headers' => ['Authorization' => 'Bearer ' . $api_key, 'Content-Type' => 'application/json'],
            'body'    => json_encode($body),
            'timeout' => 3600,
        ));

        if (is_wp_error($response)) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                ticn_ia_log('invocar_ia_para_cuerpo_pdf_informe - error conexión intento ' . $intento . ': ' . $response->get_error_message());
            }
            continue;
        }

        $raw = json_decode(wp_remote_retrieve_body($response), true);

        if (isset($raw['usage']['total_tokens'])) {
            registrar_consumo_tokens($raw['usage']['total_tokens'], $user_id);
        }

        $contenido = trim($raw['choices'][0]['message']['content'] ?? '');

        if (!empty($contenido) && strlen($contenido) > 500) {
            $contenido = preg_replace('/^```html?\s*/i', '', $contenido);
            $contenido = preg_replace('/\s*```$/i', '', $contenido);
            return $contenido;
        }

        $finish_reason = $raw['choices'][0]['finish_reason'] ?? 'unknown';
        if (defined('WP_DEBUG') && WP_DEBUG) {
            ticn_ia_log('invocar_ia_para_cuerpo_pdf_informe - intento ' . $intento . ' respuesta insuficiente (finish_reason=' . $finish_reason . ', chars=' . strlen($contenido) . ')');
        }
    }

    return '';
}

/**
 * Procesador de guías: crea un post tipo 'guia' y rellena los campos ACF.
 * Se llama desde ejecutar_generacion_contenido_job() cuando tipo_contenido es 'guia'.
 */
function ejecutar_generacion_guia_job($payload) {
    try {
        $resultado = invocar_ia_para_guia($payload);

        if (is_wp_error($resultado)) {
            return $resultado;
        }

        $campos_requeridos = ['titulo', 'subtitulo', 'texto_visible'];
        foreach ($campos_requeridos as $campo) {
            if (empty($resultado[$campo])) {
                return new WP_Error('invalid_response', 'El generador IA no devolvió el campo requerido: ' . $campo);
            }
        }

        // Crear el post de tipo 'guia' (borrador)
        $post_data = array(
            'post_title'   => sanitize_text_field($resultado['titulo']),
            'post_content' => '', // El contenido va en campos ACF, no en post_content
            'post_excerpt' => sanitize_textarea_field($payload['descripcion_corta'] ?? ''),
            'post_status'  => 'draft',
            'post_author'  => $payload['user_id'],
            'post_type'    => 'guia',
        );

        $post_id = wp_insert_post($post_data, true);

        if (is_wp_error($post_id)) {
            return new WP_Error('post_creation_error', 'Error al crear el borrador de guía en WordPress.');
        }

        // --- CAMPOS ACF TEXTUALES ---
        update_field('subtitulo_listado',        sanitize_text_field($resultado['subtitulo']),               $post_id);
        update_field('tipo',                     'descarga',                                                  $post_id); // required, por defecto descarga
        update_field('texto_descriptivo_visible', wp_kses_post($resultado['texto_visible']),                  $post_id);
        update_field('texto_descriptivo_oculto',  wp_kses_post($resultado['texto_oculto'] ?? ''),             $post_id);
        update_field('encontrar_en_esta_guia',    wp_kses_post($resultado['encontrar'] ?? ''),                $post_id);
        update_field('aviso_legal_texto',         sanitize_textarea_field($resultado['aviso_legal'] ?? ''),  $post_id);

        // --- CUERPO PDF (llamada dedicada para no competir tokens con campos cortos) ---
        ticn_ia_log('[cuerpo_pdf] INICIO - post_id=' . $post_id . ' titulo=' . $resultado['titulo']);
        $tematica_term_pdf   = get_term($payload['tematica_id']);
        $tematica_nombre_pdf = $tematica_term_pdf && !is_wp_error($tematica_term_pdf) ? $tematica_term_pdf->name : 'Tecnología';
        $cuerpo_html = invocar_ia_para_cuerpo_pdf(
            $resultado['titulo'],
            $tematica_nombre_pdf,
            $payload['palabras_clave'] ?? '',
            $resultado['texto_oculto'] ?? '',
            $payload['user_id']
        );
        if (!empty($cuerpo_html)) {
            update_field('cuerpo_del_pdf', wp_kses_post($cuerpo_html), $post_id);
            ticn_ia_log('[cuerpo_pdf] OK - ' . strlen($cuerpo_html) . ' chars guardados en post_id=' . $post_id);
        } else {
            ticn_ia_log('[cuerpo_pdf] VACIO - invocar_ia_para_cuerpo_pdf devolvio string vacío para post_id=' . $post_id);
        }

        // --- METADATA ---
        update_post_meta($post_id, '_generado_por_ia',    '1');
        update_post_meta($post_id, '_ia_tipo_contenido',  $payload['tipo_contenido']);
        update_post_meta($post_id, '_ia_tematica_id',     $payload['tematica_id']);

        // --- TAXONOMÍAS ---
        $terms = array_unique(array_filter(array_merge([$payload['tematica_id']], $payload['subtematicas'] ?? [])));
        wp_set_post_terms($post_id, $terms, 'tecnologia');

        // --- CATEGORÍA (via IA) ---
        $api_key_guia = ticn_ia_openai_key();
        $contenido_guia = trim(
            $resultado['titulo'] . "\n" .
            ($resultado['subtitulo'] ?? '') . "\n" .
            strip_tags($resultado['texto_visible'] ?? '') . "\n" .
            strip_tags($resultado['texto_oculto'] ?? '')
        );
        $sug_guia = analizar_contenido_para_taxonomias($resultado['titulo'], $contenido_guia, $api_key_guia, 'categoria-guia');
        if ($sug_guia && !empty($sug_guia['categoria'])) {
            $cat_ids = array_column($sug_guia['categoria'], 'id');
            wp_set_object_terms($post_id, array_map('intval', $cat_ids), 'categoria-guia', true);
        }

        // --- IMÁGENES DESDE PEXELS ---
        $pexels_api_key = get_field('pexels_api_key', 'option');
        if (!empty($pexels_api_key)) {
            // imagen_fondo
            if (!empty($resultado['keyword_portada'])) {
                $termino = str_replace('_', ' ', $resultado['keyword_portada']);
                $pex = wp_remote_get("https://api.pexels.com/v1/search?query=" . urlencode($termino) . "&per_page=1&orientation=landscape", array(
                    'headers' => ['Authorization' => $pexels_api_key],
                    'timeout' => 15,
                ));
                if (!is_wp_error($pex)) {
                    $pex_data = json_decode(wp_remote_retrieve_body($pex), true);
                    if (!empty($pex_data['photos'][0]['src']['large'])) {
                        $img_info = descargar_y_añadir_imagen_wordpress($pex_data['photos'][0]['src']['large'], $resultado['titulo']);
                        if ($img_info && isset($img_info['attachment_id'])) {
                            update_field('imagen_fondo', $img_info['attachment_id'], $post_id);
                            set_post_thumbnail($post_id, $img_info['attachment_id']);
                        }
                    }
                }
            }

            // imagen_landing (término diferente si la IA lo proporcionó)
            $keyword_landing = $resultado['keyword_landing'] ?? $resultado['keyword_portada'] ?? '';
            if (!empty($keyword_landing)) {
                $termino = str_replace('_', ' ', $keyword_landing);
                $pex = wp_remote_get("https://api.pexels.com/v1/search?query=" . urlencode($termino) . "&per_page=3&orientation=portrait", array(
                    'headers' => ['Authorization' => $pexels_api_key],
                    'timeout' => 15,
                ));
                if (!is_wp_error($pex)) {
                    $pex_data = json_decode(wp_remote_retrieve_body($pex), true);
                    // Usar la segunda foto si existe para que no sea la misma que imagen_fondo
                    $foto = $pex_data['photos'][1]['src']['large'] ?? $pex_data['photos'][0]['src']['large'] ?? '';
                    if (!empty($foto)) {
                        $img_info = descargar_y_añadir_imagen_wordpress($foto, $resultado['titulo'] . ' landing');
                        if ($img_info && isset($img_info['attachment_id'])) {
                            update_field('imagen_landing', $img_info['attachment_id'], $post_id);
                        }
                    }
                }
            }
        }

        return array(
            'post_id'    => $post_id,
            'url'        => get_permalink($post_id),
            'url_editar' => get_edit_post_link($post_id, 'raw'),
        );

    } catch (Exception $e) {
        return new WP_Error('exception', $e->getMessage());
    }
}

/**
 * Llama a OpenAI con un prompt diseñado para generar los campos ACF de una guía.
 */
function invocar_ia_para_guia($payload) {
    set_time_limit(0);

    $api_key = ticn_ia_openai_key();

    $tematica_term   = get_term($payload['tematica_id']);
    $tematica_nombre = $tematica_term && !is_wp_error($tematica_term) ? $tematica_term->name : 'Tecnología';

    $sistem_prompt = get_field('prompt_modulo_6', 'option');
    if (empty($sistem_prompt)) {
        $sistem_prompt = 'Eres un redactor experto del portal TIC Negocios (Cámara de Comercio de Valencia). Tu objetivo es escribir contenidos de excelente nivel técnico y accesibles. Responde en texto estructurado.';
    }
    $sistem_prompt = str_ireplace('JSON', 'texto estructurado', $sistem_prompt);

    $titulo_sugerido_line = !empty($payload['titulo_sugerido'])
        ? "\nTÍTULO SUGERIDO: {$payload['titulo_sugerido']} (úsalo solo como orientación temática, el título final debe surgir del contenido)"
        : '';

    $guion_line = !empty($payload['palabras_clave'])
        ? "\n\nGUIÓN / PUNTOS CLAVE (son los subtemas y enfoques que DEBES desarrollar; intégralos de forma natural): {$payload['palabras_clave']}"
        : '';

    $fuente_prompt = get_fonts_search();
    $texto_fuentes = $fuente_prompt['prompt'];

    $prompt_user = <<<PROMPT
Necesito que redactes una GUÍA PRÁCTICA completa para el portal TIC Negocios, con la siguiente configuración:

TEMÁTICA PRINCIPAL: {$tematica_nombre}
NIVEL DE PROFUNDIDAD: {$payload['nivel_profundidad']}
TONO EDITORIAL: {$payload['tono_editorial']}{$titulo_sugerido_line}{$guion_line}

=== POLÍTICA DE FUENTES Y VERACIDAD ===
{$texto_fuentes}

INSTRUCCIONES:
- La guía debe ser práctica, accionable y útil para empresas y profesionales.
- El TÍTULO debe surgir del contenido que generes; NO debe ser una copia literal del guión ni de las palabras clave.
- TEXTO VISIBLE: Entre 100 y 150 palabras. Es el comienzo de la descripción de la guía. Debe enganchar al lector y presentar el tema. Termina en un punto natural donde tiene sentido cortar y mostrar "Leer más". Usa HTML básico (<p>, <strong>).
- TEXTO OCULTO: Tiene DOS partes en este orden:
  1. CONTINUACIÓN de la descripción (mismo hilo narrativo que el texto visible, sin repetir): entre 100 y 200 palabras. Amplía beneficios, a quién va dirigida y qué problemas resuelve. Usa <p> y <strong>.
  2. ÍNDICE DE CONTENIDOS de la guía: lista numerada de capítulos y subcapítulos que tendría el PDF de la guía. Sigue exactamente este formato HTML (sin márgenes ni estilos inline):
     <p><strong>Índice de contenidos</strong></p>
     <p>01 &nbsp;Título del capítulo 1</p>
     <p>02 &nbsp;Título del capítulo 2</p>
     <p style="padding-left:20px">2.1 &nbsp;Subcapítulo</p>
     <p style="padding-left:20px">2.2 &nbsp;Subcapítulo</p>
     <p>03 &nbsp;Título del capítulo 3</p>
     ...
  Genera entre 4 y 7 capítulos principales, con 2 a 5 subcapítulos cada uno según corresponda. Los títulos deben ser descriptivos y útiles para alguien que vaya a crear el PDF de la guía manualmente.
- ENCONTRAR EN ESTA GUÍA: Lista de 5 a 8 puntos breves (máximo 1 línea cada uno) explicando qué aprenderá el lector. Formato HTML: <ul><li>...</li></ul>.
- AVISO LEGAL: Texto corto en texto plano (sin HTML), máximo 2 frases, indicando que la guía es orientativa y elaborada por TIC Negocios.
- SUBTÍTULO: Una frase corta (máximo 12 palabras) para mostrar en el listado de guías.
- PORTADA y PORTADA_LANDING: Una sola palabra en INGLÉS para buscar la imagen en Pexels (p.ej. technology, cybersecurity, business).

DEVUELVE OBLIGATORIAMENTE en este formato exacto (sin JSON):

[TITULO]
Título SEO optimizado de la guía
[/TITULO]

[SUBTITULO]
Frase corta para el listado
[/SUBTITULO]

[PORTADA]
keyword_en_ingles
[/PORTADA]

[PORTADA_LANDING]
keyword_en_ingles
[/PORTADA_LANDING]

[TEXTO_VISIBLE]
HTML del inicio de la descripción (primeras ~150 palabras)...
[/TEXTO_VISIBLE]

[TEXTO_OCULTO]
HTML de la continuación de la descripción... seguido del índice de contenidos de la guía con capítulos y subcapítulos numerados.
[/TEXTO_OCULTO]

[ENCONTRAR]
<ul><li>Punto 1...</li><li>Punto 2...</li></ul>
[/ENCONTRAR]

[AVISO_LEGAL]
Texto plano del aviso legal...
[/AVISO_LEGAL]
PROMPT;

    $body = [
        'model'       => ticn_ia_modelo_chat(),
        'max_tokens'  => 8000,
        'messages'    => [
            ['role' => 'system', 'content' => $sistem_prompt . ' NUNCA respondas con JSON. Usa SIEMPRE texto plano con los delimitadores indicados.'],
            ['role' => 'user',   'content' => $prompt_user . "\n\nREGLA ESTRICTA: Responde SOLO con las etiquetas [TITULO], [SUBTITULO], [PORTADA], [PORTADA_LANDING], [TEXTO_VISIBLE], [TEXTO_OCULTO], [ENCONTRAR] y [AVISO_LEGAL]. Sin JSON, sin código. Es OBLIGATORIO cerrar TODAS las etiquetas antes de terminar la respuesta."],
        ],
        'temperature' => 0.7,
    ];

    $parsed_guia = null;
    $ultimo_error_guia = null;

    for ($intento = 1; $intento <= 2; $intento++) {
        $response = wp_remote_post('https://api.openai.com/v1/chat/completions', array(
            'headers' => ['Authorization' => 'Bearer ' . $api_key, 'Content-Type' => 'application/json'],
            'body'    => json_encode($body),
            'timeout' => 3600,
        ));

        if (is_wp_error($response)) {
            return new WP_Error('api_error', 'Error de conexión con OpenAI (guía): ' . $response->get_error_message());
        }

        $raw = json_decode(wp_remote_retrieve_body($response), true);

        if (isset($raw['usage']['total_tokens'])) {
            if (!registrar_consumo_tokens($raw['usage']['total_tokens'], $payload['user_id'])) {
                return new WP_Error('token_limit', 'Se ha alcanzado el límite diario de tokens de OpenAI.');
            }
        }

        if (!isset($raw['choices'][0]['message']['content'])) {
            return new WP_Error('api_error', 'Respuesta inesperada de OpenAI (guía).');
        }

        $texto = $raw['choices'][0]['message']['content'];

        $parsed = array(
            'titulo'          => '',
            'subtitulo'       => '',
            'keyword_portada' => '',
            'keyword_landing' => '',
            'texto_visible'   => '',
            'texto_oculto'    => '',
            'encontrar'       => '',
            'aviso_legal'     => '',
        );

        $tags = array(
            'titulo'          => 'TITULO',
            'subtitulo'       => 'SUBTITULO',
            'keyword_portada' => 'PORTADA',
            'keyword_landing' => 'PORTADA_LANDING',
            'texto_visible'   => 'TEXTO_VISIBLE',
            'texto_oculto'    => 'TEXTO_OCULTO',
            'encontrar'       => 'ENCONTRAR',
            'aviso_legal'     => 'AVISO_LEGAL',
        );

        foreach ($tags as $key => $tag) {
            if (preg_match('/\[' . $tag . '\]([\s\S]*?)\[\/' . $tag . '\]/i', $texto, $m)) {
                $parsed[$key] = trim($m[1]);
            }
        }

        if (!empty($parsed['titulo']) && !empty($parsed['texto_visible'])) {
            $parsed_guia = $parsed;
            break;
        }

        $finish_reason = isset($raw['choices'][0]['finish_reason']) ? $raw['choices'][0]['finish_reason'] : 'unknown';
        if (defined('WP_DEBUG') && WP_DEBUG) {
            ticn_ia_log('invocar_ia_para_guia - intento ' . $intento . ' fallo al parsear (finish_reason=' . $finish_reason . '): ' . substr($texto, 0, 3000));
        }
        $ultimo_error_guia = $texto;
    }

    if ($parsed_guia === null) {
        return new WP_Error('parsing_error', 'La IA no devolvió los delimitadores esperados para la guía.');
    }

    return $parsed_guia;
}

/**
 * Llamada dedicada a OpenAI para generar el cuerpo estructurado del PDF de una guía.
 * Se ejecuta en segunda llamada separada para evitar competencia de tokens con los campos cortos.
 */
function invocar_ia_para_cuerpo_pdf($titulo, $tematica_nombre, $guion, $texto_oculto, $user_id) {
    set_time_limit(0);
    ticn_ia_log('[cuerpo_pdf] invocar_ia_para_cuerpo_pdf START - titulo=' . $titulo);

    $api_key = ticn_ia_openai_key();

    $guion_context = !empty($guion) ? "\nPUNTOS CLAVE A DESARROLLAR: {$guion}" : '';
    $indice_context = !empty($texto_oculto) ? "\nÍNDICE YA GENERADO (úsalo como referencia de estructura):\n" . strip_tags($texto_oculto) : '';

    $prompt_user = <<<PROMPT
Eres un redactor experto del portal TIC Negocios (Cámara de Comercio de Valencia).

Genera el CUERPO COMPLETO de un documento PDF profesional para la siguiente guía:

TÍTULO: {$titulo}
TEMÁTICA: {$tematica_nombre}{$guion_context}{$indice_context}

=== EJEMPLO EXACTO DE ESTRUCTURA A SEGUIR ===
El documento debe seguir EXACTAMENTE este patrón HTML, tal como aparece en nuestras guías publicadas (el ejemplo usa Power BI como tema, tú usarás el tema indicado arriba):

<p>Vivimos en una época en la que los datos están en todas partes, pero sin las herramientas adecuadas solo son cifras confusas y difíciles de interpretar. Power BI, la solución de Microsoft, transforma los datos en bruto en ideas claras e inmediatas gracias a paneles interactivos e informes intuitivos. Esta guía está pensada para quienes empiezan desde cero y quieren descubrir qué puede hacer Power BI, pero también para quienes ya tienen algunas bases y desean profundizar con enfoques más técnicos.</p>

<h2>Contenido</h2>
<ol>
<li>¿Por qué Power BI?</li>
<li>¿Qué es Power BI?</li>
<li>Guía de instalación</li>
<li>Conecta tus datos</li>
<li>Visualiza e interactúa con tus números</li>
<li>Paneles que cuentan tu historia</li>
<li>De los datos a la historia: crear informes inteligentes</li>
<li>Datos siempre frescos: la actualización automática</li>
<li>Trabajo en equipo en tiempo real</li>
<li>Datos en tu bolsillo: el poder de Power BI en todas partes</li>
<li>Resultados inteligentes: el poder de la IA integrada</li>
<li>Conclusión</li>
</ol>

<h2>1. ¿Por qué Power BI?</h2>
<p>Power BI es una herramienta flexible que se adapta a empresas de todos los tamaños e industrias. Aquí están los beneficios de cada categoría:</p>
<p><strong>Startups</strong></p>
<ul>
<li><strong>Perspectivas rápidas:</strong> Valida estrategias y atrae inversores.</li>
<li><strong>Flexibilidad:</strong> Adaptable a presupuestos ajustados.</li>
<li><strong>Velocidad:</strong> Decisiones basadas en datos en tiempo real.</li>
</ul>
<p><strong>Negocios familiares</strong></p>
<ul>
<li><strong>Económico:</strong> Power BI Desktop es gratuito.</li>
<li><strong>Simplicidad:</strong> No hace falta un equipo de TI dedicado.</li>
<li><strong>Decisiones rápidas:</strong> Observa con claridad las ventas, gastos y márgenes.</li>
</ul>
<p><strong>Grandes empresas y multinacionales</strong></p>
<ul>
<li><strong>Integración avanzada:</strong> Conéctate con ERP, CRM y sistemas complejos.</li>
<li><strong>Seguridad:</strong> Controles granulares y cumplimiento normativo.</li>
<li><strong>Analítica predictiva:</strong> Funciones de IA para pronósticos y tendencias.</li>
</ul>
<blockquote><strong>Enfoque técnico:</strong> Power BI admite modelos de seguridad avanzados, actualizaciones programadas e integración con Azure y Microsoft 365, lo que lo hace ideal para cualquier escala empresarial.</blockquote>

<h2>2. ¿Qué es Power BI?</h2>
<p>Power BI es una herramienta de <strong>Inteligencia de Negocio</strong> desarrollada por Microsoft que te permite <strong>transformar datos en información útil</strong>. En la práctica, recopila datos de diferentes fuentes (Excel, bases de datos, servicios en la nube, etc.) y los presenta de forma clara y visual, a través de gráficos, tablas y paneles interactivos.</p>
<p>Con Power BI, puedes:</p>
<ul>
<li><strong>Analizar datos</strong> sin necesidad de ser un experto en programación.</li>
<li><strong>Crear informes y paneles personalizados</strong> en pocos clics.</li>
<li><strong>Compartir información</strong> con tu equipo de manera fácil y segura.</li>
</ul>
<p>Para adaptarse a diferentes necesidades, Power BI está disponible en tres modalidades principales:</p>
<ul>
<li><strong>Power BI Desktop:</strong> Es la aplicación gratuita para Windows que permite crear informes y paneles de forma completa.</li>
<li><strong>Power BI Service (Nube):</strong> Versión online accesible desde el navegador que permite publicar, compartir y colaborar en los informes creados con Desktop.</li>
<li><strong>Power BI Mobile:</strong> Aplicación para smartphones y tabletas (iOS y Android) que permite consultar informes y paneles en cualquier momento y lugar.</li>
</ul>

<h2>3. Guía de instalación</h2>
<h3>3.1. Instalar Power BI Desktop</h3>
<p>Descárgalo desde la Microsoft Store (recomendado para actualizaciones automáticas) o directamente desde la web oficial de Microsoft.</p>
<ul>
<li><strong>Requisitos Mínimos:</strong> Windows 10 o superior, 4 GB de RAM (se recomienda 8 GB).</li>
<li>Haz clic en <strong>Obtener Power BI Desktop</strong>.</li>
<li>Ejecuta el archivo de instalación y sigue los pasos (aceptar la licencia, seleccionar carpeta, clic en "Instalar").</li>
</ul>
<h3>3.2. Iniciar sesión en Power BI Service (Nube)</h3>
<p>Inicia sesión con una <strong>cuenta corporativa o educativa</strong> (no funciona con correos personales). Puedes empezar con la versión gratuita o activar una prueba de <strong>Power BI Pro</strong> para acceder a funciones avanzadas.</p>
<h3>3.3. Instalar Power BI Mobile</h3>
<p>Descarga la app <strong>Microsoft Power BI</strong> desde App Store (iOS) o Google Play (Android). Consulta paneles e informes desde cualquier lugar y recibe notificaciones push con actualizaciones.</p>

<h2>Conclusión</h2>
<p>Ya has visto lo potente que es Power BI: desde datos en bruto hasta resultados claros, paneles interactivos hasta informes inteligentes y IA que te ayuda a predecir el futuro. Ahora es el momento de actuar. Descarga Power BI hoy mismo y lleva tu empresa al mundo de la inteligencia de negocio moderna.</p>

=== FIN DEL EJEMPLO ===

INSTRUCCIONES:
- Replica EXACTAMENTE este patrón HTML para el tema indicado arriba: introducción, índice con <ol>, capítulos con <h2> numerados, subcapítulos con <h3> numerados (N.M), listas <ul><li> con <strong> en el término, cajas <blockquote> de enfoque técnico donde aplique, y conclusión final.
- Cada capítulo debe tener entre 150 y 300 palabras de contenido real y útil sobre el tema.
- Genera entre 8 y 12 capítulos principales según la profundidad del tema.
- Mínimo 2500 palabras en total.
- HTML semántico limpio: solo <p>, <h2>, <h3>, <strong>, <em>, <ul>, <ol>, <li>, <blockquote>.
- Sin estilos inline, sin clases CSS, sin atributos HTML.
- Devuelve ÚNICAMENTE el HTML, sin explicaciones ni texto fuera del HTML.
PROMPT;

    $body = [
        'model'       => ticn_ia_modelo_chat(),
        'max_tokens'  => 12000,
        'messages'    => [
            ['role' => 'system', 'content' => 'Eres un redactor experto en tecnología para empresas. Genera SOLO HTML semántico limpio, sin markdown, sin JSON, sin texto fuera del HTML solicitado.'],
            ['role' => 'user',   'content' => $prompt_user],
        ],
        'temperature' => 0.7,
    ];

    for ($intento = 1; $intento <= 2; $intento++) {
        $response = wp_remote_post('https://api.openai.com/v1/chat/completions', array(
            'headers' => ['Authorization' => 'Bearer ' . $api_key, 'Content-Type' => 'application/json'],
            'body'    => json_encode($body),
            'timeout' => 3600,
        ));

        if (is_wp_error($response)) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                ticn_ia_log('invocar_ia_para_cuerpo_pdf - error conexión intento ' . $intento . ': ' . $response->get_error_message());
            }
            continue;
        }

        $raw = json_decode(wp_remote_retrieve_body($response), true);

        if (isset($raw['usage']['total_tokens'])) {
            registrar_consumo_tokens($raw['usage']['total_tokens'], $user_id);
        }

        $contenido = trim($raw['choices'][0]['message']['content'] ?? '');

        if (!empty($contenido) && strlen($contenido) > 500) {
            // Eliminar posibles bloques markdown si el modelo los añade
            $contenido = preg_replace('/^```html?\s*/i', '', $contenido);
            $contenido = preg_replace('/\s*```$/i', '', $contenido);
            return $contenido;
        }

        $finish_reason = $raw['choices'][0]['finish_reason'] ?? 'unknown';
        if (defined('WP_DEBUG') && WP_DEBUG) {
            ticn_ia_log('invocar_ia_para_cuerpo_pdf - intento ' . $intento . ' respuesta insuficiente (finish_reason=' . $finish_reason . ', chars=' . strlen($contenido) . ')');
        }
    }

    return '';
}

/**
 * Construir el prompt e interactuar con la API de OpenAI
 */
function invocar_ia_para_contenido($payload) {
    // Deshabilitar los límites de ejecución nativos de PHP para tiempos de espera ilimitados
    set_time_limit(0);

    $api_key = ticn_ia_openai_key(); 
    
    // Medir tiempo de preparación del prompt
    $tiempo_inicio_preparacion = microtime(true);
    
    // Obtener nombres de las categorías basándonos en los IDs
    $tematica_term = get_term($payload['tematica_id']);
    $tematica_nombre = $tematica_term && !is_wp_error($tematica_term) ? $tematica_term->name : 'Tecnología';
    
    // Modelos: gpt-4o-mini para cosas cortas, gpt-4o o gpt-4-turbo para cosas largas.
    // Lo forzamos a gpt-4o-mini o model base para mantener performance del theme.
    $model = ticn_ia_modelo_chat();
    
    // Obtener prompt master si existiera para el Módulo 6 (Se puede crear este get_field en ACF luego)
    $sistem_prompt_base = get_field('prompt_modulo_6', 'option');
    if (empty($sistem_prompt_base)) {
        $sistem_prompt_base = 'Eres un redactor experto del portal TIC Negocios (Cámara de Comercio de Valencia). Tu objetivo es escribir contenidos de excelente nivel técnico y accesibles aplicando la guía de estilo oficial. Responde en texto estructurado.';
    }
    
    $fuente_prompt = get_fonts_search();
    $texto_fuentes = $fuente_prompt['prompt'];
    $texto_instrucciones_prompt = $fuente_prompt['instrucciones_prompt'];
    
    // Instrucciones de Pexels / Imágenes
    $info_imagenes = "\n\nINSTRUCCIONES CRÍTICAS SOBRE IMÁGENES:\n";
    $info_imagenes .= "- Si necesitas ilustrar el contenido, usa el formato de bloques de Gutenberg para imágenes.\n";
    $info_imagenes .= "- IMPORTANTE: Deja el src con un placeholder EXACTO como src=\"PEXELS_BUSQUEDA_[termino_en_ingles]\" para que luego un filtro las reemplace.\n";
    $info_imagenes .= "- Reemplaza [termino_en_ingles] con una sola palabra clave o término corto en INGLÉS (ej. business, technology, computer, meeting).\n";
    $info_imagenes .= "- Asegúrate de colocar un texto alternativo (alt) en español descriptivo.\n";
    $info_imagenes .= "- Ejem: <!-- wp:image --><figure class=\"wp-block-image\"><img src=\"PEXELS_BUSQUEDA_business\" alt=\"Reunión\" /></figure><!-- /wp:image -->\n";
    
    // Construir líneas opcionales del prompt
    $titulo_sugerido_line = !empty($payload['titulo_sugerido'])
        ? "\nTÍTULO SUGERIDO: {$payload['titulo_sugerido']} (puedes adaptarlo para mejorar el SEO, pero mantén el enfoque exacto)"
        : '';

    $palabras_clave_line = !empty($payload['palabras_clave'])
        ? "\n\nGUIÓN / PALABRAS CLAVE (úsalas como mini-brief: son los subtemas, enfoques y puntos clave que DEBES desarrollar en el contenido; intégralas de forma natural): {$payload['palabras_clave']}"
        : '';

    $prompt_user = <<<PROMPT
Necesito que redactes un artículo completamente nuevo y de alta calidad para el portal, optimizado para SEO, basado en la siguiente configuración:

TIPO DE CONTENIDO: {$payload['tipo_contenido']}
TEMÁTICA PRINCIPAL: {$tematica_nombre}
NIVEL DE PROFUNDIDAD: {$payload['nivel_profundidad']} (Ajusta la terminología y ejemplos a este nivel)
TONO EDITORIAL: {$payload['tono_editorial']}{$titulo_sugerido_line}{$palabras_clave_line}

=== POLÍTICA DE FUENTES Y VERACIDAD ===
$texto_fuentes

$texto_instrucciones_prompt
$info_imagenes

INSTRUCCIONES DE SEO Y ESTRUCTURA HTML:
1. Crea contenido extremadamente completo y útil, con al menos 800 - 1000 palabras si es un artículo.
2. TÍTULO: Redacta primero el contenido completo y luego genera un título original, atractivo y optimizado para SEO que resuma el valor del artículo. El título DEBE surgir del contenido que has escrito, NO debe ser una copia literal de las palabras clave ni del guión. Si se proporciona un "TÍTULO SUGERIDO", úsalo solo como orientación temática, no como título final.
3. Asegúrate de integrar las palabras clave de forma natural a lo largo del texto (densidad 1-2%), pero el título debe ser una frase elaborada y natural, no una lista de palabras.

ESTRUCTURA DE BLOQUES DE GUTENBERG OBLIGATORIA:
- El contenido DEBE estar en formato de bloques de Gutenberg usando comentarios HTML de bloques
- No incluyas el <h1> en el contenido html (eso va en la variable de titulo). Empieza directamente con párrafos iniciales o <h2>.
- Usa <h2> para secciones principales (mínimo 2-3 secciones)
- Usa <h3> para subsecciones dentro de cada <h2>
- FORMATOS OBLIGATORIOS:
  - Párrafos: <!-- wp:paragraph --><p>texto</p><!-- /wp:paragraph -->
  - h2: <!-- wp:heading {"level":2} --><h2>Subtítulo</h2><!-- /wp:heading -->
  - h3: <!-- wp:heading {"level":3} --><h3>Sub-subtítulo</h3><!-- /wp:heading -->
  - Listas: <!-- wp:list --><ul><li>Item</li></ul><!-- /wp:list -->

IMPORTANTE: 
NO DEVUELVAS UN JSON. Devuelve OBLIGATORIAMENTE tu respuesta en este formato exacto de texto plano (usando estos divisores exactos):

[TITULO]
Aquí va tu título SEO optimizado
[/TITULO]

[PORTADA]
Un solo término en inglés (ej. cybersecurity)
[/PORTADA]

[CONTENIDO]
TODO el contenido en formato de bloques HTML Gutenberg...
[/CONTENIDO]
PROMPT;

    // Sobrescribir "JSON" en el system prompt proveído por la base de datos (si existe)
    $sistem_prompt_base = str_ireplace('JSON', 'texto estructurado', $sistem_prompt_base);
    
    $body = [
        'model' => $model,
        'messages' => [
            ['role' => 'system', 'content' => $sistem_prompt_base . '. IMPORTANTE: NUNCA DEVES RESPONDER CON UN JSON NI CÓDIGO. Responde SIEMPRE en TEXTO PLANO.'],
            ['role' => 'user', 'content' => $prompt_user . "\n\nREGLA ESTRICTA DE FORMATO: Responde EXCLUSIVAMENTE usando las etiquetas [TITULO], [PORTADA] y [CONTENIDO]. Prohibido el uso de la sintaxis {} de JSON y prohibido estructurarlo como JSON."]
        ],
        'temperature'     => 0.7
    ];
    
    $tiempo_preparacion = microtime(true) - $tiempo_inicio_preparacion;
    registrar_tiempo_ejecucion(
        'invocar_ia_para_contenido - Preparación prompt Módulo 6',
        $tiempo_preparacion,
        'Temática: ' . $tematica_nombre . ' | Tipo: ' . $payload['tipo_contenido']
    );

    // Medir tiempo de llamada a API mediante HTTP Request estandar de WP
    $tiempo_inicio_api = microtime(true);
    
    $response = wp_remote_post('https://api.openai.com/v1/chat/completions', array(
        'headers' => ['Authorization' => 'Bearer ' . $api_key, 'Content-Type' => 'application/json'],
        'body'    => json_encode($body),
        'timeout' => 3600 // 1 hora de timeout
    ));
    
    $tiempo_api = microtime(true) - $tiempo_inicio_api;
    registrar_tiempo_ejecucion(
        'invocar_ia_para_contenido - API OpenAI Módulo 6',
        $tiempo_api,
        'Temática: ' . $tematica_nombre
    );
    
    if (is_wp_error($response)) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            ticn_ia_log('Error al generar contenido modulo 6: ' . $response->get_error_message());
        }
        return new WP_Error('api_error', 'Error de conexión con OpenAI: ' . $response->get_error_message());
    }
    
    $raw = json_decode(wp_remote_retrieve_body($response), true);
    
    // Registrar consumo de tokens (Generador IA)
    if (isset($raw['usage']['total_tokens'])) {
        ticn_ia_log('Consumidos: ' . $raw['usage']['total_tokens']);
        if (!registrar_consumo_tokens($raw['usage']['total_tokens'], $payload['user_id'])) {
            return new WP_Error('token_limit', 'Se ha alcanzado el límite diario de tokens de OpenAI.');
        }
    }
    
    if (!isset($raw['choices'][0]['message']['content'])) {
        return new WP_Error('api_error', 'Respuesta inesperada de OpenAI.');
    }
    
    // Medir tiempo de limpieza y validación
    $tiempo_inicio_validacion = microtime(true);
    $texto_respuesta = $raw['choices'][0]['message']['content'];
    
    // Extraer del formato delimitado
    $content_json = array('titulo' => '', 'keyword_portada' => '', 'contenido_html' => '');
    
    if (preg_match('/\[TITULO\]([\s\S]*?)\[\/TITULO\]/i', $texto_respuesta, $m)) {
        $content_json['titulo'] = trim($m[1]);
    }
    if (preg_match('/\[PORTADA\]([\s\S]*?)\[\/PORTADA\]/i', $texto_respuesta, $m)) {
        $content_json['keyword_portada'] = trim($m[1]);
    }
    if (preg_match('/\[CONTENIDO\]([\s\S]*?)\[\/CONTENIDO\]/i', $texto_respuesta, $m)) {
        $content_json['contenido_html'] = trim($m[1]);
    }
    
    if (empty($content_json['titulo']) || empty($content_json['contenido_html'])) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            ticn_ia_log('Fallo al parsear estructura: ' . substr($texto_respuesta, 0, 500));
        }
        return new WP_Error('parsing_error', 'El modelo repondió, pero no cumplió con los delimitadores esperados de Título y Contenido.');
    }
    
    /**
     * Integración con Pexels
     * Remplazar placeholders de imágenes por urls reales.
     */
    if (preg_match_all('/PEXELS_BUSQUEDA_([a-zA-Z0-9_-]+)/', $content_json['contenido_html'], $matches)) {
        $pexels_api_key = get_field('pexels_api_key', 'option');
        if (!empty($pexels_api_key)) {
            foreach ($matches[1] as $index => $termino_busqueda) {
                $placeholder_completo = $matches[0][$index];
                $termino_limpio = str_replace('_', ' ', $termino_busqueda);
                
                $pexels_response = wp_remote_get("https://api.pexels.com/v1/search?query=" . urlencode($termino_limpio) . "&per_page=1&orientation=landscape", array(
                    'headers' => ['Authorization' => $pexels_api_key],
                    'timeout' => 15
                ));
                
                if (!is_wp_error($pexels_response)) {
                    $pex_data = json_decode(wp_remote_retrieve_body($pexels_response), true);
                    if (!empty($pex_data['photos'][0]['src']['large'])) {
                        $img_url_real = $pex_data['photos'][0]['src']['large'];
                        $content_json['contenido_html'] = str_replace($placeholder_completo, esc_url($img_url_real), $content_json['contenido_html']);
                    } else {
                        // Si pexels falla o no devuelve datos, quitamos el placeholder temporalmente de su URL o inyectamos una por defecto vacía para no romper el front
                         $content_json['contenido_html'] = str_replace($placeholder_completo, "https://via.placeholder.com/800x400.png?text=" . urlencode($termino_limpio), $content_json['contenido_html']);
                    }
                }
            }
        }
    }
    
    $tiempo_validacion = microtime(true) - $tiempo_inicio_validacion;
    registrar_tiempo_ejecucion(
        'invocar_ia_para_contenido - Limpieza e Integracion Pexels',
        $tiempo_validacion,
        'Longitud contenido: ' . strlen($content_json['contenido_html']) . ' caracteres'
    );
    
    return $content_json;
}

/**
 * Eliminar un contenido generado por IA (enviar post_id en la URL)
 * DELETE /custom/v1/eliminar-contenido-ia/{id}
 */
function custom_eliminar_contenido_ia_endpoint($request) {
    $post_id = intval($request['id']);
    
    $post = get_post($post_id);
    if (!$post) {
        return new WP_Error('not_found', 'El contenido no existe.', array('status' => 404));
    }
    
    // Verificar que fue generado por IA
    $generado_por_ia = get_post_meta($post_id, '_generado_por_ia', true);
    if (!$generado_por_ia) {
        return new WP_Error('forbidden', 'Este contenido no fue generado por IA.', array('status' => 403));
    }
    
    $result = ticn_ia_borrar_post($post_id, 'contenido_ia'); // [ticn-ia] a la papelera; antes borrado definitivo
    
    if (!$result) {
        return new WP_Error('delete_error', 'No se pudo eliminar el contenido.', array('status' => 500));
    }
    
    return array(
        'success' => true,
        'message' => 'Contenido eliminado correctamente.',
        'post_id' => $post_id,
    );
}

/**
 * Programar la publicación de un contenido generado por IA
 * POST /custom/v1/programar-contenido-ia/{id}
 * Body JSON: { "fecha": "2025-11-15", "hora": "13:00" }
 */
function custom_programar_contenido_ia_endpoint($request) {
    $post_id = intval($request['id']);
    $params  = $request->get_json_params();
    
    $post = get_post($post_id);
    if (!$post) {
        return new WP_Error('not_found', 'El contenido no existe.', array('status' => 404));
    }
    
    // [ticn-ia] Solo contenido generado por IA, con permiso de WordPress, y sin despublicar lo ya publicado.
    $permiso = ticn_ia_puede_publicar_contenido_ia($post);
    if (is_wp_error($permiso)) {
        return $permiso;
    }
    if ($post->post_status === 'publish') {
        return new WP_Error('already_published', 'El contenido ya está publicado; programarlo lo despublicaría.', array('status' => 409));
    }
    
    if (empty($params['fecha']) || empty($params['hora'])) {
        return new WP_Error('missing_params', 'Se requieren los campos "fecha" (YYYY-MM-DD) y "hora" (HH:MM).', array('status' => 400));
    }
    
    $fecha_hora_str = sanitize_text_field($params['fecha']) . ' ' . sanitize_text_field($params['hora']) . ':00';
    
    // Usar la zona horaria configurada en WordPress (no la del servidor PHP)
    $site_tz = wp_timezone();
    $datetime = DateTime::createFromFormat('Y-m-d H:i:s', $fecha_hora_str, $site_tz);
    
    if (!$datetime) {
        return new WP_Error('invalid_date', 'Formato de fecha/hora inválido. Use YYYY-MM-DD y HH:MM.', array('status' => 400));
    }
    
    // Validar que la fecha sea futura respecto a la hora del sitio
    $now = new DateTime('now', $site_tz);
    if ($datetime <= $now) {
        return new WP_Error('invalid_date', 'La fecha y hora de publicación debe ser en el futuro.', array('status' => 400));
    }
    
    // Calcular la hora UTC correcta para post_date_gmt
    $datetime_utc = clone $datetime;
    $datetime_utc->setTimezone(new DateTimeZone('UTC'));
    
    $post_date     = $datetime->format('Y-m-d H:i:s');     // hora local del sitio
    $post_date_gmt = $datetime_utc->format('Y-m-d H:i:s'); // hora UTC
    
    $result = wp_update_post(array(
        'ID'            => $post_id,
        'post_status'   => 'future',
        'post_date'     => $post_date,
        'post_date_gmt' => $post_date_gmt,
        'edit_date'     => true,
    ), true);
    
    if (is_wp_error($result)) {
        return new WP_Error('schedule_error', 'No se pudo programar el contenido: ' . $result->get_error_message(), array('status' => 500));
    }
    
    // Asegurarse de que el evento cron está programado (por si acaso)
    if (!wp_next_scheduled('publish_future_post', array($post_id))) {
        wp_schedule_single_event($datetime_utc->getTimestamp(), 'publish_future_post', array($post_id));
    }
    
    return array(
        'success'      => true,
        'message'      => 'Contenido programado para publicarse el ' . $post_date . '.',
        'post_id'      => $post_id,
        'programado'   => $post_date,
        'programado_utc' => $post_date_gmt,
        'url_editar'   => get_edit_post_link($post_id, 'raw'),
    );
}

/**
 * Publicar directamente un contenido generado por IA
 * POST /custom/v1/publicar-contenido-ia/{id}
 */
function custom_publicar_contenido_ia_endpoint($request) {
    $post_id = intval($request['id']);
    
    $post = get_post($post_id);
    if (!$post) {
        return new WP_Error('not_found', 'El contenido no existe.', array('status' => 404));
    }
    
    // [ticn-ia] Solo contenido generado por IA y con permiso de WordPress para publicarlo.
    $permiso = ticn_ia_puede_publicar_contenido_ia($post);
    if (is_wp_error($permiso)) {
        return $permiso;
    }
    
    if ($post->post_status === 'publish') {
        return array(
            'success'    => true,
            'message'    => 'El contenido ya estaba publicado.',
            'post_id'    => $post_id,
            'url'        => get_permalink($post_id),
            'url_editar' => get_edit_post_link($post_id, 'raw'),
        );
    }
    
    $result = wp_update_post(array(
        'ID'          => $post_id,
        'post_status' => 'publish',
    ), true);
    
    if (is_wp_error($result)) {
        return new WP_Error('publish_error', 'No se pudo publicar el contenido: ' . $result->get_error_message(), array('status' => 500));
    }
    
    return array(
        'success'    => true,
        'message'    => 'Contenido publicado correctamente.',
        'post_id'    => $post_id,
        'url'        => get_permalink($post_id),
        'url_editar' => get_edit_post_link($post_id, 'raw'),
    );
}


// ══════════════════════════════════════════════════════════════════════════════
// SISTEMA DE INACTIVIDAD AUTOMÁTICA
// - Cron diario: marca borradores sin modificar en 5 días como inactivos.
// - Cron diario: elimina definitivamente los inactivos por 10+ días.
// - Notificación por email a administradores y editores (una sola vez por post).
// ══════════════════════════════════════════════════════════════════════════════

// Limpiar el cron antiguo duplicado si aún está registrado
add_action('init', function() {
    $timestamp = wp_next_scheduled('ia_revisar_inactividad_diaria');
    if ($timestamp) {
        wp_unschedule_event($timestamp, 'ia_revisar_inactividad_diaria');
    }
});

/**
 * GET /custom/v1/listar-contenidos-inactivos
 */
function custom_listar_contenidos_inactivos_endpoint($request) {
    $page     = max(1, intval($request->get_param('page') ?? 1));
    $per_page = min(50, max(1, intval($request->get_param('per_page') ?? 20)));

    $query = new WP_Query(array(
        'post_type'      => array('post', 'page', 'articulos', 'recursos', 'guia', 'informe-o-estudio'),
        'post_status'    => 'draft',
        'posts_per_page' => $per_page,
        'paged'          => $page,
        'orderby'        => 'meta_value_num',
        'meta_key'       => '_ia_fecha_inactivacion',
        'order'          => 'ASC',
        'meta_query'     => array(
            array('key' => '_generado_por_ia', 'value' => '1'),
            array('key' => '_ia_estado',        'value' => 'inactivo'),
        ),
    ));

    $user_id = get_current_user_id();

    $ahora     = time(); // [ticn-ia] UTC; antes current_time('timestamp') (hora local)
    $diez_dias = ticn_ia_dias_borrado_inactivos() * DAY_IN_SECONDS; // configurable en ajustes
    $items     = array();

    foreach ($query->posts as $post) {
        $fecha_inactivacion = (int) get_post_meta($post->ID, '_ia_fecha_inactivacion', true);
        $dias_restantes     = max(0, (int) ceil(($fecha_inactivacion + $diez_dias - $ahora) / DAY_IN_SECONDS));
        $urgencia           = $dias_restantes <= 2 ? 'critico' : ($dias_restantes <= 5 ? 'advertencia' : 'normal');
        $terms              = wp_get_post_terms($post->ID, 'tecnologia', array('fields' => 'names'));
        $items[] = array(
            'id'                 => $post->ID,
            'titulo'             => $post->post_title,
            'tipo'               => get_post_meta($post->ID, '_ia_tipo_contenido', true),
            'tematica'           => !is_wp_error($terms) && !empty($terms) ? implode(', ', $terms) : '',
            'fecha_modificacion' => $post->post_modified,
            'fecha_inactivacion' => $fecha_inactivacion ? wp_date('Y-m-d H:i:s', $fecha_inactivacion) : null, // [ticn-ia] hora del sitio
            'dias_para_eliminar' => $dias_restantes,
            'urgencia'           => $urgencia,
            'url'        => ($post->post_status === 'draft')
                    ? preparar_enlace_autologin($user_id, $post->ID, 'preview')
                    : get_permalink($post->ID),
            'url_editar' => ($post->post_status === 'draft')
                    ? preparar_enlace_autologin($user_id, $post->ID, 'edit')
                    : get_edit_post_link($post->ID, 'raw'),
        );
    }

    return array(
        'success'   => true,
        'inactivos' => $items,
        'total'     => $query->found_posts,
        'pages'     => $query->max_num_pages,
        'page'      => $page,
    );
}

/**
 * POST /custom/v1/reactivar-contenido-ia/{id}
 */
function custom_reactivar_contenido_ia_endpoint($request) {
    $post_id = intval($request['id']);
    $post    = get_post($post_id);

    if (!$post) {
        return new WP_Error('not_found', 'El contenido no existe.', array('status' => 404));
    }
    if (get_post_meta($post_id, '_ia_estado', true) !== 'inactivo') {
        return new WP_Error('not_inactive', 'El contenido no está marcado como inactivo.', array('status' => 400));
    }

    update_post_meta($post_id, '_ia_estado', 'activo');
    delete_post_meta($post_id, '_ia_fecha_inactivacion');
    wp_update_post(array('ID' => $post_id, 'post_modified' => current_time('mysql')));

    return array(
        'success'    => true,
        'message'    => 'Contenido reactivado. El contador de ' . ticn_ia_dias_inactividad() . ' días se ha reiniciado.',
        'post_id'    => $post_id,
        'url_editar' => get_edit_post_link($post_id, 'raw'),
    );
}

/**
 * POST /custom/v1/ejecutar-proceso-inactividad
 * Dispara manualmente el proceso de inactividad: marca nuevos inactivos y elimina vencidos.
 */
function custom_ejecutar_proceso_inactividad_endpoint($request) {
    $inactivos_detectados = marcar_borradores_inactivos();
    $eliminados           = procesar_eliminacion_inactivos();

    return array(
        'success'              => true,
        'inactivos_detectados' => $inactivos_detectados,
        'eliminados'           => $eliminados,
        'message'              => "Proceso ejecutado. Nuevos inactivos: $inactivos_detectados. Eliminados: $eliminados.",
    );
}

/**
 * =========================================================================
 * CRON JOBS Y LÓGICA DE INACTIVIDAD (Módulo 7)
 * =========================================================================
 */

// La programación de 'cron_revisar_inactividad_diaria' la hace ticn_ia_cron_sync() según los ajustes.

add_action('cron_revisar_inactividad_diaria', 'ejecutar_procesos_inactividad_ia');

/**
 * Orquestador de procesos de inactividad
 */
function ejecutar_procesos_inactividad_ia() {
    if (ticn_ia_cron_disabled()) return; // Interruptor TICN_DISABLE_IA_CRON (wp-config)
    ticn_ia_log('[Inactividad IA] Iniciando proceso diario...');
    
    // 1. Marcar nuevos inactivos (5 días sin cambios)
    $inactivos_detectados = marcar_borradores_inactivos();
    
    // 2. Eliminar inactivos antiguos (10 días en estado inactivo)
    $eliminados = procesar_eliminacion_inactivos();
    
    ticn_ia_log("[Inactividad IA] Proceso finalizado. Detectados: $inactivos_detectados, Eliminados: $eliminados");
}

/**
 * Busca borradores generados por IA sin cambios en 5 días y los marca como inactivos
 */
function marcar_borradores_inactivos() {
    // [ticn-ia] Se compara en UTC (post_modified_gmt). Antes se mezclaba la hora local de post_modified con UTC.
    $cinco_dias_atras = gmdate('Y-m-d H:i:s', time() - ticn_ia_dias_inactividad() * DAY_IN_SECONDS); // configurable en ajustes
    
    $args = array(
        'post_type'      => array('post', 'page', 'articulos', 'recursos', 'guia', 'informe-o-estudio'),
        'post_status'    => 'draft',
        'posts_per_page' => -1,
        'date_query'     => array(
            array(
                'column' => 'post_modified_gmt',
                'before' => $cinco_dias_atras,
            ),
        ),
        'meta_query'     => array(
            array('key' => '_generado_por_ia', 'value' => '1'),
            array(
                'relation' => 'OR',
                array('key' => '_ia_estado', 'compare' => 'NOT EXISTS'),
                array('key' => '_ia_estado', 'value' => 'inactivo', 'compare' => '!='),
            ),
        ),
    );

    $query = new WP_Query($args);
    $contador = 0;
    $posts_para_notificar = array();

    if ($query->have_posts()) {
        foreach ($query->posts as $post) {
            if (ticn_ia_post_en_edicion($post->ID)) {
                continue; // [ticn-ia] alguien lo está editando ahora
            }
            update_post_meta($post->ID, '_ia_estado', 'inactivo');
            update_post_meta($post->ID, '_ia_fecha_inactivacion', time()); // [ticn-ia] UTC
            $posts_para_notificar[] = $post;
            $contador++;
        }
    }

    if (!empty($posts_para_notificar)) {
        notificar_inactividad_editorial($posts_para_notificar);
    }

    return $contador;
}

/**
 * Elimina permanentemente contenidos que llevan 10 días en estado inactivo
 */
function procesar_eliminacion_inactivos() {
    $diez_dias_atras = time() - ticn_ia_dias_borrado_inactivos() * DAY_IN_SECONDS; // configurable en ajustes (UTC)
    
    $args = array(
        'post_type'      => array('post', 'page', 'articulos', 'recursos', 'guia', 'informe-o-estudio'),
        'post_status'    => 'draft',
        'posts_per_page' => -1,
        'meta_query'     => array(
            array('key' => '_generado_por_ia', 'value' => '1'),
            array('key' => '_ia_estado', 'value' => 'inactivo'),
            array(
                'key'     => '_ia_fecha_inactivacion',
                'value'   => $diez_dias_atras,
                'compare' => '<=',
                'type'    => 'NUMERIC'
            ),
        ),
    );

    $query = new WP_Query($args);
    $contador = 0;

    if ($query->have_posts()) {
        foreach ($query->posts as $post) {
            // [ticn-ia] No borrar lo que alguien está editando ni lo que se ha tocado después de marcarlo.
            if (ticn_ia_post_en_edicion($post->ID)) {
                continue;
            }
            if (ticn_ia_modificado_tras_inactivar($post)) {
                update_post_meta($post->ID, '_ia_estado', 'activo');
                delete_post_meta($post->ID, '_ia_fecha_inactivacion');
                continue;
            }
            ticn_ia_log("[Inactividad IA] Eliminando post ID {$post->ID} por inactividad prolongada (>" . ticn_ia_dias_borrado_inactivos() . " días)");
            // [ticn-ia] A la papelera (recuperable). Para borrado definitivo: filtro ticn_ia_inactividad_borrado_definitivo.
            if (apply_filters('ticn_ia_inactividad_borrado_definitivo', false, $post)) {
                wp_delete_post($post->ID, true);
            } else {
                wp_trash_post($post->ID);
            }
            $contador++;
        }
    }

    return $contador;
}

/**
 * Envía notificación al equipo editorial sobre nuevos contenidos inactivos
 */
function notificar_inactividad_editorial($posts) {
    $dias_inactividad = ticn_ia_dias_inactividad();      // configurable en ajustes
    $dias_borrado     = ticn_ia_dias_borrado_inactivos(); // configurable en ajustes
    if (empty($posts)) return;

    $asunto = '⚠️ Alerta: Contenidos de IA marcados como Inactivos';
    
    $lista_html = '<ul>';
    foreach ($posts as $post) {
        $url_edit = get_edit_post_link($post->ID, 'raw');
        // [ticn-ia] Título y enlace escapados (el título lo genera la IA).
        $lista_html .= '<li><strong>' . esc_html($post->post_title) . '</strong> (ID: ' . (int) $post->ID . ') - <a href="' . esc_url($url_edit) . '">Revisar/Reactivar</a></li>';
    }
    $lista_html .= '</ul>';

    $template = "
    <div style='font-family: Arial, sans-serif; line-height: 1.6; color: #333; max-width: 600px; margin: 0 auto; border: 1px solid #ddd; padding: 20px;'>
        <h2 style='color: #d63638;'>Aviso de Inactividad de Contenidos</h2>
        <p>Los siguientes borradores generados por IA no han recibido modificaciones en los últimos {$dias_inactividad} días y han sido marcados como <strong>Inactivos</strong>:</p>
        $lista_html
        <p style='background: #fff8e5; padding: 10px; border-left: 4px solid #ffb900;'>
            <strong>Importante:</strong> Dispones de {$dias_borrado} días para reactivar estos contenidos antes de que el sistema los elimine permanentemente para mantener el espacio de trabajo limpio.
        </p>
        <p>Puedes gestionarlos desde el nuevo panel de inactividad en el administrador.</p>
        <hr style='border: 0; border-top: 1px solid #eee; margin: 20px 0;'>
        <p style='font-size: 12px; color: #999;'>Este es un mensaje automático del sistema de gestión IA de Ticnegocios.</p>
    </div>
    ";

    // Obtener correos de administradores y editores
    $usuarios = get_users(array('role__in' => array('administrator', 'editor')));
    
    foreach ($usuarios as $usuario) {
        enviar_correo($usuario->user_email, $asunto, $template);
    }
}
