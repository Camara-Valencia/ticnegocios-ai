<?php
/**
 * Template Name: Testing Migration
 */

defined( 'ABSPATH' ) || exit;
// [ticn-ia] Solo administradores, y solo tras la confirmación (ver ticnegocios-ia.php → template_include).
if ( ! current_user_can( 'manage_options' ) || ! ticn_ia_plantilla_confirmada( basename( __FILE__ ) ) ) {
	wp_die( 'No tienes permisos para ejecutar este proceso.', '', array( 'response' => 403 ) );
}

get_header('recursos-custom');

// Las dependencias (analizar_post_completo_para_taxonomias, etc.) las carga el plugin ticnegocios-ia.

// Obtener API key
$api_key = ticn_ia_openai_key();

// Debug: Mostrar términos disponibles para Tiempo Estimado
echo '<div style="padding: 20px; background: #e3f2fd; margin: 20px; border: 1px solid #2196f3;">';
echo '<h3>Diagnóstico de Taxonomía: tiempo-estimado-de-consumo</h3>';
$debug_terms = get_terms(array(
    'taxonomy' => 'tiempo-estimado-de-consumo',
    'hide_empty' => false,
));
if (is_wp_error($debug_terms)) {
    echo '<p style="color: red;">Error al obtener términos: ' . esc_html($debug_terms->get_error_message()) . '</p>';
    echo '<p>Esto sugiere que la taxonomía <code>tiempo-estimado-de-consumo</code> IMPORTANTE: puede que no esté registrada con ese "slug". Verifique el nombre.</p>';
} else {
    echo '<p>Se encontraron ' . count($debug_terms) . ' términos:</p><ul>';
    foreach ($debug_terms as $term) {
        echo '<li>ID: ' . (int) $term->term_id . ' | Nombre: "<strong>' . esc_html($term->name) . '</strong>" | Slug: ' . esc_html($term->slug) . '</li>';
    }
    echo '</ul>';
}
echo '</div>';

// Debug: Diagnóstico de Taxonomía Tecnología
echo '<div style="padding: 20px; background: #e3f2fd; margin: 20px; border: 1px solid #2196f3;">';
echo '<h3>Diagnóstico de Taxonomía: tecnologia</h3>';
$debug_tech_terms = get_terms(array(
    'taxonomy' => 'tecnologia',
    'hide_empty' => false,
));
if (is_wp_error($debug_tech_terms)) {
    echo '<p style="color: red;">Error al obtener términos: ' . $debug_tech_terms->get_error_message() . '</p>';
    echo '<p>IMPORTANTE: La taxonomía <code>tecnologia</code> no parece estar registrada o accesible.</p>';
} else {
    echo '<p>Se encontraron ' . count($debug_tech_terms) . ' términos en tecnologia.</p>';
}
echo '</div>';

// Aumentar tiempo de ejecución para evitar 504 Gateway Time-out
set_time_limit(300);

// Query para obtener posts que NECESITAN PROCESARSE
$args = array(
    'post_type' => 'servicio', 
    'posts_per_page' => -1, 
    'post_status' => 'publish',
    'orderby' => 'ID',
    'order' => 'ASC',
    // IMPORTANTE: Filtrar los que les falte TIEMPO o TECNOLOGÍA
    /*
    'tax_query' => array(
        'relation' => 'OR',
        array(
            'taxonomy' => 'tiempo-estimado-de-consumo',
            'operator' => 'NOT EXISTS'
        ),
        array(
            'taxonomy' => 'tecnologia',
            'operator' => 'NOT EXISTS'
        )
    )
    */
);

// Filtro opcional: ID específico para probar (descomentar si se necesita)
// $args['p'] = 1234; 

$query = new WP_Query($args);

// Array para almacenar los posts procesados
$posts_procesados = array();

if ($query->have_posts()) {
    echo '<div style="padding: 20px; background: #f0f0f0; margin: 20px;">';
    echo '<h2>Procesando ' . $query->found_posts . ' posts del tipo "post" (Entradas)</h2>';
    echo '<p>Procesando posts...</p>';
    echo '</div>';
    
    while ($query->have_posts()) {
        $query->the_post();
        $post_id = get_the_ID();
        $post_title = get_the_title();
        
        // Verificar si el post ya tiene asignaciones
        $tecnologia_terms = wp_get_post_terms($post_id, 'tecnologia', array('fields' => 'ids'));
        $nivel_terms = wp_get_post_terms($post_id, 'nivel-de-complejidad', array('fields' => 'ids'));
        $eje_terms = wp_get_post_terms($post_id, 'eje-estrategico', array('fields' => 'ids'));
        $tiempo_terms = wp_get_post_terms($post_id, 'tiempo-estimado-de-consumo', array('fields' => 'ids'));
        $segmentacion = get_field('segmentacion_de_usuarios', $post_id);
        $intencion = get_field('intencion_de_usuario', $post_id);
        
        // Verificar si tiene alguna asignación
        $tiene_asignaciones = false;
        $asignaciones_existentes = array();
        
        if (!empty($tecnologia_terms) && !is_wp_error($tecnologia_terms)) {
            $tiene_asignaciones = true;
            $asignaciones_existentes[] = 'Tecnología (' . count($tecnologia_terms) . ' término(s))';
        }
        if (!empty($nivel_terms) && !is_wp_error($nivel_terms)) {
            $tiene_asignaciones = true;
            $asignaciones_existentes[] = 'Nivel de complejidad (' . count($nivel_terms) . ' término(s))';
        }
        if (!empty($eje_terms) && !is_wp_error($eje_terms)) {
            $tiene_asignaciones = true;
            $asignaciones_existentes[] = 'Eje estratégico (' . count($eje_terms) . ' término(s))';
        }
        if (!empty($tiempo_terms) && !is_wp_error($tiempo_terms)) {
            $tiene_asignaciones = true;
            $asignaciones_existentes[] = 'Tiempo estimado de consumo (' . count($tiempo_terms) . ' término(s))';
        }
        if (!empty($segmentacion)) {
            $tiene_asignaciones = true;
            $count_seg = is_array($segmentacion) ? count($segmentacion) : 1;
            $asignaciones_existentes[] = 'Segmentación de usuarios (' . $count_seg . ' opción(es))';
        }
        if (!empty($intencion)) {
            $tiene_asignaciones = true;
            $count_int = is_array($intencion) ? count($intencion) : 1;
            $asignaciones_existentes[] = 'Intención de usuario (' . $count_int . ' opción(es))';
        }
        
        // Verificar faltantes de TODOS los campos
        $missing_time = empty($tiempo_terms) || is_wp_error($tiempo_terms);
        $missing_tech = empty($tecnologia_terms) || is_wp_error($tecnologia_terms);
        $missing_nivel = empty($nivel_terms) || is_wp_error($nivel_terms);
        $missing_eje = empty($eje_terms) || is_wp_error($eje_terms);
        $missing_seg = empty($segmentacion);
        $missing_int = empty($intencion);
        
        // Verificar si está COMPLETAMENTE lleno
        $is_fully_complete = !$missing_time && !$missing_tech && !$missing_nivel && !$missing_eje && !$missing_seg && !$missing_int;
        
        // OMITIR SOLO SI TIENE ABSOLUTAMENTE TODO
        if ($is_fully_complete) {
            echo '<div style="padding: 10px; margin: 10px; background: #fff3cd; border: 1px solid #ffc107;">';
            echo '<p><strong>⏭ Omitido:</strong> ID ' . $post_id . ' - ' . esc_html($post_title) . '</p>';
            echo '<p style="color: green;"><strong>✓ Post 100% Completo:</strong></p>';
            echo '<ul style="margin-top:0; font-size:0.9em;">';
            echo '<li>Tecnología: OK</li>';
            echo '<li>Tiempo: OK</li>';
            echo '<li>Nivel: OK</li>';
            echo '<li>Eje: OK</li>';
            echo '<li>Segmentación: OK</li>';
            echo '<li>Intención: OK</li>';
            echo '</ul>';
            echo '<p style="color: gray;">Se omite este post y se continúa con el siguiente.</p>';
            echo '</div>';
            
            $posts_procesados[] = array(
                'ID' => $post_id,
                'title' => $post_title,
                'estado' => 'omitido',
                'razon' => 'Completo 100%'
            );
            
            continue; // Saltar al siguiente post
        } else {
             // Mostrar qué falta para informar por qué se procesa
             echo '<div style="padding: 10px; margin: 10px; background: #e3f2fd; border: 1px solid #2196f3;">';
             echo '<p><strong>ℹ AVISO:</strong> Faltan datos en ID ' . $post_id . ', se procesará:</p>';
             echo '<ul style="margin-top:0; color:#d63384;">';
             if ($missing_time) echo '<li>Falta Tiempo Estimado</li>';
             if ($missing_tech) echo '<li>Falta Tecnología</li>';
             if ($missing_nivel) echo '<li>Falta Nivel de Complejidad</li>';
             if ($missing_eje) echo '<li>Falta Eje Estratégico</li>';
             if ($missing_seg) echo '<li>Falta Segmentación</li>';
             if ($missing_int) echo '<li>Falta Intención</li>';
             echo '</ul>';
             echo '</div>';
        }
        
        echo '<div style="padding: 10px; margin: 10px; background: #fff; border: 1px solid #ddd;">';
        echo '<p><strong>Procesando:</strong> ID ' . $post_id . ' - ' . esc_html($post_title) . '</p>';
        
        // Obtener categorías y etiquetas para mostrar en debug
        $categorias = get_the_category($post_id);
        $etiquetas = get_the_tags($post_id);
        $categorias_nombres = array();
        $etiquetas_nombres = array();
        
        if (!empty($categorias) && !is_wp_error($categorias)) {
            foreach ($categorias as $categoria) {
                $categorias_nombres[] = $categoria->name;
            }
        }
        if (!empty($etiquetas) && !is_wp_error($etiquetas)) {
            foreach ($etiquetas as $etiqueta) {
                $etiquetas_nombres[] = $etiqueta->name;
            }
        }
        
        if (!empty($categorias_nombres)) {
            echo '<p><strong>Categorías:</strong> ' . esc_html(implode(', ', $categorias_nombres)) . '</p>';
        }
        if (!empty($etiquetas_nombres)) {
            echo '<p><strong>Etiquetas:</strong> ' . esc_html(implode(', ', $etiquetas_nombres)) . '</p>';
        }
        
        // Analizar post completo
        if (function_exists('analizar_post_completo_para_taxonomias')) {
            $sugerencias = analizar_post_completo_para_taxonomias($post_id, $api_key);
        } else {
            $sugerencias = false;
        }
        
        // Debug: mostrar las sugerencias recibidas
        echo '<div style="padding: 10px; margin: 10px; background: #fff3cd; border: 1px solid #ffc107;">';
        echo '<p><strong>Debug - Sugerencias recibidas:</strong></p>';
        echo '<pre style="background: #fff; padding: 10px; font-size: 11px; max-height: 200px; overflow-y: auto;">';
        echo esc_html(print_r($sugerencias, true));
        echo '</pre>';
        echo '</div>';
        
        // Array para almacenar lo que se asignó
        $asignaciones_realizadas = array();
        
        if ($sugerencias && is_array($sugerencias)) {
            // Función auxiliar para extraer IDs de términos con MATCH FUZZY MEJORADO
            $extraer_ids = function($terms, $taxonomy = '') {
                $ids = array();
                if (!is_array($terms)) {
                    $terms = array($terms);
                }
                
                foreach ($terms as $term) {
                    if (empty($term)) continue;
                    
                    if (is_object($term)) {
                        // Si es un objeto WP_Term o similar
                        if (isset($term->term_id)) $ids[] = intval($term->term_id);
                        elseif (isset($term->ID)) $ids[] = intval($term->ID);
                        elseif (isset($term->id)) $ids[] = intval($term->id);
                    } elseif (is_array($term)) {
                        if (isset($term['id'])) $ids[] = intval($term['id']);
                        elseif (isset($term['term_id'])) $ids[] = intval($term['term_id']);
                        elseif (isset($term['ID'])) $ids[] = intval($term['ID']);
                        elseif (count($term) == 1 && is_numeric(reset($term))) $ids[] = intval(reset($term));
                    } elseif (is_numeric($term)) {
                        $ids[] = intval($term);
                    } elseif (is_string($term) && !empty($taxonomy)) {
                        // 1. Busqueda exacta por nombre
                        $term_obj = get_term_by('name', $term, $taxonomy);
                        
                        // 2. Busqueda por slug
                        if (!$term_obj || is_wp_error($term_obj)) {
                            $term_obj = get_term_by('slug', sanitize_title($term), $taxonomy);
                        }
                        
                        // 3. Busqueda Fuzzy (Aproximada) - IMPORTANTE para Tiempo
                        if ((!$term_obj || is_wp_error($term_obj))) {
                            $all_terms = get_terms(array(
                                'taxonomy' => $taxonomy,
                                'hide_empty' => false
                            ));
                            
                            if (!is_wp_error($all_terms)) {
                                $best_match = null;
                                // Limpieza simple del término buscado (quitar espacios extra, minúsculas)
                                $search_clean = mb_strtolower(trim($term));
                                
                                foreach ($all_terms as $t) {
                                    $t_name_clean = mb_strtolower(trim($t->name));
                                    
                                    // Coincidencia exacta insensible a mayúsculas
                                    if ($search_clean === $t_name_clean) {
                                        $best_match = $t;
                                        break;
                                    }
                                    
                                    // Coincidencia parcial: "5 min" en "5 minutos" o viceversa
                                    // Solo si la longitud de la cadena es suficiente para evitar falsos positivos
                                    if (strlen($search_clean) > 2) {
                                        if (strpos($t_name_clean, $search_clean) !== false || strpos($search_clean, $t_name_clean) !== false) {
                                            $best_match = $t;
                                            // No hacemos break aquí para buscar mejor coincidencia? 
                                            // Por ahora nos quedamos con la primera que encontremos para simplicidad
                                            break; 
                                        }
                                    }
                                }
                                
                                if ($best_match) {
                                    $term_obj = $best_match;
                                    echo '<p style="color: purple; font-size: 0.9em;">ℹ Coincidencia aproximada: "' . esc_html($term) . '" &to; "' . esc_html($term_obj->name) . '"</p>';
                                }
                            }
                        }
                        
                        if ($term_obj && !is_wp_error($term_obj)) {
                            $ids[] = intval($term_obj->term_id);
                        } else {
                            echo '<p style="color: red; font-size: 0.9em;">✗ No se encontró término para: "' . esc_html($term) . '" en ' . $taxonomy . '</p>';
                        }
                    }
                }
                return array_unique(array_filter($ids));
            };
            
            // Función auxiliar para agregar padres
            $agregar_padres = function($term_ids, $taxonomy) {
                $ids_completos = $term_ids;
                $procesados = array();
                
                $obtener_ancestros = function($term_id, $taxonomy) use (&$obtener_ancestros, &$procesados) {
                    if (in_array($term_id, $procesados)) return array();
                    $procesados[] = $term_id;
                    
                    $term = get_term($term_id, $taxonomy);
                    if (!$term || is_wp_error($term)) return array();
                    
                    $ancestros = array();
                    if ($term->parent > 0) {
                        $ancestros[] = $term->parent;
                        $ancestros_padre = $obtener_ancestros($term->parent, $taxonomy);
                        $ancestros = array_merge($ancestros, $ancestros_padre);
                    }
                    return $ancestros;
                };
                
                foreach ($term_ids as $term_id) {
                    $ancestros = $obtener_ancestros($term_id, $taxonomy);
                    if (!empty($ancestros)) {
                        $ids_completos = array_merge($ids_completos, $ancestros);
                    }
                }
                return array_unique(array_filter($ids_completos));
            };
            
            // Asignar tecnología
            if (!empty($sugerencias['tecnologia'])) {
                // Solo asignar si NO tiene términos previamente (para no sobrescribir)
                if (empty($tecnologia_terms)) {
                    $tecnologia_ids = $extraer_ids($sugerencias['tecnologia'], 'tecnologia');
                    if (!empty($tecnologia_ids)) {
                        $tecnologia_ids_completos = $agregar_padres($tecnologia_ids, 'tecnologia');
                        $resultado = wp_set_post_terms($post_id, $tecnologia_ids_completos, 'tecnologia', false);
                        
                        if (is_wp_error($resultado)) {
                             echo '<p style="color: red;">✗ Error WP al asignar tecnología: ' . $resultado->get_error_message() . '</p>';
                        } else {
                             $asignaciones_realizadas['tecnologia'] = $tecnologia_ids_completos;
                             echo '<p style="color: blue;">✓ Tecnología asignada correctamente. IDs: ' . implode(', ', $tecnologia_ids_completos) . '</p>';
                        }
                    }
                } else {
                    echo '<p style="color: gray;">⚠ Tecnologías ya existentes. No se sobrescribe.</p>';
                }
            }
            
            // Asignar nivel de complejidad
            if (!empty($sugerencias['nivel_de_complejidad'])) {
                if (empty($nivel_terms)) {
                    $nivel_ids = $extraer_ids($sugerencias['nivel_de_complejidad'], 'nivel-de-complejidad');
                    if (!empty($nivel_ids)) {
                        $nivel_ids_completos = $agregar_padres($nivel_ids, 'nivel-de-complejidad');
                        wp_set_post_terms($post_id, $nivel_ids_completos, 'nivel-de-complejidad', false);
                        $asignaciones_realizadas['nivel_de_complejidad'] = $nivel_ids_completos;
                    }
                } else {
                     echo '<p style="color: gray;">⚠ Nivel ya existente. No se sobrescribe.</p>';
                }
            }
            
            // Asignar eje estratégico
            if (!empty($sugerencias['eje_estrategico'])) {
                if (empty($eje_terms)) {
                    $eje_ids = $extraer_ids($sugerencias['eje_estrategico'], 'eje-estrategico');
                    if (!empty($eje_ids)) {
                        $eje_ids_completos = $agregar_padres($eje_ids, 'eje-estrategico');
                        wp_set_post_terms($post_id, $eje_ids_completos, 'eje-estrategico', false);
                        $asignaciones_realizadas['eje_estrategico'] = $eje_ids_completos;
                    }
                } else {
                    echo '<p style="color: gray;">⚠ Eje ya existente. No se sobrescribe.</p>';
                }
            }
            
            // Asignar tiempo estimado de consumo - CON DEBUG ADICIONAL
            if (isset($sugerencias['tiempo_estimado_de_consumo'])) {
                // Chequear variantes de nombres que la IA podría usar
                $tiempo_val = $sugerencias['tiempo_estimado_de_consumo'];
                
                echo '<p><strong>Analizando Tiempo Estimado:</strong> Valor original: ' . esc_html(print_r($tiempo_val, true)) . '</p>';
                
                $tiempo_ids = $extraer_ids($tiempo_val, 'tiempo-estimado-de-consumo');
                
                if (!empty($tiempo_ids)) {
                    $tiempo_ids_completos = $agregar_padres($tiempo_ids, 'tiempo-estimado-de-consumo');
                    $resultado = wp_set_post_terms($post_id, $tiempo_ids_completos, 'tiempo-estimado-de-consumo', false);
                    
                    if (is_wp_error($resultado)) {
                        echo '<p style="color: red;">✗ Error WP al asignar tiempo: ' . $resultado->get_error_message() . '</p>';
                    } else {
                        $asignaciones_realizadas['tiempo_estimado_de_consumo'] = $tiempo_ids_completos;
                        echo '<p style="color: blue;">✓ Tiempo estimado asignado correctamente. IDs: ' . implode(', ', $tiempo_ids_completos) . '</p>';
                    }
                } else {
                     echo '<p style="color: orange;">⚠ La IA devolvió vacío. Intentando cálculo manual...</p>';
                     
                     // CÁLCULO MANUAL (Fallback)
                     $content_post = get_post($post_id);
                     $content = $content_post->post_content;
                     $word_count = str_word_count(strip_tags($content));
                     $reading_time = ceil($word_count / 200); // Minutos estimados
                     
                     $term_to_assign = '';
                     // Ajuste de rangos según los slugs reales existentes en la web
                     if ($reading_time < 5) {
                         $term_to_assign = '5-min'; 
                     } elseif ($reading_time >= 5 && $reading_time <= 15) {
                         $term_to_assign = '5-15-min';
                     } elseif ($reading_time > 15 && $reading_time <= 30) {
                         $term_to_assign = '15-30-min';
                     } else {
                         $term_to_assign = '30-min';
                     }
                     
                     echo '<p>Calculado: ' . $reading_time . ' min (' . $word_count . ' palabras). Buscando slug: "<strong>' . $term_to_assign . '</strong>"</p>';
                     
                     // Usar la misma función de extracción que ya maneja búsqueda exacta y slug
                     $manual_ids = $extraer_ids($term_to_assign, 'tiempo-estimado-de-consumo');
                     
                     if (!empty($manual_ids)) {
                        $manual_ids_completos = $agregar_padres($manual_ids, 'tiempo-estimado-de-consumo');
                        wp_set_post_terms($post_id, $manual_ids_completos, 'tiempo-estimado-de-consumo', false);
                        $asignaciones_realizadas['tiempo_estimado_de_consumo'] = $manual_ids_completos;
                        echo '<p style="color: blue;"><strong>✓ Tiempo asignado MANUALMENTE:</strong> ' . $term_to_assign . '</p>';
                     } else {
                         echo '<p style="color: red;">✗ No se encontró el término manual "' . $term_to_assign . '" en la taxonomía.</p>';
                     }
                }
            } else {
                echo '<p style="color: red;">⚠ La IA NO devolvió la clave "tiempo_estimado_de_consumo" en el JSON.</p>';
            }
            
            // Asignar segmentación de usuarios
            if (!empty($sugerencias['segmentacion_de_usuarios'])) {
                if (empty($segmentacion)) {
                    update_field('segmentacion_de_usuarios', $sugerencias['segmentacion_de_usuarios'], $post_id);
                    $asignaciones_realizadas['segmentacion_de_usuarios'] = $sugerencias['segmentacion_de_usuarios'];
                }
            }
            
            // Asignar intención de usuario
            if (!empty($sugerencias['intencion_de_usuario'])) {
                if (empty($intencion)) {
                    update_field('intencion_de_usuario', $sugerencias['intencion_de_usuario'], $post_id);
                    $asignaciones_realizadas['intencion_de_usuario'] = $sugerencias['intencion_de_usuario'];
                }
            }
            
            // Resultado final del post
            if (!empty($asignaciones_realizadas)) {
                echo '<p style="color: green;"><strong>✓ Actualizado con ' . count($asignaciones_realizadas) . ' campos</strong></p>';
            } else {
                echo '<p style="color: orange;"><strong>⚠ No se realizaron asignaciones</strong></p>';
            }
            
        } else {
            echo '<p style="color: red;"><strong>⚠ Error: No hay sugerencias válidas de la IA.</strong></p>';
        }
        
        echo '</div>'; // Fin post container
    }
    
    wp_reset_postdata();
    
} else {
    echo '<p>No hay posts para procesar.</p>';
}
?>

<?php get_footer(); ?>