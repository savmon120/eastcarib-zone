(function (Drupal, drupalSettings) {
    'use strict';

    Drupal.behaviors.eczLiveOperations = {
        attach: function (context, settings) {
            const liveList = context.querySelector('#live-controllers-list');
            const bookingsList = context.querySelector('#booked-controllers-list');
            const inboundsList = context.querySelector('#live-inbounds-list');
            const outboundsList = context.querySelector('#live-outbounds-list');

            const wrapper = context.querySelector('.live-operations-card') || context.querySelector('.live-flights-card');
            if (!wrapper || wrapper.dataset.initialized) {
                return;
            }
            wrapper.dataset.initialized = 'true';

            const feedUrl = '/api/vatsim/live';
            const refreshRate = 60 * 1000;

            // Small screens show the first few flights of each list, with a button for
            // the rest. The CSS does the hiding (components/_live-flights.scss).
            const collapsedRows = 5;

            function updateFlightToggle(list, total, label) {
                const section = list.closest('.flight-section');
                if (!section) {
                    return;
                }
                let button = section.querySelector('.flight-toggle');
                if (!button) {
                    button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'flight-toggle';
                    button.setAttribute('aria-controls', list.id);
                    button.setAttribute('aria-expanded', 'false');
                    button.addEventListener('click', () => {
                        const expanded = section.classList.toggle('is-expanded');
                        button.setAttribute('aria-expanded', String(expanded));
                        button.textContent = expanded ? button.dataset.less : button.dataset.more;
                        if (!expanded && section.getBoundingClientRect().top < 0) {
                            section.scrollIntoView({ block: 'start' });
                        }
                    });
                    section.appendChild(button);
                }
                button.dataset.more = Drupal.t('Show all @count @label', { '@count': total, '@label': label });
                button.dataset.less = Drupal.t('Show fewer');
                button.hidden = total <= collapsedRows;
                button.textContent = section.classList.contains('is-expanded') ? button.dataset.less : button.dataset.more;
            }

            // Names, callsigns and flight plans are typed in by VATSIM users.
            const esc = (value) => Drupal.checkPlain(String(value ?? ''));

            async function fetchBookings() {
                if (!bookingsList) {
                    return;
                }

                try {
                    const response = await fetch(Drupal.url('api/fir-bookings/upcoming'), { cache: 'no-store' });
                    if (!response.ok) throw new Error('Booking response was not ok');
                    const data = await response.json();
                    if (!Array.isArray(data.bookings)) throw new Error('Invalid booking response');

                    bookingsList.replaceChildren();
                    if (data.bookings.length === 0) {
                        const empty = document.createElement('li');
                        empty.className = 'ops-booking-empty';
                        empty.innerHTML = `
                            <span class="ops-booking-empty-title">${esc(Drupal.t('No upcoming bookings'))}</span>
                            <span>${esc(Drupal.t('Check back soon for scheduled ATC.'))}</span>
                        `;
                        bookingsList.appendChild(empty);
                    }

                    const dateFormat = new Intl.DateTimeFormat('en-GB', {
                        timeZone: 'UTC', day: 'numeric', month: 'short', year: 'numeric'
                    });
                    const timeFormat = new Intl.DateTimeFormat('en-GB', {
                        timeZone: 'UTC', hour: '2-digit', minute: '2-digit', hourCycle: 'h23'
                    });
                    data.bookings.forEach(booking => {
                        const li = document.createElement('li');
                        const start = new Date(booking.start * 1000);
                        const end = new Date(booking.end * 1000);
                        const startDate = dateFormat.format(start);
                        const endDate = dateFormat.format(end);
                        const dates = startDate === endDate ? startDate : `${startDate} – ${endDate}`;
                        li.className = 'ops-booking';
                        li.innerHTML = `
                            <div class="ops-booking-heading">
                                <span class="ops-booking-station">${esc(booking.callsign)}</span>
                                <span class="ops-booking-controller">${esc(booking.controller)}</span>
                            </div>
                            <div class="ops-booking-date">${esc(dates)}</div>
                            <div class="ops-booking-time">
                                <time datetime="${esc(start.toISOString())}">${esc(timeFormat.format(start))}</time>
                                <span aria-hidden="true">–</span>
                                <span class="visually-hidden">${esc(Drupal.t('to'))}</span>
                                <time datetime="${esc(end.toISOString())}">${esc(timeFormat.format(end))}</time>
                                <span class="ops-booking-zone">UTC</span>
                            </div>
                        `;
                        bookingsList.appendChild(li);
                    });

                    const footer = document.createElement('li');
                    footer.className = 'ops-booking-footer';
                    footer.innerHTML = `<a href="${esc(Drupal.url('controller-schedule'))}">${esc(Drupal.t('View full schedule'))} <span aria-hidden="true">→</span></a>`;
                    bookingsList.appendChild(footer);
                } catch (error) {
                    const message = document.createElement('li');
                    message.className = 'ops-error';
                    message.textContent = Drupal.t('Unable to load upcoming bookings.');
                    bookingsList.replaceChildren(message);
                    console.error('Error fetching bookings:', error);
                }
            }

            async function fetchVatsimData() {
                try {
                    const response = await fetch(feedUrl);
                    if (!response.ok) throw new Error("Network response was not ok");
                    const data = await response.json();

                    if (liveList) {
                        liveList.innerHTML = '';
                        if (!data.controllers || data.controllers.length === 0) {
                            liveList.innerHTML = '<li class="ops-empty">No controllers currently online.</li>';
                        } else {
                            data.controllers.forEach(controller => {
                                const li = document.createElement('li');
                                li.innerHTML = `
                                    <div class="ops-controller-info">
                                        <span class="ops-station">${esc(controller.callsign)}</span>
                                        <span class="ops-name">${esc(controller.name)}</span>
                                    </div>
                                    <span class="ops-freq">${esc(controller.frequency)}</span>
                                `;
                                liveList.appendChild(li);
                            });
                        }
                    }

                    if (inboundsList) {
                        inboundsList.innerHTML = '';
                        if (!data.inbounds || data.inbounds.length === 0) {
                            inboundsList.innerHTML = '<li class="flight-empty">No inbound flights tracked.</li>';
                        } else {
                            data.inbounds.forEach(pilot => {
                                const li = document.createElement('li');
                                li.innerHTML = `
                                    <span class="f-callsign">${esc(pilot.callsign)}</span>
                                    <span class="f-pilot hide-mobile">${esc(pilot.name)}</span>
                                    <span class="f-acft hide-mobile">${esc(pilot.aircraft)}</span>
                                    <span class="f-dep">${esc(pilot.departure)}</span>
                                    <span class="f-arr">${esc(pilot.arrival)}</span>
                                `;
                                inboundsList.appendChild(li);
                            });
                        }
                        updateFlightToggle(inboundsList, (data.inbounds || []).length, Drupal.t('arrivals'));
                    }

                    if (outboundsList) {
                        outboundsList.innerHTML = '';
                        if (!data.outbounds || data.outbounds.length === 0) {
                            outboundsList.innerHTML = '<li class="flight-empty">No outbound flights tracked.</li>';
                        } else {
                            data.outbounds.forEach(pilot => {
                                const li = document.createElement('li');
                                li.innerHTML = `
                                    <span class="f-callsign">${esc(pilot.callsign)}</span>
                                    <span class="f-pilot hide-mobile">${esc(pilot.name)}</span>
                                    <span class="f-acft hide-mobile">${esc(pilot.aircraft)}</span>
                                    <span class="f-dep">${esc(pilot.departure)}</span>
                                    <span class="f-arr">${esc(pilot.arrival)}</span>
                                `;
                                outboundsList.appendChild(li);
                            });
                        }
                        updateFlightToggle(outboundsList, (data.outbounds || []).length, Drupal.t('departures'));
                    }

                } catch (error) {
                    console.error("Error fetching VATSIM data:", error);
                }
            }

            let intervalId = null;
            let isVisible = true;

            function startPolling() {
                if (document.hidden || !isVisible) {
                    return;
                }
                if (!intervalId) {
                    fetchVatsimData();
                    fetchBookings();
                    intervalId = setInterval(() => {
                        fetchVatsimData();
                        fetchBookings();
                    }, refreshRate);
                }
            }

            function stopPolling() {
                if (intervalId) {
                    clearInterval(intervalId);
                    intervalId = null;
                }
            }

            if ('IntersectionObserver' in window) {
                const observer = new IntersectionObserver((entries) => {
                    isVisible = entries.some((entry) => entry.isIntersecting);
                    if (isVisible) {
                        startPolling();
                    }
                    else {
                        stopPolling();
                    }
                }, { rootMargin: '200px 0px' });
                observer.observe(wrapper);
            }

            startPolling();

            document.addEventListener('visibilitychange', () => {
                if (document.hidden) {
                    stopPolling();
                } else {
                    startPolling();
                }
            });
        }
    };
})(Drupal, drupalSettings);