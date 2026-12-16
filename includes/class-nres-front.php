<?php
/**
 * Shortcode [nodo_reservas] y sus dos llamadas AJAX.
 * Se usa wc-ajax porque carga la sesión y el carro de WooCommerce, y no queda en caché.
 */
defined( 'ABSPATH' ) || exit;

class NRES_Front {

	public static function iniciar() {
		add_shortcode( 'nodo_reservas', array( __CLASS__, 'shortcode' ) );
		if ( get_option( 'nres_viene_de_ama' ) ) {
			add_shortcode( 'ama_reservas', array( __CLASS__, 'shortcode' ) ); // Nombre antiguo.
		}
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'registrar' ) );
		add_action( 'wc_ajax_nres_horas', array( __CLASS__, 'ajax_horas' ) );
		add_action( 'wc_ajax_nres_en_curso', array( __CLASS__, 'ajax_en_curso' ) );
		add_action( 'wc_ajax_nres_retomar', array( __CLASS__, 'ajax_retomar' ) );
		add_action( 'wc_ajax_nres_reservar', array( __CLASS__, 'ajax_reservar' ) );
	}

	public static function registrar() {
		wp_register_script( 'nres-front', NRES_URL . 'assets/front.js', array(), filemtime( NRES_DIR . 'assets/front.js' ), true );
	}

	/** [nodo_reservas] · servicio="3" · profesional="2" · marco="si" (tarjeta propia, si la página no trae una) */
	public static function shortcode( $atts ) {
		$atts = shortcode_atts( array( 'servicio' => 0, 'profesional' => 0, 'marco' => '' ), $atts, 'nodo_reservas' );

		$profesionales = array();
		foreach ( NRES_Datos::profesionales( true ) as $p ) {
			$profesionales[ (int) $p->id ] = array(
				'id'           => (int) $p->id,
				'nombre'       => $p->nombre,
				'especialidad' => $p->especialidad,
				'foto'         => $p->foto_id ? (string) wp_get_attachment_image_url( $p->foto_id, 'thumbnail' ) : '',
			);
		}

		$servicios = array();
		foreach ( NRES_Datos::servicios( true ) as $s ) {
			$de = NRES_Datos::profesionales_de( $s->id );
			if ( $atts['profesional'] ) {
				$de = array_values( array_intersect( $de, array( (int) $atts['profesional'] ) ) );
			}
			if ( ! $de || ( $atts['servicio'] && (int) $s->id !== (int) $atts['servicio'] ) ) {
				continue;
			}
			$servicios[] = array(
				'id'            => (int) $s->id,
				'nombre'        => $s->nombre,
				'categoria'     => $s->categoria,
				'descripcion'   => (string) $s->descripcion,
				'icono'         => NRES_Iconos::trazos( NRES_Iconos::clave( $s ) ),
				'duracion'      => (int) $s->duracion,
				'precio'        => $s->precio > 0 ? NRES_Datos::precio( $s->precio ) : 'Sin costo',
				'gratis'        => $s->precio <= 0,
				'profesionales' => $de,
			);
		}

		if ( ! $servicios ) {
			return current_user_can( 'manage_woocommerce' )
				? '<p><strong>Nodo Reservas:</strong> todavía no hay servicios activos con un profesional asignado.</p>'
				: '<p>Por ahora no hay horas disponibles para reservar en línea.</p>';
		}

		wp_enqueue_script( 'nres-front' );

		$directo = (bool) NRES_Datos::ajuste( 'pago_directo' );
		$usuario = wp_get_current_user();
		$config  = array(
			'css'           => file_get_contents( NRES_DIR . 'assets/front.css' ), // Va junto al bloque: no hay parpadeo sin estilos.
			'urlHoras'      => WC_AJAX::get_endpoint( 'nres_horas' ),
			'urlEnCurso'    => NRES_Datos::ajuste( 'una_por_compra' ) ? WC_AJAX::get_endpoint( 'nres_en_curso' ) : '', // Vacío: se permiten varias, no hay que avisar.
			'urlRetomar'    => WC_AJAX::get_endpoint( 'nres_retomar' ),
			'urlCarro'      => wc_get_cart_url(),
			'urlReservar'   => WC_AJAX::get_endpoint( 'nres_reservar' ),
			'servicios'     => $servicios,
			'profesionales' => (object) $profesionales,
			'fijo'          => (bool) $atts['servicio'], // Shortcode de un solo servicio: no hay nada que elegir.
			'pagos'         => $directo ? array_values( array_map( function ( $g ) {
				return array( 'id' => $g->id, 'titulo' => wp_strip_all_tags( $g->get_title() ) );
			}, NRES_Woo::pagos() ) ) : array(),
			'directo'       => $directo,
			'terminos'      => $directo && wc_terms_and_conditions_checkbox_enabled() ? get_permalink( wc_terms_and_conditions_page_id() ) : '',
			'retencion'     => (int) NRES_Datos::ajuste( 'retencion' ),
			'hoy'           => current_time( 'Y-m-d' ),
			'ultimo'        => current_datetime()->modify( '+' . max( 1, (int) NRES_Datos::ajuste( 'max_dias' ) ) . ' days' )->format( 'Y-m-d' ),
			'cliente'       => $usuario->ID ? array(
				'nombre'   => trim( $usuario->first_name . ' ' . $usuario->last_name ),
				'email'    => $usuario->user_email,
				'telefono' => (string) get_user_meta( $usuario->ID, 'billing_phone', true ),
			) : null,
		);

		$color = sanitize_hex_color( NRES_Datos::ajuste( 'color' ) );

		// El giro se ve solo hasta que carga el script: después la agenda se dibuja en su lugar.
		$pagina = '.nres{display:block;min-height:420px;font-size:16px}.nres>h3{display:none}'
			. '.nres>.nres-carga{width:48px;height:48px;margin:0 auto;position:relative;top:170px;box-sizing:border-box;border:4px solid rgba(128,128,128,.2);border-top-color:var(--nres-color,var(--fs-color-primary,#7b4a99));border-radius:50%;animation:nres-carga .8s linear infinite}'
			. '@keyframes nres-carga{to{transform:rotate(1turn)}}@media (prefers-reduced-motion:reduce){.nres>.nres-carga{animation-duration:4s}}';
		if ( get_option( 'nres_viene_de_ama' ) ) {
			// Solo en el sitio de origen: sus colores, y el margen de -60px que su tema le daba a Amelia.
			$pagina .= '.nres{--nres-tinta:var(--ama-titulo,#3e2a4a);--nres-suave:var(--ama-texto,#6f6177);--nres-linea:#e2d8e6}'
				. '.agenda-amelia.agenda-amelia:has(.nres){margin-top:22px!important}';
		}

		return sprintf(
			'<style>%s</style><div class="nres"%s%s><script type="application/json" class="nres-config">%s</script><div class="nres-carga" role="status" aria-label="Cargando agenda"></div><noscript><style>.nres>.nres-carga{display:none}</style>Activa JavaScript para reservar en línea.</noscript></div>',
			$pagina,
			$color ? ' style="--nres-color:' . esc_attr( $color ) . '"' : '',
			in_array( strtolower( $atts['marco'] ), array( 'si', 'sí', '1' ), true ) ? ' data-marco' : '',
			wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE )
		);
	}

	/* ---------- AJAX ---------- */

	/** Servicio activo y profesionales válidos para él, o corta con error. */
	private static function pedido_valido() {
		// phpcs:disable WordPress.Security.NonceVerification -- endpoint público; una página en caché tendría el nonce vencido.
		$s  = NRES_Datos::servicio( absint( $_REQUEST['servicio'] ?? 0 ) );
		$ps = $s && $s->activo ? NRES_Datos::profesionales_de( $s->id ) : array();
		$p  = absint( $_REQUEST['profesional'] ?? 0 );
		// phpcs:enable
		if ( $p ) {
			$ps = array_values( array_intersect( $ps, array( $p ) ) );
		}
		if ( ! $ps ) {
			wp_send_json_error( array( 'mensaje' => 'Ese servicio ya no está disponible. Recarga la página.' ), 400 );
		}
		return array( $s, $ps );
	}

	public static function ajax_horas() {
		list( $s, $ps ) = self::pedido_valido();
		$mes = sanitize_text_field( wp_unslash( $_REQUEST['mes'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! preg_match( '/^20\d\d-(0[1-9]|1[0-2])$/', $mes ) ) {
			wp_send_json_error( array( 'mensaje' => 'Mes no válido.' ), 400 );
		}
		if ( NRES_Datos::ajuste( 'una_por_compra' ) ) {
			NRES_Agenda::$propias = array_values( NRES_Woo::reservas_en_carro() );
		}
		$dias = NRES_Agenda::disponibles( $s, $ps, "$mes-01", gmdate( 'Y-m-t', strtotime( "$mes-01 UTC" ) ) );
		wp_send_json_success( array( 'dias' => (object) array_map( 'array_keys', $dias ) ) );
	}

	/** Hora que esta persona dejó en el carro sin pagar, si todavía se puede pagar. */
	public static function ajax_en_curso() {
		foreach ( NRES_Datos::ajuste( 'una_por_compra' ) ? NRES_Woo::reservas_en_carro() : array() as $id ) {
			$r = NRES_Reservas::obtener( $id );
			if ( ! $r || ! in_array( $r->estado, array( 'pendiente', 'expirada' ), true ) || $r->inicio <= current_time( 'mysql' ) ) {
				continue;
			}
			$vigente = 'pendiente' === $r->estado && $r->expira > time();
			if ( ! $vigente && ! NRES_Agenda::libre( $r->profesional_id, $r->inicio, $r->fin, $r->ocupa_hasta, $r->id ) ) {
				continue; // Venció y la tomó otra persona: el carro la quita solo.
			}
			$s = NRES_Datos::servicio( $r->servicio_id );
			$p = NRES_Datos::profesional( $r->profesional_id );
			wp_send_json_success( array(
				'servicio'    => $s ? $s->nombre : '',
				'profesional' => $p ? $p->nombre : '',
				'dia'         => substr( $r->inicio, 0, 10 ),
				'hora'        => NRES_Datos::hora( $r->inicio ),
				'hasta'       => $vigente ? wp_date( 'H:i', (int) $r->expira ) : '',
			) );
		}
		wp_send_json_success( null );
	}

	/** Vuelve a enviar al pago la hora que quedó en el carro, con los datos que la persona ya escribió. */
	public static function ajax_retomar() {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			wp_send_json_error( array( 'mensaje' => 'Solicitud no válida.' ), 405 );
		}
		$ids = NRES_Woo::reservas_en_carro();
		$r   = $ids ? NRES_Reservas::obtener( end( $ids ) ) : null;
		if ( ! $r || 'confirmada' === $r->estado || ! NRES_Reservas::renovar( $r->id ) ) {
			wp_send_json_error( array( 'mensaje' => 'Esa hora ya no está disponible. Elige otra, por favor; no se hizo ningún cobro.' ), 409 );
		}
		$pagos  = NRES_Woo::pagos();
		$pedido = $r->order_id ? wc_get_order( $r->order_id ) : null;
		$medio  = $pedido ? $pedido->get_payment_method() : '';
		$medio  = isset( $pagos[ $medio ] ) ? $medio : ( 1 === count( $pagos ) ? (string) key( $pagos ) : '' );
		if ( ! NRES_Datos::ajuste( 'pago_directo' ) || ( '' === $medio && $r->precio > 0 ) || ( ! $pedido && wc_terms_and_conditions_checkbox_enabled() ) ) {
			wp_send_json_success( array( 'ir' => wc_get_checkout_url() ) ); // Falta elegir algo: el checkout ya sale con sus datos.
		}
		$ir = NRES_Woo::pagar_directo( array( 'nombre' => $r->nombre, 'email' => $r->email, 'telefono' => $r->telefono ), $medio );
		if ( is_wp_error( $ir ) ) {
			$ir = wc_get_checkout_url();
		}
		wp_send_json_success( array( 'ir' => $ir ) );
	}

	public static function ajax_reservar() {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			wp_send_json_error( array( 'mensaje' => 'Solicitud no válida.' ), 405 );
		}
		// phpcs:disable WordPress.Security.NonceVerification
		$campo = function ( $k ) {
			return isset( $_POST[ $k ] ) && is_string( $_POST[ $k ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) ) : '';
		};
		if ( '' !== $campo( 'sitio_web' ) ) { // Campo trampa para robots.
			wp_send_json_error( array( 'mensaje' => 'Solicitud no válida.' ), 400 );
		}

		list( $s, $ps ) = self::pedido_valido();
		$dia  = $campo( 'dia' );
		$hora = $campo( 'hora' );
		$cliente = array(
			'nombre'     => mb_substr( $campo( 'nombre' ), 0, 190 ),
			'email'      => sanitize_email( $campo( 'email' ) ),
			'telefono'   => mb_substr( $campo( 'telefono' ), 0, 60 ),
			'comentario' => mb_substr( sanitize_textarea_field( wp_unslash( is_string( $_POST['comentario'] ?? '' ) ? ( $_POST['comentario'] ?? '' ) : '' ) ), 0, 1000 ),
			'ip_hash'    => hash_hmac( 'sha256', WC_Geolocation::get_ip_address(), wp_salt() ),
		);
		// phpcs:enable

		$errores = array();
		if ( mb_strlen( $cliente['nombre'] ) < 3 ) {
			$errores['nombre'] = 'Escribe tu nombre y apellido.';
		}
		if ( ! is_email( $cliente['email'] ) ) {
			$errores['email'] = 'Revisa el correo: ahí llegará la confirmación.';
		}
		if ( strlen( preg_replace( '/\D/', '', $cliente['telefono'] ) ) < 8 ) {
			$errores['telefono'] = 'Escribe un teléfono de al menos 8 dígitos.';
		}
		$directo = (bool) NRES_Datos::ajuste( 'pago_directo' );
		$medio   = '';
		if ( $directo ) {
			$pagos = NRES_Woo::pagos();
			$medio = $campo( 'pago' );
			if ( ! isset( $pagos[ $medio ] ) ) {
				$medio = 1 === count( $pagos ) ? (string) key( $pagos ) : '';
			}
			if ( '' === $medio && $s->precio > 0 ) {
				if ( ! $pagos ) {
					wp_send_json_error( array( 'mensaje' => 'En este momento no podemos recibir pagos en línea. Contáctanos para agendar.' ), 503 );
				}
				$errores['pago'] = 'Elige cómo quieres pagar.';
			}
			if ( wc_terms_and_conditions_checkbox_enabled() && '1' !== $campo( 'acepta' ) ) {
				$errores['acepta'] = 'Marca esta casilla para continuar.';
			}
		}
		if ( $errores ) {
			wp_send_json_error( array( 'mensaje' => 'Revisa los datos marcados.', 'campos' => $errores ), 422 );
		}
		if ( ! preg_match( '/^\d{4}-\d\d-\d\d$/', $dia ) || ! preg_match( '/^\d\d:\d\d$/', $hora ) ) {
			wp_send_json_error( array( 'mensaje' => 'Elige un día y una hora.' ), 400 );
		}

		// Las horas que esta misma persona está cambiando se liberan antes de tomar la nueva.
		if ( NRES_Datos::ajuste( 'una_por_compra' ) ) {
			foreach ( NRES_Woo::reservas_en_carro() as $anterior ) {
				NRES_Reservas::soltar( $anterior );
			}
		}
		if ( NRES_Reservas::retenidas_por_ip( $cliente['ip_hash'] ) >= (int) apply_filters( 'nres_max_retenidas_por_ip', NRES_Reservas::MAX_RETENIDAS_POR_IP ) ) {
			wp_send_json_error( array( 'mensaje' => 'Tienes varias horas esperando pago. Complétalas o espera unos minutos para tomar otra.' ), 429 );
		}

		shuffle( $ps ); // "Cualquiera disponible": reparte las horas entre el equipo.
		$id = NRES_Reservas::retener( $s, $ps, $dia, $hora, $cliente );
		if ( is_wp_error( $id ) ) {
			wp_send_json_error( array( 'mensaje' => $id->get_error_message(), 'codigo' => $id->get_error_code() ), 409 );
		}

		// Adelanta los datos del checkout. Con cuenta iniciada no se pisan los que ya tenga guardados.
		$c      = WC()->customer;
		$partes = preg_split( '/\s+/', $cliente['nombre'], 2 );
		if ( $c ) {
			if ( ! is_user_logged_in() || ! $c->get_billing_first_name() ) {
				$c->set_billing_first_name( $partes[0] );
				$c->set_billing_last_name( $partes[1] ?? '' );
			}
			if ( ! is_user_logged_in() || ! $c->get_billing_email() ) {
				$c->set_billing_email( $cliente['email'] );
			}
			if ( ! is_user_logged_in() || ! $c->get_billing_phone() ) {
				$c->set_billing_phone( $cliente['telefono'] );
			}
			$c->save();
		}

		if ( WC()->session && ! WC()->session->has_session() ) {
			WC()->session->set_customer_session_cookie( true );
		}
		if ( ! NRES_Woo::agregar_al_carro( $id ) ) {
			NRES_Reservas::soltar( $id );
			wc_clear_notices();
			wp_send_json_error( array( 'mensaje' => 'No se pudo pasar al pago. Inténtalo de nuevo.' ), 500 );
		}
		wc_clear_notices();
		$ir = $directo ? NRES_Woo::pagar_directo( $cliente, $medio ) : wc_get_checkout_url();
		if ( is_wp_error( $ir ) ) {
			wc_clear_notices();
			wp_send_json_error( array( 'mensaje' => wp_strip_all_tags( $ir->get_error_message() ) ), 500 );
		}
		wp_send_json_success( array( 'ir' => $ir ) );
	}
}
