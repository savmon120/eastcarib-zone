/**
 * @file
 * Upcoming/past tabs, and the countdown to the next session.
 *
 * Without JavaScript both lists are shown and the countdown is left out.
 */
((Drupal, once) => {
  /**
   * Describes the time until a session starts, or how long it has left.
   */
  const describe = (start, end, now) => {
    if (now >= end) {
      return Drupal.t('Ended');
    }
    const ahead = now < start;
    const minutes = Math.max(1, Math.ceil(((ahead ? start : end) - now) / 60));
    const days = Math.floor(minutes / 1440);
    const hours = Math.floor(minutes / 60);
    const rest = minutes % 60;
    let span;
    if (days >= 2) {
      span = Drupal.t('@days days', { '@days': days });
    }
    else if (minutes >= 60) {
      span = rest
        ? Drupal.t('@hours h @minutes min', { '@hours': hours, '@minutes': rest })
        : Drupal.t('@hours h', { '@hours': hours });
    }
    else {
      span = Drupal.t('@minutes min', { '@minutes': minutes });
    }
    return ahead
      ? Drupal.t('Starts in @span', { '@span': span })
      : Drupal.t('Live now, @span left', { '@span': span });
  };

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
        if (tabs.length) {
          dashboard.querySelector('[data-fir-tabs]').hidden = false;
          show('upcoming');
        }

        const countdown = dashboard.querySelector('[data-fir-countdown]');
        if (countdown) {
          const start = Number(countdown.dataset.start);
          const end = Number(countdown.dataset.end);
          const update = () => {
            const now = Date.now() / 1000;
            countdown.textContent = describe(start, end, now);
            countdown.classList.toggle('is-live', now >= start && now < end);
          };
          update();
          setInterval(update, 30000);
        }
      });
    },
  };
})(Drupal, once);
