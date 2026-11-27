/* ==================================================================
   CISCO Kit Web — Interactions client
   Thème · Sidebar · Recherche · Notifications · Menu utilisateur
   Modale de confirmation maison · Validation formulaires
   ================================================================== */
(function () {
  'use strict';

  const $  = (sel, ctx) => (ctx || document).querySelector(sel);
  const $$ = (sel, ctx) => Array.from((ctx || document).querySelectorAll(sel));

  /* ---------- Sidebar (mobile) ---------- */
  const sidebar   = $('#sidebar');
  const overlay   = $('#sidebar-overlay');
  const hamburger = $('#hamburger');

  function setSidebar(open) {
    if (!sidebar) return;
    sidebar.classList.toggle('open', open);
    if (overlay) overlay.classList.toggle('active', open);
    if (hamburger) hamburger.setAttribute('aria-expanded', String(open));
    document.body.style.overflow = open && window.innerWidth <= 820 ? 'hidden' : '';
  }
  window.toggleSidebar = function (force) {
    if (typeof force === 'boolean') setSidebar(force);
    else setSidebar(!sidebar.classList.contains('open'));
  };

  if (hamburger) {
    hamburger.removeAttribute('onclick');
    hamburger.addEventListener('click', (e) => {
      e.preventDefault();
      e.stopPropagation();
      window.toggleSidebar();
    });
  }
  if (overlay) overlay.addEventListener('click', () => setSidebar(false));

  $$('#sidebar-nav a').forEach(a => {
    a.addEventListener('click', () => {
      if (window.innerWidth <= 820) setSidebar(false);
    });
  });

  let lastW = window.innerWidth;
  window.addEventListener('resize', () => {
    const w = window.innerWidth;
    if (lastW <= 820 && w > 820) setSidebar(false);
    lastW = w;
  });

  /* ---------- Helper : construction d'URL robuste ---------- */
  function buildApiUrl(page, params) {
    const basePath = window.location.pathname;
    const query = new URLSearchParams(Object.assign({ p: page }, params || {}));
    return basePath + '?' + query.toString();
  }

  /* ---------- Menus déroulants ---------- */
  function wireDropdown(triggerId, menuId, onOpen) {
    const trigger = document.getElementById(triggerId);
    const menu    = document.getElementById(menuId);
    if (!trigger || !menu) return;

    function close() {
      menu.hidden = true;
      trigger.setAttribute('aria-expanded', 'false');
    }
    function open() {
      $$('.notif-menu-dropdown,.user-menu-dropdown').forEach(m => {
        if (m !== menu) m.hidden = true;
      });
      $$('[aria-expanded="true"]').forEach(t => {
        if (t !== trigger) t.setAttribute('aria-expanded', 'false');
      });
      menu.hidden = false;
      trigger.setAttribute('aria-expanded', 'true');
      if (typeof onOpen === 'function') onOpen();
    }
    trigger.addEventListener('click', (e) => {
      e.stopPropagation();
      menu.hidden ? open() : close();
    });
    document.addEventListener('click', (e) => {
      if (!menu.contains(e.target) && !trigger.contains(e.target)) close();
    });
    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape') close();
    });
    menu.querySelectorAll('a').forEach(a => a.addEventListener('click', close));
    return { open, close };
  }

  /* ---------- Notifications ---------- */
  const notifList = $('#notif-menu-list');

  function renderNotifs(items) {
    if (!notifList) return;
    if (!items || !items.length) {
      notifList.innerHTML = '<p class="notif-menu-empty">Aucune notification.</p>';
      return;
    }
    notifList.innerHTML = items.map(it => {
      const unread = Number(it.is_read) === 0 ? ' unread' : '';
      const link = it.link
        ? `<a class="notif-item${unread}" href="${escapeAttr(it.link)}">
             <b>${escapeHtml(it.title || '')}</b>
             <p>${escapeHtml(it.message || '')}</p>
             <small>${escapeHtml(formatDate(it.created_at))}</small>
           </a>`
        : `<div class="notif-item${unread}">
             <b>${escapeHtml(it.title || '')}</b>
             <p>${escapeHtml(it.message || '')}</p>
             <small>${escapeHtml(formatDate(it.created_at))}</small>
           </div>`;
      return link;
    }).join('');
  }

  function loadNotifs() {
    if (!notifList) return;
    const notifUrl = buildApiUrl('notifications_api');
    notifList.innerHTML = '<p class="notif-menu-empty">Chargement…</p>';
    fetch(notifUrl, {
      credentials: 'same-origin',
      headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json' }
    })
    .then(async (r) => {
      const text = await r.text();
      if (text.trim().startsWith('<')) {
        throw new Error('Réponse HTML au lieu de JSON.');
      }
      return JSON.parse(text);
    })
    .then(data => renderNotifs(data.items || []))
    .catch(err => {
      notifList.innerHTML = '<p class="notif-menu-empty">Erreur : ' + escapeHtml(err.message) + '</p>';
    });
  }

  if ($('#notif-menu-trigger')) {
    wireDropdown('notif-menu-trigger', 'notif-menu-dropdown', loadNotifs);
  }
  if ($('#user-menu-trigger')) {
    wireDropdown('user-menu-trigger', 'user-menu-dropdown');
  }

  /* ---------- Recherche globale ---------- */
  const searchInput = $('#globalSearch');
  const searchBox   = $('#global-search');
  const searchRes   = $('#searchResults');
  const mobileSearchBtn = $('#mobile-search-btn');
  let searchTimer = null;
  let activeIdx = -1;
  let currentItems = [];

  function showSearch(show) {
    if (!searchRes) return;
    searchRes.hidden = !show;
    if (!show) {
      searchRes.innerHTML = '';
      currentItems = [];
      activeIdx = -1;
    }
  }

  function openMobileSearch() {
    if (!searchBox) return;
    searchBox.classList.add('mobile-open');
    setTimeout(() => { if (searchInput) searchInput.focus(); }, 50);
  }
  function closeMobileSearch() {
    if (!searchBox) return;
    searchBox.classList.remove('mobile-open');
    showSearch(false);
    if (searchInput) searchInput.value = '';
  }

  if (mobileSearchBtn) {
    mobileSearchBtn.addEventListener('click', (e) => {
      e.stopPropagation();
      if (searchBox && searchBox.classList.contains('mobile-open')) {
        closeMobileSearch();
      } else {
        openMobileSearch();
      }
    });
  }

  function renderSearch(items) {
    currentItems = items;
    activeIdx = -1;
    if (!items.length) {
      searchRes.innerHTML = '<p class="empty">Aucun résultat.</p>';
      return;
    }
    searchRes.innerHTML = items.map((r, i) => `
      <a class="result-item" data-idx="${i}" href="${escapeAttr(r.url)}">
        <span class="result-type">${escapeHtml(r.type || '')}</span>
        <span class="result-title">${escapeHtml(r.title || '')}</span>
        <span class="result-meta">${escapeHtml(r.meta || '')}</span>
      </a>
    `).join('');
  }

  function updateActive() {
    $$('.result-item', searchRes).forEach((el, i) => {
      el.classList.toggle('active', i === activeIdx);
    });
    const active = searchRes.querySelector('.result-item.active');
    if (active) active.scrollIntoView({ block: 'nearest' });
  }

  function doSearch(q) {
    if (!searchRes) return;
    if (!q || q.length < 2) { showSearch(false); return; }

    const url = buildApiUrl('search_api', { q: q });

    fetch(url, {
      credentials: 'same-origin',
      headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json' }
    })
    .then(async (r) => {
      const text = await r.text();
      if (text.trim().startsWith('<')) {
        throw new Error('Réponse HTML reçue (redirection ?).');
      }
      let data;
      try { data = JSON.parse(text); }
      catch (e) { throw new Error('JSON invalide.'); }
      if (!r.ok) throw new Error('HTTP ' + r.status + ' : ' + (data.error || 'erreur inconnue'));
      return data;
    })
    .then(data => {
      renderSearch(data.results || []);
      showSearch(true);
    })
    .catch(err => {
      searchRes.innerHTML = '<p class="empty">⚠️ ' + escapeHtml(err.message) + '</p>';
      showSearch(true);
    });
  }

  if (searchInput) {
    searchInput.addEventListener('input', () => {
      clearTimeout(searchTimer);
      const q = searchInput.value.trim();
      searchTimer = setTimeout(() => doSearch(q), 220);
    });

    searchInput.addEventListener('keydown', (e) => {
      if (searchRes.hidden) return;
      const items = $$('.result-item', searchRes);
      if (!items.length) return;
      if (e.key === 'ArrowDown') {
        e.preventDefault();
        activeIdx = (activeIdx + 1) % items.length;
        updateActive();
      } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        activeIdx = (activeIdx - 1 + items.length) % items.length;
        updateActive();
      } else if (e.key === 'Enter') {
        if (activeIdx >= 0 && items[activeIdx]) {
          e.preventDefault();
          items[activeIdx].click();
        }
      }
    });

    searchInput.addEventListener('focus', () => {
      if (searchInput.value.trim().length >= 2 && currentItems.length) {
        showSearch(true);
      }
    });

    searchInput.addEventListener('blur', () => {
      setTimeout(() => showSearch(false), 180);
    });
  }

  document.addEventListener('keydown', (e) => {
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
      e.preventDefault();
      if (window.innerWidth <= 820) openMobileSearch();
      else if (searchInput) { searchInput.focus(); searchInput.select(); }
    }
    if (e.key === 'Escape') {
      showSearch(false);
      closeMobileSearch();
    }
  });

  document.addEventListener('click', (e) => {
    if (searchBox && !searchBox.contains(e.target) && e.target !== mobileSearchBtn) {
      showSearch(false);
      if (window.innerWidth <= 820) {
        searchBox.classList.remove('mobile-open');
      }
    }
  });

  /* ---------- Helpers ---------- */
  function escapeHtml(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }
  function escapeAttr(s) { return escapeHtml(s); }

  function formatDate(d) {
    if (!d) return '';
    const date = new Date(d.replace(' ', 'T'));
    if (isNaN(date.getTime())) return String(d);
    const opts = { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' };
    try { return date.toLocaleString('fr-FR', opts); } catch (e) { return String(d); }
  }

  /* ---------- Modale de confirmation générique ---------- */
  const modalBackdrop = document.createElement('div');
  modalBackdrop.className = 'modal-backdrop';
  modalBackdrop.innerHTML = `
    <div class="modal-box" role="dialog" aria-modal="true">
      <h3 id="modal-title">Confirmation</h3>
      <p id="modal-msg">Voulez-vous vraiment effectuer cette action ?</p>
      <div class="modal-actions">
        <button type="button" class="btn secondary" data-modal-cancel>Annuler</button>
        <button type="button" class="btn primary" data-modal-confirm>Confirmer</button>
      </div>
    </div>`;
  document.body.appendChild(modalBackdrop);

  window.confirmModal = function (message, onConfirm, title = 'Confirmation') {
    document.getElementById('modal-title').textContent = title;
    document.getElementById('modal-msg').textContent = message;
    modalBackdrop.classList.add('open');
    const close = () => modalBackdrop.classList.remove('open');
    const confirmBtn = modalBackdrop.querySelector('[data-modal-confirm]');
    const cancelBtn  = modalBackdrop.querySelector('[data-modal-cancel]');
    const newConfirm = confirmBtn.cloneNode(true);
    const newCancel  = cancelBtn.cloneNode(true);
    confirmBtn.replaceWith(newConfirm);
    cancelBtn.replaceWith(newCancel);
    newConfirm.addEventListener('click', () => { close(); onConfirm && onConfirm(); });
    newCancel.addEventListener('click', close);
    modalBackdrop.addEventListener('click', (e) => { if (e.target === modalBackdrop) close(); });
  };

  /* ---------- Confirmation des formulaires via data-confirm ---------- */
  // Étape 1 : mémoriser le dernier bouton submit cliqué (pour transmettre son `name`)
  let lastClickedSubmit = null;
  document.addEventListener('click', (e) => {
    const btn = e.target.closest('button[type="submit"], button[name]');
    if (btn && btn.form) lastClickedSubmit = btn;
  }, true);

  // Étape 2 : intercepter le submit des formulaires portant data-confirm
  document.addEventListener('submit', (e) => {
    const form = e.target;
    if (!(form instanceof HTMLFormElement)) return;

    // Si déjà confirmé, laisser passer
    if (form.dataset.confirmed === '1') {
      delete form.dataset.confirmed;
      return;
    }

    const msg = form.getAttribute('data-confirm');
    if (!msg) return;

    e.preventDefault();
    const title = form.getAttribute('data-confirm-title') || 'Confirmation';

    window.confirmModal(msg, () => {
      // Ajouter dynamiquement le nom du bouton cliqué (form.submit() ne l'inclut pas)
      const btn = lastClickedSubmit && lastClickedSubmit.form === form
        ? lastClickedSubmit
        : form.querySelector('button[type="submit"], button[name]');
      if (btn && btn.name) {
        const hidden = document.createElement('input');
        hidden.type  = 'hidden';
        hidden.name  = btn.name;
        hidden.value = btn.value || '1';
        form.appendChild(hidden);
      }
      form.dataset.confirmed = '1';
      form.submit();
    }, title);
  });

  /* ---------- Validation live des formulaires ---------- */
  $$('form').forEach(form => {
    form.addEventListener('submit', (e) => {
      if (form.getAttribute('data-no-validate') === '1') return;
      let ok = true;
      $$('[required]', form).forEach(field => {
        if (!field.value.trim()) {
          ok = false;
          field.closest('label')?.classList.add('has-error');
          let err = field.closest('label')?.querySelector('.field-error');
          if (!err) {
            err = document.createElement('small');
            err.className = 'field-error';
            err.textContent = 'Ce champ est obligatoire.';
            field.closest('label')?.appendChild(err);
          }
        } else {
          field.closest('label')?.classList.remove('has-error');
          field.closest('label')?.querySelector('.field-error')?.remove();
        }
      });
      if (!ok) { e.preventDefault(); form.querySelector('.has-error input')?.focus(); }
    });
  });

  /* ---------- Auto-dismiss flash messages ---------- */
  const flash = $('.alert.success, .alert.error, .alert.warning, .alert.info');
  if (flash) {
    setTimeout(() => {
      flash.style.transition = 'opacity .4s, transform .4s';
      flash.style.opacity = '0';
      flash.style.transform = 'translateY(-6px)';
      setTimeout(() => flash.remove(), 400);
    }, 6000);
  }
})();