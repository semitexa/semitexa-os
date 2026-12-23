// "Sign in as this user" on a user's card: POST /os/app/users/act {userId, reason, minutes}.
// A refusal is shown in the card; otherwise the whole desktop, not this window, goes on as the user.
(function () {
    'use strict';
    var form = document.querySelector('[data-act-form]');
    if (!form) return;
    var error = form.querySelector('[data-act-error]'), button = form.querySelector('button[type=submit]');
    function csrfToken() {
        var m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]*)/);
        return m ? decodeURIComponent(m[1]) : '';
    }
    function say(text) {
        error.textContent = text;
        error.hidden = text === '';
    }
    form.addEventListener('submit', async function (e) {
        e.preventDefault();
        say('');
        button.disabled = true;
        var values = new FormData(form);
        try {
            var r = await fetch('/os/app/users/act', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': csrfToken() },
                body: JSON.stringify({ userId: form.getAttribute('data-user'), reason: values.get('reason') || '', minutes: Number(values.get('minutes')) || 60 })
            });
            if (r.status === 401) { window.top.location.reload(); return; }
            var d = await r.json().catch(function () { return {}; });
            if (r.ok && d.url) { window.top.location.href = d.url; return; }
            say(d.error || 'Not signed in as this user. Try again.');
        } catch (err) {
            say('No answer from the server. Try again.');
        }
        button.disabled = false;
    });
})();
