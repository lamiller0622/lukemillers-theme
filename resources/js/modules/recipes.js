// Recipes: archive filtering (tag chips + search) and the single recipe page
// (servings scaling, ingredient / step check-off, phone tabs). The markup is
// rendered by archive-recipe.blade.php and single-recipe.blade.php; nothing
// here is stored, so every visitor starts from the same page.

const fold = (s) => String(s || '')
  .normalize('NFD')
  .replace(/[\u0300-\u036f]/g, '')
  .toLowerCase();

/* -------------------------------------------------------------------------
 | Archive
 | ---------------------------------------------------------------------- */

function mountRecipesArchive(root) {
  const list = root.querySelector('[data-recipe-list]');
  if (!list) return;

  const chipsEl = root.querySelector('[data-recipe-chips]');
  const chips = chipsEl ? [...chipsEl.querySelectorAll('[data-tag]')] : [];
  const search = root.querySelector('[data-recipe-search]');
  const count = root.querySelector('[data-recipe-count]');
  const empty = root.querySelector('[data-recipe-empty]');

  const items = [...list.children].map((el) => ({
    el,
    tags: (el.dataset.tags || '').split(' ').filter(Boolean),
    search: fold(el.dataset.search),
  }));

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

    if (count) count.textContent = `${shown} ${shown === 1 ? 'recipe' : 'recipes'}`;
    if (empty) empty.hidden = shown !== 0;
  }

  function showActiveChip() {
    const active = chips.find((c) => c.dataset.tag === state.tag);
    // Only the phone layout scrolls the chips sideways.
    if (active && chipsEl.scrollWidth > chipsEl.clientWidth) {
      chipsEl.scrollTo({ left: active.offsetLeft - chipsEl.clientWidth / 2 + active.offsetWidth / 2 });
    }
  }

  if (chipsEl) {
    chipsEl.addEventListener('click', (e) => {
      const chip = e.target.closest('[data-tag]');
      if (!chip) return;
      state.tag = chip.dataset.tag;
      // Keep the choice in the URL so Back from a recipe returns to the same list.
      const url = state.tag
        ? `#tag=${encodeURIComponent(state.tag)}`
        : window.location.pathname + window.location.search;
      window.history.replaceState(null, '', url);
      apply();
    });
  }

  if (search) {
    search.addEventListener('input', () => { state.q = search.value; apply(); });
    state.q = search.value; // restored by the browser on Back
  }

  window.addEventListener('hashchange', () => {
    state.tag = tagFromHash();
    apply();
    showActiveChip();
  });

  state.tag = tagFromHash();
  apply();
  if (state.tag) showActiveChip();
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

function mountRecipe(root) {
  mountScale(root);
  mountChecklist(root);
  mountTabs(root);

  const print = root.querySelector('[data-recipe-print]');
  if (print) print.addEventListener('click', () => window.print());
}

export function mountRecipes() {
  document.querySelectorAll('[data-recipes-archive]').forEach(mountRecipesArchive);
  document.querySelectorAll('[data-recipe]').forEach(mountRecipe);
}
