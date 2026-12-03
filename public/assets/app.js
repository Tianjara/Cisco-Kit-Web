/* =====================================================================
   CISCO Kit Web — Interactions client
   Version refondue : accessible, robuste, progressive enhancement
   Compatible avec le HTML/PHP actuel (IDs, classes, routes et APIs)
   ===================================================================== */
(function () {
  'use strict';

  const $ = (selector, context = document) => context.querySelector(selector);
  const $$ = (selector, context = document) => Array.from(context.querySelectorAll(selector));

  const MOBILE_BREAKPOINT = 820;
  const reduceMotion = window.matchMedia &&
    window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  /* -------------------------------------------------------------------
     Helpers généraux
  ------------------------------------------------------------------- */
  function escapeHtml(value) {
    return String(value == null ? '' : value)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function escapeAttr(value) {
    return escapeHtml(value);
  }

  function formatDate(value) {
    if (!value) return '';
    const normalized = String(value).replace(' ', 'T');
    const date = new Date(normalized);
    if (Number.isNaN(date.getTime())) return String(value);

    try {
      return new Intl.DateTimeFormat('fr-FR', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit'
      }).format(date);
    } catch (_) {
      return String(value);
    }
  }

  function apiUrl(globalName, fallbackPage, params = {}) {
    const configured = window[globalName];
    if (configured) {
      const url = new URL(configured, window.location.href);
      Object.entries(params).forEach(([key, value]) => {
        if (value !== undefined && value !== null) url.searchParams.set(key, value);
      });
      return url.toString();
    }

    const url = new URL(window.location.href);
    url.search = '';
    url.searchParams.set('p', fallbackPage);
    Object.entries(params).forEach(([key, value]) => {
      if (value !== undefined && value !== null) url.searchParams.set(key, value);
    });
    return url.toString();
  }

  async function fetchJson(url, options = {}) {
    const response = await fetch(url, {
      credentials: 'same-origin',
      headers: {
        'X-Requested-With': 'XMLHttpRequest',
        'Accept': 'application/json',
        ...(options.headers || {})
      },
      ...options
    });

    const raw = await response.text();
    let data;

    try {
      data = raw ? JSON.parse(raw) : {};
    } catch (_) {
      throw new Error(
        raw.trim().startsWith('<')
          ? 'Le serveur a renvoyé une page HTML. Votre session a peut-être expiré.'
          : 'La réponse du serveur est illisible.'
      );
    }

    if (!response.ok) {
      if (response.status === 401) {
        throw new Error(data.error || 'Session expirée. Reconnectez-vous.');
      }
      throw new Error(data.error || `Erreur HTTP ${response.status}.`);
    }

    return data;
  }

  /* -------------------------------------------------------------------
     Sidebar responsive
  ------------------------------------------------------------------- */
  const sidebar = $('#sidebar');
  const sidebarOverlay = $('#sidebar-overlay');
  const hamburger = $('#hamburger');

  function setSidebar(open) {
    if (!sidebar) return;

    const shouldOpen = Boolean(open) && window.innerWidth <= MOBILE_BREAKPOINT;
    sidebar.classList.toggle('open', shouldOpen);

    if (sidebarOverlay) {
      sidebarOverlay.classList.toggle('active', shouldOpen);
      sidebarOverlay.setAttribute('aria-hidden', String(!shouldOpen));
    }

    if (hamburger) {
      hamburger.setAttribute('aria-expanded', String(shouldOpen));
      hamburger.setAttribute(
        'aria-label',
        shouldOpen ? 'Fermer le menu' : 'Ouvrir le menu'
      );
    }

    document.body.classList.toggle('sidebar-is-open', shouldOpen);
    document.body.style.overflow = shouldOpen ? 'hidden' : '';
  }

  window.toggleSidebar = function (force) {
    if (!sidebar) return;
    const next = typeof force === 'boolean'
      ? force
      : !sidebar.classList.contains('open');
    setSidebar(next);
  };

  hamburger?.addEventListener('click', (event) => {
    event.preventDefault();
    event.stopPropagation();
    window.toggleSidebar();
  });

  sidebarOverlay?.addEventListener('click', () => setSidebar(false));

  $$('#sidebar-nav a').forEach((link) => {
    link.addEventListener('click', () => {
      if (window.innerWidth <= MOBILE_BREAKPOINT) setSidebar(false);
    });
  });

  let previousWidth = window.innerWidth;
  window.addEventListener('resize', () => {
    const currentWidth = window.innerWidth;
    if (
      (previousWidth <= MOBILE_BREAKPOINT && currentWidth > MOBILE_BREAKPOINT) ||
      currentWidth > MOBILE_BREAKPOINT
    ) {
      setSidebar(false);
    }
    previousWidth = currentWidth;
  }, { passive: true });

  /* -------------------------------------------------------------------
     Menus déroulants : notifications et profil
  ------------------------------------------------------------------- */
  function closeDropdown(trigger, menu) {
    if (!trigger || !menu) return;
    menu.hidden = true;
    trigger.setAttribute('aria-expanded', 'false');
  }

  function closeAllDropdowns(exceptMenu = null) {
    $$('.notif-menu-dropdown, .user-menu-dropdown').forEach((menu) => {
      if (menu === exceptMenu) return;
      menu.hidden = true;
      const triggerId = menu.id === 'notif-menu-dropdown'
        ? 'notif-menu-trigger'
        : 'user-menu-trigger';
      const trigger = document.getElementById(triggerId);
      trigger?.setAttribute('aria-expanded', 'false');
    });
  }

  function bindDropdown(triggerId, menuId, onOpen) {
    const trigger = document.getElementById(triggerId);
    const menu = document.getElementById(menuId);
    if (!trigger || !menu) return;

    trigger.addEventListener('click', async (event) => {
      event.preventDefault();
      event.stopPropagation();

      const opening = menu.hidden;
      closeAllDropdowns(menu);

      if (!opening) {
        closeDropdown(trigger, menu);
        return;
      }

      menu.hidden = false;
      trigger.setAttribute('aria-expanded', 'true');

      if (typeof onOpen === 'function') {
        await onOpen();
      }
    });

    menu.addEventListener('click', (event) => {
      if (event.target.closest('a')) closeDropdown(trigger, menu);
    });

    document.addEventListener('click', (event) => {
      if (!menu.contains(event.target) && !trigger.contains(event.target)) {
        closeDropdown(trigger, menu);
      }
    });
  }

  /* -------------------------------------------------------------------
     Notifications
  ------------------------------------------------------------------- */
  const notificationList = $('#notif-menu-list');
  let notificationRequest = null;

  function renderNotifications(items) {
    if (!notificationList) return;

    if (!Array.isArray(items) || items.length === 0) {
      notificationList.innerHTML =
        '<p class="notif-menu-empty">Aucune notification récente.</p>';
      return;
    }

    notificationList.innerHTML = items.map((item) => {
      const unread = Number(item.is_read) === 0 ? ' unread' : '';
      const title = escapeHtml(item.title || 'Notification');
      const message = escapeHtml(item.message || '');
      const date = escapeHtml(formatDate(item.created_at));
      const content = `
        <b>${title}</b>
        <p>${message}</p>
        <small>${date}</small>
      `;

      if (item.link) {
        return `<a class="notif-item${unread}" href="${escapeAttr(item.link)}">${content}</a>`;
      }

      return `<article class="notif-item${unread}">${content}</article>`;
    }).join('');
  }

  async function loadNotifications() {
    if (!notificationList || notificationRequest) return notificationRequest;

    notificationList.innerHTML =
      '<p class="notif-menu-empty" role="status">Chargement des notifications…</p>';

    notificationRequest = fetchJson(apiUrl('CISCO_NOTIF_API', 'notifications_api'))
      .then((data) => renderNotifications(data.items || []))
      .catch((error) => {
        notificationList.innerHTML =
          `<p class="notif-menu-empty" role="alert">${escapeHtml(error.message)}</p>`;
      })
      .finally(() => {
        notificationRequest = null;
      });

    return notificationRequest;
  }

  bindDropdown('notif-menu-trigger', 'notif-menu-dropdown', loadNotifications);
  bindDropdown('user-menu-trigger', 'user-menu-dropdown');

  /* -------------------------------------------------------------------
     Recherche globale avec clavier, anti-race-condition et mobile
  ------------------------------------------------------------------- */
  const searchInput = $('#globalSearch');
  const searchBox = $('#global-search');
  const searchResults = $('#searchResults');
  const mobileSearchButton = $('#mobile-search-btn');

  let searchTimer = null;
  let searchController = null;
  let searchSequence = 0;
  let activeSearchIndex = -1;
  let currentSearchItems = [];

  function hideSearchResults(clear = true) {
    if (!searchResults) return;
    searchResults.hidden = true;

    if (clear) {
      searchResults.innerHTML = '';
      currentSearchItems = [];
      activeSearchIndex = -1;
    }
  }

  function showSearchResults() {
    if (searchResults) searchResults.hidden = false;
  }

  function openMobileSearch() {
    if (!searchBox) return;
    searchBox.classList.add('mobile-open');
    mobileSearchButton?.setAttribute('aria-expanded', 'true');
    window.setTimeout(() => searchInput?.focus(), reduceMotion ? 0 : 80);
  }

  function closeMobileSearch() {
    if (!searchBox) return;
    searchBox.classList.remove('mobile-open');
    mobileSearchButton?.setAttribute('aria-expanded', 'false');
    hideSearchResults();
    if (searchInput) searchInput.value = '';
    searchInput?.blur();
  }

  mobileSearchButton?.addEventListener('click', (event) => {
    event.preventDefault();
    if (searchBox?.classList.contains('mobile-open')) {
      closeMobileSearch();
    } else {
      openMobileSearch();
    }
  });

  function renderSearchResults(items) {
    if (!searchResults) return;

    currentSearchItems = Array.isArray(items) ? items : [];
    activeSearchIndex = -1;

    if (!currentSearchItems.length) {
      searchResults.innerHTML = '<p class="empty">Aucun résultat trouvé.</p>';
      return;
    }

    searchResults.innerHTML = currentSearchItems.map((item, index) => `
      <a class="result-item"
         data-idx="${index}"
         href="${escapeAttr(item.url || '#')}"
         role="option"
         aria-selected="false">
        <span class="result-type">${escapeHtml(item.type || 'Résultat')}</span>
        <span class="result-title">${escapeHtml(item.title || '')}</span>
        <span class="result-meta">${escapeHtml(item.meta || '')}</span>
      </a>
    `).join('');
  }

  function updateActiveSearchItem() {
    if (!searchResults) return;

    const elements = $$('.result-item', searchResults);
    elements.forEach((element, index) => {
      const active = index === activeSearchIndex;
      element.classList.toggle('active', active);
      element.setAttribute('aria-selected', String(active));
    });

    const activeElement = elements[activeSearchIndex];
    activeElement?.scrollIntoView({
      block: 'nearest',
      behavior: reduceMotion ? 'auto' : 'smooth'
    });
  }

  async function performSearch(term) {
    if (!searchResults) return;

    const query = String(term || '').trim();
    if (query.length < 2) {
      searchController?.abort();
      hideSearchResults();
      return;
    }

    if (searchController) searchController.abort();
    searchController = new AbortController();

    const requestId = ++searchSequence;
    searchResults.innerHTML =
      '<p class="empty" role="status">Recherche en cours…</p>';
    showSearchResults();

    try {
      const data = await fetchJson(
        apiUrl('CISCO_SEARCH_URL', 'search_api', { q: query }),
        { signal: searchController.signal }
      );

      if (requestId !== searchSequence) return;
      renderSearchResults(data.results || []);
      showSearchResults();
    } catch (error) {
      if (error.name === 'AbortError') return;
      if (requestId !== searchSequence) return;

      searchResults.innerHTML =
        `<p class="empty" role="alert">${escapeHtml(error.message)}</p>`;
      showSearchResults();
    }
  }

  searchInput?.addEventListener('input', () => {
    window.clearTimeout(searchTimer);
    const query = searchInput.value.trim();

    searchTimer = window.setTimeout(() => {
      performSearch(query);
    }, 240);
  });

  searchInput?.addEventListener('focus', () => {
    if (searchInput.value.trim().length >= 2 && currentSearchItems.length) {
      showSearchResults();
    }
  });

  searchInput?.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
      hideSearchResults();
      return;
    }

    if (searchResults?.hidden) return;
    const items = $$('.result-item', searchResults);
    if (!items.length) return;

    if (event.key === 'ArrowDown') {
      event.preventDefault();
      activeSearchIndex = (activeSearchIndex + 1) % items.length;
      updateActiveSearchItem();
    } else if (event.key === 'ArrowUp') {
      event.preventDefault();
      activeSearchIndex =
        (activeSearchIndex - 1 + items.length) % items.length;
      updateActiveSearchItem();
    } else if (event.key === 'Enter' && activeSearchIndex >= 0) {
      event.preventDefault();
      items[activeSearchIndex]?.click();
    }
  });

  searchInput?.addEventListener('blur', () => {
    window.setTimeout(() => {
      if (!searchResults?.contains(document.activeElement)) {
        hideSearchResults();
      }
    }, 140);
  });

  document.addEventListener('click', (event) => {
    if (
      searchBox &&
      !searchBox.contains(event.target) &&
      event.target !== mobileSearchButton
    ) {
      hideSearchResults();
      if (window.innerWidth <= MOBILE_BREAKPOINT) {
        searchBox.classList.remove('mobile-open');
        mobileSearchButton?.setAttribute('aria-expanded', 'false');
      }
    }
  });

  document.addEventListener('keydown', (event) => {
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
      event.preventDefault();
      if (window.innerWidth <= MOBILE_BREAKPOINT) openMobileSearch();
      else {
        searchInput?.focus();
        searchInput?.select();
      }
    }

    if (event.key === 'Escape') {
      hideSearchResults();
      closeAllDropdowns();
      setSidebar(false);
      if (window.innerWidth <= MOBILE_BREAKPOINT) closeMobileSearch();
    }
  });

  /* -------------------------------------------------------------------
     Modale de confirmation : un seul listener, focus et fermeture sûre
  ------------------------------------------------------------------- */
  const modalBackdrop = document.createElement('div');
  modalBackdrop.className = 'modal-backdrop';
  modalBackdrop.hidden = true;
  modalBackdrop.innerHTML = `
    <section class="modal-box"
             role="dialog"
             aria-modal="true"
             aria-labelledby="modal-title"
             aria-describedby="modal-msg"
             tabindex="-1">
      <span class="modal-kicker">CISCO KIT WEB</span>
      <h3 id="modal-title">Confirmation</h3>
      <p id="modal-msg">Voulez-vous vraiment effectuer cette action ?</p>
      <div class="modal-actions">
        <button type="button" class="btn secondary" data-modal-cancel>Annuler</button>
        <button type="button" class="btn primary" data-modal-confirm>Confirmer</button>
      </div>
    </section>
  `;
  document.body.appendChild(modalBackdrop);

  const modalBox = $('.modal-box', modalBackdrop);
  const modalTitle = $('#modal-title', modalBackdrop);
  const modalMessage = $('#modal-msg', modalBackdrop);
  const modalCancel = $('[data-modal-cancel]', modalBackdrop);
  const modalConfirm = $('[data-modal-confirm]', modalBackdrop);

  let modalCallback = null;
  let previousFocus = null;
  let modalOpen = false;

  function closeConfirmModal() {
    if (!modalOpen) return;
    modalOpen = false;
    modalBackdrop.classList.remove('open');
    modalBackdrop.hidden = true;
    document.body.classList.remove('modal-is-open');
    document.body.style.overflow = '';

    const callback = modalCallback;
    modalCallback = null;
    callback?.(false);

    if (previousFocus && typeof previousFocus.focus === 'function') {
      previousFocus.focus();
    }
  }

  function openConfirmModal(message, onConfirm, title = 'Confirmation') {
    previousFocus = document.activeElement;
    modalTitle.textContent = title;
    modalMessage.textContent = message;
    modalCallback = (confirmed) => {
      if (confirmed && typeof onConfirm === 'function') onConfirm();
    };

    modalBackdrop.hidden = false;
    modalOpen = true;
    document.body.classList.add('modal-is-open');
    document.body.style.overflow = 'hidden';

    requestAnimationFrame(() => {
      modalBackdrop.classList.add('open');
      modalBox.focus();
      modalCancel.focus();
    });
  }

  window.confirmModal = openConfirmModal;

  modalCancel.addEventListener('click', closeConfirmModal);

  modalConfirm.addEventListener('click', () => {
    const callback = modalCallback;
    modalCallback = null;
    modalOpen = false;
    modalBackdrop.classList.remove('open');
    modalBackdrop.hidden = true;
    document.body.classList.remove('modal-is-open');
    document.body.style.overflow = '';

    if (typeof callback === 'function') callback(true);
  });

  modalBackdrop.addEventListener('click', (event) => {
    if (event.target === modalBackdrop) closeConfirmModal();
  });

  document.addEventListener('keydown', (event) => {
    if (!modalOpen) return;

    if (event.key === 'Escape') {
      event.preventDefault();
      closeConfirmModal();
    } else if (event.key === 'Tab') {
      const focusable = $$('button:not([disabled]), [href], input:not([disabled])', modalBox)
        .filter((element) => element.offsetParent !== null);

      if (!focusable.length) return;
      const first = focusable[0];
      const last = focusable[focusable.length - 1];

      if (event.shiftKey && document.activeElement === first) {
        event.preventDefault();
        last.focus();
      } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault();
        first.focus();
      }
    }
  });

  /* -------------------------------------------------------------------
     Formulaires data-confirm
     requestSubmit conserve la validation HTML et le bouton déclencheur.
  ------------------------------------------------------------------- */
  document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement)) return;
    if (event.defaultPrevented) return;

    if (form.dataset.confirmed === '1') {
      delete form.dataset.confirmed;
      return;
    }

    const message = form.getAttribute('data-confirm');
    if (!message) return;

    event.preventDefault();

    const submitter = event.submitter ||
      form.querySelector('button[type="submit"], input[type="submit"]');

    const title = form.getAttribute('data-confirm-title') || 'Confirmation';

    openConfirmModal(message, () => {
      form.dataset.confirmed = '1';

      if (typeof form.requestSubmit === 'function') {
        if (submitter && submitter.form === form) {
          form.requestSubmit(submitter);
        } else {
          form.requestSubmit();
        }
      } else {
        // Fallback pour les anciens navigateurs.
        if (submitter?.name) {
          const hidden = document.createElement('input');
          hidden.type = 'hidden';
          hidden.name = submitter.name;
          hidden.value = submitter.value || '1';
          form.appendChild(hidden);
        }
        form.submit();
      }
    }, title);
  });

  /* -------------------------------------------------------------------
     Validation légère et accessible des champs requis
  ------------------------------------------------------------------- */
  function clearFieldError(field) {
    const label = field.closest('label');
    if (!label) return;
    label.classList.remove('has-error');
    label.querySelector('.field-error')?.remove();
    field.removeAttribute('aria-invalid');
  }

  function showFieldError(field, message = 'Ce champ est obligatoire.') {
    const label = field.closest('label');
    if (!label) return;

    label.classList.add('has-error');
    field.setAttribute('aria-invalid', 'true');

    let error = label.querySelector('.field-error');
    if (!error) {
      error = document.createElement('small');
      error.className = 'field-error';
      error.setAttribute('role', 'alert');
      label.appendChild(error);
    }
    error.textContent = message;
  }

  document.addEventListener('input', (event) => {
    const field = event.target;
    if (
      field.matches('input[required], select[required], textarea[required]') &&
      field.value.trim() !== ''
    ) {
      clearFieldError(field);
    }
  });

  document.addEventListener('change', (event) => {
    const field = event.target;
    if (
      field.matches('input[required], select[required], textarea[required]') &&
      field.value.trim() !== ''
    ) {
      clearFieldError(field);
    }
  });

  $$('form').forEach((form) => {
    form.addEventListener('submit', (event) => {
      if (form.getAttribute('data-no-validate') === '1') return;

      let firstInvalid = null;
      $$('input[required], select[required], textarea[required]', form).forEach((field) => {
        const isEmpty = field.type === 'checkbox' || field.type === 'radio'
          ? !field.checked
          : field.value.trim() === '';

        if (isEmpty) {
          showFieldError(field);
          if (!firstInvalid) firstInvalid = field;
        } else {
          clearFieldError(field);
        }
      });

      if (firstInvalid) {
        event.preventDefault();
        firstInvalid.focus();
      }
    });
  });

  /* -------------------------------------------------------------------
     Messages flash : fermeture manuelle et disparition progressive
  ------------------------------------------------------------------- */
  $$('.alert.success, .alert.error, .alert.warning, .alert.info').forEach((alert) => {
    if (alert.dataset.persistent === '1') return;

    const timeout = Number(alert.dataset.dismissAfter || 6500);
    if (!timeout || timeout < 1000) return;

    window.setTimeout(() => {
      if (!alert.isConnected) return;
      alert.classList.add('alert-is-hiding');
      window.setTimeout(() => alert.remove(), reduceMotion ? 0 : 420);
    }, timeout);
  });

  /* -------------------------------------------------------------------
     Petites améliorations d'ergonomie sans toucher au métier
  ------------------------------------------------------------------- */
  $$('a[href="#"]').forEach((link) => {
    link.addEventListener('click', (event) => event.preventDefault());
  });

  // Empêche les doubles soumissions accidentelles, sans bloquer les formulaires
  // qui portent data-allow-multiple ou qui utilisent une confirmation en attente.
  $$('form').forEach((form) => {
    form.addEventListener('submit', () => {
      if (form.dataset.allowMultiple === '1') return;
      const submitter = form.querySelector(
        'button[type="submit"]:not([disabled]), input[type="submit"]:not([disabled])'
      );
      if (!submitter) return;

      window.setTimeout(() => {
        if (!form.isConnected) return;
        submitter.dataset.originalText ??= submitter.innerHTML;
        submitter.disabled = true;
        submitter.classList.add('is-loading');
        submitter.setAttribute('aria-disabled', 'true');
      }, 0);
    });
  });

  // La touche Entrée dans une recherche ne doit pas déclencher un formulaire parent.
  searchInput?.setAttribute('autocomplete', 'off');

})();
