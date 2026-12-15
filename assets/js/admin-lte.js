/* AdminLTE-style desktop sidebar collapse for existing admin pages.
   Additive only: toggles .lte-collapsed on <body>, remembers choice.
   Mobile sidebar behaviour stays exactly as the pages already implement it. */
(function () {
  'use strict';
  var KEY = 'lte_sidebar_collapsed';
  function apply(collapsed) {
    var body = document.body;
    if (!body) return;
    body.classList.add('lte-body');
    body.classList.toggle('lte-collapsed', !!collapsed);
    var btn = document.getElementById('ltePushBtn');
    if (btn) btn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
    try { localStorage.setItem(KEY, collapsed ? '1' : '0'); } catch (e) {}
  }
  function init() {
    var body = document.body;
    if (!body || !document.getElementById('sidebar')) return;
    body.classList.add('lte-body');
    var saved = null;
    try { saved = localStorage.getItem(KEY); } catch (e) {}
    if (saved === '1') body.classList.add('lte-collapsed');
    var btn = document.getElementById('ltePushBtn');
    if (btn) {
      btn.setAttribute('aria-expanded', body.classList.contains('lte-collapsed') ? 'false' : 'true');
      btn.addEventListener('click', function () {
        apply(!body.classList.contains('lte-collapsed'));
      });
    }
    window.LteAdmin = { toggleSidebar: function () { apply(!body.classList.contains('lte-collapsed')); } };
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();
})();
