/* Keep one complete editor snapshot below PHP's input-variable limit. */
(function () {
  'use strict';
  // formdata runs after the rich-text submit handlers have synchronized their textareas.
  // Capture also covers implementations where this event does not bubble.
  document.addEventListener('formdata', function (event) {
    var form = event.target;
    if (!form.matches || !form.matches('form[data-tour-editor]')) return;
    var data = event.formData, pairs = Array.from(data.entries());
    // Media uploads use their own endpoint. Leave an unexpected file form untouched.
    if (pairs.some(function (pair) { return typeof pair[1] !== 'string'; })) return;
    var payload = JSON.stringify(pairs);
    var envelope = ['csrf', 'action', 'id', 'subcamp_id', 'ui', 'tour_complete'];
    Array.from(data.keys()).forEach(function (key) { if (envelope.indexOf(key) === -1) data.delete(key); });
    data.set('tour_payload', payload);
  }, true);
})();
