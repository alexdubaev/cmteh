// First-visit cookie notice (152-FZ). Dismissal is remembered in localStorage; no cookie is set by this script.
(() => {
  "use strict";
  const KEY = "smtechno-cookie-notice";
  const read = () => { try { return localStorage.getItem(KEY); } catch { return null; } };
  if (read() === "1") return;

  function mount() {
    if (document.getElementById("cookie-notice")) return;
    const box = document.createElement("section");
    box.id = "cookie-notice";
    box.className = "cookie-notice";
    box.setAttribute("aria-label", "Уведомление о cookie");
    const text = document.createElement("p");
    const link = document.createElement("a");
    link.href = "/privacy";
    link.textContent = "политике конфиденциальности";
    link.style.textDecoration = "underline";
    text.append("Сайт использует cookie для работы и статистики посещений. Подробнее — в ", link, ".");
    Object.assign(text.style, { margin: "0", flex: "1 1 220px", minWidth: "0" });
    const button = document.createElement("button");
    button.type = "button";
    button.className = "button primary";
    button.textContent = "Понятно";
    Object.assign(button.style, { minHeight: "44px", padding: "0 20px", flex: "0 0 auto" });
    box.append(text, button);
    // Inline CSSOM styles keep the notice self-contained for V1 and independent of page stylesheets.
    Object.assign(box.style, {
      position: "fixed", left: "12px", right: "12px", bottom: "12px", zIndex: "90",
      maxWidth: "720px", margin: "0 auto", boxSizing: "border-box",
      display: "flex", flexWrap: "wrap", alignItems: "center", gap: "8px 16px",
      padding: "12px 14px", fontSize: "14px", lineHeight: "1.45",
      background: "var(--surface-light, #fff)", color: "var(--text, #1d2427)",
      border: "1px solid var(--line-strong, #c9d0d3)", boxShadow: "0 6px 24px rgba(0, 0, 0, .14)",
    });
    document.body.append(box);

    const body = document.body;
    const basePadding = () => {
      body.style.paddingBottom = "";
      return parseFloat(getComputedStyle(body).paddingBottom) || 0;
    };
    // Sit above the mobile action bar and reserve page space so the last form buttons can scroll clear of it.
    function place() {
      const bar = document.querySelector(".mobile-actions");
      const barHeight = bar && getComputedStyle(bar).display !== "none" ? bar.getBoundingClientRect().height : 0;
      box.style.bottom = (barHeight + 12) + "px";
      body.style.paddingBottom = (basePadding() + box.getBoundingClientRect().height + 24) + "px";
    }
    // Step aside while a form is being filled so the notice never covers its fields or submit button.
    function onFocus(event) {
      box.style.visibility = event.target instanceof Element && event.target.closest("form") ? "hidden" : "";
    }
    function onBlur() {
      setTimeout(() => {
        const active = document.activeElement;
        if (!(active instanceof Element && active.closest("form"))) box.style.visibility = "";
      });
    }
    function dismiss() {
      try { localStorage.setItem(KEY, "1"); } catch { /* Hide for this page view only. */ }
      window.removeEventListener("resize", place);
      document.removeEventListener("focusin", onFocus);
      document.removeEventListener("focusout", onBlur);
      box.remove();
      body.style.paddingBottom = "";
    }
    button.addEventListener("click", dismiss);
    window.addEventListener("resize", place);
    document.addEventListener("focusin", onFocus);
    document.addEventListener("focusout", onBlur);
    place();
  }

  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", mount, { once: true });
  else mount();
})();
