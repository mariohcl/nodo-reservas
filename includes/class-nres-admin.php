<?php
/**
 * Panel: Agenda, Servicios, Profesionales y Ajustes.
 */
defined( 'ABSPATH' ) || exit;

class NRES_Admin {

	const PERMISO = 'manage_woocommerce';

	public static function iniciar() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		foreach ( array( 'reserva', 'estado', 'servicio', 'profesional', 'semana', 'borrar', 'correos', 'ajustes', 'importar' ) as $a ) {
			add_action( 'admin_post_nres_' . $a, array( __CLASS__, 'post_' . $a ) );
		}
		add_filter( 'plugin_action_links_' . plugin_basename( NRES_FILE ), function ( $l ) {
			array_unshift( $l, '<a href="' . esc_url( self::url( 'nres-ajustes' ) ) . '">Ajustes</a>' );
			return $l;
		} );
	}

	public static function menu() {
		add_menu_page( 'Reservas', 'Reservas', self::PERMISO, 'nres', array( __CLASS__, 'pagina_agenda' ), 'dashicons-calendar-alt', 56 );
		add_submenu_page( 'nres', 'Agenda', 'Agenda', self::PERMISO, 'nres', array( __CLASS__, 'pagina_agenda' ) );
		add_submenu_page( 'nres', 'Servicios', 'Servicios', self::PERMISO, 'nres-servicios', array( __CLASS__, 'pagina_servicios' ) );
		add_submenu_page( 'nres', 'Profesionales', 'Profesionales', self::PERMISO, 'nres-profesionales', array( __CLASS__, 'pagina_profesionales' ) );
		add_submenu_page( 'nres', 'Correos', 'Correos', self::PERMISO, 'nres-correos', array( __CLASS__, 'pagina_correos' ) );
		add_submenu_page( 'nres', 'Ajustes', 'Ajustes', self::PERMISO, 'nres-ajustes', array( __CLASS__, 'pagina_ajustes' ) );
	}

	public static function assets() {
		$page = sanitize_key( $_GET['page'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( 0 !== strpos( $page, 'nres' ) ) {
			return;
		}
		if ( 'nres-profesionales' === $page ) {
			wp_enqueue_media();
		}
		wp_enqueue_style( 'nres-admin', NRES_URL . 'assets/admin.css', array(), filemtime( NRES_DIR . 'assets/admin.css' ) );
		wp_enqueue_script( 'nres-admin', NRES_URL . 'assets/admin.js', array(), filemtime( NRES_DIR . 'assets/admin.js' ), true );
	}

	/* ---------- Utilidades ---------- */

	private static function url( $page, array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => $page ), $args ), admin_url( 'admin.php' ) );
	}

	private static function verificar( $accion ) {
		if ( ! current_user_can( self::PERMISO ) ) {
			wp_die( 'No tienes permiso para hacer esto.', 403 );
		}
		check_admin_referer( 'nres_' . $accion );
	}

	private static function volver( $page, $mensaje, $tipo = 'success', array $args = array() ) {
		set_transient( 'nres_aviso_' . get_current_user_id(), array( $mensaje, $tipo ), 60 );
		wp_safe_redirect( self::url( $page, $args ) );
		exit;
	}

	/**
	 * Cabecera de todas las pantallas: secciones del plugin, enlace para volver, título y avisos.
	 *
	 * @param array $volver [ texto, url ] en las pantallas interiores.
	 * @param array $accion [ texto, url ] botón principal de la lista.
	 */
	private static function cabecera( $seccion, $titulo, array $volver = array(), array $accion = array() ) {
		echo '<div class="wrap nres-admin"><nav class="nres-secciones" aria-label="Secciones de Reservas">';
		foreach ( array( 'nres' => 'Agenda', 'nres-servicios' => 'Servicios', 'nres-profesionales' => 'Profesionales', 'nres-correos' => 'Correos', 'nres-ajustes' => 'Ajustes' ) as $slug => $t ) {
			echo '<a href="' . esc_url( self::url( $slug ) ) . '"' . ( $slug === $seccion ? ' class="activa" aria-current="page"' : '' ) . '>' . esc_html( $t ) . '</a>';
		}
		echo '</nav>';
		if ( $volver ) {
			echo '<a class="nres-volver" href="' . esc_url( $volver[1] ) . '">← ' . esc_html( $volver[0] ) . '</a>';
		}
		echo '<h1 class="wp-heading-inline">' . esc_html( $titulo ) . '</h1>';
		if ( $accion ) {
			echo ' <a class="page-title-action" href="' . esc_url( $accion[1] ) . '">' . esc_html( $accion[0] ) . '</a>';
		}
		echo '<hr class="wp-header-end">';
		self::aviso();
	}

	private static function aviso() {
		$a = get_transient( 'nres_aviso_' . get_current_user_id() );
		if ( $a ) {
			delete_transient( 'nres_aviso_' . get_current_user_id() );
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $a[1] ), esc_html( $a[0] ) );
		}
		$tz = wp_timezone_string();
		if ( in_array( $tz, array( 'UTC', '+00:00' ), true ) ) {
			echo '<div class="notice notice-warning"><p>El sitio está en hora UTC. Cambia la zona horaria a <strong>Santiago</strong> en <a href="' . esc_url( admin_url( 'options-general.php' ) ) . '">Ajustes › Generales</a> o las horas disponibles saldrán corridas.</p></div>';
		} elseif ( '-' === $tz[0] || '+' === $tz[0] ) {
			echo '<div class="notice notice-warning"><p>La zona horaria del sitio es fija (' . esc_html( $tz ) . '). Elige la ciudad <strong>Santiago</strong> en <a href="' . esc_url( admin_url( 'options-general.php' ) ) . '">Ajustes › Generales</a> para que el cambio de hora se aplique solo.</p></div>';
		}
	}

	/**
	 * Lista de horas cada 30 minutos. "Otra hora…" deja escribir una exacta (lo hace admin.js).
	 *
	 * @param string $vacio Texto de la opción sin hora; '' si la hora es obligatoria.
	 */
	private static function campo_hora( $nombre, $valor, $etiqueta, $vacio = '', $extra = '' ) {
		$horas = array();
		for ( $m = 360; $m <= 1410; $m += 30 ) {
			$horas[] = NRES_Agenda::hhmm( $m );
		}
		if ( $valor && ! in_array( $valor, $horas, true ) ) {
			$horas[] = $valor;
			sort( $horas );
		}
		echo '<select class="nres-hora-campo" name="' . esc_attr( $nombre ) . '" aria-label="' . esc_attr( $etiqueta ) . '" ' . $extra . '>'; // phpcs:ignore WordPress.Security.EscapeOutput -- $extra es fijo en el código.
		if ( '' !== $vacio ) {
			echo '<option value="">' . esc_html( $vacio ) . '</option>';
		}
		foreach ( $horas as $h ) {
			echo '<option' . selected( $h, $valor, false ) . '>' . esc_html( $h ) . '</option>';
		}
		echo '<option value="otra">Otra hora…</option></select>';
	}

	/** Próxima hora que un cliente puede tomar con este profesional, o '' si no hay. */
	private static function proxima_hora( $profesional_id ) {
		$hoy    = current_time( 'Y-m-d' );
		$ultimo = current_datetime()->modify( '+' . max( 1, (int) NRES_Datos::ajuste( 'max_dias' ) ) . ' days' )->format( 'Y-m-d' );
		$mejor  = '';
		foreach ( NRES_Datos::servicios_de( $profesional_id ) as $sid ) {
			$s = NRES_Datos::servicio( $sid );
			if ( ! $s || ! $s->activo ) {
				continue;
			}
			$dias = NRES_Agenda::disponibles( $s, array( $profesional_id ), $hoy, $ultimo );
			if ( $dias ) {
				$dia   = array_key_first( $dias );
				$hora  = $dia . ' ' . array_key_first( $dias[ $dia ] ) . ':00';
				$mejor = '' === $mejor ? $hora : min( $mejor, $hora );
			}
		}
		return $mejor;
	}

	private static function txt( $k ) {
		return isset( $_POST[ $k ] ) && is_string( $_POST[ $k ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
	}

	private static function formulario( $accion, array $ocultos = array(), $clase = '' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="' . esc_attr( $clase ) . '">';
		echo '<input type="hidden" name="action" value="nres_' . esc_attr( $accion ) . '">';
		wp_nonce_field( 'nres_' . $accion );
		foreach ( $ocultos as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
	}

	private static function opciones( array $filas, $actual ) {
		foreach ( $filas as $v => $t ) {
			echo '<option value="' . esc_attr( $v ) . '"' . selected( (string) $v, (string) $actual, false ) . '>' . esc_html( $t ) . '</option>';
		}
	}

	private static function fecha_valida( $f ) {
		return (bool) preg_match( '/^\d{4}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/', $f );
	}

	private static function hora_valida( $h ) {
		return (bool) preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $h );
	}

	/* ---------- Agenda ---------- */

	public static function pagina_agenda() {
		// phpcs:disable WordPress.Security.NonceVerification
		if ( isset( $_GET['editar'] ) ) {
			self::ficha_reserva( absint( $_GET['editar'] ) );
			return;
		}
		global $wpdb;
		$hoy    = current_time( 'Y-m-d' );
		$ver    = sanitize_key( $_GET['ver'] ?? 'proximas' );
		$prof   = absint( $_GET['prof'] ?? 0 );
		$estado = sanitize_key( $_GET['estado'] ?? 'activas' );
		// phpcs:enable

		$vistas  = array( 'hoy' => 'Hoy', 'proximas' => 'Próximas', 'pasadas' => 'Pasadas' );
		$ver     = isset( $vistas[ $ver ] ) ? $ver : 'proximas';
		$nombres = wp_list_pluck( NRES_Datos::profesionales(), 'nombre', 'id' );
		$servs   = wp_list_pluck( NRES_Datos::servicios(), 'nombre', 'id' );

		$donde = 'hoy' === $ver ? $wpdb->prepare( 'inicio >= %s AND inicio <= %s', "$hoy 00:00:00", "$hoy 23:59:59" )
			: ( 'pasadas' === $ver ? $wpdb->prepare( 'inicio < %s', "$hoy 00:00:00" ) : $wpdb->prepare( 'inicio >= %s', "$hoy 00:00:00" ) );
		if ( $prof ) {
			$donde .= $wpdb->prepare( ' AND profesional_id = %d', $prof );
		}
		if ( 'activas' === $estado ) {
			$donde .= $wpdb->prepare( " AND ( estado IN ('confirmada','conflicto') OR ( estado = 'pendiente' AND expira > %d ) )", time() );
		} elseif ( isset( NRES_Reservas::estados()[ $estado ] ) ) {
			$donde .= $wpdb->prepare( ' AND estado = %s', $estado );
		}
		$reservas   = $wpdb->get_results( 'SELECT * FROM ' . NRES_Datos::t( 'reservas' ) . " WHERE $donde ORDER BY inicio " . ( 'pasadas' === $ver ? 'DESC' : 'ASC' ) . ' LIMIT 300' );
		$conflictos = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . NRES_Datos::t( 'reservas' ) . " WHERE estado = 'conflicto'" );

		self::cabecera( 'nres', 'Agenda', array(), array( 'Agendar una hora', self::url( 'nres', array( 'editar' => 0 ) ) ) );
		if ( $conflictos && 'conflicto' !== $estado ) {
			echo '<div class="notice notice-error"><p>Hay ' . (int) $conflictos . ' pago(s) recibidos cuya hora ya estaba tomada. <a href="' . esc_url( self::url( 'nres', array( 'estado' => 'conflicto' ) ) ) . '">Revisar y reagendar</a></p></div>';
		}

		echo '<form method="get" class="nres-filtros"><input type="hidden" name="page" value="nres">';
		echo '<select name="ver" aria-label="Período">';
		self::opciones( $vistas, $ver );
		echo '</select> <select name="prof" aria-label="Profesional">';
		self::opciones( array( 0 => 'Todos los profesionales' ) + $nombres, $prof );
		echo '</select> <select name="estado" aria-label="Estado">';
		self::opciones( array( 'activas' => 'Activas', 'todas' => 'Todos los estados' ) + NRES_Reservas::estados(), $estado );
		echo '</select> <button class="button">Filtrar</button></form>';

		if ( ! $reservas ) {
			echo '<p class="nres-vacio">No hay reservas para mostrar con estos filtros.</p></div>';
			return;
		}

		$dia = '';
		echo '<table class="widefat nres-tabla"><thead><tr><th>Hora</th><th>Cliente</th><th>Servicio</th><th>Profesional</th><th>Estado</th><th>Pedido</th><th></th></tr></thead><tbody>';
		foreach ( $reservas as $r ) {
			if ( substr( $r->inicio, 0, 10 ) !== $dia ) {
				$dia = substr( $r->inicio, 0, 10 );
				echo '<tr class="nres-dia"><th colspan="7">' . esc_html( ucfirst( NRES_Datos::fecha( $r->inicio ) ) ) . '</th></tr>';
			}
			$order = $r->order_id ? wc_get_order( $r->order_id ) : null;
			$est   = 'pendiente' === $r->estado && $r->expira <= time() ? 'expirada' : $r->estado;
			echo '<tr><td class="nres-hora">' . esc_html( NRES_Datos::hora( $r->inicio ) . ' a ' . NRES_Datos::hora( $r->fin ) ) . '</td>';
			echo '<td><strong>' . esc_html( $r->nombre ) . '</strong><br>' . esc_html( implode( ' · ', array_filter( array( $r->telefono, $r->email ) ) ) );
			echo $r->comentario ? '<br><em>' . nl2br( esc_html( $r->comentario ) ) . '</em>' : '';
			echo '</td><td>' . esc_html( $servs[ $r->servicio_id ] ?? '(eliminado)' ) . '</td><td>' . esc_html( $nombres[ $r->profesional_id ] ?? '(eliminado)' ) . '</td>';
			echo '<td><span class="nres-estado ' . esc_attr( $est ) . '">' . esc_html( NRES_Reservas::estados()[ $est ] ) . '</span></td><td>';
			if ( $order ) {
				echo '<a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a><br>' . esc_html( NRES_Datos::precio( $r->precio ) );
			} else {
				echo esc_html( 'panel' === $r->origen ? 'Agendada a mano' : ( 'amelia' === $r->origen ? 'Viene de Amelia' : '—' ) );
			}
			echo '</td><td class="nres-acciones">';
			if ( in_array( $est, array( 'confirmada', 'conflicto' ), true ) ) {
				echo '<a class="button button-small" href="' . esc_url( self::url( 'nres', array( 'editar' => $r->id ) ) ) . '">Reagendar</a>';
				self::formulario( 'estado', array( 'id' => $r->id ), 'nres-confirmar' );
				echo '<button class="button button-small button-link-delete" data-confirmar="' . esc_attr( 'Se cancelará la hora de ' . $r->nombre . ' y se le avisará por correo.' . ( $order ? ' El dinero no se devuelve solo: eso se hace en el pedido #' . $order->get_order_number() . '.' : '' ) ) . '">Cancelar hora</button></form>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	private static function ficha_reserva( $id ) {
		$r = $id ? NRES_Reservas::obtener( $id ) : null;
		self::cabecera( 'nres', $r ? 'Reagendar hora' : 'Agendar una hora', array( 'Volver a la agenda', self::url( 'nres' ) ) );
		if ( $id && ! $r ) {
			echo '<p>Esa reserva no existe.</p></div>';
			return;
		}
		$servs = wp_list_pluck( NRES_Datos::servicios( true ), 'nombre', 'id' );
		$profs = wp_list_pluck( NRES_Datos::profesionales( true ), 'nombre', 'id' );
		if ( ! $r && ( ! $servs || ! $profs ) ) {
			echo '<p>Primero crea al menos un servicio y un profesional.</p></div>';
			return;
		}

		self::formulario( 'reserva', array( 'id' => $id ), 'nres-cuidar' );
		echo '<table class="form-table"><tbody>';
		if ( $r ) {
			$s = NRES_Datos::servicio( $r->servicio_id );
			echo '<tr><th>Cliente</th><td>' . esc_html( $r->nombre ) . '</td></tr><tr><th>Servicio</th><td>' . esc_html( $s ? $s->nombre : '(eliminado)' ) . '</td></tr>';
			echo '<tr><th>Hora actual</th><td>' . esc_html( NRES_Datos::fecha( $r->inicio ) . ', ' . NRES_Datos::hora( $r->inicio ) ) . '</td></tr>';
			$profs += array( $r->profesional_id => (string) ( NRES_Datos::profesional( $r->profesional_id )->nombre ?? '(eliminado)' ) );
		} else {
			echo '<tr><th><label for="servicio">Servicio</label></th><td><select id="servicio" name="servicio">';
			self::opciones( $servs, 0 );
			echo '</select></td></tr>';
		}
		echo '<tr><th><label for="profesional">Profesional</label></th><td><select id="profesional" name="profesional">';
		self::opciones( $profs, $r ? $r->profesional_id : 0 );
		echo '</select></td></tr>';
		echo '<tr><th><label for="dia">Fecha y hora</label></th><td><input type="date" id="dia" name="dia" required value="' . esc_attr( $r ? substr( $r->inicio, 0, 10 ) : '' ) . '"> ';
		self::campo_hora( 'hora', $r ? NRES_Datos::hora( $r->inicio ) : '', 'Hora', $r ? '' : 'Elige la hora', 'required' );
		echo '<p class="description">Desde aquí se puede agendar fuera del horario semanal. Solo se impide si choca con otra hora o con un bloqueo.</p></td></tr>';
		if ( ! $r ) {
			echo '<tr><th><label for="nombre">Nombre</label></th><td><input type="text" class="regular-text" id="nombre" name="nombre" required></td></tr>';
			echo '<tr><th><label for="email">Correo</label></th><td><input type="email" class="regular-text" id="email" name="email"></td></tr>';
			echo '<tr><th><label for="telefono">Teléfono</label></th><td><input type="text" class="regular-text" id="telefono" name="telefono"></td></tr>';
			echo '<tr><th><label for="comentario">Comentario</label></th><td><textarea class="large-text" rows="3" id="comentario" name="comentario"></textarea></td></tr>';
		}
		echo '<tr><th>Aviso</th><td><label><input type="checkbox" name="avisar" value="1" checked> Enviar correo al cliente y al profesional</label></td></tr></tbody></table>';
		submit_button( $r ? 'Guardar nueva hora' : 'Agendar' );
		echo '</form></div>';
	}

	public static function post_reserva() {
		self::verificar( 'reserva' );
		$id   = absint( $_POST['id'] ?? 0 );
		$dia  = self::txt( 'dia' );
		$hora = substr( self::txt( 'hora' ), 0, 5 );
		$prof = NRES_Datos::profesional( absint( $_POST['profesional'] ?? 0 ) );
		$av   = ! empty( $_POST['avisar'] );
		if ( ! $prof || ! self::fecha_valida( $dia ) || ! self::hora_valida( $hora ) ) {
			self::volver( 'nres', 'Revisa el profesional, la fecha y la hora.', 'error', array( 'editar' => $id ) );
		}

		if ( $id ) {
			$res = NRES_Reservas::reagendar( $id, $prof->id, "$dia $hora:00", $av );
		} else {
			$s = NRES_Datos::servicio( absint( $_POST['servicio'] ?? 0 ) );
			if ( ! $s || '' === self::txt( 'nombre' ) ) {
				self::volver( 'nres', 'Falta el servicio o el nombre del cliente.', 'error', array( 'editar' => 0 ) );
			}
			$res = NRES_Reservas::crear_manual( $s, $prof->id, "$dia $hora:00", array(
				'nombre'     => self::txt( 'nombre' ),
				'email'      => sanitize_email( self::txt( 'email' ) ),
				'telefono'   => self::txt( 'telefono' ),
				'comentario' => sanitize_textarea_field( wp_unslash( $_POST['comentario'] ?? '' ) ),
			) );
			if ( ! is_wp_error( $res ) && $av ) {
				do_action( 'nres_reserva_confirmada', NRES_Reservas::obtener( $res ) );
			}
		}
		if ( is_wp_error( $res ) ) {
			self::volver( 'nres', $res->get_error_message(), 'error', array( 'editar' => $id ) );
		}
		self::volver( 'nres', $id ? 'Hora reagendada.' : 'Hora agendada.' );
	}

	public static function post_estado() {
		self::verificar( 'estado' );
		NRES_Reservas::cancelar( absint( $_POST['id'] ?? 0 ) );
		self::volver( 'nres', 'Hora cancelada. Volvió a quedar disponible en la agenda.' );
	}

	/* ---------- Servicios ---------- */

	public static function pagina_servicios() {
		// phpcs:ignore WordPress.Security.NonceVerification
		if ( isset( $_GET['editar'] ) ) {
			self::ficha_servicio( absint( $_GET['editar'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$nombres = wp_list_pluck( NRES_Datos::profesionales( true ), 'nombre', 'id' );
		self::cabecera( 'nres-servicios', 'Servicios', array(), array( 'Agregar servicio', self::url( 'nres-servicios', array( 'editar' => 0 ) ) ) );
		$lista = NRES_Datos::servicios();
		if ( ! $lista ) {
			echo '<p class="nres-vacio">Todavía no hay servicios.</p></div>';
			return;
		}
		echo '<table class="widefat striped nres-tabla"><thead><tr><th>Servicio</th><th>Duración</th><th>Precio</th><th>Profesionales</th><th>Shortcode directo</th><th>Estado</th><th></th></tr></thead><tbody>';
		foreach ( $lista as $s ) {
			$quienes = array_intersect_key( $nombres, array_flip( NRES_Datos::profesionales_de( $s->id ) ) );
			echo '<tr><td><strong><a href="' . esc_url( self::url( 'nres-servicios', array( 'editar' => $s->id ) ) ) . '">' . esc_html( $s->nombre ) . '</a></strong>' . ( $s->categoria ? '<br>' . esc_html( $s->categoria ) : '' ) . '</td>';
			echo '<td>' . (int) $s->duracion . ' min' . ( $s->pausa ? ' + ' . (int) $s->pausa . ' de pausa' : '' ) . '</td><td>' . esc_html( $s->precio > 0 ? NRES_Datos::precio( $s->precio ) : 'Sin costo' ) . '</td>';
			echo '<td>' . ( $quienes ? esc_html( implode( ', ', $quienes ) ) : '<span class="nres-estado conflicto">Sin asignar: no se muestra</span>' ) . '</td>';
			echo '<td><code>[nodo_reservas servicio="' . (int) $s->id . '"]</code></td><td>' . ( $s->activo ? 'Activo' : 'Oculto' ) . '</td><td class="nres-acciones"><a class="button button-small" href="' . esc_url( self::url( 'nres-servicios', array( 'editar' => $s->id ) ) ) . '">Editar</a></td></tr>';
		}
		echo '</tbody></table></div>';
	}

	private static function ficha_servicio( $id ) {
		$s = $id ? NRES_Datos::servicio( $id ) : (object) array( 'id' => 0, 'nombre' => '', 'categoria' => '', 'descripcion' => '', 'duracion' => 60, 'pausa' => 0, 'precio' => '', 'orden' => 0, 'activo' => 1 );
		self::cabecera( 'nres-servicios', $s && $id ? $s->nombre : 'Nuevo servicio', array( 'Volver a servicios', self::url( 'nres-servicios' ) ) );
		if ( ! $s ) {
			echo '<p>Ese servicio no existe.</p></div>';
			return;
		}
		$de     = $id ? NRES_Datos::profesionales_de( $id ) : array();
		$precio = '' === $s->precio ? '' : wc_format_decimal( $s->precio, wc_get_price_decimals(), true );

		self::formulario( 'servicio', array( 'id' => $id ), 'nres-cuidar' );
		echo '<table class="form-table"><tbody>';
		echo '<tr><th><label for="nombre">Nombre</label></th><td><input type="text" class="regular-text" id="nombre" name="nombre" required value="' . esc_attr( $s->nombre ) . '"></td></tr>';
		echo '<tr><th><label for="categoria">Categoría</label></th><td><input type="text" class="regular-text" id="categoria" name="categoria" list="nres-cats" value="' . esc_attr( $s->categoria ) . '"><datalist id="nres-cats">';
		foreach ( array_unique( array_filter( wp_list_pluck( NRES_Datos::servicios(), 'categoria' ) ) ) as $c ) {
			echo '<option value="' . esc_attr( $c ) . '">';
		}
		echo '</datalist><p class="description">Opcional. Agrupa los servicios en la agenda.</p></td></tr>';
		echo '<tr><th><label for="descripcion">Descripción breve</label></th><td><textarea class="large-text" rows="2" id="descripcion" name="descripcion">' . esc_textarea( $s->descripcion ) . '</textarea></td></tr>';
		echo '<tr><th>Ícono</th><td><div class="nres-iconos"><label title="Automático"><input type="radio" name="icono" value=""' . checked( '', (string) ( $s->icono ?? '' ), false ) . '><span class="nres-auto">Auto</span></label>';
		foreach ( NRES_Iconos::todos() as $k => $ic ) {
			echo '<label title="' . esc_attr( $ic[0] ) . '"><input type="radio" name="icono" value="' . esc_attr( $k ) . '" aria-label="' . esc_attr( $ic[0] ) . '"' . checked( $k, (string) ( $s->icono ?? '' ), false ) . '><span>' . NRES_Iconos::svg( $k ) . '</span></label>'; // phpcs:ignore WordPress.Security.EscapeOutput -- SVG fijo del plugin.
		}
		echo '</div><p class="description">Se muestra junto al servicio en la agenda. "Auto" elige uno según el nombre.</p></td></tr>';
		echo '<tr><th><label for="duracion">Duración</label></th><td><input type="number" class="small-text" id="duracion" name="duracion" min="5" max="720" step="5" required value="' . (int) $s->duracion . '"> minutos</td></tr>';
		echo '<tr><th><label for="pausa">Pausa después</label></th><td><input type="number" class="small-text" id="pausa" name="pausa" min="0" max="240" step="5" value="' . (int) $s->pausa . '"> minutos<p class="description">Tiempo libre antes de la siguiente atención.</p></td></tr>';
		echo '<tr><th><label for="precio">Precio</label></th><td><input type="number" id="precio" name="precio" min="0" step="' . ( wc_get_price_decimals() ? '0.01' : '1' ) . '" required value="' . esc_attr( $precio ) . '"> ' . esc_html( get_woocommerce_currency() ) . '<p class="description">Se cobra este monto exacto. Con 0 la hora se confirma sin pago.</p></td></tr>';
		echo '<tr><th>Quién lo realiza</th><td>';
		foreach ( NRES_Datos::profesionales() as $p ) {
			echo '<label class="nres-check"><input type="checkbox" name="profesionales[]" value="' . (int) $p->id . '"' . checked( in_array( (int) $p->id, $de, true ) || ( $id && in_array( $id, NRES_Datos::servicios_de( $p->id ), true ) ), true, false ) . '> ' . esc_html( $p->nombre ) . ( $p->activo ? '' : ' (oculto)' ) . '</label>';
		}
		echo NRES_Datos::profesionales() ? '' : 'Aún no hay profesionales. Los puedes asignar después.';
		echo '</td></tr><tr><th><label for="orden">Posición en la lista</label></th><td><input type="number" class="small-text" id="orden" name="orden" value="' . (int) $s->orden . '"><p class="description">El número más bajo aparece primero.</p></td></tr>';
		echo '<tr><th>Estado</th><td><label><input type="checkbox" name="activo" value="1"' . checked( $s->activo, 1, false ) . '> Se puede reservar en la web</label></td></tr></tbody></table>';
		submit_button( 'Guardar servicio' );
		echo '</form>';
		self::boton_borrar( 'servicios', $id, $s->nombre );
		echo '</div>';
	}

	public static function post_servicio() {
		self::verificar( 'servicio' );
		global $wpdb;
		$id    = absint( $_POST['id'] ?? 0 );
		$datos = array(
			'nombre'      => self::txt( 'nombre' ),
			'categoria'   => self::txt( 'categoria' ),
			'descripcion' => sanitize_textarea_field( wp_unslash( $_POST['descripcion'] ?? '' ) ),
			'icono'       => isset( NRES_Iconos::todos()[ self::txt( 'icono' ) ] ) ? self::txt( 'icono' ) : '',
			'duracion'    => min( 720, max( 5, absint( $_POST['duracion'] ?? 60 ) ) ),
			'pausa'       => min( 240, absint( $_POST['pausa'] ?? 0 ) ),
			'precio'      => max( 0, (float) self::txt( 'precio' ) ),
			'orden'       => (int) self::txt( 'orden' ),
			'activo'      => empty( $_POST['activo'] ) ? 0 : 1,
		);
		if ( '' === $datos['nombre'] ) {
			self::volver( 'nres-servicios', 'El servicio necesita un nombre.', 'error', array( 'editar' => $id ) );
		}
		if ( $id ) {
			$wpdb->update( NRES_Datos::t( 'servicios' ), $datos, array( 'id' => $id ) );
		} else {
			$wpdb->insert( NRES_Datos::t( 'servicios' ), $datos );
			$id = (int) $wpdb->insert_id;
		}
		$wpdb->delete( NRES_Datos::t( 'prof_serv' ), array( 'servicio_id' => $id ) );
		foreach ( array_unique( array_map( 'absint', (array) ( $_POST['profesionales'] ?? array() ) ) ) as $p ) {
			$wpdb->insert( NRES_Datos::t( 'prof_serv' ), array( 'profesional_id' => $p, 'servicio_id' => $id ) );
		}
		self::volver( 'nres-servicios', 'Servicio guardado.', 'success', array( 'editar' => $id ) );
	}

	/* ---------- Profesionales ---------- */

	public static function dias() {
		return array( 1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo' );
	}

	public static function pagina_profesionales() {
		// phpcs:disable WordPress.Security.NonceVerification
		if ( isset( $_GET['editar'] ) ) {
			self::ficha_profesional( absint( $_GET['editar'] ), sanitize_key( $_GET['tab'] ?? 'datos' ) );
			return;
		}
		// phpcs:enable
		self::cabecera( 'nres-profesionales', 'Profesionales', array(), array( 'Agregar profesional', self::url( 'nres-profesionales', array( 'editar' => 0 ) ) ) );
		$lista = NRES_Datos::profesionales();
		if ( ! $lista ) {
			echo '<p class="nres-vacio">Todavía no hay profesionales. Agrega el primero para empezar a recibir reservas.</p></div>';
			return;
		}
		$servs = wp_list_pluck( NRES_Datos::servicios(), 'nombre', 'id' );
		echo '<table class="widefat striped nres-tabla"><thead><tr><th>Profesional</th><th>Servicios</th><th>Horario</th><th>En la web</th><th></th></tr></thead><tbody>';
		foreach ( $lista as $p ) {
			$ir     = function ( $tab ) use ( $p ) {
				return esc_url( self::url_prof( $p->id, $tab ) );
			};
			$suyos  = array_intersect_key( $servs, array_flip( NRES_Datos::servicios_de( $p->id ) ) );
			$semana = NRES_Datos::semana( $p->id );
			$otras  = self::semanas_distintas( $p->id );
			echo '<tr><td><strong><a href="' . $ir( 'datos' ) . '">' . esc_html( $p->nombre ) . '</a></strong><br>' . esc_html( $p->especialidad ) . '</td>';
			echo '<td>' . ( $suyos ? esc_html( implode( ', ', $suyos ) ) : 'Ninguno' ) . '</td><td>';
			foreach ( $semana as $d => $tramos ) {
				echo esc_html( self::dias()[ $d ] . ': ' . self::texto_tramos( $tramos ) ) . '<br>';
			}
			echo $semana ? '' : 'Sin horario fijo<br>';
			if ( $otras ) {
				echo '<a href="' . esc_url( self::url_prof( $p->id, 'semana', array_key_first( $otras ) ) ) . '">' . ( 1 === count( $otras ) ? '1 semana con horario especial' : count( $otras ) . ' semanas con horario especial' ) . '</a>';
			}
			echo '</td><td>';
			$prox = $p->activo ? self::proxima_hora( $p->id ) : '';
			if ( ! $p->activo ) {
				echo '<span class="nres-estado">Oculto</span>';
			} elseif ( $prox ) {
				echo '<span class="nres-estado confirmada">Recibe reservas</span><br>Próxima hora libre: ' . esc_html( self::fecha_corta( $prox ) . ', ' . NRES_Datos::hora( $prox ) );
			} elseif ( ! $suyos ) {
				echo '<span class="nres-estado conflicto">No ofrece horas</span><br><a href="' . $ir( 'datos' ) . '">Asígnale un servicio</a>';
			} elseif ( ! $semana && ! $otras ) {
				echo '<span class="nres-estado conflicto">No ofrece horas</span><br><a href="' . $ir( 'horario' ) . '">Ponle un horario</a>';
			} else {
				echo '<span class="nres-estado conflicto">Sin horas libres</span><br><a href="' . $ir( 'semana' ) . '">Revisar sus semanas</a>';
			}
			echo '</td><td class="nres-acciones"><a class="button" href="' . $ir( 'datos' ) . '">Editar datos</a> <a class="button button-primary" href="' . $ir( $semana || ! $otras ? 'horario' : 'semana' ) . '">Horarios</a></td></tr>';
		}
		echo '</tbody></table></div>';
	}

	private static function url_prof( $id, $tab = 'datos', $semana = '' ) {
		return self::url( 'nres-profesionales', array_filter( array( 'editar' => (string) $id, 'tab' => $tab, 'semana' => $semana ), 'strlen' ) );
	}

	private static function texto_tramos( array $tramos ) {
		return implode( ' y ', array_map( function ( $t ) {
			return $t[0] . ' a ' . $t[1];
		}, $tramos ) );
	}

	/** "martes 15 de diciembre". */
	private static function fecha_corta( $mysql ) {
		return preg_replace( '/ de \d{4}$/', '', NRES_Datos::fecha( $mysql ) );
	}

	/** Semanas vigentes o futuras con horario especial. @return array [ lunes => texto ] */
	private static function semanas_distintas( $id ) {
		$s = array();
		foreach ( array_keys( NRES_Datos::especiales( $id, self::lunes( '' )->format( 'Y-m-d' ), '2999-12-31' ) ) as $f ) {
			$l                         = self::lunes( $f );
			$s[ $l->format( 'Y-m-d' ) ] = self::rango( $l );
		}
		return $s;
	}

	private static function fila_tramo( $dia, $desde = '09:00', $hasta = '13:00' ) {
		echo '<span class="nres-tramo">';
		self::campo_hora( "horario[$dia][desde][]", $desde, 'Desde' );
		echo ' a ';
		self::campo_hora( "horario[$dia][hasta][]", $hasta, 'Hasta' );
		echo ' <button type="button" class="button-link nres-quitar">Quitar</button></span>';
	}

	/** Un día del horario: interruptor, bloques y botón para sumar otro bloque. $pie es HTML ya escapado. */
	private static function fila_dia( $n, $titulo, array $tramos, $pie = '' ) {
		echo '<div class="nres-fila-dia" data-dia="' . (int) $n . '"><label class="nres-atiende"><input type="checkbox"' . checked( (bool) $tramos, true, false ) . '> <strong>' . esc_html( $titulo ) . '</strong></label><div class="nres-dia-cuerpo"><div class="nres-tramos">';
		foreach ( $tramos as $t ) {
			self::fila_tramo( $n, $t[0], $t[1] );
		}
		echo '</div><template>';
		self::fila_tramo( $n );
		echo '</template><span class="nres-no">No atiende</span> <button type="button" class="button-link nres-agregar">+ Agregar otro bloque</button>';
		echo $pie . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput
	}

	/** Días u horas en que no se atiende. Se usa en la ficha del profesional y en Ajustes. */
	private static function editor_bloqueos( $profesional_id ) {
		$fila = function ( $b = null ) {
			$todo = ! $b || ( '00:00' === NRES_Datos::hora( $b->inicio ) && '23:59' === NRES_Datos::hora( $b->fin ) );
			echo '<div class="nres-bloqueo"><label>Desde el <input type="date" name="bloqueo[desde][]" value="' . ( $b ? esc_attr( substr( $b->inicio, 0, 10 ) ) : '' ) . '"></label> ';
			self::campo_hora( 'bloqueo[h_desde][]', $todo ? '' : NRES_Datos::hora( $b->inicio ), 'Hora de inicio', 'Todo el día' );
			echo ' <label>hasta el <input type="date" name="bloqueo[hasta][]" value="' . ( $b ? esc_attr( substr( $b->fin, 0, 10 ) ) : '' ) . '"></label> ';
			self::campo_hora( 'bloqueo[h_hasta][]', $todo ? '' : NRES_Datos::hora( $b->fin ), 'Hora de término', 'Todo el día' );
			echo ' <input type="text" name="bloqueo[motivo][]" placeholder="Motivo (opcional)" aria-label="Motivo" value="' . ( $b ? esc_attr( $b->motivo ) : '' ) . '"> <button type="button" class="button-link nres-quitar">Quitar</button></div>';
		};
		echo '<div class="nres-bloqueos">';
		foreach ( NRES_Datos::bloqueos( $profesional_id ) as $b ) {
			$fila( $b );
		}
		echo '</div><template>';
		$fila();
		echo '</template><button type="button" class="button nres-agregar-bloqueo">+ Agregar días</button><p class="description">Para un solo día, pon la misma fecha en ambos lados. Las horas ya agendadas no se cancelan.</p>';
	}

	private static function ficha_profesional( $id, $tab ) {
		$p      = $id ? NRES_Datos::profesional( $id ) : (object) array( 'nombre' => '', 'especialidad' => '', 'email' => '', 'telefono' => '', 'foto_id' => 0, 'orden' => 0, 'activo' => 1 );
		$volver = array( 'Volver a profesionales', self::url( 'nres-profesionales' ) );
		if ( ! $p ) {
			self::cabecera( 'nres-profesionales', 'Profesional no encontrado', $volver );
			echo '</div>';
			return;
		}
		$tabs = array( 'datos' => 'Datos', 'horario' => 'Horario de siempre', 'semana' => 'Cambiar una semana', 'vacaciones' => 'Vacaciones y días libres' );
		$tab  = $id && isset( $tabs[ $tab ] ) ? $tab : 'datos';

		self::cabecera( 'nres-profesionales', $id ? $p->nombre : 'Nuevo profesional', $volver );
		if ( $id ) {
			echo '<nav class="nav-tab-wrapper">';
			foreach ( $tabs as $k => $t ) {
				echo '<a class="nav-tab' . ( $k === $tab ? ' nav-tab-active" aria-current="page' : '' ) . '" href="' . esc_url( self::url_prof( $id, $k ) ) . '">' . esc_html( $t ) . '</a>';
			}
			echo '</nav>';
			if ( ! array_filter( NRES_Datos::servicios_de( $id ) ) && 'datos' !== $tab ) {
				echo '<div class="notice notice-warning inline"><p>Todavía no tiene servicios, así que sus horas no se muestran. <a href="' . esc_url( self::url_prof( $id ) ) . '">Asignar servicios</a></p></div>';
			}
		}
		call_user_func( array( __CLASS__, 'tab_' . $tab ), $id, $p );
		echo '</div>';
	}

	private static function tab_datos( $id, $p ) {
		$suyos = $id ? NRES_Datos::servicios_de( $id ) : array();
		$foto  = $p->foto_id ? wp_get_attachment_image_url( $p->foto_id, 'thumbnail' ) : '';
		self::formulario( 'profesional', array( 'id' => $id, 'tab' => 'datos' ), 'nres-cuidar' );
		echo '<table class="form-table"><tbody>';
		echo '<tr><th><label for="nombre">Nombre</label></th><td><input type="text" class="regular-text" id="nombre" name="nombre" required value="' . esc_attr( $p->nombre ) . '"></td></tr>';
		echo '<tr><th><label for="especialidad">Especialidad</label></th><td><input type="text" class="regular-text" id="especialidad" name="especialidad" value="' . esc_attr( $p->especialidad ) . '"></td></tr>';
		echo '<tr><th><label for="email">Correo</label></th><td><input type="email" class="regular-text" id="email" name="email" value="' . esc_attr( $p->email ) . '"><p class="description">Recibe un aviso por cada hora pagada, reagendada o cancelada. No se muestra en la web.</p></td></tr>';
		echo '<tr><th><label for="telefono">Teléfono</label></th><td><input type="text" class="regular-text" id="telefono" name="telefono" value="' . esc_attr( $p->telefono ) . '"><p class="description">Uso interno.</p></td></tr>';
		echo '<tr><th>Foto</th><td class="nres-foto-campo"><input type="hidden" name="foto_id" value="' . (int) $p->foto_id . '"><img src="' . esc_url( $foto ) . '" alt=""' . ( $foto ? '' : ' hidden' ) . '> <button type="button" class="button nres-elegir-foto">Elegir foto</button> <button type="button" class="button-link nres-quitar-foto"' . ( $foto ? '' : ' hidden' ) . '>Quitar</button></td></tr>';
		echo '<tr><th>Servicios que realiza</th><td>';
		foreach ( NRES_Datos::servicios() as $s ) {
			echo '<label class="nres-check"><input type="checkbox" name="servicios[]" value="' . (int) $s->id . '"' . checked( in_array( (int) $s->id, $suyos, true ), true, false ) . '> ' . esc_html( $s->nombre ) . '</label>';
		}
		echo NRES_Datos::servicios() ? '' : 'Aún no hay servicios. <a href="' . esc_url( self::url( 'nres-servicios', array( 'editar' => 0 ) ) ) . '">Crear el primero</a>';
		echo '</td></tr><tr><th><label for="orden">Posición en la lista</label></th><td><input type="number" class="small-text" id="orden" name="orden" value="' . (int) $p->orden . '"><p class="description">El número más bajo aparece primero.</p></td></tr>';
		echo '<tr><th>Estado</th><td><label><input type="checkbox" name="activo" value="1"' . checked( $p->activo, 1, false ) . '> Recibe reservas en la web</label></td></tr></tbody></table>';
		submit_button( $id ? 'Guardar datos' : 'Guardar y poner su horario' );
		echo '</form>';
		self::boton_borrar( 'profesionales', $id, $p->nombre );
	}

	private static function tab_horario( $id ) {
		$semana = NRES_Datos::semana( $id );
		echo '<p class="nres-intro">Marca los días que atiende y sus horas. <strong>Se repite todas las semanas.</strong> Si una semana va a ser distinta, usa <a href="' . esc_url( self::url_prof( $id, 'semana' ) ) . '">Cambiar una semana</a>.</p>';
		self::formulario( 'profesional', array( 'id' => $id, 'tab' => 'horario' ), 'nres-cuidar' );
		echo '<div class="nres-semana">';
		foreach ( self::dias() as $n => $d ) {
			self::fila_dia( $n, $d, $semana[ $n ] ?? array(), 1 === $n ? ' <button type="button" class="button-link nres-copiar">Repetir este horario de martes a viernes</button>' : '' );
		}
		echo '</div><p class="description">La hora de la derecha es cuando <strong>termina</strong> la jornada: si termina a las 17:00 y el servicio dura 1 hora, la última atención empieza a las 16:00.<br>Para dejar libre el almuerzo usa dos bloques: 09:00 a 13:00 y 15:00 a 19:00.</p>';
		submit_button( 'Guardar horario' );
		echo '</form>';
	}

	private static function tab_vacaciones( $id ) {
		echo '<p class="nres-intro">Estos días no se ofrecen horas con este profesional. Para cerrar <strong>todo el negocio</strong>, por ejemplo un feriado, usa <a href="' . esc_url( self::url( 'nres-ajustes' ) ) . '#nres-cerrados">Días cerrados</a>.</p>';
		self::formulario( 'profesional', array( 'id' => $id, 'tab' => 'vacaciones' ), 'nres-cuidar' );
		self::editor_bloqueos( $id );
		submit_button( 'Guardar días libres' );
		echo '</form>';
	}

	private static function tab_semana( $id ) {
		global $wpdb;
		$fecha      = sanitize_text_field( wp_unslash( $_GET['semana'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$lunes      = self::lunes( $fecha );
		$ini        = $lunes->format( 'Y-m-d' );
		$fin        = $lunes->modify( '+6 days' )->format( 'Y-m-d' );
		$actual     = self::lunes( '' )->format( 'Y-m-d' );
		$habitual   = NRES_Datos::semana( $id );
		$especiales = NRES_Datos::especiales( $id, $ini, $fin );
		$bloqueos   = array_merge( NRES_Datos::bloqueos( 0 ), NRES_Datos::bloqueos( $id ) );
		$ir         = function ( $d ) use ( $id ) {
			return esc_url( self::url_prof( $id, 'semana', $d->format( 'Y-m-d' ) ) );
		};
		$agendadas = array();
		foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT inicio FROM ' . NRES_Datos::t( 'reservas' ) . " WHERE profesional_id = %d AND estado = 'confirmada' AND inicio BETWEEN %s AND %s ORDER BY inicio", $id, "$ini 00:00:00", "$fin 23:59:59" ) ) as $r ) {
			$agendadas[ substr( $r, 0, 10 ) ][] = NRES_Datos::hora( $r );
		}
		$servicios = array();
		$ofrece    = array(); // Lo que ve hoy un cliente, por día y servicio.
		foreach ( NRES_Datos::servicios_de( $id ) as $sid ) {
			$s = NRES_Datos::servicio( $sid );
			if ( $s && $s->activo ) {
				$servicios[] = $s;
				foreach ( NRES_Agenda::disponibles( $s, array( $id ), $ini, $fin ) as $dia => $horas ) {
					$ofrece[ $dia ][ $s->nombre ] = array_keys( $horas );
				}
			}
		}

		echo '<p class="nres-intro">Lo que cambies aquí vale <strong>solo para la semana elegida</strong>. Las demás siguen con el <a href="' . esc_url( self::url_prof( $id, 'horario' ) ) . '">horario de siempre</a>' . ( $habitual ? '' : ', que está vacío: solo se ofrecerán horas en las semanas que llenes aquí' ) . '.</p>';
		echo '<div class="nres-nav-semana">';
		echo $ini > $actual ? '<a class="button" href="' . $ir( $lunes->modify( '-7 days' ) ) . '">← Semana anterior</a>' : '<button type="button" class="button" disabled>← Semana anterior</button>';
		echo '<strong>' . esc_html( ucfirst( self::rango( $lunes ) ) ) . ( $ini === $actual ? '<span>Esta semana</span>' : '' ) . '</strong><a class="button" href="' . $ir( $lunes->modify( '+7 days' ) ) . '">Semana siguiente →</a></div>';

		self::formulario( 'semana', array( 'id' => $id, 'semana' => $ini ), 'nres-cuidar' );
		echo '<div class="nres-semana">';
		foreach ( self::dias() as $n => $d ) {
			$dia    = $lunes->modify( '+' . ( $n - 1 ) . ' days' )->format( 'Y-m-d' );
			$tramos = $especiales[ $dia ] ?? $habitual[ $n ] ?? array();
			$pie    = isset( $especiales[ $dia ] ) ? ' <span class="nres-estado pendiente">Cambiado esta semana</span>' : '';
			$pie   .= '<p class="nres-ve">' . self::que_se_ve( $dia, $tramos, $ofrece[ $dia ] ?? array(), $bloqueos, $servicios );
			$pie   .= isset( $agendadas[ $dia ] ) ? ' <span class="nres-estado confirmada">Ya agendadas: ' . esc_html( implode( ', ', $agendadas[ $dia ] ) ) . '</span>' : '';
			self::fila_dia( $n, $d . ' ' . (int) substr( $dia, 8 ), $tramos, $pie . '</p>' );
		}
		echo '</div><p class="description">La hora de la derecha es cuando <strong>termina</strong> la jornada: si termina a las 17:00 y el servicio dura 1 hora, la última atención empieza a las 16:00.<br>Quitar un bloque no cancela las horas ya agendadas.</p><p class="submit"><button class="button button-primary">Guardar esta semana</button> <button class="button" name="hacer" value="copiar">Guardar y copiar a la semana siguiente</button> ';
		echo $especiales ? '<button class="button-link" name="hacer" value="habitual">Deshacer cambios y usar el horario de siempre</button>' : '';
		echo '</p></form>';

		$otras = self::semanas_distintas( $id );
		if ( $otras ) {
			echo '<p>Semanas cambiadas: ';
			foreach ( $otras as $l => $t ) {
				echo '<a class="nres-otra" href="' . esc_url( self::url_prof( $id, 'semana', $l ) ) . '">' . esc_html( $t ) . '</a> ';
			}
			echo '</p>';
		}
	}

	/** "30 minutos", "1 hora", "3 horas". */
	private static function texto_anticipacion( $horas ) {
		$min = (int) round( 60 * (float) $horas );
		if ( $min % 60 ) {
			return $min . ' minutos';
		}
		return 60 === $min ? '1 hora' : ( $min / 60 ) . ' horas';
	}

	/** Explica qué horas ve el cliente ese día y, si no ve ninguna, por qué. Devuelve HTML escapado. */
	private static function que_se_ve( $dia, array $tramos, array $ofrece, array $bloqueos, array $servicios ) {
		if ( $dia < current_time( 'Y-m-d' ) ) {
			return 'Este día ya pasó.';
		}
		$motivo = null;
		foreach ( $bloqueos as $b ) {
			if ( $b->inicio <= "$dia 23:59:59" && $b->fin > "$dia 00:00:00" ) {
				$motivo = $b->motivo ? $b->motivo : 'día libre';
			}
		}
		$aviso = null === $motivo ? '' : '<span class="nres-estado conflicto">Bloqueado: ' . esc_html( $motivo ) . '</span> ';
		if ( $ofrece ) {
			$partes = array();
			foreach ( $ofrece as $servicio => $horas ) {
				$partes[] = ( count( $ofrece ) > 1 ? $servicio . ': ' : '' ) . implode( ', ', $horas );
			}
			return $aviso . 'Horas libres en la web: ' . esc_html( implode( ' · ', $partes ) );
		}
		if ( ! $tramos || $aviso ) {
			return $aviso;
		}
		$ant    = (float) NRES_Datos::ajuste( 'anticipacion' );
		$ahora  = current_datetime();
		$ajuste = ' <a href="' . esc_url( self::url( 'nres-ajustes' ) ) . '#anticipacion">Cambiar</a>';
		if ( $dia > $ahora->modify( '+' . max( 1, (int) NRES_Datos::ajuste( 'max_dias' ) ) . ' days' )->format( 'Y-m-d' ) ) {
			return 'Aún no se muestra en la web: se puede reservar hasta ' . (int) NRES_Datos::ajuste( 'max_dias' ) . ' días antes.' . $ajuste;
		}
		if ( ! $servicios ) {
			return 'No se muestra en la web: no tiene servicios activos.';
		}
		$ultima = '';
		foreach ( $servicios as $s ) {
			$ultima = max( $ultima, NRES_Agenda::ultimo_inicio( $s, $tramos ) );
		}
		if ( '' === $ultima ) {
			return '<span class="nres-estado conflicto">Bloque muy corto</span> El servicio dura más que el bloque, así que no cabe ninguna hora.';
		}
		$inicio = new DateTimeImmutable( "$dia $ultima", wp_timezone() );
		if ( $inicio <= $ahora ) {
			return 'La última hora de este día era a las ' . esc_html( $ultima ) . ' y ya pasó.';
		}
		$limite = $inicio->modify( '-' . (int) round( 60 * $ant ) . ' minutes' );
		if ( $limite < $ahora ) {
			$hasta = ( $limite->format( 'Y-m-d' ) === $dia ? '' : 'el ' . self::fecha_corta( $limite->format( 'Y-m-d H:i:s' ) ) . ' a ' ) . 'las ' . $limite->format( 'H:i' );
			return '<span class="nres-estado pendiente">Ya no se ofrece</span> La última atención empieza a las ' . esc_html( $ultima ) . ' y pides ' . esc_html( self::texto_anticipacion( $ant ) ) . ' de anticipación: se podía tomar hasta ' . esc_html( $hasta ) . '.' . $ajuste;
		}
		return 'Todas sus horas ya están tomadas.';
	}

	public static function post_profesional() {
		self::verificar( 'profesional' );
		global $wpdb;
		$id    = absint( $_POST['id'] ?? 0 );
		$tab   = sanitize_key( $_POST['tab'] ?? 'datos' );
		$malos = 0;
		$ir    = function ( $mensaje, $tipo = 'success', $a = '' ) use ( &$id, $tab ) {
			self::volver( 'nres-profesionales', $mensaje, $tipo, array( 'editar' => $id, 'tab' => $a ? $a : $tab ) );
		};
		if ( $id && ! NRES_Datos::profesional( $id ) ) {
			wp_die( 'Ese profesional no existe.', 404 );
		}

		if ( 'horario' === $tab && $id ) {
			$wpdb->delete( NRES_Datos::t( 'horarios' ), array( 'profesional_id' => $id ) );
			foreach ( array_keys( self::dias() ) as $n ) {
				list( $tramos, $mal ) = self::leer_tramos( $n );
				$malos += $mal;
				foreach ( $tramos as $t ) {
					$wpdb->insert( NRES_Datos::t( 'horarios' ), array( 'profesional_id' => $id, 'dia' => $n, 'desde' => $t[0], 'hasta' => $t[1] ) );
				}
			}
			$malos ? $ir( "Se guardó, pero $malos bloque(s) se descartaron porque la hora de término era anterior a la de inicio o se topaban entre sí.", 'warning' ) : $ir( 'Horario guardado. Se aplica a todas las semanas.' );
		}

		if ( 'vacaciones' === $tab && $id ) {
			$malos = self::guardar_bloqueos( $id );
			$malos ? $ir( "Se guardó, pero $malos fila(s) se descartaron: revisa que las fechas estén completas y en orden.", 'warning' ) : $ir( 'Días libres guardados.' );
		}

		$datos = array(
			'nombre'       => self::txt( 'nombre' ),
			'especialidad' => self::txt( 'especialidad' ),
			'email'        => sanitize_email( self::txt( 'email' ) ),
			'telefono'     => self::txt( 'telefono' ),
			'foto_id'      => absint( $_POST['foto_id'] ?? 0 ),
			'orden'        => (int) self::txt( 'orden' ),
			'activo'       => empty( $_POST['activo'] ) ? 0 : 1,
		);
		if ( '' === $datos['nombre'] ) {
			$ir( 'El profesional necesita un nombre.', 'error', 'datos' );
		}
		$nuevo = ! $id;
		if ( $nuevo ) {
			$wpdb->insert( NRES_Datos::t( 'profesionales' ), $datos );
			$id = (int) $wpdb->insert_id;
		} else {
			$wpdb->update( NRES_Datos::t( 'profesionales' ), $datos, array( 'id' => $id ) );
		}
		$wpdb->delete( NRES_Datos::t( 'prof_serv' ), array( 'profesional_id' => $id ) );
		foreach ( array_unique( array_map( 'absint', (array) ( $_POST['servicios'] ?? array() ) ) ) as $s ) {
			$wpdb->insert( NRES_Datos::t( 'prof_serv' ), array( 'profesional_id' => $id, 'servicio_id' => $s ) );
		}
		$nuevo ? $ir( 'Profesional creado. Ahora marca los días y horas en que atiende.', 'success', 'horario' ) : $ir( 'Datos guardados.', 'success', 'datos' );
	}

	/** Tramos enviados para un día, ordenados y sin superponerse. @return array [ tramos, cantidad descartada ] */
	private static function leer_tramos( $n ) {
		// phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
		$dia    = isset( $_POST['horario'][ $n ] ) && is_array( $_POST['horario'][ $n ] ) ? wc_clean( wp_unslash( $_POST['horario'][ $n ] ) ) : array();
		$malos  = 0;
		$tramos = array();
		foreach ( (array) ( $dia['desde'] ?? array() ) as $i => $desde ) {
			$desde = substr( (string) $desde, 0, 5 );
			$hasta = substr( (string) ( $dia['hasta'][ $i ] ?? '' ), 0, 5 );
			if ( '' === $desde && '' === $hasta ) {
				continue;
			}
			if ( ! self::hora_valida( $desde ) || ! self::hora_valida( $hasta ) || $desde >= $hasta ) {
				++$malos;
				continue;
			}
			$tramos[] = array( $desde, $hasta );
		}
		sort( $tramos );
		$buenos = array();
		$fin    = '';
		foreach ( $tramos as $t ) {
			if ( $t[0] < $fin ) { // Se pisa con el anterior: ofrecería horas repetidas.
				++$malos;
				continue;
			}
			$fin      = $t[1];
			$buenos[] = $t;
		}
		return array( $buenos, $malos );
	}

	/* ---------- Horario de una semana puntual ---------- */

	/** Lunes de la semana de una fecha; si no es válida, de la semana actual. */
	private static function lunes( $fecha ) {
		$d = new DateTimeImmutable( self::fecha_valida( $fecha ) ? $fecha : current_time( 'Y-m-d' ), wp_timezone() );
		return $d->modify( '-' . ( (int) $d->format( 'N' ) - 1 ) . ' days' );
	}

	private static function rango( DateTimeImmutable $lunes ) {
		$corta = function ( $d ) {
			return preg_replace( '/^\S+ | de \d{4}$/u', '', NRES_Datos::fecha( $d->format( 'Y-m-d 12:00:00' ) ) );
		};
		return $corta( $lunes ) . ' al ' . $corta( $lunes->modify( '+6 days' ) );
	}

	public static function post_semana() {
		self::verificar( 'semana' );
		global $wpdb;
		$id    = absint( $_POST['id'] ?? 0 );
		$lunes = self::lunes( self::txt( 'semana' ) );
		$hacer = sanitize_key( $_POST['hacer'] ?? '' );
		if ( ! NRES_Datos::profesional( $id ) ) {
			wp_die( 'Ese profesional no existe.', 404 );
		}
		$habitual = NRES_Datos::semana( $id );
		$semanas  = 'copiar' === $hacer ? array( $lunes, $lunes->modify( '+7 days' ) ) : array( $lunes );
		$malos    = 0;
		foreach ( array_keys( self::dias() ) as $n ) {
			list( $tramos, $mal ) = 'habitual' === $hacer ? array( $habitual[ $n ] ?? array(), 0 ) : self::leer_tramos( $n );
			$malos += $mal;
			foreach ( $semanas as $s ) {
				$fila = array( 'profesional_id' => $id, 'fecha' => $s->modify( '+' . ( $n - 1 ) . ' days' )->format( 'Y-m-d' ) );
				$wpdb->delete( NRES_Datos::t( 'fechas' ), $fila );
				if ( $tramos === ( $habitual[ $n ] ?? array() ) ) {
					continue; // Igual al habitual: no hace falta guardarlo.
				}
				foreach ( $tramos ? $tramos : array( array( '', '' ) ) as $t ) {
					$wpdb->insert( NRES_Datos::t( 'fechas' ), $fila + array( 'desde' => $t[0], 'hasta' => $t[1] ) );
				}
			}
		}
		$ver = end( $semanas );
		$msj = 'habitual' === $hacer ? 'Esta semana volvió al horario de siempre.' : ( 'copiar' === $hacer ? 'Guardado y copiado. Ahora estás viendo la semana siguiente.' : 'Semana guardada.' );
		self::volver( 'nres-profesionales', $malos ? "Se guardó, pero $malos bloque(s) se descartaron porque la hora de término era anterior a la de inicio o se topaban entre sí." : $msj, $malos ? 'warning' : 'success', array( 'editar' => $id, 'tab' => 'semana', 'semana' => $ver->format( 'Y-m-d' ) ) );
	}

	/** @return int Cantidad de filas descartadas por datos no válidos. */
	private static function guardar_bloqueos( $profesional_id ) {
		global $wpdb;
		$t     = NRES_Datos::t( 'bloqueos' );
		$b     = isset( $_POST['bloqueo'] ) && is_array( $_POST['bloqueo'] ) ? wc_clean( wp_unslash( $_POST['bloqueo'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification
		$malos = 0;
		// Solo se reemplazan los que se mostraban (vigentes o futuros).
		$wpdb->query( $wpdb->prepare( "DELETE FROM $t WHERE profesional_id = %d AND fin >= %s", $profesional_id, current_time( 'Y-m-d 00:00:00' ) ) );
		foreach ( (array) ( $b['desde'] ?? array() ) as $i => $desde ) {
			$hasta = (string) ( $b['hasta'][ $i ] ?? '' );
			$h1    = substr( (string) ( $b['h_desde'][ $i ] ?? '' ), 0, 5 );
			$h2    = substr( (string) ( $b['h_hasta'][ $i ] ?? '' ), 0, 5 );
			if ( '' === $desde && '' === $hasta ) {
				continue;
			}
			$hasta = '' === $hasta ? $desde : $hasta;
			$ini   = $desde . ' ' . ( $h1 ? $h1 . ':00' : '00:00:00' );
			$fin   = $hasta . ' ' . ( $h2 ? $h2 . ':00' : '23:59:59' );
			if ( ! self::fecha_valida( $desde ) || ! self::fecha_valida( $hasta ) || ( $h1 && ! self::hora_valida( $h1 ) ) || ( $h2 && ! self::hora_valida( $h2 ) ) || $ini >= $fin ) {
				++$malos;
				continue;
			}
			$wpdb->insert( $t, array( 'profesional_id' => $profesional_id, 'inicio' => $ini, 'fin' => $fin, 'motivo' => (string) ( $b['motivo'][ $i ] ?? '' ) ) );
		}
		return $malos;
	}

	private static function boton_borrar( $que, $id, $nombre ) {
		if ( ! $id ) {
			return;
		}
		self::formulario( 'borrar', array( 'id' => $id, 'que' => $que ), 'nres-confirmar' );
		echo '<button class="button button-link-delete" data-confirmar="' . esc_attr( 'Se eliminará "' . $nombre . '". Esto no se puede deshacer.' ) . '">Eliminar</button></form>';
	}

	public static function post_borrar() {
		self::verificar( 'borrar' );
		global $wpdb;
		$que = sanitize_key( $_POST['que'] ?? '' );
		$id  = absint( $_POST['id'] ?? 0 );
		$col = array( 'servicios' => 'servicio_id', 'profesionales' => 'profesional_id' )[ $que ] ?? '';
		if ( ! $col || ! $id ) {
			wp_die( 'Solicitud no válida.', 400 );
		}
		$pend = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . NRES_Datos::t( 'reservas' ) . " WHERE $col = %d AND inicio >= %s AND ( estado IN ('confirmada','conflicto') OR ( estado = 'pendiente' AND expira > %d ) )", $id, current_time( 'mysql' ), time() ) );
		if ( $pend ) {
			self::volver( 'nres-' . $que, "No se eliminó: tiene $pend hora(s) por atender. Reagéndalas o cancélalas primero, o márcalo como oculto.", 'error', array( 'editar' => $id ) );
		}
		$wpdb->delete( NRES_Datos::t( $que ), array( 'id' => $id ) );
		$wpdb->delete( NRES_Datos::t( 'prof_serv' ), array( $col => $id ) );
		if ( 'profesionales' === $que ) {
			$wpdb->delete( NRES_Datos::t( 'horarios' ), array( 'profesional_id' => $id ) );
			$wpdb->delete( NRES_Datos::t( 'bloqueos' ), array( 'profesional_id' => $id ) );
			$wpdb->delete( NRES_Datos::t( 'fechas' ), array( 'profesional_id' => $id ) );
		}
		self::volver( 'nres-' . $que, 'Eliminado.' );
	}

	/* ---------- Correos ---------- */

	public static function pagina_correos() {
		self::cabecera( 'nres-correos', 'Correos' );
		self::formulario( 'correos', array(), 'nres-cuidar' );
		echo '<h2>A quién y cuándo</h2><table class="form-table"><tbody>';
		echo '<tr><th><label for="correo_aviso">Correo para tus avisos</label></th><td><input type="text" class="regular-text" id="correo_aviso" name="correo_aviso" value="' . esc_attr( NRES_Datos::ajuste( 'correo_aviso' ) ) . '"><p class="description">Recibe cada hora nueva. Puedes poner varios, separados por coma.</p></td></tr>';
		echo '<tr><th>Profesionales</th><td>Cada uno recibe sus avisos en el correo de su <a href="' . esc_url( self::url( 'nres-profesionales' ) ) . '">ficha</a>.';
		foreach ( NRES_Datos::profesionales( true ) as $p ) {
			echo $p->email ? '' : '<br><span class="nres-estado conflicto">' . esc_html( $p->nombre ) . ' no tiene correo</span>';
		}
		echo '</td></tr><tr><th><label for="recordatorio">Recordatorio al cliente</label></th><td><input type="number" class="small-text" id="recordatorio" name="recordatorio" min="0" max="168" value="' . (int) NRES_Datos::ajuste( 'recordatorio' ) . '"> horas antes</td></tr>';
		echo '<tr><th>Logo, colores y remitente</th><td>Se toman de la tienda: <a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=email' ) ) . '">WooCommerce › Ajustes › Correos electrónicos</a>.</td></tr></tbody></table>';

		echo '<h2>Textos</h2><p>Puedes usar <code>{nombre}</code> <code>{servicio}</code> <code>{profesional}</code> <code>{fecha}</code> <code>{hora}</code> <code>{precio}</code> <code>{sitio}</code>. La tabla con los datos de la hora se agrega sola entre el texto y el cierre. Si dejas vacío el asunto o el texto, vuelve el original.</p>';
		foreach ( NRES_Correos::tipos() as $tipo => $base ) {
			$c = NRES_Correos::config( $tipo );
			$n = 'correo[' . $tipo . ']';
			echo '<details class="nres-correo"><summary><strong>' . esc_html( $base['titulo'] ) . '</strong> para ' . esc_html( mb_strtolower( $base['para'] ) ) . ( $c['activo'] ? '' : ' <span class="nres-estado">Desactivado</span>' ) . '</summary>';
			echo '<p><label><input type="checkbox" name="' . esc_attr( $n ) . '[activo]" value="1"' . checked( $c['activo'], 1, false ) . '> Enviar este correo</label></p>';
			echo '<p><label>Asunto<br><input type="text" class="large-text" name="' . esc_attr( $n ) . '[asunto]" value="' . esc_attr( $c['asunto'] ) . '"></label></p>';
			echo '<p><label>Texto<br><textarea class="large-text" rows="3" name="' . esc_attr( $n ) . '[texto]">' . esc_textarea( $c['texto'] ) . '</textarea></label></p>';
			echo '<p><label>Cierre, después de los datos de la hora (dirección, qué llevar, cómo cambiar la hora)<br><textarea class="large-text" rows="3" name="' . esc_attr( $n ) . '[cierre]">' . esc_textarea( $c['cierre'] ) . '</textarea></label></p>';
			echo '<p><button class="button" name="probar" value="' . esc_attr( $tipo ) . '">Guardar y enviarme una prueba</button> <span class="description">Llega a ' . esc_html( wp_get_current_user()->user_email ) . '</span></p></details>';
		}
		submit_button( 'Guardar correos' );
		echo '</form></div>';
	}

	public static function post_correos() {
		self::verificar( 'correos' );
		$partes  = array_filter( array_map( 'trim', explode( ',', self::txt( 'correo_aviso' ) ) ) );
		$validos = array_filter( $partes, 'is_email' );
		NRES_Datos::guardar_ajustes( array(
			'correo_aviso' => implode( ', ', $validos ),
			'recordatorio' => min( 168, absint( $_POST['recordatorio'] ?? 0 ) ),
		) );

		$entrada = isset( $_POST['correo'] ) && is_array( $_POST['correo'] ) ? wp_unslash( $_POST['correo'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$guardar = array();
		foreach ( NRES_Correos::tipos() as $tipo => $base ) {
			$e      = (array) ( $entrada[ $tipo ] ?? array() );
			$asunto = trim( sanitize_text_field( (string) ( $e['asunto'] ?? '' ) ) );
			$texto  = trim( sanitize_textarea_field( (string) ( $e['texto'] ?? '' ) ) );
			$guardar[ $tipo ] = array(
				'activo' => empty( $e['activo'] ) ? 0 : 1,
				'asunto' => '' === $asunto ? $base['asunto'] : $asunto,
				'texto'  => '' === $texto ? $base['texto'] : $texto,
				'cierre' => trim( sanitize_textarea_field( (string) ( $e['cierre'] ?? '' ) ) ),
			);
		}
		update_option( 'nres_correos', $guardar );

		$probar = sanitize_key( $_POST['probar'] ?? '' );
		if ( isset( $guardar[ $probar ] ) ) {
			$para = wp_get_current_user()->user_email;
			NRES_Correos::probar( $probar, $para )
				? self::volver( 'nres-correos', "Guardado. Prueba enviada a $para. Si no llega, revisa spam y el envío de correo del hosting." )
				: self::volver( 'nres-correos', 'Guardado, pero el servidor no pudo enviar la prueba. Revisa el envío de correo del hosting.', 'error' );
		}
		if ( ! $validos || count( $partes ) !== count( $validos ) ) {
			self::volver( 'nres-correos', 'Guardado, pero revisa el correo para tus avisos: ' . ( $validos ? 'se descartó una dirección no válida.' : 'no hay ninguna dirección válida y no recibirás avisos.' ), 'warning' );
		}
		self::volver( 'nres-correos', 'Correos guardados.' );
	}

	/* ---------- Ajustes ---------- */

	public static function pagina_ajustes() {
		$a    = NRES_Datos::ajustes();
		$gws  = WC()->payment_gateways()->payment_gateways();
		$num  = function ( $k, $etq, $sufijo, $ayuda = '', $min = 0, $max = 999 ) use ( $a ) {
			echo '<tr><th><label for="' . esc_attr( $k ) . '">' . esc_html( $etq ) . '</label></th><td><input type="number" class="small-text" id="' . esc_attr( $k ) . '" name="' . esc_attr( $k ) . '" min="' . (int) $min . '" max="' . (int) $max . '" value="' . esc_attr( $a[ $k ] ) . '"> ' . esc_html( $sufijo ) . ( $ayuda ? '<p class="description">' . esc_html( $ayuda ) . '</p>' : '' ) . '</td></tr>';
		};

		self::cabecera( 'nres-ajustes', 'Ajustes de reservas' );
		echo '<p>Para mostrar la agenda, pega <code>[nodo_reservas]</code> en cualquier página o en un bloque de texto de UX Builder.</p>';
		self::formulario( 'ajustes', array(), 'nres-cuidar' );

		echo '<h2>Cobro</h2><table class="form-table"><tbody><tr><th>Medios de pago para horas</th><td>';
		$en_linea = 0;
		foreach ( $gws as $g ) {
			if ( 'yes' !== $g->enabled ) {
				continue;
			}
			$permitido = ! in_array( $g->id, (array) $a['pagos_bloqueados'], true );
			$en_linea += $permitido ? 1 : 0;
			echo '<input type="hidden" name="medios[]" value="' . esc_attr( $g->id ) . '"><label class="nres-check"><input type="checkbox" name="permitidos[]" value="' . esc_attr( $g->id ) . '"' . checked( $permitido, true, false ) . '> ' . esc_html( $g->get_method_title() ? $g->get_method_title() : $g->id );
			echo 'cod' === $g->id ? ' <em>(confirmaría la hora sin haber cobrado)</em>' : ( 'bacs' === $g->id ? ' <em>(guarda la hora 48 h esperando el depósito)</em>' : '' );
			echo '</label>';
		}
		if ( ! $en_linea ) {
			echo '<p class="nres-estado conflicto">Ningún medio permitido está activo: nadie podrá pagar una hora. Activa Webpay u otro en WooCommerce › Ajustes › Pagos.</p>';
		}
		echo '<p class="description">Solo afecta a compras que incluyen una hora. La tienda sigue igual.</p></td></tr>';
		$num( 'retencion', 'Guardar la hora mientras se paga', 'minutos', 'Si no paga en ese plazo, la hora se libera sola.', 5, 120 );
		echo '<tr><th>Compra</th><td><label class="nres-check"><input type="checkbox" name="una_por_compra" value="1"' . checked( $a['una_por_compra'], 1, false ) . '> Una sola hora por compra. Si la persona dejó una sin pagar, la agenda le avisa y puede ir al carrito o elegir otra en su reemplazo</label><label class="nres-check"><input type="checkbox" name="pago_directo" value="1"' . checked( $a['pago_directo'], 1, false ) . '> Pagar directo desde la agenda, sin pasar por el checkout</label><label class="nres-check"><input type="checkbox" name="checkout_simple" value="1"' . checked( $a['checkout_simple'], 1, false ) . '> Si se pasa por el checkout, no pedir dirección cuando solo se compra una hora</label><p class="description">Pagar directo evita escribir los datos dos veces. Desmárcalo solo si necesitas pedir algo más en el checkout, como RUT para factura o un cupón.</p></td></tr></tbody></table>';

		echo '<h2>Agenda</h2><table class="form-table"><tbody>';
		$opciones = array( '0' => 'Sin mínimo: hasta que empiece la hora' );
		foreach ( array( 0.25, 0.5, 1, 2, 3, 4, 6, 12, 24, 48, 72, (float) $a['anticipacion'] ) as $h ) {
			if ( $h > 0 ) {
				$opciones[ (string) $h ] = self::texto_anticipacion( $h ) . ' antes';
			}
		}
		ksort( $opciones, SORT_NUMERIC );
		echo '<tr><th><label for="anticipacion">Anticipación mínima</label></th><td><select id="anticipacion" name="anticipacion">';
		self::opciones( $opciones, (string) (float) $a['anticipacion'] );
		echo '</select><p class="description">Se cuenta hasta que <strong>empieza</strong> la atención. Con 1 hora, la de las 16:00 se puede tomar hasta las 15:00.</p></td></tr>';
		$num( 'max_dias', 'Se puede reservar hasta', 'días a futuro', '', 1, 365 );
		$num( 'intervalo', 'Ofrecer una hora cada', 'minutos', 'Con 0 se usa la duración del servicio más su pausa.', 0, 240 );
		echo '<tr id="nres-cerrados"><th>Días cerrados</th><td>';
		self::editor_bloqueos( 0 );
		echo '</td></tr></tbody></table>';

		echo '<h2>Apariencia</h2><table class="form-table"><tbody>';
		echo '<tr><th><label for="color">Color</label></th><td><input type="text" id="color" name="color" class="small-text nres-color" placeholder="#6f4a8e" value="' . esc_attr( $a['color'] ) . '"><p class="description">Vacío: usa el color primario del tema.</p></td></tr></tbody></table>';
		submit_button( 'Guardar ajustes' );
		echo '</form>';

		if ( NRES_Importar::hay_amelia() ) {
			echo '<h2>Traer datos de Amelia</h2><p>Copia servicios, profesionales, horarios, días libres y las horas futuras ya agendadas. Amelia no se modifica. Puedes repetirlo: lo que ya se trajo no se duplica.</p>';
			self::formulario( 'importar' );
			submit_button( 'Importar desde Amelia', 'secondary' );
			echo '</form>';
		}
		echo '</div>';
	}

	public static function post_ajustes() {
		self::verificar( 'ajustes' );
		$n = function ( $k, $min, $max ) {
			return min( $max, max( $min, absint( $_POST[ $k ] ?? 0 ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		};
		// Los medios que hoy no están activos conservan su configuración.
		$vistos     = array_map( 'sanitize_text_field', wp_unslash( (array) ( $_POST['medios'] ?? array() ) ) );
		$permitidos = array_map( 'sanitize_text_field', wp_unslash( (array) ( $_POST['permitidos'] ?? array() ) ) );
		$bloqueados = array_merge( array_diff( (array) NRES_Datos::ajuste( 'pagos_bloqueados' ), $vistos ), array_diff( $vistos, $permitidos ) );

		NRES_Datos::guardar_ajustes( array(
			'retencion'        => $n( 'retencion', 5, 120 ),
			'una_por_compra'   => empty( $_POST['una_por_compra'] ) ? 0 : 1,
			'pago_directo'     => empty( $_POST['pago_directo'] ) ? 0 : 1,
			'checkout_simple'  => empty( $_POST['checkout_simple'] ) ? 0 : 1,
			'anticipacion'     => min( 720, max( 0, (float) self::txt( 'anticipacion' ) ) ),
			'max_dias'         => $n( 'max_dias', 1, 365 ),
			'intervalo'        => $n( 'intervalo', 0, 240 ),
			'color'            => (string) sanitize_hex_color( self::txt( 'color' ) ),
			'pagos_bloqueados' => array_values( array_unique( $bloqueados ) ),
		) );
		$malos = self::guardar_bloqueos( 0 );
		self::volver( 'nres-ajustes', $malos ? "Ajustes guardados, pero $malos bloqueo(s) tenían fechas no válidas y se descartaron." : 'Ajustes guardados.', $malos ? 'warning' : 'success' );
	}

	public static function post_importar() {
		self::verificar( 'importar' );
		$r = NRES_Importar::ejecutar();
		self::volver( 'nres-ajustes', sprintf( 'Importado desde Amelia: %d servicio(s), %d profesional(es) y %d hora(s) agendada(s).', $r['servicios'], $r['profesionales'], $r['reservas'] ) );
	}
}
