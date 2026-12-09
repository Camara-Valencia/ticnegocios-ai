<?php
/**
 * Template Name: Partner Full v5
 * Mejoras: CSS externos para imagen_fondo · multi-página para imágenes · filtro post-images
 */

defined( 'ABSPATH' ) || exit;
// [ticn-ia] Solo administradores, y solo tras la confirmación (ver ticnegocios-ia.php → template_include).
if ( ! current_user_can( 'manage_options' ) || ! ticn_ia_plantilla_confirmada( basename( __FILE__ ) ) ) {
	wp_die( 'No tienes permisos para ejecutar este proceso.', '', array( 'response' => 403 ) );
}

get_header('recursos-custom');

$api_key    = ticn_ia_openai_key();
$model      = ticn_ia_modelo_chat();
$max_tokens = 4000;
$web_timeout = 20;

set_time_limit(600);
ini_set('max_execution_time', 600);

require_once ABSPATH . 'wp-admin/includes/media.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/image.php';

// ── Utilidades básicas ────────────────────────────────────────────────────────

function partner_ensure_scheme( string $url ): string {
    return preg_match('/^https?:\/\//i', $url) ? $url : 'https://' . ltrim($url, '/');
}

function partner_fetch_raw_html( string $url, int $timeout = 20 ): string {
    $r = wp_safe_remote_get(partner_ensure_scheme($url), [ // [ticn-ia] safe + verificación TLS
        'timeout'   => $timeout,
        'user-agent'=> 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
        'headers'   => ['Accept' => 'text/html,*/*;q=0.8', 'Accept-Language' => 'es-ES,es;q=0.9'],
    ]);
    return is_wp_error($r) ? '' : wp_remote_retrieve_body($r);
}

function partner_html_to_text( string $html, int $max = 12000 ): string {
    $html = preg_replace(['/<script[^>]*>.*?<\/script>/si','/<style[^>]*>.*?<\/style>/si','/<!--.*?-->/s'], '', $html);
    return mb_substr(trim(preg_replace('/\s+/',' ', strip_tags($html))), 0, $max);
}

function partner_largest_from_srcset( string $srcset ): string {
    $parts = array_map('trim', explode(',', $srcset));
    $best_url = ''; $best_w = 0;
    foreach ($parts as $p) {
        $pieces = preg_split('/\s+/', trim($p));
        $w = (int) rtrim(strtolower($pieces[1] ?? '1w'), 'wx');
        if ($w > $best_w) { $best_w = $w; $best_url = $pieces[0]; }
    }
    return $best_url ?: (explode(' ', trim($parts[0]))[0] ?? '');
}

function partner_strip_wp_size( string $url ): string {
    $url = preg_replace('/(-\d+x\d+)(\.[a-z]{2,5})(\?.*)?$/i', '$2$3', $url);
    return preg_replace('/(-scaled)(\.[a-z]{2,5})(\?.*)?$/i', '$2$3', $url);
}

function partner_resolve_url( string $src, string $origin, string $base ): string {
    $src = trim($src);
    if (empty($src) || strpos($src,'data:') === 0) return '';
    if (strpos($src,'http') === 0) return $src;
    if (strpos($src,'//') === 0) return (strpos($origin,'https') === 0 ? 'https' : 'http') . ':' . $src;
    if (strpos($src,'/') === 0) return rtrim($origin,'/') . $src;
    return rtrim($base,'/') . '/' . $src;
}

function partner_url_is_logo( string $url, string $ctx = '' ): bool {
    return (bool) preg_match('/logo|logotype|brand|favicon|icon[-_]|[-_]icon|sprite|badge|flag|1x1|pixel|tracking|blank/i', $url.' '.$ctx);
}

function partner_url_is_junk( string $url ): bool {
    // 1. Descartar base64 explícito o strings que parecen temporales sin extensión de imagen
    if ( strpos($url, 'data:image') === 0 ) return true;
    if ( preg_match('/\.gif(\?|#|$)|loader|preloader|arrow[-_]|btn[-_]|[-_]btn|spinner/i', $url) ) return true;
    
    // 2. Descartar rutas de Wordpress que terminan en hashes largos / sin extensión válida
    $path = parse_url($url, PHP_URL_PATH);
    if ( !empty($path) ) {
        if ( ! preg_match('/\.(jpe?g|png|webp|avif|svg)$/i', $path) ) {
            // Si no tiene extensión conocida en la ruta, lo tratamos como junk a menos que sea algo muy específico
            return true;
        }
    }
    return false;
}

function partner_is_post_image( string $url ): bool {
    $path = strtolower(parse_url($url, PHP_URL_PATH) ?? '');
    return (bool) preg_match('#/(blog|noticias|news|post|proyecto|project|case|caso|evento|event|portfolio-item|work|articulo)/#i', $path);
}

// Extrae email y teléfono principales desde el HTML de las páginas rastreadas.
// Prioriza: mailto: y tel: links (más confiables) antes que regex en texto.
function partner_extract_contact_info( array $html_pages ): array {
    $email = '';
    $phone = '';

    // Palabras que indican que NO es un email de contacto general
    $skip_email_pat = '/privacy|legal|dpo|rgpd|gdpr|support@|noreply|no-reply|info@wp|webmaster|postmaster/i';

    foreach ( $html_pages as $html ) {
        if ( empty($html) ) continue;

        // 1. Email desde mailto: links
        if ( ! $email ) {
            preg_match_all( '/href=["\']mailto:([^"\' <>?]+)["\'][^>]*>/i', $html, $mm );
            foreach ( $mm[1] ?? [] as $candidate ) {
                $candidate = strtolower( trim( $candidate ) );
                if ( filter_var( $candidate, FILTER_VALIDATE_EMAIL ) && ! preg_match( $skip_email_pat, $candidate ) ) {
                    $email = $candidate;
                    break;
                }
            }
        }

        // 2. Teléfono desde tel: links
        if ( ! $phone ) {
            preg_match_all( '/href=["\']tel:([^"\' <>]+)["\'][^>]*>/i', $html, $tm );
            foreach ( $tm[1] ?? [] as $candidate ) {
                $candidate = trim( $candidate );
                // Debe tener al menos 7 dígitos
                if ( preg_match( '/[\d]{7,}/', $candidate ) ) {
                    $phone = $candidate;
                    break;
                }
            }
        }

        if ( $email && $phone ) break;
    }

    // 3. Fallback: buscar email en texto plano si no se encontró en mailto:
    if ( ! $email ) {
        foreach ( $html_pages as $html ) {
            if ( preg_match( '/\b([a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,})\b/', $html, $m ) ) {
                $candidate = strtolower( trim( $m[1] ) );
                if ( filter_var( $candidate, FILTER_VALIDATE_EMAIL ) && ! preg_match( $skip_email_pat, $candidate ) ) {
                    $email = $candidate;
                    break;
                }
            }
        }
    }

    // 4. Fallback: buscar teléfono en texto plano con formatos internacionales
    if ( ! $phone ) {
        $phone_pat = '/(?:telefono|teléfono|tel|phone|contact|contacto|llama|call)?\s*(?:\+?\d[\d\s\-\.]{6,18}\d)/i';
        foreach ( $html_pages as $html ) {
            // Buscar cerca de palabras clave de contacto
            if ( preg_match_all( $phone_pat, strip_tags( $html ), $pm ) ) {
                foreach ( $pm[0] as $raw ) {
                    $digits = preg_replace( '/[^\d+]/', '', $raw );
                    if ( strlen( $digits ) >= 7 && strlen( $digits ) <= 15 ) {
                        $phone = trim( preg_replace( '/[^\d\s\+\-\.\(\)]/', '', $raw ) );
                        break 2;
                    }
                }
            }
        }
    }

    return [ 'email' => $email, 'phone' => $phone ];
}

// ── CSS externos: busca background-image en stylesheets del mismo dominio ─────

function partner_fetch_css_bg_images( string $html, string $origin, string $base ): array {
    $found = [];
    preg_match_all('/<link[^>]+rel=["\']stylesheet["\'][^>]+href=["\']([^"\'> ]+)["\']/i', $html, $m1);
    preg_match_all('/<link[^>]+href=["\']([^"\'> ]+)["\']\s[^>]+rel=["\']stylesheet["\']/i', $html, $m2);
    $hrefs = array_merge($m1[1]??[], $m2[1]??[]);
    $n = 0;
    foreach ($hrefs as $href) {
        $abs = partner_resolve_url($href, $origin, $base);
        if (!$abs || parse_url($abs, PHP_URL_HOST) !== parse_url($origin, PHP_URL_HOST) || $n>=4) continue;
        $n++;
        $resp = wp_safe_remote_get($abs, ['timeout'=>10]);
        if (is_wp_error($resp)) continue;
        $css = wp_remote_retrieve_body($resp);
        $css_dir = preg_replace('#/[^/]*$#','/',$abs);
        preg_match_all('/background(?:-image)?\s*:\s*url\(["\']?([^"\')\s]+)["\']?\)/i', $css, $bgm);
        foreach ($bgm[1]??[] as $u) {
            if (strpos($u,'http')!==0 && strpos($u,'//')!==0) $u = rtrim($css_dir,'/').'/'.ltrim($u,'/');
            $u = partner_resolve_url($u, $origin, $base);
            if ($u && !partner_url_is_junk($u) && !partner_url_is_logo($u)) $found[] = $u;
        }
    }
    return $found;
}

// ── Páginas de marca desde la navegación ─────────────────────────────────────

function partner_get_brand_pages( string $html, string $base_url ): array {
    $base_url = rtrim(partner_ensure_scheme($base_url),'/');
    $p = wp_parse_url($base_url);
    $origin = ($p['scheme']??'https').'://'.($p['host']??'');

    $brand_kw = ['about','nosotros','quienes','empresa','company','servicios','services',
                 'soluciones','solutions','equipo','team','contacto','contact',
                 'historia','vision','mision','portafolio','portfolio','productos','clients','clientes'];
    $skip_kw  = ['blog','noticias','news','articulo','article','proyecto','project',
                 'case','caso','evento','event','categoria','category','tag','autor',
                 'archive','feed','rss','wp-admin','wp-login','comment','search','buscar'];

    $search = $html;
    if (preg_match('#(<(?:nav|header)[^>]*>.*?</(?:nav|header)>)#si', $html, $nm)) $search = $nm[1];

    preg_match_all('#href=["\']([^"\'<> ]+)["\']#i', $search, $lm);
    $brand=[];$other=[];$seen=[$base_url=>1,$base_url.'/'=>1];

    foreach ($lm[1]??[] as $href) {
        if (preg_match('#^(?:mailto|tel|javascript):#i',$href)||$href[0]==='#') continue;
        $abs = partner_resolve_url($href,$origin,$base_url);
        if (!$abs || wp_parse_url($abs,PHP_URL_HOST) !== wp_parse_url($origin,PHP_URL_HOST)) continue; // [ticn-ia] host exacto
        $abs = preg_replace('/#.*$/','',$abs);
        if (isset($seen[$abs])||empty($abs)) continue;
        $seen[$abs]=1;
        $path = strtolower(parse_url($abs,PHP_URL_PATH)??'');
        $skip=false; foreach($skip_kw as $k){if(strpos($path,$k)!==false){$skip=true;break;}} if($skip) continue;
        $is_b=false; foreach($brand_kw as $k){if(strpos($path,$k)!==false){$is_b=true;break;}}
        if ($is_b) $brand[]=$abs; else $other[]=$abs;
    }
    return array_slice(array_unique(array_merge($brand,$other)),0,5);
}

// ── Imagen de fondo hero ──────────────────────────────────────────────────────

function partner_extract_bg_image( string $html, string $base_url ): string {
    if (empty($html)) return '';
    $base_url = rtrim(partner_ensure_scheme($base_url),'/');
    $p = wp_parse_url($base_url);
    $origin = ($p['scheme']??'https').'://'.($p['host']??'');
    $hero = '(?:hero|banner|cover|jumbotron|masthead|bg-image|background|slider|home[-_]section|front|intro|showcase|splash|main-visual)';

    // 1. style inline en tags con clase hero
    if (preg_match_all('/<(?:section|div|header|span)[^>]*class=["\'][^"\']*'.$hero.'[^"\']*["\'][^>]*>/i',$html,$tags)) {
        foreach ($tags[0] as $tag) {
            if (preg_match('/style=["\'][^"\']*background(?:-image)?\s*:\s*url\(["\']?([^"\')\s]+)["\']?\)/i',$tag,$m)) {
                $u = partner_resolve_url($m[1],$origin,$base_url);
                if ($u && !partner_url_is_junk($u) && !partner_url_is_logo($u)) return partner_strip_wp_size($u);
            }
        }
    }

    // 2. <style> interno con clases hero
    preg_match_all('/<style[^>]*>(.*?)<\/style>/si',$html,$sbl);
    foreach ($sbl[1]??[] as $css) {
        if (preg_match_all('/\.(?:'.$hero.')[^{]*\{[^}]*background(?:-image)?\s*:\s*url\(["\']?([^"\')\s]+)["\']?\)/i',$css,$m2)) {
            foreach ($m2[1] as $u) {
                $abs = partner_resolve_url($u,$origin,$base_url);
                if ($abs && !partner_url_is_junk($abs) && !partner_url_is_logo($abs)) return partner_strip_wp_size($abs);
            }
        }
    }

    // 3. data-bg en tags hero
    if (preg_match_all('/<[^>]*class=["\'][^"\']*'.$hero.'[^"\']*["\'][^>]*data-b(?:g|ackground)=["\']([^"\']+)["\']/i',$html,$m3)) {
        foreach ($m3[1] as $u) {
            $abs = partner_resolve_url($u,$origin,$base_url);
            if ($abs && !partner_url_is_junk($abs) && !partner_url_is_logo($abs)) return partner_strip_wp_size($abs);
        }
    }

    // 4. CSS externos (find front.jpg-type images in theme stylesheets)
    $css_bgs = partner_fetch_css_bg_images($html,$origin,$base_url);
    foreach ($css_bgs as $u) {
        if (preg_match('/front|hero|banner|bg|background|cover|slider|home|main|portada/i', basename($u))) return $u;
    }
    foreach ($css_bgs as $u) {
        if (!preg_match('/\d{1,2}x\d{1,2}\.|arrow|bullet|dot\.|check\.|close\.|menu\./i', basename($u))) return $u;
    }

    // 5. Cualquier background-image inline (relativa/absoluta)
    if (preg_match_all('/background(?:-image)?\s*:\s*url\(["\']?((?:https?:)?(?:\/\/|\/)[^"\')\s]+)["\']?\)/i',$html,$m4)) {
        foreach ($m4[1] as $u) {
            $abs = partner_resolve_url($u,$origin,$base_url);
            if ($abs && !partner_url_is_junk($abs) && !partner_url_is_logo($abs)) return partner_strip_wp_size($abs);
        }
    }

    // 6. og:image como último recurso
    foreach (['/<meta[^>]+property=["\']og:image["\'][^>]+content=["\']([^"\']+)["\']/i',
              '/<meta[^>]+content=["\']([^"\']+)["\']\s+property=["\']og:image["\']/i'] as $pat) {
        if (preg_match($pat,$html,$m) && strpos($m[1],'http')===0 && !partner_url_is_junk($m[1]) && !partner_url_is_logo($m[1]))
            return partner_strip_wp_size($m[1]);
    }
    return '';
}

// ── Imágenes de contenido — acepta array de páginas HTML ─────────────────────

function partner_extract_content_images( array $html_pages, string $base_url, int $max = 12 ): array {
    $base_url = rtrim(partner_ensure_scheme($base_url),'/');
    $p = wp_parse_url($base_url);
    $origin = ($p['scheme']??'https').'://'.($p['host']??'');
    $images = [];

    foreach ($html_pages as $i => $html) {
        if (empty($html)) continue;

        // og:image solo de la homepage
        if ($i === 0) {
            foreach (['/<meta[^>]+property=["\']og:image["\'][^>]+content=["\']([^"\']+)["\']/i',
                      '/<meta[^>]+content=["\']([^"\']+)["\']\s+property=["\']og:image["\']/i'] as $pat) {
                if (preg_match($pat,$html,$m) && !partner_url_is_junk($m[1]) && !partner_is_post_image($m[1])) {
                    $images[] = partner_strip_wp_size($m[1]); break;
                }
            }
        }

        // <picture><source srcset>
        preg_match_all('/<source[^>]+srcset=["\']([^"\']+)["\']/i',$html,$sm);
        foreach ($sm[1]??[] as $srcset) {
            $best = partner_largest_from_srcset($srcset);
            if (!$best) continue;
            $abs = partner_resolve_url($best,$origin,$base_url);
            if ($abs && !partner_url_is_junk($abs) && !partner_url_is_logo($abs) && !partner_is_post_image($abs))
                $images[] = partner_strip_wp_size($abs);
            if (count($images) >= $max*3) break;
        }

        // <img>
        preg_match_all('/<img([^>]+)>/i',$html,$itags);
        foreach ($itags[1]??[] as $attrs) {
            $src = '';
            if (preg_match('/srcset=["\']([^"\']+)["\']/i',$attrs,$m))      $src = partner_largest_from_srcset($m[1]);
            if (!$src && preg_match('/data-srcset=["\']([^"\']+)["\']/i',$attrs,$m)) $src = partner_largest_from_srcset($m[1]);
            if (!$src && preg_match('/data-src=["\']([^"\']+)["\']/i',$attrs,$m))    $src = trim($m[1]);
            if (!$src && preg_match('/\bsrc=["\']([^"\']+)["\']/i',$attrs,$m))       $src = trim($m[1]);
            if (!$src) continue;
            preg_match('/(?:alt|class)=["\']([^"\']+)["\']/i',$attrs,$ctx);
            $abs = partner_resolve_url($src,$origin,$base_url);
            if (!$abs || partner_url_is_junk($abs) || partner_url_is_logo($abs,$ctx[1]??'') || partner_is_post_image($abs)) continue;
            $images[] = partner_strip_wp_size($abs);
            if (count($images) >= $max*4) break;
        }

        // CSS background-image inline
        preg_match_all('/background(?:-image)?\s*:\s*url\(["\']?((?:https?:)?(?:\/\/|\/)[^"\')\s]+)["\']?\)/i',$html,$bg);
        foreach ($bg[1]??[] as $u) {
            $abs = partner_resolve_url($u,$origin,$base_url);
            if ($abs && !partner_url_is_junk($abs) && !partner_url_is_logo($abs) && !partner_is_post_image($abs))
                $images[] = partner_strip_wp_size($abs);
            if (count($images) >= $max*4+5) break;
        }
    }

    $seen=[]; $result=[];
    foreach ($images as $img) {
        if (!$img || isset($seen[$img])) continue;
        $seen[$img]=true; $result[]=$img;
        if (count($result)>=$max) break;
    }
    return $result;
}

// ── Video link ────────────────────────────────────────────────────────────────

function partner_extract_video_link( string $html ): ?array {
    if (empty($html)) return null;
    $found = null;

    $pats = [
        '#href=["\']?(https?://(?:www\.)?youtube\.com/watch\?[^"\'<>\s]*v=[\w-]+[^"\'<>\s]*)["\']?#i',
        '#href=["\']?(https?://youtu\.be/[\w-]+[^"\'<>\s]*)["\']?#i',
        '#src=["\']?(https?://(?:www\.)?youtube(?:-nocookie)?\.com/embed/[\w-]+[^"\'<>\s]*)["\']?#i',
        '#href=["\']?(https?://(?:www\.)?vimeo\.com/\d+[^"\'<>\s]*)["\']?#i',
        '#src=["\']?(https?://player\.vimeo\.com/video/\d+[^"\'<>\s]*)["\']?#i',
        '#href=["\']?(https?://[^"\'<>\s]*\.wistia\.(?:com|net)/[^"\'<>\s]+)["\']?#i',
        '#href=["\']?(https?://(?:www\.)?loom\.com/share/[\w-]+[^"\'<>\s]*)["\']?#i',
    ];
    foreach ($pats as $pat) { if (preg_match($pat,$html,$m)){$found=$m[1];break;} }

    if (!$found && preg_match('#data-(?:video[-_]?id|youtube[-_]?id|videoid)=["\']?([\w-]{11})["\']?#i',$html,$m))
        $found='https://www.youtube.com/watch?v='.$m[1];
    if (!$found && preg_match('#data-vimeo-id=["\']?(\d{5,12})["\']?#i',$html,$m))
        $found='https://vimeo.com/'.$m[1];

    if (!$found) {
        preg_match_all('/<script[^>]+type=["\']application\/ld\+json["\'][^>]*>(.*?)<\/script>/si',$html,$jld);
        foreach ($jld[1]??[] as $bl) {
            if (preg_match('#(https?://(?:www\.)?(?:youtube\.com/watch\?[^"\s]*v=[\w-]+|youtu\.be/[\w-]+|youtube\.com/embed/[\w-]+|vimeo\.com/\d+|player\.vimeo\.com/video/\d+))["\s]#i',$bl,$m)){$found=$m[1];break;}
        }
    }

    if (!$found && preg_match('#["\'](?:videoId|video_id|ytVideoId)["\']\s*:\s*["\']?([\w-]{11})["\']?#i',$html,$m))
        $found='https://www.youtube.com/watch?v='.$m[1];
    if (!$found && preg_match('#(?:youtube\.com/(?:watch\?[^"\s]*v=|embed/)|youtu\.be/)([\w-]{11})#i',$html,$m))
        $found='https://www.youtube.com/watch?v='.$m[1];
    if (!$found && preg_match('#(?:vimeo\.com/(?:video/)?)(\d{5,12})#i',$html,$m))
        $found='https://vimeo.com/'.$m[1];

    if (!$found) {
        foreach (['#<meta[^>]+(?:property|name)=["\']og:video["\'][^>]+content=["\']([^"\'<>\s]+)["\']#i',
                  '#<meta[^>]+(?:property|name)=["\']twitter:player["\'][^>]+content=["\']([^"\'<>\s]+)["\']#i'] as $pat) {
            if (preg_match($pat,$html,$m)){$found=$m[1];break;}
        }
    }

    if (!$found) return null;
    if (preg_match('#youtube(?:-nocookie)?\.com/embed/([\w-]+)#i',$found,$yt)) $found='https://www.youtube.com/watch?v='.$yt[1];
    if (preg_match('#player\.vimeo\.com/video/(\d+)#i',$found,$vm)) $found='https://vimeo.com/'.$vm[1];
    return ['url'=>esc_url_raw($found),'title'=>'Ver video','target'=>'_blank'];
}

// ── Sideload image con HEAD validation ───────────────────────────────────────

function partner_sideload_image( string $url, int $post_id, string $desc='' ): int {
    if (empty($url)) return 0;
    if (preg_match('/\.(?:svg|woff2?|ttf|eot|otf)(\?.*)?$/i',$url)) return 0;

    $clean = preg_match('/\.(jpe?g|png|webp|gif|avif)\?/i',$url) ? preg_replace('/\?.*$/','',$url) : $url;

    // 1. Cache: ¿ya existe en la librería de medios?
    foreach ([$clean,$url] as $cu) {
        $ex = get_posts(['post_type'=>'attachment','post_status'=>'inherit','meta_key'=>'_source_url','meta_value'=>$cu,'numberposts'=>1,'fields'=>'ids']);
        if (!empty($ex)) return (int)$ex[0];
    }

    // 2. HEAD pre-check (rápido) — descarta 4xx/5xx y tipos claramente no-imagen.
    //    Pero NO descartamos octet-stream ni Content-Type vacío porque muchos CDNs
    //    devuelven headers incorrectos en HEAD y la imagen es válida.
    $head = wp_safe_remote_head($clean, ['timeout'=>8,'redirection'=>5]);
    if (!is_wp_error($head)) {
        $ct   = wp_remote_retrieve_header($head,'content-type');
        $code = wp_remote_retrieve_response_code($head);
        // Si la URL limpia da 4xx, probar con URL original
        if ($code >= 400 && $clean !== $url) {
            $clean = $url;
            $h2    = wp_safe_remote_head($clean, ['timeout'=>8]);
            if (!is_wp_error($h2)) { $ct = wp_remote_retrieve_header($h2,'content-type'); $code = wp_remote_retrieve_response_code($h2); }
        }
        // Descartar si: error HTTP definitivo O el Content-Type es explícitamente texto/html/video/audio
        if ($code >= 400) return 0;
        if ($ct && preg_match('#^(?:text/|application/(?:javascript|json|xml)|video/|audio/)#i', $ct)) return 0;
    }

    // 3. Descargar
    $id = media_sideload_image($clean, $post_id, $desc, 'id');
    if (is_wp_error($id) && $clean !== $url) $id = media_sideload_image($url, $post_id, $desc, 'id');
    if (is_wp_error($id)) return 0;

    $att_id = (int)$id;

    // 4. Validación POST-DESCARGA: verificar que el archivo existe en disco y es imagen real
    $file = get_attached_file($att_id);
    $valid = false;

    if ($file && file_exists($file) && filesize($file) > 1024) {
        // getimagesize() devuelve false si el archivo no es una imagen válida
        $img_info = @getimagesize($file);
        if ($img_info !== false && $img_info[0] > 0 && $img_info[1] > 0) {
            $valid = true;
        }
    }

    if (!$valid) {
        // Eliminar attachment corrupto/inválido y no añadir a la galería
        wp_delete_attachment($att_id, true);
        return 0;
    }

    update_post_meta($att_id, '_source_url', $clean);
    return $att_id;
}


// ── OpenAI ────────────────────────────────────────────────────────────────────

function partner_call_openai( string $prompt, string $api_key, string $model='gpt-4o-mini', int $max_tokens=4000 ) {
    $body = wp_json_encode(['model'=>$model,'messages'=>[
        ['role'=>'system','content'=>'Eres un asistente experto en marketing digital B2B. Respondes ÚNICAMENTE con JSON válido, sin texto adicional ni bloques markdown.'],
        ['role'=>'user','content'=>$prompt],
    ],'max_tokens'=>$max_tokens,'temperature'=>0.3]);

    $resp = wp_remote_post('https://api.openai.com/v1/chat/completions',['timeout'=>120,'headers'=>['Authorization'=>'Bearer '.$api_key,'Content-Type'=>'application/json'],'body'=>$body]);
    if (is_wp_error($resp)) { echo '<p style="color:red;">✗ OpenAI: '.esc_html($resp->get_error_message()).'</p>'; return false; }

    $data = json_decode(wp_remote_retrieve_body($resp),true);
    // Contabilizar en el límite de tokens (antes no contaba).
    if (!empty($data['usage']['total_tokens']) && function_exists('registrar_consumo_tokens')) { registrar_consumo_tokens($data['usage']['total_tokens']); }
    $raw  = trim($data['choices'][0]['message']['content']??'');
    if (empty($raw)) { echo '<p style="color:red;">✗ Respuesta vacía de la IA.</p>'; return false; }
    $raw  = preg_replace(['/^```(?:json)?\s*/i','/\s*```$/i'],'',$raw);
    $dec  = json_decode($raw,true);
    if (json_last_error()!==JSON_ERROR_NONE) {
        echo '<p style="color:red;">✗ JSON inválido: '.json_last_error_msg().'</p>';
        echo '<pre style="font-size:11px;">'.esc_html($raw).'</pre>';
        return false;
    }
    return $dec;
}

// ── Helpers de partners/prompt/save ──────────────────────────────────────────

function partner_get_all_wp_partners(): array {
    $posts = get_posts(['post_type'=>'partner','posts_per_page'=>-1,'post_status'=>'publish']);
    $map=[];
    foreach ($posts as $p) $map[mb_strtolower(trim($p->post_title))]=$p->ID;
    return $map;
}

function partner_match_brands_to_wp( array $brands, array $wp_map, int $cur_id ): array {
    $matched=[];
    foreach ($brands as $brand) {
        $bc=mb_strtolower(trim($brand)); if(empty($bc)) continue;
        if (isset($wp_map[$bc]) && $wp_map[$bc]!==$cur_id) { $matched[]=$wp_map[$bc]; continue; }
        foreach ($wp_map as $wn=>$wid) {
            if ($wid===$cur_id) continue;
            if (strpos($wn,$bc)!==false||strpos($bc,$wn)!==false) { $matched[]=$wid; break; }
        }
    }
    return array_values(array_unique($matched));
}

function partner_build_prompt( string $name, string $url, string $text, array $wp_map ): string {
    $plist = implode(', ', array_map('ucfirst', array_keys($wp_map)));
    return <<<PROMPT
Analiza la información de la empresa «{$name}» (web: {$url}).

CONTENIDO WEB:
"""
{$text}
"""

PARTNERS EN NUESTRA PLATAFORMA:
{$plist}

Genera JSON con EXACTAMENTE esta estructura:
{
  "descripcion_corta": "Breve descripción general de la marca (máximo 2 párrafos).",
  "seccion_conocenos": {"titulo": "Conoce [Nombre]", "texto_enlace": "Texto sobre el video"},
  "acordeones_numerados": {"titulo": "Sobre [Nombre]", "items": [{"titulo":"Historia","contenido":"<p>...</p>"},{"titulo":"Misión","contenido":"<p>...</p>"},{"titulo":"Propuesta de Valor","contenido":"<p>...</p>"}]},
  "acordeones_con_imagen": {"titulo": "Nuestros Servicios", "items": [{"titulo":"Servicio","texto":"Descripción"}]},
  "partners_mencionados": ["Marca1"]
}

REGLAS: Solo JSON. Idioma ESPAÑOL. acordeones_numerados: 3-5 items. acordeones_con_imagen: 2-4 items. partners_mencionados: [] si no hay.
PROMPT;
}

function partner_save_flexible_content( int $post_id, string $post_title, array $ia, array $att_ids, array $partner_ids, ?array $video ): array {
    $layouts=[]; $saved=[]; $idx=0;

    // galeria_imagenes: solo si hay al menos 2 imágenes reales descargadas
    if ( count($att_ids) >= 2 ) {
        $layouts[]=['acf_fc_layout'=>'galeria_imagenes','imagenes'=>$att_ids];
        $saved[]='galeria_imagenes';
    }

    // seccion_conocenos: SOLO si hay un video encontrado (sin video no tiene sentido)
    if ( $video !== null && !empty($ia['seccion_conocenos']) ) {
        $sc=$ia['seccion_conocenos']; $img=$att_ids[$idx]??''; if($img) $idx++;
        $layouts[]=['acf_fc_layout'=>'seccion_conocenos','titulo'=>sanitize_text_field($sc['titulo']??''),'imagen'=>$img,'enlace'=>$video,'texto_enlace'=>sanitize_text_field($sc['texto_enlace']??'')];
        $saved[]='seccion_conocenos';
    }

    if (!empty($ia['acordeones_numerados'])) {
        $an=$ia['acordeones_numerados']; $items=[];
        foreach ((array)($an['items']??[]) as $it) $items[]=['titulo'=>sanitize_text_field($it['titulo']??''),'contenido'=>wp_kses_post($it['contenido']??'')];
        if ($items) { $layouts[]=['acf_fc_layout'=>'acordeones_numerados','titulo'=>sanitize_text_field($an['titulo']??''),'items'=>$items]; $saved[]='acordeones_numerados'; }
    }

    if (!empty($ia['acordeones_con_imagen'])) {
        $ai=$ia['acordeones_con_imagen']; $items=[]; $img_left=$att_ids[$idx]??''; if($img_left) $idx++;
        foreach ((array)($ai['items']??[]) as $it) {
            $img_it=$att_ids[$idx]??''; if($img_it) $idx++;
            $items[]=['titulo'=>sanitize_text_field($it['titulo']??''),'texto'=>sanitize_textarea_field($it['texto']??''),'imagen'=>$img_it];
        }
        if ($items) { $layouts[]=['acf_fc_layout'=>'acordeones_con_imagen','imagen_izquierda'=>$img_left,'titulo'=>sanitize_text_field($ai['titulo']??'Nuestros Servicios'),'items'=>$items]; $saved[]='acordeones_con_imagen'; }
    }

    if (!empty($partner_ids)) {
        $rows=[]; foreach($partner_ids as $pid) $rows[]=['partner'=>(int)$pid];
        $layouts[]=['acf_fc_layout'=>'partners_layout','titulo'=>'Marcas que confían en <strong>'.esc_html($post_title).'</strong>','partners'=>$rows];
        $saved[]='partners_layout';
    }

    $layouts[]=['acf_fc_layout'=>'recursos_proveedor','titulo'=>'Recursos del proveedor']; $saved[]='recursos_proveedor';

    $ok = update_field('proveedor_flexible_content',$layouts,$post_id);
    return ['exito'=>$ok!==false,'guardados'=>$saved,'total'=>count($layouts)];
}

// ═══════════════════════════════════════════════════════════════════════════════
// QUERY — ⚠ MODO PRUEBA: 1 partner
// ═══════════════════════════════════════════════════════════════════════════════
$args=['post_type'=>'partner','posts_per_page'=>-1,'post_status'=>'publish','orderby'=>'ID','order'=>'ASC'];
// Para un partner específico: $args['p'] = 1234;

$query           = new WP_Query($args);
$procesados      = [];
$wp_partners_map = partner_get_all_wp_partners();

if ($query->have_posts()) {
    $primer     = $query->posts[0];
    $primer_web = get_field('partner_web',$primer->ID);

    echo '<div style="padding:20px;background:#1a1a2e;color:#e0e0e0;margin:20px;border-radius:8px;">';
    echo '<h2 style="color:#00d4ff;margin:0 0 6px;">🤖 Partner Full v5 — Multi-página + CSS externos <span style="font-size:.55em;background:#ffc107;color:#000;padding:2px 8px;border-radius:12px;vertical-align:middle;">PRUEBA</span></h2>';
    echo '<p style="margin:0;color:#aaa;font-size:.8em;">CSS externos para fondo · Rastreo páginas de marca · Filtro imágenes de posts</p></div>';

    echo '<div style="padding:16px 20px;background:#fff3cd;border-left:6px solid #ffc107;margin:0 20px 20px;border-radius:0 6px 6px 0;">';
    echo '<p style="margin:0 0 4px;font-weight:bold;">🔍 Partner seleccionado:</p>';
    echo '<p style="margin:0;font-size:1.2em;color:#333;">📌 <strong>'.esc_html($primer->post_title).'</strong> <span style="color:#999;font-size:.8em;">(ID: '.$primer->ID.')</span></p>';
    if ($primer_web) echo '<p style="margin:4px 0 0;color:#555;font-size:.9em;">🌐 <a href="'.esc_url(partner_ensure_scheme($primer_web)).'" target="_blank">'.esc_html($primer_web).'</a></p>';
    echo '</div>';

    while ($query->have_posts()) {
        $query->the_post();
        $post_id    = get_the_ID();
        $post_title = get_the_title();
        $partner_web= get_field('partner_web',$post_id);

        echo '<div style="padding:16px;margin:16px 20px;background:#fff;border:2px solid #e0e0e0;border-radius:8px;box-shadow:0 2px 6px rgba(0,0,0,.07);">';
        echo '<h3 style="margin:0 0 10px;color:#1a1a2e;border-bottom:2px solid #f0f0f0;padding-bottom:8px;">🏢 '.esc_html($post_title).' <small style="color:#aaa;">(ID: '.$post_id.')</small></h3>';

        $existing = get_field('proveedor_flexible_content',$post_id);
        if (!empty($existing) && is_array($existing)) {
            echo '<div style="padding:10px;background:#d4edda;border:1px solid #28a745;border-radius:4px;"><p style="margin:0;color:#155724;">⏭ <strong>Omitido:</strong> Ya tiene '.count($existing).' layout(s).</p></div></div>';
            $procesados[]=['ID'=>$post_id,'estado'=>'omitido']; continue;
        }
        if (empty($partner_web)) {
            echo '<div style="padding:10px;background:#fff3cd;border:1px solid #ffc107;border-radius:4px;"><p style="margin:0;color:#856404;">⚠ Sin <code>partner_web</code>.</p></div></div>';
            $procesados[]=['ID'=>$post_id,'estado'=>'saltado']; continue;
        }

        echo '<p style="margin:4px 0 8px;color:#555;font-size:.9em;">🌐 <a href="'.esc_url(partner_ensure_scheme($partner_web)).'" target="_blank">'.esc_html($partner_web).'</a></p>';

        // PASO 1 — Homepage + páginas de marca
        echo '<p style="margin:8px 0 2px;color:#555;font-size:.9em;font-weight:bold;">⬇ PASO 1 — Descargando homepage + páginas de marca...</p>';
        $raw_html = partner_fetch_raw_html($partner_web,$web_timeout);
        if (empty($raw_html)) {
            echo '<div style="padding:10px;background:#f8d7da;border:1px solid #dc3545;border-radius:4px;"><p style="margin:0;color:#721c24;">✗ No se pudo obtener HTML.</p></div></div>';
            $procesados[]=['ID'=>$post_id,'estado'=>'error','razon'=>'fetch falló']; continue;
        }
        echo '<p style="margin:0 0 4px;color:#28a745;font-size:.85em;">✓ Homepage ('.number_format(strlen($raw_html)).' bytes)</p>';

        $brand_urls = partner_get_brand_pages($raw_html,$partner_web);
        $all_htmls  = [$raw_html];

        echo '<details style="margin:2px 0 8px;"><summary style="cursor:pointer;color:#777;font-size:.85em;">🔗 '.count($brand_urls).' páginas de marca encontradas...</summary>';
        echo '<ul style="margin:4px 0;padding-left:22px;font-size:.8em;color:#555;">';
        foreach ($brand_urls as $bp_url) {
            echo '<li><a href="'.esc_url($bp_url).'" target="_blank" style="word-break:break-all;">'.esc_html($bp_url).'</a>';
            $bp_html = partner_fetch_raw_html($bp_url,$web_timeout);
            if ($bp_html) { $all_htmls[]=$bp_html; echo ' ✓ ('.number_format(strlen($bp_html)).' bytes)'; }
            else echo ' ✗';
            echo '</li>';
        }
        echo '</ul></details>';
        echo '<p style="margin:0 0 6px;color:#28a745;font-size:.85em;">✓ <strong>'.count($all_htmls).' páginas</strong> para extracción de imágenes.</p>';

        // PASO 2 — Imagen de fondo (CSS externos incluidos)
        echo '<p style="margin:8px 0 2px;color:#555;font-size:.9em;font-weight:bold;">🏔 PASO 2 — Buscando imagen de fondo (CSS externos + inline)...</p>';
        $bg_url    = partner_extract_bg_image($raw_html,$partner_web);
        $bg_att_id = 0;
        if ($bg_url) {
            echo '<p style="margin:2px 0 4px;color:#28a745;font-size:.85em;">✓ <a href="'.esc_url($bg_url).'" target="_blank" style="word-break:break-all;">'.esc_html(mb_substr($bg_url,0,120)).'</a></p>';
            $bg_att_id = partner_sideload_image($bg_url,$post_id,$post_title.' — fondo');
        } else {
            echo '<p style="margin:2px 0 4px;color:#999;font-size:.85em;">ℹ No se encontró imagen hero/bg; usará primera imagen de contenido como fallback.</p>';
        }

        // PASO 3 — Video (busca en todas las páginas)
        echo '<p style="margin:8px 0 2px;color:#555;font-size:.9em;font-weight:bold;">🎬 PASO 3 — Buscando video (YouTube / Vimeo)...</p>';
        $video_link = null;
        foreach ($all_htmls as $vhtml) { $video_link=partner_extract_video_link($vhtml); if($video_link) break; }
        if ($video_link) {
            echo '<div style="padding:8px 12px;background:#e3f2fd;border:1px solid #2196f3;border-radius:4px;margin:4px 0 8px;">';
            echo '<p style="margin:0;color:#1565c0;font-size:.9em;">🎬 <a href="'.esc_url($video_link['url']).'" target="_blank">'.esc_html($video_link['url']).'</a></p></div>';
        } else {
            echo '<p style="margin:2px 0 8px;color:#999;font-size:.85em;">ℹ No se encontró video.</p>';
        }

        // PASO 4 — Imágenes de contenido (multi-página, sin posts)
        echo '<p style="margin:8px 0 2px;color:#555;font-size:.9em;font-weight:bold;">🖼 PASO 4 — Imágenes de páginas de marca (sin posts/noticias)...</p>';
        $content_urls = partner_extract_content_images($all_htmls,$partner_web,12);

        echo '<details style="margin:4px 0 8px;"><summary style="cursor:pointer;color:#777;font-size:.85em;">Ver '.count($content_urls).' URLs candidatas...</summary>';
        echo '<ol style="margin:4px 0;padding-left:24px;font-size:.8em;color:#555;">';
        foreach ($content_urls as $iu) echo '<li><a href="'.esc_url($iu).'" target="_blank" style="word-break:break-all;">'.esc_html($iu).'</a></li>';
        echo '</ol></details>';

        $all_att_ids=[];
        foreach ($content_urls as $ii=>$img_url) {
            echo '<p style="margin:1px 0;color:#777;font-size:.8em;">⬇ ['.($ii+1).'] '.esc_html(mb_substr($img_url,0,90)).'</p>';
            $att = partner_sideload_image($img_url,$post_id,$post_title.' #'.($ii+1));
            if ($att>0) {
                $all_att_ids[]=$att;
                $th = wp_get_attachment_image_src($att,'thumbnail');
                echo '<p style="margin:0 0 2px;color:#28a745;font-size:.8em;">✓ ID:'.$att.($th?' <img src="'.esc_url($th[0]).'" style="height:36px;vertical-align:middle;border-radius:3px;"> ('.$th[1].'×'.$th[2].'px)':'').'</p>';
            } else echo '<p style="margin:0 0 2px;color:#dc3545;font-size:.8em;">✗ Falló.</p>';
        }
        echo '<p style="margin:4px 0 8px;font-size:.85em;"><strong>'.count($all_att_ids).' imagen(es) guardadas.</strong></p>';

        // PASO 5 — imagen_fondo: SOLO si se encontró una imagen hero/bg real (sin fallback)
        if (empty(get_field('imagen_fondo',$post_id))) {
            if ( $bg_att_id > 0 ) {
                update_field('imagen_fondo',$bg_att_id,$post_id);
                $th = wp_get_attachment_image_src($bg_att_id,'medium');
                echo '<div style="padding:8px 12px;background:#e8f5e9;border:1px solid #4caf50;border-radius:4px;margin:4px 0 10px;">';
                echo '<p style="margin:0;color:#2e7d32;font-size:.9em;">🏔 <strong>imagen_fondo</strong> ← imagen hero/bg detectada en CSS (ID:'.$bg_att_id.')'.($th?' <img src="'.esc_url($th[0]).'" style="height:50px;vertical-align:middle;border-radius:3px;margin-left:6px;">':'').'</p></div>';
            } else {
                echo '<p style="margin:4px 0 8px;color:#999;font-size:.85em;">ℹ No se detectó imagen hero/bg específica — <code>imagen_fondo</code> no se asigna (sin fallback).</p>';
            }
        } else echo '<p style="margin:4px 0 8px;color:#aaa;font-size:.85em;">ℹ <code>imagen_fondo</code> ya tenía valor.</p>';

        // PASO 5b — Email y Teléfono (solo si los campos están vacíos)
        echo '<p style="margin:8px 0 2px;color:#555;font-size:.9em;font-weight:bold;">📞 PASO 5b — Extrayendo email y teléfono de contacto...</p>';
        $contact_info = partner_extract_contact_info( $all_htmls );

        $current_email = get_field( 'email', $post_id );
        $current_phone = get_field( 'telefono', $post_id );

        echo '<div style="padding:8px 12px;background:#f3e5f5;border:1px solid #9c27b0;border-radius:4px;margin:4px 0 8px;">';

        // Email
        if ( empty( $current_email ) && ! empty( $contact_info['email'] ) ) {
            update_field( 'email', sanitize_email( $contact_info['email'] ), $post_id );
            echo '<p style="margin:0 0 4px;color:#6a1b9a;font-size:.9em;">✉ <strong>email</strong> guardado: <code>'.esc_html($contact_info['email']).'</code></p>';
        } elseif ( ! empty( $current_email ) ) {
            echo '<p style="margin:0 0 4px;color:#aaa;font-size:.85em;">ℹ email ya tenía valor: <code>'.esc_html($current_email).'</code> — no se sobrescribe.</p>';
        } else {
            echo '<p style="margin:0 0 4px;color:#999;font-size:.85em;">ℹ No se encontró email de contacto.</p>';
        }

        // Teléfono
        if ( empty( $current_phone ) && ! empty( $contact_info['phone'] ) ) {
            update_field( 'telefono', sanitize_text_field( $contact_info['phone'] ), $post_id );
            echo '<p style="margin:0;color:#6a1b9a;font-size:.9em;">📞 <strong>telefono</strong> guardado: <code>'.esc_html($contact_info['phone']).'</code></p>';
        } elseif ( ! empty( $current_phone ) ) {
            echo '<p style="margin:0;color:#aaa;font-size:.85em;">ℹ telefono ya tenía valor: <code>'.esc_html($current_phone).'</code> — no se sobrescribe.</p>';
        } else {
            echo '<p style="margin:0;color:#999;font-size:.85em;">ℹ No se encontró teléfono de contacto.</p>';
        }

        echo '</div>';

        // PASO 6 — IA
        echo '<p style="margin:8px 0 2px;color:#555;font-size:.9em;font-weight:bold;">🤖 PASO 6 — Analizando con IA...</p>';
        $web_text  = partner_html_to_text($raw_html);
        $prompt    = partner_build_prompt($post_title,$partner_web,$web_text,$wp_partners_map);
        $ia_result = partner_call_openai($prompt,$api_key,$model,$max_tokens);

        echo '<details style="margin:4px 0 8px;"><summary style="cursor:pointer;color:#777;font-size:.85em;">Ver JSON de la IA...</summary>';
        echo '<pre style="background:#fffde7;padding:10px;font-size:10px;max-height:250px;overflow-y:auto;border:1px solid #ffc107;margin:4px 0;border-radius:4px;">'.esc_html(json_encode($ia_result,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)).'</pre></details>';

        if (empty($ia_result)||!is_array($ia_result)) {
            echo '<div style="padding:10px;background:#f8d7da;border:1px solid #dc3545;border-radius:4px;"><p style="margin:0;color:#721c24;">✗ IA no devolvió JSON válido.</p></div></div>';
            $procesados[]=['ID'=>$post_id,'estado'=>'error','razon'=>'IA falló']; continue;
        }

        // PASO 7 — Marcas → partners WP
        echo '<p style="margin:8px 0 2px;color:#555;font-size:.9em;font-weight:bold;">🤝 PASO 7 — Cruzando marcas con partners WP...</p>';
        $brands      = (array)($ia_result['partners_mencionados']??[]);
        $matched_ids = !empty($brands) ? partner_match_brands_to_wp($brands,$wp_partners_map,$post_id) : [];
        if (!empty($matched_ids)) {
            echo '<div style="padding:8px 12px;background:#e8f5e9;border:1px solid #4caf50;border-radius:4px;margin:4px 0 8px;">';
            echo '<p style="margin:0 0 4px;color:#2e7d32;font-size:.9em;font-weight:bold;">✓ '.count($matched_ids).' partner(s):</p>';
            echo '<ul style="margin:0;padding-left:20px;font-size:.85em;color:#2e7d32;">';
            foreach ($matched_ids as $mpid) echo '<li>'.esc_html(get_the_title($mpid)).' <span style="color:#999;">(ID:'.$mpid.')</span></li>';
            echo '</ul></div>';
        } else {
            echo '<p style="margin:2px 0 8px;color:#999;font-size:.85em;">ℹ '.(!empty($brands)?'Marcas: '.esc_html(implode(', ',$brands)).' — ninguna en WP.':'La IA no detectó marcas.').'</p>';
        }

        // PASO 7b — Guardar descripción corta en post_content (si está vacío)
        $current_content = get_post_field( 'post_content', $post_id );
        if ( empty( trim( $current_content ) ) && ! empty( $ia_result['descripcion_corta'] ) ) {
            $desc_html = '<p>' . nl2br( sanitize_textarea_field( $ia_result['descripcion_corta'] ) ) . '</p>';
            wp_update_post([
                'ID'           => $post_id,
                'post_content' => wp_kses_post( $desc_html )
            ]);
            echo '<p style="margin:4px 0 8px;color:#28a745;font-size:.85em;">📝 <strong>Descripción</strong> guardada en el contenido del post.</p>';
        } elseif ( ! empty( trim( $current_content ) ) ) {
            echo '<p style="margin:4px 0 8px;color:#aaa;font-size:.85em;">ℹ El post ya tenía contenido principal — no se sobrescribe con la descripción corta.</p>';
        }

        // PASO 8 — Guardar ACF
        echo '<p style="margin:8px 0 2px;color:#555;font-size:.9em;font-weight:bold;">💾 PASO 8 — Guardando layouts en ACF...</p>';
        $res = partner_save_flexible_content($post_id,$post_title,$ia_result,$all_att_ids,$matched_ids,$video_link);

        if ($res['exito'] && $res['total']>0) {
            $icons=['galeria_imagenes'=>'🖼','seccion_conocenos'=>'🪄','acordeones_numerados'=>'📋','acordeones_con_imagen'=>'📷','partners_layout'=>'🤝','recursos_proveedor'=>'📦'];
            echo '<div style="padding:12px 16px;background:#d4edda;border:1px solid #28a745;border-radius:6px;margin:8px 0;">';
            echo '<p style="margin:0 0 6px;color:#155724;font-weight:bold;">✅ '.$res['total'].' layouts guardados:</p>';
            echo '<ul style="margin:0;padding-left:20px;color:#155724;font-size:.9em;line-height:1.8;">';
            foreach ($res['guardados'] as $ln) {
                echo '<li>'.($icons[$ln]??'▸').' <code>'.esc_html($ln).'</code>';
                if ($ln==='galeria_imagenes') echo ' — '.count($all_att_ids).' img';
                if ($ln==='seccion_conocenos'&&$video_link) echo ' — 🎬 <a href="'.esc_url($video_link['url']).'" target="_blank" style="font-size:.85em;">'.esc_html(mb_substr($video_link['url'],0,60)).'</a>';
                if ($ln==='partners_layout') echo ' — '.count($matched_ids).' partner(s)';
                echo '</li>';
            }
            echo '</ul></div>';
            $procesados[]=['ID'=>$post_id,'title'=>$post_title,'estado'=>'actualizado','layouts'=>$res['guardados']];
        } else {
            echo '<div style="padding:10px;background:#f8d7da;border:1px solid #dc3545;border-radius:4px;"><p style="margin:0;color:#721c24;">✗ Error al guardar en ACF.</p></div>';
            $procesados[]=['ID'=>$post_id,'title'=>$post_title,'estado'=>'error','razon'=>'update_field falló'];
        }
        echo '</div>';
    }
    wp_reset_postdata();

    $act=count(array_filter($procesados,fn($p)=>$p['estado']==='actualizado'));
    $om =count(array_filter($procesados,fn($p)=>$p['estado']==='omitido'));
    $sk =count(array_filter($procesados,fn($p)=>$p['estado']==='saltado'));
    $er =count(array_filter($procesados,fn($p)=>$p['estado']==='error'));

    echo '<div style="padding:20px;background:#1a1a2e;color:#e0e0e0;margin:20px;border-radius:8px;">';
    echo '<h2 style="color:#00d4ff;margin:0 0 12px;">📊 Resumen</h2>';
    echo '<table style="border-collapse:collapse;font-size:.95em;">';
    echo '<tr><td style="padding:4px 20px 4px 0;color:#4caf50;">✓ Actualizados</td><td style="color:#4caf50;font-weight:bold;">'.$act.'</td></tr>';
    echo '<tr><td style="padding:4px 20px 4px 0;color:#ffc107;">⏭ Omitidos</td><td style="color:#ffc107;font-weight:bold;">'.$om.'</td></tr>';
    echo '<tr><td style="padding:4px 20px 4px 0;color:#03a9f4;">⚠ Sin web</td><td style="color:#03a9f4;font-weight:bold;">'.$sk.'</td></tr>';
    echo '<tr><td style="padding:4px 20px 4px 0;color:#f44336;">✗ Errores</td><td style="color:#f44336;font-weight:bold;">'.$er.'</td></tr>';
    echo '</table></div>';
} else {
    echo '<div style="padding:20px;background:#fff3cd;margin:20px;border:1px solid #ffc107;border-radius:6px;"><p style="margin:0;">No se encontraron posts de tipo <code>partner</code> publicados.</p></div>';
}
?>

<?php get_footer(); ?>