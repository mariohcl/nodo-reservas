# Nodo Reservas

Plugin de WordPress para agendar horas con varios profesionales y servicios. La hora se paga en el checkout de WooCommerce y solo queda confirmada cuando el pago se aprueba.

Versión actual: **2.3.0** · Requiere WordPress 6.0+, PHP 7.4+ y WooCommerce.

## Qué hace

- Profesionales y servicios ilimitados, con precio, duración y pausa por servicio.
- Horario fijo por profesional, semanas puntuales distintas, vacaciones y días cerrados.
- Reserva en pasos: servicio, profesional (si hay más de uno), día y hora, datos y pago.
- Pago directo: del formulario de la agenda al medio de pago, sin pasar por el checkout ni pedir los datos dos veces. Se puede desactivar en **Reservas › Ajustes**.
- Servicios en tarjetas con ícono (30 para elegir, o automático según el nombre). El precio se muestra solo en el último paso.
- Con 5 servicios o más, la lista pasa a una vista compacta con filtro por categoría.
- Aviso "Tienes una hora sin pagar" si la persona vuelve sin haber pagado: puede retomar el pago sin escribir sus datos otra vez, o elegir otra hora.
- La hora queda retenida mientras se paga y se libera sola si no se completa.
- Oculta los medios sin cobro inmediato (contra entrega, transferencia) solo cuando hay una hora en el carro.
- Correos editables para el cliente, el profesional y el administrador, con recordatorio.
- Agenda en el panel: agendar a mano, reagendar y cancelar.
- Importa servicios, profesionales, horarios y horas futuras desde Amelia.

## Instalación

1. Subir el zip del plugin en **Plugins › Añadir nuevo › Subir plugin** y activarlo. La carpeta debe llamarse `nodo-reservas`.
2. En **Ajustes › Generales**, elegir la ciudad como zona horaria (por ejemplo, Santiago).
3. En **Reservas**, crear los servicios, los profesionales y sus horarios.
4. Pegar el shortcode en la página.

Si el sitio tenía la versión anterior (`ama-reservas`), al activar este plugin se copian sus datos y el antiguo se desactiva. Las tablas antiguas quedan como respaldo.

## Shortcode

| Uso | Resultado |
|---|---|
| `[nodo_reservas]` | Agenda completa |
| `[nodo_reservas servicio="3"]` | Directo al calendario de un servicio |
| `[nodo_reservas profesional="2"]` | Solo un profesional |
| `[nodo_reservas marco="si"]` | Con tarjeta propia |
| `/pagina/?servicio=3` | Agenda completa con ese servicio ya elegido |

## Pago directo

Al pulsar **Pagar** se crea el pedido con el creador de WooCommerce y se envía al medio de pago. Excepciones:

- Si el carro también lleva productos, se usa el checkout normal para pedir el despacho.
- Si el medio muestra su propio formulario o el banco no responde, se usa la página de pago del pedido, que no vuelve a pedir datos personales.
- En este modo no se aplican cupones ni se piden campos extra del checkout. Las listas que agreguen otros plugins (por ejemplo, boleta o factura) se guardan con su opción por defecto.

## Apariencia

La agenda se dibuja en un shadow DOM: el tema no puede alterarla. Toma la tipografía y el color primario de Flatsome, y se ajusta con variables CSS:

```css
.nres {
  --nres-color: #7b4a99;
  --nres-tinta: #3e2a4a;
  --nres-suave: #6f6177;
  --nres-linea: #e2d8e6;
}
```

## Estructura

| Archivo | Contenido |
|---|---|
| `nodo-reservas.php` | Arranque, activación y compatibilidad con WooCommerce |
| `includes/class-nres-datos.php` | Tablas, ajustes, consultas y migración |
| `includes/class-nres-iconos.php` | Íconos de los servicios |
| `includes/class-nres-agenda.php` | Cálculo de horas disponibles |
| `includes/class-nres-reservas.php` | Estados de la reserva y bloqueo contra doble toma |
| `includes/class-nres-woo.php` | Carro, checkout y pedidos |
| `includes/class-nres-correos.php` | Correos y recordatorios |
| `includes/class-nres-front.php` | Shortcode y AJAX público |
| `includes/class-nres-admin.php` | Pantallas del panel |
| `includes/class-nres-importar.php` | Importación desde Amelia |
| `assets/` | JS y CSS del sitio y del panel |

Tablas propias: `wp_nres_*`. Al desactivar o borrar el plugin, los datos se conservan.

## Estados de una reserva

| Estado | Significado |
|---|---|
| `pendiente` | Retenida mientras se paga |
| `confirmada` | Pagada o creada desde el panel |
| `expirada` | No se pagó a tiempo |
| `cancelada` | Anulada o reembolsada |
| `conflicto` | El pago llegó tarde y la hora ya estaba tomada: reagendar o devolver |

## Filtros

- `nres_max_retenidas_por_ip`: horas sin pagar permitidas por visitante (4).
- `nres_minutos_en_espera`: minutos que se guarda la hora con pago por transferencia (48 h).

## Créditos

Íconos de [Lucide](https://lucide.dev), licencia ISC.
