// First-visit source (UTM, yclid, referrer host) and the "sent" URL marker. Shared by forms; no personal data.
const STORE = "smtechno-attribution";
const KEYS = ["utm_source", "utm_medium", "utm_campaign", "utm_content", "utm_term", "yclid"];

function read() {
  try { return JSON.parse(sessionStorage.getItem(STORE) || "null"); } catch { return null; }
}

export function captureAttribution() {
  try {
    const params = new URLSearchParams(location.search);
    const fresh = {};
    for (const key of KEYS) if (params.get(key)) fresh[key] = params.get(key).slice(0, 100);
    let host = "";
    try { const from = new URL(document.referrer); if (from.host !== location.host) host = from.host.slice(0, 100); } catch { /* No external referrer. */ }
    const stored = read();
    if (!stored) sessionStorage.setItem(STORE, JSON.stringify({ ...fresh, ...(host ? { ref_host: host } : {}) }));
    else if (!KEYS.some((key) => stored[key]) && Object.keys(fresh).length) sessionStorage.setItem(STORE, JSON.stringify({ ...stored, ...fresh }));
  } catch { /* Storage may be blocked. */ }
}

// Address of the current page plus first-visit source params, within the 1000-character server limit.
export function pageUrl() {
  const url = new URL(location.href);
  url.searchParams.delete("sent");
  url.hash = "";
  const stored = read();
  if (!stored) return url.href;
  for (const key of [...KEYS, "ref_host"]) {
    if (!stored[key] || url.searchParams.has(key)) continue;
    const next = new URL(url.href);
    next.searchParams.set(key, stored[key]);
    if (next.href.length <= 1000) url.search = next.search;
  }
  return url.href;
}

// Marks success in the address (?sent=lead) and reports the goals to the Metrika wrapper, when it is loaded.
export function reportSent(marker, goals, params = {}) {
  try {
    const url = new URL(location.href);
    url.searchParams.set("sent", marker);
    history.replaceState(history.state, "", url);
  } catch { /* The marker is optional. */ }
  for (const goal of goals) window.cmtehGoal?.(goal, params);
}

captureAttribution();
