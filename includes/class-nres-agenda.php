<?php
/**
 * Cálculo de horas disponibles.
 */
defined( 'ABSPATH' ) || exit;

class NRES_Agenda {

	/** @var int[] Reservas en el carro de quien consulta: para esa persona su propia hora sigue disponible. */
	public static $propias = array();

	/**
	 * Horas libres por día entre dos fechas (Y-m-d, ambas incluidas).
	 *
	 * @return array [ '2026-12-16' => [ '09:00' => [ids de profesionales libres], … ], … ]
	 */
	public static function disponibles( $servicio, array $profesionales, $desde, $hasta ) {
		$tz      = wp_timezone();
		$ahora   = new DateTimeImmutable( 'now', $tz );
		$minimo  = $ahora->modify( '+' . max( 0, (int) round( 60 * (float) NRES_Datos::ajuste( 'anticipacion' ) ) ) . ' minutes' );
		$ultimo  = $ahora->modify( '+' . max( 1, (int) NRES_Datos::ajuste( 'max_dias' ) ) . ' days' )->format( 'Y-m-d' );
		$desde   = max( $desde, $ahora->format( 'Y-m-d' ) );
		$hasta   = min( $hasta, $ultimo );
		$salida  = array();

		if ( $desde > $hasta || ! $profesionales ) {
			return $salida;
		}

		$duracion = max( 5, (int) $servicio->duracion );
		$bloque   = $duracion + max( 0, (int) $servicio->pausa );
		$paso     = self::paso( $servicio );

		foreach ( $profesionales as $pid ) {
			$semana     = NRES_Datos::semana( $pid );
			$especiales = NRES_Datos::especiales( $pid, $desde, $hasta );
			if ( ! $semana && ! $especiales ) {
				continue;
			}
			$ocupado = self::ocupado( $pid, $desde . ' 00:00:00', $hasta . ' 23:59:59' );

			for ( $d = new DateTimeImmutable( $desde, $tz ); $d->format( 'Y-m-d' ) <= $hasta; $d = $d->modify( '+1 day' ) ) {
				$dia = $d->format( 'Y-m-d' );
				foreach ( $especiales[ $dia ] ?? $semana[ (int) $d->format( 'N' ) ] ?? array() as $tramo ) {
					for ( $m = self::minutos( $tramo[0] ), $tope = self::minutos( $tramo[1] ); $m + $duracion <= $tope; $m += $paso ) {
						$ini = $dia . ' ' . self::hhmm( $m ) . ':00';
						if ( $ini < $minimo->format( 'Y-m-d H:i:s' ) ) {
							continue;
						}
						if ( self::choca( $ocupado, $ini, self::sumar( $ini, $duracion ), self::sumar( $ini, $bloque ) ) ) {
							continue;
						}
						$salida[ $dia ][ self::hhmm( $m ) ][] = (int) $pid;
					}
				}
			}
		}

		ksort( $salida );
		foreach ( $salida as &$horas ) {
			ksort( $horas );
		}
		return $salida;
	}

	/** Minutos entre una hora ofrecida y la siguiente. */
	private static function paso( $servicio ) {
		$paso = (int) NRES_Datos::ajuste( 'intervalo' );
		return $paso > 0 ? $paso : max( 5, (int) $servicio->duracion ) + max( 0, (int) $servicio->pausa );
	}

	/** Última hora del día en que alcanza a empezar el servicio ("16:00"), o '' si no cabe en ningún tramo. */
	public static function ultimo_inicio( $servicio, array $tramos ) {
		$ultimo = '';
		foreach ( $tramos as $t ) {
			$sobra = self::minutos( $t[1] ) - self::minutos( $t[0] ) - max( 5, (int) $servicio->duracion );
			if ( $sobra >= 0 ) {
				$paso   = self::paso( $servicio );
				$ultimo = max( $ultimo, self::hhmm( self::minutos( $t[0] ) + $paso * intdiv( $sobra, $paso ) ) );
			}
		}
		return $ultimo;
	}

	/**
	 * ¿Está libre ese bloque? Revisa solo reservas y bloqueos (no el horario semanal).
	 *
	 * @param int $excluir ID de reserva que no se considera (la propia).
	 */
	public static function libre( $profesional_id, $ini, $fin, $ocupa_hasta, $excluir = 0 ) {
		return ! self::choca( self::ocupado( $profesional_id, $ini, $ocupa_hasta, $excluir ), $ini, $fin, $ocupa_hasta );
	}

	/** Períodos ocupados: reservas confirmadas, retenidas por pago y bloqueos. */
	private static function ocupado( $profesional_id, $desde, $hasta, $excluir = 0 ) {
		global $wpdb;

		$reservas = $wpdb->get_results( $wpdb->prepare(
			'SELECT id, estado, inicio, ocupa_hasta AS fin, 1 AS es_reserva FROM ' . NRES_Datos::t( 'reservas' ) . "
			 WHERE profesional_id = %d AND id <> %d AND inicio < %s AND ocupa_hasta > %s
			 AND ( estado = 'confirmada' OR ( estado = 'pendiente' AND expira > %d ) )",
			$profesional_id, $excluir, $hasta, $desde, time()
		) );

		if ( self::$propias ) {
			$reservas = array_filter( $reservas, function ( $r ) {
				return 'confirmada' === $r->estado || ! in_array( (int) $r->id, self::$propias, true );
			} );
		}

		$bloqueos = $wpdb->get_results( $wpdb->prepare(
			'SELECT inicio, fin, 0 AS es_reserva FROM ' . NRES_Datos::t( 'bloqueos' ) . '
			 WHERE profesional_id IN (0, %d) AND inicio < %s AND fin > %s',
			$profesional_id, $hasta, $desde
		) );

		return array_merge( $reservas, $bloqueos );
	}

	/** La pausa posterior solo importa frente a otra reserva, no frente a un bloqueo. */
	private static function choca( array $ocupado, $ini, $fin, $ocupa_hasta ) {
		foreach ( $ocupado as $o ) {
			$mi_fin = $o->es_reserva ? $ocupa_hasta : $fin;
			if ( $ini < $o->fin && $mi_fin > $o->inicio ) {
				return true;
			}
		}
		return false;
	}

	/* ---------- Utilidades ---------- */

	public static function minutos( $hhmm ) {
		return 60 * (int) substr( $hhmm, 0, 2 ) + (int) substr( $hhmm, 3, 2 );
	}

	public static function hhmm( $minutos ) {
		return sprintf( '%02d:%02d', intdiv( $minutos, 60 ), $minutos % 60 );
	}

	/** Suma minutos a una hora de reloj. Se usa UTC a propósito para que el cambio de hora no altere el resultado. */
	public static function sumar( $mysql, $minutos ) {
		return gmdate( 'Y-m-d H:i:s', strtotime( $mysql . ' UTC' ) + 60 * (int) $minutos );
	}
}
