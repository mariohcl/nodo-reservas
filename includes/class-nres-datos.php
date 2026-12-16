<?php
/**
 * Tablas, ajustes y consultas básicas.
 * Las fechas se guardan en la hora local del sitio (Ajustes > Generales > Zona horaria).
 */
defined( 'ABSPATH' ) || exit;

class NRES_Datos {

	/** Nombre completo de una tabla propia. */
	public static function t( $nombre ) {
		global $wpdb;
		return $wpdb->prefix . 'nres_' . $nombre;
	}

	public static function instalar() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();

		dbDelta( 'CREATE TABLE ' . self::t( 'servicios' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			nombre varchar(190) NOT NULL DEFAULT '',
			categoria varchar(190) NOT NULL DEFAULT '',
			descripcion text NULL,
			icono varchar(40) NOT NULL DEFAULT '',
			duracion int(11) NOT NULL DEFAULT 60,
			pausa int(11) NOT NULL DEFAULT 0,
			precio decimal(14,2) NOT NULL DEFAULT 0,
			orden int(11) NOT NULL DEFAULT 0,
			activo tinyint(1) NOT NULL DEFAULT 1,
			PRIMARY KEY  (id)
		) $c;" );

		dbDelta( 'CREATE TABLE ' . self::t( 'profesionales' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			nombre varchar(190) NOT NULL DEFAULT '',
			especialidad varchar(190) NOT NULL DEFAULT '',
			email varchar(190) NOT NULL DEFAULT '',
			telefono varchar(60) NOT NULL DEFAULT '',
			foto_id bigint(20) unsigned NOT NULL DEFAULT 0,
			orden int(11) NOT NULL DEFAULT 0,
			activo tinyint(1) NOT NULL DEFAULT 1,
			PRIMARY KEY  (id)
		) $c;" );

		dbDelta( 'CREATE TABLE ' . self::t( 'prof_serv' ) . " (
			profesional_id bigint(20) unsigned NOT NULL,
			servicio_id bigint(20) unsigned NOT NULL,
			PRIMARY KEY  (profesional_id,servicio_id)
		) $c;" );

		// dia: 1 = lunes … 7 = domingo.
		dbDelta( 'CREATE TABLE ' . self::t( 'horarios' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			profesional_id bigint(20) unsigned NOT NULL,
			dia tinyint(1) NOT NULL,
			desde char(5) NOT NULL,
			hasta char(5) NOT NULL,
			PRIMARY KEY  (id),
			KEY profesional_id (profesional_id)
		) $c;" );

		// Horario especial de una fecha: reemplaza al semanal. desde vacío = ese día no atiende.
		dbDelta( 'CREATE TABLE ' . self::t( 'fechas' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			profesional_id bigint(20) unsigned NOT NULL,
			fecha date NOT NULL,
			desde char(5) NOT NULL DEFAULT '',
			hasta char(5) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY agenda (profesional_id,fecha)
		) $c;" );

		// profesional_id 0 = cierra todo el negocio.
		dbDelta( 'CREATE TABLE ' . self::t( 'bloqueos' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			profesional_id bigint(20) unsigned NOT NULL DEFAULT 0,
			inicio datetime NOT NULL,
			fin datetime NOT NULL,
			motivo varchar(190) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY profesional_id (profesional_id)
		) $c;" );

		// ocupa_hasta = fin + pausa entre atenciones. expira = timestamp unix mientras se espera el pago.
		dbDelta( 'CREATE TABLE ' . self::t( 'reservas' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			servicio_id bigint(20) unsigned NOT NULL,
			profesional_id bigint(20) unsigned NOT NULL,
			inicio datetime NOT NULL,
			fin datetime NOT NULL,
			ocupa_hasta datetime NOT NULL,
			estado varchar(20) NOT NULL DEFAULT 'pendiente',
			expira bigint(20) NOT NULL DEFAULT 0,
			precio decimal(14,2) NOT NULL DEFAULT 0,
			nombre varchar(190) NOT NULL DEFAULT '',
			email varchar(190) NOT NULL DEFAULT '',
			telefono varchar(60) NOT NULL DEFAULT '',
			comentario text NULL,
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			origen varchar(20) NOT NULL DEFAULT 'web',
			origen_id bigint(20) unsigned NOT NULL DEFAULT 0,
			ip_hash varchar(64) NOT NULL DEFAULT '',
			recordada tinyint(1) NOT NULL DEFAULT 0,
			creada datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY agenda (profesional_id,inicio),
			KEY order_id (order_id),
			KEY estado (estado)
		) $c;" );

		self::migrar();
		update_option( 'nres_db', NRES_VERSION );
	}

	/**
	 * Este plugin se llamó "AMA · Reservas" hasta la versión 1.4. Si encuentra sus datos y aquí todavía
	 * no hay nada, los copia. Las tablas antiguas quedan intactas como respaldo.
	 */
	private static function migrar() {
		global $wpdb;
		$vieja = $wpdb->prefix . 'amar_';
		$hay   = function ( $tabla ) use ( $wpdb ) {
			return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $tabla ) ) ) === $tabla;
		};
		if ( get_option( 'nres_db' ) || ! $hay( $vieja . 'servicios' ) ) {
			return;
		}
		foreach ( array( 'servicios', 'profesionales', 'prof_serv', 'horarios', 'fechas', 'bloqueos', 'reservas' ) as $t ) {
			if ( ! $hay( $vieja . $t ) || $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::t( $t ) ) ) {
				continue;
			}
			$cols = '`' . implode( '`,`', array_intersect( $wpdb->get_col( 'DESCRIBE ' . self::t( $t ) ), $wpdb->get_col( "DESCRIBE {$vieja}$t" ) ) ) . '`';
			$wpdb->query( 'INSERT INTO ' . self::t( $t ) . " ($cols) SELECT $cols FROM {$vieja}$t" );
			// Continúa la numeración, para no reutilizar el número de algo que fue eliminado.
			$estado = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $vieja . $t ) ) );
			if ( $estado && $estado->Auto_increment ) {
				$wpdb->query( 'ALTER TABLE ' . self::t( $t ) . ' AUTO_INCREMENT = ' . (int) $estado->Auto_increment );
			}
		}
		foreach ( array( 'ajustes', 'correos', 'mapa_amelia' ) as $o ) {
			$valor = get_option( 'amar_' . $o );
			if ( false !== $valor && false === get_option( 'nres_' . $o ) ) {
				add_option( 'nres_' . $o, $valor );
			}
		}
		// Los pedidos anteriores siguen unidos a su hora.
		$meta = $wpdb->prefix . 'woocommerce_order_itemmeta';
		if ( $hay( $meta ) ) {
			$wpdb->query( "INSERT INTO $meta (order_item_id, meta_key, meta_value) SELECT order_item_id, '_nres_reserva_id', meta_value FROM $meta WHERE meta_key = '_amar_reserva_id'" );
		}
		update_option( 'nres_viene_de_ama', 1 );
	}

	/* ---------- Ajustes ---------- */

	public static function ajustes() {
		$base = array(
			'intervalo'          => 0,      // minutos entre horas ofrecidas; 0 = duración + pausa del servicio.
			'anticipacion'       => 3,      // horas mínimas de anticipación.
			'max_dias'           => 60,     // hasta cuántos días a futuro se puede reservar.
			'retencion'          => 15,     // minutos que se guarda la hora mientras se paga.
			'una_por_compra'     => 1,
			'pago_directo'       => 1,      // del formulario de la agenda directo al banco, sin pasar por el checkout.
			'checkout_simple'    => 1,
			'pagos_bloqueados'   => array( 'cod', 'cheque', 'bacs' ),
			'color'              => '',     // vacío = color primario del tema.
			'correo_aviso'       => get_option( 'admin_email' ),
			'recordatorio'       => 24,     // horas antes; 0 = no enviar.
			'producto_id'        => 0,
		);
		return wp_parse_args( get_option( 'nres_ajustes', array() ), $base );
	}

	public static function ajuste( $clave ) {
		$a = self::ajustes();
		return $a[ $clave ] ?? null;
	}

	public static function guardar_ajustes( array $nuevos ) {
		update_option( 'nres_ajustes', array_merge( self::ajustes(), $nuevos ) );
	}

	/* ---------- Servicios y profesionales ---------- */

	public static function servicios( $solo_activos = false ) {
		global $wpdb;
		$where = $solo_activos ? 'WHERE activo = 1' : '';
		return $wpdb->get_results( 'SELECT * FROM ' . self::t( 'servicios' ) . " $where ORDER BY orden, nombre" );
	}

	public static function servicio( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'servicios' ) . ' WHERE id = %d', $id ) );
	}

	public static function profesionales( $solo_activos = false ) {
		global $wpdb;
		$where = $solo_activos ? 'WHERE activo = 1' : '';
		return $wpdb->get_results( 'SELECT * FROM ' . self::t( 'profesionales' ) . " $where ORDER BY orden, nombre" );
	}

	public static function profesional( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'profesionales' ) . ' WHERE id = %d', $id ) );
	}

	/** IDs de profesionales activos que realizan un servicio, en el orden del panel. */
	public static function profesionales_de( $servicio_id ) {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
			'SELECT p.id FROM ' . self::t( 'profesionales' ) . ' p
			 INNER JOIN ' . self::t( 'prof_serv' ) . ' ps ON ps.profesional_id = p.id
			 WHERE ps.servicio_id = %d AND p.activo = 1 ORDER BY p.orden, p.nombre',
			$servicio_id
		) ) );
	}

	public static function servicios_de( $profesional_id ) {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
			'SELECT servicio_id FROM ' . self::t( 'prof_serv' ) . ' WHERE profesional_id = %d',
			$profesional_id
		) ) );
	}

	public static function horarios( $profesional_id ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . self::t( 'horarios' ) . ' WHERE profesional_id = %d ORDER BY dia, desde',
			$profesional_id
		) );
	}

	/** Horario semanal. @return array [ dia => [ [desde, hasta], … ] ] */
	public static function semana( $profesional_id ) {
		$semana = array();
		foreach ( self::horarios( $profesional_id ) as $h ) {
			$semana[ (int) $h->dia ][] = array( $h->desde, $h->hasta );
		}
		return $semana;
	}

	/** Fechas con horario especial. @return array [ 'Y-m-d' => [ [desde, hasta], … ] ]; lista vacía = no atiende. */
	public static function especiales( $profesional_id, $desde, $hasta ) {
		global $wpdb;
		$fechas = array();
		foreach ( $wpdb->get_results( $wpdb->prepare(
			'SELECT fecha, desde, hasta FROM ' . self::t( 'fechas' ) . ' WHERE profesional_id = %d AND fecha BETWEEN %s AND %s ORDER BY fecha, desde',
			$profesional_id, $desde, $hasta
		) ) as $f ) {
			$fechas += array( $f->fecha => array() );
			if ( '' !== $f->desde ) {
				$fechas[ $f->fecha ][] = array( $f->desde, $f->hasta );
			}
		}
		return $fechas;
	}

	/** Bloqueos vigentes o futuros de un profesional (0 = todo el negocio). */
	public static function bloqueos( $profesional_id ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . self::t( 'bloqueos' ) . ' WHERE profesional_id = %d AND fin >= %s ORDER BY inicio',
			$profesional_id,
			current_time( 'Y-m-d 00:00:00' )
		) );
	}

	/* ---------- Fechas ---------- */

	/** "miércoles 16 de diciembre de 2026" en español, sin depender del idioma del sitio. */
	public static function fecha( $mysql ) {
		$dias  = array( 'domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado' );
		$meses = array( 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre' );
		$d     = new DateTimeImmutable( $mysql, wp_timezone() );
		return sprintf( '%s %d de %s de %s', $dias[ (int) $d->format( 'w' ) ], $d->format( 'j' ), $meses[ (int) $d->format( 'n' ) - 1 ], $d->format( 'Y' ) );
	}

	public static function hora( $mysql ) {
		return substr( $mysql, 11, 5 );
	}

	/** Precio como texto plano, con el formato de la tienda. */
	public static function precio( $monto ) {
		return html_entity_decode( wp_strip_all_tags( wc_price( $monto ) ), ENT_QUOTES, 'UTF-8' );
	}
}
