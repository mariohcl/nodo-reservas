<?php
/**
 * Correos. Usan la plantilla de WooCommerce, así heredan logo y colores de la tienda.
 */
defined( 'ABSPATH' ) || exit;

class NRES_Correos {

	public static function iniciar() {
		add_action( 'nres_reserva_confirmada', array( __CLASS__, 'confirmada' ) );
		add_action( 'nres_reserva_reagendada', array( __CLASS__, 'reagendada' ), 10, 3 );
		add_action( 'nres_reserva_cancelada', array( __CLASS__, 'cancelada' ) );
		add_action( 'nres_reserva_conflicto', array( __CLASS__, 'conflicto' ), 10, 2 );
		add_action( 'nres_enviar_recordatorios', array( __CLASS__, 'recordatorios' ) );
	}

	/* ---------- Textos editables (Reservas > Correos) ---------- */

	/** Correos editables y su texto de fábrica. "interno" lleva además los datos de contacto del cliente. */
	public static function tipos() {
		return array(
			'confirmada_cliente'   => array( 'titulo' => 'Hora confirmada', 'para' => 'Cliente', 'interno' => false, 'calendario' => true, 'asunto' => 'Tu hora está confirmada', 'texto' => 'Hola {nombre}, tu hora quedó confirmada. Te esperamos.', 'cierre' => '' ),
			'confirmada_interno'   => array( 'titulo' => 'Nueva hora agendada', 'para' => 'Tú y el profesional', 'interno' => true, 'asunto' => 'Nueva hora agendada: {nombre}', 'texto' => 'Se agendó una nueva hora.', 'cierre' => '' ),
			'recordatorio_cliente' => array( 'titulo' => 'Recordatorio', 'para' => 'Cliente', 'interno' => false, 'asunto' => 'Recordatorio de tu hora', 'texto' => 'Hola {nombre}, te recordamos tu próxima hora:', 'cierre' => '' ),
			'reagendada_cliente'   => array( 'titulo' => 'Hora reagendada', 'para' => 'Cliente', 'interno' => false, 'calendario' => true, 'asunto' => 'Tu hora cambió de fecha', 'texto' => 'Hola {nombre}, tu hora fue reagendada. Estos son los nuevos datos:', 'cierre' => '' ),
			'reagendada_interno'   => array( 'titulo' => 'Hora reagendada', 'para' => 'Profesional', 'interno' => true, 'asunto' => 'Hora reagendada: {nombre}', 'texto' => 'Esta hora cambió. Los datos vigentes son:', 'cierre' => '' ),
			'cancelada_cliente'    => array( 'titulo' => 'Hora cancelada', 'para' => 'Cliente', 'interno' => false, 'asunto' => 'Tu hora fue cancelada', 'texto' => 'Hola {nombre}, esta hora fue cancelada:', 'cierre' => 'Si tienes dudas, responde este correo.' ),
			'cancelada_interno'    => array( 'titulo' => 'Hora cancelada', 'para' => 'Profesional', 'interno' => true, 'asunto' => 'Hora cancelada: {nombre}', 'texto' => 'Esta hora fue cancelada y volvió a quedar disponible:', 'cierre' => '' ),
		);
	}

	/** Configuración vigente de un correo: lo guardado sobre el texto de fábrica. */
	public static function config( $tipo ) {
		$guardados = (array) get_option( 'nres_correos', array() );
		return array_merge( array( 'activo' => 1 ), self::tipos()[ $tipo ], (array) ( $guardados[ $tipo ] ?? array() ) );
	}

	private static function rellenar( $texto, $r ) {
		$s = NRES_Datos::servicio( $r->servicio_id );
		$p = NRES_Datos::profesional( $r->profesional_id );
		return strtr( $texto, array(
			'{nombre}'      => $r->nombre,
			'{servicio}'    => $s ? $s->nombre : '',
			'{profesional}' => $p ? $p->nombre : '',
			'{fecha}'       => NRES_Datos::fecha( $r->inicio ),
			'{hora}'        => NRES_Datos::hora( $r->inicio ),
			'{precio}'      => NRES_Datos::precio( $r->precio ),
			'{sitio}'       => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
		) );
	}

	/** @return bool|null null si el correo está desactivado. */
	private static function mandar( $tipo, $r, $para, $forzar = false ) {
		$c = self::config( $tipo );
		if ( ! $c['activo'] && ! $forzar ) {
			return null;
		}
		$parrafos = function ( $texto ) use ( $r ) {
			return '' === trim( $texto ) ? '' : wpautop( make_clickable( esc_html( self::rellenar( $texto, $r ) ) ) );
		};
		return self::enviar(
			$para,
			self::rellenar( $c['asunto'], $r ),
			$parrafos( $c['texto'] ) . self::detalle( $r, $c['interno'] ) . $parrafos( $c['cierre'] ) . ( empty( $c['calendario'] ) ? '' : self::enlace_calendario( $r ) ),
			$c['interno'] ? $r->email : self::correos_avisos()[0] ?? ''
		);
	}

	/** Correo de muestra con datos ficticios. */
	public static function probar( $tipo, $para ) {
		$s = NRES_Datos::servicios()[0] ?? null;
		$p = NRES_Datos::profesionales()[0] ?? null;
		$i = current_datetime()->modify( '+1 day' )->format( 'Y-m-d' ) . ' 10:00:00';
		return (bool) self::mandar( $tipo, (object) array(
			'servicio_id' => $s ? $s->id : 0, 'profesional_id' => $p ? $p->id : 0, 'precio' => $s ? $s->precio : 0,
			'inicio' => $i, 'fin' => NRES_Agenda::sumar( $i, $s ? $s->duracion : 60 ),
			'nombre' => 'Persona de Ejemplo', 'email' => $para, 'telefono' => '+56 9 1234 5678', 'comentario' => 'Este es un correo de prueba.', 'order_id' => 0,
		), $para, true );
	}

	/** @return string[] */
	public static function correos_avisos() {
		return array_values( array_filter( array_map( 'trim', explode( ',', (string) NRES_Datos::ajuste( 'correo_aviso' ) ) ), 'is_email' ) );
	}

	/* ---------- Avisos ---------- */

	public static function confirmada( $r ) {
		self::mandar( 'confirmada_cliente', $r, $r->email );
		// Si el profesional también es el correo para tus avisos, recibe uno solo.
		foreach ( array_unique( array_merge( array( self::correo_profesional( $r ) ), self::correos_avisos() ) ) as $para ) {
			self::mandar( 'confirmada_interno', $r, $para );
		}
	}

	public static function reagendada( $r, $avisar = true, $antes = null ) {
		if ( ! $avisar ) {
			return;
		}
		self::mandar( 'reagendada_cliente', $r, $r->email );
		self::mandar( 'reagendada_interno', $r, self::correo_profesional( $r ) );
		if ( $antes && (int) $antes->profesional_id !== (int) $r->profesional_id && self::config( 'reagendada_interno' )['activo'] ) {
			self::enviar( self::correo_profesional( $antes ), 'Hora reasignada: ' . $r->nombre, self::p( 'Esta hora pasó a otro profesional y quedó libre en tu agenda:' ) . self::detalle( $antes, true ) );
		}
	}

	public static function cancelada( $r ) {
		self::mandar( 'cancelada_cliente', $r, $r->email );
		self::mandar( 'cancelada_interno', $r, self::correo_profesional( $r ) );
	}

	/** Alerta de dinero recibido sin hora: no se puede desactivar. */
	public static function conflicto( $r, $order_id ) {
		self::enviar(
			self::correos_avisos() ? implode( ',', self::correos_avisos() ) : get_option( 'admin_email' ),
			'Revisar: pago recibido sin hora disponible (pedido #' . $order_id . ')',
			self::p( 'El pago del pedido #' . $order_id . ' se aprobó, pero la hora ya no estaba disponible. Contacta a la persona para reagendar desde Reservas, o devuelve el dinero desde el pedido.' ) . self::detalle( $r, true )
		);
	}

	public static function recordatorios() {
		global $wpdb;
		$horas = (int) NRES_Datos::ajuste( 'recordatorio' );
		if ( $horas <= 0 ) {
			return;
		}
		$ahora     = current_datetime();
		$limite    = $ahora->modify( "+$horas hours" )->format( 'Y-m-d H:i:s' );
		$reservas  = $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . NRES_Datos::t( 'reservas' ) . " WHERE estado = 'confirmada' AND recordada = 0 AND inicio > %s AND inicio <= %s LIMIT 100",
			$ahora->format( 'Y-m-d H:i:s' ), $limite
		) );
		foreach ( $reservas as $r ) {
			// Se marca antes de enviar: es preferible perder uno que repetirlo.
			if ( ! NRES_Reservas::actualizar( $r->id, array( 'recordada' => 1 ) ) ) {
				continue;
			}
			// Quien reservó hace muy poco ya tiene la confirmación fresca.
			if ( $r->creada > $ahora->modify( '-3 hours' )->format( 'Y-m-d H:i:s' ) ) {
				continue;
			}
			self::mandar( 'recordatorio_cliente', $r, $r->email );
		}
	}

	/* ---------- Piezas ---------- */

	private static function p( $texto ) {
		return '<p>' . esc_html( $texto ) . '</p>';
	}

	private static function correo_profesional( $r ) {
		$p = NRES_Datos::profesional( $r->profesional_id );
		return $p ? $p->email : '';
	}

	private static function detalle( $r, $interno = false ) {
		$s     = NRES_Datos::servicio( $r->servicio_id );
		$p     = NRES_Datos::profesional( $r->profesional_id );
		$filas = array(
			'Servicio'    => $s ? $s->nombre : '',
			'Profesional' => $p ? $p->nombre : '',
			'Fecha'       => NRES_Datos::fecha( $r->inicio ),
			'Hora'        => NRES_Datos::hora( $r->inicio ) . ' a ' . NRES_Datos::hora( $r->fin ),
		);
		if ( $interno ) {
			$filas += array(
				'Cliente'    => $r->nombre,
				'Correo'     => $r->email,
				'Teléfono'   => $r->telefono,
				'Comentario' => $r->comentario,
				'Pedido'     => $r->order_id ? '#' . $r->order_id : '',
			);
		}
		$html = '<table cellspacing="0" cellpadding="8" border="1" style="width:100%;border-collapse:collapse;border:1px solid #e5e5e5;margin:0 0 16px">';
		foreach ( array_filter( $filas ) as $k => $v ) {
			$html .= '<tr><th scope="row" style="text-align:left;width:32%;border:1px solid #e5e5e5">' . esc_html( $k ) . '</th><td style="border:1px solid #e5e5e5">' . nl2br( esc_html( $v ) ) . '</td></tr>';
		}
		return $html . '</table>';
	}

	private static function enlace_calendario( $r ) {
		$s   = NRES_Datos::servicio( $r->servicio_id );
		$f   = function ( $mysql ) {
			return ( new DateTimeImmutable( $mysql, wp_timezone() ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Ymd\THis\Z' );
		};
		$url = 'https://calendar.google.com/calendar/render?' . http_build_query( array(
			'action' => 'TEMPLATE',
			'text'   => ( $s ? $s->nombre . ' · ' : '' ) . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'dates'  => $f( $r->inicio ) . '/' . $f( $r->fin ),
		) );
		return '<p><a href="' . esc_url( $url ) . '">Agregar a Google Calendar</a></p>';
	}

	private static function enviar( $para, $asunto, $html, $responder_a = '' ) {
		if ( ! array_filter( array_map( 'trim', explode( ',', (string) $para ) ), 'is_email' ) ) {
			return false;
		}
		$mailer    = WC()->mailer();
		$cabeceras = "Content-Type: text/html\r\n" . ( is_email( $responder_a ) ? "Reply-To: $responder_a\r\n" : '' );
		return (bool) $mailer->send( $para, $asunto . ' · ' . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), $mailer->wrap_message( esc_html( $asunto ), $html ), $cabeceras );
	}
}
