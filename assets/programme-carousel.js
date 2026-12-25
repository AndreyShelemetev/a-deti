/* Programme cards and the presentation of one selected day; no gallery or booking state is shared. */
(function () {
  'use strict';
  document.querySelectorAll('[data-programme-carousel]').forEach(function (root) {
    var track = root.querySelector('[data-programme-track]');
    var controls = root.querySelector('[data-programme-controls]');
    var previous = root.querySelector('[data-programme-prev]');
    var next = root.querySelector('[data-programme-next]');
    if (!track || !controls || !previous || !next) return;
    controls.hidden = false;
    function updateEdges() {
      var end = Math.max(0, track.scrollWidth - track.clientWidth);
      previous.disabled = track.scrollLeft <= 2;
      next.disabled = track.scrollLeft >= end - 2;
      controls.hidden = end <= 2;
    }
    function move(direction) {
      var card = track.firstElementChild;
      if (!card) return;
      var gap = parseFloat(window.getComputedStyle(track).columnGap) || 16;
      var step = card.getBoundingClientRect().width + gap;
      var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
      if (typeof track.scrollBy === 'function') track.scrollBy({left: direction * step, behavior: reduce ? 'auto' : 'smooth'});
      else track.scrollLeft += direction * step;
      updateEdges();
    }
    previous.addEventListener('click', function () { move(-1); });
    next.addEventListener('click', function () { move(1); });
    track.addEventListener('scroll', updateEdges, {passive: true});
    track.addEventListener('keydown', function (event) {
      // Links inside a card retain their normal keyboard behaviour.
      if (event.target !== track || event.altKey || event.ctrlKey || event.metaKey) return;
      if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
        event.preventDefault(); move(event.key === 'ArrowLeft' ? -1 : 1);
      }
    });
    window.addEventListener('resize', updateEdges, {passive: true});
    if (typeof ResizeObserver !== 'undefined') new ResizeObserver(updateEdges).observe(track);
    updateEdges();

    var dialog = root.querySelector('[data-programme-dialog]');
    var data = root.querySelector('[data-programme-data]');
    if (!dialog || !data || typeof dialog.showModal !== 'function') return;
    var days;
    try { days = JSON.parse(data.textContent); } catch (error) { return; }
    if (!Array.isArray(days)) return;
    var image = dialog.querySelector('[data-programme-image]');
    var title = dialog.querySelector('[data-programme-title]');
    var count = dialog.querySelector('[data-programme-count]');
    var original = dialog.querySelector('[data-programme-original]');
    var close = dialog.querySelector('[data-programme-close]');
    var imagePrevious = dialog.querySelector('[data-programme-image-prev]');
    var imageNext = dialog.querySelector('[data-programme-image-next]');
    if (!image || !title || !count || !original || !close || !imagePrevious || !imageNext) return;
    var activeDay = null, activeImage = 0, lastFocus = null, wasLocked = false;
    function showImage(index) {
      if (!activeDay) return;
      activeImage = Math.max(0, Math.min(index, activeDay.images.length - 1));
      image.src = activeDay.images[activeImage];
      image.alt = activeDay.title + ' — подробная программа, изображение ' + (activeImage + 1);
      title.textContent = activeDay.title;
      count.textContent = 'Изображение ' + (activeImage + 1) + ' из ' + activeDay.images.length;
      original.href = activeDay.images[activeImage];
      imagePrevious.hidden = imageNext.hidden = activeDay.images.length < 2;
      imagePrevious.disabled = activeImage === 0;
      imageNext.disabled = activeImage === activeDay.images.length - 1;
    }
    root.querySelectorAll('[data-programme-day]').forEach(function (link) {
      link.addEventListener('click', function (event) {
        if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button > 0) return;
        var day = days[Number(link.getAttribute('data-programme-day'))];
        if (!day || !Array.isArray(day.images) || !day.images.length) return;
        event.preventDefault();
        activeDay = day; lastFocus = link;
        showImage(0);
        wasLocked = document.body.classList.contains('modal-open');
        dialog.showModal();
        document.body.classList.add('modal-open');
      });
    });
    close.addEventListener('click', function () { dialog.close(); });
    imagePrevious.addEventListener('click', function () { showImage(activeImage - 1); });
    imageNext.addEventListener('click', function () { showImage(activeImage + 1); });
    dialog.addEventListener('keydown', function (event) {
      if (event.altKey || event.ctrlKey || event.metaKey) return;
      if (event.key === 'Escape') { event.preventDefault(); dialog.close(); }
      if (event.key === 'ArrowLeft') { event.preventDefault(); showImage(activeImage - 1); }
      if (event.key === 'ArrowRight') { event.preventDefault(); showImage(activeImage + 1); }
    });
    dialog.addEventListener('click', function (event) {
      if (event.target !== dialog) return;
      var bounds = dialog.getBoundingClientRect();
      if (event.clientX < bounds.left || event.clientX > bounds.right || event.clientY < bounds.top || event.clientY > bounds.bottom) dialog.close();
    });
    dialog.addEventListener('close', function () {
      if (!wasLocked && !document.querySelector('dialog[open]')) document.body.classList.remove('modal-open');
      if (lastFocus && lastFocus.isConnected) lastFocus.focus({preventScroll: true});
      activeDay = null;
    });
  });
}());
