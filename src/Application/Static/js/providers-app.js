// The AI providers window: the connections to model providers, and those of the server's settings. What there is arrives in #providers-data, and again with
// the answer to every change. A key is only ever sent from here: nothing that arrives holds one.
(function () {
    'use strict';
    var data = JSON.parse(document.getElementById('providers-data').textContent);
    var by = function (id) { return document.getElementById(id); };
    var html = document.documentElement, list = by('providers-list'), form = by('connection-form');
    var FIELDS = ['provider', 'name', 'address', 'apiKey', 'models']; // as they stand: the first that is refused gets the focus
    var open = null, was = ''; // the connection in the form (without an id = a new one), and its fields as the form was opened
    var routes = Object.create(null); // and the model of its own each task has there, by its route, whatever that is called

    // The double-submit CSRF token, as every window sends it.
    function csrfToken() { var m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]*)/); return m ? decodeURIComponent(m[1]) : ''; }

    // isWanted: nobody may be waiting for the answer any more. The list it brings may be older then than the one that is shown.
    async function send(url, body, isWanted) {
        try {
            var r = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': csrfToken() }, body: JSON.stringify(body) });
            var d = await r.json().catch(function () { return {}; });
            if (Array.isArray(d.connections) && (!isWanted || isWanted())) { data.connections = d.connections; data.settings = d.settings || data.settings; draw(); }
            var why = r.status === 401 ? say('signed-out') : r.status === 429 ? say('asked-too-often') : d.error || say('not-done');
            return { ok: r.ok && d.ok === true, said: d.said, models: d.models, errors: d.errors || {}, why: why, listed: Array.isArray(d.connections) };
        } catch (e) { return { ok: false, errors: {}, why: say('no-answer') }; }
    }
    // Nothing in the list or the form can be pressed or typed while the site is asked.
    function busy(part, on) { part.inert = on; part.querySelectorAll('button').forEach(function (b) { b.disabled = on; }); }

    function el(tag, cls, text) { var e = document.createElement(tag); if (cls) e.className = cls; if (text !== undefined) e.textContent = text; return e; }
    function button(text, cls, act) { var b = el('button', cls, text); b.type = 'button'; b.addEventListener('click', act); return b; }
    function told(hint, text, cls) { hint.textContent = text || ''; hint.className = 'hint' + (cls ? ' ' + cls : ''); }
    // The same, read out as well: by the one element that is there all the time, whatever is shown.
    function tell(hint, text, cls) { told(hint, text, cls); by('spoken').textContent = text || ''; }
    function type(name) { return data.types.find(function (t) { return t.name === name; }) || { name: name, title: name, address: '', model: '', needsKey: true }; }
    function takesKey(t) { return t.needsKey || t.keyIsOptional === true; }

    function fact(c) { return [c.title, c.models.join(', '), c.address].filter(Boolean).join(' · '); }
    // A task whose model the project names itself is not served by the one that is chosen for it.
    function ofTasks(c) { return data.tasks.filter(function (t) { return !t.decided && Object.hasOwn(c.routes, t.route); }).map(function (t) { return t.title + ': ' + c.routes[t.route]; }); }

    function draw() {
        by('connections').replaceChildren.apply(by('connections'), data.connections.map(card)); // first: it alone could fail
        by('settings').replaceChildren.apply(by('settings'), data.settings.map(ofSettings));
        var answers = data.connections.length > 0 || data.settings.some(function (s) { return s.inUse; });
        by('none').hidden = answers;
        by('lead').hidden = !answers;
    }

    // A provider of the server's settings: nothing of it can be changed here, but a connection can take its place.
    function ofSettings(s) {
        var box = el('article', 'card'), head = el('header'), acts = el('div', 'acts');
        box.dataset.setting = s.name;
        head.append(el('h2', '', s.title));
        if (s.inUse) head.append(el('span', 'tag', say('in-use')));
        box.append(head, el('div', 'fact', [s.models.join(', '), s.address].filter(Boolean).join(' · ')), el('div', 'fact', s.said));
        if (s.replace) {
            acts.append(button(say('replace'), 'quiet', function () { edit({ provider: s.replace, models: s.models, address: s.address.indexOf('…') < 0 ? s.address : '', setting: s.name }, takesKey(type(s.replace)) ? 'apiKey' : 'name'); }));
            box.append(acts);
        }
        return box;
    }

    function card(c, i) {
        var box = el('article', 'card'), head = el('header'), acts = el('div', 'acts'), hint = el('div', 'hint');
        box.dataset.id = c.id;
        head.append(el('h2', '', c.name));
        if (c.inUse) head.append(el('span', 'tag', say('in-use')));
        var done = async function (act, waiting) {
            busy(list, true); told(by('note')); tell(hint, waiting);
            var a = await send('/os/app/providers/act', { id: c.id, revision: c.revision, act: act });
            busy(list, false);
            // The list may have been drawn anew: the answer is said on the card that is there now, and the focus goes there.
            var now = by('connections').querySelector('[data-id="' + CSS.escape(c.id) + '"]');
            tell(now ? now.querySelector('.hint') : by('note'), a.ok ? a.said : a.why, a.ok ? 'ok' : 'err');
            (now ? now.querySelector('button') : by('add')).focus();
        };
        acts.append(button(say('check'), 'quiet', function () { done('check', say('asking')); }));
        if (!c.inUse) acts.append(button(say('use'), 'quiet', function () { done('use', say('asking')); }));
        if (type(c.provider).needsKey || c.hasKey) acts.append(button(say('change-key'), 'quiet', function () { edit(c, 'apiKey'); }));
        acts.append(button(say('change'), 'quiet', function () { edit(c, 'name'); }));
        acts.append(button(say('remove'), 'quiet', function () {
            var next = data.connections[i + 1], sure = el('div', 'acts');
            var then = !c.inUse ? '' : ' ' + (next ? say('then-next', { next: next.name }) : say('then-settings'));
            var yes = button(say('remove'), '', function () { sure.replaceWith(acts); done('remove', say('removing')); });
            sure.append(el('span', '', say('remove-sure', { name: c.name }) + then), yes, button(say('keep'), 'quiet', function () { sure.replaceWith(acts); acts.lastChild.focus(); }));
            told(hint); acts.replaceWith(sure); yes.focus();
        }));
        box.append(head, el('div', 'fact', fact(c)));
        ofTasks(c).forEach(function (text) { box.append(el('div', 'fact', text)); });
        if (takesKey(type(c.provider)) || c.hasKey) box.append(el('div', 'fact' + (c.broken ? ' bad' : ''), c.key));
        box.append(acts, hint);
        return box;
    }

    // The form, in the place of the list.
    function typed() { return JSON.stringify([FIELDS.map(function (f) { return by(f).value; }), chosen()]); }
    function chosen() { return Object.fromEntries(data.tasks.map(function (t) { return [t.route, routes[t.route] || '']; })); }
    function edit(c, at) {
        open = c;
        by('provider').value = c.provider || data.types[0].name;
        by('name').value = c.name || '';
        by('apiKey').value = '';
        by('models').value = (c.models || []).join('\n');
        by('address').value = c.address || '';
        routes = Object.assign(Object.create(null), c.routes);
        FIELDS.forEach(function (f) { by(f).removeAttribute('aria-invalid'); });
        told(by('form-hint')); tell(by('note'));
        was = typed(); suited();
        list.hidden = true; form.hidden = false;
        if (at === 'apiKey') models.stale(); else models.ask(); // with a key that is about to be changed nothing is asked
        by(at).focus();
    }
    function close() {
        var from = open.id ? '[data-id="' + CSS.escape(open.id) + '"]' : open.setting ? '[data-setting="' + CSS.escape(open.setting) + '"]' : ''; open = null;
        by('apiKey').value = ''; models.leave();
        html.removeAttribute('data-unsaved');
        form.hidden = true; list.hidden = false;
        ((from && list.querySelector(from + ' button')) || by('add')).focus();
    }
    // The stored key is good for the provider and the address it was given for alone.
    function isAsStored(t) { return !!open.id && open.provider === t.name && (by('address').value.trim().replace(/\/+$/, '') || t.address) === (open.address || t.address); }
    // What the provider is asked for its models with; what is still to be typed, where that is not enough.
    function question() {
        var t = type(by('provider').value), address = by('address').value.trim(), key = takesKey(t) ? by('apiKey').value.trim() : '';
        if (!t.address && !address) return say('models-wait-address');
        if (t.needsKey && !key && !(isAsStored(t) && open.hasKey && !open.broken)) return say('models-wait-key');
        return { id: open.id || '', revision: open.revision || 0, provider: t.name, address: address, apiKey: key };
    }
    // What the form says of itself, which the connection it is for, the kind of provider and the address decide.
    function suited() {
        by('form-title').textContent = open.id ? say('changing', { name: open.name }) : say('adding');
        var t = type(by('provider').value), same = isAsStored(t);
        by('key-field').hidden = !takesKey(t);
        by('name').placeholder = t.title;
        by('address').placeholder = t.address || t.addressExample || '';
        hint('provider', ''); hint('name', '');
        var free = t.needsKey ? '' : ' ' + say('key-optional'); // whoever runs the service decides whether one is needed
        hint('apiKey', !open.id ? say('key-new') + free : !same ? say('key-again') + free : open.broken ? open.key : open.key + (open.hasKey ? ' ' + say('key-stays') : ''));
        hint('models', say('models-hint') + (t.model ? ' ' + say('models-own', { model: t.model }) : ''));
        hint('address', t.address ? say('address-own', { address: t.address }) : say('address-needed'));
        suitedTasks(modelsOf(by('models').value.trim() || t.model));
        models.mark();
    }
    function modelsOf(text) { return text.split(/[\r\n,]+/).map(function (m) { return m.trim(); }).filter(function (m, i, all) { return m && all.indexOf(m) === i; }); }
    // Nothing to choose with one model. A model that is typed no more stays chosen, and is told of, until another one is.
    function suitedTasks(models) {
        var gone = tasks.filter(function (t) {
            var own = routes[t.route] || '', lost = own !== '' && models.indexOf(own) < 0;
            t.select.replaceChildren(new Option(t.setting ? say('task-setting', { setting: t.setting }) : say('task-main', { model: models[0] || '' }), ''));
            models.concat(lost ? own : []).forEach(function (m) { t.select.add(new Option(m, m)); });
            t.select.value = own;
            t.select.setAttribute('aria-invalid', String(lost));
            told(t.hint, lost ? say('task-gone', { model: own }) : t.decided ? say('task-decided') : '', lost ? 'err' : '');
            return lost;
        });
        by('tasks').hidden = !tasks.length || (models.length < 2 && !gone.length);
        return gone[0];
    }
    function hint(field, text) { if (!by(field).hasAttribute('aria-invalid')) told(by(field + '-hint'), text); }

    function changed() {
        suited();
        html.toggleAttribute('data-unsaved', html.hasAttribute('data-asks-unsaved') && typed() !== was);
    }
    FIELDS.forEach(function (f) { by(f).addEventListener('input', function () { by(f).removeAttribute('aria-invalid'); changed(); }); });
    var tasks = data.tasks.map(function (t, i) {
        var row = el('div', 'field'), label = el('label', '', t.title), select = el('select'), hint = el('div', 'hint');
        label.htmlFor = select.id = 'task-' + i;
        hint.id = 'task-' + i + '-hint'; select.setAttribute('aria-describedby', hint.id);
        select.addEventListener('input', function () { routes[t.route] = select.value; changed(); });
        row.append(label, select, hint); by('tasks').append(row);
        return { route: t.route, setting: t.setting, decided: t.decided, select: select, hint: hint };
    });
    // Changed or removed from elsewhere: what is typed stays, and is stored over what there is now. Or its key does not open any more, which its field says.
    function meanwhile(a) {
        open = data.connections.find(function (c) { return c.id === open.id; }) || {};
        a.why = open.id ? say('changed-meanwhile', { now: [open.name, fact(open)].concat(ofTasks(open)).join(' · ') }) : say('gone-meanwhile');
    }
    var models = OsProviderModels({ field: by('models'), names: function () { return modelsOf(by('models').value); }, question: question, send: send, say: say, tell: tell, told: told,
        // While it is being saved the answer to that says it: with this one taken over, the next save would go over the change without a word.
        meanwhile: function (a) { if (form.inert) return; meanwhile(a); suited(); if (!a.errors.apiKey) tell(by('form-hint'), a.why, 'err'); } });
    data.types.forEach(function (t) { var o = el('option', '', t.title); o.value = t.name; by('provider').append(o); });
    by('add').addEventListener('click', function () { edit({}, 'provider'); });
    by('cancel').addEventListener('click', close);
    form.addEventListener('submit', async function (e) {
        e.preventDefault();
        var t = type(by('provider').value), name = by('name').value.trim() || t.title;
        var fields = { id: open.id || '', revision: open.revision || 0, name: name, provider: t.name, address: by('address').value, models: by('models').value.trim() || t.model, apiKey: takesKey(t) ? by('apiKey').value : '', routes: chosen() };
        busy(form, true); tell(by('form-hint'), say('asking'));
        var a = await send('/os/app/providers/save', fields);
        busy(form, false);
        if (a.ok) {
            close();
            tell(by('note'), a.said, 'ok');
            return;
        }
        if (a.listed) meanwhile(a);
        var first = null;
        FIELDS.forEach(function (f) {
            if (!a.errors[f]) { by(f).removeAttribute('aria-invalid'); return; }
            by(f).setAttribute('aria-invalid', 'true');
            told(by(f + '-hint'), a.errors[f][0], 'err');
            first = first || f;
        });
        suited();
        tell(by('form-hint'), first ? '' : a.why, 'err');
        var task = a.errors.routes && tasks.find(function (t) { return t.select.getAttribute('aria-invalid') === 'true'; });
        (task ? task.select : by(first || 'save')).focus(); // a form that was inert has none
    });
    draw();
})();
