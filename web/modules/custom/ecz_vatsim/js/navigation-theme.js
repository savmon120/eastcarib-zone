(function (Drupal, drupalSettings) {
  'use strict';

  Drupal.behaviors.eczDefaultAdminNavigationTheme = {
    attach: function () {
      const root = document.documentElement;
      const setting = drupalSettings.defaultAdminNavigation?.enableDarkMode ?? 'auto';

      const applyDarkMode = (enabled) => {
        root.classList.toggle('dark-mode', enabled);
      };

      if (setting === '1' || setting === 1 || setting === 'true' || setting === true) {
        applyDarkMode(true);
      }
      else if (setting === '0' || setting === 0 || setting === 'false' || setting === false) {
        applyDarkMode(false);
      }
      else {
        const media = window.matchMedia('(prefers-color-scheme: dark)');
        applyDarkMode(media.matches);
        if (!root.dataset.defaultAdminNavigationListener) {
          root.dataset.defaultAdminNavigationListener = 'true';
          media.addEventListener('change', (event) => applyDarkMode(event.matches));
        }
      }
    }
  };
})(Drupal, drupalSettings);
