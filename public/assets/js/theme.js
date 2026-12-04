// FitSmart light/dark theme switch. The theme is applied before paint by a tiny
// inline script in <head>; this file only wires up the toggle buttons.
(function () {
  var KEY = 'fs-theme';
  function current() { return document.documentElement.dataset.theme === 'dark' ? 'dark' : 'light'; }
  function apply(t) {
    document.documentElement.dataset.theme = t;
    try { localStorage.setItem(KEY, t); } catch (e) {}
    document.querySelectorAll('[data-theme-toggle]').forEach(function (b) {
      b.setAttribute('aria-label', t === 'dark' ? 'Switch to light theme' : 'Switch to dark theme');
      b.setAttribute('title', t === 'dark' ? 'Light theme' : 'Dark theme');
    });
    document.dispatchEvent(new CustomEvent('fs-themechange', { detail: t }));
  }
  document.addEventListener('click', function (e) {
    var b = e.target.closest ? e.target.closest('[data-theme-toggle]') : null;
    if (!b) return;
    e.preventDefault();
    apply(current() === 'dark' ? 'light' : 'dark');
  });
  document.addEventListener('DOMContentLoaded', function () { apply(current()); });
})();
