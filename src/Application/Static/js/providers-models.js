// The models of a provider in the form of a connection (providers-app.js): asked for once there is a key, and shown to choose from. What is saved stays
// what stands in the field of names: the list marks it there, and a name may be typed as well. The names and titles are the provider's words: text, never markup.
window.OsProviderModels = function (o) {
    'use strict';
    var by = function (id) { return document.getElementById(id); };
    var box = by('model-list'), rows = by('model-rows'), find = by('model-find'), nothing = by('model-nothing'), hint = by('model-hint'), again = by('model-again');
    var MANY = 8, shown = [], turn = 0; // an answer that comes after another question, or after the form was left, is nobody's
    var isAsked = false, isAsking = false, isTyped = false, meant = '';

    function el(tag, cls, text) { var e = document.createElement(tag); if (cls) e.className = cls; if (text !== undefined) e.textContent = text; return e; }
    function input(type, act) { var i = el('input'); i.type = type; i.addEventListener('input', act); return i; }
    // As if it was typed: the form hears of it, and what was said of the names before is said no more.
    function write(names) { o.field.value = names.join('\n'); o.field.dispatchEvent(new Event('input')); }

    function row(m) {
        var li = el('li'), one = el('label', 'one'), main = el('label', 'main');
        var isMine = function (name) { return name !== m.name; };
        var check = input('checkbox', function () { write(o.names().filter(isMine).concat(check.checked ? m.name : [])); });
        var first = input('radio', function () { write([m.name].concat(o.names().filter(isMine))); });
        first.name = 'model-main'; first.setAttribute('aria-label', o.say('model-main') + ': ' + (m.title || m.name));
        one.append(check, el('span', '', m.title || m.name));
        if (m.title) one.append(el('code', '', m.name));
        main.append(first, o.say('model-main'));
        li.append(one, main);
        rows.append(li);
        return { li: li, check: check, first: first, main: main, name: m.name, text: (m.title + ' ' + m.name).toLowerCase() };
    }
    // As the field has it now, whoever wrote there.
    function mark() {
        var names = o.names();
        shown.forEach(function (r) { var at = names.indexOf(r.name); r.check.checked = at >= 0; r.main.hidden = at < 0; r.first.checked = at === 0; });
    }
    function sift() {
        var text = find.value.trim().toLowerCase(), left = 0;
        shown.forEach(function (r) { r.li.hidden = r.text.indexOf(text) < 0; if (!r.li.hidden) left++; });
        nothing.hidden = left > 0;
    }
    function empty() { turn++; isAsked = isAsking = isTyped = false; shown = []; rows.replaceChildren(); find.value = ''; box.hidden = true; }
    // The button is there as long as there may be something to ask. Whoever pressed it is not left nowhere when it goes.
    function offer(on) {
        var isAt = document.activeElement === again;
        again.hidden = !on;
        if (isAt && !on) (box.hidden ? o.field : find.hidden ? rows.querySelector('input') : find).focus();
    }

    // A key goes by itself only where it was typed for: with another provider chosen since, or another address, it takes the button.
    function place() { return by('provider').value + ' ' + by('address').value.trim(); }
    function isMeant(question) { return question.apiKey === '' || meant === place(); }

    async function ask(isPressed) {
        if (isPressed) meant = place();
        var isOffered = !again.hidden, question = stale();
        if (typeof question === 'string') return;
        if (!isMeant(question)) { o.tell(hint, hint.textContent); return; }
        var mine = turn;
        isAsked = isAsking = true;
        offer(isOffered); // a form that opens with a list on its way does not show the button for a moment
        o.tell(hint, o.say('models-asking'));
        var isMine = function () { return mine === turn; };
        var a = await o.send('/os/app/providers/models', question, isMine);
        if (!isMine()) return;
        isAsking = false;
        var list = a.ok && a.models || [], wrong = Object.values(a.errors)[0];
        if (a.listed) o.meanwhile(a);
        if (a.listed && !wrong) { stale(); return; } // changed from elsewhere, which the form says; it can be asked again as it is now
        shown = list.map(row);
        box.hidden = !list.length; find.hidden = list.length <= MANY;
        mark(); sift(); offer(!list.length);
        o.tell(hint, list.length ? o.say('models-listed', { count: list.length })
            : !a.ok ? o.say('models-not-got', { why: wrong ? wrong[0] : a.why })
            : o.say(a.models ? 'models-none' : 'models-no-list'), a.ok ? '' : 'err');
    }

    // What it is asked with is being changed: the list was of something else. Gives back what may be asked now.
    function stale() {
        var question = o.question(), isText = typeof question === 'string';
        empty(); offer(!isText);
        o.told(hint, isText ? question : isMeant(question) ? '' : o.say('models-key-of-another'));
        return question;
    }
    // A key is another one when it takes the place of all that stood there: one that is mended, brought back by undo or filled in by the browser is not.
    by('apiKey').addEventListener('beforeinput', function (e) {
        if (e.inputType.indexOf('insert') === 0 && this.selectionStart === 0 && this.selectionEnd === this.value.length) meant = place();
    });
    ['provider', 'apiKey', 'address'].forEach(function (id) {
        by(id).addEventListener('input', function () { stale(); isTyped = true; });
        by(id).addEventListener('change', function () { if (!isAsked) ask(); });
        // A key that was taken out and typed again is no change to the browser.
        by(id).addEventListener('blur', function () { if (isTyped && !isAsked) ask(); });
    });
    by('apiKey').addEventListener('paste', function () { setTimeout(function () { if (!isAsked) ask(); }); });
    find.addEventListener('input', sift);
    find.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); }); // it looks for a model, and saves nothing
    again.addEventListener('click', function () { if (!isAsking) ask(true); });

    return { ask: ask, stale: stale, mark: mark, leave: function () { empty(); offer(false); meant = ''; } };
};
