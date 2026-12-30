// Recipes: archive filtering (tag chips or dropdown + search) and the single recipe page
// (servings scaling, ingredient / step check-off, phone tabs). The markup is
// rendered by archive-recipe.blade.php and single-recipe.blade.php. The only
// thing stored is the Home Screen app's favorites, and only on the device.

const fold = (s) => String(s || '')
  .normalize('NFD')
  .replace(/[\u0300-\u036f]/g, '')
  .toLowerCase();

/* -------------------------------------------------------------------------
 | Favorites (Home Screen app only)
 |
 | Recipe ids kept in this device's localStorage: private to the person, never
 | sent to the server, and separate from the site-wide Pinned category. The
 | heart buttons are in the markup for everyone but only shown, by _recipes.scss,
 | when the page runs as the Home Screen app (html.is-standalone).
 | ---------------------------------------------------------------------- */

const FAVORITES_KEY = 'lm:recipe-favorites';

const inApp = () => document.documentElement.classList.contains('is-standalone');

function readFavorites() {
  try {
    const ids = JSON.parse(window.localStorage.getItem(FAVORITES_KEY) || '[]');
    return new Set(Array.isArray(ids) ? ids.map(String) : []);
  } catch (e) {
    return new Set(); // storage blocked or unreadable: behave as if there are none
  }
}

function writeFavorites(ids) {
  try {
    window.localStorage.setItem(FAVORITES_KEY, JSON.stringify([...ids]));
  } catch (e) { /* storage blocked or full: the choice lasts for this page only */ }
}

// Wires every heart button under root. onChange(ids) runs after each change and
// whenever the page is shown again (Back from a recipe to the list).
function mountFavorites(root, onChange) {
  const buttons = [...root.querySelectorAll('[data-recipe-fav]')];
  if (!buttons.length) return;

  let ids = readFavorites();

  function render() {
    buttons.forEach((b) => b.setAttribute('aria-pressed', String(ids.has(b.dataset.recipeFav))));
    if (onChange) onChange(ids);
  }

  root.addEventListener('click', (e) => {
    const button = e.target.closest('[data-recipe-fav]');
    if (!button) return;
    const id = button.dataset.recipeFav;
    ids = readFavorites();
    if (ids.has(id)) ids.delete(id); else ids.add(id);
    writeFavorites(ids);
    render();
  });

  window.addEventListener('pageshow', () => { ids = readFavorites(); render(); });
  render();
}

/* -------------------------------------------------------------------------
 | Archive
 | ---------------------------------------------------------------------- */

function mountRecipesArchive(root) {
  const list = root.querySelector('[data-recipe-list]');
  if (!list) return;

  const chipsEl = root.querySelector('[data-recipe-chips]');
  const chips = chipsEl ? [...chipsEl.querySelectorAll('[data-tag]')] : [];
  const tagSelect = root.querySelector('[data-recipe-tag-select]'); // phones show this instead of the chips
  const search = root.querySelector('[data-recipe-search]');
  const count = root.querySelector('[data-recipe-count]');
  const empty = root.querySelector('[data-recipe-empty]');

  const items = [...list.children].map((el) => ({
    el,
    id: el.dataset.id || '',
    tags: (el.dataset.tags || '').split(' ').filter(Boolean),
    search: fold(el.dataset.search),
  }));

  // Home Screen app: favorites are lifted into their own group above the rest.
  const favSection = root.querySelector('[data-recipe-favs]');
  const favList = root.querySelector('[data-recipe-fav-list]');
  const restTitle = root.querySelector('[data-recipe-rest-title]');

  function showGroups() {
    if (!favSection || !favList) return;
    const favShown = items.some((item) => item.el.parentNode === favList && !item.el.hidden);
    const restShown = items.some((item) => item.el.parentNode === list && !item.el.hidden);
    favSection.hidden = !favShown;
    if (restTitle) restTitle.hidden = !(favShown && restShown);
  }

  function groupFavorites(ids) {
    if (!favList) return;
    const grouped = inApp();
    // Appending in the original order keeps both lists sorted as the page was.
    items.forEach((item) => (grouped && ids.has(item.id) ? favList : list).appendChild(item.el));
    showGroups();
  }

  const known = new Set(chips.map((c) => c.dataset.tag));
  const state = { tag: '', q: '' };

  const tagFromHash = () => {
    const m = /^#tag=(.+)$/.exec(window.location.hash);
    if (!m) return '';
    let slug = m[1];
    try { slug = decodeURIComponent(slug); } catch (e) { /* keep as typed */ }
    return known.has(slug) ? slug : '';
  };

  function apply() {
    const words = fold(state.q).split(/\s+/).filter(Boolean);
    let shown = 0;

    items.forEach((item) => {
      const match = (!state.tag || item.tags.includes(state.tag))
        && words.every((w) => item.search.includes(w));
      item.el.hidden = !match;
      if (match) shown += 1;
    });

    chips.forEach((chip) => {
      const on = chip.dataset.tag === state.tag;
      chip.classList.toggle('rc-chip--on', on);
      chip.setAttribute('aria-pressed', String(on));
    });
    if (tagSelect) tagSelect.value = state.tag;

    if (count) count.textContent = `${shown} ${shown === 1 ? 'recipe' : 'recipes'}`;
    if (empty) empty.hidden = shown !== 0;
    showGroups();
  }

  function chooseTag(tag) {
    state.tag = known.has(tag) ? tag : '';
    // Keep the choice in the URL so Back from a recipe returns to the same list.
    const url = state.tag
      ? `#tag=${encodeURIComponent(state.tag)}`
      : window.location.pathname + window.location.search;
    window.history.replaceState(null, '', url);
    apply();
  }

  if (chipsEl) {
    chipsEl.addEventListener('click', (e) => {
      const chip = e.target.closest('[data-tag]');
      if (chip) chooseTag(chip.dataset.tag);
    });
  }

  if (tagSelect) {
    tagSelect.addEventListener('change', () => chooseTag(tagSelect.value));
  }

  if (search) {
    search.addEventListener('input', () => { state.q = search.value; apply(); });
    state.q = search.value; // restored by the browser on Back
  }

  window.addEventListener('hashchange', () => {
    state.tag = tagFromHash();
    apply();
  });

  state.tag = tagFromHash();
  apply();
  mountFavorites(root, groupFavorites);
}

/* -------------------------------------------------------------------------
 | Single recipe
 | ---------------------------------------------------------------------- */

const FRACTIONS = [
  [0, ''], [0.125, '⅛'], [0.25, '¼'], [1 / 3, '⅓'], [0.375, '⅜'], [0.5, '½'],
  [0.625, '⅝'], [2 / 3, '⅔'], [0.75, '¾'], [0.875, '⅞'], [1, ''],
];

// 2.5 → "2½". Mirrors recipe_format_qty() in app/recipes.php.
export function formatQty(n) {
  if (!(n > 0)) return '';

  let whole = Math.floor(n + 1e-9);
  const rest = n - whole;
  let best = FRACTIONS[0];
  FRACTIONS.forEach((f) => {
    if (Math.abs(rest - f[0]) < Math.abs(rest - best[0]) - 1e-9) best = f;
  });
  if (best[0] === 1) whole += 1;

  const out = (whole ? String(whole) : '') + best[1];
  return out !== '' ? out : String(Number(n.toFixed(2)));
}

const BATCHES = [0.5, 1, 1.5, 2, 3, 4];

function mountScale(root) {
  const control = root.querySelector('[data-recipe-scale]');
  const amounts = [...root.querySelectorAll('.rd-qty[data-qty]')];
  if (!control || !amounts.length) return;

  // Spelled-out units follow their amount: "1 cup" ↔ "2 cups". At the original
  // size the unit is always shown exactly as the recipe was written.
  const units = [...root.querySelectorAll('.rd-unit')].map((el) => {
    const qtys = el.closest('.rd-amt')?.querySelectorAll('.rd-qty[data-qty]') || [];
    return { el, written: el.textContent, qty: qtys[qtys.length - 1] };
  }).filter((u) => u.qty);

  const less = control.querySelector('[data-scale="less"]');
  const more = control.querySelector('[data-scale="more"]');
  const value = control.querySelector('[data-scale-value]');
  const base = parseInt(root.dataset.servings, 10) || 0;

  // With a known number of servings step through people; otherwise through batch sizes.
  const state = base
    ? { at: base, min: 1, max: Math.max(12, base * 3) }
    : { at: BATCHES.indexOf(1), min: 0, max: BATCHES.length - 1 };

  function render() {
    const factor = base ? state.at / base : BATCHES[state.at];
    value.textContent = base ? String(state.at) : `${formatQty(factor)}×`;
    less.disabled = state.at <= state.min;
    more.disabled = state.at >= state.max;
    amounts.forEach((el) => { el.textContent = formatQty(parseFloat(el.dataset.qty) * factor); });
    units.forEach(({ el, written, qty }) => {
      const many = parseFloat(qty.dataset.qty) * factor > 1 + 1e-9;
      el.textContent = factor === 1 ? written : el.dataset[many ? 'many' : 'one'];
    });
  }

  less.addEventListener('click', () => { state.at = Math.max(state.min, state.at - 1); render(); });
  more.addEventListener('click', () => { state.at = Math.min(state.max, state.at + 1); render(); });

  control.hidden = false;
  render();
}

function mountChecklist(root) {
  const boxes = [...root.querySelectorAll('[data-ing]')];
  const steps = [...root.querySelectorAll('[data-step]')];
  const gotBadges = root.querySelectorAll('[data-got-badge]');
  const doneBadges = root.querySelectorAll('[data-done-badge]');
  const progress = root.querySelectorAll('[data-progress]');

  function render() {
    const got = boxes.filter((b) => b.checked).length;
    const done = steps.filter((s) => s.getAttribute('aria-pressed') === 'true').length;

    boxes.forEach((b) => b.closest('.rd-ing').classList.toggle('rd-ing--done', b.checked));
    gotBadges.forEach((el) => { el.textContent = `${got}/${boxes.length}`; });
    doneBadges.forEach((el) => { el.textContent = `${done}/${steps.length}`; });
    progress.forEach((el) => { el.textContent = `${done} of ${steps.length} steps done`; });
  }

  boxes.forEach((b) => b.addEventListener('change', render));
  steps.forEach((step) => step.addEventListener('click', () => {
    const on = step.getAttribute('aria-pressed') !== 'true';
    step.setAttribute('aria-pressed', String(on));
    step.classList.toggle('rd-step--done', on);
    render();
  }));

  render();
}

function mountTabs(root) {
  const tablist = root.querySelector('[data-recipe-tabs]');
  if (!tablist) return;

  const tabs = [...tablist.querySelectorAll('[role="tab"]')];
  const panelOf = (tab) => document.getElementById(tab.getAttribute('aria-controls'));

  // The "off" class only hides a panel in the phone layout (see _recipes.scss),
  // so the desktop columns and the printed page always show both.
  function select(tab) {
    tabs.forEach((t) => {
      const on = t === tab;
      t.setAttribute('aria-selected', String(on));
      t.tabIndex = on ? 0 : -1;
      const panel = panelOf(t);
      if (panel) panel.classList.toggle('rd-panel--off', !on);
    });
  }

  tabs.forEach((tab, i) => {
    tab.addEventListener('click', () => select(tab));
    tab.addEventListener('keydown', (e) => {
      if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
      const next = tabs[(i + (e.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length];
      select(next);
      next.focus();
    });
  });

  select(tabs.find((t) => t.getAttribute('aria-selected') === 'true') || tabs[0]);
  root.classList.add('is-enhanced');

  // While the tabs are stuck to the top they make room for the site menu button.
  const sentinel = root.querySelector('[data-recipe-tabs-sentinel]');
  if (sentinel && 'IntersectionObserver' in window) {
    new IntersectionObserver(([entry]) => {
      tablist.classList.toggle('is-stuck', !entry.isIntersecting && entry.boundingClientRect.top < 0);
    }).observe(sentinel);
  }
}

// Photos: without this each thumbnail is a plain link to its full image. Here
// they open in a viewer over the page instead (arrows, swipe, Escape).
function mountPhotos(root) {
  const links = [...root.querySelectorAll('[data-recipe-photos] [data-photo]')];
  if (!links.length) return;

  const icon = (d) => `<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="${d}"/></svg>`;
  const viewer = document.createElement('div');
  viewer.className = 'rd-viewer rd-noprint';
  viewer.hidden = true;
  viewer.setAttribute('role', 'dialog');
  viewer.setAttribute('aria-modal', 'true');
  viewer.setAttribute('aria-label', 'Photos');
  viewer.innerHTML = `
    <button type="button" class="rd-viewer-btn rd-viewer-close" aria-label="Close photos">${icon('M6 6l12 12M18 6L6 18')}</button>
    <button type="button" class="rd-viewer-btn rd-viewer-prev" aria-label="Previous photo">${icon('M15 18l-6-6 6-6')}</button>
    <img class="rd-viewer-img" alt="" sizes="100vw">
    <button type="button" class="rd-viewer-btn rd-viewer-next" aria-label="Next photo">${icon('M9 18l6-6-6-6')}</button>
    <p class="rd-viewer-count" aria-live="polite"></p>`;
  root.appendChild(viewer);

  const img = viewer.querySelector('img');
  const count = viewer.querySelector('.rd-viewer-count');
  const closeBtn = viewer.querySelector('.rd-viewer-close');
  const prev = viewer.querySelector('.rd-viewer-prev');
  const next = viewer.querySelector('.rd-viewer-next');
  const many = links.length > 1;
  prev.hidden = next.hidden = !many;

  let at = 0;
  let opener = null;

  function show(i) {
    at = (i + links.length) % links.length;
    const link = links[at];
    // Clear the old picture first so it never shows under the new one's size.
    img.removeAttribute('srcset');
    img.removeAttribute('src');
    img.width = Number(link.dataset.width) || 0;
    img.height = Number(link.dataset.height) || 0;
    img.alt = link.querySelector('img')?.alt || '';
    if (link.dataset.srcset) img.srcset = link.dataset.srcset;
    img.src = link.href;
    count.textContent = many ? `${at + 1} / ${links.length}` : '';
  }

  function close() {
    if (viewer.hidden) return;
    viewer.hidden = true;
    document.documentElement.style.overflow = '';
    if (opener) opener.focus({ preventScroll: true });
  }

  links.forEach((link, i) => link.addEventListener('click', (e) => {
    // Leave "open in a new tab" clicks to the browser.
    if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0) return;
    e.preventDefault();
    opener = link;
    show(i);
    viewer.hidden = false;
    document.documentElement.style.overflow = 'hidden';
    closeBtn.focus();
  }));

  closeBtn.addEventListener('click', close);
  prev.addEventListener('click', () => show(at - 1));
  next.addEventListener('click', () => show(at + 1));
  viewer.addEventListener('click', (e) => { if (e.target === viewer) close(); });

  viewer.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') close();
    else if (many && e.key === 'ArrowLeft') show(at - 1);
    else if (many && e.key === 'ArrowRight') show(at + 1);
    else if (e.key === 'Tab') {
      // Keep the keyboard inside the viewer while it is open.
      const stops = [closeBtn, prev, next].filter((b) => !b.hidden);
      const here = stops.indexOf(document.activeElement);
      e.preventDefault();
      stops[(here + (e.shiftKey ? -1 : 1) + stops.length) % stops.length].focus();
    }
  });

  let startX = null;
  viewer.addEventListener('touchstart', (e) => { startX = e.touches.length === 1 ? e.touches[0].clientX : null; }, { passive: true });
  viewer.addEventListener('touchend', (e) => {
    if (startX === null || !many) return;
    const dx = e.changedTouches[0].clientX - startX;
    startX = null;
    if (Math.abs(dx) > 40) show(at + (dx < 0 ? 1 : -1));
  });
}

function mountRecipe(root) {
  mountScale(root);
  mountChecklist(root);
  mountTabs(root);
  mountPhotos(root);
  mountFavorites(root);

  const print = root.querySelector('[data-recipe-print]');
  if (print) print.addEventListener('click', () => window.print());
}

export function mountRecipes() {
  document.querySelectorAll('[data-recipes-archive]').forEach(mountRecipesArchive);
  document.querySelectorAll('[data-recipe]').forEach(mountRecipe);
}
