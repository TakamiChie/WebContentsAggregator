const selectedPages = document.querySelector('#selected-pages');

if (selectedPages) {
  const compare = document.querySelector('#compare-button');
  const count = document.querySelector('#selection-count');
  const status = document.querySelector('#selection-status');
  const error = document.querySelector('#selection-error');
  const empty = document.querySelector('#selection-empty');
  const automaticTarget = document.querySelector('#automatic-target');
  const results = new Map(
    [...document.querySelectorAll('[data-result-id]')].map((row) => [row.dataset.resultId, row]),
  );
  const selected = new Map(
    [...selectedPages.children].map((row) => [row.dataset.pageId, row]),
  );
  let queue = Promise.resolve();
  let pending = 0;

  function updateResult(id, isSelected) {
    const result = results.get(id);
    if (result) {
      result.querySelector('form').hidden = isSelected;
      result.querySelector('[data-selected]').hidden = !isSelected;
    }
  }

  function updateSelection() {
    if (!selectedPages.querySelector('input[name="target"]:checked')) {
      automaticTarget.checked = true;
    }
    count.textContent = `${selected.size}件`;
    empty.hidden = selected.size !== 0;
    compare.disabled = pending !== 0 || selected.size < 2;
  }

  async function submitSelection(form, body, button) {
    error.hidden = true;
    status.textContent = '';
    const paste = form.querySelector('textarea');
    try {
      const response = await fetch(form.action, {
        method: 'POST',
        headers: { Accept: 'application/json' },
        body,
      });
      const change = await response.json();
      if (!response.ok) {
        error.textContent = change.error || '選択を更新できませんでした。';
        error.hidden = false;
        return;
      }

      const rows = document.createElement('template');
      rows.innerHTML = change.rows;
      let added = 0;
      for (const row of [...rows.content.children]) {
        const id = row.dataset.pageId;
        if (!selected.has(id)) {
          selected.set(id, row);
          selectedPages.append(row);
          added++;
        }
        updateResult(id, true);
      }
      if (change.removed) {
        selected.get(change.removed)?.remove();
        selected.delete(change.removed);
        updateResult(change.removed, false);
        status.textContent = '選択から外しました。';
      } else {
        status.textContent = added ? `${added}件追加しました。` : '入力したページは選択済みです。';
        if (paste && paste.value === body.get('page')) {
          paste.value = '';
        }
      }
    } catch {
      error.textContent = '選択を更新できませんでした。通信を確認してもう一度お試しください。';
      error.hidden = false;
    } finally {
      pending--;
      button.disabled = false;
      updateSelection();
    }
  }

  document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!form.matches('[data-selection]')) {
      return;
    }
    event.preventDefault();
    const button = event.submitter || form.querySelector('button');
    if (button.disabled) {
      return;
    }
    const body = new FormData(form);
    body.set('action', form.dataset.selection);
    button.disabled = true;
    pending++;
    updateSelection();
    queue = queue.then(() => submitSelection(form, body, button));
  });
}
