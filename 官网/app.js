(function () {
  "use strict";

  const config = window.UCOOO_SITE_CONFIG || {};
  const doc = document;
  const root = doc.documentElement;
  const reducedMotion = window.matchMedia("(prefers-reduced-motion: reduce)");
  const header = doc.querySelector("[data-header]");
  const loader = doc.querySelector("[data-loader]");
  const toast = doc.querySelector("[data-toast]");
  const customerServiceQr = doc.querySelector("[data-customer-service-qr]");
  let currentRelease = null;

  const updateText = (selector, value) => {
    if (!value) return;
    doc.querySelectorAll(selector).forEach((element) => { element.textContent = value; });
  };

  const updateLink = (selector, value) => {
    if (!value) return;
    doc.querySelectorAll(selector).forEach((element) => { element.href = value; });
  };

  updateText("[data-product-name]", config.productName);
  updateText("[data-app-version]", config.androidVersion);
  updateText("[data-app-size]", config.androidSize);
  updateText("[data-year]", String(new Date().getFullYear()));
  updateLink(".js-h5", config.h5Url);
  updateLink(".js-privacy", config.privacyUrl);
  updateLink(".js-terms", config.termsUrl);

  if (config.productName) doc.title = `${config.productName} - 遇见同频的人`;

  const getVisitorId = () => {
    const storageKey = "ucooo_promo_visitor_id";
    try {
      const existing = localStorage.getItem(storageKey);
      if (existing) return existing;
      const id = window.crypto && window.crypto.randomUUID
        ? window.crypto.randomUUID()
        : `v_${Date.now()}_${Math.random().toString(16).slice(2)}`;
      localStorage.setItem(storageKey, id);
      return id;
    } catch (_error) {
      return `session_${Date.now()}`;
    }
  };

  const query = new URLSearchParams(window.location.search);
  const attribution = {
    channel: query.get("channel") || query.get("utm_source") || "official",
    campaign: query.get("campaign") || query.get("utm_campaign") || "homepage",
    medium: query.get("utm_medium") || "direct"
  };

  const shouldUseTrackedDownload = () => {
    const localHosts = ["127.0.0.1", "localhost"];
    return Boolean(config.androidDownloadEndpoint)
      && window.location.protocol !== "file:"
      && !localHosts.includes(window.location.hostname);
  };

  const buildDownloadUrl = (position) => {
    if (!shouldUseTrackedDownload()) {
      return new URL(config.androidUrl || "./downloads/ucooo-android.apk", window.location.href).href;
    }
    const url = new URL(config.androidDownloadEndpoint, window.location.href);
    url.searchParams.set("position", position || "unknown");
    url.searchParams.set("channel", attribution.channel);
    url.searchParams.set("campaign", attribution.campaign);
    url.searchParams.set("medium", attribution.medium);
    url.searchParams.set("visitor_id", getVisitorId());
    url.searchParams.set("platform", "android");
    url.searchParams.set("app_id", config.appId || "");
    url.searchParams.set("package_name", config.packageName || "");
    url.searchParams.set("release_channel", config.androidChannel || "official");
    url.searchParams.set("channel", attribution.channel || "official");
    url.searchParams.set("locale", config.locale || "zh-cn");
    if (currentRelease?.release_id) url.searchParams.set("release_id", String(currentRelease.release_id));
    url.searchParams.set("app_version", config.androidVersion || "");
    if (currentRelease?.version_code) url.searchParams.set("version_code", String(currentRelease.version_code));
    return url.href;
  };

  const makeQrDataUrl = (value) => {
    if (typeof window.qrcode !== "function") return "";
    const qr = window.qrcode(0, "M");
    qr.addData(value || "");
    qr.make();
    return qr.createDataURL(6, 2);
  };

  const updateDownloadLinks = () => {
    doc.querySelectorAll(".js-download").forEach((link) => {
      link.href = buildDownloadUrl(link.dataset.trackPosition);
      if (shouldUseTrackedDownload()) link.removeAttribute("download");
    });
    doc.querySelectorAll("[data-qr]").forEach((image) => {
      const value = image.dataset.qr === "android" ? buildDownloadUrl("qr_download") : config.h5Url;
      image.src = makeQrDataUrl(value);
    });
  };

  updateDownloadLinks();

  const loadWebsiteRelease = async () => {
    if (!config.releaseEndpoint || window.location.protocol === "file:") return;
    let timeout = 0;
    try {
      const url = new URL(config.releaseEndpoint, window.location.href);
      url.searchParams.set("platform", "android");
      url.searchParams.set("app_id", config.appId || "");
      url.searchParams.set("package_name", config.packageName || "");
      url.searchParams.set("channel", config.androidChannel || "official");
      url.searchParams.set("locale", config.locale || "zh-cn");
      const controller = typeof AbortController === "function" ? new AbortController() : null;
      timeout = window.setTimeout(() => controller?.abort(), 5000);
      const response = await fetch(url.href, {
        method: "GET",
        cache: "no-store",
        credentials: "omit",
        headers: { Accept: "application/json" },
        signal: controller?.signal
      });
      window.clearTimeout(timeout);
      if (!response.ok) return;
      const json = await response.json();
      const payload = json && typeof json.data === "object" && json.data !== null ? json.data : json;
      if (!payload || payload.has_release !== true || !payload.version_name) return;
      currentRelease = payload;
      config.androidVersion = String(payload.version_name);
      if (Number.isFinite(Number(payload.package_size)) && Number(payload.package_size) > 0) {
        config.androidSize = `${(Number(payload.package_size) / 1048576).toFixed(1)} MB`;
      }
      if (payload.download_url) config.androidUrl = String(payload.download_url);
      updateText("[data-app-version]", config.androidVersion);
      updateText("[data-app-size]", config.androidSize);
      updateDownloadLinks();
    } catch (_error) {
      if (timeout) window.clearTimeout(timeout);
      // Keep the checked-in version and local APK fallback when the public API is unavailable.
    }
  };

  void loadWebsiteRelease();

  const loadWebsiteContact = async () => {
    if (!config.contactEndpoint || window.location.protocol === "file:" || !customerServiceQr) return;
    let timeout = 0;
    try {
      const url = new URL(config.contactEndpoint, window.location.href);
      const controller = typeof AbortController === "function" ? new AbortController() : null;
      timeout = window.setTimeout(() => controller?.abort(), 5000);
      const response = await fetch(url.href, {
        method: "GET",
        cache: "no-store",
        credentials: "omit",
        headers: { Accept: "application/json" },
        signal: controller?.signal
      });
      window.clearTimeout(timeout);
      if (!response.ok) return;
      const json = await response.json();
      const payload = json && typeof json.data === "object" && json.data !== null ? json.data : json;
      const qrUrl = payload && payload.has_qrcode === true ? String(payload.qrcode_url || "") : "";
      if (!qrUrl) return;
      const image = customerServiceQr.querySelector("img");
      if (!image) return;
      image.src = qrUrl;
      customerServiceQr.hidden = false;
    } catch (_error) {
      if (timeout) window.clearTimeout(timeout);
      // Keep the optional customer-service QR hidden until it is configured.
    }
  };

  void loadWebsiteContact();

  const track = (eventName, position, extra = {}) => {
    if (!config.analyticsEndpoint) return;
    const payload = JSON.stringify({
      event: eventName,
      position: position || "unknown",
      visitor_id: getVisitorId(),
      page_url: window.location.href,
      referrer: doc.referrer || "",
      channel: attribution.channel,
      campaign: attribution.campaign,
      medium: attribution.medium,
      screen: `${window.screen.width}x${window.screen.height}`,
      language: navigator.language || "",
      occurred_at: new Date().toISOString(),
      ...extra
    });
    let queued = false;
    if (navigator.sendBeacon) {
      queued = navigator.sendBeacon(config.analyticsEndpoint, new Blob([payload], { type: "application/json" }));
    }
    if (!queued) {
      fetch(config.analyticsEndpoint, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: payload,
        keepalive: true,
        credentials: "omit"
      }).catch(() => {});
    }
  };

  const showToast = (title, message = "") => {
    if (!toast) return;
    toast.replaceChildren();

    const icon = doc.createElement("span");
    icon.className = "toast-icon";
    icon.setAttribute("aria-hidden", "true");
    icon.textContent = "✓";

    const copy = doc.createElement("span");
    copy.className = "toast-copy";
    const heading = doc.createElement("strong");
    heading.textContent = title;
    copy.appendChild(heading);
    if (message) {
      const detail = doc.createElement("span");
      detail.textContent = message;
      copy.appendChild(detail);
    }

    toast.append(icon, copy);
    toast.classList.add("show");
    window.clearTimeout(showToast.timer);
    showToast.timer = window.setTimeout(() => toast.classList.remove("show"), 3600);
  };

  const isMobileVisitor = () => {
    if (typeof navigator.userAgentData?.mobile === "boolean") {
      return navigator.userAgentData.mobile;
    }
    const mobileUserAgent = /Android|webOS|iPhone|iPad|iPod|BlackBerry|IEMobile|Opera Mini|Mobile/i;
    const iPadDesktopMode = navigator.platform === "MacIntel" && navigator.maxTouchPoints > 1;
    return mobileUserAgent.test(navigator.userAgent) || iPadDesktopMode;
  };

  const copyToClipboard = async (value) => {
    if (navigator.clipboard?.writeText && window.isSecureContext) {
      try {
        await navigator.clipboard.writeText(value);
        return true;
      } catch (_error) {
        // Fall through to the legacy copy path for restrictive desktop browsers.
      }
    }

    const textarea = doc.createElement("textarea");
    textarea.value = value;
    textarea.setAttribute("readonly", "");
    textarea.style.position = "fixed";
    textarea.style.opacity = "0";
    textarea.style.pointerEvents = "none";
    doc.body.appendChild(textarea);
    textarea.select();
    let copied = false;
    try {
      copied = doc.execCommand("copy");
    } catch (_error) {
      copied = false;
    }
    textarea.remove();
    return copied;
  };

  doc.querySelectorAll(".js-download").forEach((link) => {
    link.addEventListener("click", (event) => {
      if (!config.androidUrl) {
        event.preventDefault();
        showToast("安装包准备中", "请稍后再试。");
        return;
      }
      track("android_download_click", link.dataset.trackPosition, { app_version: config.androidVersion || "" });
    });
  });
  const mobileVisitor = isMobileVisitor();
  doc.querySelectorAll(".js-h5").forEach((link) => {
    link.title = mobileVisitor ? "在浏览器中打开" : "复制网址并在手机浏览器打开";
    link.addEventListener("click", async (event) => {
      track("h5_open_click", link.dataset.trackPosition, { open_mode: mobileVisitor ? "direct" : "copy" });
      if (mobileVisitor) return;

      event.preventDefault();
      const url = config.h5Url || link.href;
      const copied = await copyToClipboard(url);
      if (copied) {
        showToast("网址已复制", "请发送到手机浏览器打开，或扫描页面下方二维码。");
      } else {
        showToast("请在手机端打开", `网址：${url}`);
      }
    });
  });

  const menuButton = doc.querySelector("[data-menu-button]");
  const mobileMenu = doc.querySelector("[data-mobile-menu]");
  const setMenu = (open) => {
    if (!menuButton || !mobileMenu) return;
    menuButton.setAttribute("aria-expanded", String(open));
    menuButton.setAttribute("aria-label", open ? "关闭导航菜单" : "打开导航菜单");
    mobileMenu.setAttribute("aria-hidden", String(!open));
    mobileMenu.classList.toggle("open", open);
    doc.body.classList.toggle("menu-open", open);
  };
  menuButton?.addEventListener("click", () => setMenu(menuButton.getAttribute("aria-expanded") !== "true"));
  mobileMenu?.querySelectorAll("a").forEach((link) => link.addEventListener("click", () => setMenu(false)));

  const fanStage = doc.querySelector("[data-fan-stage]");
  if (fanStage && !reducedMotion.matches) {
    fanStage.addEventListener("pointermove", (event) => {
      const bounds = fanStage.getBoundingClientRect();
      const x = ((event.clientX - bounds.left) / bounds.width - 0.5) * 2;
      const y = ((event.clientY - bounds.top) / bounds.height - 0.5) * 2;
      fanStage.style.setProperty("--pointer-x", x.toFixed(3));
      fanStage.style.setProperty("--pointer-y", y.toFixed(3));
    });
    fanStage.addEventListener("pointerleave", () => {
      fanStage.style.setProperty("--pointer-x", "0");
      fanStage.style.setProperty("--pointer-y", "0");
    });
  }

  const carousel = doc.querySelector("[data-carousel]");
  const carouselTrack = doc.querySelector("[data-carousel-track]");
  const prevButton = doc.querySelector("[data-carousel-prev]");
  const nextButton = doc.querySelector("[data-carousel-next]");
  let carouselIndex = 0;

  const carouselMetrics = () => {
    if (!carousel || !carouselTrack) return { step: 448, max: 0 };
    const card = carouselTrack.querySelector(".experiment-card");
    const step = card ? card.getBoundingClientRect().width + 18 : 448;
    return { step, max: Math.max(0, carouselTrack.scrollWidth - window.innerWidth) };
  };

  const updateCarousel = () => {
    if (!carouselTrack || window.innerWidth <= 760) return;
    const metrics = carouselMetrics();
    const x = Math.min(metrics.max, carouselIndex * metrics.step);
    carouselTrack.style.setProperty("--track-x", `${-x}px`);
    if (prevButton) prevButton.disabled = x <= 0;
    if (nextButton) nextButton.disabled = x >= metrics.max - 2;
  };

  prevButton?.addEventListener("click", () => { carouselIndex = Math.max(0, carouselIndex - 1); updateCarousel(); });
  nextButton?.addEventListener("click", () => { carouselIndex += 1; updateCarousel(); });
  updateCarousel();

  if (carousel && carouselTrack) {
    let dragStart = 0;
    let dragBase = 0;
    let dragging = false;
    carousel.addEventListener("pointerdown", (event) => {
      if (window.innerWidth <= 760 || event.target.closest("a,button")) return;
      dragging = true;
      dragStart = event.clientX;
      dragBase = carouselIndex;
      carousel.setPointerCapture(event.pointerId);
    });
    carousel.addEventListener("pointerup", (event) => {
      if (!dragging) return;
      dragging = false;
      const distance = dragStart - event.clientX;
      if (Math.abs(distance) > 45) carouselIndex = Math.max(0, dragBase + (distance > 0 ? 1 : -1));
      updateCarousel();
    });
    carousel.addEventListener("pointercancel", () => { dragging = false; });
  }

  const colorData = {
    yanhong: { hex: "#c04851", name: "玉红", pinyin: "yuhong", kicker: "FIRST HELLO / 初见", copy: "一句你好，让陌生有了温度。" },
    pink: { hex: "#f62a7e", name: "心动粉", pinyin: "xindongfen", kicker: "FIRST GLANCE / 心动", copy: "第一眼，就想认真认识你。" },
    crimson: { hex: "#ee3f4d", name: "茶花红", pinyin: "chahuahong", kicker: "SINCERE / 热烈", copy: "认真表达，让喜欢被看见。" },
    cloud: { hex: "#d8e3e7", name: "云水蓝", pinyin: "yunshuilan", kicker: "GENTLE / 松弛", copy: "舒服的关系，不必刻意找话题。" },
    lake: { hex: "#b0d5df", name: "湖水蓝", pinyin: "hushuilan", kicker: "SAME FREQUENCY / 同频", copy: "和同频的人，聊到忘记时间。" },
    cyan: { hex: "#57c3c2", name: "月影青", pinyin: "yueyingqing", kicker: "LATE NIGHT / 夜聊", copy: "深夜的回应，比月光更近。" },
    jade: { hex: "#12aa9c", name: "美蝶绿", pinyin: "meidielv", kicker: "NEW / 新鲜", copy: "每一次遇见，都有新的可能。" },
    yellow: { hex: "#f4e46b", name: "相遇黄", pinyin: "xiangyuhuang", kicker: "JUST IN TIME / 相遇", copy: "世界很大，我们刚好遇见。" },
    amber: { hex: "#f9a633", name: "琥珀黄", pinyin: "hupohuang", kicker: "WARM / 温暖", copy: "把今天的好心情，分享给你。" },
    peach: { hex: "#f6dcce", name: "桃夭", pinyin: "taoyao", kicker: "SOFT / 温柔", copy: "温柔不是距离，是认真回应。" },
    ivory: { hex: "#f7f4ed", name: "月白", pinyin: "yuebai", kicker: "HONEST / 坦诚", copy: "真实一点，关系才会更近一点。" },
    violet: { hex: "#806d9e", name: "槿紫", pinyin: "jinzi", kicker: "MYSTERY / 好奇", copy: "还有很多故事，等你慢慢发现。" },
    indigo: { hex: "#2e317c", name: "满天星紫", pinyin: "mantianxingzi", kicker: "STARRY / 浪漫", copy: "在人群里，看见属于你的那束光。" },
    ink: { hex: "#101f30", name: "暗蓝", pinyin: "anlan", kicker: "TRUST / 安心", copy: "每一次认真靠近，都值得被保护。" },
    silver: { hex: "#cdd1d3", name: "银鱼白", pinyin: "yinyubai", kicker: "CLEAR / 清澈", copy: "不设滤镜，也能自在做自己。" },
    rose: { hex: "#ee4866", name: "淡蕊香红", pinyin: "danruixianghong", kicker: "HEARTBEAT / 回响", copy: "心动不是独白，会有人回应。" },
    sky: { hex: "#93b5cf", name: "星蓝", pinyin: "xinglan", kicker: "DISTANCE / 靠近", copy: "距离很远，对话可以很近。" },
    green: { hex: "#1a6840", name: "梧枝绿", pinyin: "wuzhilv", kicker: "GROW / 生长", copy: "好的关系，会让彼此更自由。" }
  };

  const colorLab = doc.querySelector("[data-color-lab]");
  const colorStage = doc.querySelector("[data-color-stage]");
  const colorCatalog = doc.querySelector("[data-color-catalog]");
  const colorName = doc.querySelector("[data-color-chinese]");
  const colorPinyin = doc.querySelector("[data-color-pinyin]");
  const colorHex = doc.querySelector("[data-color-hex]");
  const colorKicker = doc.querySelector("[data-color-kicker]");
  const colorCopy = doc.querySelector("[data-color-copy]");
  const colorCount = doc.querySelector("[data-color-count]");
  const colorSequence = ["lake", "pink", "yellow", "violet", "ink"];
  let activeColor = "lake";

  const hexToRgb = (hex) => {
    const value = hex.replace("#", "");
    return {
      r: parseInt(value.slice(0, 2), 16),
      g: parseInt(value.slice(2, 4), 16),
      b: parseInt(value.slice(4, 6), 16)
    };
  };

  const rgbToCmyk = ({ r, g, b }) => {
    const rp = r / 255;
    const gp = g / 255;
    const bp = b / 255;
    const k = 1 - Math.max(rp, gp, bp);
    if (k >= .999) return { c: 0, m: 0, y: 0, k: 100 };
    return {
      c: Math.round(((1 - rp - k) / (1 - k)) * 100),
      m: Math.round(((1 - gp - k) / (1 - k)) * 100),
      y: Math.round(((1 - bp - k) / (1 - k)) * 100),
      k: Math.round(k * 100)
    };
  };

  const setColor = (key) => {
    const item = colorData[key];
    if (!item || !colorStage) return;
    activeColor = key;
    const rgb = hexToRgb(item.hex);
    const cmyk = rgbToCmyk(rgb);
    const luminance = (rgb.r * .299 + rgb.g * .587 + rgb.b * .114) / 255;
    colorStage.style.setProperty("--color-bg", item.hex);
    colorStage.style.setProperty("--color-fg", luminance > .67 ? "#252525" : "#ffffff");
    if (colorName) {
      colorName.innerHTML = Array.from(item.name).map((letter) => `<span>${letter}</span>`).join("");
      colorName.setAttribute("aria-label", item.name);
    }
    if (colorPinyin) colorPinyin.textContent = item.pinyin;
    if (colorHex) colorHex.textContent = item.hex.toUpperCase();
    if (colorKicker) colorKicker.textContent = item.kicker;
    if (colorCopy) colorCopy.textContent = item.copy;
    const sequenceIndex = colorSequence.indexOf(key);
    if (colorCount) colorCount.textContent = sequenceIndex >= 0 ? `${String(sequenceIndex + 1).padStart(2, "0")} / 05` : "UCOOO / COLOR";
    Object.entries(rgb).forEach(([channel, value]) => updateText(`[data-rgb="${channel}"]`, String(value)));
    Object.entries(cmyk).forEach(([channel, value]) => updateText(`[data-cmyk="${channel}"]`, String(value)));
    colorCatalog?.querySelectorAll("button").forEach((button) => button.classList.toggle("active", button.dataset.color === key));
  };

  colorCatalog?.querySelectorAll("button").forEach((button) => {
    button.addEventListener("click", () => {
      const key = button.dataset.color;
      setColor(key);
    });
  });

  const community = doc.querySelector("[data-community-canvas]");
  let ticking = false;
  const clamp = (min, value, max) => Math.min(max, Math.max(min, value));
  const onFrame = () => {
    const y = window.scrollY;
    if (header) header.classList.toggle("compact", y > 24);

    if (fanStage && window.innerWidth > 760) {
      fanStage.style.setProperty("--fan-progress", clamp(0, y / 620, 1).toFixed(3));
    }

    if (community) {
      const bounds = community.getBoundingClientRect();
      const progress = clamp(-1, (window.innerHeight - bounds.top) / (window.innerHeight + bounds.height), 1);
      community.style.setProperty("--community-y", progress.toFixed(3));
    }
    ticking = false;
  };

  const requestFrame = () => {
    if (ticking) return;
    ticking = true;
    window.requestAnimationFrame(onFrame);
  };

  window.addEventListener("scroll", requestFrame, { passive: true });
  window.addEventListener("resize", () => { updateCarousel(); requestFrame(); }, { passive: true });
  onFrame();

  const finishLoad = () => {
    window.setTimeout(() => loader?.classList.add("loaded"), reducedMotion.matches ? 0 : 360);
    track("page_view", "homepage", { viewport: `${window.innerWidth}x${window.innerHeight}` });
  };
  window.addEventListener("load", finishLoad, { once: true });
  window.setTimeout(() => loader?.classList.add("loaded"), 1300);
})();
