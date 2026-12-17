let films = [];


const paths = {
  play: '<path d="m8 5 12 7-12 7z" fill="currentColor"/>',
  search: '<circle cx="10.8" cy="10.8" r="6.3"/><path d="m16 16 4.2 4.2"/>',
  bookmark: '<path d="M6 4h12v16l-6-4-6 4z"/>',
  sort: '<path d="M4 6h16M4 12h12M4 18h8"/>',
  chevron: '<path d="m6 9 6 6 6-6"/>',
  close: '<path d="m6 6 12 12M18 6 6 18"/>',
  external: '<path d="M13 5h6v6m0-6-8 8"/><path d="M19 13v6H5V5h6"/>',
  expand: '<path d="M9 4H4v5m11-5h5v5M4 15v5h5m11-5v5h-5"/>',
};

function icon(name) {
  return `<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">${paths[name]}</svg>`;
}

document.querySelectorAll("[data-icon]").forEach(element => {
  element.innerHTML = icon(element.dataset.icon);
});

const byId = id => document.getElementById(id);
const search = byId("search");
const sort = byId("sort");
const grid = byId("video-grid");
const categories = byId("categories");
const watchlist = byId("watchlist");
const dialog = byId("player-dialog");
const video = byId("video");
const playerSave = byId("player-save");
const storageKey = "reelroom.watchlist";
let genres = ["All videos"];
let saved = new Set();
let activeGenre = genres[0];
let showingSaved = false;
let currentFilm = null;

try {
  const stored = JSON.parse(localStorage.getItem(storageKey));
  if (Array.isArray(stored)) saved = new Set(stored.filter(id => typeof id === "string"));
} catch {
  // The watchlist can still be used in memory if browser storage is unavailable.
}

const sortFilms = {
  newest: (first, second) => second.created - first.created,
  shortest: (first, second) => (first.duration || Infinity) - (second.duration || Infinity),
  title: (first, second) => first.title.localeCompare(second.title),
  trending: (first, second) => second.trending - first.trending || second.views - first.views,
};

function escapeText(value) {
  return String(value ?? "").replace(/[&<>"']/g, character => ({
    "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;",
  })[character]);
}

function setCatalog(payload) {
  films = payload.films;
  genres = ["All videos", ...payload.genres];
  if (!categories.children.length) {
    categories.innerHTML = genres.map(genre => (
      `<button type="button" class="chip" data-genre="${escapeText(genre)}" aria-pressed="false">${escapeText(genre)}</button>`
    )).join("");
  }
  render();
}

function card(film, index) {
  const isSaved = saved.has(film.id);
  return `
    <article class="card">
      <button class="cover" type="button" data-play="${film.id}" aria-label="Play ${escapeText(film.title)}">
        ${film.thumbnail ? `<img src="${escapeText(film.thumbnail)}" alt="" loading="${index < 4 ? "eager" : "lazy"}">` : `<span class="cover-placeholder">${icon("play")}</span>`}
        <span class="cover-play">${icon("play")}</span>
        ${film.time ? `<span class="duration">${film.time}</span>` : ""}
      </button>
      <div class="card-info">
        <h3><button class="title-button" data-play="${film.id}" type="button">${escapeText(film.title)}</button></h3>
        <button class="icon-button save-button" type="button" data-save="${film.id}" aria-label="Save ${escapeText(film.title)} to watchlist" aria-pressed="${isSaved}">${icon("bookmark")}</button>
        <p>${escapeText(film.genre)}<span></span>${film.views} ${film.views === 1 ? "view" : "views"}</p>
      </div>
    </article>`;
}

function render() {
  const query = search.value.trim().toLowerCase();
  const visible = films.filter(film => {
    const searchable = `${film.title} ${film.genre} ${film.studio || film.username || ""} ${film.year} ${film.description || ""}`.toLowerCase();
    return (!showingSaved || saved.has(film.id))
      && (activeGenre === genres[0] || film.genre === activeGenre)
      && query.split(/\s+/).every(word => searchable.includes(word));
  });
  if (sortFilms[sort.value]) visible.sort(sortFilms[sort.value]);

  const count = visible.length;
  const trending = sort.value === "trending";
  byId("library-title").textContent = showingSaved ? "Your watchlist" : query ? "Search results" : trending ? "Trending videos" : "Explore videos";
  byId("result-count").textContent = `${count} ${count === 1 ? "video" : "videos"}`;
  byId("trending").setAttribute("aria-pressed", trending);
  byId("featured").hidden = Boolean(showingSaved || query || activeGenre !== genres[0] || trending || !films.some(film => film.id === "charge"));
  byId("empty").hidden = count > 0;
  if (count === 0) {
    const watchlistEmpty = showingSaved && saved.size === 0;
    byId("empty-title").textContent = watchlistEmpty ? "Your watchlist is empty" : "No matching films";
    byId("empty-copy").textContent = watchlistEmpty ? "Save a film with the bookmark button to find it here." : "Try a different search or category.";
  }

  watchlist.setAttribute("aria-pressed", showingSaved);
  const savedCount = byId("saved-count");
  savedCount.textContent = saved.size;
  savedCount.hidden = saved.size === 0;
  categories.querySelectorAll("[data-genre]").forEach(chip => {
    chip.setAttribute("aria-pressed", chip.dataset.genre === activeGenre);
  });
  grid.innerHTML = visible.map(card).join("");
}

function updatePlayerSave() {
  if (!currentFilm) return;
  const isSaved = saved.has(currentFilm.id);
  playerSave.setAttribute("aria-pressed", isSaved);
  playerSave.lastElementChild.textContent = isSaved ? "Saved" : "Save";
}

function toggleSave(id) {
  if (saved.has(id)) saved.delete(id);
  else saved.add(id);
  try {
    localStorage.setItem(storageKey, JSON.stringify([...saved]));
  } catch {
    // Keep the current session's watchlist when persistent storage is blocked.
  }
  const focusedSave = document.activeElement?.dataset.save;
  render();
  updatePlayerSave();
  if (focusedSave) (grid.querySelector(`[data-save="${focusedSave}"]`) || watchlist).focus();
}

function openFilm(id, preview) {
  const film = preview || films.find(entry => entry.id === id);
  if (!film) return;

  currentFilm = film;
  byId("player-title").textContent = film.title;
  const source = byId("player-source");
  source.hidden = !film.credit;
  if (film.credit) source.href = film.credit;
  byId("player-error").hidden = true;
  if (film.thumbnail) video.poster = film.thumbnail;
  else video.removeAttribute("poster");
  video.src = film.playback;
  updatePlayerSave();
  playerSave.hidden = film.status !== "approved";
  if (!dialog.open) dialog.showModal();
  document.dispatchEvent(new CustomEvent("film-open", { detail: film }));
  video.play().catch(() => {
    // Native controls remain available if the browser blocks autoplay.
  });
}

document.addEventListener("click", event => {
  const playButton = event.target.closest("[data-play]");
  if (playButton) openFilm(playButton.dataset.play);
  const saveButton = event.target.closest("[data-save]");
  if (saveButton) toggleSave(saveButton.dataset.save);
});

video.addEventListener("error", () => {
  if (dialog.open) byId("player-error").hidden = false;
});
dialog.addEventListener("close", () => {
  video.pause();
  video.removeAttribute("src");
  video.load();
  currentFilm = null;
  render();
});
playerSave.addEventListener("click", () => {
  if (currentFilm) toggleSave(currentFilm.id);
});

categories.addEventListener("click", event => {
  const button = event.target.closest("[data-genre]");
  if (!button) return;
  activeGenre = button.dataset.genre;
  render();
});

function resetFilters() {
  activeGenre = genres[0];
  search.value = "";
  sort.value = "featured";
  render();
}

watchlist.addEventListener("click", () => {
  showingSaved = !showingSaved;
  resetFilters();
});
byId("reset").addEventListener("click", () => {
  showingSaved = false;
  resetFilters();
  categories.firstElementChild.focus();
});
byId("search-form").addEventListener("submit", event => event.preventDefault());
search.addEventListener("input", render);
sort.addEventListener("change", render);
byId("trending").addEventListener("click", () => {
  showingSaved = false;
  sort.value = sort.value === "trending" ? "featured" : "trending";
  render();
});
byId("fullscreen").addEventListener("click", async () => {
  try {
    if (video.webkitEnterFullscreen) video.webkitEnterFullscreen();
    else await video.requestFullscreen();
  } catch {
    byId("player-message").textContent = "Full screen is unavailable in this browser.";
  }
});
document.addEventListener("keydown", event => {
  if (event.key !== "/" || event.altKey || event.ctrlKey || event.metaKey || dialog.open) return;
  if (event.target.matches("input, textarea, select, [contenteditable]")) return;
  event.preventDefault();
  search.focus();
});

