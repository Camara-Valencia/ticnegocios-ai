<?php

defined( 'ABSPATH' ) || exit; // [ticn-ia] sin acceso directo

/**
 * MÓDULO 5: Recomendación Automática de Contenido Externo
 * Funciones de Base de Datos y Similitud del Coseno Vectorial para MySQL Nativo
 */

/**
 * Devuelve la API key de OpenAI: primero intenta ACF options, luego el valor hardcodeado.
 */
function mod5_openai_key() {
    return ticn_ia_openai_key();
}

/**
 * Traduce al español solo los títulos de un array de noticias externas.
 * Hace una sola llamada a OpenAI con todos los títulos en lote.
 *
 * @param array  $noticias  Array de noticias con clave 'titulo'.
 * @param string $api_key   API key de OpenAI.
 * @return array            Mismo array con 'titulo' traducido.
 */
function mod5_traducir_titulos($noticias, $api_key) {
    if (empty($noticias) || empty($api_key)) return $noticias;

    $titulos = array_map(function($n) { return $n['titulo']; }, $noticias);
    $lista   = implode("\n", array_map(function($i, $t) { return ($i + 1) . '. ' . $t; }, array_keys($titulos), $titulos));

    $prompt = "Traduce al español los siguientes títulos de noticias tecnológicas. Si ya están en español, devuélvelos igual. Responde SOLO con un JSON array de strings en el mismo orden, sin texto adicional. Ejemplo: [\"Título 1\",\"Título 2\"]\n\nTítulos:\n" . $lista;

    $response = wp_remote_post('https://api.openai.com/v1/chat/completions', array(
        'timeout' => 20,
        'headers' => array(
            'Authorization' => 'Bearer ' . $api_key,
            'Content-Type'  => 'application/json',
        ),
        'body' => json_encode(array(
            'model'       => ticn_ia_modelo_chat(),
            'messages'    => array(
                array('role' => 'user', 'content' => $prompt),
            ),
            'temperature' => 0.1,
        )),
    ));

    if (is_wp_error($response)) {
        ticn_ia_log('[Mod5 Traducción] Error OpenAI: ' . $response->get_error_message());
        return $noticias;
    }

    $body     = json_decode(wp_remote_retrieve_body($response), true);
    $contenido = trim($body['choices'][0]['message']['content'] ?? '');
    $contenido = preg_replace('/^```json\s*/i', '', $contenido);
    $contenido = preg_replace('/```$/', '', trim($contenido));
    $traducidos = json_decode($contenido, true);

    if (!is_array($traducidos) || count($traducidos) !== count($noticias)) {
        ticn_ia_log('[Mod5 Traducción] Respuesta inválida. Usando títulos originales.');
        return $noticias;
    }

    if (isset($body['usage'])) {
        registrar_consumo_tokens($body['usage']['total_tokens']);
    }

    foreach ($noticias as $i => &$n) {
        if (!empty($traducidos[$i])) $n['titulo'] = $traducidos[$i];
    }
    unset($n);

    ticn_ia_log('[Mod5 Traducción] ' . count($noticias) . ' títulos traducidos.');
    return $noticias;
}

/**
 * Función que crea la tabla `tic_embeddings` en la activación/inicialización del tema
 * Al correr en MySQL nativo, guardaremos el array del modelo de 3072 dimensiones 
 * (text-embedding-3-large) como JSON para poder hacer los cálculos en PHP, o bien, procesados
 * en campos separados si el límite de dimensiones fuera menor. Dada la naturaleza de 3072 dimensiones,
 * almacenaremos el json plano y haremos el parse para cálculos.
 */
function crear_tabla_embeddings_mysql() {
    global $wpdb;
    $table_name = $wpdb->prefix . 'tic_embeddings';
    $charset_collate = $wpdb->get_charset_collate();

    // Solo crear si no existe
    if ($wpdb->get_var("SHOW TABLES LIKE '$table_name'") != $table_name) {
        // En MySQL nativo no tenemos un tipo VECTOR(3072). 
        // Usamos LONGTEXT para guardar el JSON del array y calcular cosine similarity a nivel de PHP/SQL.
        $sql = "CREATE TABLE $table_name (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            post_id bigint(20) NOT NULL,
            embedding_vector LONGTEXT NOT NULL,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY post_id (post_id)
        ) $charset_collate;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);
    }
}
// [ticn-ia] Solo cuando cambia la versión de la tabla (antes: SHOW TABLES en cada petición).
add_action('init', function () {
    $version = '1';
    if (get_option('ticn_ia_embeddings_db_version') !== $version) {
        crear_tabla_embeddings_mysql();
        update_option('ticn_ia_embeddings_db_version', $version, false);
    }
}, 5);


/**
 * Función matemática auxiliar en PHP para calcular la Similitud del Coseno entre dos vectores
 * cosine_similarity = (A * B) / (||A|| * ||B||)
 */
function calcular_cosine_similarity_php($vectorA, $vectorB) {
    if (count($vectorA) !== count($vectorB)) {
        return 0; // Dimensiones incompatibles
    }
    
    $dot_product = 0;
    $normA = 0;
    $normB = 0;
    
    // Al ser vectores densos de text-embedding-3-large ya vienen normalizados (norm=1), 
    // pero calculamos todo por seguridad y precisión matemática en variaciones locales.
    foreach ($vectorA as $i => $valA) {
        $valB = $vectorB[$i];
        $dot_product += $valA * $valB;
        $normA += $valA * $valA;
        $normB += $valB * $valB;
    }
    
    if ($normA == 0 || $normB == 0) {
        return 0;
    }
    
    return $dot_product / (sqrt($normA) * sqrt($normB));
}

/**
 * Obtener los posts más similares a partir de un vector (Cosine Similarity en PHP + Array)
 * Almacena en transitorio el resultado para optimizar lecturas
 */
function obtener_recursos_recomendados_similares($post_id, $vector_query, $limit = 5) {
    global $wpdb;
    
    // Verificamos si tenemos los resultados en caché (TTL 24hs)
    $cache_key = 'tic_recomendados_' . $post_id;
    $cached = get_transient($cache_key);
    
    if ($cached !== false) {
        return $cached; // Obtenemos un array de post_ids (o recursos externos) recomendados
    }

    $table_name = $wpdb->prefix . 'tic_embeddings';
    
    // [ticn-ia] Antes se cargaban en memoria TODOS los vectores del último año (~60 KB por fila) de una vez.
    // Ahora se leen por lotes, se limita el número de candidatos (los más recientes) y solo se guarda el top.
    $lote        = 200;
    $max         = max($lote, (int) apply_filters('ticn_ia_mod5_max_candidatos', 3000));
    $top_n       = max(1, (int) $limit);
    $similarities = array();

    for ($offset = 0; $offset < $max; $offset += $lote) {
        $results = $wpdb->get_results($wpdb->prepare(
            "SELECT t.post_id, t.embedding_vector 
             FROM $table_name t
             INNER JOIN {$wpdb->posts} p ON t.post_id = p.ID 
             WHERE t.post_id != %d 
             AND p.post_status = 'publish' 
             AND p.post_date >= DATE_SUB(NOW(), INTERVAL 12 MONTH)
             ORDER BY p.post_date DESC
             LIMIT %d OFFSET %d",
            $post_id,
            $lote,
            $offset
        ));
        if (empty($results)) {
            break;
        }

        foreach ($results as $row) {
            $vector_bd = json_decode($row->embedding_vector, true);
            if (is_array($vector_bd)) {
                $similarities[] = array(
                    'post_id' => $row->post_id,
                    'score'   => calcular_cosine_similarity_php($vector_query, $vector_bd),
                );
            }
        }
        unset($results);

        // Quedarse solo con los mejores para no acumular memoria.
        usort($similarities, function($a, $b) {
            return $b['score'] <=> $a['score'];
        });
        $similarities = array_slice($similarities, 0, $top_n);
    }

    // Tomar los top $limit. Si hay menos de $limit por umbral, relajamos el filtro.
    $top_recomendados = array_slice($similarities, 0, $limit);

    $resultados_finales = array();
    foreach ($top_recomendados as $rec) {
        $resultados_finales[] = array(
            'post_id' => $rec['post_id'],
            'score'   => $rec['score'],
        );
    }

    // Guardamos en caché por 24h
    set_transient($cache_key, $resultados_finales, 24 * HOUR_IN_SECONDS);

    return $resultados_finales;
}

/**
 * Llamada a la API de OpenAI para obtener el Embedding del texto 
 */
function generar_vector_embedding_openai($texto) {
    $api_key = mod5_openai_key();

    if (empty($api_key)) {
        ticn_ia_log('[Embeddings] Error: API Key de OpenAI no configurada en los ajustes.');
        return false;
    }
    
    // Limpiamos el texto al máximo para ahorrar tokens (quitar HTML, dobles espacios)
    $texto_limpio = wp_strip_all_tags($texto);
    $texto_limpio = preg_replace('/\s+/', ' ', $texto_limpio);
    $texto_limpio = mb_substr(trim($texto_limpio), 0, 8000); // Límite de seguridad
    
    if(empty($texto_limpio)) return false;

    $data_to_send = array(
        'model' => 'text-embedding-3-large',
        'input' => $texto_limpio
    );

    // wp_remote_post (antes cURL directo) para que pase por el control del límite de tokens
    // del plugin (filtro pre_http_request en includes/settings.php).
    $response = wp_remote_post('https://api.openai.com/v1/embeddings', array(
        'headers' => array(
            'Content-Type'  => 'application/json',
            'Authorization' => 'Bearer ' . $api_key,
        ),
        'body'    => wp_json_encode($data_to_send),
        'timeout' => 30,
    ));

    if (is_wp_error($response)) {
        ticn_ia_log('[Embeddings] Error: ' . $response->get_error_message());
        return false;
    }

    if ((int) wp_remote_retrieve_response_code($response) === 200) {
        $json = json_decode(wp_remote_retrieve_body($response), true);
        if (!empty($json['usage']['total_tokens']) && function_exists('registrar_consumo_tokens')) {
            registrar_consumo_tokens($json['usage']['total_tokens']); // Antes no contaba en el límite.
        }
        if (isset($json['data'][0]['embedding'])) {
            return $json['data'][0]['embedding']; // Array de floats
        }
    }

    return false;
}

/**
 * Hook de guardado del post: generar su vector de embedding en background.
 * Aplicado a 'articulos' u otros CPT necesarios.
 */
function guardar_embedding_al_publicar($post_id, $post, $update) {
    if (wp_is_post_autosave($post_id) || wp_is_post_revision($post_id)) {
        return;
    }

    // Ajustes → TIC Negocios IA → "IA al publicar": interruptor y tipos de contenido.
    // Por defecto 'post' y 'tendencia' (los que van como 'internos' en el campo ACF post_interno).
    if (!ticn_ia_setting('publicar.embeddings', false)) {
        return; // Embeddings al publicar desactivados en ajustes.
    }
    $allowed_cpts = ticn_ia_publicar_tipos();
    if (!in_array($post->post_type, $allowed_cpts, true)) {
        ticn_ia_log('[Mod5] Post ID ' . $post_id . ' ignorado: tipo "' . $post->post_type . '" no está en allowed_cpts.');
        return;
    }

    if ($post->post_status !== 'publish') {
        ticn_ia_log('[Mod5] Post ID ' . $post_id . ' ignorado: estado "' . $post->post_status . '" (se requiere publish).');
        return;
    }
    ticn_ia_log('[Mod5] Procesando post ID ' . $post_id . ' tipo "' . $post->post_type . '"...');
    
    // Verificamos si realmente la data cambió o hace falta generarlo:
    // Podríamos usar metadatos para checkear el hash del contenido, pero por ahora lo hacemos síncrono.
    // Lo ideal en volumen grande es que esto dispare también un ActionScheduler.
    
    $texto_a_vectorizar = $post->post_title . ". " . $post->post_content;
    
    $vector = generar_vector_embedding_openai($texto_a_vectorizar);

    if (!$vector || !is_array($vector)) {
        ticn_ia_log('[Mod5] Error: no se obtuvo embedding de OpenAI para post ID ' . $post_id . '. Verifica la API key y la respuesta de OpenAI.');
        return;
    }

    if ($vector && is_array($vector)) {
        global $wpdb;
        $table_name = $wpdb->prefix . 'tic_embeddings';
        $json_vector = json_encode($vector);
        
        // Comprobar si ya existe 
        $exists = $wpdb->get_var($wpdb->prepare("SELECT id FROM $table_name WHERE post_id = %d", $post_id));
        
        if ($exists) {
            $wpdb->update(
                $table_name,
                array('embedding_vector' => $json_vector, 'updated_at' => current_time('mysql')),
                array('id' => $exists),
                array('%s', '%s'),
                array('%d')
            );
        } else {
             $wpdb->insert(
                $table_name,
                array('post_id' => $post_id, 'embedding_vector' => $json_vector),
                array('%d', '%s')
            );
        }
        
        // Limpiamos caché de recomendados de este post
        delete_transient('tic_recomendados_' . $post_id);

        ticn_ia_log('[Mod5] Embedding guardado para post ID ' . $post_id . '. Programando tarea async de relacionados...');

        // Ajustes: rellenado automático de relacionados (traducción IA + RSS) desactivado.
        if (!ticn_ia_publicar_relacionados_activo()) {
            ticn_ia_log('[Mod5] Relacionados automáticos desactivados en ajustes. Post ID ' . $post_id . '.');
            return;
        }

        // Si el post ya tiene relacionados guardados, no volver a generarlos.
        // Esto evita sobrescribir datos editados manualmente o generados anteriormente.
        $ya_tiene_relacionados = get_field('field_69c6c5a542d1c', $post_id);
        if (!empty($ya_tiene_relacionados)) {
            ticn_ia_log('[Mod5] Post ID ' . $post_id . ' ya tiene relacionados (' . count($ya_tiene_relacionados) . '). Omitiendo tarea async.');
            return;
        }

        // Programar la tarea de llenado de relacionados en background.
        // Así el save_post termina en ~2s (solo el embedding) y el usuario no espera.
        // La tarea corre en el siguiente ciclo de WP-Cron (próxima carga de página).
        // Si ya había una tarea pendiente para este post, la eliminamos para no duplicar.
        wp_clear_scheduled_hook('mod5_llenar_relacionados', array($post_id));
        wp_schedule_single_event(time(), 'mod5_llenar_relacionados', array($post_id));
    }
}
// Prioridad 20: debe correr DESPUÉS de que ACF guarde sus campos (prioridad 10)
// De lo contrario, ACF sobreescribe el campo 'relacionados' con el valor vacío del formulario.
add_action('save_post', 'guardar_embedding_al_publicar', 20, 3);

/**
 * Endpoint para generar embeddings en batch de posts existentes.
 * POST /custom/v1/generar-embeddings-batch
 * Params: post_type (string), limit (int, default 20), offset (int, default 0)
 */
add_action('rest_api_init', function() {
    register_rest_route('custom/v1', '/generar-embeddings-batch', array(
        'methods'             => 'POST',
        'callback'            => 'mod5_generar_embeddings_batch',
        'permission_callback' => function($request) { return validar_jwt_auth($request); },
    ));
});

function mod5_generar_embeddings_batch($request) {
    global $wpdb;
    $table   = $wpdb->prefix . 'tic_embeddings';
    $allowed_batch = array('post', 'tendencia');
    $type = sanitize_text_field($request->get_param('post_type') ?: 'post');
    if (!in_array($type, $allowed_batch)) {
        return new WP_Error('invalid_type', 'Tipo no permitido: ' . $type . '. Permitidos: ' . implode(', ', $allowed_batch), array('status' => 400));
    }
    $limit   = min(50, max(1, intval($request->get_param('limit') ?: 20)));
    $offset  = max(0, intval($request->get_param('offset') ?: 0));

    $posts = get_posts(array(
        'post_type'      => $type,
        'post_status'    => 'publish',
        'posts_per_page' => $limit,
        'offset'         => $offset,
        'orderby'        => 'ID',
        'order'          => 'ASC',
    ));

    $procesados = 0;
    $errores    = 0;

    foreach ($posts as $post) {
        $texto  = $post->post_title . '. ' . $post->post_content;
        $vector = generar_vector_embedding_openai($texto);

        if (!$vector || !is_array($vector)) {
            $errores++;
            ticn_ia_log('[Mod5 Batch] Error embedding post ID ' . $post->ID);
            continue;
        }

        $json_vector = json_encode($vector);
        $exists = $wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE post_id = %d", $post->ID));

        if ($exists) {
            $wpdb->update($table,
                array('embedding_vector' => $json_vector, 'updated_at' => current_time('mysql')),
                array('id' => $exists),
                array('%s', '%s'), array('%d')
            );
        } else {
            $wpdb->insert($table,
                array('post_id' => $post->ID, 'embedding_vector' => $json_vector),
                array('%d', '%s')
            );
        }

        delete_transient('tic_recomendados_' . $post->ID);
        $procesados++;
    }

    return array(
        'success'    => true,
        'procesados' => $procesados,
        'errores'    => $errores,
        'offset'     => $offset + $procesados,
    );
}

// ============================================================================
// TAREA ASÍNCRONA: llenar el campo ACF 'relacionados' en background
// Se programa desde save_post para no bloquear la publicación del post.
// ============================================================================
add_action('mod5_llenar_relacionados', 'mod5_llenar_relacionados_callback');

function mod5_llenar_relacionados_callback($post_id) {
    // Si se desactivó en ajustes después de programarse, no ejecutar (evita llamadas a OpenAI en cola).
    if (!ticn_ia_publicar_relacionados_activo()) {
        ticn_ia_log('[Mod5 Async] Relacionados automáticos desactivados en ajustes. Post ID ' . $post_id . ' omitido.');
        return;
    }

    $post = get_post($post_id);
    if (!$post || $post->post_status !== 'publish') {
        ticn_ia_log('[Mod5 Async] Post ID ' . $post_id . ' no encontrado o no publicado. Abortando.');
        return;
    }

    // Doble verificación: si entre la programación y la ejecución alguien ya llenó el campo, abortar.
    $ya_tiene = get_field('field_69c6c5a542d1c', $post_id);
    if (!empty($ya_tiene)) {
        ticn_ia_log('[Mod5 Async] Post ID ' . $post_id . ' ya tiene relacionados al ejecutar. Abortando.');
        return;
    }

    // Recuperar el embedding guardado en DB (ya calculado en save_post)
    global $wpdb;
    $table = $wpdb->prefix . 'tic_embeddings';
    $vector_json = $wpdb->get_var(
        $wpdb->prepare("SELECT embedding_vector FROM $table WHERE post_id = %d", $post_id)
    );

    if (!$vector_json) {
        ticn_ia_log('[Mod5 Async] No hay embedding para post ID ' . $post_id . '. Abortando.');
        return;
    }

    $vector = json_decode($vector_json, true);
    if (!is_array($vector)) {
        ticn_ia_log('[Mod5 Async] Embedding inválido para post ID ' . $post_id . '. Abortando.');
        return;
    }

    // --- POOL INTERNOS: posts similares vía embeddings (solo 'post' y 'tendencia') ---
    $candidatos   = obtener_recursos_recomendados_similares($post_id, $vector, 10);
    $pool_internos = array();
    foreach ($candidatos as $rec) {
        $rec_post = get_post($rec['post_id']);
        if (!$rec_post || !in_array($rec_post->post_type, array('post', 'tendencia'))) continue;
        $pool_internos[] = array(
            'interno_o_externo' => 'interno',
            'post_interno'      => $rec['post_id'],
        );
    }

    // --- POOL EXTERNOS: noticias RSS + imagen de Pexels/Unsplash ---
    $terminos      = wp_get_post_terms($post_id, 'tecnologia', array('fields' => 'names'));
    $tematica_slug = (!is_wp_error($terminos) && !empty($terminos))
        ? implode(',', $terminos)
        : sanitize_title($post->post_title);

    $api_key = mod5_openai_key();

    // Sin api_key: evitamos el filtrado/traducción interno de obtener_noticias_externas
    // (lento y consume tokens innecesarios). La traducción la hacemos nosotros más abajo.
    $noticias = obtener_noticias_externas(array(
        'tematica'     => $tematica_slug,
        'limite'       => 5,
        'nivel_fuente' => array(1, 2, 3, 4, 5),
        'cache_tiempo' => 6 * HOUR_IN_SECONDS,
    ));

    // Traducir solo el título al español en una sola llamada
    if (!empty($noticias)) {
        $noticias = mod5_traducir_titulos($noticias, $api_key);
    }

    $pool_externos = array();
    foreach ($noticias as $noticia) {
        if (empty($noticia['url'])) continue;

        // 1. Usar imagen del RSS si viene en el feed
        $imagen_url = !empty($noticia['imagen_url']) ? $noticia['imagen_url'] : '';

        // 2. Si no hay imagen en el RSS, buscar en Pexels/Unsplash por título
        if (empty($imagen_url)) {
            $imagen_url = buscar_imagen_en_web($noticia['titulo']);
        }

        // 3. Sideload: descarga la imagen y la registra como attachment de WP
        //    para que el campo ACF tipo 'image' reciba un attachment ID válido.
        $imagen_id = 0;
        if (!empty($imagen_url)) {
            $imagen_info = descargar_y_añadir_imagen_wordpress($imagen_url, $noticia['titulo']);
            if ($imagen_info && !empty($imagen_info['attachment_id'])) {
                $imagen_id = $imagen_info['attachment_id'];
            }
        }

        // Formatear fecha de publicación al estilo del tema: "d de F de Y"
        $fecha_formateada = '';
        if (!empty($noticia['fecha_publicacion'])) {
            $ts = strtotime($noticia['fecha_publicacion']);
            if ($ts) {
                $fecha_formateada = date_i18n('d \d\e F \d\e Y', $ts);
            }
        }

        $pool_externos[] = array(
            'interno_o_externo' => 'externo',
            'post_externo'      => array(
                'titulo'            => esc_html($noticia['titulo']),
                'texto'             => esc_html($noticia['descripcion']),
                'categoria'         => esc_html($noticia['fuente_nombre'] ?? ''),
                'fecha_publicacion' => esc_html($fecha_formateada),
                'imagen'            => $imagen_id,
                'enlace'            => esc_url($noticia['url']),
            ),
        );
    }

    ticn_ia_log('[Mod5 Async] Pools para post ID ' . $post_id . ': '
        . count($pool_internos) . ' internos, ' . count($pool_externos) . ' externos');

    // --- LISTA FINAL: mínimo 5, reparto base 3 internos + 2 externos ---
    $min_internos = min(3, count($pool_internos));
    $min_externos = min(2, count($pool_externos));

    $acf_relacionados = array_merge(
        array_slice($pool_internos, 0, $min_internos),
        array_slice($pool_externos, 0, $min_externos)
    );

    $faltan = 5 - count($acf_relacionados);
    if ($faltan > 0) {
        $relleno = array_merge(
            array_slice($pool_internos, $min_internos),
            array_slice($pool_externos, $min_externos)
        );
        $acf_relacionados = array_merge($acf_relacionados, array_slice($relleno, 0, $faltan));
    }

    if (empty($acf_relacionados)) {
        ticn_ia_log('[Mod5 Async] Sin relacionados para post ID ' . $post_id . '. No se actualiza el campo.');
        return;
    }

    $resultado = update_field('field_69c6c5a542d1c', $acf_relacionados, $post_id);
    ticn_ia_log('[Mod5 Async] update_field relacionados post ID ' . $post_id . ': '
        . ($resultado ? 'OK (' . count($acf_relacionados) . ' items)' : 'FALLÓ'));
}
