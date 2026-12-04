/**
 * Background removal test screen.
 *
 * Posts the chosen image to the test route and paints the before/after pair
 * plus the route and percentage the server actually measured. No client-side
 * image processing happens here.
 */
(function () {
  'use strict';

  var page = document.getElementById('bgRemovePage');

  if (!page) {
    return;
  }

  var form = page.querySelector('[data-bgremove-test-form]');
  var status = page.querySelector('[data-bgremove-status]');
  var panel = page.querySelector('[data-bgremove-result]');
  var before = page.querySelector('[data-bgremove-before]');
  var after = page.querySelector('[data-bgremove-after]');
  var message = page.querySelector('[data-bgremove-message]');

  if (!form) {
    return;
  }

  form.addEventListener('submit', function (event) {
    event.preventDefault();

    var input = form.querySelector('input[type="file"]');

    if (!input || !input.files.length) {
      return;
    }

    var button = form.querySelector('button[type="submit"]');

    if (button) {
      button.disabled = true;
    }

    if (status) {
      status.textContent = 'Running the PHP route, then the provider only if needed...';
    }

    fetch(page.getAttribute('data-test-url'), {
      method: 'POST',
      headers: {
        'X-Requested-With': 'XMLHttpRequest',
        'Accept': 'application/json'
      },
      body: new FormData(form)
    })
      .then(function (response) {
        return response.json();
      })
      .then(function (payload) {
        if (panel) {
          panel.classList.remove('d-none');
        }

        if (before) {
          before.src = payload.before_url || '';
        }

        if (after) {
          after.src = payload.after_url || '';
        }

        var text = payload.message || '';

        if (payload.percent !== null && payload.percent !== undefined) {
          text += ' ' + Number(payload.percent).toFixed(1) + '% removed';
        }

        if (message) {
          message.textContent = text;
        }

        if (status) {
          status.textContent = payload.ok ? 'Done.' : 'Original kept.';
        }
      })
      .catch(function (error) {
        if (status) {
          status.textContent = 'The test could not finish: ' + error.message;
        }
      })
      .finally(function () {
        if (button) {
          button.disabled = false;
        }
      });
  });
})();
