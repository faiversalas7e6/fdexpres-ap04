<?php
/**
 * Plugin Name: FDExpres Sentiment
 * Funcionamiento (AP04, Ejercicio 1):
 *   Tasca 1: captura cada comentario nuevo (hook comment_post) y lo guarda (máx. 500 caracteres)
 *            en la tabla propia wp_fdx_sentiment.
 *   Tasca 2: panel en Ajustes -> FDExpres Sentiment con los 5 parámetros editables.
 *   Tasca 3: envía el texto a Ollama y guarda la etiqueta de sentimiento.
 *   Tasca 4: pide a Ollama una respuesta (máx. 200 caracteres), la guarda y la publica
 *            como respuesta al comentario, visible en el frontal.
 */

// Seguridad: si alguien abre este archivo directamente (sin WordPress), no hace nada.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'FDX_TABLA', 'fdx_sentiment' );                         // nombre de la tabla (sin prefijo)
define( 'FDX_OPCION', 'fdx_ajustes' );                          // opción de wp_options con los ajustes
define( 'FDX_MAX_TEXTO', 500 );                                  // máximo de caracteres guardados
define( 'FDX_MAX_RESPUESTA', 200 );                              // máximo de la respuesta automática
define( 'FDX_AUTOR_BOT', 'FD Expres (resposta automàtica)' );    // autor de las respuestas

/** Nombre completo de la tabla, con el prefijo de WordPress (normalmente wp_). */
function fdx_tabla() {
    global $wpdb;
    return $wpdb->prefix . FDX_TABLA;
}


/* =====================================================================
 * 1. INSTALACIÓN: crea la tabla propia al activar el plugin
 * ===================================================================== */

register_activation_hook( __FILE__, 'fdx_instalar' );

function fdx_instalar() {
    global $wpdb;
    $tabla   = fdx_tabla();
    $charset = $wpdb->get_charset_collate();

    // dbDelta crea la tabla si no existe (o la actualiza). Necesita este formato exacto:
    // un campo por línea y dos espacios después de PRIMARY KEY.
    $sql = "CREATE TABLE $tabla (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  comment_id bigint(20) unsigned NOT NULL,
  post_id bigint(20) unsigned NOT NULL DEFAULT 0,
  texto text NOT NULL,
  sentimiento varchar(50) NOT NULL DEFAULT '',
  respuesta text NULL,
  reply_comment_id bigint(20) unsigned NOT NULL DEFAULT 0,
  estado varchar(20) NOT NULL DEFAULT 'pendiente',
  detalle text NULL,
  creado datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY comment_id (comment_id)
) $charset;";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta( $sql );

    // Guarda los valores por defecto si todavía no hay ajustes.
    add_option( FDX_OPCION, fdx_valores_por_defecto() );
}


/* =====================================================================
 * 2. CONFIGURACIÓN: valores por defecto y lectura de parámetros
 * ===================================================================== */

/** Valores por defecto de los 5 parámetros, adaptados a FD Expres (paquetería B2B). */
function fdx_valores_por_defecto() {
    $prompt_analisis = <<<'TXT'
Ets un analista de sentiments d'FD Expres, una empresa de logística i paqueteria.
Classifica el següent comentari d'un client en UNA d'aquestes categories: {llista_sentiments}
Comentari: "{text_usuari}"

Instruccions:
- Respon NOMÉS amb una de les etiquetes de la llista
- No afegeixis explicacions, puntuació ni text addicional
- Si el comentari no té un sentiment clar, respon "neutralitat"
Etiqueta:
TXT;

    $prompt_respuesta = <<<'TXT'
Ets l'assistent d'atenció al client d'FD Expres, una empresa de logística i paqueteria.
Escriu una resposta breu i professional al comentari d'un client.
Sentiment detectat: {sentiment}
Comentari del client: "{text_usuari}"

Instruccions:
- Màxim 200 caràcters
- Respon en el mateix idioma que el client
- Adapta el to: "alegria" agraït; "malestar" o "enuig" empàtic i oferint ajuda amb l'enviament; "neutralitat" professional; "sorpresa" amable i aclaridor
- Sense emojis i sense repetir el que diu el client
Resposta:
TXT;

    return array(
        'sentimientos'     => 'alegria, malestar, neutralitat, enuig, sorpresa',
        'api_url'          => 'http://ollama:11434/api/generate',
        'modelo'           => 'qwen3:0.6b',
        'prompt_analisis'  => $prompt_analisis,
        'prompt_respuesta' => $prompt_respuesta,
    );
}

/** Convierte "alegria, malestar\nenuig" en un array limpio y sin repetidos. */
function fdx_trocear_lista( $texto ) {
    $lista = array();
    foreach ( preg_split( '/[,\n]+/', (string) $texto ) as $parte ) {
        $parte = trim( $parte, " \t\r\"'[]" );          // admite también ['alegria', 'malestar']
        if ( '' !== $parte && ! in_array( $parte, $lista, true ) ) {
            $lista[] = $parte;
        }
    }
    return $lista;
}

/**
 * LECTURA DE PARÁMETROS (4.A.2, función 1).
 * Lee lo guardado en el panel (tabla wp_options) y lo completa con los valores por
 * defecto, así nunca falta ningún parámetro. Se llama cada vez que se procesa un
 * comentario: un cambio en el panel se aplica al momento, sin tocar el código.
 */
function fdx_get_config() {
    $guardado = get_option( FDX_OPCION, array() );
    if ( ! is_array( $guardado ) ) {
        $guardado = array();
    }
    $cfg          = wp_parse_args( $guardado, fdx_valores_por_defecto() );
    $cfg['lista'] = fdx_trocear_lista( $cfg['sentimientos'] );
    return $cfg;
}


/* =====================================================================
 * 3. CAPTURA DEL COMENTARIO (Tasca 1)
 * ===================================================================== */

/*
 * CAPTURA DE TEXTO (4.A.2, función 2).
 * comment_post es un evento de WordPress que se dispara justo después de guardar un
 * comentario nuevo enviado desde el formulario. Con add_action le decimos: "cuando
 * pase, ejecuta fdx_capturar_comentario". Recibe el ID, si está aprobado y sus datos.
 */
add_action( 'comment_post', 'fdx_capturar_comentario', 10, 3 );

function fdx_capturar_comentario( $comment_id, $comment_approved, $commentdata ) {
    // No analizamos spam ni papelera.
    if ( 'spam' === $comment_approved || 'trash' === $comment_approved ) {
        return;
    }
    // Ni pingbacks/trackbacks (avisos automáticos de otras webs).
    $tipo = isset( $commentdata['comment_type'] ) ? $commentdata['comment_type'] : '';
    if ( in_array( $tipo, array( 'pingback', 'trackback' ), true ) ) {
        return;
    }

    // Texto sin etiquetas HTML y recortado a 500 caracteres.
    $texto = isset( $commentdata['comment_content'] ) ? $commentdata['comment_content'] : '';
    $texto = fdx_recortar( trim( wp_strip_all_tags( $texto ) ), FDX_MAX_TEXTO );
    if ( '' === $texto ) {
        return;
    }

    // Lo guardamos en la tabla propia con estado "pendiente".
    global $wpdb;
    $ok = $wpdb->insert(
        fdx_tabla(),
        array(
            'comment_id' => (int) $comment_id,
            'post_id'    => isset( $commentdata['comment_post_ID'] ) ? (int) $commentdata['comment_post_ID'] : 0,
            'texto'      => $texto,
            'estado'     => 'pendiente',
            'creado'     => current_time( 'mysql' ),
        ),
        array( '%d', '%d', '%s', '%s', '%s' )
    );
    if ( false === $ok ) {
        return; // por ejemplo, si la tabla no existe: el comentario se publica igual
    }

    fdx_procesar( (int) $wpdb->insert_id );
}

/** Recorta por caracteres (no por bytes) para no romper tildes ni la ç. */
function fdx_recortar( $texto, $max ) {
    $texto = (string) $texto;
    return mb_strlen( $texto, 'UTF-8' ) > $max ? mb_substr( $texto, 0, $max, 'UTF-8' ) : $texto;
}


/* =====================================================================
 * 4. ANÁLISIS Y RESPUESTA CON LA IA (Tasca 3 y Tasca 4)
 * ===================================================================== */

/** Hace todo el proceso de una fila: etiqueta -> respuesta -> publicación. */
function fdx_procesar( $fila_id ) {
    global $wpdb;
    $fila = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . fdx_tabla() . ' WHERE id = %d', $fila_id ) );
    if ( ! $fila ) {
        return;
    }
    $cfg = fdx_get_config();

    // La IA puede tardar: damos margen a PHP.
    if ( function_exists( 'set_time_limit' ) ) {
        @set_time_limit( 300 );
    }

    // ---- Tasca 3: análisis de sentimiento --------------------------------
    // strtr sustituye todos los marcadores de una vez.
    $prompt = strtr(
        $cfg['prompt_analisis'],
        array(
            '{llista_sentiments}' => implode( ', ', $cfg['lista'] ),
            '{text_usuari}'       => $fila->texto,
        )
    );
    $salida = fdx_llamar_ollama( $cfg, $prompt );
    if ( is_wp_error( $salida ) ) {
        fdx_marcar_error( $fila_id, 'Análisis: ' . $salida->get_error_message() );
        return;
    }

    // Solo aceptamos una etiqueta que esté en la lista configurada.
    $etiqueta = fdx_extraer_etiqueta( $salida, $cfg['lista'] );
    if ( null === $etiqueta ) {
        fdx_marcar_error( $fila_id, 'La IA no devolvió ninguna etiqueta de la lista: ' . fdx_recortar( $salida, 200 ) );
        return;
    }
    fdx_actualizar_fila( $fila_id, array( 'sentimiento' => $etiqueta, 'estado' => 'analizado' ) );

    // ---- Tasca 4: respuesta automática -----------------------------------
    $prompt = strtr(
        $cfg['prompt_respuesta'],
        array(
            '{sentiment}'   => $etiqueta,
            '{text_usuari}' => $fila->texto,
        )
    );
    $salida = fdx_llamar_ollama( $cfg, $prompt );
    if ( is_wp_error( $salida ) ) {
        fdx_marcar_error( $fila_id, 'Respuesta: ' . $salida->get_error_message() );
        return;
    }

    $respuesta = fdx_limpiar_respuesta( $salida );
    if ( '' === $respuesta ) {
        fdx_marcar_error( $fila_id, 'La IA devolvió una respuesta vacía.' );
        return;
    }
    fdx_actualizar_fila( $fila_id, array( 'respuesta' => $respuesta ) );

    $reply_id = fdx_publicar_respuesta( $fila, $respuesta );
    if ( ! $reply_id ) {
        fdx_marcar_error( $fila_id, 'No se pudo publicar la respuesta en WordPress.' );
        return;
    }
    fdx_actualizar_fila( $fila_id, array( 'reply_comment_id' => $reply_id, 'estado' => 'completado' ) );
}

/**
 * ENVÍO A LA API DE IA (4.A.2, función 3).
 * Construye el JSON, hace un POST HTTP a la api_url de Ollama y devuelve el texto del
 * campo "response". Si algo falla devuelve un WP_Error con el motivo.
 */
function fdx_llamar_ollama( $cfg, $prompt ) {
    $cuerpo = array(
        'model'   => $cfg['modelo'],
        'prompt'  => $prompt,
        'stream'  => false,                        // una sola respuesta completa, no a trozos
        'options' => array( 'temperature' => 0.1 ), // respuestas más estables
    );
    // Los modelos qwen3 "piensan" antes de responder: lo desactivamos para ir más rápido.
    if ( 0 === strpos( strtolower( $cfg['modelo'] ), 'qwen3' ) ) {
        $cuerpo['think'] = false;
    }

    $resp = wp_remote_post(
        $cfg['api_url'],
        array(
            'timeout' => 120, // segundos
            'headers' => array( 'Content-Type' => 'application/json' ),
            'body'    => wp_json_encode( $cuerpo ),
        )
    );

    // Error de red: Ollama apagado, nombre incorrecto, timeout...
    if ( is_wp_error( $resp ) ) {
        return new WP_Error( 'fdx_red', 'error de red: ' . $resp->get_error_message() );
    }
    // Ollama responde, pero con error (por ejemplo 404 si el modelo no está descargado).
    $codigo = (int) wp_remote_retrieve_response_code( $resp );
    if ( 200 !== $codigo ) {
        $detalle = fdx_recortar( wp_strip_all_tags( wp_remote_retrieve_body( $resp ) ), 150 );
        return new WP_Error( 'fdx_http', 'código HTTP ' . $codigo . ' ' . $detalle );
    }
    // Leemos el JSON y sacamos el campo "response".
    $datos = json_decode( wp_remote_retrieve_body( $resp ), true );
    if ( ! is_array( $datos ) || ! isset( $datos['response'] ) ) {
        return new WP_Error( 'fdx_json', 'Ollama no devolvió un JSON válido.' );
    }
    return (string) $datos['response'];
}

/** Quita el bloque <think>...</think> que a veces añaden los modelos que razonan. */
function fdx_quitar_pensamiento( $texto ) {
    return preg_replace( '#<think>.*?</think>#is', '', (string) $texto );
}

/** Minúsculas, sin acentos y sin puntuación: "Alegría." -> "alegria". */
function fdx_normalizar( $texto ) {
    $texto = remove_accents( (string) $texto );
    $texto = mb_strtolower( $texto, 'UTF-8' );
    $texto = preg_replace( '/[^a-z0-9]+/', ' ', $texto );
    return trim( $texto );
}

/**
 * Busca cuál de las etiquetas configuradas ha devuelto la IA.
 * Devuelve la etiqueta tal como está en la lista, o null si no hay ninguna.
 */
function fdx_extraer_etiqueta( $salida, $lista ) {
    $texto = fdx_normalizar( fdx_quitar_pensamiento( $salida ) );
    if ( '' === $texto ) {
        return null;
    }
    // 1) La respuesta es exactamente una etiqueta.
    foreach ( $lista as $etiqueta ) {
        if ( fdx_normalizar( $etiqueta ) === $texto ) {
            return $etiqueta;
        }
    }
    // 2) La etiqueta aparece como palabra dentro de la respuesta ("Etiqueta: malestar"):
    //    nos quedamos con la que sale primero.
    $elegida = null;
    $pos_min = PHP_INT_MAX;
    foreach ( $lista as $etiqueta ) {
        $n = fdx_normalizar( $etiqueta );
        if ( '' === $n ) {
            continue;
        }
        if ( preg_match( '/(^| )' . preg_quote( $n, '/' ) . '( |$)/', $texto, $m, PREG_OFFSET_CAPTURE ) && $m[0][1] < $pos_min ) {
            $pos_min = $m[0][1];
            $elegida = $etiqueta;
        }
    }
    return $elegida;
}

/** Deja la respuesta en una sola línea, sin comillas ni HTML y con 200 caracteres como máximo. */
function fdx_limpiar_respuesta( $texto ) {
    $texto = wp_strip_all_tags( fdx_quitar_pensamiento( $texto ) );
    $texto = preg_replace( '/\s+/u', ' ', $texto );                            // saltos de línea -> espacio
    $comillas = '/^[\s"\'“”«»]+|[\s"\'“”«»]+$/u';
    $texto    = preg_replace( $comillas, '', $texto );                                // quita comillas de los extremos
    $texto    = preg_replace( '/^(resposta|respuesta)\s*:\s*/iu', '', $texto );       // quita "Resposta:"
    $texto    = preg_replace( $comillas, '', $texto );                                // y las comillas que queden

    if ( mb_strlen( $texto, 'UTF-8' ) > FDX_MAX_RESPUESTA ) {
        $corte   = mb_substr( $texto, 0, FDX_MAX_RESPUESTA, 'UTF-8' );
        $espacio = mb_strrpos( $corte, ' ', 0, 'UTF-8' );
        if ( false !== $espacio && $espacio > 100 ) {
            $corte = mb_substr( $corte, 0, $espacio, 'UTF-8' ); // corta por la última palabra completa
        }
        $texto = rtrim( $corte, ' ,;:-' );
    }
    return $texto;
}

/**
 * Publica la respuesta como comentario hijo del original, aprobado y visible en el frontal.
 * wp_insert_comment NO dispara comment_post, así que la respuesta del bot no se vuelve a
 * analizar (no hay bucle).
 */
function fdx_publicar_respuesta( $fila, $respuesta ) {
    $id = wp_insert_comment(
        array(
            'comment_post_ID'      => (int) $fila->post_id,
            'comment_parent'       => (int) $fila->comment_id,
            'comment_author'       => FDX_AUTOR_BOT,
            'comment_author_email' => '',
            'comment_author_url'   => '',
            'comment_content'      => $respuesta,
            'comment_type'         => 'comment',
            'comment_approved'     => 1,
            'user_id'              => 0,
            'comment_meta'         => array( 'fdx_auto' => 1 ),
        )
    );
    return $id ? (int) $id : 0;
}

function fdx_actualizar_fila( $id, $datos ) {
    global $wpdb;
    $wpdb->update( fdx_tabla(), $datos, array( 'id' => (int) $id ) );
}

function fdx_marcar_error( $id, $motivo ) {
    fdx_actualizar_fila( $id, array( 'estado' => 'error', 'detalle' => fdx_recortar( $motivo, 500 ) ) );
}


/* =====================================================================
 * 5. PANEL DE CONFIGURACIÓN (Tasca 2)
 * ===================================================================== */

// Página en Ajustes -> FDExpres Sentiment, solo para administradores.
add_action( 'admin_menu', 'fdx_menu_ajustes' );
function fdx_menu_ajustes() {
    add_options_page( 'FDExpres Sentiment', 'FDExpres Sentiment', 'manage_options', 'fdx-sentiment', 'fdx_pagina_ajustes' );
}

// Registra la opción en WordPress y le asigna la función que valida lo que se guarda.
add_action( 'admin_init', 'fdx_registrar_ajustes' );
function fdx_registrar_ajustes() {
    register_setting(
        'fdx_grupo',
        FDX_OPCION,
        array(
            'type'              => 'array',
            'sanitize_callback' => 'fdx_sanear_ajustes',
            'default'           => fdx_valores_por_defecto(),
        )
    );
}

/**
 * Valida lo que llega del formulario. Si un campo no es válido se mantiene el valor
 * anterior y se muestra un aviso.
 */
function fdx_sanear_ajustes( $entrada ) {
    $defecto  = fdx_valores_por_defecto();
    $anterior = get_option( FDX_OPCION, $defecto );
    $anterior = wp_parse_args( is_array( $anterior ) ? $anterior : array(), $defecto );

    if ( ! is_array( $entrada ) ) {
        return $anterior;
    }
    if ( ! empty( $entrada['restaurar'] ) ) {
        add_settings_error( FDX_OPCION, 'fdx_restaurado', 'Se han restaurado los valores por defecto.', 'updated' );
        return $defecto;
    }

    $limpio = array_intersect_key( $anterior, $defecto );

    // Lista de sentimientos: mínimo 2 etiquetas.
    $lista = fdx_trocear_lista( sanitize_textarea_field( isset( $entrada['sentimientos'] ) ? $entrada['sentimientos'] : '' ) );
    if ( count( $lista ) >= 2 ) {
        $limpio['sentimientos'] = implode( ', ', $lista );
    } else {
        add_settings_error( FDX_OPCION, 'fdx_lista', 'La lista de sentimientos necesita al menos 2 etiquetas. Se mantiene la anterior.' );
    }

    // api_url: tiene que ser una URL http o https.
    $url = esc_url_raw( trim( isset( $entrada['api_url'] ) ? $entrada['api_url'] : '' ), array( 'http', 'https' ) );
    if ( '' !== $url && preg_match( '#^https?://#i', $url ) ) {
        $limpio['api_url'] = $url;
    } else {
        add_settings_error( FDX_OPCION, 'fdx_url', 'La api_url tiene que empezar por http:// o https://. Se mantiene la anterior.' );
    }

    // Modelo: no puede estar vacío.
    $modelo = sanitize_text_field( isset( $entrada['modelo'] ) ? $entrada['modelo'] : '' );
    if ( '' !== $modelo ) {
        $limpio['modelo'] = $modelo;
    } else {
        add_settings_error( FDX_OPCION, 'fdx_modelo', 'El modelo no puede estar vacío. Se mantiene el anterior.' );
    }

    // Prompts: no pueden estar vacíos. Aviso si falta el marcador del texto del usuario.
    foreach ( array( 'prompt_analisis', 'prompt_respuesta' ) as $clave ) {
        $prompt = sanitize_textarea_field( isset( $entrada[ $clave ] ) ? $entrada[ $clave ] : '' );
        if ( '' === trim( $prompt ) ) {
            add_settings_error( FDX_OPCION, 'fdx_' . $clave, 'Un prompt no puede estar vacío. Se mantiene el anterior.' );
            continue;
        }
        $limpio[ $clave ] = $prompt;
        if ( false === strpos( $prompt, '{text_usuari}' ) ) {
            add_settings_error( FDX_OPCION, 'fdx_aviso_' . $clave, 'Aviso: un prompt no contiene {text_usuari}, así que la IA no recibirá el comentario.', 'warning' );
        }
    }

    return $limpio;
}

/** Dibuja la página del panel: formulario con los 5 parámetros + últimos registros. */
function fdx_pagina_ajustes() {
    if ( ! current_user_can( 'manage_options' ) ) {
        return;
    }
    $cfg = fdx_get_config();
    $n   = FDX_OPCION; // prefijo de los nombres de los campos: fdx_ajustes[...]
    ?>
    <div class="wrap">
        <h1>FDExpres Sentiment</h1>
        <p>Análisis automático del sentimiento de los comentarios del blog con IA local (Ollama) y respuesta automática.</p>

        <form method="post" action="options.php">
            <?php settings_fields( 'fdx_grupo' ); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="fdx_sentimientos">Lista de sentimientos</label></th>
                    <td>
                        <input type="text" class="large-text" id="fdx_sentimientos" name="<?php echo esc_attr( $n ); ?>[sentimientos]" value="<?php echo esc_attr( $cfg['sentimientos'] ); ?>">
                        <p class="description">Etiquetas separadas por comas (mínimo 2).</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="fdx_api_url">api_url de Ollama</label></th>
                    <td><input type="url" class="regular-text" id="fdx_api_url" name="<?php echo esc_attr( $n ); ?>[api_url]" value="<?php echo esc_attr( $cfg['api_url'] ); ?>"></td>
                </tr>
                <tr>
                    <th scope="row"><label for="fdx_modelo">Modelo de IA</label></th>
                    <td>
                        <input type="text" class="regular-text" id="fdx_modelo" name="<?php echo esc_attr( $n ); ?>[modelo]" value="<?php echo esc_attr( $cfg['modelo'] ); ?>">
                        <p class="description">Tiene que estar descargado en Ollama (ollama pull &lt;modelo&gt;).</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="fdx_prompt_analisis">Prompt de análisis de sentimiento</label></th>
                    <td>
                        <textarea class="large-text code" rows="10" id="fdx_prompt_analisis" name="<?php echo esc_attr( $n ); ?>[prompt_analisis]"><?php echo esc_textarea( $cfg['prompt_analisis'] ); ?></textarea>
                        <p class="description">Marcadores: {llista_sentiments} y {text_usuari}.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="fdx_prompt_respuesta">Prompt de generación de respuesta</label></th>
                    <td>
                        <textarea class="large-text code" rows="12" id="fdx_prompt_respuesta" name="<?php echo esc_attr( $n ); ?>[prompt_respuesta]"><?php echo esc_textarea( $cfg['prompt_respuesta'] ); ?></textarea>
                        <p class="description">Marcadores: {sentiment} y {text_usuari}.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Valores por defecto</th>
                    <td><label><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[restaurar]" value="1"> Restaurar los valores por defecto al guardar</label></td>
                </tr>
            </table>
            <?php submit_button( 'Guardar cambios' ); ?>
        </form>

        <h2>Últimos registros</h2>
        <?php fdx_tabla_registros(); ?>
    </div>
    <?php
}

/** Muestra las 20 últimas filas de la tabla propia (útil para el vídeo y las pruebas). */
function fdx_tabla_registros() {
    global $wpdb;
    $filas = $wpdb->get_results( 'SELECT id, comment_id, texto, sentimiento, respuesta, estado, detalle, creado FROM ' . fdx_tabla() . ' ORDER BY id DESC LIMIT 20' );
    if ( empty( $filas ) ) {
        echo '<p>Todavía no hay registros. Escribe un comentario en una entrada del blog.</p>';
        return;
    }
    echo '<table class="widefat striped"><thead><tr>';
    foreach ( array( 'ID', 'Fecha', 'Comentario', 'Texto', 'Sentimiento', 'Respuesta', 'Estado', 'Detalle' ) as $columna ) {
        echo '<th>' . esc_html( $columna ) . '</th>';
    }
    echo '</tr></thead><tbody>';
    foreach ( $filas as $f ) {
        echo '<tr>';
        echo '<td>' . esc_html( $f->id ) . '</td>';
        echo '<td>' . esc_html( $f->creado ) . '</td>';
        echo '<td>' . esc_html( $f->comment_id ) . '</td>';
        echo '<td>' . esc_html( $f->texto ) . '</td>';
        echo '<td><strong>' . esc_html( $f->sentimiento ) . '</strong></td>';
        echo '<td>' . esc_html( (string) $f->respuesta ) . '</td>';
        echo '<td>' . esc_html( $f->estado ) . '</td>';
        echo '<td>' . esc_html( (string) $f->detalle ) . '</td>';
        echo '</tr>';
    }
    echo '</tbody></table>';
}
