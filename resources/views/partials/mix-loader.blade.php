{{--
  Shared loader for the Mixes / Video Mixes players.

  Owns everything about getting a (very large) media file loaded and keeping
  the listener's place in it:
    - resumes at the saved position on every load, including a page reload
    - never overwrites the saved position before the listener has played or seeked
    - reloads the source by itself when a load stalls or errors, at the same position
    - shows a "Try again" message once the automatic retries are used up
--}}
<script>
function createMixLoader(media, hooks = {}) {
  const MAX_RETRIES = 4;       // automatic reloads before asking the listener
  const STALL_MS = 15000;      // no bytes for this long while loading = stalled
  const NETWORK_LOADING = 2;

  let base = '';               // file URL without version / retry params
  let version = '';            // file mtime: a replaced file gets a new URL, so no stale cached ranges
  let key = '';                // localStorage key for the saved position
  let target = 0;              // where this load should start
  let lastTime = 0;            // last position reached while playing (for retries)
  let ready = false;           // metadata loaded for the current source
  let dirty = false;           // listener has played or seeked since the source was set
  let wantPlay = false;        // start playing as soon as possible
  let attempt = 0;             // 0 = first load, 1+ = retries
  let failed = false;
  let lastSaved = -1;
  let watchdog = 0;
  let retryTimer = 0;

  const setStatus = state => { if (hooks.onStatus) hooks.onStatus(state); };

  function readSaved() {
    try { return Number(localStorage.getItem(key) || 0) || 0; } catch (_) { return 0; }
  }

  function save(force) {
    if (!key || !ready || !dirty) return;
    const t = Math.floor(media.currentTime || 0);
    if (!force && Math.abs(t - lastSaved) < 2) return;
    lastSaved = t;
    try { localStorage.setItem(key, String(t)); } catch (_) {}
  }

  function versioned(url) {
    return version ? url + (url.includes('?') ? '&' : '?') + 'v=' + encodeURIComponent(version) : url;
  }

  function buildSrc() {
    let url = versioned(base);
    // From the second retry on, skip whatever the browser cached for this file.
    if (attempt > 1) url += (url.includes('?') ? '&' : '?') + 'r=' + Date.now();
    // Media fragment: the browser starts loading at the resume point instead of
    // fetching the start of the file and then seeking.
    if (target > 0) url += '#t=' + Math.floor(target);
    return url;
  }

  function clearTimers() {
    clearTimeout(watchdog);
    clearTimeout(retryTimer);
    watchdog = retryTimer = 0;
  }

  function armWatchdog() {
    clearTimeout(watchdog);
    watchdog = setTimeout(() => {
      if (ready || failed) return;
      // Only a load the browser is actively attempting counts as stalled; with
      // data saver / low power mode it may not fetch anything until play is pressed.
      if (media.networkState === NETWORK_LOADING || wantPlay) scheduleRetry();
    }, STALL_MS);
  }

  function attach() {
    clearTimers();
    ready = false;
    failed = false;
    media.src = buildSrc();
    media.load();
    armWatchdog();
  }

  function scheduleRetry() {
    if (!base || retryTimer) return;
    clearTimers();
    if (dirty) target = lastTime;
    if (attempt >= MAX_RETRIES) {
      failed = true;
      setStatus('failed');
      return;
    }
    attempt++;
    setStatus('retrying');
    retryTimer = setTimeout(attach, Math.min(8000, 500 * 2 ** (attempt - 1)));
  }

  function applyTarget() {
    if (!(target > 0)) return;
    const d = media.duration;
    if (isFinite(d) && target >= d - 3) { target = 0; return; }   // saved at the very end: start over
    if (Math.abs((media.currentTime || 0) - target) > 1) {
      try { media.currentTime = target; } catch (_) {}
    }
  }

  media.addEventListener('loadedmetadata', () => {
    clearTimers();
    applyTarget();
    ready = true;
    setStatus('ok');
    if (hooks.onReady) hooks.onReady();
    if (wantPlay) media.play().catch(() => {});
  });

  // Some browsers (iOS) drop a seek made before the media is playable; apply it again.
  const reapply = () => { if (ready && !dirty && target > 1 && (media.currentTime || 0) < 1) applyTarget(); };
  media.addEventListener('canplay', () => { reapply(); attempt = 0; });
  media.addEventListener('play', () => {
    wantPlay = true;
    reapply();
    if (failed) api.retry();             // pressing play after giving up = try again
    else if (!ready) armWatchdog();
  });
  media.addEventListener('playing', () => { dirty = true; attempt = 0; setStatus('ok'); });
  media.addEventListener('pause', () => { if (ready && !media.error) { wantPlay = false; save(true); } });
  media.addEventListener('seeked', () => { if (ready && (media.currentTime || 0) >= 1) { dirty = true; save(true); } });
  media.addEventListener('timeupdate', () => { if (ready && dirty) { lastTime = media.currentTime || 0; save(false); } });
  media.addEventListener('ended', () => {
    wantPlay = false;
    lastSaved = -1;
    try { localStorage.removeItem(key); } catch (_) {}
  });
  media.addEventListener('progress', () => { if (!ready && !failed && !retryTimer) armWatchdog(); });
  media.addEventListener('error', () => { if (base && media.error && media.error.code !== 1) scheduleRetry(); });

  window.addEventListener('pagehide', () => save(true));
  document.addEventListener('visibilitychange', () => { if (document.hidden) save(true); });
  window.addEventListener('online', () => { if (failed) api.retry(); });

  const api = {
    // Switch to another file. Resumes at its saved position.
    load({ url, v = '', storageKey = '', autoplay = false }) {
      save(true);                    // keep the place in the mix being left
      base = url;
      version = v ? String(v) : '';
      key = storageKey;
      target = readSaved();
      lastTime = target;
      lastSaved = -1;
      dirty = false;
      wantPlay = !!autoplay;
      attempt = 0;
      setStatus('ok');
      attach();
    },
    // Manual "Try again".
    retry() {
      if (!base) return;
      if (dirty) target = lastTime;
      attempt = 2;                   // bypass the browser cache straight away
      setStatus('retrying');
      attach();
    },
    // Jump to a time; works before the metadata has arrived too.
    seek(t, play = false) {
      target = lastTime = Math.max(0, t);
      dirty = true;
      try { media.currentTime = target; } catch (_) {}
      if (play) { wantPlay = true; media.play().catch(() => {}); }
    },
    // Current position, or where playback will resume while still loading.
    position() {
      return ready ? (media.currentTime || 0) : target;
    },
    versioned,
  };

  return api;
}
</script>
