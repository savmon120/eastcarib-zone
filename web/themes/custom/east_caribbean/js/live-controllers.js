(function (Drupal) {
    'use strict';

    // Fills the "Online Controllers" panel on the profile page.
    Drupal.behaviors.eczLiveControllers = {
        attach: function (context) {
            const container = context.querySelector('#ecz-live-controllers');
            if (!container || container.dataset.initialized) {
                return;
            }
            container.dataset.initialized = 'true';

            function showMessage(text, isError) {
                const item = document.createElement('div');
                item.className = 'ecz-stat-item text-center';
                if (isError) {
                    item.style.color = '#e11d48';
                } else {
                    item.classList.add('text-muted');
                }
                item.textContent = text;
                container.replaceChildren(item);
            }

            // Names and callsigns are typed in by VATSIM users: always set them as
            // text, never as HTML.
            function controllerRow(controller) {
                const row = document.createElement('div');
                row.className = 'ecz-stat-item d-flex justify-content-between';

                const callsign = document.createElement('span');
                callsign.textContent = controller.callsign || 'UNKNOWN';

                const name = document.createElement('strong');
                name.textContent = controller.name || controller.cid || 'Unknown Controller';

                row.append(callsign, ' ', name);
                return row;
            }

            async function fetchControllers() {
                try {
                    const response = await fetch('/api/vatsim/live');
                    if (!response.ok) throw new Error('Network response was not ok');

                    const data = await response.json();
                    const controllers = data.controllers || [];

                    if (controllers.length === 0) {
                        showMessage(Drupal.t('No controllers currently online.'), false);
                        return;
                    }
                    container.replaceChildren(...controllers.map(controllerRow));
                } catch (error) {
                    console.error('Error fetching live controllers:', error);
                    showMessage(Drupal.t('Failed to load live data.'), true);
                }
            }

            fetchControllers();
        }
    };
})(Drupal);
