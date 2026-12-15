<?php
/**
 * Ciclo de vida de una reserva.
 *
 * pendiente  → hora retenida mientras se paga (vence sola en "expira")
 * confirmada → pagada (o creada a mano desde el panel)
 * expirada   → no se pagó a tiempo; la hora vuelve a estar libre
 * cancelada  → anulada; la hora vuelve a estar libre
 * conflicto  → el pago llegó tarde y la hora ya era de otra persona: hay que reagendar o devolver
 */
defined( 'ABSPATH' ) || exit;

class NRES_Reservas {

	const MAX_RETENIDAS_POR_IP = 4;

	public static function iniciar() {
		add_action( 'nres_tareas', array( __CLASS__, 'limpiar' ) );
		if ( ! wp_next_scheduled( 'nres_tareas' ) ) {
			wp_schedule_event( time() + 300, 'hourly', 'nres_tareas' );
		}
	}

	public static function estados() {
		return array(
			'confirmada' => 'Confirmada',
			'pendiente'  => 'Esperando pago',
			'conflicto'  => 'Pagada, hora tomada',
			'cancelada'  => 'Cancelada',
			'expirada'   => 'No pagada',
		);
	}

	public static function obtener( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . NRES_Datos::t( 'reservas' ) . ' WHERE id = %d', $id ) );
	}

	public static function actualizar( $id, array $datos ) {
		global $wpdb;
		return $wpdb->update( NRES_Datos::t( 'reservas' ), $datos, array( 'id' => (int) $id ) );
	}

	/**
	 * Ejecuta algo con la agenda del profesional bloqueada, para que dos personas
	 * no puedan tomar la misma hora al mismo tiempo.
	 */
	private static function con_candado( $profesional_id, callable $hacer ) {
		global $wpdb;
		$llave = substr( md5( DB_NAME . $wpdb->prefix ), 0, 12 ) . '_nres_' . (int) $profesional_id;
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 8)', $llave ) ) ) {
			return new WP_Error( 'ocupado', 'La agenda está muy solicitada en este momento. Inténtalo de nuevo en unos segundos.' );
		}
		try {
			return $hacer();
		} finally {
			$wpdb->query( $wpdb->prepare( 'DO RELEASE_LOCK(%s)', $llave ) );
		}
	}

	private static function vencimiento() {
		return time() + 60 * max( 5, (int) NRES_Datos::ajuste( 'retencion' ) );
	}

	/**
	 * Retiene una hora a la espera del pago.
	 *
	 * @param int[] $candidatos Profesionales posibles, en orden de preferencia.
	 * @return int|WP_Error ID de la reserva.
	 */
	public static function retener( $servicio, array $candidatos, $dia, $hora, array $cliente ) {
		$no_disponible = new WP_Error( 'tomada', 'Esa hora acaba de ser tomada. Elige otra, por favor.' );

		foreach ( $candidatos as $pid ) {
			$r = self::con_candado( $pid, function () use ( $servicio, $pid, $dia, $hora, $cliente ) {
				// Se recalcula dentro del candado: horario, anticipación, bloqueos y reservas.
				$libres = NRES_Agenda::disponibles( $servicio, array( $pid ), $dia, $dia );
				if ( empty( $libres[ $dia ][ $hora ] ) ) {
					return 0;
				}
				return self::insertar( $servicio, $pid, "$dia $hora:00", $cliente, array(
					'estado' => 'pendiente',
					'expira' => self::vencimiento(),
				) );
			} );
			if ( is_wp_error( $r ) || $r ) {
				return $r;
			}
		}
		return $no_disponible;
	}

	/** Reserva creada desde el panel: no pasa por pago y puede ir fuera del horario semanal. */
	public static function crear_manual( $servicio, $profesional_id, $inicio, array $cliente ) {
		return self::con_candado( $profesional_id, function () use ( $servicio, $profesional_id, $inicio, $cliente ) {
			if ( ! NRES_Agenda::libre( $profesional_id, $inicio, NRES_Agenda::sumar( $inicio, $servicio->duracion ), NRES_Agenda::sumar( $inicio, $servicio->duracion + $servicio->pausa ) ) ) {
				return new WP_Error( 'tomada', 'Ese profesional ya tiene algo agendado o bloqueado a esa hora.' );
			}
			return self::insertar( $servicio, $profesional_id, $inicio, $cliente, array(
				'estado' => 'confirmada',
				'origen' => 'panel',
			) );
		} );
	}

	public static function insertar( $servicio, $profesional_id, $inicio, array $cliente, array $extra ) {
		global $wpdb;
		$ok = $wpdb->insert( NRES_Datos::t( 'reservas' ), array_merge( array(
			'servicio_id'    => (int) $servicio->id,
			'profesional_id' => (int) $profesional_id,
			'inicio'         => $inicio,
			'fin'            => NRES_Agenda::sumar( $inicio, $servicio->duracion ),
			'ocupa_hasta'    => NRES_Agenda::sumar( $inicio, $servicio->duracion + $servicio->pausa ),
			'precio'         => $servicio->precio,
			'nombre'         => $cliente['nombre'],
			'email'          => $cliente['email'],
			'telefono'       => $cliente['telefono'],
			'comentario'     => $cliente['comentario'] ?? '',
			'ip_hash'        => $cliente['ip_hash'] ?? '',
			'creada'         => current_time( 'mysql' ),
		), $extra ) );
		return $ok ? (int) $wpdb->insert_id : new WP_Error( 'bd', 'No se pudo guardar la reserva. Inténtalo de nuevo.' );
	}

	/**
	 * Vuelve a retener una hora cuyo plazo venció, si sigue libre.
	 *
	 * @param int $minutos Retención especial (por ejemplo, transferencias).
	 */
	public static function renovar( $id, $minutos = 0 ) {
		$r = self::obtener( $id );
		if ( ! $r || ! in_array( $r->estado, array( 'pendiente', 'expirada' ), true ) || $r->inicio <= current_time( 'mysql' ) ) {
			return $r && 'confirmada' === $r->estado;
		}
		$ok = self::con_candado( $r->profesional_id, function () use ( $r, $minutos ) {
			if ( ! NRES_Agenda::libre( $r->profesional_id, $r->inicio, $r->fin, $r->ocupa_hasta, $r->id ) ) {
				return false;
			}
			self::actualizar( $r->id, array(
				'estado' => 'pendiente',
				'expira' => $minutos ? time() + 60 * $minutos : self::vencimiento(),
			) );
			return true;
		} );
		return true === $ok;
	}

	/** El cliente sacó la hora del carro o la cambió por otra. */
	public static function soltar( $id ) {
		$r = self::obtener( $id );
		if ( $r && 'pendiente' === $r->estado ) {
			self::actualizar( $id, array( 'estado' => 'expirada', 'expira' => 0 ) );
		}
	}

	/**
	 * El pago fue aprobado.
	 *
	 * @return string confirmada | conflicto | igual (ya estaba resuelta)
	 */
	public static function confirmar_pago( $id, $order_id ) {
		$r = self::obtener( $id );
		if ( ! $r ) {
			return 'igual';
		}

		$resultado = self::con_candado( $r->profesional_id, function () use ( $id, $order_id ) {
			$r = self::obtener( $id ); // Releer dentro del candado: Webpay puede avisar dos veces.
			if ( 'confirmada' === $r->estado || 'conflicto' === $r->estado ) {
				// Segundo pedido pagado por la misma hora: no es un aviso repetido, hay plata de por medio.
				return (int) $r->order_id === (int) $order_id ? 'igual' : 'duplicada';
			}
			$libre  = NRES_Agenda::libre( $r->profesional_id, $r->inicio, $r->fin, $r->ocupa_hasta, $r->id );
			$estado = $libre ? 'confirmada' : 'conflicto';
			self::actualizar( $id, array( 'estado' => $estado, 'expira' => 0, 'order_id' => (int) $order_id ) );
			return $estado;
		} );

		if ( is_wp_error( $resultado ) ) {
			// No se obtuvo el candado: queda marcada para revisión, nunca se pierde un pago.
			self::actualizar( $id, array( 'estado' => 'conflicto', 'order_id' => (int) $order_id ) );
			$resultado = 'conflicto';
		}

		if ( 'confirmada' === $resultado ) {
			do_action( 'nres_reserva_confirmada', self::obtener( $id ) );
		} elseif ( 'conflicto' === $resultado || 'duplicada' === $resultado ) {
			do_action( 'nres_reserva_conflicto', self::obtener( $id ), (int) $order_id );
		}
		return $resultado;
	}

	public static function cancelar( $id, $avisar = true ) {
		$r = self::obtener( $id );
		if ( ! $r || 'cancelada' === $r->estado ) {
			return;
		}
		$estaba_tomada = in_array( $r->estado, array( 'confirmada', 'conflicto' ), true );
		self::actualizar( $id, array( 'estado' => 'cancelada', 'expira' => 0 ) );
		if ( $estaba_tomada && $avisar ) {
			do_action( 'nres_reserva_cancelada', self::obtener( $id ) );
		}
	}

	/** Cambia fecha y/o profesional. También resuelve un "conflicto". */
	public static function reagendar( $id, $profesional_id, $inicio, $avisar = true ) {
		$r = self::obtener( $id );
		$s = $r ? NRES_Datos::servicio( $r->servicio_id ) : null;
		if ( ! $r ) {
			return new WP_Error( 'no_existe', 'La reserva no existe.' );
		}
		// Se conserva la duración con que se vendió, aunque el servicio haya cambiado después.
		$duracion = ( strtotime( $r->fin . ' UTC' ) - strtotime( $r->inicio . ' UTC' ) ) / 60;
		$pausa    = $s ? (int) $s->pausa : 0;
		$fin      = NRES_Agenda::sumar( $inicio, $duracion );
		$hasta    = NRES_Agenda::sumar( $inicio, $duracion + $pausa );

		$ok = self::con_candado( $profesional_id, function () use ( $id, $profesional_id, $inicio, $fin, $hasta ) {
			if ( ! NRES_Agenda::libre( $profesional_id, $inicio, $fin, $hasta, $id ) ) {
				return new WP_Error( 'tomada', 'Ese profesional ya tiene algo agendado o bloqueado a esa hora.' );
			}
			self::actualizar( $id, array(
				'profesional_id' => (int) $profesional_id,
				'inicio'         => $inicio,
				'fin'            => $fin,
				'ocupa_hasta'    => $hasta,
				'estado'         => 'confirmada',
				'expira'         => 0,
				'recordada'      => 0,
			) );
			return true;
		} );

		if ( true === $ok ) {
			do_action( 'nres_reserva_reagendada', self::obtener( $id ), $avisar, $r );
		}
		return $ok;
	}

	public static function retenidas_por_ip( $ip_hash ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT COUNT(*) FROM ' . NRES_Datos::t( 'reservas' ) . " WHERE ip_hash = %s AND estado = 'pendiente' AND expira > %d",
			$ip_hash, time()
		) );
	}

	/** Tarea horaria: ordena estados vencidos y borra intentos antiguos que nunca llegaron a pedido. */
	public static function limpiar() {
		global $wpdb;
		$t = NRES_Datos::t( 'reservas' );
		$wpdb->query( $wpdb->prepare( "UPDATE $t SET estado = 'expirada' WHERE estado = 'pendiente' AND expira <= %d", time() ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM $t WHERE estado = 'expirada' AND order_id = 0 AND creada < %s", gmdate( 'Y-m-d H:i:s', strtotime( current_time( 'mysql' ) . ' UTC' ) - 7 * DAY_IN_SECONDS ) ) );
		do_action( 'nres_enviar_recordatorios' );
	}
}
