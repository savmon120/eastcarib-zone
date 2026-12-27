/**
 * @file
 * Groups the schedule by day in the clock's time zone, and shows the next
 * seven days with a button for later bookings.
 *
 * Without JavaScript the server's grouping by UTC date is shown in full.
 */
((Drupal, once) => {
  const DAYS_SHOWN = 7;
  const DAY = 86400000;
  const WEEKDAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
  const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

  /**
   * Builds a day heading.
   */
  const heading = (label, count) => {
    const h = document.createElement('h4');
    h.className = 'fir-day';
    h.tabIndex = -1;
    const name = document.createElement('span');
    name.className = 'fir-day__label';
    name.textContent = label;
    const number = document.createElement('span');
    number.className = 'fir-day__count';
    number.textContent = Drupal.formatPlural(count, '1 booking', '@count bookings');
    h.append(name, number);
    return h;
  };

  Drupal.behaviors.firBookingsSchedule = {
    attach(context) {
      once('fir-days', '[data-fir-days]', context).forEach((list) => {
        const more = list.parentElement.querySelector('[data-fir-more]');
        const rows = Array.from(list.querySelectorAll('[data-fir-start]'));
        let expanded = false;

        const render = () => {
          const { mode, parts } = Drupal.firBookings;
          const now = Date.now();
          const today = parts(new Date(now), mode).ymd;
          const tomorrow = parts(new Date(now + DAY), mode).ymd;
          const cutoff = parts(new Date(now + DAYS_SHOWN * DAY), mode).ymd;

          // Rows are sorted by start, so days come out in order.
          const days = new Map();
          rows.forEach((row) => {
            const key = parts(new Date(Number(row.dataset.firStart) * 1000), mode).ymd;
            if (!days.has(key)) {
              days.set(key, []);
            }
            days.get(key).push(row);
          });

          const children = [];
          let later = 0;
          let firstLater = null;
          days.forEach((dayRows, key) => {
            const date = new Date(`${key}T00:00:00Z`);
            let label = `${WEEKDAYS[date.getUTCDay()]} ${date.getUTCDate()} ${MONTHS[date.getUTCMonth()]}`;
            if (key === today) {
              label = Drupal.t('Today');
            }
            else if (key === tomorrow) {
              label = Drupal.t('Tomorrow');
            }
            const h = heading(label, dayRows.length);
            const hide = key >= cutoff;
            if (hide) {
              later += dayRows.length;
              firstLater = firstLater || h;
            }
            h.hidden = hide && !expanded;
            dayRows.forEach((row) => {
              row.hidden = hide && !expanded;
            });
            children.push(h, ...dayRows);
          });
          list.replaceChildren(...children);

          more.hidden = expanded || later === 0;
          more.textContent = Drupal.formatPlural(later, 'Show 1 later booking', 'Show @count later bookings');
          return firstLater;
        };

        more.addEventListener('click', () => {
          expanded = true;
          // The button disappears, so move focus to the first day it revealed.
          const first = render();
          if (first) {
            first.focus();
          }
        });
        document.addEventListener('firBookingsMode', render);
        render();
      });
    },
  };
})(Drupal, once);
