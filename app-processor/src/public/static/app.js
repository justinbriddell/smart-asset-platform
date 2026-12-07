// Dashboard live refresh: polls the JSON API so asset states update
// without reloading the page (no inline JS, CSP-friendly).
(function () {
  'use strict';

  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
  }[c]));

  const STATUS = { uploading: 'secondary', queued: 'info', processing: 'primary', retrying: 'warning', ready: 'success', failed: 'danger' };
  const RISK = { none: 'success', low: 'info', medium: 'warning', high: 'danger', critical: 'dark' };
  const KIND = { image: '🖼️', document: '📄', audio: '🎧', text: '📜' };

  const badge = (map, v, upper) => v
    ? `<span class="badge text-bg-${map[v] || 'secondary'}">${esc(upper ? String(v).toUpperCase() : v)}</span>`
    : '<span class="text-muted">—</span>';

  const tbody = document.getElementById('asset-rows');
  if (tbody) {
    const url = tbody.dataset.autorefresh;
    const counts = document.getElementById('status-counts');
    const stamp = document.getElementById('last-refresh');

    async function refresh() {
      try {
        const res = await fetch(url, { headers: { Accept: 'application/json' }, cache: 'no-store' });
        if (!res.ok) throw new Error('HTTP ' + res.status);
        const data = await res.json();

        tbody.innerHTML = data.assets.length ? data.assets.map((a) => {
          const busy = ['queued', 'processing', 'retrying', 'uploading'].includes(a.status);
          const spinner = busy ? ' <span class="spinner-border spinner-border-sm text-secondary"></span>' : '';
          const detail = a.status === 'failed' ? `<span class="text-danger small">${esc(a.error)}</span>`
                       : a.status === 'retrying' ? `<span class="text-warning small">rate-limited, attempt ${esc(a.attempts)}</span>`
                       : `<span class="small text-muted">${esc(a.summary)}</span>`;
          return `<tr>
            <td><a href="/asset.php?id=${esc(a.id)}">${esc(a.title || a.original_name)}</a></td>
            <td>${KIND[a.media_kind] || ''} ${esc(a.media_kind)}</td>
            <td>${badge(STATUS, a.status)}${spinner}</td>
            <td>${badge(RISK, a.risk_level, true)}</td>
            <td>${detail}</td>
            <td class="small text-nowrap">${esc(new Date(a.created_at).toLocaleString())}</td>
          </tr>`;
        }).join('') : '<tr><td colspan="6" class="text-muted">No assets yet. Upload one to get started.</td></tr>';

        counts.innerHTML = Object.keys(STATUS).map((s) =>
          `<span class="badge text-bg-${STATUS[s]}">${s}: ${data.counts[s] || 0}</span>`).join(' ');
        stamp.textContent = 'updated ' + new Date().toLocaleTimeString();
      } catch (e) {
        stamp.textContent = 'refresh failed (' + e.message + '), retrying…';
      }
    }
    refresh();
    setInterval(refresh, 3000);
  }

  // Asset detail page: reload once processing finishes
  const waiting = document.querySelector('[data-reload-when-ready]');
  if (waiting) {
    setInterval(async () => {
      try {
        const res = await fetch('/api/assets.php', { cache: 'no-store' });
        const data = await res.json();
        const me = data.assets.find((a) => a.id === waiting.dataset.reloadWhenReady);
        if (me && (me.status === 'ready' || me.status === 'failed')) location.reload();
      } catch (e) { /* keep waiting */ }
    }, 3000);
  }
})();
