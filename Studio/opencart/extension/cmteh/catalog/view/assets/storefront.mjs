import { MAX_ARTICLE_LENGTH, articleKey, mergeCart, selectedLine, onCartChange, readCart, withCartWrite } from "./cart.mjs?v=20261117-2";

function showCartCount() {
  const count = readCart().reduce((sum, item) => sum + item.quantity, 0);
  for (const badge of document.querySelectorAll("[data-cart-count]")) {
    badge.hidden = count === 0;
    badge.textContent = count;
  }
  for (const link of document.querySelectorAll("[data-cart-link]")) {
    link.setAttribute("aria-label", link.dataset.cartLink + (count ? ", позиций: " + count : ""));
  }
}
onCartChange(showCartCount);

const timers = new WeakMap();
function temporaryFeedback(button, label, message) {
  const announcement = button.nextElementSibling;
  if (announcement?.classList.contains("request-announcement")) announcement.textContent = message;
  button.textContent = label;
  clearTimeout(timers.get(button));
  timers.set(button, setTimeout(() => {
    button.textContent = "В корзину";
    if (announcement?.classList.contains("request-announcement")) announcement.textContent = "";
  }, 1700));
}

export function bindProductActions(root) {
  for (const button of root.querySelectorAll("[data-add-article]")) button.addEventListener("click", addProduct);
  for (const button of root.querySelectorAll("[data-copy]")) button.addEventListener("click", copyArticle);
}
bindProductActions(document);

async function addProduct({currentTarget: button}) {
    const { addArticle: article, title, brand, productId } = button.dataset;
    if (!productId || !articleKey(article) || [...article].length > MAX_ARTICLE_LENGTH) {
      temporaryFeedback(button, "Не добавлено", "Некорректный артикул. Выберите товар в каталоге.");
      return;
    }
    const data = button.dataset;
    const quantity = Number(data.quantity) || 1;
    const line = data.offerId ? selectedLine({ id: productId, sku: article, title, brand }, {
      offer_id: data.offerId, offer_version: data.offerVersion,
      warehouse: { name: data.warehouseName, code: data.warehouseCode, city: data.warehouseCity },
      delivery_term: data.deliveryTerm, price: data.price || null, currency: "RUB",
    }, quantity) : { article, title, brand, productId, quantity };
    const result = await withCartWrite(() => mergeCart([line]));
    if (result.requiresReview) {
      temporaryFeedback(button, "Проверьте корзину", "Условия склада изменились. Проверьте выбранную строку в корзине.");
      return;
    }
    if (!result.persisted) {
      temporaryFeedback(button, "Сохранено в этой вкладке", "Хранилище браузера недоступно. Не закрывайте вкладку до отправки.");
      return;
    }
    if (result.overflow) {
      temporaryFeedback(button, "Корзина заполнена", "Достигнут лимит 100 позиций.");
    } else {
      if (shift) window.cmtehGoal?.("add_to_cart");
      temporaryFeedback(button, "В корзине ✓", article + ": добавлено в корзину");
      return true;
    }
}

function focusSearch() {
  const input = document.querySelector("#header-article-search");
  if (!input) return;
  input.focus({ preventScroll: true });
  const reduced = matchMedia("(prefers-reduced-motion: reduce)").matches;
  input.closest("#article-search")?.scrollIntoView({ block: "center", behavior: reduced ? "auto" : "smooth" });
}
for (const trigger of document.querySelectorAll("[data-focus-search]")) {
  trigger.addEventListener("click", (event) => {
    event.preventDefault();
    focusSearch();
  });
}

function setupMenu() {
  const menu = document.querySelector(".catalog-menu");
  const button = document.querySelector(".menu-toggle");
  const navigation = document.querySelector("#main-navigation");
  if (!menu || !button || !navigation) return;

  function toggle(open, focus = false) {
    if (open) menu.open = false;
    navigation.classList.toggle("is-open", open);
    button.setAttribute("aria-expanded", String(open));
    button.setAttribute("aria-label", open ? "Закрыть меню" : "Открыть меню");
    if (focus) requestAnimationFrame(() => (open ? navigation.querySelector("a") : button)?.focus());
  }
  button.addEventListener("click", () => toggle(!navigation.classList.contains("is-open"), true));
  document.addEventListener("pointerdown", (event) => {
    if (!menu.contains(event.target)) menu.open = false;
    if (!navigation.contains(event.target) && !button.contains(event.target)) toggle(false);
  });
  document.addEventListener("keydown", (event) => {
    if (event.key !== "Escape" || event.defaultPrevented) return;
    if (navigation.classList.contains("is-open")) {
      toggle(false, true);
    } else if (menu.open) {
      menu.open = false;
      menu.querySelector("summary")?.focus();
    }
  });
  menu.addEventListener("toggle", () => {
    if (menu.open) toggle(false);
  });
}
setupMenu();

const fieldSelector = 'input:not([type="hidden"]), select, textarea, [contenteditable="true"]';
const mobileActions = document.querySelector(".mobile-actions");
if (mobileActions) {
  const update = () => mobileActions.classList.toggle("is-field-focused", Boolean(document.activeElement?.matches(fieldSelector)));
  document.addEventListener("focusin", update);
  document.addEventListener("focusout", () => requestAnimationFrame(update));
}

if (document.querySelector(".filter-disclosure")) {
  const mobile = matchMedia("(max-width: 820px)");
  const sync = () => { document.querySelector(".filter-disclosure").open = !mobile.matches; };
  sync();
  mobile.addEventListener("change", sync);
}

for (const button of document.querySelectorAll("[data-gallery-src]")) {
  button.addEventListener("click", () => {
    const gallery = button.closest(".product-gallery");
    const image = gallery.querySelector(".product-main-image");
    image.src = button.dataset.gallerySrc;
    image.alt = button.querySelector("img").alt;
    for (const sibling of gallery.querySelectorAll("[data-gallery-src]")) {
      sibling.classList.toggle("active", sibling === button);
      sibling.setAttribute("aria-pressed", String(sibling === button));
    }
  });
}

async function copyArticle({currentTarget: button}) {
    const feedback = button.nextElementSibling;
    try {
      await navigator.clipboard.writeText(button.dataset.copy);
      feedback.classList.remove("copy-article-error");
      feedback.textContent = "Артикул скопирован";
    } catch {
      feedback.classList.add("copy-article-error");
      feedback.textContent = "Не удалось скопировать. Выделите артикул и скопируйте вручную.";
    }
    clearTimeout(timers.get(button));
    timers.set(button, setTimeout(() => { feedback.textContent = ""; }, 2200));
}
document.querySelector("[data-reload]")?.addEventListener("click", () => location.reload());

const quickDialog = document.querySelector("[data-quick-dialog]");
let quickTrigger;
const shift = document.body.matches(".studio.shift");
const action = mobileActions?.querySelector(".mobile-action-request");
if (shift && action) {
  const caption = action.querySelector("span");
  const order = document.querySelector("form[data-lead=request]");
  const contact = document.querySelector("#contact-form form");
  const quote = document.querySelector("#list-quote");
  if (order || quote || contact) {
    // Stay on the current form: quick enquiries never carry a cart or a list.
    action.removeAttribute("data-open-quick");
    const form = order || quote || contact;
    if (!form.id) form.id = order ? "cart-order" : "write-us";
    function syncAction() {
      const empty = order && !readCart().length;
      action.href = empty ? "/catalog" : "#" + form.id;
      caption.textContent = empty ? "В каталог" : order ? "К оформлению" : contact ? "Написать нам" : "К заявке";
    }
    syncAction();
    if (order) onCartChange(syncAction);
    action.addEventListener("click", event => {
      if (order && !readCart().length) return;
      event.preventDefault();
      const target = quote && !quote.querySelector("[data-again]") &&
        document.querySelector("[data-ready]")?.hidden && document.querySelector("[data-raw]")?.hidden
        ? document.querySelector("[data-entry]") : form;
      target.tabIndex = -1;
      target.focus({preventScroll:true});
      target.scrollIntoView({block:"start",behavior:"instant"});
    });
  } else {
    caption.textContent = document.querySelector(".item-sku") ? "Запрос по детали" : "Подбор запчасти";
  }
}
for (const trigger of document.querySelectorAll("[data-open-quick]")) {
  trigger.addEventListener("click", (event) => {
    if (!quickDialog?.showModal) return;
    event.preventDefault();
    quickTrigger = trigger;
    quickDialog.showModal();
    quickDialog.querySelector('[name="name"]')?.focus({ preventScroll: true });
  });
}
document.querySelector("[data-close-quick]")?.addEventListener("click", () => quickDialog?.close());
quickDialog?.addEventListener("click", (event) => {
  if (event.target === quickDialog) quickDialog.close();
});
quickDialog?.addEventListener("close", () => {
  // The opener must be visible before focus can leave a validated dialog field.
  mobileActions?.classList.remove("is-field-focused");
  quickTrigger?.focus({ preventScroll: true });
});

const backToTop = document.querySelector("[data-back-to-top]");
if (backToTop) {
  const visibleSubmits = new Set();
  const updateBackToTop = () => { backToTop.hidden = window.scrollY < 360 || visibleSubmits.size > 0; };
  window.addEventListener("scroll", updateBackToTop, { passive: true });
  updateBackToTop();
  if ("IntersectionObserver" in window) {
    const submitObserver = new IntersectionObserver((entries) => {
      for (const entry of entries) {
        if (entry.isIntersecting && entry.target.isConnected) visibleSubmits.add(entry.target);
        else visibleSubmits.delete(entry.target);
      }
      updateBackToTop();
    }, { threshold: 0.1 });
    const observeSubmits = () => {
      submitObserver.disconnect();
      visibleSubmits.clear();
      for (const submit of document.querySelectorAll(".lead-form button[type=submit]")) submitObserver.observe(submit);
      updateBackToTop();
    };
    observeSubmits();
    document.addEventListener("v2:navigated", observeSubmits);
  }
  backToTop.addEventListener("click", (event) => {
    event.preventDefault();
    const reduced = matchMedia("(prefers-reduced-motion: reduce)").matches;
    window.scrollTo({ top: 0, behavior: reduced ? "auto" : "smooth" });
    document.querySelector("#site-header")?.focus({ preventScroll: true });
  });
}

const HISTORY_KEY = "smtechno-search-history";
function historyItems() {
  try {
    const history = JSON.parse(localStorage.getItem(HISTORY_KEY) || "[]");
    return Array.isArray(history) ? history.filter((item) => typeof item === "string" && item.length <= 64).slice(0, 6) : [];
  } catch {
    return [];
  }
}
function remember(query) {
  if (!query || query.length > 64) return;
  const items = [query, ...historyItems().filter((item) => item.toLowerCase() !== query.toLowerCase())].slice(0, 6);
  try {
    localStorage.setItem(HISTORY_KEY, JSON.stringify(items));
  } catch {
    // Search works with private browsing settings that disable storage.
  }
}

function setupSearch() {
  const input = document.querySelector("#header-article-search");
  if (!input) return;
  const form = input.form;
  const panel = input.closest(".search-wrap").querySelector(".search-popover");
  const list = panel.querySelector("[role=listbox]");
  const label = panel.querySelector(".search-popover-title");
  const showAll = panel.querySelector(".search-all");
  let timer;
  let controller;
  let active = -1;
  const night = document.body.matches(".studio.shift");
  const actions = document.createElement("div");
  actions.className = "search-actions";
  if (night) {
    showAll.before(actions);
    const fitPanel = () => {
      if (panel.hidden || !window.visualViewport) return;
      const viewport = window.visualViewport;
      const bottom = viewport.offsetTop + viewport.height;
      const remaining = bottom - panel.getBoundingClientRect().top - 12;
      if (remaining < 170 && document.activeElement === input && viewport.height < innerHeight * .8) {
        window.scrollBy({top:Math.min(190 - remaining, input.getBoundingClientRect().top - viewport.offsetTop - 14), behavior:"instant"});
      }
      panel.style.setProperty("--search-height", Math.max(140, bottom - panel.getBoundingClientRect().top - 12) + "px");
    };
    window.visualViewport?.addEventListener("resize", fitPanel);
    window.visualViewport?.addEventListener("scroll", fitPanel);
    panel.addEventListener("search-open", fitPanel);
  }
  let engaged = false;
  let options = [];

  function close() {
    panel.hidden = true;
    input.setAttribute("aria-expanded", "false");
    input.removeAttribute("aria-activedescendant");
    options = [];
    list.replaceChildren();
    actions.replaceChildren();
    active = -1;
  }
  function go(value) {
    const query = value.trim();
    remember(query);
    if (form.hasAttribute("data-desk-search")) {
      const params = new URLSearchParams();
      if (query) params.set("q", query);
      for (const select of form.querySelectorAll("select[name]")) {
        if (select.value) params.set(select.name, select.value);
      }
      location.assign(params.size ? "/catalog?" + params.toString() : "/catalog");
      return;
    }
    location.assign(query ? "/catalog?q=" + encodeURIComponent(query) : "/catalog");
  }
  // The listbox contains links only. The optional action follows it in tab order.
  function suggestion(option, product, code, text, unique) {
    const offers = (product.offers || []).filter(row => row.availability_status === "in_stock");
    const offer = offers.find(row => row.price != null) || offers[0];
    const priced = product.inventory_managed ? offer : product.price_status === "fixed" ? product : null;
    const price = document.createElement("b");
    price.textContent = priced?.price != null && priced.currency
      ? new Intl.NumberFormat("ru-RU", {maximumFractionDigits:3}).format(priced.price) + " " + (priced.currency === "RUB" ? "₽" : priced.currency)
      : "Цена по запросу";
    const imagePath = [product.main_image_card, product.main_image_url].find(path =>
      typeof path === "string" && /^\/(?:image|api\/assets)\//.test(path));
    const fallback = "/extension/cmteh/catalog/view/assets/studio/part-placeholder.svg";
    const original = /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i.test(product.main_image);
    const photo = document.createElement("img");
    photo.alt = "";
    photo.width = photo.height = 52;
    photo.src = imagePath || (original ? "/api/assets/" + product.main_image : fallback);
    option.prepend(photo);
    text.prepend(code);
    text.append(price);
    if (!unique || !product.id || !product.sku || articleKey(product.sku) !== articleKey(input.value)
        || (product.inventory_managed && (!offer || offers.length > 1 || product.offers_partial))) return;
    const button = document.createElement("button");
    button.type = "button";
    button.textContent = "В корзину";
    Object.assign(button.dataset, {addArticle:product.sku, productId:product.id, title:product.title, brand:product.brand});
    if (offer) Object.assign(button.dataset, {
      offerId:offer.offer_id, offerVersion:offer.offer_version, warehouseCode:offer.warehouse.code,
      warehouseName:offer.warehouse.name, warehouseCity:offer.warehouse.city,
      deliveryTerm:offer.delivery_term || "", price:offer.price ?? ""
    });
    const status = document.createElement("span");
    status.className = "request-announcement";
    status.setAttribute("role", "status");
    button.addEventListener("click", async event => {
      remember(product.sku);
      if (button.getAttribute("aria-disabled") === "true") return;
      button.setAttribute("aria-disabled", "true");
      try {
        if (!await addProduct(event) || !button.isConnected) return;
      } catch {
        temporaryFeedback(button, "Не добавлено", "Не удалось обновить корзину. Попробуйте ещё раз.");
        return;
      } finally {
        button.removeAttribute("aria-disabled");
      }
      const link = document.createElement("a");
      link.href = "/request";
      link.textContent = "Открыть корзину";
      const focused = document.activeElement === button;
      button.after(link);
      if (focused) link.focus({preventScroll:true});
      button.remove();
    });
    actions.append(button, status);
  }

  function show(values, recent) {
    close();
    if (!engaged || (!values.length && (!night || recent))) return;
    if (!values.length) {
      const link = document.createElement("a");
      link.href = "/parts-list?article=" + encodeURIComponent(input.value.trim());
      link.textContent = "Отправить на подбор";
      actions.append(link);
    }
    const title = recent ? "Недавние запросы" : "Подсказки";
    label.textContent = values.length ? title : "Совпадений нет";
    list.setAttribute("aria-label", recent ? title : "Поисковые подсказки");
    for (const value of values) {
      const option = document.createElement(recent ? "button" : "a");
      option.className = recent ? "history-item" : "suggestion-item";
      if (recent) {
        option.type = "button";
        const icon = document.createElement("span");
        icon.textContent = "↺";
        const text = document.createElement("strong");
        text.textContent = value;
        option.append(icon, text);
        option.addEventListener("click", () => go(value));
      } else {
        option.href = "/product/" + encodeURIComponent(value.slug);
        const code = document.createElement("span");
        code.className = "suggestion-code";
        code.textContent = value.sku;
        const text = document.createElement("span");
        const title = document.createElement("strong");
        const brand = document.createElement("small");
        title.textContent = value.title;
        brand.textContent = value.brand;
        text.append(title, brand);
        option.append(code, text);
        if (night) suggestion(option, value, code, text, values.length === 1);
      }
      option.id = "search-option-" + options.length;
      option.tabIndex = -1;
      option.setAttribute("role", "option");
      option.setAttribute("aria-selected", "false");
      option.addEventListener(night ? "mousedown" : "pointerdown", (event) => event.preventDefault());
      options.push(option);
      list.append(option);
    }
    showAll.hidden = recent;
    panel.hidden = false;
    if (night) panel.dispatchEvent(new Event("search-open"));
    input.setAttribute("aria-expanded", "true");
  }
  function refresh() {
    close();
    clearTimeout(timer);
    controller?.abort();
    if (!engaged || [...form.querySelectorAll("select")].some(select => select.value)) return;
    const value = input.value.trim();
    if (!value) {
      show(historyItems(), true);
      return;
    }
    if (value.length < 2 || value.length > 64) return;
    const request = new AbortController();
    controller = request;
    timer = setTimeout(async () => {
      try {
        const response = await fetch("/api/search?q=" + encodeURIComponent(value) + "&mode=suggestions", { signal: request.signal });
        if (!response.ok) return;
        const result = await response.json();
        if (!request.signal.aborted && engaged && input.value.trim() === value && Array.isArray(result.data)) {
          show(result.data.filter((item) => item && typeof item.slug === "string").slice(0, 6), false);
        }
      } catch {
        if (!request.signal.aborted) close();
      }
    }, 180);
  }
  input.addEventListener("focus", () => { engaged = true; refresh(); });
  input.addEventListener("input", () => { engaged = true; refresh(); });
  const wrap = input.closest(".search-wrap");
  if (night) {
    wrap.addEventListener("focusout", event => {
      if (wrap.contains(event.relatedTarget)) return;
      engaged = false;
      refresh();
    });
    actions.addEventListener("mousedown", event => event.preventDefault());
    panel.addEventListener("keydown", event => {
      if (event.key !== "Escape") return;
      event.preventDefault();
      input.focus();
      engaged = false;
      refresh();
    });
  } else input.addEventListener("blur", () => { engaged = false; refresh(); });
  // On a slow connection the user can already be typing when the module loads.
  if (document.body.classList.contains("shift") && document.activeElement === input && input.value.trim()) {
    engaged = true;
    refresh();
  }
  input.addEventListener("keydown", (event) => {
    if (event.key === "Escape" && !panel.hidden) {
      event.preventDefault();
      engaged = false;
      refresh();
      return;
    }
    if ((event.key === "ArrowDown" || event.key === "ArrowUp") && options.length) {
      event.preventDefault();
      const direction = event.key === "ArrowDown" ? 1 : -1;
      active = active < 0 ? (direction === 1 ? 0 : options.length - 1) : (active + direction + options.length) % options.length;
      options.forEach((option, index) => option.setAttribute("aria-selected", String(index === active)));
      input.setAttribute("aria-activedescendant", options[active].id);
      options[active].scrollIntoView({ block: "nearest" });
    }
    if (event.key === "Enter" && active >= 0) {
      event.preventDefault();
      options[active]?.click();
    }
  });
  showAll.addEventListener(night ? "mousedown" : "pointerdown", (event) => event.preventDefault());
  showAll.addEventListener("click", () => go(input.value));
  form.addEventListener("submit", (event) => { event.preventDefault(); go(input.value); });
}
setupSearch();

// Keep old deep links usable without treating pasted rows as chosen catalogue products.
if (location.pathname === '/request' && (location.hash === '#import' || location.hash === '#request-import' || new URLSearchParams(location.search).has('import'))) {
  const link = document.querySelector('#import a');
  link?.scrollIntoView({ block: 'center' });
}
