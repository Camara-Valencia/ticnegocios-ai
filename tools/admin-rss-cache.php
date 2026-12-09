<?php
/**
 * Script de utilidad para administración de caché RSS
 * 
 * Uso:
 * - Para limpiar caché de feeds fallidos: ?action=clear_failed_feeds
 * - Para ver feeds en caché: ?action=view_failed_feeds
 */

// Verificar que sea llamada por administrador
if (!defined('ABSPATH')) {
    require_once('../../../wp-load.php');
}

if (!current_user_can('manage_options')) {
    wp_die('Acceso denegado');
}

$action = isset($_GET['action']) ? $_GET['action'] : '';

switch ($action) {
    case 'clear_failed_feeds':
        delete_transient('failed_rss_feeds');
        echo json_encode(array(
            'success' => true,
            'message' => 'Caché de feeds fallidos limpiado correctamente'
        ));
        break;
    
    case 'view_failed_feeds':
        $failed_feeds = get_transient('failed_rss_feeds');
        if (!$failed_feeds) {
            echo json_encode(array(
                'success' => true,
                'feeds' => array(),
                'message' => 'No hay feeds en caché de fallos'
            ));
        } else {
            $feeds_info = array();
            foreach ($failed_feeds as $url => $expiry) {
                $feeds_info[] = array(
                    'url' => $url,
                    'expiry' => date('Y-m-d H:i:s', $expiry),
                    'time_remaining' => human_time_diff(time(), $expiry)
                );
            }
            echo json_encode(array(
                'success' => true,
                'feeds' => $feeds_info,
                'total' => count($feeds_info)
            ));
        }
        break;
    
    default:
        echo json_encode(array(
            'success' => false,
            'message' => 'Acción no válida. Usa: clear_failed_feeds o view_failed_feeds'
        ));
}
