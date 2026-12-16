<?php
/**
 * Cobro: la hora viaja en el carro como una línea de WooCommerce y se confirma con el pago del pedido.
 */
defined( 'ABSPATH' ) || exit;

class NRES_Woo {

	const CLAVE = 'nres_reserva'; // Dato de la línea del carro.
	const META  = '_nres_reserva_id'; // Dato de la línea del pedido.

	public static function iniciar() {
		// Carro.
		add_filter( 'woocommerce_add_cart_item', array( __CLASS__, 'preparar_linea' ) );
		add_filter( 'woocommerce_get_cart_item_from_session', array( __CLASS__, 'preparar_linea' ) );
		add_action( 'woocommerce_before_calculate_totals', array( __CLASS__, 'fijar_precios' ), 99 );
		add_filter( 'woocommerce_get_item_data', array( __CLASS__, 'datos_visibles' ), 10, 2 );
		add_filter( 'woocommerce_add_to_cart_validation', array( __CLASS__, 'impedir_compra_directa' ), 10, 2 );
		add_action( 'woocommerce_remove_cart_item', array( __CLASS__, 'al_quitar' ), 10, 2 );
		add_action( 'woocommerce_check_cart_items', array( __CLASS__, 'revisar_carro' ) );

		// Checkout.
		add_filter( 'woocommerce_available_payment_gateways', array( __CLASS__, 'filtrar_pagos' ), 99 );
		add_filter( 'woocommerce_checkout_fields', array( __CLASS__, 'simplificar_checkout' ), 99 );
		add_filter( 'woocommerce_checkout_get_value', array( __CLASS__, 'completar_checkout' ), 99, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'guardar_en_pedido' ), 10, 3 );
		add_action( 'woocommerce_checkout_order_created', array( __CLASS__, 'vincular' ) );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'vincular' ) );
		add_action( 'woocommerce_before_pay_action', array( __CLASS__, 'antes_de_reintentar' ) );
		add_filter( 'woocommerce_order_item_needs_processing', array( __CLASS__, 'sin_despacho' ), 10, 2 );

		// Pedido.
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'pagado' ) );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'pagado' ) );
		add_action( 'woocommerce_order_status_on-hold', array( __CLASS__, 'en_espera' ) );
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'anulado' ) );
		add_action( 'woocommerce_order_status_refunded', array( __CLASS__, 'anulado' ) );
		add_filter( 'woocommerce_hidden_order_itemmeta', array( __CLASS__, 'ocultar_meta' ) );
		add_action( 'woocommerce_before_thankyou', array( __CLASS__, 'gracias' ) );
		add_action( 'nres_reserva_reagendada', array( __CLASS__, 'actualizar_pedido' ) );

		// El producto interno no tiene ficha pública.
		add_action( 'template_redirect', function () {
			$id = (int) NRES_Datos::ajuste( 'producto_id' );
			if ( $id && is_singular( 'product' ) && get_queried_object_id() === $id ) {
				wp_safe_redirect( home_url( '/' ) );
				exit;
			}
		} );
	}

	/* ---------- Producto interno ---------- */

	/** Producto virtual y oculto que sirve de base para cobrar. Se crea solo si falta. */
	public static function producto_id() {
		$id = (int) NRES_Datos::ajuste( 'producto_id' );
		if ( $id && 'publish' === get_post_status( $id ) && wc_get_product( $id ) ) {
			return $id;
		}
		$p = new WC_Product_Simple();
		$p->set_name( 'Reserva de hora' );
		$p->set_status( 'publish' );
		$p->set_catalog_visibility( 'hidden' );
		$p->set_virtual( true );
		$p->set_sold_individually( true );
		$p->set_reviews_allowed( false );
		$p->set_regular_price( '0' );
		$p->set_tax_status( 'none' );
		$p->set_description( 'Producto interno de Nodo Reservas. No borrar: se usa para cobrar las horas.' );
		$id = $p->save();
		NRES_Datos::guardar_ajustes( array( 'producto_id' => $id ) );
		return $id;
	}

	/* ---------- Carro ---------- */

	/** @return int[] clave de línea => ID de reserva */
	public static function reservas_en_carro() {
		$ids = array();
		if ( WC()->cart ) {
			foreach ( WC()->cart->get_cart() as $clave => $linea ) {
				if ( ! empty( $linea[ self::CLAVE ] ) ) {
					$ids[ $clave ] = (int) $linea[ self::CLAVE ];
				}
			}
		}
		return $ids;
	}

	public static function agregar_al_carro( $reserva_id ) {
		if ( NRES_Datos::ajuste( 'una_por_compra' ) ) {
			foreach ( array_keys( self::reservas_en_carro() ) as $clave ) {
				WC()->cart->remove_cart_item( $clave );
			}
		}
		return WC()->cart->add_to_cart( self::producto_id(), 1, 0, array(), array( self::CLAVE => (int) $reserva_id ) );
	}

	/** Nombre y precio salen siempre de la base de datos, nunca de lo que envíe el navegador. */
	public static function preparar_linea( $linea ) {
		if ( empty( $linea[ self::CLAVE ] ) && ! empty( $linea['amar_reserva'] ) ) {
			$linea[ self::CLAVE ] = (int) $linea['amar_reserva']; // Carro abierto durante el cambio de nombre del plugin.
		}
		if ( ! empty( $linea[ self::CLAVE ] ) ) {
			$r = NRES_Reservas::obtener( $linea[ self::CLAVE ] );
			$s = $r ? NRES_Datos::servicio( $r->servicio_id ) : null;
			if ( $r ) {
				$linea['data']->set_price( $r->precio );
				$linea['data']->set_regular_price( $r->precio );
				$linea['data']->set_name( $s ? $s->nombre : 'Reserva de hora' );
			}
		}
		return $linea;
	}

	public static function fijar_precios( $cart ) {
		foreach ( $cart->get_cart() as $linea ) {
			self::preparar_linea( $linea );
		}
	}

	public static function datos_visibles( $datos, $linea ) {
		if ( empty( $linea[ self::CLAVE ] ) ) {
			return $datos;
		}
		$r = NRES_Reservas::obtener( $linea[ self::CLAVE ] );
		if ( $r ) {
			foreach ( self::resumen( $r ) as $k => $v ) {
				$datos[] = array( 'key' => $k, 'value' => esc_html( $v ) );
			}
			if ( 'pendiente' === $r->estado && $r->expira > time() ) {
				$datos[] = array( 'key' => 'Guardada hasta las', 'value' => wp_date( 'H:i', (int) $r->expira ) );
			}
		}
		return $datos;
	}

	private static function resumen( $r ) {
		$p = NRES_Datos::profesional( $r->profesional_id );
		return array(
			'Fecha'       => NRES_Datos::fecha( $r->inicio ),
			'Hora'        => NRES_Datos::hora( $r->inicio ) . ' a ' . NRES_Datos::hora( $r->fin ),
			'Profesional' => $p ? $p->nombre : '',
			'A nombre de' => $r->nombre,
		);
	}

	public static function impedir_compra_directa( $ok, $producto_id ) {
		return (int) $producto_id === (int) NRES_Datos::ajuste( 'producto_id' ) ? false : $ok;
	}

	public static function al_quitar( $clave, $cart ) {
		$linea = $cart->get_cart_item( $clave );
		if ( ! empty( $linea[ self::CLAVE ] ) ) {
			NRES_Reservas::soltar( $linea[ self::CLAVE ] );
		}
	}

	/** Corre al ver el carro, al ver el checkout y otra vez al enviar el pedido. */
	public static function revisar_carro() {
		$interno = (int) NRES_Datos::ajuste( 'producto_id' );
		foreach ( WC()->cart->get_cart() as $clave => $linea ) {
			if ( empty( $linea[ self::CLAVE ] ) ) {
				if ( $interno && (int) $linea['product_id'] === $interno ) {
					WC()->cart->remove_cart_item( $clave ); // Línea sin reserva asociada: no se puede vender.
				}
				continue;
			}
			$r = NRES_Reservas::obtener( $linea[ self::CLAVE ] );
			if ( $r && 'pendiente' === $r->estado && $r->expira > time() ) {
				continue;
			}
			if ( $r && 'confirmada' !== $r->estado && NRES_Reservas::renovar( $r->id ) ) {
				continue;
			}
			WC()->cart->remove_cart_item( $clave );
			if ( ! $r || 'confirmada' !== $r->estado ) {
				wc_add_notice( 'La hora que habías elegido ya no está disponible. Vuelve a la agenda y elige otra; no se hizo ningún cobro.', 'error' );
			}
		}
	}

	/* ---------- Checkout ---------- */

	private static function pedido_de( $order_id ) {
		return $order_id instanceof WC_Order ? $order_id : wc_get_order( $order_id );
	}

	/** @return int[] ID de línea => ID de reserva */
	public static function reservas_del_pedido( $order ) {
		$ids = array();
		if ( $order ) {
			foreach ( $order->get_items() as $item_id => $item ) {
				$id = (int) $item->get_meta( self::META );
				if ( $id ) {
					$ids[ $item_id ] = $id;
				}
			}
		}
		return $ids;
	}

	/** Quita "pago contra entrega" y demás medios sin cobro inmediato cuando hay una hora de por medio. */
	public static function filtrar_pagos( $gateways ) {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return $gateways;
		}
		$hay_hora = (bool) self::reservas_en_carro();
		if ( ! $hay_hora && get_query_var( 'order-pay' ) ) {
			$hay_hora = (bool) self::reservas_del_pedido( wc_get_order( absint( get_query_var( 'order-pay' ) ) ) );
		}
		return $hay_hora ? array_diff_key( $gateways, array_flip( (array) NRES_Datos::ajuste( 'pagos_bloqueados' ) ) ) : $gateways;
	}

	/** Medios con que se puede pagar una hora. @return WC_Payment_Gateway[] */
	public static function pagos() {
		return array_diff_key( WC()->payment_gateways()->get_available_payment_gateways(), array_flip( (array) NRES_Datos::ajuste( 'pagos_bloqueados' ) ) );
	}

	/** En el checkout aparecen los datos que la persona ya escribió en la agenda. */
	public static function completar_checkout( $valor, $campo ) {
		if ( null !== $valor && '' !== $valor ) {
			return $valor;
		}
		$ids = 0 === strpos( (string) $campo, 'billing_' ) ? self::reservas_en_carro() : array();
		$r   = $ids ? NRES_Reservas::obtener( end( $ids ) ) : null;
		if ( ! $r ) {
			return $valor;
		}
		$partes = preg_split( '/\s+/', $r->nombre, 2 );
		$datos  = array(
			'billing_first_name' => $partes[0],
			'billing_last_name'  => $partes[1] ?? '',
			'billing_email'      => $r->email,
			'billing_phone'      => $r->telefono,
		);
		return ! empty( $datos[ $campo ] ) ? $datos[ $campo ] : $valor;
	}

	/**
	 * Listas que otros plugins agregan al checkout (por ejemplo, boleta o factura): se usa la opción que
	 * el checkout trae marcada, para que el pedido quede igual que si la persona hubiera pasado por ahí.
	 */
	private static function listas_por_defecto( array $datos ) {
		foreach ( WC()->checkout()->get_checkout_fields() as $grupo => $campos ) {
			if ( ! in_array( $grupo, array( 'billing', 'order' ), true ) ) {
				continue;
			}
			foreach ( (array) $campos as $clave => $c ) {
				if ( isset( $datos[ $clave ] ) || ! in_array( $c['type'] ?? '', array( 'select', 'radio' ), true ) || empty( $c['options'] ) ) {
					continue;
				}
				$opciones = array_map( 'strval', array_keys( $c['options'] ) );
				$valor    = (string) ( $c['default'] ?? '' );
				if ( '' === $valor && 'select' === $c['type'] ) {
					$valor = $opciones[0]; // Lo que el navegador deja marcado.
				}
				if ( '' !== $valor && in_array( $valor, $opciones, true ) ) {
					$datos[ $clave ] = $valor;
				}
			}
		}
		return $datos;
	}

	private static function solo_horas() {
		$horas = count( self::reservas_en_carro() );
		return $horas && count( WC()->cart->get_cart() ) === $horas;
	}

	/**
	 * Crea el pedido con los datos de la agenda y lo envía al medio de pago, sin mostrar el checkout.
	 * Usa el mismo creador de pedidos de WooCommerce, así corren impuestos, correos y demás plugins.
	 *
	 * @return string|WP_Error Dirección a la que debe ir el cliente.
	 */
	public static function pagar_directo( array $cliente, $medio ) {
		if ( ! self::solo_horas() ) {
			return wc_get_checkout_url(); // Lleva también productos: hay que pedir los datos de despacho.
		}
		wc_maybe_define_constant( 'WOOCOMMERCE_CHECKOUT', true );
		WC()->cart->calculate_totals();

		$partes = preg_split( '/\s+/', $cliente['nombre'], 2 );
		$datos  = array(
			'payment_method'     => $medio,
			'billing_first_name' => $partes[0],
			'billing_last_name'  => $partes[1] ?? '',
			'billing_email'      => $cliente['email'],
			'billing_phone'      => $cliente['telefono'],
			'billing_country'    => WC()->countries->get_base_country(),
			'order_comments'     => '',
			'ship_to_different_address' => false,
			'terms'              => 1,
		);
		$datos = self::listas_por_defecto( $datos );
		foreach ( $datos as $k => $v ) {
			$_POST[ $k ] = is_bool( $v ) ? (int) $v : wp_slash( (string) $v ); // Muchos plugins leen el formulario en vez de $datos.
		}
		$id    = WC()->checkout()->create_order( $datos );
		$order = is_wp_error( $id ) ? null : wc_get_order( $id );
		if ( ! $order ) {
			return is_wp_error( $id ) ? $id : new WP_Error( 'pedido', 'No se pudo crear el pedido. Inténtalo de nuevo.' );
		}
		do_action( 'woocommerce_checkout_order_processed', $order->get_id(), $datos, $order );

		if ( ! $order->needs_payment() ) {
			$order->payment_complete();
			wc_empty_cart();
			return $order->get_checkout_order_received_url();
		}

		WC()->session->set( 'order_awaiting_payment', $order->get_id() );
		WC()->session->save_data();

		// Página de pago de WooCommerce: ya no pide datos personales, solo el medio. Sirve de respaldo
		// para medios que muestran su propio formulario (tarjeta en el sitio) o si el banco no responde.
		$respaldo = $order->get_checkout_payment_url();
		$gateway  = self::pagos()[ $medio ] ?? null;
		if ( ! $gateway || $gateway->has_fields ) {
			return $respaldo;
		}
		try {
			$r = $gateway->process_payment( $order->get_id() );
			$r = is_array( $r ) ? apply_filters( 'woocommerce_payment_successful_result', $r, $order->get_id() ) : array();
		} catch ( Throwable $ex ) {
			wc_get_logger()->error( $ex->getMessage(), array( 'source' => 'nodo-reservas' ) );
			$r = array();
		}
		$url = 'success' === ( $r['result'] ?? '' ) ? (string) ( $r['redirect'] ?? '' ) : '';
		return preg_match( '#^(https?:)?/#i', $url ) ? $url : $respaldo;
	}

	/** Si la compra es solo de horas, no se piden datos de despacho. */
	public static function simplificar_checkout( $campos ) {
		if ( ! NRES_Datos::ajuste( 'checkout_simple' ) || ! WC()->cart ) {
			return $campos;
		}
		if ( ! self::solo_horas() ) {
			return $campos;
		}
		foreach ( array( 'company', 'address_1', 'address_2', 'address_3', 'city', 'state', 'postcode' ) as $c ) {
			unset( $campos['billing'][ 'billing_' . $c ] );
		}
		unset( $campos['order']['order_comments'] );
		return $campos;
	}

	public static function guardar_en_pedido( $item, $clave, $linea ) {
		if ( empty( $linea[ self::CLAVE ] ) ) {
			return;
		}
		$r = NRES_Reservas::obtener( $linea[ self::CLAVE ] );
		if ( $r ) {
			$item->add_meta_data( self::META, $r->id, true );
			foreach ( self::resumen( $r ) as $k => $v ) {
				$item->add_meta_data( $k, $v, true );
			}
		}
	}

	/** Pedido creado: se asocia la reserva y se reinicia el plazo, para dar tiempo a completar Webpay. */
	public static function vincular( $order ) {
		foreach ( self::reservas_del_pedido( $order ) as $id ) {
			NRES_Reservas::actualizar( $id, array( 'order_id' => $order->get_id() ) );
			NRES_Reservas::renovar( $id );
		}
	}

	/** Reintento de pago de un pedido existente: la hora tiene que seguir libre. */
	public static function antes_de_reintentar( $order ) {
		foreach ( self::reservas_del_pedido( $order ) as $id ) {
			$r = NRES_Reservas::obtener( $id );
			if ( ! $r || 'confirmada' === $r->estado || ! NRES_Reservas::renovar( $id ) ) {
				wc_add_notice( 'La hora de este pedido ya no está disponible. Elige una nueva en la agenda.', 'error' );
			}
		}
	}

	/** Un pedido que solo lleva horas pasa directo a "Completado" al pagarse. */
	public static function sin_despacho( $necesita, $producto ) {
		return $producto && (int) $producto->get_id() === (int) NRES_Datos::ajuste( 'producto_id' ) ? false : $necesita;
	}

	/* ---------- Pedido ---------- */

	public static function pagado( $order_id ) {
		$order = self::pedido_de( $order_id );
		foreach ( self::reservas_del_pedido( $order ) as $id ) {
			$res = NRES_Reservas::confirmar_pago( $id, $order->get_id() );
			if ( 'confirmada' === $res ) {
				$order->add_order_note( 'Hora confirmada en la agenda (reserva ' . $id . ').' );
			} elseif ( 'igual' !== $res ) {
				$order->add_order_note( 'ATENCIÓN: pago aprobado, pero la hora ya no estaba disponible (reserva ' . $id . '). Reagendar desde Reservas o devolver el dinero.' );
			}
		}
	}

	/** Solo ocurre si se permite transferencia: la hora se guarda 48 h esperando el depósito. */
	public static function en_espera( $order_id ) {
		foreach ( self::reservas_del_pedido( self::pedido_de( $order_id ) ) as $id ) {
			$r = NRES_Reservas::obtener( $id );
			if ( $r && (int) $r->order_id === (int) $order_id ) {
				NRES_Reservas::renovar( $id, (int) apply_filters( 'nres_minutos_en_espera', 48 * 60 ) );
			}
		}
	}

	public static function anulado( $order_id ) {
		foreach ( self::reservas_del_pedido( self::pedido_de( $order_id ) ) as $id ) {
			$r = NRES_Reservas::obtener( $id );
			// Si el cliente reintentó con otro pedido, el antiguo ya no manda sobre la hora.
			if ( $r && (int) $r->order_id === (int) $order_id ) {
				NRES_Reservas::cancelar( $id );
			}
		}
	}

	public static function ocultar_meta( $claves ) {
		$claves[] = self::META;
		return $claves;
	}

	public static function actualizar_pedido( $r ) {
		$order = $r->order_id ? wc_get_order( $r->order_id ) : null;
		foreach ( self::reservas_del_pedido( $order ) as $item_id => $id ) {
			if ( $id === (int) $r->id ) {
				$item = $order->get_item( $item_id );
				foreach ( self::resumen( $r ) as $k => $v ) {
					$item->update_meta_data( $k, $v );
				}
				$item->save();
				$order->add_order_note( 'Hora reagendada: ' . NRES_Datos::fecha( $r->inicio ) . ', ' . NRES_Datos::hora( $r->inicio ) . '.' );
			}
		}
	}

	public static function gracias( $order_id ) {
		foreach ( self::reservas_del_pedido( wc_get_order( $order_id ) ) as $id ) {
			$r = NRES_Reservas::obtener( $id );
			if ( ! $r ) {
				continue;
			}
			$cuando = NRES_Datos::fecha( $r->inicio ) . ' a las ' . NRES_Datos::hora( $r->inicio );
			if ( 'confirmada' === $r->estado ) {
				wc_print_notice( 'Tu hora quedó confirmada para el ' . esc_html( $cuando ) . '. Te enviamos los datos a ' . esc_html( $r->email ) . '.', 'success' );
			} elseif ( 'conflicto' === $r->estado ) {
				wc_print_notice( 'Recibimos tu pago, pero la hora del ' . esc_html( $cuando ) . ' ya no estaba disponible. Te contactaremos para reagendarla o devolverte el dinero.', 'notice' );
			} elseif ( 'pendiente' === $r->estado ) {
				wc_print_notice( 'Tu hora del ' . esc_html( $cuando ) . ' se confirmará cuando se apruebe el pago.', 'notice' );
			}
		}
	}
}
