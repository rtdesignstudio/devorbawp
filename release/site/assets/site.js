/* devorba.rt.md: header, phone menu, demo card, lightbox and motion (rt.md style).
   No libraries, nothing loaded from other sites, no statistics. Loaded in <head> without
   defer, so html.js is set before the first paint (the CSS animates only under it); the
   rest waits for the DOM. Without JavaScript every page is complete. With
   prefers-reduced-motion nothing is animated (the menu and the lightbox still work). */
(function () {
	'use strict';

	var doc = document;
	var root = doc.documentElement;
	root.classList.add('js');

	var T = {
		ro: { shot: 'Captură de ecran', prev: 'Anterioara', next: 'Următoarea', close: 'Închide', menu: 'Meniu' },
		en: { shot: 'Screenshot', prev: 'Previous', next: 'Next', close: 'Close', menu: 'Menu' },
		ru: { shot: 'Снимок экрана', prev: 'Предыдущий', next: 'Следующий', close: 'Закрыть', menu: 'Меню' }
	};

	var init = function () {
		var L = T[root.lang] || T.ro;
		var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
		var top = doc.getElementById('top');

		/* ---- Fixed header: tighter with a white veil after the first steps of scrolling,
		   white on black over the closing band. ------------------------------------------ */
		if (top) {
			var darks = [].slice.call(doc.querySelectorAll('section.dark'));
			var on = null, over = null;
			var head = function () {
				var s = window.scrollY > 40;
				if (s !== on) { on = s; top.classList.toggle('scrolled', s); }
				var y = top.querySelector('.wrap').getBoundingClientRect().top + 40;
				var dk = darks.some(function (el) { var r = el.getBoundingClientRect(); return r.top <= y && r.bottom >= y; });
				if (dk !== over) { over = dk; top.classList.toggle('on-dark', dk); }
			};
			window.addEventListener('scroll', head, { passive: true });
			window.addEventListener('resize', head);
			head();
		}

		/* ---- Language links (data-same): the other language opens on the same section,
		   the one on screen now (the sections carry the same ids in every language). ---- */
		[].forEach.call(doc.querySelectorAll('.lang a[data-same]'), function (a) {
			a.addEventListener('click', function () {
				var cur = '';
				var line = window.innerHeight * 0.3;
				[].forEach.call(doc.querySelectorAll('main section[id]'), function (s) {
					if (s.getBoundingClientRect().top <= line) { cur = s.id; }
				});
				if (!cur && window.location.hash) { cur = window.location.hash.slice(1); }
				var base = a.getAttribute('href').split('#')[0];
				a.setAttribute('href', cur ? base + '#' + cur : base);
			});
		});

		/* ---- Phone menu (rt.md): two lines that turn into an x open a white sheet with the
		   header nav, large and numbered. The header row stays above it. ----------------- */
		(function () {
			var nav = top && top.querySelector('.nav');
			var bar = top && top.querySelector('.wrap');
			if (!nav || !bar) { return; }
			var btn = doc.createElement('button');
			btn.className = 'menu-btn';
			btn.type = 'button';
			btn.appendChild(doc.createElement('span'));
			btn.appendChild(doc.createElement('span'));
			btn.setAttribute('aria-label', L.menu);
			btn.setAttribute('aria-expanded', 'false');
			btn.setAttribute('aria-controls', 'sheet');
			bar.appendChild(btn);

			var sheet = doc.createElement('div');
			sheet.className = 'sheet';
			sheet.id = 'sheet';
			sheet.setAttribute('role', 'dialog');
			sheet.setAttribute('aria-modal', 'true');
			sheet.setAttribute('aria-label', L.menu);
			var list = doc.createElement('nav');
			list.className = 'sheet-main';
			list.setAttribute('aria-label', nav.getAttribute('aria-label') || L.menu);
			[].slice.call(nav.querySelectorAll('a[href]')).forEach(function (a, i) {
				var c = a.cloneNode(true);
				var n = doc.createElement('span');
				n.className = 'i';
				n.setAttribute('aria-hidden', 'true');
				n.textContent = (i < 9 ? '0' : '') + (i + 1);
				c.insertBefore(n, c.firstChild);
				c.style.setProperty('--n', String(i));
				list.appendChild(c);
			});
			sheet.appendChild(list);
			top.parentNode.insertBefore(sheet, top.nextSibling);

			var inerted = [];
			var isOpen = function () { return sheet.classList.contains('open'); };
			var set = function (open, focus) {
				if (open === isOpen()) { return; }
				if (open) { sheet.style.setProperty('--top', Math.max(0, Math.round(btn.getBoundingClientRect().bottom)) + 'px'); }
				sheet.classList.toggle('open', open);
				doc.body.classList.toggle('locked', open);
				btn.setAttribute('aria-expanded', open ? 'true' : 'false');
				btn.setAttribute('aria-label', open ? L.close : L.menu);
				if (open) {
					[].forEach.call(doc.body.children, function (el) {
						if (el !== top && el !== sheet && !el.inert && el.tagName !== 'SCRIPT') { el.inert = true; inerted.push(el); }
					});
					nav.inert = true;
					if (focus) { var first = list.querySelector('a'); if (first) { first.focus(); } }
				} else {
					inerted.forEach(function (el) { el.inert = false; });
					inerted = [];
					nav.inert = false;
					if (focus) { btn.focus(); }
				}
			};
			btn.addEventListener('click', function () { set(!isOpen(), true); });
			[].forEach.call(list.querySelectorAll('a'), function (a) {
				a.addEventListener('click', function () { set(false, false); });
			});
			doc.addEventListener('keydown', function (e) { if (e.key === 'Escape' && isOpen()) { set(false, true); } });
			var wide = window.matchMedia && window.matchMedia('(min-width: 1001px)');
			var onWide = function () { if (wide.matches) { set(false, false); } };
			if (wide && wide.addEventListener) { wide.addEventListener('change', onWide); }
			else if (wide && wide.addListener) { wide.addListener(onWide); }
			window.addEventListener('pageshow', function () { set(false, false); });
		})();

		/* ---- Demo card: the same page cycles ro / en / ru; hovering a row holds it. ---- */
		var parts = [].slice.call(doc.querySelectorAll('.demo [data-l]'));
		if (parts.length) {
			var lang = 0, hold = false;
			var pick = function (i) { lang = i; parts.forEach(function (el) { el.classList.toggle('on', +el.dataset.l === i); }); };
			[].forEach.call(doc.querySelectorAll('.demo .sw span, .demo .pages li'), function (el) {
				el.addEventListener('mouseenter', function () { hold = true; pick(+el.dataset.l); });
				el.addEventListener('mouseleave', function () { hold = false; });
			});
			if (!reduce) { window.setInterval(function () { if (!hold) { pick((lang + 1) % 3); } }, 2600); }
		}

		/* ---- Lightbox for the screenshots (.shot a): a native <dialog>, previous / next,
		   arrow keys, Escape; focus goes back to the link. A modifier key opens the file. */
		(function () {
			var links = [].slice.call(doc.querySelectorAll('.shot a'));
			if (!links.length || typeof HTMLDialogElement !== 'function') { return; }
			var dlg = doc.createElement('dialog');
			dlg.className = 'lb';
			dlg.setAttribute('aria-label', L.shot);
			var bar = doc.createElement('div');
			bar.className = 'lb-bar';
			var count = doc.createElement('span');
			count.className = 'lb-count';
			bar.appendChild(count);
			var button = function (label, text) {
				var b = doc.createElement('button');
				b.type = 'button';
				b.className = 'lb-btn';
				b.setAttribute('aria-label', label);
				b.textContent = text;
				bar.appendChild(b);
				return b;
			};
			var prev = button(L.prev, '←');
			var next = button(L.next, '→');
			var close = button(L.close, '×');
			var fig = doc.createElement('figure');
			var img = doc.createElement('img');
			img.alt = '';
			img.decoding = 'async';
			var cap = doc.createElement('figcaption');
			fig.appendChild(img);
			fig.appendChild(cap);
			dlg.appendChild(bar);
			dlg.appendChild(fig);
			doc.body.appendChild(dlg);
			var at = 0, opener = null;
			var show = function (i) {
				at = (i + links.length) % links.length;
				var a = links[at];
				img.src = a.getAttribute('href');
				img.alt = a.querySelector('img').alt;
				cap.textContent = a.parentNode.querySelector('figcaption').textContent;
				count.textContent = (at + 1) + ' / ' + links.length;
				dlg.scrollTop = 0;
			};
			links.forEach(function (a, i) {
				a.addEventListener('click', function (e) {
					if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0) { return; }
					e.preventDefault();
					opener = a;
					show(i);
					dlg.showModal();
					close.focus();
				});
			});
			prev.addEventListener('click', function () { show(at - 1); });
			next.addEventListener('click', function () { show(at + 1); });
			close.addEventListener('click', function () { dlg.close(); });
			dlg.addEventListener('click', function (e) { if (e.target === dlg || e.target === fig) { dlg.close(); } });
			dlg.addEventListener('keydown', function (e) {
				if (e.key === 'ArrowLeft') { e.preventDefault(); show(at - 1); }
				if (e.key === 'ArrowRight') { e.preventDefault(); show(at + 1); }
			});
			dlg.addEventListener('close', function () { if (opener) { opener.focus(); } });
		})();

		if (reduce) { return; }

		/* ---- Section headings thicken from Thin to Semibold when they enter the screen. */
		var heads = [].slice.call(doc.querySelectorAll('.sh h2, .dark h2'));
		heads.forEach(function (el) { el.classList.add('k'); });
		if ('IntersectionObserver' in window) {
			var io = new IntersectionObserver(function (es) {
				es.forEach(function (e) { if (e.isIntersecting) { e.target.classList.add('vis'); io.unobserve(e.target); } });
			}, { threshold: 0.35 });
			heads.forEach(function (el) { io.observe(el); });
		} else {
			heads.forEach(function (el) { el.classList.add('vis'); });
		}

		/* ---- Text lights up while it rises into the screen (opacity and blur only). ---- */
		var els = [].slice.call(doc.querySelectorAll('main section:not(.hero) :is(p, li, figure, summary, table)')).filter(function (el) {
			return !el.closest('.sh') && !el.parentElement.closest('p, li, figure, summary, table');
		});
		if (!els.length) { return; }
		els.forEach(function (el) { el.classList.add('fd', 'blur'); });
		var ease = function (t) { return 1 - Math.pow(1 - t, 3); };
		var tick = false;
		var upd = function () {
			var vh = window.innerHeight;
			var left = root.scrollHeight - window.scrollY - vh;
			var end = Math.max(0, 1 - left / (vh * 0.4));
			var tops = els.map(function (el) { return el.getBoundingClientRect().top; });
			els.forEach(function (el, i) {
				var t = Math.min(1, Math.max(0, (vh * 0.94 - tops[i]) / (vh * 0.38), end));
				el.style.setProperty('--o', (0.3 + 0.7 * ease(t)).toFixed(3));
				if (t > 0.08) { el.classList.remove('blur'); }
			});
			tick = false;
		};
		window.addEventListener('scroll', function () { if (!tick) { tick = true; window.requestAnimationFrame(upd); } }, { passive: true });
		window.addEventListener('resize', upd);
		doc.addEventListener('toggle', upd, true);
		upd();
	};

	if (doc.readyState === 'loading') { doc.addEventListener('DOMContentLoaded', init); } else { init(); }
})();
