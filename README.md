# TIC Negocios IA

Funcionalidades de IA separadas del tema `ticnegocios`. El código se movió tal cual; los únicos cambios de lógica son los ajustes y las correcciones de seguridad descritas abajo. Requiere PHP 8.0 (el código del módulo 4 ya usaba tipos unión).

| Plugin | Origen en el tema |
|---|---|
| `includes/endpoints.php` | `api/endpoints.php`: rutas REST `custom/v1/*` y `audit/v1/propuestas` |
| `includes/functions.php` | `api/functions.php`: backoffice, auditorías, landings, jobs en segundo plano, tokens y autologin |
| `includes/module3_tendencias.php` | `api/module3_tendencias.php`: CPT `propuesta-tendencia` |
| `includes/module4_informes.php` | `api/module4_informes.php`: CPT `informe-madurez` |
| `includes/module5_embeddings_db.php` | `api/module5_embeddings_db.php`: tabla `wp_tic_embeddings` |
| `includes/module6_generador.php` | `api/module6_generador.php` |
| `includes/analisis-taxonomias.php` | `analizar_post_completo_para_taxonomias()` de `functions.php` |
| `templates/page-partner-full.php` | `page-partner-full.php`, plantilla "Partner Full v5" |
| `templates/page-testing-migration.php` | `page-testing-migration.php`, plantilla "Testing Migration" |
| `includes/tools.php` | Sustituye a `api/admin-rss-cache.php` (ningún fichero lo cargaba): ahora es la sección Herramientas de los ajustes |

Las plantillas se registran con las mismas claves de fichero que tenían en el tema. Así, las páginas que ya las tenían asignadas siguen funcionando, y también las que las usaban por slug (`page-{slug}.php`).

## Instalación

1. Copia la carpeta a `wp-content/plugins/ticnegocios-ia`.
2. Actívalo **a la vez** que despliegas el tema sin `api/`. Si no lo haces, desaparecen las rutas REST, los cron y los CPT de IA.
3. El tema cargaba este código en todos los sitios de la red. Para que todo siga igual, actívalo **en red**. Si solo se necesita en el sitio principal, actívalo solo allí.

Protecciones al cargar:
- **Sin ACF Pro** activo, el plugin no carga su código y muestra un aviso (antes habría sido un error fatal).
- Si el **tema activo todavía trae `api/`** (rama `main`), el plugin tampoco carga su código y avisa. Así se evita el error fatal "Cannot redeclare" por funciones duplicadas.

Activación, desactivación y desinstalación:
- **Al activar** se crean las tablas y se programan las tareas según los ajustes, en cada sitio si se activa en red.
- **Al desactivar** se quitan todas las tareas programadas.
- **Al borrar el plugin** (`uninstall.php`) se borran los ajustes, la configuración del módulo 3, los transients y las tareas. Las tablas `background_jobs` y `tic_embeddings` solo se borran si en `wp-config.php` está `define( 'TICN_IA_UNINSTALL_DROP_TABLES', true );`. Los contenidos (landings, informes, logs…) nunca se borran.
4. Define la clave de OpenAI en `wp-config.php` (no va en el repositorio):

   ```php
   define( 'TICNEGOCIOS_OPENAI_KEY', 'sk-...' );
   ```

   Si no está definida, el plugin usa los campos de opciones de ACF `api_openai` u `openai_api_key`. Si no hay ninguna, se muestra un aviso en el escritorio y las llamadas a OpenAI fallan.

## Ajustes (Ajustes → TIC Negocios IA)

Los ajustes van por sitio y se guardan en la opción `ticn_ia_settings` (`includes/settings.php`). Los valores por defecto reproducen el comportamiento que tenía el tema.

- **Módulos**: se pueden activar o desactivar los módulos 3, 4, 5 y 6 y las plantillas IA. El núcleo siempre está activo. Cuando un módulo está desactivado:
  - su código no se carga;
  - sus rutas REST devuelven 404;
  - sus jobs en cola terminan con el error "módulo desactivado".
- **Tareas programadas**: cada una se puede activar o desactivar y tiene frecuencia y hora propias. `ticn_ia_cron_sync()` las programa en `init` y al guardar los ajustes.

  | Tarea | Hook | Por defecto |
  |---|---|---|
  | Auditoría | `ejecutar_auditoria_diaria_hook` | diaria, 07:00 |
  | Inactividad | `cron_revisar_inactividad_diaria` | diaria, 03:00; necesita el módulo 6 |
  | Cola de jobs | `cron_procesar_jobs_background` | cada minuto |
  | Reinicio de tokens | `cron_resetear_tokens_diarios` | mensual, día 1 a las 00:00 |

  - **"Pausar todas"** equivale a la constante `TICN_DISABLE_IA_CRON`. La constante sigue funcionando y tiene prioridad.
  - El endpoint `configurar-cron-auditoria` del backoffice guarda su cambio en estos ajustes. Antes, la auditoría se volvía a programar sola en la siguiente visita.
- **Modelo de chat**: por defecto `gpt-4o-mini`. Se usa en todas las llamadas de texto. Los modelos de embeddings no cambian.
- **Inactividad**: días hasta marcar un contenido como inactivo (5) y días hasta borrarlo (10). Afecta también a los textos del correo de aviso.
- **Límite de tokens**:
  - **Cómo se bloquea**: un filtro `pre_http_request` corta **antes de enviarla** cualquier petición a `api.openai.com` cuando `tokens_consumidos >= cantidad_maxima_de_token`. Esos dos valores son opciones ACF que se gestionan desde el backoffice. La petición cortada devuelve el error `ticn_ia_limite_tokens`.
  - **Quién está exento**: igual que antes, solo el rol Administrador. Editores y demás roles tienen límite. Se puede desactivar la exención.
  - **Trabajos en segundo plano**: cuenta el usuario que los lanzó (`$GLOBALS['ticn_ia_usuario_contexto']`, que se fija en `procesar_job_background`). Los crons y las llamadas al publicar no tienen usuario, así que respetan siempre el límite.
  - **Llamadas que ahora cuentan**: los embeddings del módulo 5 (que pasan de cURL a `wp_remote_post`), la plantilla Partner Full y `analizar_post_completo_para_taxonomias`.
- **IA al publicar** (módulo 5):
  - interruptor de embeddings al publicar o actualizar;
  - interruptor de relacionados automáticos (traducción con IA, RSS e imágenes), que necesita los embeddings;
  - tipos de contenido que disparan la IA (por defecto `post` y `tendencia`);
  - si se desactiva, también se cancelan las tareas de relacionados que ya estaban en cola.

- **Acceso a la API REST por rol**: todas las rutas `custom/v1` y `audit/v1` pasan por `ticn_ia_rest_permiso()`.

  | Nivel | Quién accede | Rutas |
  |---|---|---|
  | Sin sesión | Cualquiera | `reestablecer-contrasena`, `validar-token-reestablecer`, `validar-token` |
  | Solo Administrador | Rol Administrador | Usuarios (crear, editar, eliminar, listar), `generar-enlace-reestablecer`, `configurar-cron-auditoria`, `ejecutar-proceso-inactividad` y las acciones de `mod3` (lanzar, aprobar, programar, editar, descartar, config) |
  | Backoffice | Roles elegidos en ajustes (por defecto Administrador y Editor) | Todas las demás |

  - Sin sesión se responde 401; con un rol no permitido, 403.
  - El Administrador tiene acceso siempre.
  - **Corrige una vulnerabilidad del tema original**: `validar_rol_administrador()` devolvía `true` sin usuario, y `validar_jwt_auth()` devuelve un `WP_Error`, que en PHP vale `true` dentro de `&&`. Por eso las 12 rutas de administrador del tema, entre ellas `crear-usuario`, estaban abiertas a visitantes anónimos.

## Seguridad (correcciones de la revisión 2026-12-03)

Todo está en `includes/security.php`, salvo los cambios puntuales marcados con `[ticn-ia]` en el código movido. Estos fallos venían del tema y **siguen en producción**.

| Id | Problema | Corrección |
|---|---|---|
| C1 | El enlace de restablecer contraseña (con su token) quedaba en el log, que un editor puede leer. Permitía tomar la cuenta del administrador. | `generar-enlace-reestablecer` pasa a ser solo de Administrador. Los enlaces con token ya no se guardan en los logs, y `listar-logs`/`obtener-log` quitan los tokens de los logs antiguos (`ticn_ia_redactar_url`). En multisite, solo usuarios del sitio, y a un superadmin solo lo puede elegir otro superadmin. |
| C2 | `_job_user_id` en el cuerpo de la petición suplantaba a cualquier usuario (autologin como admin, sin límite de tokens). | Solo se respeta dentro de un job en segundo plano, y vale el dueño real del job (`ticn_ia_job_user_id_param`). `preparar_enlace_autologin` solo crea enlaces para uno mismo, para el dueño del job en curso o si lo pide un Administrador. |
| C3 | `listar-jobs` y `estado-job` mostraban los jobs de todos, con enlaces de autologin. | Quien no es Administrador solo ve sus jobs (`estado-job` devuelve 404 si no es suyo). Los enlaces de autologin se quitan de los jobs ajenos, también para el Administrador. `per_page` tiene tope de 100. |
| A1 | Las plantillas "Partner Full v5" y "Testing Migration" se ejecutaban con cualquier visita. | Para quien no es Administrador, la página da 404. El Administrador ve una pantalla de confirmación (`templates/confirmar-ejecucion.php`) y el proceso solo corre tras un POST con nonce. Además: `wp_safe_remote_*` con verificación TLS, comprobación de host exacto y salida escapada. |
| A2 | `guardar-configuraciones` escribía cualquier opción ACF (`tokens_consumidos`, `pexels_api_key`…). | Solo acepta los 7 prompts conocidos (`ticn_ia_claves_prompts`), como texto de hasta 20.000 caracteres. El límite de tokens y el máximo de propuestas solo los cambia un Administrador (403 para el resto). Las claves rechazadas se devuelven en `errores`. |
| A3 | Informes del módulo 4 con nombres predecibles, adjuntos sueltos y envío a cualquier email. | Los PDF y anotaciones nuevos llevan un sufijo aleatorio, cuelgan del informe y se marcan con `_ticn_ia_privado`: no salen en `/wp/v2/media` ni en su página de adjunto para quien no puede editarlos. `enviar-informe` solo envía al email de contacto del informe o al del propio usuario, salvo un Administrador. Todo el equipo sigue viendo y abriendo todos los informes, pero **solo el autor o un Administrador** puede borrarlos o sustituir su PDF (403 para el resto). |

Limitaciones que siguen:
- Los ficheros siguen en `uploads/`: quien conozca la URL exacta puede descargarlos. El nombre aleatorio evita que se adivine, pero no es un control de acceso.
- Los PDF ya generados conservan su nombre predecible. Habría que renombrarlos o moverlos a mano.

## Seguridad: hallazgos de nivel medio (2026-12-09)

| Problema | Corrección |
|---|---|
| **Restablecer contraseña** (rutas públicas): el mensaje revelaba si el email existía (" 1", " 2", " 4"), no había límite de intentos, el token se guardaba en claro y no se cerraban las sesiones. | Mismo mensaje siempre. Límites: 5 solicitudes por IP cada 15 min y 3 correos por email cada hora (la 4.ª responde igual pero no envía nada), y 10 validaciones de token por IP cada 15 min (429). En la BD solo se guarda un HMAC del token (`ticn_ia_hash_reset_token`). Al cambiar la contraseña se cierran todas las sesiones de WordPress. |
| **Publicar y programar contenido IA** actuaba sobre cualquier ID y podía despublicar páginas. | Solo contenido con `_generado_por_ia`, y con las capacidades de WordPress `edit_post` + `publish_*`. Programar algo ya publicado devuelve 409. |
| **Inactividad** borraba para siempre, aunque alguien lo estuviera editando, y mezclaba hora local con UTC. | Va a la papelera (filtro `ticn_ia_inactividad_borrado_definitivo` para volver al borrado definitivo). Se salta lo que está abierto en el editor, reactiva lo modificado después de marcarlo y todo se calcula en UTC. |
| **Cola de jobs**: un job podía ejecutarse dos veces, un error fatal lo dejaba en `processing` para siempre y la tabla no se purgaba. | Reserva atómica (`claim_job`), captura de `Throwable`, cierre de jobs atascados más de 30 min (`ticn_ia_jobs_minutos_atascado`) y purga diaria de los terminados con más de 30 días (`ticn_ia_jobs_dias_conservar`). |
| **Tablas** comprobadas en cada petición (`dbDelta` y `SHOW TABLES`). | Solo cuando cambia su versión (`ticn_ia_jobs_db_version`, `ticn_ia_embeddings_db_version`). |
| **Listados** sin tope de `per_page`. | Como máximo 100 en `custom/v1` y `audit/v1` (filtro `ticn_ia_max_per_page`). |
| **Módulo 5**: cargaba en memoria todos los embeddings del último año. | Lectura por lotes de 200, como máximo 3.000 candidatos recientes (`ticn_ia_mod5_max_candidatos`), y solo se guarda el top en memoria. |
| **Configuración del módulo 3** sin límites. | Pesos entre 0 y 1, propuestas 1-50, noticias 1-100, geo y categoría saneados; el prompt conserva los saltos de línea. |
| **Salida de la IA** guardada en ACF sin sanear (landings y `posts_externos`). | `ticn_ia_sanear_salida_ia()` antes de guardar: `wp_kses_post` para los textos y `esc_url_raw` para los campos de URL. |
| **Multisite**: el rol se comprobaba en el subsitio, pero 5 rutas trabajan en el sitio principal. | Esas rutas (`ticn_ia_rest_rutas_sitio_principal`) exigen también el rol en el sitio principal (o ser superadmin). |

Limitaciones que siguen:
- Cerrar sesiones no invalida los JWT ya emitidos: siguen valiendo hasta que caducan.
- Al desplegar, los enlaces de restablecimiento enviados antes dejan de funcionar (estaban guardados en claro). Hay que pedir uno nuevo.
- `listar-posts-con-estado` sin `per_page` sigue devolviendo todos los posts, porque el frontend puede depender de eso.

## Dependencias que siguen en el tema

- ACF Pro.
- Los CPT, taxonomías, grupos de campos y páginas de opciones de IA están en `acf-json` del tema: `log`, `auditoria-de-articul`, configuración de prompts, etc.
- La generación de landings usa `locate_template()` sobre las plantillas del tema.
- La plantilla de visualización `single-auditoria-de-articul.php` sigue en el tema.

## Hallazgos bajos y estructura (2026-12-09)

| Problema | Corrección |
|---|---|
| `generar-landing` pasaba el nombre de plantilla a `locate_template` sin validar (`../`). | Se valida con `validate_file` y solo se aceptan nombres `*.php`. |
| Borrado definitivo de landings, propuestas de auditoría y contenido IA. | A la papelera (`ticn_ia_borrar_post`; filtro `ticn_ia_borrado_definitivo`). Los informes del módulo 4 se siguen borrando de verdad, porque contienen datos personales. |
| `tools/admin-rss-cache.php`: ruta a `wp-load.php` rota y limpieza de caché por GET sin nonce. | Eliminado. Ahora es la sección **Herramientas** de los ajustes: ver los feeds fallidos y limpiarlos con POST + nonce. |
| mPDF por cURL con `SSL_VERIFYPEER=false`. | `wp_remote_post` con verificación TLS (filtro `ticn_ia_mpdf_sslverify` para entornos con certificado autofirmado). Envía la cabecera `X-TICN-IA-Firma` (ver abajo). |
| Títulos sin escapar en el email de inactividad. | `esc_html` y `esc_url`. |
| 393 `error_log`, algunos con prompts y respuestas completas. | Todo pasa por `ticn_ia_log()`. Sin `WP_DEBUG` solo se escriben los errores, recortados a 300 caracteres; con `WP_DEBUG` todo, hasta 4.000. La constante `TICN_IA_LOG` lo fuerza en un sentido u otro. |
| Sin guarda `ABSPATH` en 6 ficheros. | Todos la tienen. |
| Código muerto (`programar_auditoria_automatica`, `calcular_proximo_7am`). | Eliminado. |

**mPDF**: el script `mpdf/pdf-informe-madurez.php` está en el servidor, fuera de los repositorios, y probablemente acepta peticiones de cualquiera. Para cerrarlo hay que añadirle al principio una comprobación como esta (requiere cargar WordPress para usar `wp_salt`, o copiar la sal en el script):

```php
$firma = $_SERVER['HTTP_X_TICN_IA_FIRMA'] ?? '';
if ( ! hash_equals( hash_hmac( 'sha256', file_get_contents( 'php://input' ), wp_salt( 'auth' ) ), $firma ) ) {
    http_response_code( 403 );
    exit;
}
```

## Pendiente (no se ha hecho a propósito)

- **113 funciones sin prefijo** (`crear_log_accion`, `validar_jwt_auth`…). Renombrarlas puede romper llamadas desde el tema o desde otros sitios, y el choque más probable (el tema antiguo con `api/`) ya está protegido. Conviene hacerlo con calma, función a función.
- **`functions.php` tiene unas 10.000 líneas.** Dividirlo es un refactor grande, sin cambio funcional; mejor con el plugin ya en producción.
- **CPT, grupos de campos y claves `field_…` en el tema** (`acf-json`). Moverlos al plugin implica coordinar el despliegue con el tema.
- **Sin i18n, phpcs ni `composer.json`.**
