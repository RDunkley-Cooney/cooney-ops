/*
 * Shared "Reorder cards" control for every hub page (fuel/telematics/gate/home).
 * Each hub page calls IntranetReorder.init(containerSelector, parentPageKey, saveUrl,
 * orderedKeys) once its cards are in the DOM. orderedKeys is the user's saved order
 * (PageKey strings) computed server-side via get_ordered_child_pages()/
 * get_ordered_top_level_pages() -- this script re-applies that order client-side (cheap
 * insurance against the hand-authored HTML order drifting from the saved order) and then
 * offers a toggle to rearrange and save a new order via includes/save-page-order.php.
 *
 * Every element inside the container that should be treated as a reorderable card must
 * carry data-page-key="<the AppPages.PageKey>".
 */
(function () {
    function injectStyles() {
        if (document.getElementById('intranet-reorder-styles')) {
            return;
        }
        var style = document.createElement('style');
        style.id = 'intranet-reorder-styles';
        style.textContent = [
            '.reorder-bar{margin:14px 0 0;display:flex;align-items:center;gap:10px;flex-wrap:wrap;}',
            '.reorder-toggle-btn,.reorder-save-btn{padding:7px 14px;border-radius:6px;border:1px solid #cfc9ba;background:#fff;font-size:13px;font-family:inherit;cursor:pointer;}',
            '.reorder-toggle-btn:hover,.reorder-save-btn:hover{background:#f4f2ec;}',
            '.reorder-status{font-size:12px;color:#5c6b82;}',
            '.reorder-arrows{display:flex;flex-direction:column;gap:2px;margin-right:6px;}',
            '.reorder-arrow-btn{width:22px;height:18px;font-size:9px;line-height:1;border:1px solid #cfc9ba;background:#fff;border-radius:4px;cursor:pointer;padding:0;}',
            '.reorder-arrow-btn:disabled{opacity:.3;cursor:default;}',
            '.reorder-arrow-btn:not(:disabled):hover{background:#f4f2ec;}'
        ].join('');
        document.head.appendChild(style);
    }

    function cardsOf(container) {
        return Array.prototype.filter.call(container.children, function (el) {
            return el.hasAttribute('data-page-key');
        });
    }

    function applyInitialOrder(container, orderedKeys) {
        if (!orderedKeys || !orderedKeys.length) {
            return;
        }
        var byKey = {};
        cardsOf(container).forEach(function (el) {
            byKey[el.getAttribute('data-page-key')] = el;
        });
        orderedKeys.forEach(function (key) {
            var el = byKey[key];
            if (el) {
                container.appendChild(el);
                delete byKey[key];
            }
        });
        // Anything not in orderedKeys (a brand-new card nobody has sorted yet) just
        // stays appended after the sorted ones, in its original relative order.
        Object.keys(byKey).forEach(function (key) {
            container.appendChild(byKey[key]);
        });
    }

    function init(containerSelector, parentPageKey, saveUrl, orderedKeys) {
        var container = document.querySelector(containerSelector);
        if (!container) {
            return;
        }
        injectStyles();
        applyInitialOrder(container, orderedKeys);

        var bar = document.createElement('div');
        bar.className = 'reorder-bar';
        var toggleBtn = document.createElement('button');
        toggleBtn.type = 'button';
        toggleBtn.className = 'reorder-toggle-btn';
        toggleBtn.textContent = 'Reorder cards';
        bar.appendChild(toggleBtn);
        container.parentNode.insertBefore(bar, container.nextSibling);   // below the cards

        var reordering = false;
        var saveBtn = null;
        var statusEl = null;

        function preventNavWhileReordering(e) {
            if (reordering) {
                e.preventDefault();
            }
        }

        function removeArrows() {
            Array.prototype.forEach.call(container.querySelectorAll('.reorder-arrows'), function (el) {
                el.remove();
            });
        }

        function refreshArrows() {
            removeArrows();
            var cards = cardsOf(container);
            cards.forEach(function (card, i) {
                var arrows = document.createElement('div');
                arrows.className = 'reorder-arrows';

                var up = document.createElement('button');
                up.type = 'button';
                up.className = 'reorder-arrow-btn';
                up.textContent = '▲';
                up.setAttribute('aria-label', 'Move up');
                up.disabled = (i === 0);
                up.addEventListener('click', function (e) {
                    e.preventDefault();
                    e.stopPropagation();
                    var prev = card.previousElementSibling;
                    if (prev) {
                        container.insertBefore(card, prev);
                        refreshArrows();
                    }
                });

                var down = document.createElement('button');
                down.type = 'button';
                down.className = 'reorder-arrow-btn';
                down.textContent = '▼';
                down.setAttribute('aria-label', 'Move down');
                down.disabled = (i === cards.length - 1);
                down.addEventListener('click', function (e) {
                    e.preventDefault();
                    e.stopPropagation();
                    var next = card.nextElementSibling;
                    if (next) {
                        container.insertBefore(next, card);
                        refreshArrows();
                    }
                });

                arrows.appendChild(up);
                arrows.appendChild(down);
                card.insertBefore(arrows, card.firstChild);
                card.addEventListener('click', preventNavWhileReordering);
            });
        }

        function exitUI() {
            removeArrows();
            cardsOf(container).forEach(function (card) {
                card.removeEventListener('click', preventNavWhileReordering);
            });
            if (saveBtn) { saveBtn.remove(); saveBtn = null; }
            if (statusEl) { statusEl.remove(); statusEl = null; }
        }

        toggleBtn.addEventListener('click', function () {
            reordering = !reordering;
            if (reordering) {
                toggleBtn.textContent = 'Done reordering';
                refreshArrows();

                saveBtn = document.createElement('button');
                saveBtn.type = 'button';
                saveBtn.className = 'reorder-save-btn';
                saveBtn.textContent = 'Save order';
                bar.appendChild(saveBtn);

                statusEl = document.createElement('span');
                statusEl.className = 'reorder-status';
                bar.appendChild(statusEl);

                saveBtn.addEventListener('click', function () {
                    var keys = cardsOf(container).map(function (c) {
                        return c.getAttribute('data-page-key');
                    });
                    statusEl.textContent = 'Saving…';
                    var body = 'parent_page_key=' + encodeURIComponent(parentPageKey) + '&' +
                        keys.map(function (k) { return 'page_keys%5B%5D=' + encodeURIComponent(k); }).join('&');
                    fetch(saveUrl, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                        body: body
                    }).then(function (r) { return r.json(); }).then(function (data) {
                        if (data && data.ok) {
                            statusEl.textContent = 'Saved.';
                            reordering = false;
                            toggleBtn.textContent = 'Reorder cards';
                            exitUI();
                        } else {
                            statusEl.textContent = 'Could not save: ' + (data && data.error ? data.error : 'unknown error');
                        }
                    }).catch(function () {
                        statusEl.textContent = 'Could not save (network error).';
                    });
                });
            } else {
                toggleBtn.textContent = 'Reorder cards';
                exitUI();
            }
        });
    }

    window.IntranetReorder = { init: init };
})();
