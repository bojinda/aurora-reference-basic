(function () {
  'use strict';

  async function work(form, values) {
    let response, result;
    try {
      response = await fetch(form.getAttribute('action'), {method: 'POST', body: values, credentials: 'same-origin'});
      result = await response.json();
    } catch (_) {
      throw new Error();
    }
    if (!response.ok || result.success !== true) throw new Error(result.data?.message || '');
    return result.data;
  }

  function activity(form, message) {
    let status = form.querySelector('[data-basic-activity]');
    if (!status) {
      status = document.createElement('p');
      status.dataset.basicActivity = '';
      status.setAttribute('role', 'status');
      form.append(status);
    }
    status.textContent = message;
    return status;
  }

  for (const form of document.querySelectorAll('[data-basic-preparation]')) {
    form.addEventListener('submit', () => {
      const withdrawing = form.elements.operation.value === 'unpublish';
      const status = activity(form, withdrawing ? 'Withdrawing this publication…' : 'Preparing passages for review…');
      const indicator = document.createElement('progress');
      indicator.setAttribute('aria-label', withdrawing ? 'Withdrawing publication' : 'Preparing passages');
      status.after(indicator);
    }, {once: true});
  }

  for (const form of document.querySelectorAll('[data-basic-publish]')) {
    form.addEventListener('submit', async event => {
      event.preventDefault();
      const status = activity(form, 'Preparing the publication…');
      const values = new FormData(form);
      values.set('live', '1');
      const button = event.submitter || form.querySelector('button[type="submit"]');
      button.disabled = true;
      try {
        const data = await work(form, values);
        if (data.pending) {
          try { sessionStorage.setItem('aurora-basic-start-index', data.pending); } catch (_) {}
        }
        window.location.assign(data.target);
      } catch (error) {
        status.textContent = error.message || 'Publication was interrupted. Open Documents to see the saved progress.';
        button.disabled = false;
      }
    });
  }

  async function remove(form, values, status) {
    status.textContent = 'Removing document data…';
    try {
      let data = await work(form, values);
      const deletion = values.get('snapshot') || data.deletion;
      while (deletion && data.deletion === deletion) {
        values.set('operation', 'continue-deletion');
        values.set('snapshot', deletion);
        if (data.waiting) {
          status.textContent = 'Waiting for the current request to finish…';
          await new Promise(resolve => setTimeout(resolve, 1500));
        } else {
          status.textContent = 'Removing document data…';
        }
        data = await work(form, values);
      }
      const url = new URL(window.location.href);
      for (const key of ['review', 'replace', 'index_complete']) url.searchParams.delete(key);
      if (!data.deletion) url.searchParams.set('deletion_complete', '1');
      window.location.replace(url);
    } catch (error) {
      status.textContent = error.message || 'Removal was interrupted. Refresh Documents to continue.';
    }
  }

  for (const button of document.querySelectorAll('[data-basic-confirm]')) {
    const form = button.form;
    form.addEventListener('submit', event => {
      if (!window.confirm(button.dataset.basicConfirm)) {
        event.preventDefault();
        return;
      }
      form.elements.namedItem('confirmed').value = '1';
      const values = new FormData(form);
      if (!['delete-revision', 'delete-document', 'delete-library'].includes(values.get('operation'))) return;
      event.preventDefault();
      for (const action of document.querySelectorAll('[data-basic-confirm]')) action.disabled = true;
      const status = document.createElement('span');
      status.setAttribute('role', 'status');
      button.replaceWith(status);
      values.set('live', '1');
      remove(form, values, status);
    });
    button.disabled = false;
  }

  for (const form of document.querySelectorAll('[data-basic-index-step]')) {
    const values = new FormData(form);
    values.set('live', '1');
    if (values.get('operation') === 'continue-deletion') {
      remove(form, values, form.querySelector('[data-basic-work-status]'));
      continue;
    }
    const start = async event => {
      event?.preventDefault();
      const status = document.querySelector('[data-basic-index-status]');
      const indicator = document.querySelector('[data-basic-index-progress]');
      const cleaning = values.get('operation') === 'cleanup';
      status.textContent = cleaning ? 'Finishing the publication update…' : 'Indexing passages…';
      const button = form.querySelector('button');
      // Leave Cancel available. The server guards every append with the current selector.
      button.disabled = true;
      try {
        while (true) {
          const data = await work(form, values);
          if (values.get('operation') === 'advance' && data.pending === values.get('snapshot')) {
            if (indicator) {
              indicator.max = Math.max(1, data.total);
              indicator.value = data.written;
            }
            status.textContent = data.reused === null
              ? `${data.written} of ${data.total} passages processed.`
              : `${data.retained} carried forward · ${data.reused} with reused embeddings · ${data.written - data.reused} with new embeddings · ${data.total - data.written} remaining`;
          } else if (values.get('operation') === 'cleanup' && data.retired === values.get('snapshot')) {
            status.textContent = 'Clearing withdrawn index…';
          } else {

            window.location.reload();
            return;
          }
        }
      } catch (error) {
        status.textContent = error.message || 'Indexing was interrupted. Refresh Documents to see the saved progress.';
        button.disabled = false;
        button.hidden = false;
      }
    };
    form.addEventListener('submit', start);
    let startAfterApproval = false;
    try {
      if (sessionStorage.getItem('aurora-basic-start-index') === values.get('snapshot')) {
        sessionStorage.removeItem('aurora-basic-start-index');
        startAfterApproval = true;
      }
    } catch (_) {}
    if (startAfterApproval || values.get('operation') === 'cleanup') start();
  }

  for (const form of document.querySelectorAll('[data-basic-reset-step]')) {
    const values = new FormData(form);
    const status = form.querySelector('[role="status"]');
    (async () => {
      try {
        while (true) {
          const data = await work(form, values);
          if (data.setup) {
            window.location.replace(data.setup);
            return;
          }
          if (data.waiting) await new Promise(resolve => setTimeout(resolve, 1500));
        }
      } catch (error) {
        status.textContent = error.message || 'Reset was interrupted. Refresh Settings to continue.';
      }
    })();
  }
})();
