/* Factchecker settings: tabs, search, advanced reset, media picker, section editor. */
(function () {
	'use strict';
	var cfg = window.factcheckerSettings || { i18n: {}, maxDepth: 1 };
	var t = cfg.i18n;
	var form = document.getElementById('fc-settings-form');
	if (!form) { return; }
	var $$ = function (sel, root) { return Array.prototype.slice.call((root || form).querySelectorAll(sel)); };
	var dirty = false;

	/* Tabs */
	var tabs = $$('.fc-tabs [data-tab]');
	var panels = $$('.fc-panel', document); /* whole document: a stray form end tag must never leave a panel hidden */
	function show(key, push) {
		tabs.forEach(function (a) {
			var on = a.getAttribute('data-tab') === key;
			a.classList.toggle('nav-tab-active', on);
			a.setAttribute('aria-selected', on ? 'true' : 'false');
			a.tabIndex = on ? 0 : -1;
		});
		panels.forEach(function (p) { p.hidden = p.getAttribute('data-tab') !== key; });
		var url = new URL(window.location.href);
		url.searchParams.set('tab', key);
		if (push) { window.history.replaceState(null, '', url.toString()); }
		var ref = form.querySelector('input[name="_wp_http_referer"]');
		if (ref) { ref.value = url.pathname + url.search; }
	}
	tabs.forEach(function (a, i) {
		a.addEventListener('click', function (e) { e.preventDefault(); clearSearch(); show(a.getAttribute('data-tab'), true); });
		a.addEventListener('keydown', function (e) {
			var n = e.key === 'ArrowRight' ? i + 1 : e.key === 'ArrowLeft' ? i - 1 : null;
			if (n === null) { return; }
			n = (n + tabs.length) % tabs.length;
			tabs[n].focus();
			show(tabs[n].getAttribute('data-tab'), true);
			e.preventDefault();
		});
	});
	var initial = (window.location.hash || '').replace('#', '');
	var current = (tabs.filter(function (a) { return a.classList.contains('nav-tab-active'); })[0] || tabs[0]).getAttribute('data-tab');
	show(initial && document.getElementById('fc-panel-' + initial) ? initial : current, false);

	/* Search */
	var search = document.getElementById('fc-settings-search');
	var nomatch = form.querySelector('.fc-nomatch');
	function clearSearch() {
		if (search && search.value) { search.value = ''; filter(); }
	}
	function filter() {
		var q = (search.value || '').toLowerCase().trim();
		var rows = $$('tr.fc-field');
		var hits = 0;
		rows.forEach(function (r) {
			var match = !q || r.textContent.toLowerCase().indexOf(q) !== -1;
			r.classList.toggle('fc-hide', !match);
			if (match) { hits++; }
		});
		$$('details.fc-advanced').forEach(function (d) { if (q) { d.open = d.querySelector('tr.fc-field:not(.fc-hide)') !== null; } });
		tabs.forEach(function (a) { a.hidden = false; });
		panels.forEach(function (p) {
			if (q) {
				var any = p.querySelector('tr.fc-field:not(.fc-hide)') !== null;
				p.hidden = !any;
			}
		});
		if (!q) { show((tabs.filter(function (a) { return a.classList.contains('nav-tab-active'); })[0] || tabs[0]).getAttribute('data-tab'), false); }
		nomatch.hidden = !(q && !hits);
		nomatch.textContent = t.noMatch || '';
	}
	if (search) { search.addEventListener('input', filter); }

	/* Reset advanced fields to their defaults */
	$$('.fc-reset').forEach(function (b) {
		b.addEventListener('click', function () {
			$$('[data-default]', b.closest('details')).forEach(function (el) {
				if (el.type === 'checkbox') { el.checked = el.getAttribute('data-default') === '1'; } else { el.value = el.getAttribute('data-default'); }
				el.dispatchEvent(new Event('change', { bubbles: true }));
			});
			var prev = form.querySelector('.fc-media-preview');
			if (prev && b.closest('details').contains(prev)) { prev.innerHTML = ''; }
		});
	});

	/* Copy */
	$$('.fc-copy').forEach(function (b) {
		b.addEventListener('click', function () {
			var el = document.getElementById(b.getAttribute('data-target'));
			el.select();
			(navigator.clipboard ? navigator.clipboard.writeText(el.value) : Promise.resolve(document.execCommand('copy'))).then(function () {
				var old = b.textContent; b.textContent = t.copied || 'OK';
				setTimeout(function () { b.textContent = old; }, 1500);
			});
		});
	});

	/* Media picker for the default image */
	var pick = form.querySelector('.fc-media-pick');
	if (pick && window.wp && wp.media) {
		var frame;
		var input = document.getElementById('fc_default_image');
		var prev = form.querySelector('.fc-media-preview');
		pick.addEventListener('click', function () {
			if (!frame) {
				frame = wp.media({ title: t.chooseImg, button: { text: t.useImg }, library: { type: 'image' }, multiple: false });
				frame.on('select', function () {
					var a = frame.state().get('selection').first().toJSON();
					input.value = a.id;
					var url = (a.sizes && a.sizes.thumbnail) ? a.sizes.thumbnail.url : a.url;
					prev.innerHTML = '';
					var img = document.createElement('img'); img.src = url; img.width = 96; img.alt = '';
					prev.appendChild(img);
					setDirty();
				});
			}
			frame.open();
		});
		form.querySelector('.fc-media-clear').addEventListener('click', function () { input.value = 0; prev.innerHTML = ''; setDirty(); });
	}

	/* Language table: one more row */
	var add = form.querySelector('.fc-add-lang');
	if (add) {
		add.addEventListener('click', function () {
			var body = form.querySelector('.fc-lang-table tbody');
			var last = body.lastElementChild;
			var n = body.children.length;
			var row = last.cloneNode(true);
			$$('select', row).forEach(function (s) { s.name = s.name.replace(/\[\d+\]/, '[' + n + ']'); s.selectedIndex = s.name.indexOf('[code]') !== -1 ? 0 : s.selectedIndex; });
			body.appendChild(row);
		});
	}

	/* Section editor: textarea <-> list with depth */
	var wrap = form.querySelector('.fc-ressorts');
	if (wrap) {
		var ta = wrap.querySelector('textarea');
		var maxDepth = parseInt(wrap.getAttribute('data-max-depth'), 10) || 1;
		var items = [];
		ta.value.split(/\r?\n/).forEach(function (line) {
			var parts = line.split('>').map(function (p) { return p.trim(); }).filter(Boolean);
			if (parts.length) { items.push({ name: parts[parts.length - 1], depth: Math.min(parts.length - 1, maxDepth) }); }
		});
		var list = document.createElement('ul');
		list.className = 'fc-ressorts-list';
		wrap.insertBefore(list, ta);
		ta.hidden = true;
		var nojs = form.querySelector('.fc-ressorts-nojs');
		if (nojs) { nojs.hidden = true; }
		var addBtn = document.createElement('button');
		addBtn.type = 'button'; addBtn.className = 'button'; addBtn.textContent = t.add;
		wrap.appendChild(addBtn);
		var dragFrom = null;
		var span = function (i) { var e = i + 1; while (e < items.length && items[e].depth > items[i].depth) { e++; } return e; };
		var serialize = function () {
			var path = [], out = [];
			items.forEach(function (it) {
				path = path.slice(0, it.depth); path[it.depth] = it.name.replace(/>/g, ' ').trim();
				if (it.name.trim()) { out.push(path.slice(0, it.depth + 1).join(' > ')); }
			});
			ta.value = out.join('\n');
			setDirty();
		};
		var move = function (from, to) { // move subtree [from, span) to before index "to" (to outside the subtree)
			var e = span(from), chunk = items.splice(from, e - from);
			if (to > from) { to -= chunk.length; }
			items.splice.apply(items, [to, 0].concat(chunk));
		};
		var btn = function (label, text, fn, disabled) {
			var b = document.createElement('button');
			b.type = 'button'; b.className = 'button-link'; b.textContent = text; b.title = label; b.setAttribute('aria-label', label); b.disabled = !!disabled;
			b.addEventListener('click', fn);
			return b;
		};
		var render = function (focusIdx) {
			list.innerHTML = '';
			items.forEach(function (it, i) {
				var li = document.createElement('li');
				li.style.marginLeft = (it.depth * 28) + 'px';
				li.draggable = false;
				var grip = document.createElement('span'); grip.className = 'fc-grip'; grip.textContent = '⠿'; grip.title = t.drag;
				grip.addEventListener('mousedown', function () { li.draggable = true; });
				li.addEventListener('dragstart', function (e) { dragFrom = i; e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', String(i)); });
				li.addEventListener('dragend', function () { li.draggable = false; $$('.fc-over', list).forEach(function (x) { x.classList.remove('fc-over'); }); });
				li.addEventListener('dragover', function (e) { if (dragFrom !== null) { e.preventDefault(); li.classList.add('fc-over'); } });
				li.addEventListener('dragleave', function () { li.classList.remove('fc-over'); });
				li.addEventListener('drop', function (e) {
					e.preventDefault();
					if (dragFrom === null || (i >= dragFrom && i < span(dragFrom))) { return; }
					var to = i, depth = items[dragFrom].depth, d = items[i].depth;
					var shift = d - depth;
					var e2 = span(dragFrom);
					for (var k = dragFrom; k < e2; k++) { items[k].depth = Math.max(0, Math.min(maxDepth, items[k].depth + shift)); }
					move(dragFrom, to); dragFrom = null; render(); serialize();
				});
				var input = document.createElement('input');
				input.type = 'text'; input.value = it.name; input.setAttribute('aria-label', t.name); input.maxLength = 60;
				input.addEventListener('input', function () { it.name = input.value; serialize(); });
				input.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); items.splice(span(i), 0, { name: '', depth: it.depth }); render(span(i)); } });
				var prevDepth = i > 0 ? items[i - 1].depth : -1;
				li.appendChild(grip); li.appendChild(input);
				li.appendChild(btn(t.up, '↑', function () { var p = i - 1; while (p >= 0 && items[p].depth > it.depth) { p--; } if (p >= 0 && items[p].depth === it.depth) { move(i, p); render(); serialize(); } }, i === 0));
				li.appendChild(btn(t.down, '↓', function () { var e = span(i); if (e < items.length && items[e].depth === it.depth) { move(i, span(e)); render(); serialize(); } }, false));
				li.appendChild(btn(t.indent, '→', function () { var e = span(i); for (var k = i; k < e; k++) { items[k].depth++; } render(); serialize(); }, !(it.depth < maxDepth && it.depth <= prevDepth && i > 0 && deepest(i) < maxDepth)));
				li.appendChild(btn(t.outdent, '←', function () { var e = span(i); for (var k = i; k < e; k++) { items[k].depth--; } render(); serialize(); }, it.depth === 0));
				li.appendChild(btn(t.remove, '✕', function () { items.splice(i, span(i) - i); render(); serialize(); }, false));
				list.appendChild(li);
			});
			if (typeof focusIdx === 'number') { var f = list.children[focusIdx]; if (f) { f.querySelector('input').focus(); } }
		};
		var deepest = function (i) { var e = span(i), d = items[i].depth; for (var k = i; k < e; k++) { d = Math.max(d, items[k].depth); } return d; };
		addBtn.addEventListener('click', function () { items.push({ name: '', depth: 0 }); render(items.length - 1); });
		render();
	}

	/* Image stages: sortable list, the default image stays the last row */
	var stageList = form.querySelector('#fc-image-stages');
	if (stageList) {
		stageList.classList.add('fc-sortable');
		var stagePreview = form.querySelector('#fc-image-preview');
		var stageRows = function () { return $$('li.fc-stage', stageList); };
		var drawStages = function () {
			var all = stageRows(), parts = [];
			all.forEach(function (li, i) {
				var no = li.querySelector('.fc-stage-no');
				if (no) { no.textContent = (i + 1) + '.'; }
				var up = li.querySelector('.fc-stage-up');
				var down = li.querySelector('.fc-stage-down');
				if (up) { up.disabled = i === 0; }
				if (down) { down.disabled = i >= all.length - 2; }
				var box = li.querySelector('input[type="checkbox"]');
				if (box && box.checked) { parts.push((i + 1) + '. ' + li.getAttribute('data-name')); }
			});
			if (stagePreview) { stagePreview.textContent = parts.join(' \u2192 '); }
			drawState();
		};
		var stageState = form.querySelector('#fc-image-state');
		var stagePresets = cfg.imagePresets || {};
		var drawState = function () {
			if (!stageState) { return; }
			var picked = form.querySelector('input[name="' + (cfg.imageMode || '') + '"]:checked');
			var preset = picked ? stagePresets[picked.value] : null;
			if (!preset) { return; }
			var keys = Object.keys(preset), rows = [];
			stageRows().forEach(function (li) {
				var box = li.querySelector('input[type="checkbox"]');
				if (li.getAttribute('data-stage') && box) { rows.push([li.getAttribute('data-stage'), box.checked]); }
			});
			var own = keys.length !== rows.length;
			for (var i = 0; i < keys.length && !own; i++) {
				own = keys[i] !== rows[i][0] || !!preset[keys[i]] !== !!rows[i][1];
			}
			stageState.textContent = own ? (t.listOwn || '') : (t.listMatch || '');
		};
		stageList.addEventListener('click', function (e) {
			var b = e.target.closest('.fc-stage-up, .fc-stage-down');
			if (!b) { return; }
			var li = b.closest('li.fc-stage'), all = stageRows(), i = all.indexOf(li);
			var to = i + (b.classList.contains('fc-stage-up') ? -1 : 1);
			if (to < 0 || to > all.length - 2) { return; }
			stageList.insertBefore(li, to > i ? all[to].nextSibling : all[to]);
			drawStages();
			setDirty();
		});
		stageList.addEventListener('change', drawStages);
		drawStages();
	}

	/* Unsaved changes */
	function setDirty() {
		dirty = true;
		var d = form.querySelector('.fc-dirty'); if (d) { d.hidden = false; }
	}
	form.addEventListener('input', setDirty);
	form.addEventListener('change', setDirty);
	form.addEventListener('submit', function () { dirty = false; });
	window.addEventListener('beforeunload', function (e) { if (dirty) { e.preventDefault(); e.returnValue = t.unsaved || ''; } });
})();
