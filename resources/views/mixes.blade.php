{{--
  Template Name: Mixes
--}}
@extends('layouts.app')

@push('head')
  <meta property="og:image" content="https://lukemiller.io/wp-content/uploads/2025/10/cropped-robot.png">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover" />
  <meta property="og:title" content="Lukes Mixes">
  <meta property="og:type" content="music.song">
  <meta name="twitter:card" content="summary_large_image">
  <title>Mixes 2024 (Reprise) — Luke Miller</title>
@endpush

@section('content')

@php
  // Mix posts (Mixes → admin). Falls back to the legacy page repeater if none exist.
  $mixes = \App\get_mixes('audio');
@endphp

  <div id="vanta-bg-disc" aria-hidden="true"></div>

  <div class="wrap">
    <div class="player">

      <div class="mix-header">
        <label for="mixPicker" class="small">Choose Mix</label>
        <select id="mixPicker" class="mix-select"></select>
      </div>

      <div class="mix-main">
        <figure class="mix-cover">
          <img id="mixCover" src="" alt="" width="724" height="724" hidden>
        </figure>

        <div class="mix-body">
          <h1 id="mixTitle" class="sr-only">Mixes</h1>

          <audio id="audio" preload="metadata" controls playsinline></audio>

          <div class="controls">
            <button id="prev" class="btn-primary icon-btn">
              <svg aria-hidden="true" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M15 18l-6-6 6-6"></path>
              </svg>
              <span>Prev<span class="icon-btn__long"> track</span></span>
            </button>
            <button id="next" class="btn-primary icon-btn">
              <span>Next<span class="icon-btn__long"> track</span></span>
              <svg aria-hidden="true" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M9 6l6 6-6 6"></path>
              </svg>
            </button>
            <a id="downloadLink" class="mix-download" href="https://lukemiller.io/wp-content/mixes_2024_faststart.m4a" download>
              ⤓ Download
            </a>
          </div>

          <p class="now-playing">Now playing: <strong id="nowPlaying"></strong></p>
          <p id="mixStatus" class="mix-status" role="status" hidden>
            <span id="mixStatusText"></span>
            <button id="mixRetry" type="button" hidden>Try again</button>
          </p>
          <p class="time sr-only"><span id="cur">00:00</span> / <span id="dur">—:—</span></p>
        </div>
      </div>
    </div>

    <ul id="chapters" class="chapters"></ul>

  </div>

  <!-- <div class="sticky-footer">You can keep your phone locked and skip chapters outside of webpage.</div> -->
@endsection

@push('scripts')
<script src="https://cdn.jsdelivr.net/npm/three@0.134.0/build/three.min.js" defer></script>
<script src="https://cdn.jsdelivr.net/npm/vanta@0.5.24/dist/vanta.rings.min.js" defer></script>
<script>
  (function () {
    let vanta;
    const start = () => {
      const prefersReduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
      if (prefersReduced) return;

      if (!vanta && window.VANTA && document.getElementById('vanta-bg-disc')) {
        vanta = VANTA.RINGS({
          el: "#vanta-bg-disc",
          mouseControls: true,
          touchControls: true,
          gyroControls: false,
          minHeight: 200.00,
          minWidth: 200.00,
          scale: 1.00,
          scaleMobile: 1.00,
          THREE: window.THREE,
          backgroundColor: 0x0a2f1e,
        });
      }
    };

    window.addEventListener('DOMContentLoaded', start);
    window.addEventListener('beforeunload', () => { if (vanta && vanta.destroy) vanta.destroy(); });
  })();
</script>
@include('partials.mix-loader')
<script>
/* =========================
   MIX DATA 
   ========================= */
const MIXES = {!! json_encode($mixes, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE) !!};


/* =========================
   DOM
   ========================= */
const $ = s => document.querySelector(s);
const audio   = $('#audio');
const ul      = $('#chapters');
const cur     = $('#cur');
const dur     = $('#dur');
const prevBtn = $('#prev');
const nextBtn = $('#next');
const picker  = $('#mixPicker');
const titleEl = $('#mixTitle');
const dl      = $('#downloadLink');
const cover   = $('#mixCover');
const nowEl   = $('#nowPlaying');
const wrap    = $('.wrap');
const statusEl   = $('#mixStatus');
const statusText = $('#mixStatusText');
const retryBtn   = $('#mixRetry');
const COVER_SHRINK_RANGE = 140; // px of list scroll over which the cover shrinks to half (mobile)
const SCROLL_AFTER_INDEX = 5;

let AUDIO_URL = "";
let chapters = [];
let KEY = "";
let currentMix = null;
let lastChapterIdx = -1;
let lastScrolledIdx = -1;

/* =========================
   Utils
   ========================= */

function scrollActiveIntoView(idx) {
  if (!ul) return;
  if (idx < SCROLL_AFTER_INDEX) return;           // ignore early chapters
  if (idx === lastScrolledIdx) return;            // only once per chapter
  const li = ul.children[idx];
  if (!li) return;
  li.scrollIntoView({ block: 'center', behavior: 'smooth' });
  lastScrolledIdx = idx;
}

function fmt(t){
  t = Math.max(0, Math.floor(t));
  const h = Math.floor(t/3600), m = Math.floor((t%3600)/60), s = t%60;
  return h ? `${h}:${String(m).padStart(2,'0')}:${String(s).padStart(2,'0')}`
           : `${String(m).padStart(2,'0')}:${String(s).padStart(2,'0')}`;
}
function chapterIndexAt(t){
  let idx = 0;
  for (let i=0;i<chapters.length;i++){ if (t+0.001 >= chapters[i][0]) idx=i; else break; }
  return idx;
}
function qs(name){ const v=new URLSearchParams(location.search).get(name); return v?decodeURIComponent(v):null; }
function setQS(name,val){ const u=new URL(location.href); u.searchParams.set(name,val); history.replaceState(null,'',u.toString()); }



/* =========================
   UI: cover shrinks as the track list scrolls (mobile, via --cover-scale)
   ========================= */
let coverRaf = 0;
function updateCoverScale(){
  coverRaf = 0;
  if (!wrap || !ul) return;
  const t = Math.min(1, Math.max(0, ul.scrollTop / COVER_SHRINK_RANGE));
  wrap.style.setProperty('--cover-scale', String(1 - 0.5 * t));
}
if (ul) ul.addEventListener('scroll', () => { if (!coverRaf) coverRaf = requestAnimationFrame(updateCoverScale); }, { passive: true });

/* =========================
   UI: chapter list
   ========================= */
function buildChapterList(){
  ul.innerHTML = '';
  chapters.forEach(([start, title])=>{
    const li = document.createElement('li');
    const b  = document.createElement('button'); b.className='jump'; b.textContent=fmt(start);
    b.addEventListener('click', ()=>{ loader.seek(start + 0.01, true); highlight(); });
    const span = document.createElement('span'); span.className='title'; span.textContent=title;
    li.appendChild(b); li.appendChild(span); ul.appendChild(li);
  });
}
function highlight(){
  const idx = chapterIndexAt(loader.position());
  [...ul.children].forEach((li,i)=>li.classList.toggle('active', i===idx));
  if (nowEl && chapters[idx]) nowEl.textContent = chapters[idx][1];
  scrollActiveIntoView(idx);
}

/* =========================
   Media Session
   ========================= */
function seedBaseMetadata(mix){
  if (!('mediaSession' in navigator)) return;
  // Keep the same static "album" naming style your old working snippet used
  navigator.mediaSession.metadata = new MediaMetadata({
    title: mix.title,
    artist: mix.artist,
    album:  mix.album || "Mixes",
    artwork: [{ src: mix.artwork, sizes: "1024x1024", type: "image/jpeg" }]
  });
}
function updateMediaSessionForChapter(idx){
  if (!('mediaSession' in navigator)) return;
  const [start, title] = chapters[idx] || [0,""];
  const currentArtwork = (navigator.mediaSession.metadata && navigator.mediaSession.metadata.artwork) || undefined;
  navigator.mediaSession.metadata = new MediaMetadata({
    title: `${title} — ${titleEl?.textContent || ''}`,
    artist: (navigator.mediaSession.metadata && navigator.mediaSession.metadata.artist) || '',
    album:  (navigator.mediaSession.metadata && navigator.mediaSession.metadata.album)  || '',
    artwork: currentArtwork
  });
  try{
    navigator.mediaSession.setPositionState({
      duration: isFinite(audio.duration) ? audio.duration : 0,
      playbackRate: audio.playbackRate || 1,
      position: audio.currentTime || 0
    });
  }catch(_){}
}
function maybeUpdateChapterMetadata(){
  const idx = chapterIndexAt(loader.position());
  if (idx !== lastChapterIdx){ lastChapterIdx = idx; updateMediaSessionForChapter(idx); }
}

function bindRemoteControls(){
  if (!('mediaSession' in navigator)) return;
  // Delegate to buttons (like your old working code)
  navigator.mediaSession.setActionHandler('previoustrack', () => prevBtn.onclick());
  navigator.mediaSession.setActionHandler('nexttrack',     () => nextBtn.onclick());
  navigator.mediaSession.setActionHandler('seekto',        d => { loader.seek(d.seekTime || loader.position()); });
}

/* =========================
   Prev/Next (same as old)
   ========================= */
prevBtn.onclick = () => {
  const idx = chapterIndexAt(loader.position());
  const target = Math.max(0, idx - 1);
  loader.seek(chapters[target][0] + 0.01, true);
  highlight();
};
nextBtn.onclick = () => {
  const idx = chapterIndexAt(loader.position());
  const target = Math.min(chapters.length - 1, idx + 1);
  loader.seek(chapters[target][0] + 0.01, true);
  highlight();
};

/* =========================
   Load / switch mix
   ========================= */
// Loading, resuming at the saved position and recovering from stalled or
// failed loads all live in the shared loader (partials/mix-loader.blade.php).
const loader = createMixLoader(audio, {
  onReady(){
    // Set base metadata for THIS source, then bind handlers (iOS quirk)
    if (currentMix) seedBaseMetadata(currentMix);
    bindRemoteControls();

    dur.textContent = fmt(audio.duration || 0);
    cur.textContent = fmt(loader.position());

    // Initialize chapter metadata now that the saved position is restored
    lastChapterIdx = -1;
    maybeUpdateChapterMetadata();
    highlight();
  },
  onStatus(state){
    if (!statusEl) return;
    statusEl.hidden = state === 'ok';
    statusText.textContent = state === 'failed' ? "Couldn't load this mix." : state === 'retrying' ? 'Reconnecting…' : '';
    retryBtn.hidden = state !== 'failed';
  }
});
if (retryBtn) retryBtn.addEventListener('click', () => loader.retry());

function loadMix(slug, opts={autoplay:false}){
  const mix = MIXES.find(m=>m.slug===slug) || MIXES[0];
  currentMix = mix;

  // Update URL + UI
  setQS('mix', mix.slug);
  if (picker) picker.value = mix.slug;
  if (titleEl) titleEl.textContent = mix.title;
  if (cover) {
    cover.hidden = !mix.artwork;
    cover.src = mix.artwork || '';
    cover.alt = mix.artwork ? `${mix.title} cover` : '';
  }

  AUDIO_URL = mix.audioUrl;
  chapters  = mix.chapters.slice();
  KEY = "mix_progress_" + AUDIO_URL;
  lastChapterIdx = -1;
  lastScrolledIdx = -1;
  dur.textContent = '—:—';

  // Set the source; the loader resumes where this mix was left off
  loader.load({ url: AUDIO_URL, v: mix.v, storageKey: KEY, autoplay: !!opts.autoplay });
  if (dl) dl.href = loader.versioned(mix.audioUrl);

  // Build the list immediately, already pointing at the saved position
  buildChapterList();
  highlight();
  cur.textContent = fmt(loader.position());
  updateCoverScale();
}

/* =========================
   Time listeners
   ========================= */
audio.addEventListener('timeupdate', () => {
  cur.textContent = fmt(loader.position());
  highlight();
  maybeUpdateChapterMetadata();
});
audio.addEventListener('ratechange', () => {
  if (!('mediaSession' in navigator)) return;
  try {
    navigator.mediaSession.setPositionState({
      duration: isFinite(audio.duration) ? audio.duration : 0,
      playbackRate: audio.playbackRate || 1,
      position: audio.currentTime || 0
    });
  } catch(_) {}
});

/* =========================
   Init
   ========================= */
(function init(){
  // Populate picker
  if (picker) {
    picker.innerHTML = '';
    MIXES.forEach(m => { const o=document.createElement('option'); o.value=m.slug; o.textContent=m.title; picker.appendChild(o); });
    picker.addEventListener('change', ()=> loadMix(picker.value, {autoplay:true}));
  }

  // Load initial
  const qsSlug = qs('mix');
  const initial = MIXES.find(m=>m.slug===qsSlug) || MIXES[0];
  if (picker) picker.value = initial.slug;
  loadMix(initial.slug);
})();
</script>


@endpush
