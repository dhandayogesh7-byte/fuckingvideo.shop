let account = null;
let csrf = null;
let communityEnabled = false;
let registering = false;
let reportTarget = null;
let countedVideo = null;
let videoUploadLimit = 500 * 1024 * 1024;
let discussionState = { liked: false, likes: 0, comments: [] };
const productionHttp = location.protocol === "http:"
  && ["fuckingvideo.shop", "www.fuckingvideo.shop"].includes(location.hostname);
const accountDialog = byId("account-dialog");
const uploadDialog = byId("upload-dialog");
const profileDialog = byId("profile-dialog");
const adminDialog = byId("admin-dialog");
const reportDialog = byId("report-dialog");
const accountForm = byId("account-form");

async function api(action, input, parameters = {}) {
  const query = new URLSearchParams({ action, ...parameters });
  const request = { headers: { Accept: "application/json" } };
  if (input !== undefined) {
    request.method = "POST";
    request.headers["X-CSRF-Token"] = csrf || "";
    if (input instanceof FormData) {
      request.body = input;
    } else {
      request.headers["Content-Type"] = "application/json";
      request.body = JSON.stringify(input);
    }
  }
  const response = await fetch(`api.php?${query}`, request);
  const result = await response.json().catch(() => ({}));
  if (!response.ok || result.error) {
    throw new Error(result.error || "The request could not be completed.");
  }
  return result;
}

async function refreshCatalog() {
  const result = await api("bootstrap");
  if (!Array.isArray(result.films)) throw new Error("Could not load videos.");
  account = result.account;
  csrf = result.csrf;
  communityEnabled = result.community;
  byId("open-account").hidden = !communityEnabled;
  byId("open-upload").hidden = !communityEnabled;
  byId("open-admin").hidden = account?.role !== "admin";
  byId("open-account").textContent = account ? "My profile" : "Sign in";
  setCatalog(result);
  byId("upload-genre").replaceChildren(...result.genres.map(genre => new Option(genre, genre)));
  videoUploadLimit = result.videoUploadBytes ?? videoUploadLimit;
  status("upload-limit", videoUploadLimit > 0
    ? `MP4 or WebM, up to ${uploadLimitLabel()}. A moderator reviews every upload before it appears publicly.`
    : "Uploads are temporarily unavailable.");
  configureYoutube(result.youtube);
}

function status(id, message = "") {
  byId(id).textContent = message;
}

function show(panel) {
  if (!panel.open) panel.showModal();
}

function button(label, action, className = "secondary") {
  const control = document.createElement("button");
  control.type = "button";
  control.className = className;
  control.textContent = label;
  control.addEventListener("click", action);
  return control;
}

function paragraph(value, className = "") {
  const text = document.createElement("p");
  text.className = className;
  text.textContent = value;
  return text;
}

function displayDate(seconds) {
  return new Intl.DateTimeFormat(undefined, { dateStyle: "medium" }).format(new Date(seconds * 1000));
}

async function submit(form, messageId, callback) {
  const submitButton = form.querySelector('[type="submit"]');
  if (submitButton.disabled) return;
  submitButton.disabled = true;
  status(messageId);
  try {
    await callback(new FormData(form));
  } catch (error) {
    status(messageId, error.message);
  } finally {
    submitButton.disabled = false;
  }
}

function configureAccount(mode) {
  registering = mode;
  const label = registering ? "Create account" : "Sign in";
  byId("account-title").textContent = label;
  byId("username-field").hidden = !registering;
  accountForm.elements.username.required = registering;
  accountForm.elements.password.minLength = registering ? 12 : 1;
  accountForm.elements.password.autocomplete = registering ? "new-password" : "current-password";
  byId("register-note").hidden = !registering;
  accountForm.querySelector('[type="submit"]').textContent = label;
  byId("switch-account").textContent = registering ? "Already have an account? Sign in" : "Create an account";
  status("account-message");
}

function promptAccount() {
  configureAccount(false);
  show(accountDialog);
}

byId("open-account").addEventListener("click", () => {
  if (account) openProfile(account.username);
  else promptAccount();
});
byId("switch-account").addEventListener("click", () => configureAccount(!registering));
accountDialog.addEventListener("close", () => accountForm.reset());
accountForm.addEventListener("submit", event => {
  event.preventDefault();
  submit(accountForm, "account-message", async data => {
    await api(registering ? "register" : "login", Object.fromEntries(data));
    accountDialog.close();
    await refreshCatalog();
    if (dialog.open && currentFilm) loadDetails(currentFilm);
  });
});

byId("open-upload").addEventListener("click", () => {
  if (!account) return promptAccount();
  status("upload-message");
  show(uploadDialog);
});

function prepareVideo(file, makePoster) {
  return new Promise(resolve => {
    const preview = document.createElement("video");
    const url = URL.createObjectURL(file);
    let duration = 0;
    let completed = false;
    const timer = setTimeout(() => finish(null), 4500);
    function finish(poster) {
      if (completed) return;
      completed = true;
      clearTimeout(timer);
      preview.removeAttribute("src");
      preview.load();
      URL.revokeObjectURL(url);
      resolve({ duration, poster });
    }
    preview.muted = true;
    preview.preload = "auto";
    preview.onerror = () => finish(null);
    preview.onloadedmetadata = () => {
      if (Number.isFinite(preview.duration)) duration = Math.ceil(preview.duration);
      if (!makePoster) return finish(null);
      preview.currentTime = Math.min(1, duration / 4);
    };
    preview.onseeked = () => {
      if (!preview.videoWidth || !preview.videoHeight) return finish(null);
      const canvas = document.createElement("canvas");
      canvas.width = Math.min(640, preview.videoWidth);
      canvas.height = Math.round(canvas.width * preview.videoHeight / preview.videoWidth);
      canvas.getContext("2d").drawImage(preview, 0, 0, canvas.width, canvas.height);
      canvas.toBlob(finish, "image/jpeg", 0.82);
    };
    preview.src = url;
  });
}

const uploadForm = byId("upload-form");
function uploadLimitLabel() {
  return `${Math.floor(videoUploadLimit / 1024 / 1024)} MB`;
}
uploadForm.addEventListener("submit", event => {
  event.preventDefault();
  submit(uploadForm, "upload-message", async data => {
    const file = data.get("video");
    const poster = data.get("poster");
    if (videoUploadLimit <= 0) throw new Error("Uploads are temporarily unavailable.");
    if (!file.size || file.size > videoUploadLimit) throw new Error(`Choose a video up to ${uploadLimitLabel()}.`);
    if (poster.size > 5 * 1024 * 1024) throw new Error("Choose a thumbnail up to 5 MB.");
    status("upload-message", "Preparing and uploading your video…");
    const prepared = await prepareVideo(file, !poster.size);
    data.set("duration", String(prepared.duration));
    if (prepared.poster) data.set("poster", prepared.poster, "thumbnail.jpg");
    const chunkSize = 8 * 1024 * 1024;
    const id = crypto.randomUUID();
    for (let offset = 0; offset < file.size; offset += chunkSize) {
      const end = Math.min(offset + chunkSize, file.size);
      const part = end === file.size ? data : new FormData();
      part.delete("video");
      part.set("id", id);
      part.set("offset", String(offset));
      part.set("total", String(file.size));
      part.set("chunk", file.slice(offset, end), "video-part");
      status("upload-message", `Uploading… ${Math.floor(100 * offset / file.size)}%`);
      await api("upload-chunk", part);
    }
    uploadForm.reset();
    status("upload-message", "Uploaded. Your video is awaiting moderation.");
  });
});

function filmStats(film) {
  const meta = byId("player-meta");
  const views = `${film.views} ${film.views === 1 ? "view" : "views"}`;
  meta.replaceChildren(document.createTextNode(`${film.genre} · ${views}`));
  if (film.username) meta.append(" · ", button(`@${film.username}`, () => openProfile(film.username), "title-button"));
  if (film.studio) meta.append(` · ${film.studio} · CC BY 3.0`);
  if (film.description) meta.append(paragraph(film.description, "film-description"));
}

function displayDiscussion(result) {
  discussionState = result;
  const like = byId("like-video");
  like.textContent = `${result.liked ? "Liked" : "Like"} · ${result.likes}`;
  like.setAttribute("aria-pressed", result.liked);
  const comments = result.comments.map(comment => {
    const entry = document.createElement("article");
    entry.className = "entry";
    const author = button(`@${comment.username}`, () => openProfile(comment.username), "title-button");
    entry.append(author, paragraph(displayDate(comment.created_at), "form-note"), paragraph(comment.body));
    if (communityEnabled) {
      entry.append(button("Report comment", () => openReport(comment.id), "text-button"));
    }
    return entry;
  });
  byId("comments").replaceChildren(...(comments.length ? comments : [paragraph("No comments yet.", "form-note")]));
}

async function loadDetails(film) {
  const playable = film.status === "approved";
  byId("discussion").hidden = !playable;
  byId("like-video").hidden = !playable || !communityEnabled;
  byId("report-video").hidden = !playable || !communityEnabled;
  byId("comment-form").hidden = !playable || !account;
  byId("comment-signin").hidden = !playable || !!account || !communityEnabled;
  status("player-message");
  filmStats(film);
  displayDiscussion({ likes: film.likes, liked: false, comments: [] });
  if (!playable) return;
  try {
    const result = await api("details", undefined, { id: film.id });
    if (currentFilm !== film) return;
    film.views = Math.max(film.views, result.video.views);
    filmStats(film);
    displayDiscussion(result);
  } catch (error) {
    if (currentFilm === film) status("player-message", error.message);
  }
}

document.addEventListener("film-open", event => {
  countedVideo = null;
  loadDetails(event.detail);
});

video.addEventListener("playing", async () => {
  const film = currentFilm;
  if (!communityEnabled || !film || film.status !== "approved" || countedVideo === film.id) return;
  countedVideo = film.id;
  try {
    const result = await api("view", { id: film.id });
    const listed = films.find(entry => entry.id === film.id);
    if (listed) listed.views = result.views;
    film.views = result.views;
    if (currentFilm === film) filmStats(film);
  } catch {
    if (currentFilm === film) countedVideo = null;
  }
});

byId("like-video").addEventListener("click", async event => {
  if (!account) return promptAccount();
  const film = currentFilm;
  const control = event.currentTarget;
  control.disabled = true;
  try {
    const result = await api("like", { id: film.id, liked: !discussionState.liked });
    film.likes = result.likes;
    if (currentFilm === film) displayDiscussion(result);
  } catch (error) {
    status("player-message", error.message);
  } finally {
    control.disabled = false;
  }
});
byId("comment-signin").addEventListener("click", promptAccount);
const commentForm = byId("comment-form");
commentForm.addEventListener("submit", event => {
  event.preventDefault();
  const film = currentFilm;
  submit(commentForm, "player-message", async data => {
    const result = await api("comment", { id: film.id, comment: data.get("comment") });
    if (currentFilm === film) {
      displayDiscussion(result);
      commentForm.reset();
    }
  });
});

function openReport(comment = null) {
  if (!account) return promptAccount();
  reportTarget = { id: currentFilm.id, comment };
  byId("report-form").reset();
  status("report-message");
  byId("report-title").textContent = comment === null ? "Report video" : "Report comment";
  show(reportDialog);
}
byId("report-video").addEventListener("click", () => openReport());
const reportForm = byId("report-form");
reportForm.addEventListener("submit", event => {
  event.preventDefault();
  submit(reportForm, "report-message", async data => {
    await api("report", { ...reportTarget, ...Object.fromEntries(data) });
    reportDialog.close();
    status("player-message", "Report sent to moderation.");
  });
});

async function openProfile(username) {
  byId("profile-title").textContent = `@${username}`;
  status("profile-member");
  status("profile-bio");
  status("profile-message", "Loading profile…");
  byId("profile-videos").replaceChildren();
  byId("profile-form").hidden = true;
  show(profileDialog);
  try {
    const result = await api("profile", undefined, { username });
    status("profile-member", `Joined ${displayDate(result.profile.created_at)}`);
    status("profile-bio", result.own ? "" : result.profile.bio);
    status("profile-message");
    byId("profile-form").hidden = !result.own;
    byId("profile-form").elements.bio.value = result.profile.bio;
    const uploads = result.uploads.map(film => {
      const entry = document.createElement("article");
      entry.className = "entry";
      const playable = ["approved", "pending"].includes(film.status);
      entry.append(
        playable ? button(film.title, () => { profileDialog.close(); openFilm(film.id, film); }, "title-button") : paragraph(film.title),
        paragraph(`${film.status[0].toUpperCase() + film.status.slice(1)} · ${film.views} views`, "form-note"),
      );
      return entry;
    });
    byId("profile-videos").replaceChildren(...(uploads.length ? uploads : [paragraph("No videos yet.", "form-note")]));
  } catch (error) {
    status("profile-message", error.message);
  }
}

const profileForm = byId("profile-form");
profileForm.addEventListener("submit", event => {
  event.preventDefault();
  submit(profileForm, "profile-message", async data => {
    await api("profile", Object.fromEntries(data));
    status("profile-message", "Profile updated.");
  });
});
byId("sign-out").addEventListener("click", async () => {
  try {
    await api("logout", {});
    profileDialog.close();
    await refreshCatalog();
    if (currentFilm) loadDetails(currentFilm);
  } catch (error) {
    status("profile-message", error.message);
  }
});

async function moderate(control, data) {
  control.disabled = true;
  status("admin-message");
  try {
    displayAdmin(await api("moderate", data));
    await refreshCatalog();
    status("admin-message", "Moderation decision saved.");
  } catch (error) {
    status("admin-message", error.message);
  } finally {
    control.disabled = false;
  }
}

function displayAdmin(result) {
  const pending = result.pending.map(film => {
    const entry = document.createElement("article");
    entry.className = "entry";
    entry.append(paragraph(film.title, "entry-title"), paragraph(`@${film.username} · ${film.genre}`, "form-note"));
    if (film.description) entry.append(paragraph(film.description));
    const actions = document.createElement("div");
    actions.className = "player-actions";
    actions.append(
      button("Preview", () => openFilm(film.id, film)),
      button("Approve", event => moderate(event.currentTarget, { operation: "approve", id: film.id }), "primary"),
      button("Reject", event => moderate(event.currentTarget, { operation: "reject", id: film.id })),
    );
    entry.append(actions);
    return entry;
  });
  const reports = result.reports.map(report => {
    const entry = document.createElement("article");
    entry.className = "entry";
    entry.append(
      paragraph(`${report.title} · ${report.reason}`, "entry-title"),
      paragraph(`Reported by @${report.username}`, "form-note"),
    );
    if (report.comment) entry.append(paragraph(report.comment));
    if (report.details) entry.append(paragraph(report.details));
    const actions = document.createElement("div");
    actions.className = "player-actions";
    const film = films.find(item => item.id === report.video_id);
    if (film) actions.append(button("Preview video", () => openFilm(film.id, film)));
    actions.append(
      button(report.comment_id ? "Remove comment" : "Remove video",
        event => moderate(event.currentTarget, { operation: "remove", report: report.id }), "primary"),
      button("Dismiss", event => moderate(event.currentTarget, { operation: "dismiss", report: report.id })),
    );
    entry.append(actions);
    return entry;
  });
  byId("pending-videos").replaceChildren(...(pending.length ? pending : [paragraph("No videos awaiting review.", "form-note")]));
  byId("open-reports").replaceChildren(...(reports.length ? reports : [paragraph("No open reports.", "form-note")]));
}

byId("open-admin").addEventListener("click", async () => {
  status("admin-message", "Loading moderation queues…");
  show(adminDialog);
  try {
    displayAdmin(await api("admin"));
    status("admin-message");
  } catch (error) {
    status("admin-message", error.message);
  }
});

function syncTrending() {
  if (sort.value === "trending") {
    refreshCatalog().catch(error => status("result-count", error.message));
  }
}
sort.addEventListener("change", syncTrending);
byId("trending").addEventListener("click", syncTrending);

const youtubeSettings = byId("youtube-settings");
const youtubeGrid = byId("youtube-videos");
let youtubeEnabled = false;
let youtubeRequest = null;

function youtubeConsent() {
  return document.cookie.split(";").some(cookie => cookie.trim() === "fvideo_youtube_consent=1");
}

function configureYoutube(enabled) {
  youtubeEnabled = Boolean(enabled);
  byId("youtube-section").hidden = !youtubeEnabled;
  status("youtube-settings-status", youtubeEnabled ? "An API key is connected." : "Add a key to turn on popular videos for India.");
  if (!youtubeEnabled) return;
  const accepted = youtubeConsent();
  byId("youtube-consent").hidden = accepted;
  byId("youtube-hide").hidden = !accepted;
  youtubeGrid.hidden = !accepted || !youtubeGrid.children.length;
  if (accepted && !youtubeGrid.children.length && !youtubeRequest) loadYoutube();
}

function youtubeCard(video) {
  const link = document.createElement("a");
  link.className = "youtube-card";
  link.href = `https://www.youtube.com/watch?v=${encodeURIComponent(video.id)}`;
  link.target = "_blank";
  link.rel = "noopener";
  const image = document.createElement("img");
  image.alt = "";
  image.loading = "lazy";
  image.src = video.thumbnail;
  const title = document.createElement("h3");
  title.textContent = video.title;
  link.append(image, title);
  return link;
}

async function loadYoutube() {
  const request = api("youtube");
  youtubeRequest = request;
  status("youtube-message", "Loading popular videos…");
  try {
    const result = await request;
    if (youtubeRequest !== request || !youtubeConsent()) return;
    youtubeGrid.replaceChildren(...result.videos.map(youtubeCard));
    youtubeGrid.hidden = !result.videos.length;
    status("youtube-message", result.videos.length ? "" : "No popular videos are available right now.");
  } catch (error) {
    if (youtubeRequest === request) status("youtube-message", error.message);
  } finally {
    if (youtubeRequest === request) youtubeRequest = null;
  }
}

function setYoutubeConsent(active) {
  const secure = location.protocol === "https:" ? "; Secure" : "";
  document.cookie = `fvideo_youtube_consent=1; Path=/; SameSite=Lax; Max-Age=${active ? 15552000 : 0}${secure}`;
}

byId("youtube-consent").addEventListener("click", () => {
  setYoutubeConsent(true);
  if (youtubeConsent()) configureYoutube(youtubeEnabled);
  else status("youtube-message", "This device is blocking the cookie needed to remember your choice.");
});

byId("youtube-hide").addEventListener("click", () => {
  setYoutubeConsent(false);
  youtubeRequest = null;
  youtubeGrid.replaceChildren();
  status("youtube-message");
  configureYoutube(youtubeEnabled);
});

youtubeSettings.addEventListener("submit", event => {
  event.preventDefault();
  submit(youtubeSettings, "youtube-settings-message", async data => {
    const key = data.get("key").trim();
    youtubeSettings.reset();
    const result = await api("youtube-settings", { key });
    youtubeGrid.replaceChildren();
    youtubeRequest = null;
    configureYoutube(result.youtube);
    status("youtube-settings-message", "The API key was validated and saved.");
  });
});

if (productionHttp) {
  const secureUrl = new URL(location.href);
  secureUrl.protocol = "https:";
  location.replace(secureUrl);
} else {
  refreshCatalog().catch(error => {
    byId("featured").hidden = true;
    byId("empty").hidden = false;
    byId("reset").hidden = true;
    status("empty-title", "Videos are temporarily unavailable");
    status("empty-copy", error.message);
  });
}
