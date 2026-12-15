<?php
/**
 * Copia los datos de Amelia (solo lectura sobre sus tablas).
 * Las citas y bloqueos por horas de Amelia están en UTC; los días libres, en hora local.
 */
defined( 'ABSPATH' ) || exit;

class NRES_Importar {

	private static function a( $tabla ) {
		global $wpdb;
		return $wpdb->prefix . 'amelia_' . $tabla;
	}

	public static function hay_amelia() {
		global $wpdb;
		$t = self::a( 'services' );
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ) === $t;
	}

	private static function local( $utc ) {
		return ( new DateTimeImmutable( $utc, new DateTimeZone( 'UTC' ) ) )->setTimezone( wp_timezone() )->format( 'Y-m-d H:i:s' );
	}

	public static function ejecutar() {
		global $wpdb;
		$mapa  = wp_parse_args( get_option( 'nres_mapa_amelia', array() ), array( 'servicios' => array(), 'profesionales' => array() ) );
		$total = array( 'servicios' => 0, 'profesionales' => 0, 'reservas' => 0 );

		// Servicios.
		foreach ( $wpdb->get_results( 'SELECT s.*, c.name AS cat FROM ' . self::a( 'services' ) . ' s LEFT JOIN ' . self::a( 'categories' ) . ' c ON c.id = s.categoryId ORDER BY s.position, s.id' ) as $i => $s ) {
			if ( isset( $mapa['servicios'][ $s->id ] ) && NRES_Datos::servicio( $mapa['servicios'][ $s->id ] ) ) {
				continue;
			}
			$wpdb->insert( NRES_Datos::t( 'servicios' ), array(
				'nombre'      => $s->name,
				'categoria'   => (string) $s->cat,
				'descripcion' => trim( wp_strip_all_tags( (string) $s->description ) ),
				'duracion'    => max( 5, (int) round( $s->duration / 60 ) ),
				'pausa'       => (int) round( ( (int) $s->timeBefore + (int) $s->timeAfter ) / 60 ),
				'precio'      => (float) $s->price,
				'orden'       => $i,
				'activo'      => 'visible' === $s->status ? 1 : 0,
			) );
			$mapa['servicios'][ $s->id ] = (int) $wpdb->insert_id;
			++$total['servicios'];
		}

		// Profesionales.
		foreach ( $wpdb->get_results( 'SELECT * FROM ' . self::a( 'users' ) . " WHERE type = 'provider' ORDER BY id" ) as $i => $u ) {
			if ( isset( $mapa['profesionales'][ $u->id ] ) && NRES_Datos::profesional( $mapa['profesionales'][ $u->id ] ) ) {
				continue;
			}
			$wpdb->insert( NRES_Datos::t( 'profesionales' ), array(
				'nombre'   => trim( $u->firstName . ' ' . $u->lastName ),
				'email'    => (string) $u->email,
				'telefono' => (string) $u->phone,
				'foto_id'  => $u->pictureFullPath ? attachment_url_to_postid( $u->pictureFullPath ) : 0,
				'orden'    => $i,
				'activo'   => 'visible' === $u->status ? 1 : 0,
			) );
			$pid                             = (int) $wpdb->insert_id;
			$mapa['profesionales'][ $u->id ] = $pid;
			++$total['profesionales'];

			foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT serviceId FROM ' . self::a( 'providers_to_services' ) . ' WHERE userId = %d', $u->id ) ) as $sid ) {
				if ( isset( $mapa['servicios'][ $sid ] ) ) {
					$wpdb->replace( NRES_Datos::t( 'prof_serv' ), array( 'profesional_id' => $pid, 'servicio_id' => $mapa['servicios'][ $sid ] ) );
				}
			}
			foreach ( self::horario( $u->id ) as $h ) {
				$wpdb->insert( NRES_Datos::t( 'horarios' ), array( 'profesional_id' => $pid, 'dia' => $h[0], 'desde' => $h[1], 'hasta' => $h[2] ) );
			}
			self::dias_libres( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::a( 'providers_to_daysoff' ) . ' WHERE userId = %d', $u->id ) ), $pid );
		}

		// Horas futuras ya agendadas.
		$citas = $wpdb->get_results( $wpdb->prepare(
			'SELECT b.id, b.price, b.info, a.bookingStart, a.bookingEnd, a.serviceId, a.providerId, a.internalNotes, u.firstName, u.lastName, u.email, u.phone
			 FROM ' . self::a( 'customer_bookings' ) . ' b
			 INNER JOIN ' . self::a( 'appointments' ) . ' a ON a.id = b.appointmentId
			 LEFT JOIN ' . self::a( 'users' ) . " u ON u.id = b.customerId
			 WHERE b.status IN ('approved','pending') AND a.status IN ('approved','pending') AND a.bookingEnd > %s ORDER BY a.bookingStart",
			gmdate( 'Y-m-d H:i:s' )
		) );
		foreach ( $citas as $c ) {
			$s = isset( $mapa['servicios'][ $c->serviceId ] ) ? NRES_Datos::servicio( $mapa['servicios'][ $c->serviceId ] ) : null;
			$p = $mapa['profesionales'][ $c->providerId ] ?? 0;
			$ya = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . NRES_Datos::t( 'reservas' ) . " WHERE origen = 'amelia' AND origen_id = %d", $c->id ) );
			if ( ! $s || ! $p || $ya ) {
				continue;
			}
			$fin = self::local( $c->bookingEnd );
			$r   = NRES_Reservas::insertar( $s, $p, self::local( $c->bookingStart ), array(
				'nombre'     => trim( $c->firstName . ' ' . $c->lastName ),
				'email'      => (string) $c->email,
				'telefono'   => (string) $c->phone,
				'comentario' => (string) $c->internalNotes,
			), array(
				'fin'         => $fin,
				'ocupa_hasta' => NRES_Agenda::sumar( $fin, $s->pausa ),
				'precio'      => (float) $c->price,
				'estado'      => 'confirmada',
				'origen'      => 'amelia',
				'origen_id'   => (int) $c->id,
			) );
			$total['reservas'] += is_wp_error( $r ) ? 0 : 1;
		}

		// Días libres de todo el negocio, una sola vez.
		if ( empty( $mapa['centro'] ) ) {
			self::dias_libres( $wpdb->get_results( 'SELECT * FROM ' . self::a( 'providers_to_daysoff' ) . ' WHERE userId IS NULL' ), 0 );
			$mapa['centro'] = 1;
		}

		update_option( 'nres_mapa_amelia', $mapa, false );
		return $total;
	}

	/** Horario semanal de un empleado, descontando sus descansos. @return array [ [dia, desde, hasta], … ] */
	private static function horario( $user_id ) {
		global $wpdb;
		$dias = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::a( 'providers_to_weekdays' ) . ' WHERE userId = %d ORDER BY dayIndex, startTime', $user_id ) );
		$filas = array();
		foreach ( $dias as $d ) {
			$tramos = $wpdb->get_results( $wpdb->prepare( 'SELECT startTime, endTime FROM ' . self::a( 'providers_to_periods' ) . ' WHERE weekDayId = %d ORDER BY startTime', $d->id ) );
			$pausas = $wpdb->get_results( $wpdb->prepare( 'SELECT startTime, endTime FROM ' . self::a( 'providers_to_timeouts' ) . ' WHERE weekDayId = %d ORDER BY startTime', $d->id ) );
			foreach ( $tramos ? $tramos : array( $d ) as $t ) {
				self::descontar( $filas, (int) $d->dayIndex, $t->startTime, $t->endTime, array_map( function ( $x ) {
					return array( $x->startTime, $x->endTime );
				}, $pausas ) );
			}
		}
		if ( $dias ) {
			return $filas;
		}
		// Sin horario propio: Amelia usa el horario general.
		$conf = get_option( 'amelia_settings' );
		$conf = is_string( $conf ) ? json_decode( $conf, true ) : $conf;
		foreach ( (array) ( $conf['weekSchedule'] ?? array() ) as $i => $d ) {
			$tramos = array();
			foreach ( (array) ( $d['periods'] ?? array() ) as $p ) {
				$tramos[] = $p['time'] ?? array();
			}
			$pausas = array_map( function ( $b ) {
				return $b['time'] ?? array( '', '' );
			}, (array) ( $d['breaks'] ?? array() ) );
			foreach ( $tramos ? $tramos : array( $d['time'] ?? array() ) as $t ) {
				if ( ! empty( $t[0] ) && ! empty( $t[1] ) ) {
					self::descontar( $filas, $i + 1, $t[0], $t[1], $pausas );
				}
			}
		}
		return $filas;
	}

	private static function descontar( array &$filas, $dia, $desde, $hasta, array $pausas ) {
		$desde = substr( $desde, 0, 5 );
		$hasta = substr( $hasta, 0, 5 );
		$hasta = '00:00' === $hasta || '24:00' === $hasta ? '23:59' : $hasta;
		foreach ( $pausas as $p ) {
			$p1 = substr( $p[0], 0, 5 );
			$p2 = substr( $p[1], 0, 5 );
			if ( $p1 < $hasta && $p2 > $desde ) {
				if ( $p1 > $desde ) {
					$filas[] = array( $dia, $desde, $p1 );
				}
				$desde = $p2;
			}
		}
		if ( $desde < $hasta ) {
			$filas[] = array( $dia, $desde, $hasta );
		}
	}

	private static function dias_libres( array $filas, $profesional_id ) {
		global $wpdb;
		$anio = (int) current_time( 'Y' );
		foreach ( $filas as $d ) {
			$horas = isset( $d->type ) && 'blockTime' === $d->type;
			$ini   = $horas ? self::local( $d->startDate ) : substr( $d->startDate, 0, 10 ) . ' 00:00:00';
			$fin   = $horas ? self::local( $d->endDate ) : substr( $d->endDate, 0, 10 ) . ' 23:59:59';
			$lista = array( array( $ini, $fin ) );
			if ( $d->repeat ) { // Se repite cada año: se cargan este y el próximo.
				$lista  = array();
				$cruza  = (int) substr( $fin, 0, 4 ) - (int) substr( $ini, 0, 4 );
				foreach ( array( $anio, $anio + 1 ) as $a ) {
					$lista[] = array( $a . substr( $ini, 4 ), ( $a + $cruza ) . substr( $fin, 4 ) );
				}
			}
			foreach ( $lista as $l ) {
				if ( $l[1] >= current_time( 'mysql' ) ) {
					$wpdb->insert( NRES_Datos::t( 'bloqueos' ), array( 'profesional_id' => $profesional_id, 'inicio' => $l[0], 'fin' => $l[1], 'motivo' => (string) $d->name ) );
				}
			}
		}
	}
}
