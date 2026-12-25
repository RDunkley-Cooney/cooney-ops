// Sortable headers for a table drawn by PHP: add class "js-sort" to the table and load this file.
// Click a header: ascending, descending, then the page's own order again. A cell's data-s is used instead of its text (dates, results).
// A column where every value starts with a number sorts by number; data-t="text" on the header sorts it as text (clause 34.2 before 34.10).
// Header rows after the first (totals) and body rows with class "keep" stay where they are.
(function () {
  "use strict";
  function val(tr, i) { var c = tr.cells[i]; if (!c) return ""; var s = c.getAttribute("data-s"); return (s !== null ? s : c.textContent).trim(); }
  function num(s) { var m = /^(-?)\$?(-?[\d,]*\.?\d+)/.exec(s); return m ? parseFloat(m[1] + m[2].replace(/,/g, "")) : NaN; }
  Array.prototype.forEach.call(document.querySelectorAll("table.js-sort"), function (t) {
    var body = t.tBodies[0], head = t.tHead && t.tHead.rows[0]; if (!body || !head) return;
    var rows = Array.prototype.filter.call(body.rows, function (r) { return !r.classList.contains("keep"); }), keep = Array.prototype.filter.call(body.rows, function (r) { return r.classList.contains("keep"); });
    if (rows.length < 2) return;
    var col = -1, dir = 0;
    function sort(i) {
      if (col !== i) { col = i; dir = 1; } else dir = dir === 1 ? -1 : dir === -1 ? 0 : 1;
      var list = rows.slice();
      if (dir) {
        var asNum = head.cells[i].getAttribute("data-t") !== "text" && rows.every(function (r) { var v = val(r, i); return v === "" || !isNaN(num(v)); });
        list = rows.map(function (r, n) { return { r: r, n: n, v: val(r, i) }; }).sort(function (a, b) {
          if (a.v === "" || b.v === "") return a.v === b.v ? a.n - b.n : a.v === "" ? 1 : -1;   // blanks last either way
          return ((asNum ? num(a.v) - num(b.v) : a.v.localeCompare(b.v, undefined, { numeric: true, sensitivity: "base" })) * dir) || a.n - b.n;
        }).map(function (x) { return x.r; });
      }
      list.concat(keep).forEach(function (r) { body.appendChild(r); });
      Array.prototype.forEach.call(head.cells, function (th, n) { var on = dir !== 0 && n === i; th.classList.toggle("sorted", on); th.classList.toggle("asc", on && dir === 1); if (on) th.setAttribute("aria-sort", dir === 1 ? "ascending" : "descending"); else th.removeAttribute("aria-sort"); });
    }
    Array.prototype.forEach.call(head.cells, function (th, i) {
      if (!th.textContent.trim()) return;
      th.classList.add("sortable"); th.tabIndex = 0; if (!th.title) th.title = "Sort";
      th.addEventListener("click", function () { sort(i); });
      th.addEventListener("keydown", function (e) { if (e.key === "Enter" || e.key === " ") { e.preventDefault(); sort(i); } });
    });
  });
})();
