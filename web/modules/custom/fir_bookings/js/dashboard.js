/**
 * @file
 * Upcoming/past tabs. Without JavaScript both lists are shown.
 */
((Drupal, once) => {
  Drupal.behaviors.firBookingsDashboard = {
    attach(context) {
      once('fir-dashboard', '[data-fir-dashboard]', context).forEach((dashboard) => {
        const tabs = dashboard.querySelectorAll('[data-fir-tab]');
        const show = (name) => {
          tabs.forEach((tab) => {
            const active = tab.dataset.firTab === name;
            tab.classList.toggle('active', active);
            tab.setAttribute('aria-pressed', String(active));
          });
          dashboard.querySelectorAll('[data-fir-panel]').forEach((panel) => {
            panel.hidden = panel.dataset.firPanel !== name;
          });
        };
        tabs.forEach((tab) => tab.addEventListener('click', () => show(tab.dataset.firTab)));
        dashboard.querySelector('[data-fir-tabs]').hidden = false;
        show('upcoming');
      });
    },
  };
})(Drupal, once);
