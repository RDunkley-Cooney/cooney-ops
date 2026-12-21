// Sizes every .table-fill element to the room left in the window under it, so the page itself does not scroll
// and only the table does (its header row is pinned by CSS). Re-fits on resize and whenever the layout above it changes.
(function () {
  var pending = false;
  function fit() {
    pending = false;
    var els = document.querySelectorAll('.table-fill');
    for (var i = 0; i < els.length; i++) {
      var el = els[i];
      var top = el.getBoundingClientRect().top + (window.pageYOffset || 0);
      var h = window.innerHeight - top - 14;
      // data-fit-below: also leave room for whatever sits under the table (a footnote), so the page itself does not scroll
      if (el.hasAttribute('data-fit-below')) {
        var node = el;
        while (node && node.tagName !== 'MAIN' && node !== document.body) {
          for (var sib = node.nextElementSibling; sib; sib = sib.nextElementSibling) {
            if (sib.tagName === 'SCRIPT' || sib.tagName === 'STYLE' || sib.hidden) continue;
            var cs = window.getComputedStyle(sib);
            if (cs.position === 'fixed' || cs.position === 'absolute') continue;
            h -= sib.offsetHeight + (parseFloat(cs.marginTop) || 0) + (parseFloat(cs.marginBottom) || 0);
          }
          node = node.parentNode;
        }
      }
      el.style.maxHeight = Math.max(160, h) + 'px';
    }
  }
  function schedule() { if (!pending) { pending = true; window.requestAnimationFrame(fit); } }
  window.addEventListener('resize', schedule);
  window.addEventListener('load', schedule);
  document.addEventListener('DOMContentLoaded', schedule);
  if (document.fonts && document.fonts.ready) { document.fonts.ready.then(schedule); }
  if (window.ResizeObserver) { new ResizeObserver(schedule).observe(document.documentElement); }
  if (window.MutationObserver) { new MutationObserver(schedule).observe(document.body, { childList: true, subtree: true }); }
  schedule();
})();

// Hide / show filters: the caret on a report's filter band (header.ui-filters) collapses it and remembers the choice per page.
// Written so it still ends in the clicked state if another script also toggles the band.
(function () {
  var KEY = 'filters-collapsed:' + location.pathname;
  function apply(h, on) { h.classList.toggle('collapsed', on); var b = h.querySelector('.filters-toggle'); if (b) b.title = on ? 'Show filters' : 'Hide filters'; }
  function init() {
    Array.prototype.forEach.call(document.querySelectorAll('header.ui-filters'), function (h) {
      try { if (localStorage.getItem(KEY) === '1') apply(h, true); } catch (e) {}
    });
  }
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('header.ui-filters .filters-toggle'); if (!b) return;
    var h = b.closest('header.ui-filters'), want = !h.classList.contains('collapsed');
    setTimeout(function () { apply(h, want); try { localStorage.setItem(KEY, want ? '1' : '0'); } catch (x) {} }, 0);
  }, true);
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
