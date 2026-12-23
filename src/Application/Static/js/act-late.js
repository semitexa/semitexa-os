// A one-time link that came too late (OsActBanner): said once, in a dialog over the desktop.
(function () {
    'use strict';
    var dialog = document.querySelector('[data-act-late]');
    if (!dialog) return;
    dialog.showModal();
    window.history.replaceState(null, '', window.location.pathname);
})();
