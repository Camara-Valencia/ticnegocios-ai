<?php

defined( 'ABSPATH' ) || exit; // [ticn-ia] sin acceso directo
/**
 * MÓDULO 3 — Análisis Predictivo de Tendencias
 * Detecta oportunidades editoriales a partir de señales externas (Google Trends,
 * RSS) y datos internos (posts activos, huecos de taxonomía), y genera paquetes
 * editoriales listos para revisión y aprobación.
 */

// ─────────────────────────────────────────────────────────────────────────────
// 1. REGISTRO CPT 'propuesta-tendencia'
// ─────────────────────────────────────────────────────────────────────────────
add_action('init', function () {
    register_post_type('propuesta-tendencia', array(
        'label'               => 'Propuestas de Tendencia',
        'public'              => false,
        'show_ui'             => true,
        'show_in_menu'        => false,
        'show_in_rest'        => false,
        'capability_type'     => 'post',
        'supports'            => array('title', 'custom-fields'),
        'rewrite'             => false,
    ));
});

// Cuando WordPress publica automáticamente un post programado, actualizar estado de su propuesta
add_action('transition_post_status', function ($new_status, $old_status, $post) {
    if ($old_status !== 'future' || $new_status !== 'publish') return;
    $propuesta_id = (int) get_post_meta($post->ID, '_mod3_propuesta_id', true);
    if (!$propuesta_id) return;

    $jobs_raw = get_post_meta($propuesta_id, '_mod3_jobs_contenido', true);
    $job_ids  = $jobs_raw ? json_decode($jobs_raw, true) : array();
    if (empty($job_ids) || !class_exists('BackgroundJobQueue')) return;

    foreach ($job_ids as $jid) {
        $job = BackgroundJobQueue::get_job((int) $jid);
        if (!$job) continue;
        $result = $job['result'] ?? array();
        $pid = (int) ($result['post_id'] ?? ($result['landing_id'] ?? 0));
        if (!$pid || $pid === $post->ID) continue;
        $p = get_post($pid);
        if ($p && $p->post_status !== 'publish') return; // Aún hay posts sin publicar
    }

    mod3_actualizar_estado_propuesta($propuesta_id, 'publicado', 0);
    ticn_ia_log('[Mod3] Propuesta #' . $propuesta_id . ' actualizada a "publicado" tras publicación automática.');
}, 10, 3);

// ─────────────────────────────────────────────────────────────────────────────
// 2. CONFIGURACIÓN POR DEFECTO
// ─────────────────────────────────────────────────────────────────────────────
function mod3_config_defaults(): array {
    return array(
        'w1_volumen'                  => 0.30,
        'w2_tendencia'                => 0.25,
        'w3_competencia'              => 0.20,
        'w4_relevancia'               => 0.25,
        'analisis_automatico'         => false,
        'limite_propuestas_pendientes' => 20,
        'google_trends_geo'           => 'ES',
        'google_trends_categoria'     => '5',
        'max_noticias_externas'       => 30,
        'prompt_sistema_mod3'         => '',
    );
}

function mod3_get_config(): array {
    $saved    = get_option('mod3_config', array());
    $defaults = mod3_config_defaults();
    return array_merge($defaults, is_array($saved) ? $saved : array());
}

// ─────────────────────────────────────────────────────────────────────────────
// 3. RECOLECCIÓN DE SEÑALES
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Obtiene tendencias diarias de Google Trends vía RSS (ES, tecnología).
 */
function mod3_obtener_google_trends(string $geo = 'ES', int $limite = 20): array {
    $cache_key = 'mod3_trends_' . md5($geo);
    $cached    = get_transient($cache_key);
    if ($cached !== false) return $cached;

    $url      = 'https://trends.google.com/trends/trendingsearches/daily/rss?geo=' . urlencode($geo);
    $response = wp_remote_get($url, array('timeout' => 15, 'sslverify' => false));

    if (is_wp_error($response)) {
        ticn_ia_log('[Mod3] Error Google Trends RSS: ' . $response->get_error_message());
        return array();
    }

    $body = wp_remote_retrieve_body($response);
    if (empty($body)) return array();

    // Suprimir warnings de namespace desconocido
    libxml_use_internal_errors(true);
    $xml = simplexml_load_string($body);
    libxml_clear_errors();

    if (!$xml) return array();

    $items  = array();
    $ns_ht  = 'https://trends.google.com/trends/trendingsearches/daily';
    $ns_ht2 = 'http://www.google.com/trends/trendingsearches';

    $channel_items = $xml->channel->item ?? array();
    $count         = 0;

    foreach ($channel_items as $item) {
        if ($count >= $limite) break;

        $titulo = (string) $item->title;
        if (empty($titulo)) continue;

        // Intentar obtener tráfico aproximado de los namespaces ht:
        $trafico = 0;
        foreach (array($ns_ht, $ns_ht2) as $ns) {
            try {
                $ht      = $item->children($ns);
                $aprox   = (string) ($ht->approx_traffic ?? '');
                $aprox   = preg_replace('/[^0-9]/', '', $aprox);
                if ($aprox) { $trafico = (int) $aprox; break; }
            } catch (\Exception $e) { /* namespace no disponible */ }
        }

        $items[] = array(
            'titulo'   => $titulo,
            'url'      => (string) $item->link,
            'fecha'    => (string) $item->pubDate,
            'trafico'  => $trafico,
        );
        $count++;
    }

    set_transient($cache_key, $items, 6 * HOUR_IN_SECONDS);
    ticn_ia_log('[Mod3] Google Trends: ' . count($items) . ' tendencias obtenidas.');
    return $items;
}

/**
 * Obtiene posts activos del portal e identifica huecos en la taxonomía 'tecnologia'.
 */
function mod3_obtener_datos_internos_wp(int $limite_posts = 50, int $min_posts_hueco = 3): array {
    // Posts más recientes publicados
    $posts_query = new WP_Query(array(
        'post_type'      => 'post',
        'post_status'    => 'publish',
        'posts_per_page' => $limite_posts,
        'orderby'        => 'date',
        'order'          => 'DESC',
        'fields'         => 'all',
    ));

    $posts_activos = array();
    foreach ($posts_query->posts as $p) {
        $terminos = wp_get_post_terms($p->ID, 'tecnologia', array('fields' => 'names'));
        $posts_activos[] = array(
            'id'         => $p->ID,
            'titulo'     => $p->post_title,
            'fecha'      => $p->post_date,
            'tecnologia' => is_array($terminos) ? $terminos : array(),
        );
    }

    // Huecos de taxonomía: términos con pocos posts publicados
    $terminos = get_terms(array(
        'taxonomy'   => 'tecnologia',
        'hide_empty' => false,
    ));

    $huecos = array();
    if (!is_wp_error($terminos)) {
        foreach ($terminos as $term) {
            $count_pub = get_posts(array(
                'post_type'      => 'post',
                'post_status'    => 'publish',
                'posts_per_page' => -1,
                'fields'         => 'ids',
                'tax_query'      => array(array(
                    'taxonomy' => 'tecnologia',
                    'field'    => 'term_id',
                    'terms'    => $term->term_id,
                )),
            ));
            $n = count($count_pub);
            if ($n < $min_posts_hueco) {
                $huecos[] = array(
                    'term_id' => $term->term_id,
                    'name'    => $term->name,
                    'count'   => $n,
                );
            }
        }
    }

    return array(
        'posts_activos'    => $posts_activos,
        'huecos_taxonomia' => $huecos,
    );
}

/**
 * Agrega señales de las 3 fuentes en un array unificado.
 */
function mod3_recolectar_senales(array $config, string $api_key): array {
    $geo   = $config['google_trends_geo']    ?? 'ES';
    $limite_rss = $config['max_noticias_externas'] ?? 30;

    $trends   = mod3_obtener_google_trends($geo, 20);
    $noticias = function_exists('obtener_noticias_externas')
        ? obtener_noticias_externas(array('limite' => $limite_rss, 'api_key' => ''))
        : array();
    $internos = mod3_obtener_datos_internos_wp();

    return array(
        'trends'   => $trends,
        'noticias' => $noticias,
        'internos' => $internos,
    );
}

// ─────────────────────────────────────────────────────────────────────────────
// 4. SCORING PONDERADO
// ─────────────────────────────────────────────────────────────────────────────
function mod3_calcular_score(float $vol, float $ten, float $com, float $rel, array $pesos): float {
    $w1 = (float) ($pesos['w1_volumen']     ?? 0.30);
    $w2 = (float) ($pesos['w2_tendencia']   ?? 0.25);
    $w3 = (float) ($pesos['w3_competencia'] ?? 0.20);
    $w4 = (float) ($pesos['w4_relevancia']  ?? 0.25);

    return round(($vol * $w1) + ($ten * $w2) + ($com * $w3) + ($rel * $w4), 1);
}

// ─────────────────────────────────────────────────────────────────────────────
// 5. ANÁLISIS CON IA
// ─────────────────────────────────────────────────────────────────────────────
function mod3_analizar_con_ia(array $senales, array $config, string $api_key) {
    if (empty($api_key)) {
        return new WP_Error('no_api_key', 'API key de OpenAI no configurada.');
    }

    // --- Construir contexto resumido de señales ---
    $trends_txt = '';
    foreach (array_slice($senales['trends'], 0, 15) as $t) {
        $trafico    = $t['trafico'] ? ' (~' . number_format($t['trafico']) . ' búsquedas)' : '';
        $trends_txt .= '- ' . $t['titulo'] . $trafico . "\n";
    }

    $noticias_txt = '';
    foreach (array_slice($senales['noticias'], 0, 20) as $n) {
        $noticias_txt .= '- ' . ($n['titulo'] ?? '') . "\n";
    }

    $huecos_txt = '';
    foreach (array_slice($senales['internos']['huecos_taxonomia'], 0, 15) as $h) {
        $huecos_txt .= '- ' . $h['name'] . ' (solo ' . $h['count'] . ' posts)\n';
    }

    $ultimos_txt = '';
    foreach (array_slice($senales['internos']['posts_activos'], 0, 10) as $p) {
        $tec        = implode(', ', $p['tecnologia']);
        $ultimos_txt .= '- "' . $p['titulo'] . '"' . ($tec ? " [$tec]" : '') . "\n";
    }

    // --- System prompt: prioridad ACF prompt_modulo_3 → config → fallback ---
    $system_custom = trim(get_field('prompt_modulo_3', 'option') ?: ($config['prompt_sistema_mod3'] ?? ''));
    $system_prompt = $system_custom ?: <<<PROMPT
Eres un analista editorial especializado en tendencias TIC para PYMEs españolas.
Tu tarea es identificar oportunidades de contenido a partir de señales de mercado.
Debes devolver ÚNICAMENTE un JSON array válido, sin texto adicional, sin markdown.
Cada elemento representa una oportunidad editorial distinta con puntuaciones normalizadas
(0-100) para volumen, tendencia, competencia (100 = sin competencia) y relevancia PYME.
PROMPT;

    // --- User prompt ---
    $user_prompt = <<<PROMPT
Analiza estas señales de mercado TIC para España y propón hasta 8 oportunidades editoriales:

## TENDENCIAS GOOGLE (España, hoy)
{$trends_txt}

## NOTICIAS MEDIOS ESPECIALIZADOS (recientes)
{$noticias_txt}

## HUECOS DE CONTENIDO EN EL PORTAL
Temas con cobertura insuficiente (<3 artículos publicados):
{$huecos_txt}

## ÚLTIMAS PUBLICACIONES DEL PORTAL
{$ultimos_txt}

Para cada oportunidad devuelve un objeto con esta estructura EXACTA:
{
  "keyword": "frase corta de 2-5 palabras que resume la oportunidad",
  "cluster": "nombre del cluster semántico más amplio",
  "explicacion": "2 frases explicando por qué es una oportunidad para PYMEs",
  "tematica_sugerida": "nombre del término de taxonomía TIC más apropiado",
  "score_volumen": <número 0-100>,
  "score_tendencia": <número 0-100>,
  "score_competencia": <número 0-100, donde 100 = muy poca competencia>,
  "score_relevancia": <número 0-100>,
  "articulos": [
    {
      "tipo_contenido": "Artículo",
      "titulo_sugerido": "...",
      "descripcion_corta": "1-2 frases que resumen el contenido y valor del artículo para el lector",
      "palabras_clave": "keyword1, keyword2, keyword3",
      "nivel_profundidad": "Básico|Intermedio|Avanzado",
      "tono_editorial": "Divulgativo|Práctico|Técnico"
    },
    {
      "tipo_contenido": "Artículo",
      "titulo_sugerido": "...",
      "descripcion_corta": "...",
      "palabras_clave": "...",
      "nivel_profundidad": "...",
      "tono_editorial": "..."
    }
  ],
  "guia": {
    "tipo_contenido": "Guía",
    "titulo_sugerido": "Guía práctica de ...",
    "descripcion_corta": "1-2 frases que resumen el contenido y valor de la guía para el lector",
    "palabras_clave": "...",
    "nivel_profundidad": "Intermedio|Avanzado",
    "tono_editorial": "Técnico-práctico"
  },
  "landing": {
    "tipo_contenido": "Landing",
    "titulo_sugerido": "...",
    "descripcion_corta": "1-2 frases con el mensaje principal de la landing page",
    "palabras_clave": "...",
    "nivel_profundidad": "Comercial",
    "tono_editorial": "Persuasivo"
  }
}

Devuelve un JSON array con entre 4 y 8 oportunidades, ordenadas de mayor a menor oportunidad.
PROMPT;

    $body = json_encode(array(
        'model'       => ticn_ia_modelo_chat(),
        'temperature' => 0.4,
        'messages'    => array(
            array('role' => 'system', 'content' => $system_prompt),
            array('role' => 'user',   'content' => $user_prompt),
        ),
    ));

    $response = wp_remote_post('https://api.openai.com/v1/chat/completions', array(
        'timeout' => 90,
        'headers' => array(
            'Authorization' => 'Bearer ' . $api_key,
            'Content-Type'  => 'application/json',
        ),
        'body' => $body,
    ));

    if (is_wp_error($response)) {
        ticn_ia_log('[Mod3] Error OpenAI: ' . $response->get_error_message());
        return $response;
    }

    $raw = json_decode(wp_remote_retrieve_body($response), true);

    if (!empty($raw['usage']['total_tokens']) && function_exists('registrar_consumo_tokens')) {
        registrar_consumo_tokens($raw['usage']['total_tokens']);
    }

    $content = trim($raw['choices'][0]['message']['content'] ?? '');

    // Limpiar posibles bloques markdown ```json ... ```
    $content = preg_replace('/^```(?:json)?\s*/i', '', $content);
    $content = preg_replace('/\s*```$/', '', $content);

    $propuestas = json_decode($content, true);

    if (!is_array($propuestas) || empty($propuestas)) {
        ticn_ia_log('[Mod3] Respuesta IA no es JSON array válido: ' . substr($content, 0, 300));
        return new WP_Error('ia_parse_error', 'La IA no devolvió un array JSON válido.');
    }

    ticn_ia_log('[Mod3] IA devolvió ' . count($propuestas) . ' propuestas.');
    return $propuestas;
}

// ─────────────────────────────────────────────────────────────────────────────
// 6. PERSISTENCIA DE PROPUESTAS
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Crea un post 'propuesta-tendencia' con todos sus meta.
 * Evita duplicar si ya existe una propuesta pendiente/aprobada con la misma keyword.
 */
function mod3_guardar_propuesta(array $propuesta, int $user_id, int $job_id = 0): int {
    $keyword = sanitize_text_field($propuesta['keyword'] ?? '');
    if (empty($keyword)) return 0;

    // Desduplicación por keyword en estados activos
    $existe = get_posts(array(
        'post_type'      => 'propuesta-tendencia',
        'post_status'    => 'publish',
        'posts_per_page' => 1,
        'fields'         => 'ids',
        'meta_query'     => array(
            array('key' => '_mod3_keyword', 'value' => $keyword, 'compare' => '='),
            array(
                'key'     => '_mod3_estado',
                'value'   => array('pendiente', 'aprobada', 'generando'),
                'compare' => 'IN',
            ),
        ),
    ));
    if (!empty($existe)) {
        ticn_ia_log('[Mod3] Propuesta duplicada omitida: "' . $keyword . '"');
        return (int) $existe[0];
    }

    // Resolver term_id de la tematica sugerida
    $tematica_nombre = sanitize_text_field($propuesta['tematica_sugerida'] ?? '');
    $tematica_term   = 0;
    if ($tematica_nombre) {
        $term = get_term_by('name', $tematica_nombre, 'tecnologia');
        if ($term) {
            $tematica_term = (int) $term->term_id;
        } else {
            // Crear el término si no existe
            $new_term = wp_insert_term($tematica_nombre, 'tecnologia');
            if (!is_wp_error($new_term)) {
                $tematica_term = (int) $new_term['term_id'];
            }
        }
    }

    // Calcular score con pesos del config
    $config = mod3_get_config();
    $score  = mod3_calcular_score(
        (float) ($propuesta['score_volumen']     ?? 50),
        (float) ($propuesta['score_tendencia']   ?? 50),
        (float) ($propuesta['score_competencia'] ?? 50),
        (float) ($propuesta['score_relevancia']  ?? 50),
        $config
    );

    // Paquete editorial serializado
    $paquete = array(
        'keyword'    => $keyword,
        'cluster'    => $propuesta['cluster'] ?? '',
        'score'      => $score,
        'articulos'  => $propuesta['articulos']  ?? array(),
        'guia'       => $propuesta['guia']       ?? array(),
        'landing'    => $propuesta['landing']    ?? array(),
    );

    // Añadir tematica_id a cada pieza del paquete
    if ($tematica_term) {
        foreach ($paquete['articulos'] as &$art) {
            $art['tematica_id'] = $tematica_term;
        }
        unset($art);
        if (!empty($paquete['guia']))    $paquete['guia']['tematica_id']    = $tematica_term;
        if (!empty($paquete['landing'])) $paquete['landing']['tematica_id'] = $tematica_term;
    }

    $post_id = wp_insert_post(array(
        'post_title'  => $keyword,
        'post_type'   => 'propuesta-tendencia',
        'post_status' => 'publish',
        'post_author' => $user_id,
    ), true);

    if (is_wp_error($post_id)) {
        ticn_ia_log('[Mod3] Error guardando propuesta: ' . $post_id->get_error_message());
        return 0;
    }

    update_post_meta($post_id, '_mod3_keyword',          $keyword);
    update_post_meta($post_id, '_mod3_cluster',          sanitize_text_field($propuesta['cluster'] ?? ''));
    update_post_meta($post_id, '_mod3_explicacion',      sanitize_textarea_field($propuesta['explicacion'] ?? ''));
    update_post_meta($post_id, '_mod3_score_total',      $score);
    update_post_meta($post_id, '_mod3_score_volumen',    (float) ($propuesta['score_volumen']     ?? 50));
    update_post_meta($post_id, '_mod3_score_tendencia',  (float) ($propuesta['score_tendencia']   ?? 50));
    update_post_meta($post_id, '_mod3_score_competencia',(float) ($propuesta['score_competencia'] ?? 50));
    update_post_meta($post_id, '_mod3_score_relevancia', (float) ($propuesta['score_relevancia']  ?? 50));
    update_post_meta($post_id, '_mod3_tematica_term_id', $tematica_term);
    update_post_meta($post_id, '_mod3_paquete_editorial', json_encode($paquete, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    update_post_meta($post_id, '_mod3_estado',           'pendiente');
    update_post_meta($post_id, '_mod3_job_analisis_id',  $job_id);
    update_post_meta($post_id, '_mod3_jobs_contenido',   wp_json_encode(array()));
    update_post_meta($post_id, '_mod3_user_id',          $user_id);
    update_post_meta($post_id, '_mod3_fecha_analisis',   current_time('c'));

    ticn_ia_log('[Mod3] Propuesta guardada ID=' . $post_id . ' keyword="' . $keyword . '" score=' . $score);
    return $post_id;
}

/**
 * Actualiza el estado de una propuesta y registra un log.
 */
function mod3_actualizar_estado_propuesta(int $id, string $estado, int $user_id): bool {
    $estados_validos = array('pendiente', 'aprobada', 'descartada', 'generando', 'completada', 'completada_con_errores', 'programado', 'publicado');
    if (!in_array($estado, $estados_validos, true)) return false;

    update_post_meta($id, '_mod3_estado',   $estado);
    update_post_meta($id, '_mod3_user_id',  $user_id);

    if ($estado === 'descartada') {
        wp_update_post(array('ID' => $id, 'post_status' => 'trash'));
    }

    if (function_exists('crear_log_accion')) {
        $keyword = get_post_meta($id, '_mod3_keyword', true);
        crear_log_accion(
            'Módulo 3: Propuesta "' . $keyword . '" → ' . $estado,
            '',
            'Tendencias',
            json_encode(array('propuesta_id' => $id, 'estado' => $estado))
        );
    }
    return true;
}

/**
 * Serializa una propuesta para la respuesta de la API.
 *
 * @param int $id        ID de la propuesta.
 * @param int $user_id   ID del usuario actual (para generar autologin URLs en borradores).
 */
function mod3_serializar_propuesta(int $id, int $user_id = 0): array {
    $tematica_id   = (int) get_post_meta($id, '_mod3_tematica_term_id', true);
    $tematica_term = $tematica_id ? get_term($tematica_id, 'tecnologia') : null;
    $paquete_raw   = get_post_meta($id, '_mod3_paquete_editorial', true);
    $jobs_raw      = get_post_meta($id, '_mod3_jobs_contenido', true);

    // Si no se pasa user_id, intentar con el autor del post de propuesta
    if (!$user_id) {
        $propuesta_post = get_post($id);
        $user_id = $propuesta_post ? (int) $propuesta_post->post_author : 0;
    }

    // Recopilar contenidos ya generados consultando el resultado de cada job
    $contenidos_generados = array();
    if ($jobs_raw && class_exists('BackgroundJobQueue')) {
        $job_ids = json_decode($jobs_raw, true) ?: array();
        foreach ($job_ids as $jid) {
            $job = BackgroundJobQueue::get_job((int) $jid);
            if (!$job) continue;
            $result   = $job['result'] ?? array();
            $post_id_gen = (int) ($result['post_id'] ?? 0);
            if (!$post_id_gen) continue;
            $post_gen = get_post($post_id_gen);
            if (!$post_gen) continue;

            $es_borrador = $post_gen->post_status === 'draft';
            $url_preview = ($es_borrador && $user_id)
                ? preparar_enlace_autologin($user_id, $post_id_gen, 'preview')
                : get_permalink($post_id_gen);
            $url_editar  = ($es_borrador && $user_id)
                ? preparar_enlace_autologin($user_id, $post_id_gen, 'edit')
                : get_edit_post_link($post_id_gen, 'raw');

            $estado_gen = $post_gen->post_status;
            $contenidos_generados[] = array(
                'post_id'            => $post_id_gen,
                'titulo'             => $post_gen->post_title,
                'tipo'               => get_post_meta($post_id_gen, '_ia_tipo_contenido', true),
                'estado'             => $estado_gen,
                'descripcion_corta'  => $post_gen->post_excerpt,
                'url'                => $url_preview,
                'url_editar'         => $url_editar,
                'fecha_generacion'   => !empty($job['completed_at'])
                    ? wp_date('c', strtotime($job['completed_at'] . ' UTC'))
                    : null,
                'fecha_programacion' => ($estado_gen === 'future')
                    ? wp_date('c', get_post_timestamp($post_gen))
                    : null,
                'fecha_publicacion'  => ($estado_gen === 'publish')
                    ? wp_date('c', get_post_timestamp($post_gen))
                    : null,
            );
        }
    }

    // Enriquecer piezas del paquete con su contenido generado (cruce por tipo normalizado)
    $paquete = $paquete_raw ? json_decode($paquete_raw, true) : array();

    // Índice: tipo_norm => lista de contenidos generados (FIFO para múltiples artículos)
    $cg_por_tipo = array();
    foreach ($contenidos_generados as $cg) {
        $tn = mb_strtolower(strtr($cg['tipo'] ?? '', ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u']));
        $cg_por_tipo[$tn][] = $cg;
    }

    $fn_merge = function(array &$pieza, string $tipo_norm) use (&$cg_por_tipo) {
        if (!empty($cg_por_tipo[$tipo_norm])) {
            $cg = array_shift($cg_por_tipo[$tipo_norm]);
            $pieza['post_id']    = $cg['post_id'];
            $pieza['post_estado'] = $cg['estado'];
            $pieza['url']        = $cg['url'];
            $pieza['url_editar'] = $cg['url_editar'];
        }
    };

    if (!empty($paquete['articulos']) && is_array($paquete['articulos'])) {
        foreach ($paquete['articulos'] as &$art) {
            $fn_merge($art, 'articulo');
        }
        unset($art);
    }
    if (!empty($paquete['guia']) && is_array($paquete['guia'])) {
        $fn_merge($paquete['guia'], 'guia');
    }
    if (!empty($paquete['landing']) && is_array($paquete['landing'])) {
        $fn_merge($paquete['landing'], 'landing');
    }

    // Derivar fechas resumen al nivel de propuesta
    $fecha_gen_vals = array_filter(array_column($contenidos_generados, 'fecha_generacion'));
    $fecha_prog_vals = array_filter(array_column($contenidos_generados, 'fecha_programacion'));
    $fecha_pub_vals  = array_filter(array_column($contenidos_generados, 'fecha_publicacion'));
    sort($fecha_gen_vals);
    sort($fecha_prog_vals);
    sort($fecha_pub_vals);

    // Auto-actualizar estado: si estaba programado y todos los contenidos ya se publicaron → publicado
    $estado_meta = get_post_meta($id, '_mod3_estado', true);
    if ($estado_meta === 'programado' && !empty($contenidos_generados)) {
        $todos_publicados = true;
        foreach ($contenidos_generados as $cg) {
            if ($cg['estado'] !== 'publish') { $todos_publicados = false; break; }
        }
        if ($todos_publicados) {
            mod3_actualizar_estado_propuesta($id, 'publicado', 0);
            $estado_meta = 'publicado';
        }
    }

    return array(
        'id'                  => $id,
        'keyword'             => get_post_meta($id, '_mod3_keyword',          true),
        'cluster'             => get_post_meta($id, '_mod3_cluster',          true),
        'explicacion'         => get_post_meta($id, '_mod3_explicacion',      true),
        'score'               => (float) get_post_meta($id, '_mod3_score_total',      true),
        'score_volumen'       => (float) get_post_meta($id, '_mod3_score_volumen',     true),
        'score_tendencia'     => (float) get_post_meta($id, '_mod3_score_tendencia',   true),
        'score_competencia'   => (float) get_post_meta($id, '_mod3_score_competencia', true),
        'score_relevancia'    => (float) get_post_meta($id, '_mod3_score_relevancia',  true),
        'estado'              => $estado_meta,
        'tematica_term_id'    => $tematica_id,
        'tematica_nombre'     => ($tematica_term && !is_wp_error($tematica_term)) ? $tematica_term->name : '',
        'fecha_analisis'      => get_post_meta($id, '_mod3_fecha_analisis', true),
        'fecha_generacion'    => !empty($fecha_gen_vals)  ? $fecha_gen_vals[0]  : null,
        'fecha_programacion'  => !empty($fecha_prog_vals) ? $fecha_prog_vals[0] : null,
        'fecha_publicacion'   => !empty($fecha_pub_vals)  ? $fecha_pub_vals[0]  : null,
        'paquete_editorial'   => $paquete,
        'jobs_contenido'      => $jobs_raw ? json_decode($jobs_raw, true) : array(),
        'contenidos_generados' => $contenidos_generados,
    );
}

// ─────────────────────────────────────────────────────────────────────────────
// 7. APROBACIÓN Y LANZAMIENTO DE CONTENIDO (integración Módulo 6)
// ─────────────────────────────────────────────────────────────────────────────
function mod3_aprobar_propuesta_y_lanzar_contenido(int $propuesta_id, int $user_id, array $tipos = array()) {
    $estado = get_post_meta($propuesta_id, '_mod3_estado', true);
    if (!in_array($estado, array('pendiente'), true)) {
        return new WP_Error('estado_invalido', 'Solo se pueden aprobar propuestas en estado "pendiente".');
    }

    if (!class_exists('BackgroundJobQueue')) {
        return new WP_Error('job_manager_missing', 'El gestor de jobs no está disponible.');
    }

    $paquete_raw = get_post_meta($propuesta_id, '_mod3_paquete_editorial', true);
    $paquete     = $paquete_raw ? json_decode($paquete_raw, true) : array();

    if (empty($paquete)) {
        return new WP_Error('paquete_vacio', 'El paquete editorial está vacío.');
    }

    // Si no se especifican tipos, generar todos
    $tipos_validos = array('articulos', 'guia', 'landing');
    if (empty($tipos)) {
        $tipos = $tipos_validos;
    } else {
        $tipos = array_intersect($tipos, $tipos_validos);
    }

    $tematica_id   = (int) get_post_meta($propuesta_id, '_mod3_tematica_term_id', true);
    $tematica_term = $tematica_id ? get_term($tematica_id, 'tecnologia') : null;
    $tematica_nombre = ($tematica_term && !is_wp_error($tematica_term)) ? $tematica_term->name : '';
    $job_ids = array();

    // Mapa de sección → tipo normalizado (evita problemas de encoding con valores de la IA)
    $tipo_map = array(
        'articulos' => 'Articulo',
        'guia'      => 'Guia',
        'landing'   => 'Landing',
    );

    // Recopilar piezas según los tipos seleccionados
    $piezas = array();
    if (in_array('articulos', $tipos, true) && !empty($paquete['articulos'])) {
        foreach ($paquete['articulos'] as $art) {
            $piezas[] = array_merge($art, array('_seccion' => 'articulos'));
        }
    }
    if (in_array('guia', $tipos, true) && !empty($paquete['guia'])) {
        $piezas[] = array_merge($paquete['guia'], array('_seccion' => 'guia'));
    }
    if (in_array('landing', $tipos, true) && !empty($paquete['landing'])) {
        $piezas[] = array_merge($paquete['landing'], array('_seccion' => 'landing'));
    }

    foreach ($piezas as $pieza) {
        $seccion = $pieza['_seccion'];
        $tipo    = $tipo_map[$seccion] ?? 'Articulo';

        if ($seccion === 'landing') {
            // Para landing: lanzar job de tipo landing_generation
            $landing_payload = array(
                'plantilla'         => 'page-landing.php',
                'titulo'            => sanitize_text_field($pieza['titulo_sugerido'] ?? ''),
                'prompt'            => sanitize_textarea_field($pieza['palabras_clave'] ?? ''),
                'tecnologia'        => $tematica_nombre,
                'descripcion_corta' => sanitize_textarea_field($pieza['descripcion_corta'] ?? ''),
                'origen_mod3'       => true,
                'propuesta_id'      => $propuesta_id,
            );
            $job_id = BackgroundJobQueue::create_job('landing_generation', $landing_payload, $user_id);
        } else {
            // Para articulos y guia: job de contenido genérico
            $payload = array(
                'tipo_contenido'    => $tipo,
                'tematica_id'       => (int) ($pieza['tematica_id'] ?? $tematica_id),
                'subtematicas'      => array(),
                'nivel_profundidad' => sanitize_text_field($pieza['nivel_profundidad'] ?? 'Intermedio'),
                'tono_editorial'    => sanitize_text_field($pieza['tono_editorial']    ?? 'Divulgativo'),
                'palabras_clave'    => sanitize_textarea_field($pieza['palabras_clave'] ?? ''),
                'titulo_sugerido'   => sanitize_text_field($pieza['titulo_sugerido']   ?? ''),
                'descripcion_corta' => sanitize_textarea_field($pieza['descripcion_corta'] ?? ''),
                'origen_mod3'       => true,
                'propuesta_id'      => $propuesta_id,
            );
            $job_id = BackgroundJobQueue::create_job('generar_contenido_ia', $payload, $user_id);
        }

        if (!is_wp_error($job_id)) {
            $job_ids[] = $job_id;
        } else {
            ticn_ia_log('[Mod3] Error creando job para "' . $tipo . '": ' . $job_id->get_error_message());
        }
    }

    // Guardar IDs de jobs lanzados
    update_post_meta($propuesta_id, '_mod3_jobs_contenido', wp_json_encode($job_ids));

    // Cambiar estado
    mod3_actualizar_estado_propuesta($propuesta_id, 'generando', $user_id);

    return array(
        'jobs_lanzados' => count($job_ids),
        'job_ids'       => $job_ids,
    );
}

// ─────────────────────────────────────────────────────────────────────────────
// 8. JOB EJECUTOR (llamado por el switch en api/functions.php)
// ─────────────────────────────────────────────────────────────────────────────
function mod3_ejecutar_analisis_tendencias_job(array $job) {
    set_time_limit(180);

    $params  = $job['params'] ?? array();
    $user_id = (int) ($job['user_id'] ?? get_current_user_id());
    $forzar  = !empty($params['forzar']);

    $config  = mod3_get_config();
    $api_key = function_exists('mod5_openai_key') ? mod5_openai_key() : (get_field('openai_api_key', 'option') ?: '');

    if (empty($api_key)) {
        return new WP_Error('no_api_key', 'API key de OpenAI no configurada para el Módulo 3.');
    }

    // Verificar límite de propuestas pendientes
    if (!$forzar) {
        $pendientes = get_posts(array(
            'post_type'      => 'propuesta-tendencia',
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'meta_query'     => array(array('key' => '_mod3_estado', 'value' => 'pendiente')),
        ));
        $limite = (int) ($config['limite_propuestas_pendientes'] ?? 20);
        if (count($pendientes) >= $limite) {
            return new WP_Error(
                'limite_propuestas',
                'Hay ' . count($pendientes) . ' propuestas pendientes. Revisa el dashboard antes de lanzar un nuevo análisis.'
            );
        }
    }

    ticn_ia_log('[Mod3] Iniciando recolección de señales...');
    $senales = mod3_recolectar_senales($config, $api_key);

    ticn_ia_log('[Mod3] Analizando con IA...');
    $propuestas = mod3_analizar_con_ia($senales, $config, $api_key);

    if (is_wp_error($propuestas)) {
        return $propuestas;
    }

    // Ordenar por score descendente antes de guardar
    usort($propuestas, function ($a, $b) {
        $sa = (float) ($a['score_volumen'] ?? 0) + (float) ($a['score_tendencia'] ?? 0);
        $sb = (float) ($b['score_volumen'] ?? 0) + (float) ($b['score_tendencia'] ?? 0);
        return $sb <=> $sa;
    });

    $ids_creados = array();
    $job_id      = (int) ($job['id'] ?? 0);

    foreach (array_slice($propuestas, 0, 10) as $propuesta) {
        $pid = mod3_guardar_propuesta($propuesta, $user_id, $job_id);
        if ($pid) $ids_creados[] = $pid;
    }

    if (function_exists('crear_log_accion')) {
        crear_log_accion(
            'Módulo 3: Análisis de tendencias completado. ' . count($ids_creados) . ' propuestas creadas.',
            '',
            'Tendencias',
            json_encode(array('propuestas_ids' => $ids_creados))
        );
    }

    ticn_ia_log('[Mod3] Análisis completado. Propuestas creadas: ' . count($ids_creados));

    return array(
        'propuestas_creadas' => count($ids_creados),
        'propuestas_ids'     => $ids_creados,
    );
}

// ─────────────────────────────────────────────────────────────────────────────
// 9. VERIFICACIÓN DE COMPLETITUD DE PROPUESTA (llamada desde procesar_job_background)
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Comprueba si todos los jobs de una propuesta han finalizado.
 * Si es así, actualiza el estado a "completada" o "completada_con_errores".
 * Se llama desde procesar_job_background() en functions.php.
 */
function mod3_verificar_completitud_propuesta(int $propuesta_id): void {
    if (!$propuesta_id) return;

    $estado_actual = get_post_meta($propuesta_id, '_mod3_estado', true);
    if ($estado_actual !== 'generando') return; // Solo actuar cuando está en proceso

    $jobs_raw = get_post_meta($propuesta_id, '_mod3_jobs_contenido', true);
    $job_ids  = $jobs_raw ? json_decode($jobs_raw, true) : array();

    if (empty($job_ids) || !class_exists('BackgroundJobQueue')) return;

    $todos_terminados = true;
    $hay_errores      = false;

    foreach ($job_ids as $jid) {
        $job = BackgroundJobQueue::get_job((int) $jid);
        if (!$job) continue;
        $status = $job['status'] ?? 'pending';
        if (!in_array($status, array('completed', 'failed'), true)) {
            $todos_terminados = false;
            break;
        }
        if ($status === 'failed') {
            $hay_errores = true;
        }
    }

    if ($todos_terminados) {
        $nuevo_estado = $hay_errores ? 'completada_con_errores' : 'completada';
        mod3_actualizar_estado_propuesta($propuesta_id, $nuevo_estado, 0);
        ticn_ia_log('[Mod3] Propuesta #' . $propuesta_id . ' marcada como "' . $nuevo_estado . '"');
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// 10. CALLBACKS DE ENDPOINTS REST
// ─────────────────────────────────────────────────────────────────────────────

/** POST /custom/v1/mod3/lanzar-analisis */
function mod3_lanzar_analisis_endpoint(WP_REST_Request $request) {
    if (!class_exists('BackgroundJobQueue')) {
        return new WP_Error('job_manager_missing', 'Gestor de jobs no disponible.', array('status' => 500));
    }

    $params  = $request->get_json_params() ?? array();
    $forzar  = !empty($params['forzar']);
    $user_id = get_current_user_id();

    $job_id = BackgroundJobQueue::create_job(
        'analisis_tendencias',
        array('forzar' => $forzar),
        $user_id
    );

    if (is_wp_error($job_id)) {
        return new WP_Error('job_creation_failed', 'Error al crear el job de análisis.', array('status' => 500));
    }

    if (function_exists('crear_log_accion')) {
        crear_log_accion('Módulo 3: Análisis de tendencias iniciado (Job ID: ' . $job_id . ')', '', 'Tendencias', '');
    }

    return array(
        'success' => true,
        'job_id'  => $job_id,
        'message' => 'Análisis de tendencias iniciado. Consulta el estado del job para ver los resultados.',
    );
}

/** GET /custom/v1/mod3/propuestas */
function mod3_listar_propuestas_endpoint(WP_REST_Request $request) {
    $page     = max(1, (int) $request->get_param('page'));
    $per_page = max(1, min(50, (int) ($request->get_param('per_page') ?: 20)));
    $estado   = sanitize_text_field($request->get_param('estado') ?? '');

    $meta_query = array(
        array('key' => '_mod3_estado', 'compare' => 'EXISTS'),
    );

    if ($estado) {
        $meta_query = array(
            array('key' => '_mod3_estado', 'value' => $estado, 'compare' => '='),
        );
    }

    $query = new WP_Query(array(
        'post_type'      => 'propuesta-tendencia',
        'post_status'    => 'publish',
        'posts_per_page' => $per_page,
        'paged'          => $page,
        'meta_query'     => $meta_query,
        'meta_key'       => '_mod3_score_total',
        'orderby'        => 'meta_value_num',
        'order'          => 'DESC',
    ));

    $user_id    = get_current_user_id();
    $propuestas = array();
    foreach ($query->posts as $post) {
        $propuestas[] = mod3_serializar_propuesta($post->ID, $user_id);
    }

    return array(
        'success'    => true,
        'propuestas' => $propuestas,
        'total'      => $query->found_posts,
        'pages'      => $query->max_num_pages,
        'page'       => $page,
    );
}

/** GET /custom/v1/mod3/propuesta/{id} */
function mod3_obtener_propuesta_endpoint(WP_REST_Request $request) {
    $id   = (int) $request->get_param('id');
    $post = get_post($id);

    if (!$post || $post->post_type !== 'propuesta-tendencia') {
        return new WP_Error('not_found', 'Propuesta no encontrada.', array('status' => 404));
    }

    return array(
        'success'   => true,
        'propuesta' => mod3_serializar_propuesta($id, get_current_user_id()),
    );
}

/** POST /custom/v1/mod3/aprobar/{id} */
function mod3_aprobar_propuesta_endpoint(WP_REST_Request $request) {
    $id      = (int) $request->get_param('id');
    $user_id = get_current_user_id();
    $post    = get_post($id);

    if (!$post || $post->post_type !== 'propuesta-tendencia') {
        return new WP_Error('not_found', 'Propuesta no encontrada.', array('status' => 404));
    }

    $body_params = $request->get_json_params();
    $tipos = isset($body_params['tipos']) && is_array($body_params['tipos'])
        ? array_map('sanitize_text_field', $body_params['tipos'])
        : array();

    $resultado = mod3_aprobar_propuesta_y_lanzar_contenido($id, $user_id, $tipos);

    if (is_wp_error($resultado)) {
        return new WP_Error($resultado->get_error_code(), $resultado->get_error_message(), array('status' => 400));
    }

    return array(
        'success'       => true,
        'jobs_lanzados' => $resultado['jobs_lanzados'],
        'job_ids'       => $resultado['job_ids'],
        'message'       => $resultado['jobs_lanzados'] . ' contenidos encolados para generación.',
    );
}

/** DELETE /custom/v1/mod3/descartar/{id} */
function mod3_descartar_propuesta_endpoint(WP_REST_Request $request) {
    $id      = (int) $request->get_param('id');
    $user_id = get_current_user_id();
    $post    = get_post($id);

    if (!$post || $post->post_type !== 'propuesta-tendencia') {
        return new WP_Error('not_found', 'Propuesta no encontrada.', array('status' => 404));
    }

    $ok = mod3_actualizar_estado_propuesta($id, 'descartada', $user_id);

    return array(
        'success' => $ok,
        'message' => $ok ? 'Propuesta descartada.' : 'Error al descartar la propuesta.',
    );
}

/** GET /custom/v1/mod3/config */
function mod3_obtener_config_endpoint(WP_REST_Request $request) {
    return array(
        'success' => true,
        'config'  => mod3_get_config(),
    );
}

/** POST /custom/v1/mod3/config */
function mod3_guardar_config_endpoint(WP_REST_Request $request) {
    $params  = $request->get_json_params() ?? array();
    $config  = mod3_get_config();
    $campos  = array_keys(mod3_config_defaults());

    foreach ($campos as $campo) {
        if (array_key_exists($campo, $params)) {
            $val = $params[$campo];
            // Sanear según tipo
            // [ticn-ia] Con límites: antes se aceptaba cualquier número (p. ej. 1000000 noticias o pesos negativos).
            if (in_array($campo, array('w1_volumen', 'w2_tendencia', 'w3_competencia', 'w4_relevancia'), true)) {
                $val = min(1.0, max(0.0, (float) $val));
            } elseif ($campo === 'limite_propuestas_pendientes') {
                $val = min(50, max(1, (int) $val));
            } elseif ($campo === 'max_noticias_externas') {
                $val = min(100, max(1, (int) $val));
            } elseif ($campo === 'analisis_automatico') {
                $val = (bool) $val;
            } elseif ($campo === 'google_trends_geo') {
                $val = strtoupper(preg_replace('/[^A-Za-z\-]/', '', (string) $val));
                $val = substr($val, 0, 5) ?: 'ES';
            } elseif ($campo === 'google_trends_categoria') {
                $val = preg_replace('/[^0-9]/', '', (string) $val) ?: '5';
            } elseif ($campo === 'prompt_sistema_mod3') {
                $val = ticn_ia_sanear_prompt($val); // conserva saltos de línea; antes sanitize_text_field los quitaba
            } else {
                $val = sanitize_text_field((string) $val);
            }
            $config[$campo] = $val;
        }
    }

    // Validar que los pesos sumen 1
    $suma = $config['w1_volumen'] + $config['w2_tendencia'] + $config['w3_competencia'] + $config['w4_relevancia'];
    if (abs($suma - 1.0) > 0.001) {
        return new WP_Error(
            'invalid_weights',
            'La suma de los pesos w1+w2+w3+w4 debe ser 1.0 (actual: ' . round($suma, 3) . ').',
            array('status' => 400)
        );
    }

    update_option('mod3_config', $config, false);

    return array(
        'success' => true,
        'message' => 'Configuración guardada.',
        'config'  => $config,
    );
}

/** POST /custom/v1/mod3/programar/{id} */
function mod3_programar_propuesta_endpoint(WP_REST_Request $request) {
    $id      = (int) $request->get_param('id');
    $user_id = get_current_user_id();
    $post    = get_post($id);

    if (!$post || $post->post_type !== 'propuesta-tendencia') {
        return new WP_Error('not_found', 'Propuesta no encontrada.', array('status' => 404));
    }

    $estado = get_post_meta($id, '_mod3_estado', true);
    if (!in_array($estado, array('completada', 'completada_con_errores', 'generando'), true)) {
        return new WP_Error('estado_invalido', 'La propuesta debe estar completada para poder programarla. Estado actual: ' . $estado, array('status' => 400));
    }

    $params = $request->get_json_params() ?? array();
    $fecha  = sanitize_text_field($params['fecha'] ?? '');
    $hora   = sanitize_text_field($params['hora'] ?? '09:00');

    $jobs_raw = get_post_meta($id, '_mod3_jobs_contenido', true);
    $job_ids  = $jobs_raw ? json_decode($jobs_raw, true) : array();

    if (empty($job_ids)) {
        return new WP_Error('no_jobs', 'No hay contenidos asociados a esta propuesta.', array('status' => 400));
    }

    if (!class_exists('BackgroundJobQueue')) {
        return new WP_Error('job_manager_missing', 'Gestor de jobs no disponible.', array('status' => 500));
    }

    $posts_procesados = 0;
    $errores = array();

    foreach ($job_ids as $jid) {
        $job = BackgroundJobQueue::get_job((int) $jid);
        if (!$job) continue;

        $result = $job['result'] ?? array();
        $post_id_gen = (int) ($result['post_id'] ?? ($result['landing_id'] ?? 0));

        if (!$post_id_gen) continue;

        // Si hay fecha, programar. Si no, publicar.
        if ($fecha) {
            $fecha_hora_str = $fecha . ' ' . $hora . ':00';
            $site_tz = wp_timezone();
            $datetime = DateTime::createFromFormat('Y-m-d H:i:s', $fecha_hora_str, $site_tz);
            
            if ($datetime) {
                $datetime_utc = clone $datetime;
                $datetime_utc->setTimezone(new DateTimeZone('UTC'));
                
                $res = wp_update_post(array(
                    'ID'            => $post_id_gen,
                    'post_status'   => 'future',
                    'post_date'     => $datetime->format('Y-m-d H:i:s'),
                    'post_date_gmt' => $datetime_utc->format('Y-m-d H:i:s'),
                    'edit_date'     => true,
                ));
                if (is_wp_error($res)) {
                    $errores[] = $res->get_error_message();
                } else {
                    update_post_meta($post_id_gen, '_mod3_propuesta_id', $id);
                    $posts_procesados++;
                }
            } else {
                $errores[] = "Formato de fecha inválido para el contenido #$post_id_gen";
            }
        } else {
            $res = wp_update_post(array(
                'ID'          => $post_id_gen,
                'post_status' => 'publish',
            ));
            if (is_wp_error($res)) $errores[] = $res->get_error_message();
            else $posts_procesados++;
        }
    }

    if ($posts_procesados > 0) {
        $nuevo_estado = $fecha ? 'programado' : 'publicado';
        mod3_actualizar_estado_propuesta($id, $nuevo_estado, $user_id);
        
        return array(
            'success' => true,
            'message' => "Se han " . ($fecha ? "programado" : "publicado") . " $posts_procesados contenidos del paquete.",
            'estado'  => $nuevo_estado,
            'errores' => $errores
        );
    }

    return new WP_Error('error_procesamiento', 'No se pudo procesar ningún contenido: ' . implode(', ', $errores), array('status' => 500));
}

/** POST /custom/v1/mod3/editar-programacion/{id}
 * Body JSON: { "fecha": "2025-11-15", "hora": "13:00" }
 * Cambia la fecha/hora de publicación de todos los contenidos del paquete (estado future o draft).
 */
function mod3_editar_programacion_endpoint(WP_REST_Request $request) {
    $id      = (int) $request->get_param('id');
    $user_id = get_current_user_id();
    $post    = get_post($id);

    if (!$post || $post->post_type !== 'propuesta-tendencia') {
        return new WP_Error('not_found', 'Propuesta no encontrada.', array('status' => 404));
    }

    $estado = get_post_meta($id, '_mod3_estado', true);
    if ($estado !== 'programado') {
        return new WP_Error('estado_invalido', 'Solo se puede editar la programación de propuestas en estado "programado". Estado actual: ' . $estado, array('status' => 400));
    }

    $params = $request->get_json_params() ?? array();
    $fecha  = sanitize_text_field($params['fecha'] ?? '');
    $hora   = sanitize_text_field($params['hora'] ?? '09:00');

    if (!$fecha) {
        return new WP_Error('missing_params', 'Se requiere el campo "fecha" (YYYY-MM-DD).', array('status' => 400));
    }

    $fecha_hora_str = $fecha . ' ' . $hora . ':00';
    $site_tz  = wp_timezone();
    $datetime = DateTime::createFromFormat('Y-m-d H:i:s', $fecha_hora_str, $site_tz);

    if (!$datetime) {
        return new WP_Error('invalid_date', 'Formato de fecha/hora inválido. Use YYYY-MM-DD y HH:MM.', array('status' => 400));
    }

    $now = new DateTime('now', $site_tz);
    if ($datetime <= $now) {
        return new WP_Error('invalid_date', 'La fecha y hora de publicación debe ser en el futuro.', array('status' => 400));
    }

    $datetime_utc = clone $datetime;
    $datetime_utc->setTimezone(new DateTimeZone('UTC'));
    $post_date     = $datetime->format('Y-m-d H:i:s');
    $post_date_gmt = $datetime_utc->format('Y-m-d H:i:s');

    $jobs_raw = get_post_meta($id, '_mod3_jobs_contenido', true);
    $job_ids  = $jobs_raw ? json_decode($jobs_raw, true) : array();

    if (empty($job_ids)) {
        return new WP_Error('no_jobs', 'No hay contenidos asociados a esta propuesta.', array('status' => 400));
    }

    if (!class_exists('BackgroundJobQueue')) {
        return new WP_Error('job_manager_missing', 'Gestor de jobs no disponible.', array('status' => 500));
    }

    $posts_actualizados = 0;
    $errores = array();

    foreach ($job_ids as $jid) {
        $job = BackgroundJobQueue::get_job((int) $jid);
        if (!$job) continue;

        $result      = $job['result'] ?? array();
        $post_id_gen = (int) ($result['post_id'] ?? ($result['landing_id'] ?? 0));
        if (!$post_id_gen) continue;

        $post_gen = get_post($post_id_gen);
        if (!$post_gen) continue;

        // Solo reprogramar posts que aún no se publicaron
        if ($post_gen->post_status === 'publish') {
            $errores[] = "El contenido #{$post_id_gen} ya está publicado, se omite.";
            continue;
        }

        $res = wp_update_post(array(
            'ID'            => $post_id_gen,
            'post_status'   => 'future',
            'post_date'     => $post_date,
            'post_date_gmt' => $post_date_gmt,
            'edit_date'     => true,
        ), true);

        if (is_wp_error($res)) {
            $errores[] = $res->get_error_message();
        } else {
            // Reagendar el cron de WP para esta nueva fecha
            wp_clear_scheduled_hook('publish_future_post', array($post_id_gen));
            wp_schedule_single_event($datetime_utc->getTimestamp(), 'publish_future_post', array($post_id_gen));
            update_post_meta($post_id_gen, '_mod3_propuesta_id', $id);
            $posts_actualizados++;
        }
    }

    if ($posts_actualizados > 0) {
        return array(
            'success'            => true,
            'message'            => "Programación actualizada para {$posts_actualizados} contenido(s).",
            'nueva_fecha'        => $post_date,
            'nueva_fecha_utc'    => $post_date_gmt,
            'posts_actualizados' => $posts_actualizados,
            'avisos'             => $errores,
        );
    }

    return new WP_Error('error_procesamiento', 'No se pudo reprogramar ningún contenido: ' . implode(', ', $errores), array('status' => 500));
}
