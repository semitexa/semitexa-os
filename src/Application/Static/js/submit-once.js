// A form pressed twice is sent once: the first answer gives the session a new id, and the second request
// would come with the one that ended. A press seconds later is meant: the first may have been stopped.
(function () {
    'use strict';
    var sent = new WeakSet();
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (sent.has(form)) { e.preventDefault(); return; }
        sent.add(form);
        setTimeout(function () { sent.delete(form); }, 5000);
    });
})();
