// An application waits for an answer (agent-request.html.twig): asked over the desktop.
(function () {
    'use strict';
    var dialog = document.querySelector('[data-agent-request]');
    if (!dialog) return;
    var deny = dialog.querySelector('[data-agent-deny]');
    // Escape is an answer too: the server hears No, rather than keeps the question.
    dialog.addEventListener('cancel', function (event) {
        if (!deny) return;
        event.preventDefault();
        deny.click();
    });
    dialog.showModal();
})();
