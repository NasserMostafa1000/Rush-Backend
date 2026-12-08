/* Rush AI agent — mounts the page (also after Filament's SPA navigation). */
(function (RA) {
  'use strict';
  function mount() {
    document.querySelectorAll('[data-rush-agent]:not([data-mounted])').forEach((root) => {
      root.dataset.mounted = '1';
      const chat = new RA.Chat(root);
      chat.voice = new RA.Voice(chat);
    });
  }
  if (!RA.booted) {
    RA.booted = true;
    document.addEventListener('livewire:navigated', mount);
    document.addEventListener('DOMContentLoaded', mount);
  }
  mount();
})(window.RushAgent = window.RushAgent || {});
