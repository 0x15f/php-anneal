(() => {
  const root = document.documentElement;
  const dark = () => root.dataset.theme ? root.dataset.theme === 'dark' : matchMedia('(prefers-color-scheme: dark)').matches;

  // Theme toggle
  document.querySelector('[data-theme-toggle]')?.addEventListener('click', () => {
    const next = dark() ? 'light' : 'dark';
    root.dataset.theme = next;
    try { localStorage.setItem('elide-theme', next); } catch {}
  });

  // Mobile navigation (docs sidebar, or the top nav on the landing page)
  const menu = document.querySelector('[data-menu]');
  const panel = document.querySelector('[data-sidebar]') || document.querySelector('.topnav');
  menu?.addEventListener('click', () => {
    const open = panel.toggleAttribute('data-open');
    menu.setAttribute('aria-expanded', String(open));
  });
  document.addEventListener('click', (e) => {
    if (panel?.hasAttribute('data-open') && !panel.contains(e.target) && !menu.contains(e.target)) panel.removeAttribute('data-open');
  });

  // Copy buttons
  document.addEventListener('click', async (e) => {
    const btn = e.target.closest('.copy');
    if (!btn) return;
    const code = btn.parentElement.querySelector('pre')?.innerText ?? '';
    try {
      await navigator.clipboard.writeText(code.replace(/\n$/, ''));
      btn.textContent = 'Copied';
      btn.dataset.done = '';
      setTimeout(() => { btn.textContent = 'Copy'; delete btn.dataset.done; }, 1400);
    } catch {}
  });

  // Table of contents highlighting
  const tocLinks = [...document.querySelectorAll('.toc a')];
  if (tocLinks.length) {
    const targets = tocLinks.map((a) => document.getElementById(decodeURIComponent(a.hash.slice(1)))).filter(Boolean);
    const update = () => {
      let current = targets[0];
      for (const t of targets) if (t.getBoundingClientRect().top < 120) current = t;
      tocLinks.forEach((a) => a.classList.toggle('active', current && a.hash === '#' + current.id));
    };
    addEventListener('scroll', update, { passive: true });
    update();
  }

  // Search
  const dialog = document.querySelector('[data-search]');
  if (!dialog) return;
  const input = dialog.querySelector('input');
  const list = dialog.querySelector('.results');
  const base = dialog.dataset.base;
  let index = null;
  let sel = 0;

  const load = async () => {
    if (index) return index;
    const res = await fetch(dialog.dataset.index);
    index = await res.json();
    return index;
  };
  const escHtml = (s) => s.replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]);
  const highlight = (s, terms) => {
    let out = escHtml(s);
    for (const t of terms) out = out.replace(new RegExp(`(${t.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')})`, 'gi'), '<mark>$1</mark>');
    return out;
  };
  const snippet = (text, terms) => {
    const lower = text.toLowerCase();
    const i = Math.max(0, Math.min(...terms.map((t) => { const k = lower.indexOf(t); return k < 0 ? Infinity : k; })) - 40);
    return (i > 0 ? '… ' : '') + text.slice(isFinite(i) ? i : 0, (isFinite(i) ? i : 0) + 180);
  };

  const run = async () => {
    const q = input.value.trim().toLowerCase();
    if (!q) { list.innerHTML = ''; return; }
    const terms = q.split(/\s+/).filter(Boolean);
    const data = await load();
    const scored = [];
    for (const e of data) {
      const h = e.h.toLowerCase(), t = e.t.toLowerCase(), p = e.p.toLowerCase();
      let score = 0, all = true;
      for (const term of terms) {
        const s = (h.includes(term) ? 10 : 0) + (p.includes(term) ? 4 : 0) + (t.includes(term) ? 1 : 0);
        if (!s) { all = false; break; }
        score += s;
      }
      if (all) scored.push([score, e]);
    }
    scored.sort((a, b) => b[0] - a[0]);
    sel = 0;
    list.innerHTML = scored.length
      ? scored.slice(0, 20).map(([, e], i) =>
          `<li><a href="${base}${e.r}${e.a ? '#' + e.a : ''}" aria-selected="${i === 0}"><div class="rp">${escHtml(e.p)}</div><div class="rh">${highlight(e.h || e.p, terms)}</div><div class="rt">${highlight(snippet(e.t, terms), terms)}</div></a></li>`).join('')
      : '<li class="empty">No results.</li>';
  };

  const open = () => { dialog.showModal(); input.select(); load(); };
  document.querySelectorAll('[data-search-open]').forEach((b) => b.addEventListener('click', open));
  addEventListener('keydown', (e) => {
    if (dialog.open) return;
    const typing = /^(INPUT|TEXTAREA|SELECT)$/.test(document.activeElement?.tagName);
    if ((e.key === '/' && !typing) || (e.key.toLowerCase() === 'k' && (e.metaKey || e.ctrlKey))) { e.preventDefault(); open(); }
  });
  input.addEventListener('input', run);
  input.addEventListener('keydown', (e) => {
    const items = [...list.querySelectorAll('a')];
    if (!items.length) return;
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault();
      sel = (sel + (e.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length;
      items.forEach((a, i) => a.setAttribute('aria-selected', String(i === sel)));
      items[sel].scrollIntoView({ block: 'nearest' });
    } else if (e.key === 'Enter') {
      e.preventDefault();
      items[sel].click();
      dialog.close();
    }
  });
  dialog.addEventListener('click', (e) => { if (e.target === dialog) dialog.close(); if (e.target.closest('.results a')) dialog.close(); });
})();
