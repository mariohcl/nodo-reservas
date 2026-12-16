/* Nodo Reservas — agenda pública.
   Se dibuja dentro de un shadow DOM: los estilos del tema no entran y los de la agenda no salen. */
(function () {
	'use strict';

	var MESES = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
	// Desde esta cantidad de servicios: tarjetas bajas en dos columnas y filtro por categoría, para no alargar la página.
	var MUCHOS = 5;
	var DIAS = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];

	// Crea un elemento. Los textos siempre van como nodos de texto, nunca como HTML.
	function h(tag, attrs) {
		var el = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (k) {
			var v = attrs[k];
			if (v === false || v === null || v === undefined) return;
			if (k === 'on') Object.keys(v).forEach(function (e) { el.addEventListener(e, v[e]); });
			else el.setAttribute(k, v === true ? '' : v);
		});
		[].slice.call(arguments, 2).forEach(function poner(hijo) {
			if (hijo === null || hijo === undefined || hijo === false) return;
			if (Array.isArray(hijo)) hijo.forEach(poner);
			else el.appendChild(hijo.nodeType ? hijo : document.createTextNode(hijo));
		});
		return el;
	}

	function fecha(ymd) { var p = ymd.split('-'); return new Date(+p[0], p[1] - 1, +p[2], 12); }
	function dos(n) { return (n < 10 ? '0' : '') + n; }
	function fechaLarga(ymd) { var d = fecha(ymd); return DIAS[d.getDay()] + ' ' + d.getDate() + ' de ' + MESES[d.getMonth()]; }
	function sumarMes(mes, n) { var p = mes.split('-'), d = new Date(+p[0], p[1] - 1 + n, 1, 12); return d.getFullYear() + '-' + dos(d.getMonth() + 1); }
	function horaFin(hora, min) { var p = hora.split(':'), t = +p[0] * 60 + +p[1] + min; return dos(Math.floor(t / 60) % 24) + ':' + dos(t % 60); }
	function duracion(min) {
		if (min < 60) return min + ' min';
		return Math.floor(min / 60) + ' h' + (min % 60 ? ' ' + (min % 60) + ' min' : '');
	}

	function Agenda(raiz) {
		var cfg = JSON.parse(raiz.querySelector('.nres-config').textContent);
		var titulos = raiz.appendChild(document.createElement('h3')); // Tipografía de títulos del tema.
		raiz.style.setProperty('--nres-titulos', getComputedStyle(titulos).fontFamily);
		raiz.style.setProperty('--nres-fuente', getComputedStyle(raiz).fontFamily);
		raiz.style.minHeight = '0';
		var sombra = raiz.attachShadow({ mode: 'open' });
		var app = h('div', { class: 'nres-app' });
		sombra.appendChild(h('style', {}, cfg.css));
		sombra.appendChild(app);
		var e = { paso: 'servicio', servicio: null, profesional: null, mes: cfg.hoy.slice(0, 7), dias: null, dia: '', hora: '', error: '', campos: {}, datos: cfg.cliente || {}, enviando: false };
		var pedido = 0; // Descarta respuestas de un mes que ya no se está mirando.
		var saltos = 0;

		var servicioFijo = cfg.fijo && cfg.servicios.length === 1;
		var param = new URLSearchParams(location.search);
		var inicial = servicioFijo ? cfg.servicios[0] : cfg.servicios.filter(function (s) { return String(s.id) === param.get('servicio'); })[0];
		if (inicial) elegirServicio(inicial, true); else pintar();
		revisarEnCurso();

		/* ----- Acciones ----- */

		function elegirServicio(s, sinFoco) {
			e.servicio = s; e.dia = e.hora = ''; e.error = '';
			if (s.profesionales.length === 1) return elegirProfesional(s.profesionales[0], sinFoco);
			e.profesional = null; e.paso = 'profesional';
			pintar(!sinFoco);
		}

		function elegirProfesional(id, sinFoco) {
			e.profesional = id; e.dia = e.hora = ''; e.error = ''; e.paso = 'fecha';
			e.mes = cfg.hoy.slice(0, 7); saltos = 0;
			e.entrando = Date.now(); // Muestra el preloader hasta tener las horas.
			cargarMes(!sinFoco);
		}

		function cargarMes(foco) {
			var yo = ++pedido;
			e.dias = null;
			pintar(foco);
			fetch(cfg.urlHoras + (cfg.urlHoras.indexOf('?') < 0 ? '?' : '&') + new URLSearchParams({ servicio: e.servicio.id, profesional: e.profesional || 0, mes: e.mes }), { credentials: 'same-origin', cache: 'no-store' })
				.then(function (r) { return r.json(); })
				.then(function (r) {
					// Se deja ver un instante: si el servidor responde muy rápido sería un parpadeo.
					var falta = e.entrando ? 450 - (Date.now() - e.entrando) : 0;
					return falta > 0 ? new Promise(function (ok) { setTimeout(function () { ok(r); }, falta); }) : r;
				})
				.then(function (r) {
					if (yo !== pedido) return;
					if (!r.success) throw new Error(r.data && r.data.mensaje);
					e.dias = r.data.dias;
					var dias = Object.keys(e.dias);
					// Al entrar, avanza solo hasta el primer mes con horas.
					if (!dias.length && saltos >= 0 && saltos < 3 && sumarMes(e.mes, 1) <= cfg.ultimo.slice(0, 7)) {
						saltos++; e.mes = sumarMes(e.mes, 1);
						return cargarMes();
					}
					saltos = -1; e.entrando = 0;
					if (!e.dias[e.dia]) { e.dia = dias[0] || ''; e.hora = ''; }
					pintar();
				})
				.catch(function (err) {
					if (yo !== pedido) return;
					e.dias = {}; e.entrando = 0; e.error = (err && err.message && !/JSON|fetch|network/i.test(err.message)) ? err.message : 'No pudimos cargar las horas. Revisa tu conexión e inténtalo de nuevo.';
					pintar();
				});
		}

		function moverMes(n) { saltos = -1; e.error = ''; e.mes = sumarMes(e.mes, n); e.dia = e.hora = ''; cargarMes(); }

		function enviar(ev) {
			ev.preventDefault();
			if (e.enviando) return;
			var f = ev.target;
			['nombre', 'email', 'telefono', 'comentario'].forEach(function (k) { if (f.elements[k]) e.datos[k] = f.elements[k].value; });
			var cuerpo = new URLSearchParams({ servicio: e.servicio.id, profesional: e.profesional || 0, dia: e.dia, hora: e.hora, nombre: e.datos.nombre, email: e.datos.email, telefono: e.datos.telefono, comentario: e.datos.comentario || '', pago: e.datos.pago || '', acepta: e.datos.acepta ? '1' : '', sitio_web: f.elements.sitio_web.value });
			e.enviando = true; e.error = ''; e.campos = {};
			pintar();
			fetch(cfg.urlReservar, { method: 'POST', body: cuerpo, credentials: 'same-origin' })
				.then(function (r) { return r.json(); })
				.then(function (r) {
					if (r.success) { location.href = r.data.ir; return; }
					e.enviando = false;
					e.error = r.data.mensaje; e.campos = r.data.campos || {};
					if (r.data.codigo === 'tomada') { e.paso = 'fecha'; e.hora = ''; return cargarMes(true); }
					pintar();
					var malo = app.querySelector('[aria-invalid]');
					if (malo) malo.focus();
				})
				.catch(function () {
					e.enviando = false;
					e.error = 'No pudimos tomar la hora. Revisa tu conexión e inténtalo de nuevo.';
					pintar();
				});
		}

		// Al volver con "atrás" desde el checkout, el botón no debe quedar bloqueado.
		window.addEventListener('pageshow', function (ev) {
			if (!ev.persisted) return;
			if (e.enviando) { e.enviando = false; pintar(); }
			revisarEnCurso();
		});

		function retomar() {
			if (e.enviando) return;
			e.enviando = true; pintar();
			fetch(cfg.urlRetomar, { method: 'POST', credentials: 'same-origin' })
				.then(function (r) { return r.json(); })
				.then(function (r) {
					if (r.success) { location.href = r.data.ir; return; }
					e.enviando = false; e.enCurso = null; e.error = r.data.mensaje;
					if (e.paso === 'fecha') cargarMes(true); else pintar(true);
				})
				.catch(function () { location.href = cfg.urlCarro; });
		}

		// ¿Dejó una hora sin pagar? Se pregunta al servidor porque la página puede venir de una caché.
		function revisarEnCurso() {
			if (!cfg.urlEnCurso || !/(^|; )woocommerce_items_in_cart=[^0;]/.test(document.cookie)) return;
			fetch(cfg.urlEnCurso, { credentials: 'same-origin', cache: 'no-store' })
				.then(function (r) { return r.json(); })
				.then(function (r) { if (r.success && r.data && !e.enviando) { e.enCurso = r.data; pintar(); } })
				.catch(function () {}); // Sin aviso la agenda funciona igual.
		}

		/* ----- Vistas ----- */

		function pasos() {
			var lista = [];
			if (!servicioFijo) lista.push(['servicio', 'Servicio']);
			if ((e.servicio ? [e.servicio] : cfg.servicios).some(function (s) { return s.profesionales.length > 1; })) lista.push(['profesional', 'Profesional']);
			lista.push(['fecha', 'Fecha y hora'], ['datos', 'Tus datos']);
			return lista;
		}

		function irA(paso) { e.paso = paso; e.error = ''; pintar(true); }

		function cabecera(titulo) {
			var l = pasos(), actual = l.map(function (p) { return p[0]; }).indexOf(e.paso);
			return h('header', { class: 'nres-cab' },
				h('div', { class: 'nres-cab-fila' },
					actual > 0 && h('button', { type: 'button', class: 'nres-volver', 'aria-label': 'Volver a ' + l[actual - 1][1], disabled: e.enviando, on: { click: function () { irA(l[actual - 1][0]); } } }, '‹'),
					h('h3', { class: 'nres-titulo', tabindex: '-1' }, titulo)),
				h('div', { class: 'nres-avance', role: 'img', 'aria-label': 'Paso ' + (actual + 1) + ' de ' + l.length }, l.map(function (p, i) { return h('span', { class: i <= actual ? 'listo' : '' }); })));
		}

		function icono(trazos) {
			var svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
			Object.entries({ viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', 'stroke-width': '1.75', 'stroke-linecap': 'round', 'stroke-linejoin': 'round', 'aria-hidden': 'true' }).forEach(function (a) { svg.setAttribute(a[0], a[1]); });
			svg.innerHTML = trazos; // Trazos fijos del plugin.
			return h('span', { class: 'nres-icono' }, svg);
		}

		function vistaCompacta() {
			var cats = cfg.servicios.reduce(function (l, s) { if (s.categoria && l.indexOf(s.categoria) < 0) l.push(s.categoria); return l; }, []);
			var lista = cfg.servicios.filter(function (s) { return !e.categoria || s.categoria === e.categoria; });
			return [cabecera('¿Qué servicio necesitas?'),
				cats.length > 1 && h('div', { class: 'nres-filtros', role: 'group', 'aria-label': 'Filtrar por categoría' }, [''].concat(cats).map(function (c) {
					return h('button', { type: 'button', class: 'nres-filtro', 'aria-pressed': (e.categoria || '') === c ? 'true' : 'false', 'data-k': 'c' + c, on: { click: function () { e.categoria = c; pintar(); } } }, c || 'Todos');
				})),
				h('div', { class: 'nres-compactas' }, lista.map(function (s) {
					return h('button', { type: 'button', class: 'nres-compacta', 'aria-pressed': e.servicio === s ? 'true' : 'false', on: { click: function () { elegirServicio(s); } } },
						icono(s.icono),
						h('span', { class: 'nres-op-cuerpo' }, h('span', { class: 'nres-op-nombre' }, s.nombre), h('span', { class: 'nres-op-desc' }, duracion(s.duracion))),
						h('span', { class: 'nres-ir', 'aria-hidden': 'true' }, '›'));
				}))];
		}

		function vistaServicio() {
			if (cfg.servicios.length >= MUCHOS) return vistaCompacta();
			var grupos = {}, orden = [];
			cfg.servicios.forEach(function (s) {
				if (!grupos[s.categoria]) { grupos[s.categoria] = []; orden.push(s.categoria); }
				grupos[s.categoria].push(s);
			});
			return [cabecera('¿Qué servicio necesitas?'), orden.map(function (c) {
				return [c && orden.length > 1 && h('h4', { class: 'nres-grupo' }, c), h('div', { class: 'nres-tarjetas' }, grupos[c].map(function (s) {
					return h('button', { type: 'button', class: 'nres-tarjeta', 'aria-pressed': e.servicio === s ? 'true' : 'false', on: { click: function () { elegirServicio(s); } } },
						icono(s.icono),
						h('span', { class: 'nres-op-cuerpo' },
							h('span', { class: 'nres-op-nombre' }, s.nombre),
							s.descripcion && h('span', { class: 'nres-op-desc' }, s.descripcion),
							h('span', { class: 'nres-op-pie' }, h('span', {}, duracion(s.duracion)), h('span', { class: 'nres-op-ver' }, 'Ver horas ›'))));
				}))];
			})];
		}

		// Hora sin pagar: ir a terminarla o elegir otra, que la reemplaza.
		function vistaEnCurso() {
			var r = e.enCurso;
			return [h('div', { class: 'nres-curso' },
				icono('<circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/>'),
				h('h3', { class: 'nres-titulo', tabindex: '-1' }, 'Tienes una hora sin pagar'),
				h('p', { class: 'nres-curso-hora' }, h('strong', {}, r.servicio + (r.profesional ? ' con ' + r.profesional : '')), fechaLarga(r.dia) + ', ' + r.hora),
				h('p', { class: 'nres-suave' }, r.hasta ? 'Te la guardamos hasta las ' + r.hasta + '. Para confirmarla solo falta el pago.' : 'Se acabó el tiempo en que te la guardábamos, pero sigue libre. Para confirmarla solo falta el pago.'),
				h('button', { type: 'button', class: 'nres-boton', disabled: e.enviando, on: { click: retomar } }, e.enviando ? 'Un momento…' : 'Ir a pagar'),
				h('button', { type: 'button', class: 'nres-enlace', on: { click: function () { e.enCurso = null; if (e.paso === 'fecha') cargarMes(true); else pintar(true); } } }, 'Elegir otra hora'),
				h('p', { class: 'nres-suave nres-chica' }, 'Si eliges otra, reemplazará a esta. ', h('a', { href: cfg.urlCarro }, 'Ver carrito')))];
		}

		function retrato(p) {
			if (p.foto) return h('img', { class: 'nres-foto', src: p.foto, alt: '', width: 48, height: 48, loading: 'lazy' });
			return h('span', { class: 'nres-foto', 'aria-hidden': 'true' }, p.nombre.trim().split(/\s+/).slice(0, 2).map(function (x) { return x.charAt(0).toUpperCase(); }).join(''));
		}

		function vistaProfesional() {
			function opcion(id, retratoEl, nombre, detalle) {
				return h('button', { type: 'button', class: 'nres-opcion', 'aria-pressed': e.profesional === id ? 'true' : 'false', on: { click: function () { elegirProfesional(id); } } },
					retratoEl, h('span', { class: 'nres-op-cuerpo' }, h('span', { class: 'nres-op-nombre' }, nombre), detalle && h('span', { class: 'nres-op-desc' }, detalle)));
			}
			return [cabecera('¿Con quién quieres atenderte?'), h('div', { class: 'nres-lista' },
				opcion(0, h('span', { class: 'nres-foto', 'aria-hidden': 'true' }, '✓'), 'Cualquiera disponible', 'Verás más horas para elegir'),
				e.servicio.profesionales.map(function (id) {
					var p = cfg.profesionales[id];
					return opcion(id, retrato(p), p.nombre, p.especialidad);
				}))];
		}

		function calendario() {
			var p = e.mes.split('-'), primero = new Date(+p[0], p[1] - 1, 1, 12), total = new Date(+p[0], +p[1], 0).getDate();
			var celdas = [], vacios = (primero.getDay() + 6) % 7;
			for (var i = 0; i < vacios; i++) celdas.push(h('span', {}));
			for (var d = 1; d <= total; d++) {
				(function (ymd, n) {
					var hay = e.dias && e.dias[ymd];
					celdas.push(h('button', { type: 'button', class: 'nres-dia' + (ymd === cfg.hoy ? ' hoy' : ''), disabled: !hay, 'aria-pressed': ymd === e.dia ? 'true' : 'false', 'aria-label': fechaLarga(ymd) + (hay ? '' : ', sin horas'), 'data-k': ymd, on: { click: function () { e.dia = ymd; e.hora = ''; e.error = ''; pintar(); } } }, String(n)));
				})(e.mes + '-' + dos(d), d);
			}
			return h('div', { class: 'nres-cal' + (e.dias ? '' : ' cargando'), 'aria-busy': e.dias ? 'false' : 'true' },
				h('div', { class: 'nres-cal-top' },
					h('button', { type: 'button', class: 'nres-flecha', 'aria-label': 'Mes anterior', 'data-k': 'ant', disabled: e.mes <= cfg.hoy.slice(0, 7), on: { click: function () { moverMes(-1); } } }, '‹'),
					h('strong', { 'aria-live': 'polite' }, MESES[p[1] - 1].charAt(0).toUpperCase() + MESES[p[1] - 1].slice(1) + ' ' + p[0]),
					h('button', { type: 'button', class: 'nres-flecha', 'aria-label': 'Mes siguiente', 'data-k': 'sig', disabled: e.mes >= cfg.ultimo.slice(0, 7), on: { click: function () { moverMes(1); } } }, '›')),
				h('div', { class: 'nres-sem', 'aria-hidden': 'true' }, ['lun', 'mar', 'mié', 'jue', 'vie', 'sáb', 'dom'].map(function (x) { return h('span', {}, x); })),
				h('div', { class: 'nres-dias' }, celdas));
		}

		function horas() {
			if (!e.dias) return h('p', { class: 'nres-suave' }, 'Buscando horas…');
			if (!e.dia) return h('p', { class: 'nres-suave' }, 'No quedan horas este mes. Prueba con el siguiente' + (e.profesional && e.servicio.profesionales.length > 1 ? ' o con otro profesional.' : '.'));
			return [h('p', { class: 'nres-horas-dia' }, fechaLarga(e.dia)), h('div', { class: 'nres-horas' }, e.dias[e.dia].map(function (x) {
				return h('button', { type: 'button', class: 'nres-hora', 'aria-pressed': x === e.hora ? 'true' : 'false', 'data-k': 'h' + x, on: { click: function () { e.hora = x; e.error = ''; pintar(); } } }, x + ' - ' + horaFin(x, e.servicio.duracion));
			}))];
		}

		function pie(boton) {
			var p = e.profesional ? cfg.profesionales[e.profesional].nombre : '';
			return h('footer', { class: 'nres-pie' },
				h('div', { class: 'nres-res', 'aria-live': 'polite' },
					h('strong', {}, e.servicio.nombre + (p ? ' con ' + p : '')),
					h('span', {}, e.hora ? fechaLarga(e.dia) + ', ' + e.hora : duracion(e.servicio.duracion))),
				boton);
		}

		// Último paso: qué se reserva, cuánto vale y, debajo, el botón.
		function cierre(boton) {
			var p = e.profesional ? cfg.profesionales[e.profesional].nombre : '';
			return h('footer', { class: 'nres-cierre' },
				h('p', {}, h('strong', {}, e.servicio.nombre + (p ? ' con ' + p : '')), h('span', {}, fechaLarga(e.dia) + ', ' + e.hora)),
				h('p', { class: 'nres-valor' }, 'Valor de la reserva: ', h('strong', {}, e.servicio.precio)),
				boton);
		}

		function preloader() {
			return h('div', { class: 'nres-espera', role: 'status' }, h('span', { class: 'nres-giro', 'aria-hidden': 'true' }), h('p', {}, 'Buscando horas disponibles…'));
		}

		function vistaFecha() {
			if (e.entrando) return [cabecera('Fecha y hora'), preloader()];
			return [cabecera('Fecha y hora'), cfg.servicios.length >= MUCHOS && e.servicio.descripcion && h('p', { class: 'nres-sobre' }, h('strong', {}, e.servicio.nombre + '. '), e.servicio.descripcion), h('div', { class: 'nres-fecha' }, calendario(), h('div', { class: 'nres-col-horas' }, horas())),
				pie(h('button', { type: 'button', class: 'nres-boton', 'data-k': 'seguir', disabled: !e.hora, on: { click: function () { irA('datos'); } } }, 'Continuar'))];
		}

		function campo(nombre, etiqueta, tipo, extra) {
			var id = 'nres-' + nombre, mal = e.campos[nombre];
			var attrs = { id: id, name: nombre, 'aria-invalid': mal ? 'true' : null, 'aria-describedby': mal ? id + '-e' : null };
			Object.keys(extra || {}).forEach(function (k) { attrs[k] = extra[k]; });
			var control = h(tipo === 'textarea' ? 'textarea' : 'input', attrs);
			if (tipo !== 'textarea') control.type = tipo;
			control.value = e.datos[nombre] || '';
			control.addEventListener('input', function () { e.datos[nombre] = control.value; });
			return h('div', { class: 'nres-campo nres-campo-' + nombre }, h('label', { for: id }, etiqueta), control, mal && h('p', { class: 'nres-mal', id: id + '-e' }, mal));
		}

		// El aviso rojo desaparece en cuanto la persona corrige ese dato.
		function corregir(ev) {
			var bloque = ev.target.closest('.nres-campo, .nres-pagos, .nres-terminos'), aviso = bloque && bloque.querySelector('.nres-mal');
			if (!aviso) return;
			aviso.remove();
			bloque.querySelectorAll('[aria-invalid]').forEach(function (x) { x.removeAttribute('aria-invalid'); });
			delete e.campos[ev.target.name];
		}

		// Con un solo medio no hay nada que elegir: se avisa a dónde va.
		function pagos() {
			if (e.servicio.gratis || !cfg.pagos.length) return null;
			if (cfg.pagos.length === 1) return null;
			return h('fieldset', { class: 'nres-pagos' }, h('legend', {}, '¿Cómo quieres pagar?'), cfg.pagos.map(function (p) {
				var r = h('input', { type: 'radio', name: 'pago', value: p.id, 'aria-invalid': e.campos.pago ? 'true' : null });
				r.checked = e.datos.pago === p.id;
				r.addEventListener('change', function () { e.datos.pago = p.id; });
				return h('label', { class: 'nres-pago' }, r, h('span', {}, p.titulo));
			}), e.campos.pago && h('p', { class: 'nres-mal' }, e.campos.pago));
		}

		function terminos() {
			if (!cfg.terminos) return null;
			var c = h('input', { type: 'checkbox', name: 'acepta', value: '1', 'aria-invalid': e.campos.acepta ? 'true' : null });
			c.checked = !!e.datos.acepta;
			c.addEventListener('change', function () { e.datos.acepta = c.checked; });
			return h('div', { class: 'nres-terminos' }, h('label', {}, c, h('span', {}, 'Acepto los ', h('a', { href: cfg.terminos, target: '_blank', rel: 'noopener' }, 'términos y condiciones'))), e.campos.acepta && h('p', { class: 'nres-mal' }, e.campos.acepta));
		}

		function notaPago() {
			if (e.servicio.gratis) return 'Te enviaremos la confirmación a tu correo.';
			if (!cfg.directo) return 'Te guardamos la hora ' + cfg.retencion + ' minutos mientras pagas. Queda confirmada cuando se aprueba el pago.';
			return 'Al pulsar Ir a pagar pasarás a ' + (cfg.pagos.length === 1 ? cfg.pagos[0].titulo : 'la página de pago') + '. Tienes ' + cfg.retencion + ' minutos para completarlo y te llegará la confirmación por correo.';
		}

		function vistaDatos() {
			var comentario = e.conComentario || e.datos.comentario
				? campo('comentario', 'Comentario para el profesional (opcional)', 'textarea', { rows: 3, maxlength: 1000 })
				: h('button', { type: 'button', class: 'nres-enlace', on: { click: function () { e.conComentario = true; pintar(); app.querySelector('[name=comentario]').focus(); } } }, '+ Agregar un comentario');
			return [cabecera('Tus datos'), h('form', { class: 'nres-form', novalidate: true, on: { submit: enviar, input: corregir } },
				campo('nombre', 'Nombre y apellido', 'text', { autocomplete: 'name', maxlength: 190 }),
				campo('email', 'Correo', 'email', { autocomplete: 'email', maxlength: 190 }),
				campo('telefono', 'Teléfono', 'tel', { autocomplete: 'tel', maxlength: 60 }),
				comentario, pagos(), terminos(),
				h('div', { class: 'nres-trampa', 'aria-hidden': 'true' }, h('label', {}, 'Sitio web', h('input', { name: 'sitio_web', tabindex: '-1', autocomplete: 'off' }))),
				h('p', { class: 'nres-suave' }, notaPago()),
				cierre(h('button', { type: 'submit', class: 'nres-boton nres-enviar', disabled: e.enviando }, e.enviando ? 'Un momento…' : e.servicio.gratis ? 'Confirmar hora' : 'Ir a pagar')))];
		}

		function pintar(foco) {
			// Conserva el foco del teclado al redibujar el calendario.
			var activo = sombra.activeElement ? sombra.activeElement.getAttribute('data-k') : null;
			// Mientras carga un mes se mantiene el alto, para que la página no salte.
			app.style.minHeight = e.paso === 'fecha' && !e.dias && app.offsetHeight ? app.offsetHeight + 'px' : '';
			var vista = { servicio: vistaServicio, profesional: vistaProfesional, fecha: vistaFecha, datos: vistaDatos }[e.paso]();
			if (e.enCurso) vista = vistaEnCurso();
			vista.splice(1, 0, e.error && h('p', { class: 'nres-aviso', role: 'alert' }, e.error));
			app.replaceChildren(h('div', { class: 'nres-marco' }, vista));
			if (foco) {
				app.querySelector('.nres-titulo').focus({ preventScroll: true });
				if (raiz.getBoundingClientRect().top < 0) raiz.scrollIntoView({ block: 'start' });
			} else if (activo) {
				var b = app.querySelector('[data-k="' + activo + '"]');
				if (b && !b.disabled) b.focus({ preventScroll: true });
			}
		}
	}

	function iniciar() {
		document.querySelectorAll('.nres:not([data-listo])').forEach(function (r) {
			r.setAttribute('data-listo', '1');
			Agenda(r);
		});
	}
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', iniciar); else iniciar();
})();
