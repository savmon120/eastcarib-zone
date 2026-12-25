/**
 * @file
 * Hides unavailable times and converts local times to UTC on submission.
 */
((Drupal, once, drupalSettings) => {
  // Seconds, set by the server from the booking rules.
  const rule = (name, fallback) => (drupalSettings.firBookings?.[name] ?? fallback) * 1000;

  Drupal.behaviors.firBookingsForm = {
    attach(context) {
      // Drupal attaches behaviors to the form element itself when it is
      // loaded into a dialog, so the context can be the form.
      const selector = '[data-fir-booking-form]';
      const forms =
        context.matches && context.matches(selector)
          ? once('fir-booking-form', context)
          : once('fir-booking-form', selector, context);
      forms.forEach((form) => {
        const utcOnly = 'firUtcOnly' in form.dataset;
        const field = (name) => form.querySelector(`[name="${name}"]`);
        const inputs = {
          start: { date: field('start_date'), time: field('start_time') },
          end: { date: field('end_date'), time: field('end_time') },
        };
        const preview = form.querySelector('[data-fir-preview]');
        const mode = () => (utcOnly ? 'utc' : Drupal.firBookings.mode);
        const parts = (date) => Drupal.firBookings.parts(date, mode());

        // Every legal time, kept so options hidden on first render can return.
        const allOptions = {};
        Object.keys(inputs).forEach((key) => {
          const { time } = inputs[key];
          const empty = Array.from(time.options).filter((option) => option.value === '');
          const values = JSON.parse(time.dataset.firAllTimes || '[]');
          allOptions[key] = [
            ...empty,
            ...values.map((value) => {
              const option = document.createElement('option');
              option.value = value;
              option.textContent = value;
              return option;
            }),
          ];
        });

        // Reads a date and time pair in the given mode.
        const moment = (date, time, inMode) =>
          date && time ? new Date(`${date}T${time}:00${inMode === 'utc' ? 'Z' : ''}`) : null;
        const read = (key) => moment(inputs[key].date.value, inputs[key].time.value, mode());

        // Shows only the times on or after the earliest allowed moment.
        const limit = (key, earliest) => {
          const { date, time } = inputs[key];
          const selected = time.value;
          time.replaceChildren(
            ...allOptions[key]
              .filter((option) => {
                const at = moment(date.value, option.value, mode());
                return !at || !earliest || at >= earliest;
              })
              .map((option) => option.cloneNode(true)),
          );
          time.value = selected;
          if (time.selectedIndex === -1) {
            time.value = '';
          }
        };

        const write = (key, date, inMode) => {
          const p = Drupal.firBookings.parts(date, inMode);
          inputs[key].date.value = p.ymd;
          inputs[key].time.replaceChildren(...allOptions[key].map((option) => option.cloneNode(true)));
          inputs[key].time.value = p.hm;
        };

        const refresh = () => {
          const earliestStart = new Date(Date.now() + rule('minNotice', 7200));
          inputs.start.date.min = parts(earliestStart).ymd;
          limit('start', earliestStart);

          const start = read('start');
          const earliestEnd = new Date((start || earliestStart).getTime() + rule('minLength', 3600));
          const minEndDate = parts(earliestEnd).ymd;
          inputs.end.date.min = minEndDate;
          if ((start || inputs.end.date.value) && inputs.end.date.value < minEndDate) {
            inputs.end.date.value = minEndDate;
          }
          limit('end', earliestEnd);

          const zone = mode() === 'utc' ? Drupal.t('Zulu / UTC') : Drupal.t('Local');
          const labels = {
            start_date: Drupal.t('Start date (@zone)', { '@zone': zone }),
            start_time: Drupal.t('Start time (@zone)', { '@zone': zone }),
            end_date: Drupal.t('End date (@zone)', { '@zone': zone }),
            end_time: Drupal.t('End time (@zone)', { '@zone': zone }),
          };
          Object.entries(labels).forEach(([name, text]) => {
            const label = form.querySelector(`label[for="${field(name).id}"]`);
            if (label) {
              label.textContent = text;
            }
          });

          if (preview) {
            const end = read('end');
            const show = (date) => {
              if (!date) {
                return '--';
              }
              const p = Drupal.firBookings.parts(date, 'utc');
              return `${p.dmy} ${p.hm}z`;
            };
            preview.hidden = !start && !end;
            preview.textContent = Drupal.t('Will be stored as (UTC): @start to @end', {
              '@start': show(start),
              '@end': show(end),
            });
          }
        };

        // The server always renders UTC, for example after a validation error.
        if (mode() === 'local') {
          Object.keys(inputs).forEach((key) => {
            const date = moment(inputs[key].date.value, inputs[key].time.value, 'utc');
            if (date) {
              write(key, date, 'local');
            }
          });
        }

        form.addEventListener('change', refresh);
        document.addEventListener('firBookingsMode', refresh);
        form.addEventListener('submit', () => {
          if (mode() === 'local') {
            const dates = { start: read('start'), end: read('end') };
            Object.keys(dates).forEach((key) => {
              if (dates[key]) {
                write(key, dates[key], 'utc');
              }
            });
          }
        });
        refresh();
      });
    },
  };
})(Drupal, once, drupalSettings);
