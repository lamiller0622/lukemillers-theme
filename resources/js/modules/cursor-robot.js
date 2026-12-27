/**
 * Tiny pixel-robot cursor
 * - Follows pointer with easing
 * - Blinks occasionally
 * - Adds .cursor-hover + .robot-wave on interactive hovers
 * - Jumps in the hole of node when link is clicked, and stays down there
 *   until the next page takes over
 * - Pauses when the page is hidden and resumes when it is shown again
 *   (including a return from the browser's back/forward cache)
 * Returns { unmount, goto, jumpInto, release }.
 */
export function mountPixelRobot({
  hoverSelector   = 'a, button, [role="button"], .glide__arrow',
  size            = 64,
  ease            = 0.18,
  blinkEveryMin   = 2500,
  blinkEveryMax   = 6000,
  returnAfter     = 10000, // if still on this page this long after jumping in, climb back out
} = {}) {
  // Respect device & a11y
  if (window.matchMedia('(pointer: coarse)').matches) return () => {};
  if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return () => {};

  const host = document.getElementById('robot-cursor');
  if (!host) return () => {};

  const eyelid = host.querySelector('#eyelid');
  if (!eyelid) return () => {};

  const root = document.documentElement;

  host.style.width  = `${size}px`;
  host.style.height = `${size}px`;

  // ---- Follow pointer ---------------------------------------------------
  let tx = window.innerWidth / 2;
  let ty = window.innerHeight / 2;
  let x  = tx;
  let y  = ty;
  let rafId;
  let takeover = false;   // true while the robot is walking to / sitting in a hole
  let pointer = null;     // last real pointer position, kept while takeover is on

  const updateTarget = (e) => {
    // Use clientX/Y so it’s viewport-relative (works with fixed positioning)
    pointer = { x: e.clientX, y: e.clientY };
    if (takeover) return;
    tx = pointer.x;
    ty = pointer.y;
  };

  const tick = () => {
    x += (tx - x) * ease;
    y += (ty - y) * ease;
    host.style.left = `${Math.round(x)}px`;
    host.style.top  = `${Math.round(y)}px`;
    rafId = requestAnimationFrame(tick);
  };

  // ---- Hover states (wave + subtle scale) -------------------------------
  const onOver = (e) => {
    if (!e.target.closest(hoverSelector)) return;
    root.classList.add('cursor-hover', 'robot-wave');
  };
  const onOut = (e) => {
    if (!e.target.closest(hoverSelector)) return;
    root.classList.remove('cursor-hover', 'robot-wave');
  };

  // Optional: one-off wave on click
  const onDown = (e) => {
    if (!e.target.closest(hoverSelector)) return;
    root.classList.add('robot-wave');
    setTimeout(() => root.classList.remove('robot-wave'), 600);
  };

  // ---- Blink loop -------------------------------------------------------
  let blinkTimer = null;
  const scheduleBlink = () => {
    const delay = Math.floor(Math.random() * (blinkEveryMax - blinkEveryMin)) + blinkEveryMin;
    blinkTimer = window.setTimeout(() => {
      eyelid.setAttribute('height', '4');
      blinkTimer = window.setTimeout(() => {
        eyelid.setAttribute('height', '0');
        scheduleBlink();
      }, 90);
    }, delay);
  };

  // ---- Start / stop -----------------------------------------------------
  // start() reveals the robot and wires everything up; stop() undoes it.
  // Both are safe to call repeatedly, so the cursor can be paused when the
  // page is hidden and brought back when it is shown again.
  let running = false;

  const start = () => {
    if (running) return;
    running = true;

    root.classList.add('robot-cursor-ready');
    document.body.classList.add('robot-cursor-ready');
    host.style.opacity = '1';

    // Prefer pointer events; add mousemove as a harmless fallback
    window.addEventListener('pointermove', updateTarget, { passive: true });
    window.addEventListener('mousemove',   updateTarget, { passive: true });
    document.addEventListener('mouseover', onOver);
    document.addEventListener('mouseout',  onOut);
    document.addEventListener('mousedown', onDown);

    rafId = requestAnimationFrame(tick);
    scheduleBlink();
  };

  const stop = () => {
    if (!running) return;
    running = false;

    cancelAnimationFrame(rafId);
    window.removeEventListener('pointermove', updateTarget);
    window.removeEventListener('mousemove', updateTarget);
    document.removeEventListener('mouseover', onOver);
    document.removeEventListener('mouseout',  onOut);
    document.removeEventListener('mousedown', onDown);
    if (blinkTimer) clearTimeout(blinkTimer);
    eyelid.setAttribute('height', '0');
    host.style.opacity = '0';
    root.classList.remove('robot-cursor-ready', 'cursor-hover', 'robot-wave');
    document.body.classList.remove('robot-cursor-ready');
  };

  // ---- Jumping in hole -------------------------------------------------------

  const easeOutQuad = (t) => 1 - (1 - t) * (1 - t);

  let exitRun     = 0;    // bumped whenever an exit is called off, so its pending steps do nothing
  let jumpTimer   = null;
  let returnTimer = null;

  const cancelExit = () => {
    exitRun++;
    clearTimeout(jumpTimer);
    clearTimeout(returnTimer);
  };

  const goto = (px, py, { duration = 600 } = {}) => new Promise((resolve) => {
    takeover = true;
    const run = exitRun;
    const sx = x, sy = y;
    const dx = px - sx, dy = py - sy;
    const t0 = performance.now();
    const step = (now) => {
      if (run !== exitRun) return;
      const t = Math.min(1, (now - t0) / duration);
      const e = easeOutQuad(t);
      tx = sx + dx * e;
      ty = sy + dy * e;
      if (t < 1) requestAnimationFrame(step);
      else resolve();
    };
    requestAnimationFrame(step);
  });

  // Plays the jump, then leaves the robot hidden in the hole. It stays there
  // until the page is replaced; release() (or the returnAfter safety net, for
  // a navigation that never happens) brings it back.
  const jumpInto = (hotspotEl, { duration = 450 } = {}) => new Promise((resolve) => {
    takeover = true;
    const run = exitRun;

    // center of hotspot
    const r = hotspotEl.getBoundingClientRect();
    tx = r.left + r.width / 2;
    ty = r.top  + r.height / 2;

    root.classList.add('robot-is-jumping');

    clearTimeout(jumpTimer);
    jumpTimer = window.setTimeout(() => {
      if (run !== exitRun) return;
      // Swap the finished animation for the hidden state in one go, so there
      // is no frame in between where the robot is drawn again.
      root.classList.add('robot-is-gone');
      root.classList.remove('robot-is-jumping');

      clearTimeout(returnTimer);
      returnTimer = window.setTimeout(release, returnAfter);
      resolve();
    }, duration);
  });

  // Out of the hole and back to following the pointer.
  const release = () => {
    cancelExit();
    takeover = false;
    if (pointer) { tx = pointer.x; ty = pointer.y; }
    root.classList.remove('robot-is-jumping', 'robot-is-gone');
    document.dispatchEvent(new CustomEvent('robot:return'));
  };

  // ---- Page lifecycle ---------------------------------------------------
  // A page restored from the back/forward cache does not run its scripts
  // again; it only gets pageshow. So pause on pagehide and pick up again on
  // pageshow, undoing whatever an exit jump left behind.
  const onPageHide = () => {
    cancelExit();
    stop();
  };
  const onPageShow = (e) => {
    if (e.persisted) release();
    start();
  };
  window.addEventListener('pagehide', onPageHide);
  window.addEventListener('pageshow', onPageShow);

  // ---- Cleanup/unmount --------------------------------------------------
  const unmount = () => {
    window.removeEventListener('pagehide', onPageHide);
    window.removeEventListener('pageshow', onPageShow);
    cancelExit();
    stop();
    root.classList.remove('robot-is-jumping', 'robot-is-gone');
  };

  start();

  return { unmount, goto, jumpInto, release };
}
