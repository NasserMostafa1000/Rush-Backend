/* Rush Ask AI — floating drawer open/close (Filament SPA safe). */
(function (RA) {
  'use strict';

  function bindDrawer() {
    const fab = document.querySelector('[data-ra-toggle]');
    const drawer = document.getElementById('ra-drawer');
    const overlay = document.querySelector('[data-ra-overlay]');
    if (!fab || !drawer || fab.dataset.bound) return;
    fab.dataset.bound = '1';

    const open = () => {
      drawer.hidden = false;
      if (overlay) overlay.hidden = false;
      requestAnimationFrame(() => {
        drawer.classList.add('is-open');
        overlay?.classList.add('is-open');
        fab.setAttribute('aria-expanded', 'true');
        fab.classList.add('is-open');
        drawer.querySelector('.ra-input')?.focus();
        drawer.dispatchEvent(new CustomEvent('ra:opened'));
      });
    };
    const close = () => {
      drawer.classList.remove('is-open');
      overlay?.classList.remove('is-open');
      fab.setAttribute('aria-expanded', 'false');
      fab.classList.remove('is-open');
      setTimeout(() => {
        drawer.hidden = true;
        if (overlay) overlay.hidden = true;
      }, 220);
    };
    const toggle = () => (drawer.classList.contains('is-open') ? close() : open());

    fab.addEventListener('click', toggle);
    overlay?.addEventListener('click', close);
    drawer.querySelector('[data-ra-close]')?.addEventListener('click', close);
    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' && drawer.classList.contains('is-open')) close();
    });
  }

  if (!RA.drawerBooted) {
    RA.drawerBooted = true;
    document.addEventListener('DOMContentLoaded', bindDrawer);
    document.addEventListener('livewire:navigated', bindDrawer);
  }
  bindDrawer();
})(window.RushAgent = window.RushAgent || {});
