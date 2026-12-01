<?php
/**
 * Plugin Name: FDExpres Sentiment
 * Description: Analiza el sentimiento de los comentarios con una IA local (Ollama) y publica una respuesta automática visible en la web.
 * Version:     1.0.0
 * Author:      Faiver, Daniel y Elian (ASIXc 2C)
 *
 * AP04 - Ejercicio 1. Resumen del flujo:
 *   1. Un usuario publica un comentario en una entrada   -> fdx_capturar_comentario()  (Tasca 1)
 *   2. Se guarda el texto (máx. 500 caracteres) en una tabla propia           (Tasca 1)
 *   3. Se pide a Ollama la etiqueta de sentimiento y se guarda                (Tasca 3)
 *   4. Se pide a Ollama una respuesta (máx. 200 caracteres), se guarda
 *      y se publica como comentario hijo en el frontal                        (Tasca 4)
 *   Todos los parámetros (lista de sentimientos, api_url, modelo y los dos
 *   prompts) se editan en Ajustes > FDExpres Sentiment                        (Tasca 2)
 */

// Si alguien abre este archivo directamente (fuera de WordPress), no hacemos nada.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'FDX_VERSION', '1.0.0' );
define( 'FDX_OPCION', 'fdx_ajustes' );        // nombre de la opción donde se guardan los parámetros
define( 'FDX_DB_VERSION', '1' );               // versión de la tabla (por si algún día cambia)
define( 'FDX_MAX_TEXTO', 500 );                // enunciado: texto máximo 500 caracteres
define( 'FDX_MAX_RESPUESTA', 200 );            // enunciado: respuesta máxima 200 caracteres

/* =====================================================================
 * 0. VALORES POR DEFECTO (Tasca 2: "valors per defecte raonables")
 * ===================================================================== */

/**
 * Valores por defecto de los cinco parámetros editables.
 * Los prompts usan marcadores entre llaves que el plugin sustituye antes de enviarlos:
 *   {llista_sentiments}  -> la lista de sentimientos
 *   {text_usuari}        -> el comentario del usuario
 *   {sentiment}          -> la etiqueta detectada (solo en el prompt de respuesta)
 */
function fdx_valores_por_defecto() {
	return array(
		'sentimientos'     => 'alegria, malestar, neutralitat, enuig, sorpresa',
		'api_url'          => 'http://ollama:11434/api/generate',
		'modelo'           => 'qwen3:0.6b',
		'prompt_analisis'  => "Ets un analista de sentiments expert. Analitza el següent comentari d'un client o destinatari de FD Expres (empresa de repartiment de paqueteria) i classifica'l en UNA de les següents categories de sentiment:\n{llista_sentiments}\n\nText a analitzar: \"{text_usuari}\"\n\nInstruccions:\n- Respon NOMÉS amb una de les etiquetes de sentiment de la llista proporcionada\n- No afegeixis cap explicació, puntuació ni text addicional\n- Si el text no té un sentiment clar, classifica'l com a \"neutralitat\"\n\nEtiqueta de sentiment:",
		'prompt_respuesta' => "Ets un assistent empàtic de FD Expres, una empresa de repartiment de paqueteria. Genera una resposta breu i professional al següent comentari d'un usuari.\nSentiment detectat: {sentiment}\nComentari de l'usuari: \"{text_usuari}\"\n\nInstruccions:\n- La resposta ha de ser màxim 200 caràcters\n- Respon en el mateix idioma que el comentari de l'usuari\n- Adapta el to segons el sentiment detectat:\n  * Si és \"alegria\": resposta positiva i agraïda\n  * Si és \"malestar\" o \"enuig\": resposta empàtica i oferint ajuda amb l'enviament\n  * Si és \"neutralitat\": resposta professional i neutra\n  * Si és \"sorpresa\": resposta amable i aclaridora\n- No utilitzis emojis\n- No repeteixis el que ha dit l'usuari\n- Respon directament, sense introduccions com \"Gràcies pel teu comentari\"\n\nResposta:",
	);
}

/* =====================================================================
 * FUNCIÓN CLAVE 1: LECTURA DE LOS PARÁMETROS DE CONFIGURACIÓN
 * ===================================================================== */

/**
 * Lee los parámetros guardados desde el panel de WordPress.
 * - get_option() lee de la base de datos (tabla wp_options) lo que se guardó en el panel.
 * - Si falta algún parámetro, se usa el valor por defecto de arriba.
 * - La lista de sentimientos se devuelve ya troceada en un array de etiquetas.
 *
 * @return array {sentimientos_lista, sentimientos, api_url, modelo, prompt_analisis, prompt_respuesta}
 */
function fdx_get_config() {
	$guardado = get_option( FDX_OPCION, array() );
	if ( ! is_array( $guardado ) ) {
		$guardado = array();
	}
	$cfg = array_merge( fdx_valores_por_defecto(), $guardado );

	// Una cadena vacía guardada por error no debe dejar el plugin sin parámetros.
	foreach ( fdx_valores_por_defecto() as $clave => $valor ) {
		if ( '' === trim( (string) $cfg[ $clave ] ) ) {
			$cfg[ $clave ] = $valor;
		}
	}

	$cfg['sentimientos_lista'] = fdx_trocear_lista( $cfg['sentimientos'] );
	return $cfg;
}

/**
 * Convierte "alegria, malestar, neutralitat" (o una por línea) en un array limpio.
 */
function fdx_trocear_lista( $texto ) {
	$partes = preg_split( '/[,\n\r]+/', (string) $texto );
	$lista  = array();
	foreach ( $partes as $p ) {
		$p = trim( $p );
		if ( '' !== $p && ! in_array( $p, $lista, true ) ) {
			$lista[] = $p;
		}
	}
	return $lista;
}

/* =====================================================================
 * TABLA PROPIA (sistema de persistencia, Tasca 1)
 * ===================================================================== */

function fdx_nombre_tabla() {
	global $wpdb;
	return $wpdb->prefix . 'fdx_sentiment';
}

/**
 * Crea la tabla donde se guarda, vinculado, el texto original, la etiqueta y la respuesta.
 * dbDelta() crea la tabla si no existe (o la ajusta si cambió). Se ejecuta al activar
 * el plugin y, por seguridad, también cuando cambia FDX_DB_VERSION.
 */
function fdx_instalar() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$tabla   = fdx_nombre_tabla();
	$charset = $wpdb->get_charset_collate();

	$sql = "CREATE TABLE $tabla (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  comment_id bigint(20) unsigned NOT NULL,
  post_id bigint(20) unsigned NOT NULL,
  texto varchar(500) NOT NULL,
  sentimiento varchar(50) DEFAULT NULL,
  respuesta varchar(200) DEFAULT NULL,
  reply_comment_id bigint(20) unsigned DEFAULT NULL,
  estado varchar(20) NOT NULL DEFAULT 'pendiente',
  detalle varchar(255) DEFAULT NULL,
  creado datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY comment_id (comment_id)
) $charset;";

	dbDelta( $sql );
	update_option( 'fdx_db_version', FDX_DB_VERSION );

	// Deja los parámetros por defecto guardados (así ya aparecen en el panel).
	if ( false === get_option( FDX_OPCION, false ) ) {
		add_option( FDX_OPCION, fdx_valores_por_defecto() );
	}
}
register_activation_hook( __FILE__, 'fdx_instalar' );

/** Si la tabla no está creada o es de otra versión, la crea al cargar WordPress. */
function fdx_comprobar_version() {
	if ( get_option( 'fdx_db_version' ) !== FDX_DB_VERSION ) {
		fdx_instalar();
	}
}
add_action( 'plugins_loaded', 'fdx_comprobar_version' );

/* =====================================================================
 * FUNCIÓN CLAVE 2: CAPTURA DEL TEXTO (Tasca 1)
 * ===================================================================== */

/**
 * Enganche (hook) al evento 'comment_post': WordPress lo dispara justo después de
 * guardar un comentario nuevo en la base de datos. Es el "listener" que captura el texto.
 *
 * Sobre bucles: la respuesta automática se inserta con wp_insert_comment(), que NO
 * dispara 'comment_post' (solo lo hace wp_new_comment(), usado por el formulario web).
 * Por eso la respuesta del bot no vuelve a pasar por aquí.
 *
 * @param int        $comment_id  ID del comentario recién guardado.
 * @param int|string $approved    1 aprobado, 0 pendiente de moderación, 'spam'.
 * @param array      $commentdata Datos del comentario.
 */
function fdx_capturar_comentario( $comment_id, $approved, $commentdata = array() ) {
	global $wpdb;

	// No analizamos spam ni pingbacks/trackbacks: solo comentarios normales.
	if ( 'spam' === $approved ) {
		return;
	}
	$tipo = isset( $commentdata['comment_type'] ) ? $commentdata['comment_type'] : 'comment';
	if ( ! in_array( $tipo, array( '', 'comment' ), true ) ) {
		return;
	}

	$comentario = get_comment( $comment_id );
	if ( ! $comentario ) {
		return;
	}

	// Texto plano, recortado a 500 caracteres (límite del enunciado).
	$texto = fdx_recortar( wp_strip_all_tags( $comentario->comment_content ), FDX_MAX_TEXTO );
	if ( '' === $texto ) {
		return;
	}

	// PERSISTENCIA: guardamos el texto capturado en la tabla propia.
	$wpdb->insert(
		fdx_nombre_tabla(),
		array(
			'comment_id' => (int) $comment_id,
			'post_id'    => (int) $comentario->comment_post_ID,
			'texto'      => $texto,
			'estado'     => 'pendiente',
			'creado'     => current_time( 'mysql' ),
		),
		array( '%d', '%d', '%s', '%s', '%s' )
	);
	$fila_id = (int) $wpdb->insert_id;
	if ( ! $fila_id ) {
		return;
	}

	// Seguimos con el análisis (Tasca 3) y la respuesta (Tasca 4).
	fdx_procesar( $fila_id, $comentario, $texto );
}
add_action( 'comment_post', 'fdx_capturar_comentario', 10, 3 );

/* =====================================================================
 * FUNCIÓN CLAVE 3: ENVÍO A LA API DE IA (Tasca 3 y 4)
 * ===================================================================== */

/**
 * Envía un prompt a Ollama y devuelve el texto que contesta la IA.
 *
 * Qué hace, paso a paso:
 *  1. Construye el cuerpo JSON: modelo, prompt, stream=false (una sola respuesta, no a trozos).
 *  2. Lo envía por HTTP POST a la api_url configurada (wp_remote_post).
 *  3. Comprueba que no hay error de red y que el código HTTP es 200.
 *  4. Decodifica el JSON y extrae el campo "response" (el texto generado).
 *
 * @return string|WP_Error  Texto de la IA o error.
 */
function fdx_llamar_ollama( $prompt, $cfg ) {
	$cuerpo = array(
		'model'   => $cfg['modelo'],
		'prompt'  => $prompt,
		'stream'  => false,
		'options' => array( 'temperature' => 0.2 ),   // poca "creatividad": respuestas más estables
	);
	// qwen3 es un modelo que "piensa" antes de contestar; lo desactivamos para ir más rápido.
	if ( false !== stripos( $cfg['modelo'], 'qwen3' ) ) {
		$cuerpo['think'] = false;
	}

	$respuesta = wp_remote_post(
		$cfg['api_url'],
		array(
			'timeout' => 120,
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( $cuerpo ),
		)
	);

	if ( is_wp_error( $respuesta ) ) {
		return $respuesta;   // error de red: Ollama apagado, nombre no resuelve, timeout...
	}
	$codigo = (int) wp_remote_retrieve_response_code( $respuesta );
	if ( 200 !== $codigo ) {
		return new WP_Error( 'fdx_http', 'Ollama respondió con código HTTP ' . $codigo );
	}
	$datos = json_decode( wp_remote_retrieve_body( $respuesta ), true );
	if ( ! is_array( $datos ) || ! isset( $datos['response'] ) ) {
		return new WP_Error( 'fdx_json', 'La respuesta de Ollama no tiene el campo "response"' );
	}
	return fdx_quitar_pensamiento( (string) $datos['response'] );
}

/**
 * Orquesta Tasca 3 y Tasca 4 para una fila ya guardada.
 */
function fdx_procesar( $fila_id, $comentario, $texto ) {
	$cfg = fdx_get_config();

	// ---- Tasca 3: análisis de sentimiento ----
	$prompt1 = strtr(
		$cfg['prompt_analisis'],
		array(
			'{llista_sentiments}' => implode( ', ', $cfg['sentimientos_lista'] ),
			'{text_usuari}'       => $texto,
		)
	);
	$salida = fdx_llamar_ollama( $prompt1, $cfg );
	if ( is_wp_error( $salida ) ) {
		fdx_actualizar_fila( $fila_id, array( 'estado' => 'error', 'detalle' => $salida->get_error_message() ) );
		return;
	}

	$etiqueta = fdx_extraer_etiqueta( $salida, $cfg['sentimientos_lista'] );
	if ( null === $etiqueta ) {
		fdx_actualizar_fila(
			$fila_id,
			array(
				'estado'  => 'error',
				'detalle' => 'La IA no devolvió ninguna etiqueta de la lista: ' . fdx_recortar( $salida, 120 ),
			)
		);
		return;
	}
	// PERSISTENCIA: etiqueta asociada al texto original (misma fila).
	fdx_actualizar_fila( $fila_id, array( 'sentimiento' => $etiqueta, 'estado' => 'analizado' ) );

	// ---- Tasca 4: respuesta automática ----
	$prompt2 = strtr(
		$cfg['prompt_respuesta'],
		array(
			'{sentiment}'   => $etiqueta,
			'{text_usuari}' => $texto,
		)
	);
	$salida2 = fdx_llamar_ollama( $prompt2, $cfg );
	if ( is_wp_error( $salida2 ) ) {
		fdx_actualizar_fila( $fila_id, array( 'estado' => 'error', 'detalle' => $salida2->get_error_message() ) );
		return;
	}
	$respuesta = fdx_limpiar_respuesta( $salida2 );
	if ( '' === $respuesta ) {
		fdx_actualizar_fila( $fila_id, array( 'estado' => 'error', 'detalle' => 'La IA devolvió una respuesta vacía' ) );
		return;
	}

	// PUBLICACIÓN: comentario hijo, visible en el frontal.
	$reply_id = fdx_publicar_respuesta( $comentario, $respuesta, $etiqueta );

	// PERSISTENCIA: respuesta generada.
	fdx_actualizar_fila(
		$fila_id,
		array(
			'respuesta'        => $respuesta,
			'reply_comment_id' => $reply_id ? (int) $reply_id : null,
			'estado'           => $reply_id ? 'completado' : 'error',
			'detalle'          => $reply_id ? null : 'No se pudo publicar el comentario de respuesta',
		)
	);
}

/**
 * Publica la respuesta como comentario hijo del comentario original (visible en el frontal).
 */
function fdx_publicar_respuesta( $comentario, $respuesta, $etiqueta ) {
	$reply_id = wp_insert_comment(
		array(
			'comment_post_ID'      => (int) $comentario->comment_post_ID,
			'comment_parent'       => (int) $comentario->comment_ID,
			'comment_author'       => 'FD Expres (resposta automàtica)',
			'comment_author_email' => '',
			'comment_author_url'   => '',
			'comment_content'      => $respuesta,
			'comment_type'         => 'comment',
			'comment_approved'     => 1,
			'user_id'              => 0,
		)
	);
	if ( $reply_id ) {
		add_comment_meta( $reply_id, '_fdx_respuesta_automatica', 1, true );
		add_comment_meta( $reply_id, '_fdx_sentimiento', $etiqueta, true );
	}
	return $reply_id;
}

/* =====================================================================
 * FUNCIONES AUXILIARES (limpieza de lo que devuelve la IA)
 * ===================================================================== */

/** Actualiza campos de una fila de la tabla propia. */
function fdx_actualizar_fila( $fila_id, $campos ) {
	global $wpdb;
	if ( isset( $campos['detalle'] ) ) {
		$campos['detalle'] = fdx_recortar( $campos['detalle'], 255 );
	}
	$wpdb->update( fdx_nombre_tabla(), $campos, array( 'id' => (int) $fila_id ) );
}

/** Recorta a $max caracteres (cuenta caracteres, no bytes, para no romper tildes). */
function fdx_recortar( $texto, $max ) {
	$texto = trim( (string) $texto );
	if ( function_exists( 'mb_substr' ) ) {
		return mb_substr( $texto, 0, $max, 'UTF-8' );
	}
	return substr( $texto, 0, $max );
}

/** Quita el bloque <think>...</think> que algunos modelos (qwen3) añaden antes de la respuesta. */
function fdx_quitar_pensamiento( $texto ) {
	$texto = preg_replace( '#<think>.*?</think>#si', '', $texto );
	$texto = preg_replace( '#^.*?</think>#si', '', $texto );   // por si solo viene el cierre
	return trim( $texto );
}

/** Quita acentos y mayúsculas para comparar etiquetas ("Alegría." == "alegria"). */
function fdx_normalizar( $texto ) {
	$texto = remove_accents( (string) $texto );
	$texto = function_exists( 'mb_strtolower' ) ? mb_strtolower( $texto, 'UTF-8' ) : strtolower( $texto );
	return trim( preg_replace( '/[^a-z0-9]+/', ' ', $texto ) );
}

/**
 * Busca en la salida de la IA cuál de las etiquetas configuradas ha devuelto.
 * 1) Si la salida es exactamente una etiqueta, esa.
 * 2) Si no, la etiqueta que aparece antes dentro del texto.
 * Devuelve la etiqueta tal como está escrita en la lista, o null si no hay ninguna.
 */
function fdx_extraer_etiqueta( $salida, $lista ) {
	$norm = ' ' . fdx_normalizar( $salida ) . ' ';
	$mejor     = null;
	$mejor_pos = PHP_INT_MAX;

	foreach ( $lista as $etiqueta ) {
		$e = fdx_normalizar( $etiqueta );
		if ( '' === $e ) {
			continue;
		}
		if ( trim( $norm ) === $e ) {
			return $etiqueta;                 // coincidencia exacta
		}
		$pos = strpos( $norm, ' ' . $e . ' ' );   // palabra completa
		if ( false !== $pos && $pos < $mejor_pos ) {
			$mejor     = $etiqueta;
			$mejor_pos = $pos;
		}
	}
	return $mejor;
}

/** Deja la respuesta lista para publicar: sin comillas envolventes, una sola línea de espacios y máx. 200 caracteres. */
function fdx_limpiar_respuesta( $texto ) {
	$texto = fdx_quitar_pensamiento( $texto );
	$texto = trim( preg_replace( '/\s+/u', ' ', $texto ) );
	// Comillas envolventes (con /u para no romper caracteres con tilde).
	$texto = preg_replace( '/^["\'«»“”\s]+|["\'«»“”\s]+$/u', '', $texto );
	if ( function_exists( 'mb_strlen' ) && mb_strlen( $texto, 'UTF-8' ) > FDX_MAX_RESPUESTA ) {
		$corte  = mb_substr( $texto, 0, FDX_MAX_RESPUESTA, 'UTF-8' );
		$espacio = mb_strrpos( $corte, ' ', 0, 'UTF-8' );
		// Cortamos en el último espacio para no partir una palabra (si hay uno razonablemente cerca).
		if ( false !== $espacio && $espacio > FDX_MAX_RESPUESTA * 0.6 ) {
			$corte = mb_substr( $corte, 0, $espacio, 'UTF-8' );
		}
		$texto = rtrim( $corte, " ,;:-" );
	}
	return $texto;
}

/* =====================================================================
 * PANEL DE CONFIGURACIÓN (Tasca 2) en Ajustes > FDExpres Sentiment
 * ===================================================================== */

function fdx_menu_ajustes() {
	add_options_page(
		'FDExpres Sentiment',
		'FDExpres Sentiment',
		'manage_options',          // solo administradores
		'fdexpres-sentiment',
		'fdx_pagina_ajustes'
	);
}
add_action( 'admin_menu', 'fdx_menu_ajustes' );

/** Enlace "Ajustes" en la lista de plugins. */
function fdx_enlace_ajustes( $enlaces ) {
	$url = admin_url( 'options-general.php?page=fdexpres-sentiment' );
	array_unshift( $enlaces, '<a href="' . esc_url( $url ) . '">Ajustes</a>' );
	return $enlaces;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'fdx_enlace_ajustes' );

/** Registra la opción para que WordPress la guarde (con nonce y permisos) a través de options.php. */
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
add_action( 'admin_init', 'fdx_registrar_ajustes' );

/** Limpia y valida lo que llega del formulario antes de guardarlo. */
function fdx_sanear_ajustes( $entrada ) {
	$anterior = fdx_get_config();
	$defecto  = fdx_valores_por_defecto();
	$entrada  = is_array( $entrada ) ? $entrada : array();
	$salida   = array();

	// Lista de sentimientos: mínimo 2 etiquetas.
	$lista = fdx_trocear_lista( isset( $entrada['sentimientos'] ) ? sanitize_textarea_field( $entrada['sentimientos'] ) : '' );
	if ( count( $lista ) < 2 ) {
		add_settings_error( FDX_OPCION, 'fdx_lista', 'La lista de sentimientos necesita al menos 2 etiquetas. Se mantiene la anterior.' );
		$lista = $anterior['sentimientos_lista'];
	}
	$salida['sentimientos'] = implode( ', ', $lista );

	// api_url: debe ser una URL http(s).
	$url = isset( $entrada['api_url'] ) ? esc_url_raw( trim( $entrada['api_url'] ), array( 'http', 'https' ) ) : '';
	if ( '' === $url ) {
		add_settings_error( FDX_OPCION, 'fdx_url', 'La api_url no es una URL http(s) válida. Se mantiene la anterior.' );
		$url = $anterior['api_url'];
	}
	$salida['api_url'] = $url;

	// Modelo y prompts: texto; si se dejan vacíos, vuelve el valor por defecto.
	$modelo = isset( $entrada['modelo'] ) ? sanitize_text_field( $entrada['modelo'] ) : '';
	$salida['modelo'] = '' !== $modelo ? $modelo : $defecto['modelo'];

	foreach ( array( 'prompt_analisis', 'prompt_respuesta' ) as $campo ) {
		$valor = isset( $entrada[ $campo ] ) ? sanitize_textarea_field( $entrada[ $campo ] ) : '';
		$salida[ $campo ] = '' !== trim( $valor ) ? $valor : $defecto[ $campo ];
	}
	return $salida;
}

/** Dibuja la página de ajustes y, debajo, los últimos registros guardados. */
function fdx_pagina_ajustes() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	global $wpdb;
	$cfg   = fdx_get_config();
	$tabla = fdx_nombre_tabla();
	// La tabla es nuestra y el nombre no viene del usuario; el LIMIT es un entero fijo.
	$filas = $wpdb->get_results( "SELECT * FROM $tabla ORDER BY id DESC LIMIT 20" ); // phpcs:ignore WordPress.DB.PreparedSQL
	?>
	<div class="wrap">
		<h1>FDExpres Sentiment</h1>
		<?php settings_errors( FDX_OPCION ); ?>
		<form method="post" action="options.php">
			<?php settings_fields( 'fdx_grupo' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="fdx_sentimientos">Lista de sentimientos</label></th>
					<td>
						<input type="text" id="fdx_sentimientos" class="large-text" name="<?php echo esc_attr( FDX_OPCION ); ?>[sentimientos]" value="<?php echo esc_attr( $cfg['sentimientos'] ); ?>">
						<p class="description">Etiquetas separadas por comas. La IA debe elegir una de ellas.</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="fdx_api_url">api_url de la IA (Ollama)</label></th>
					<td>
						<input type="url" id="fdx_api_url" class="large-text" name="<?php echo esc_attr( FDX_OPCION ); ?>[api_url]" value="<?php echo esc_attr( $cfg['api_url'] ); ?>">
						<p class="description">Ejemplo: http://ollama:11434/api/generate</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="fdx_modelo">Modelo de IA</label></th>
					<td>
						<input type="text" id="fdx_modelo" class="regular-text" name="<?php echo esc_attr( FDX_OPCION ); ?>[modelo]" value="<?php echo esc_attr( $cfg['modelo'] ); ?>">
						<p class="description">Ejemplo: qwen3:0.6b (debe estar descargado en Ollama).</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="fdx_prompt_analisis">Prompt de análisis de sentimiento</label></th>
					<td>
						<textarea id="fdx_prompt_analisis" class="large-text code" rows="12" name="<?php echo esc_attr( FDX_OPCION ); ?>[prompt_analisis]"><?php echo esc_textarea( $cfg['prompt_analisis'] ); ?></textarea>
						<p class="description">Marcadores: {llista_sentiments} y {text_usuari}.</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="fdx_prompt_respuesta">Prompt de generación de respuesta</label></th>
					<td>
						<textarea id="fdx_prompt_respuesta" class="large-text code" rows="14" name="<?php echo esc_attr( FDX_OPCION ); ?>[prompt_respuesta]"><?php echo esc_textarea( $cfg['prompt_respuesta'] ); ?></textarea>
						<p class="description">Marcadores: {sentiment} y {text_usuari}. La respuesta se recorta siempre a <?php echo (int) FDX_MAX_RESPUESTA; ?> caracteres.</p>
					</td>
				</tr>
			</table>
			<?php submit_button( 'Guardar cambios' ); ?>
		</form>

		<h2>Últimos registros</h2>
		<table class="widefat striped">
			<thead>
				<tr><th>ID</th><th>Comentario</th><th>Texto capturado</th><th>Sentimiento</th><th>Respuesta automática</th><th>Estado</th><th>Fecha</th></tr>
			</thead>
			<tbody>
			<?php if ( empty( $filas ) ) : ?>
				<tr><td colspan="7">Todavía no hay registros.</td></tr>
			<?php else : ?>
				<?php foreach ( $filas as $f ) : ?>
					<tr>
						<td><?php echo (int) $f->id; ?></td>
						<td><?php echo (int) $f->comment_id; ?></td>
						<td><?php echo esc_html( $f->texto ); ?></td>
						<td><strong><?php echo esc_html( $f->sentimiento ); ?></strong></td>
						<td><?php echo esc_html( $f->respuesta ); ?></td>
						<td><?php echo esc_html( $f->estado ); ?><?php echo $f->detalle ? ' (' . esc_html( $f->detalle ) . ')' : ''; ?></td>
						<td><?php echo esc_html( $f->creado ); ?></td>
					</tr>
				<?php endforeach; ?>
			<?php endif; ?>
			</tbody>
		</table>
	</div>
	<?php
}
