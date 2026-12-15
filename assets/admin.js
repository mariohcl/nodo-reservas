/* Nodo Reservas — panel */
(function () {
	'use strict';
	var sinGuardar = false;

	function minutos(h) { var p = h.split(':'); return +p[0] * 60 + +p[1]; }
	function hhmm(m) { m = Math.min(m, 1410); return ('0' + Math.floor(m / 60)).slice(-2) + ':' + ('0' + m % 60).slice(-2); }

	// Pone una hora aunque no esté en la lista.
	function poner(campo, hora) {
		if (campo.tagName === 'SELECT' && ![].some.call(campo.options, function (o) { return o.value === hora; })) {
			campo.add(new Option(hora, hora), 0);
		}
		campo.value = hora;
	}
	function campos(tramo) { return tramo.querySelectorAll('.nres-hora-campo'); }

	// La hora de término nunca puede quedar antes que la de inicio.
	function ajustar(tramo) {
		var c = campos(tramo);
		if (c.length < 2 || !c[0].value || c[0].value === 'otra') return;
		if (c[1].tagName === 'SELECT') [].forEach.call(c[1].options, function (o) { o.disabled = o.value && o.value !== 'otra' && o.value <= c[0].value; });
		if (c[1].value !== 'otra' && c[1].value <= c[0].value) poner(c[1], c[0].value >= '23:30' ? '23:59' : hhmm(minutos(c[0].value) + 60));
	}

	function agregar(fila) {
		var caja = fila.querySelector('.nres-tramos'), previo = caja.lastElementChild;
		caja.appendChild(fila.querySelector('template').content.cloneNode(true));
		var nuevo = caja.lastElementChild, c = campos(nuevo);
		if (previo) { // Sigue después del anterior, dejando espacio para el almuerzo.
			var desde = Math.min(minutos(campos(previo)[1].value || '13:00') + 120, 1350);
			poner(c[0], hhmm(desde)); poner(c[1], hhmm(desde + 240));
		}
		ajustar(nuevo);
		return nuevo;
	}
	function estado(fila) { fila.querySelector('.nres-atiende input').checked = !!fila.querySelector('.nres-tramo'); }

	document.querySelectorAll('.nres-admin .nres-tramo').forEach(ajustar);

	document.addEventListener('change', function (ev) {
		var t = ev.target;
		if (!t.closest('.nres-admin')) return;
		if (t.closest('.nres-cuidar')) sinGuardar = true;

		if (t.matches('.nres-atiende input')) {
			var fila = t.closest('.nres-fila-dia');
			if (t.checked) agregar(fila); else fila.querySelector('.nres-tramos').replaceChildren();
			return;
		}
		if (t.matches('select.nres-hora-campo') && t.value === 'otra') {
			var libre = document.createElement('input');
			libre.type = 'time'; libre.name = t.name; libre.required = true; libre.className = t.className;
			libre.setAttribute('aria-label', t.getAttribute('aria-label'));
			t.replaceWith(libre); libre.focus();
			return;
		}
		if (t.matches('.nres-hora-campo') && t.closest('.nres-tramo')) ajustar(t.closest('.nres-tramo'));
	});
	document.addEventListener('input', function (ev) { if (ev.target.closest('.nres-cuidar')) sinGuardar = true; });

	document.addEventListener('submit', function (ev) {
		var b = ev.target.matches('.nres-confirmar') && ev.target.querySelector('[data-confirmar]');
		if (b && !window.confirm(b.getAttribute('data-confirmar'))) { ev.preventDefault(); return; }
		sinGuardar = false;
	});
	window.addEventListener('beforeunload', function (ev) { if (sinGuardar) { ev.preventDefault(); ev.returnValue = ''; } });

	document.addEventListener('click', function (ev) {
		var b = ev.target.closest('.nres-admin button');
		if (!b) return;
		var fila = b.closest('.nres-fila-dia');

		if (b.matches('.nres-agregar')) {
			campos(agregar(fila))[0].focus(); sinGuardar = true;
		} else if (b.matches('.nres-quitar')) {
			b.closest('.nres-tramo, .nres-bloqueo').remove(); sinGuardar = true;
			if (fila) estado(fila);
		} else if (b.matches('.nres-agregar-bloqueo')) {
			var celda = b.parentElement;
			celda.querySelector('.nres-bloqueos').appendChild(celda.querySelector('template').content.cloneNode(true));
			celda.querySelector('.nres-bloqueos').lastElementChild.querySelector('input').focus();
		} else if (b.matches('.nres-copiar')) {
			var tramos = fila.querySelectorAll('.nres-tramo');
			[2, 3, 4, 5].forEach(function (d) {
				var destino = document.querySelector('.nres-fila-dia[data-dia="' + d + '"]'), caja = destino.querySelector('.nres-tramos');
				caja.replaceChildren();
				tramos.forEach(function (t) {
					var nuevos = campos(agregar(destino));
					campos(t).forEach(function (c, n) { poner(nuevos[n], c.value); });
					ajustar(caja.lastElementChild);
				});
				estado(destino);
			});
			sinGuardar = true;
		} else if (b.matches('.nres-elegir-foto')) {
			var campo = b.closest('.nres-foto-campo');
			var marco = window.wp.media({ title: 'Foto del profesional', multiple: false, library: { type: 'image' } });
			marco.on('select', function () {
				var f = marco.state().get('selection').first().toJSON(), img = campo.querySelector('img');
				campo.querySelector('input').value = f.id;
				img.src = (f.sizes && f.sizes.thumbnail || f).url;
				img.hidden = campo.querySelector('.nres-quitar-foto').hidden = false;
				sinGuardar = true;
			});
			marco.open();
		} else if (b.matches('.nres-quitar-foto')) {
			var c = b.closest('.nres-foto-campo');
			c.querySelector('input').value = 0;
			c.querySelector('img').hidden = b.hidden = true;
			sinGuardar = true;
		}
	});
})();
