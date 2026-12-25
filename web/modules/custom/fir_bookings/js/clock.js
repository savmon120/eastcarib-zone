/**
 * @file
 * Zulu/local clock. Times marked with data-fir-time follow the selected mode.
 */
((Drupal, once) => {
  // Same key as the WordPress plugin.
  const KEY = 'cur_ops_time_mode';
  const pad = (n) => String(n).padStart(2, '0');

  const readMode = () => {
    try {
      return localStorage.getItem(KEY) === 'local' ? 'local' : 'utc';
    } catch (e) {
      return 'utc';
    }
  };

  /**
   * Splits a Date into zero-padded parts, in UTC or local time.
   */
  const parts = (date, mode) => {
    const d =
      mode === 'utc'
        ? date
        : new Date(date.getTime() - date.getTimezoneOffset() * 60000);
    const iso = d.toISOString();
    return {
      ymd: iso.slice(0, 10),
      dmy: `${pad(d.getUTCDate())}-${pad(d.getUTCMonth() + 1)}-${d.getUTCFullYear()}`,
      hm: iso.slice(11, 16),
      hms: iso.slice(11, 19),
    };
  };

  Drupal.firBookings = { mode: readMode(), parts };

  const renderTimes = (context) => {
    const { mode } = Drupal.firBookings;
    context.querySelectorAll('time[data-fir-time]').forEach((el) => {
      const p = parts(new Date(el.dateTime), mode);
      el.textContent = `${p.dmy} ${p.hm}${mode === 'utc' ? 'z' : ''}`;
    });
  };

  const setMode = (mode) => {
    Drupal.firBookings.mode = mode;
    try {
      localStorage.setItem(KEY, mode);
    } catch (e) {
      // Storage is blocked; the choice lasts for this page only.
    }
    renderTimes(document);
    document.dispatchEvent(new CustomEvent('firBookingsMode'));
  };

  Drupal.behaviors.firBookingsClock = {
    attach(context) {
      once('fir-clock', '[data-fir-clock]', context).forEach((panel) => {
        const time = panel.querySelector('[data-fir-clock-time]');
        const label = panel.querySelector('[data-fir-clock-label]');
        const buttons = panel.querySelectorAll('[data-fir-mode]');
        const render = () => {
          const { mode } = Drupal.firBookings;
          const p = parts(new Date(), mode);
          time.textContent = `${p.dmy} ${p.hms}`;
          label.textContent =
            mode === 'utc'
              ? Drupal.t('Zulu (UTC)')
              : Intl.DateTimeFormat().resolvedOptions().timeZone || Drupal.t('Local');
          buttons.forEach((button) => {
            const active = button.dataset.firMode === mode;
            button.classList.toggle('active', active);
            button.setAttribute('aria-pressed', String(active));
          });
        };
        buttons.forEach((button) =>
          button.addEventListener('click', () => setMode(button.dataset.firMode)),
        );
        document.addEventListener('firBookingsMode', render);
        render();
        setInterval(render, 1000);
      });
      renderTimes(context.querySelectorAll ? context : document);
    },
  };
})(Drupal, once);
