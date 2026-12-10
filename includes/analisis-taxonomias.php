<?php
/**
 * Análisis IA de taxonomías de un post. Movido desde functions.php del tema.
 */

defined( 'ABSPATH' ) || exit;

/**
 * Función para analizar un post completo (título, contenido, categorías y etiquetas) 
 * y obtener sugerencias de taxonomías y campos ACF mediante GPT
 * 
 * @param int $post_id ID del post a analizar
 * @param string $api_key API key de OpenAI
 * @return array|false Array con sugerencias o false si falla
 */
function analizar_post_completo_para_taxonomias($post_id, $api_key) {
    // Obtener el post
    $post = get_post($post_id);
    if (!$post) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            ticn_ia_log('Post no encontrado: ID ' . $post_id);
        }
        return false;
    }
    
    // Obtener título y contenido
    $titulo = $post->post_title;
    $contenido = $post->post_content;
    $post_type = $post->post_type;
    
    // Si es partner, obtener la web
    $partner_web = '';
    $extra_context_partner = '';
    if ($post_type === 'partner') {
        $partner_web = get_field('partner_web', $post_id);
        if ($partner_web) {
            $extra_context_partner = "SITIO WEB DEL PARTNER: $partner_web\n";
        }
    }
    
    // Si es evento, obtener URLs de inscripción y más info
    $extra_context_eventos = '';
    if ($post_type === 'eventos') {
        $url_inscripcion = get_field('url_inscripcion', $post_id);
        $url_mas_info = get_field('url_mas_info', $post_id);
        
        if ($url_inscripcion) {
            $extra_context_eventos .= "URL DE INSCRIPCIÓN: $url_inscripcion\n";
        }
        if ($url_mas_info) {
            $extra_context_eventos .= "URL MÁS INFORMACIÓN: $url_mas_info\n";
        }
    }

    // Obtener categorías
    $categorias = get_the_category($post_id);
    $categorias_nombres = array();
    if (!empty($categorias) && !is_wp_error($categorias)) {
        foreach ($categorias as $categoria) {
            $categorias_nombres[] = $categoria->name;
        }
    }
    $categorias_texto = !empty($categorias_nombres) ? implode(', ', $categorias_nombres) : 'Ninguna';
    
    // Obtener etiquetas
    $etiquetas = get_the_tags($post_id);
    $etiquetas_nombres = array();
    if (!empty($etiquetas) && !is_wp_error($etiquetas)) {
        foreach ($etiquetas as $etiqueta) {
            $etiquetas_nombres[] = $etiqueta->name;
        }
    }
    $etiquetas_texto = !empty($etiquetas_nombres) ? implode(', ', $etiquetas_nombres) : 'Ninguna';
    
    // Obtener términos y opciones disponibles
    $datos_disponibles = obtener_taxonomias_y_opciones_acf_disponibles();
    
    if (empty($datos_disponibles)) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            ticn_ia_log('No hay taxonomías u opciones ACF disponibles para asignar');
        }
        return false;
    }
    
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
    
    // Instrucción específica para partners
    $instruccion_partner = "";
    if ($post_type === 'partner') {
        $instruccion_partner = "- IMPORTANTE: Este post corresponde a un PARTNER (Socio Tecnológico). Usa el SITIO WEB proporcionado y el nombre del partner para identificar las tecnologías exactas con las que trabaja y su perfil.\n- Si el contenido es escaso, BASA TU RESPUESTA EN EL CONOCIMIENTO PÚBLICO DEL DOMINIO WEB DEL PARTNER para inferir qué tecnologías y servicios ofrece.";
    }

    // Crear el prompt para GPT incluyendo categorías y etiquetas
    $prompt = <<<PROMPT
Analiza el siguiente contenido y sugiere qué taxonomías y campos de usuario asignar basándote en el tema, enfoque y público objetivo del artículo. Toma en cuenta también las categorías y etiquetas ya asignadas al post para mejorar la precisión de las sugerencias.

TÍTULO: $titulo

$extra_context_partner
$extra_context_eventos

CATEGORÍAS ASIGNADAS: $categorias_texto

ETIQUETAS ASIGNADAS: $etiquetas_texto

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
$intencion_lista

INSTRUCCIONES:
- Analiza el contenido cuidadosamente, incluyendo las categorías y etiquetas ya asignadas
- Las categorías y etiquetas pueden darte pistas importantes sobre el tema y contexto del contenido
- Selecciona SOLO las opciones que realmente apliquen
- Para tecnología: identifica las tecnologías específicas mencionadas o relacionadas
- Para nivel de complejidad: evalúa si es contenido básico, intermedio o avanzado
- Para eje estratégico: identifica el objetivo estratégico del contenido
- Para tiempo estimado de consumo: evalúa cuánto tiempo tomaría leer/consumir este contenido según su longitud y complejidad
- Para segmentación: piensa en qué tipo de empresa o profesional se beneficiaría más
- Para intención: identifica qué busca lograr el usuario que lea este contenido
$instruccion_partner

FORMATO DE RESPUESTA (JSON estricto):
{
    "tecnologia": ["nombre1", "nombre2"],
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
- Considera las categorías y etiquetas como contexto adicional para mejorar la precisión
PROMPT;

    $body = array(
        'model' => ticn_ia_modelo_chat(),
        'messages' => array(
            array('role' => 'system', 'content' => 'Eres un sistema experto en clasificación de contenido. Respondes solo con JSON válido.'),
            array('role' => 'user', 'content' => $prompt)
        ),
        'max_tokens' => 800,
        'temperature' => 0.3 // Baja temperatura para respuestas más consistentes
    );
    
    // Llamada a API
    $response = wp_remote_post('https://api.openai.com/v1/chat/completions', array(
        'headers' => array(
            'Authorization' => 'Bearer ' . $api_key,
            'Content-Type' => 'application/json'
        ),
        'body'    => json_encode($body),
        'timeout' => 60
    ));
    
    if (is_wp_error($response)) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            ticn_ia_log('Error al analizar post completo para taxonomías: ' . $response->get_error_message());
        }
        return false;
    }
    
    $raw = json_decode(wp_remote_retrieve_body($response), true);

    // Contabilizar en el límite de tokens (antes no contaba).
    if (!empty($raw['usage']['total_tokens']) && function_exists('registrar_consumo_tokens')) {
        registrar_consumo_tokens($raw['usage']['total_tokens']);
    }

    if (!isset($raw['choices'][0]['message']['content'])) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            ticn_ia_log('Error: Respuesta inválida al analizar post completo para taxonomías');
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
        'intencion_de_usuario' => array()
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
    
    return $sugerencias_validadas;
}
