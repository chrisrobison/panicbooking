/* Panic Booking — cookie / preference consent banner.
   Self-contained: injects its own styles so it can run on any page regardless
   of which stylesheet that page loads. Plain browser JS, no build step.

   Panic Booking sets one strictly-necessary cookie (the login session,
   panicbooking_sid) which does not require consent. Everything else — remembered
   UI preferences kept in your browser's local storage — is non-essential and is
   only stored once you accept. There are no advertising or analytics trackers.

   Public API:
     window.PBConsent.allowsPreferences()  -> boolean
     window.PBConsent.get()                -> "all" | "essential" | null
   A "pb:consent" event fires on document whenever the choice changes. */
(function () {
  "use strict";

  var KEY = "pb_cookie_consent";
  var POLICY_HREF = "/privacy.html#cookies";

  function read() { try { return localStorage.getItem(KEY); } catch (e) { return null; } }
  function write(v) {
    try { localStorage.setItem(KEY, v); } catch (e) {}
    document.dispatchEvent(new CustomEvent("pb:consent", { detail: { value: v } }));
  }

  window.PBConsent = {
    get: read,
    allowsPreferences: function () { return read() === "all"; }
  };

  function injectStyles() {
    if (document.getElementById("pb-consent-styles")) return;
    var css =
      ".pb-cookie{position:fixed;left:16px;right:16px;bottom:16px;z-index:9999;" +
      "background:#16181d;color:#fff;border:1px solid rgba(255,255,255,.12);" +
      "border-radius:14px;box-shadow:0 18px 50px -12px rgba(0,0,0,.5);" +
      "font-family:'Inter',system-ui,-apple-system,Segoe UI,sans-serif;" +
      "transition:opacity .2s ease,transform .2s ease}" +
      ".pb-cookie.pb-hide{opacity:0;transform:translateY(8px);pointer-events:none}" +
      ".pb-cookie-in{max-width:1100px;margin:0 auto;padding:18px 20px;display:flex;" +
      "gap:20px;align-items:center;justify-content:space-between;flex-wrap:wrap}" +
      ".pb-cookie-copy{max-width:70ch}" +
      ".pb-cookie-copy strong{display:block;font-size:15px;margin-bottom:4px}" +
      ".pb-cookie-copy p{margin:0;font-size:13.5px;line-height:1.5;color:rgba(255,255,255,.72)}" +
      ".pb-cookie-copy a{color:#fff;text-decoration:underline}" +
      ".pb-cookie-actions{display:flex;gap:10px;flex-shrink:0}" +
      ".pb-cookie-btn{cursor:pointer;border-radius:9px;padding:11px 18px;font-size:14px;" +
      "font-weight:600;border:1px solid transparent;font-family:inherit}" +
      ".pb-cookie-accept{background:#e63946;color:#fff}" +
      ".pb-cookie-accept:hover{background:#c92d3a}" +
      ".pb-cookie-reject{background:transparent;color:#fff;border-color:rgba(255,255,255,.28)}" +
      ".pb-cookie-reject:hover{border-color:rgba(255,255,255,.6)}" +
      "@media(max-width:640px){.pb-cookie-actions{width:100%}.pb-cookie-btn{flex:1}}";
    var s = document.createElement("style");
    s.id = "pb-consent-styles";
    s.textContent = css;
    document.head.appendChild(s);
  }

  function render() {
    if (read()) return;
    injectStyles();
    var banner = document.createElement("div");
    banner.className = "pb-cookie";
    banner.setAttribute("role", "dialog");
    banner.setAttribute("aria-label", "Cookie preferences");
    banner.innerHTML =
      '<div class="pb-cookie-in">' +
        '<div class="pb-cookie-copy">' +
          '<strong>Cookies &amp; your privacy</strong>' +
          '<p>We use a single cookie to keep you signed in, and no advertising or analytics ' +
          'trackers. If we ever store non-essential preferences on your device, we’ll only do so ' +
          'with your consent. Read our <a href="' + POLICY_HREF + '">Privacy &amp; Cookie Policy</a>.</p>' +
        '</div>' +
        '<div class="pb-cookie-actions">' +
          '<button type="button" class="pb-cookie-btn pb-cookie-reject" data-consent="essential">Essential only</button>' +
          '<button type="button" class="pb-cookie-btn pb-cookie-accept" data-consent="all">Accept all</button>' +
        '</div>' +
      '</div>';
    banner.addEventListener("click", function (e) {
      var btn = e.target.closest("[data-consent]");
      if (!btn) return;
      write(btn.getAttribute("data-consent"));
      banner.classList.add("pb-hide");
      setTimeout(function () { if (banner.parentNode) banner.parentNode.removeChild(banner); }, 250);
    });
    document.body.appendChild(banner);
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", render);
  } else {
    render();
  }
})();
