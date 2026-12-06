(function () {
  const root = document.documentElement;
  const toggles = document.querySelectorAll('[id="theme-toggle"], [data-theme-toggle]');

  const applyTheme = (theme, persist = true) => {
    root.setAttribute('data-theme', theme);
    if (persist) {
      try {
        localStorage.setItem('theme', theme);
      }
      catch (error) {
        // Theme switching still works if storage is unavailable.
      }
    }

    toggles.forEach((toggle) => {
      toggle.setAttribute('aria-pressed', theme === 'dark' ? 'true' : 'false');
      toggle.setAttribute('aria-label', theme === 'dark' ? 'Switch to light mode' : 'Switch to dark mode');
    });

    window.dispatchEvent(new CustomEvent('theme:change', { detail: theme }));
  };

  let saved = null;
  try {
    saved = localStorage.getItem('theme');
  }
  catch (error) {
    saved = null;
  }

  const initial = saved === 'light' || saved === 'dark'
    ? saved
    : (root.getAttribute('data-theme') === 'light' ? 'light' : 'dark');

  applyTheme(initial, false);

  toggles.forEach((toggle) => {
    toggle.addEventListener('click', () => {
      const current = root.getAttribute('data-theme') || 'dark';
      applyTheme(current === 'light' ? 'dark' : 'light');
    });
  });
})();
