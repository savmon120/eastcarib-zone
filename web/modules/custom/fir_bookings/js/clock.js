/**
 * @file
 * Zulu/local clock. Times marked with data-fir-time follow the selected mode.
 *
 * data-fir-time picks the format: "day" (Sun 27 Dec), "hm" (21:13), "hmz"
 * (21:13z in Zulu, 21:13 in local time), or empty for 27-12-2026 21:13z.
 */
((Drupal, once) => {
  // Same key as the WordPress plugin.
  const KEY = 'cur_ops_time_mode';
  const DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
  const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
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
      day: `${DAYS[d.getUTCDay()]} ${d.getUTCDate()} ${MONTHS[d.getUTCMonth()]}`,
      year: d.getUTCFullYear(),
      hm: iso.slice(11, 16),
      hms: iso.slice(11, 19),
    };
  };

  Drupal.firBookings = { mode: readMode(), parts };

  const renderTimes = (context) => {
    const { mode } = Drupal.firBookings;
    const zulu = mode === 'utc' ? 'z' : '';
    context.querySelectorAll('time[data-fir-time]').forEach((el) => {
      const p = parts(new Date(el.dateTime), mode);
      const formats = {
        day: p.day,
        hm: p.hm,
        hmz: `${p.hm}${zulu}`,
      };
      el.textContent = formats[el.dataset.firTime] ?? `${p.dmy} ${p.hm}${zulu}`;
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
        const date = panel.querySelector('[data-fir-clock-date]');
        const label = panel.querySelector('[data-fir-clock-label]');
        const buttons = panel.querySelectorAll('[data-fir-mode]');
        const render = () => {
          const { mode } = Drupal.firBookings;
          const p = parts(new Date(), mode);
          if (date) {
            time.textContent = `${p.hms}${mode === 'utc' ? 'z' : ''}`;
            date.textContent = `${p.day} ${p.year}`;
          }
          else {
            time.textContent = `${p.dmy} ${p.hms}`;
          }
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
