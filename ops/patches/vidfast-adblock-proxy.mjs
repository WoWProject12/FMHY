#!/usr/bin/env node
/**
 * Same-origin VidFast embed proxy (WARP SOCKS).
 * Upstream live domain is vidfast.vc (vidfast.ac has no DNS).
 * Public path: /fast/
 * nginx: /fast/ -> http://127.0.0.1:3042/
 *
 * Movie: /fast/movie/{tmdbId}?autoPlay=true
 * TV:    /fast/tv/{tmdbId}/{s}/{e}?autoPlay=true
 */
import http from "node:http"
import { request as httpsRequest } from "node:https"
import { URL } from "node:url"
import { createRequire } from "node:module"
import fs from "node:fs"
import path from "node:path"
import { SocksProxyAgent } from "socks-proxy-agent"

const require = createRequire(import.meta.url)
const PORT = Number(process.env.VIDFAST_PROXY_PORT || 3042)
const BIND = process.env.VIDFAST_PROXY_BIND || "127.0.0.1"
const UPSTREAM = (process.env.VIDFAST_UPSTREAM || "https://vidfast.vc").replace(/\/$/, "")
const SOCKS = process.env.VIDFAST_SOCKS || "socks5h://127.0.0.1:40000"
const PREFIX = process.env.VIDFAST_PUBLIC_PREFIX || "/fast"
const LEGACY_PREFIXES = ["/fast", "/vidfast-proxy"]
const CHROME =
  process.env.CHROMIUM_PATH ||
  process.env.PUPPETEER_EXECUTABLE_PATH ||
  "/usr/bin/chromium-browser"
const agent = new SocksProxyAgent(SOCKS)

/** Playwright Chromium — Node SOCKS gets APA91 409/429; real Chrome TLS beats it. */
let chromiumMod = null
try {
  chromiumMod = require("/var/www/chillflix.pw/scripts/vidrift-grant-app/node_modules/playwright-core")
} catch {
  try {
    chromiumMod = require("playwright-core")
  } catch {
    chromiumMod = null
  }
}
/** @type {import('playwright-core').Browser | null} */
let browser = null
/** @type {import('playwright-core').BrowserContext | null} */
let context = null
/** @type {import('playwright-core').Page | null} */
let apiPage = null
/** @type {Promise<void> | null} */
let bootPromise = null
let chromiumChain = Promise.resolve()
const CHROMIUM_FETCH_TIMEOUT_MS = Number(process.env.VIDFAST_CHROMIUM_FETCH_MS || 25_000)
/** Last movie/tv path — warm Chromium on the same title before key POSTs. */
let lastWarmPath = "/movie/550"
/** @type {Map<string, { m3u8: string, expires: number }>} */
const unlockCache = new Map()
const UNLOCK_TTL_MS = Number(process.env.VIDFAST_UNLOCK_TTL_MS || 8 * 60 * 1000)

/** Upstream Set-Cookie jar — VidFast 401s often mean missing session after HTML load. */
const upstreamCookies = new Map()

function rememberCookies(setCookie) {
  if (!setCookie) return
  const list = Array.isArray(setCookie) ? setCookie : [setCookie]
  for (const raw of list) {
    const part = String(raw || "").split(";")[0]
    const eq = part.indexOf("=")
    if (eq <= 0) continue
    const name = part.slice(0, eq).trim()
    const val = part.slice(eq + 1).trim()
    if (name) upstreamCookies.set(name, val)
  }
}

function cookieHeader() {
  if (!upstreamCookies.size) return ""
  return [...upstreamCookies.entries()].map(([k, v]) => `${k}=${v}`).join("; ")
}

/**
 * Cookies safe to forward upstream.
 * Keep VidFast session (GL_*) and Cloudflare clearance — dropping cf_clearance
 * caused APA91/vm-key 401s when the HTML challenge had already been solved.
 */
const VF_COOKIE_RE = /^(GL_|vf_|vidfast|VF_|cf_clearance|__cf)/i

function parseClientVfCookies(cookieHeaderValue) {
  /** @type {Map<string, string>} */
  const out = new Map()
  if (!cookieHeaderValue) return out
  for (const part of String(cookieHeaderValue).split(";")) {
    const eq = part.indexOf("=")
    if (eq <= 0) continue
    const name = part.slice(0, eq).trim()
    const val = part.slice(eq + 1).trim()
    if (name && VF_COOKIE_RE.test(name)) out.set(name, val)
  }
  return out
}

function rememberClientCookies(cookieHeaderValue) {
  for (const [name, val] of parseClientVfCookies(cookieHeaderValue)) {
    upstreamCookies.set(name, val)
  }
  // Drop host-only Chillflix cookies that poison the upstream jar.
  for (const name of [...upstreamCookies.keys()]) {
    if (!VF_COOKIE_RE.test(name)) upstreamCookies.delete(name)
  }
}

function mergedCookieHeader(clientCookie) {
  rememberClientCookies(clientCookie)
  const perReq = parseClientVfCookies(clientCookie)
  // Prefer the current request's VF cookies; fall back to jar.
  const merged = new Map(upstreamCookies)
  for (const [k, v] of perReq) merged.set(k, v)
  if (!merged.size) return ""
  return [...merged.entries()].map(([k, v]) => `${k}=${v}`).join("; ")
}

/** Embed UI query (?autoplay&theme&server…) must not ride on APA91/vm-key. */
function stripEmbedQuery(pathWithQuery) {
  const s = String(pathWithQuery || "")
  const q = s.indexOf("?")
  if (q < 0) return s
  const pathOnly = s.slice(0, q)
  // Key/protection routes reject embed chrome qs (409) — drop the query entirely.
  if (/\/APA91/i.test(pathOnly) || /\/vm-key/i.test(pathOnly) || /\/_protection\//i.test(pathOnly)) {
    return pathOnly
  }
  return s
}

/** Rewrite upstream Set-Cookie for the /fast origin (drop Domain=vidfast). */
function rewriteSetCookieForClient(setCookie) {
  if (!setCookie) return []
  const list = Array.isArray(setCookie) ? setCookie : [setCookie]
  const out = []
  for (const raw of list) {
    let c = String(raw || "")
    if (!c) continue
    c = c.replace(/;\s*Domain\s*=\s*[^;]*/gi, "")
    c = c.replace(/;\s*SameSite\s*=\s*None/gi, "; SameSite=Lax")
    if (!/;\s*Path\s*=/i.test(c)) c += "; Path=/"
    out.push(c)
  }
  return out
}

const CDN_ROOT = process.env.CHILLFLIX_CDN_ROOT || "/var/www/chillflix.pw/public/cdn"
const ADCASH_MARKER =
  process.env.ADCASH_LIB_MARKER || "/var/www/chillflix.pw/storage/adcash-lib-src.txt"

/** @type {Map<string, { status: number, headers: Record<string, string>, body: Buffer, expires: number }>} */
const responseCache = new Map()
const EMBED_CACHE_TTL_MS = Number(process.env.VIDFAST_EMBED_CACHE_MS || 5 * 60 * 1000)
const DISK_CACHE_DIR =
  process.env.VIDFAST_DISK_CACHE || "/var/cache/chillflix-fast"
const DISK_CACHE_TTL_MS = Number(
  process.env.VIDFAST_DISK_CACHE_MS || 6 * 60 * 60 * 1000,
)

try {
  fs.mkdirSync(DISK_CACHE_DIR, { recursive: true })
} catch {
  /* optional */
}

function diskKey(key) {
  return path.join(
    DISK_CACHE_DIR,
    Buffer.from(key).toString("base64url").slice(0, 180) + ".json",
  )
}

function diskCacheGet(key) {
  try {
    const raw = fs.readFileSync(diskKey(key), "utf8")
    const parsed = JSON.parse(raw)
    if (!parsed || Date.now() > Number(parsed.expires || 0)) return null
    if (Number(parsed.status) >= 400) return null
    return {
      status: Number(parsed.status) || 200,
      headers: { ...(parsed.headers || {}) },
      body: Buffer.from(String(parsed.bodyB64 || ""), "base64"),
    }
  } catch {
    return null
  }
}

function diskCachePut(key, value, ttlMs) {
  if (!value || value.status >= 400) return
  try {
    fs.writeFileSync(
      diskKey(key),
      JSON.stringify({
        status: value.status,
        headers: { ...(value.headers || {}) },
        bodyB64: Buffer.from(value.body || []).toString("base64"),
        expires: Date.now() + ttlMs,
      }),
    )
  } catch {
    /* optional */
  }
}

function cacheGet(key) {
  const hit = responseCache.get(key)
  if (!hit) return null
  if (Date.now() > hit.expires) {
    responseCache.delete(key)
    return null
  }
  return {
    status: hit.status,
    headers: { ...hit.headers },
    body: Buffer.from(hit.body),
  }
}

function cachePut(key, value, ttlMs) {
  if (!value || value.status >= 400) return
  if (responseCache.size > 200) {
    const first = responseCache.keys().next().value
    if (first) responseCache.delete(first)
  }
  responseCache.set(key, {
    status: value.status,
    headers: { ...(value.headers || {}) },
    body: Buffer.from(value.body || []),
    expires: Date.now() + ttlMs,
  })
  if (ttlMs >= EMBED_CACHE_TTL_MS) {
    diskCachePut(key, value, Math.max(ttlMs, DISK_CACHE_TTL_MS))
  }
}

const AD_HOST_RE =
  /doubleclick|googlesyndication|googleadservices|googletagservices|googletagmanager|pagead2\.|exoclick|propellerads|popads\.net|adsterra|juicyads|clickadu|galaksion|hilltopads|monetag|pubfuture|tsyndicate|adnxs|imasdk\.googleapis|securepubads|pagead|adservice\.google|trafficjunky|adsco\.re|onclicka|richads|popcash|adskeeper|mgid|outbrain|taboola|umami\.vidfast|ad\.mail\.ru|yandex\.ru\/ads|adform\.net|openx\.net|rubiconproject|pubmatic|criteo|smartadserver|moatads|scorecardresearch|quantserve|hotjar|fullstory|s\.ad[sx]|popunder|push-notification|pushads|ad-delivery|adserver|advertising|adsystem|adcolony|unityads|vungle|applovin|ironsource|chartboost|usrpubtrck|rapidadexchange|uevladuz|adexchangegate|adexchangescript|adexchangeclear|profitableratecpm|highperformancecpm|onclickgenius|popmyads|adcash|propeller|zeroredirect|redirecting|trafficfactory|adoperator|admaven|torpedoads|inpage-push|pushazam|sh.creativcdn|creativcdn|streamrail|spotx|spotxchange|springserve|teads|yieldmo|triplelift|sharethrough|media\.net|casalemedia|liadm|liveramp|bidswitch|smartclip|fwmrm\.net|stickyadstv|innovid|sizmek|flashtalking|adsafeprotected|doubleverify|integralads|iasds|moatpixel/i

const ALLOW_SCRIPT_RE =
  /\/fast\/|\/vidfast-proxy\/|\/cdn\/|fonts\.googleapis|fonts\.gstatic|gstatic\.com\/cv\/js\/sender|cdn-cgi\/challenge-platform|acscdn\.com|adbpage\.com|_next\/static/i

/** @type {{ lib: string, boot: string, zone: string, enabled: boolean, at: number }} */
let adcashCache = {
  lib: "/cdn/7tnkkq6x.js",
  boot: "/cdn/3mbzf6w7.js",
  zone: "12342562",
  enabled: true,
  at: 0,
}

function fileExistsPublic(webPath) {
  try {
    if (!webPath || !webPath.startsWith("/cdn/")) return false
    return fs.existsSync(path.join("/var/www/chillflix.pw/public", webPath))
  } catch {
    return false
  }
}

function newestCdnLib() {
  try {
    const boot = new Set(["3mbzf6w7.js", "popunder-boot.js", "monetag-antiblock-embed.js"])
    const files = fs
      .readdirSync(CDN_ROOT)
      .filter((f) => f.endsWith(".js") && !f.includes(".bak") && !boot.has(f))
      .map((f) => {
        const full = path.join(CDN_ROOT, f)
        const st = fs.statSync(full)
        return { f, mtime: st.mtimeMs, size: st.size }
      })
      .filter((x) => x.size > 50_000)
      .sort((a, b) => b.mtime - a.mtime)
    if (files[0]) return `/cdn/${files[0].f}`
  } catch {
    /* ignore */
  }
  return "/cdn/7tnkkq6x.js"
}

function resolveAdcashConfig() {
  if (Date.now() - adcashCache.at < 15_000) return adcashCache
  let lib = process.env.ADCASH_LIB_SRC || ""
  let boot = process.env.ADCASH_BOOT_SRC || "/cdn/3mbzf6w7.js"
  let zone = process.env.ADCASH_ZONE || "12342562"
  let enabled = process.env.ADCASH_ENABLED !== "0"
  if (!lib) {
    try {
      lib = fs.readFileSync(ADCASH_MARKER, "utf8").trim()
    } catch {
      lib = ""
    }
  }
  if (!fileExistsPublic(lib)) lib = newestCdnLib()
  if (!fileExistsPublic(boot)) boot = "/cdn/3mbzf6w7.js"
  adcashCache = { lib, boot, zone, enabled, at: Date.now() }
  return adcashCache
}

function stripIncomingPrefix(pathname) {
  let p = pathname || "/"
  for (const pref of LEGACY_PREFIXES) {
    if (p === pref) return "/"
    if (p.startsWith(pref + "/")) return p.slice(pref.length) || "/"
  }
  return p
}

function buildHeadInject() {
  const ads = resolveAdcashConfig()
  const guard = `<script data-cf-fast-guard="1">(function(){
try{document.title="Chillflix"}catch(e){}
/* Keep VidFast session cookies on our origin (strip Domain=vidfast.*) so
   /fast/APA91 key POSTs carry GL_UI4 to the proxy → upstream. */
try{
  var cookieDesc=Object.getOwnPropertyDescriptor(Document.prototype,"cookie")||Object.getOwnPropertyDescriptor(HTMLDocument.prototype,"cookie");
  if(cookieDesc&&cookieDesc.set&&cookieDesc.get){
    Object.defineProperty(Document.prototype,"cookie",{
      configurable:!0,enumerable:!0,
      get:function(){return cookieDesc.get.call(this)},
      set:function(v){
        try{
          v=String(v||"").replace(/;\\s*Domain\\s*=\\s*[^;]*/ig,"");
          if(/vidfast\\./i.test(v)) v=v.replace(/;\\s*Domain\\s*=\\s*[^;]*/ig,"");
        }catch(e){}
        return cookieDesc.set.call(this,v);
      }
    });
  }
}catch(e){}
var re=${AD_HOST_RE};
var PREFIX=${JSON.stringify(PREFIX)};
var UPSTREAM_HOSTS=["vidfast.vc","www.vidfast.vc","vidfast.pro","vidfast.io","vidfast.ac","www.vidfast.ac"];
function bad(u){try{u=String(u||"");if(!u||u==="about:blank")return!1;if(u.indexOf(PREFIX+"/")===0||u.indexOf("/cdn/")===0||u.indexOf("acscdn.com")!==-1||u.indexOf("adbpage.com")!==-1)return!1;return re.test(u)}catch(e){return!1}}
var MEDIA_HOST_RE=/goldenkite\.top|warmsquare\.top|coolpine\.top|brightcdn|shadowwave|vidgod\.|bunnycdn|b-cdn\.net|cloudfront\.net|fastly|akamaized|hls\./i;
function needsPrefix(p){try{p=String(p||"");if(!p||p.indexOf(PREFIX+"/")===0||p.indexOf("/cdn/")===0)return!1;return /^\\/(APA91|_protection|_next|_media)(\\/|$)/i.test(p)||/\\/vm-key/i.test(p)}catch(e){return!1}}
function fixUrl(u){try{u=String(u||"");if(!u)return u;if(u.indexOf(PREFIX+"/")===0||u.indexOf("/cdn/")===0)return u;if(u.charAt(0)==="/"&&u.charAt(1)!=="/")return PREFIX+u;var x=new URL(u,location.href);if(x.pathname.indexOf(PREFIX+"/")===0||x.pathname.indexOf("/cdn/")===0)return x.pathname+x.search+x.hash;if(UPSTREAM_HOSTS.indexOf(x.hostname)>=0)return PREFIX+x.pathname+x.search+x.hash;if(x.origin===location.origin&&needsPrefix(x.pathname))return PREFIX+x.pathname+x.search+x.hash;if(MEDIA_HOST_RE.test(x.hostname)){return PREFIX+"/_media/"+x.hostname+x.pathname+x.search+x.hash}if(x.origin!==location.origin&&(/\\.m3u8(?:$|\\?)/i.test(x.pathname)||/\\.ts(?:$|\\?)/i.test(x.pathname)||/\\.mp4(?:$|\\?)/i.test(x.pathname))){return PREFIX+"/_media/"+x.hostname+x.pathname+x.search+x.hash}return u}catch(e){return u}}
try{var _open=window.open?window.open.bind(window):null;window.open=function(u,t,f){try{if(bad(u))return null}catch(e){}try{return _open?_open(u,t,f):null}catch(e2){return null}}}catch(e){}
try{document.addEventListener("click",function(ev){try{var a=ev.target&&ev.target.closest&&ev.target.closest("a[target=_blank],a[href]");if(!a)return;var href=a.getAttribute("href")||"";if(bad(href)||/pop|click|offer|redirect/i.test(href)){ev.preventDefault();ev.stopPropagation()}}catch(e){}},true)}catch(e){}
try{if(navigator.sendBeacon){var _sb=navigator.sendBeacon.bind(navigator);navigator.sendBeacon=function(u,d){try{if(bad(u))return!1}catch(e){}return _sb(u,d)}}catch(e){}
try{
  var Img=window.Image;
  window.Image=function(w,h){var im=new Img(w,h);try{var d=Object.getOwnPropertyDescriptor(HTMLImageElement.prototype,"src")||Object.getOwnPropertyDescriptor(Image.prototype,"src");if(d&&d.set){Object.defineProperty(im,"src",{configurable:!0,enumerable:!0,get:function(){return d.get.call(this)},set:function(v){if(bad(v))return;return d.set.call(this,fixUrl(v))}})}}catch(e){}return im};
  window.Image.prototype=Img.prototype;
}catch(e){}
var F=window.fetch;window.fetch=function(i,n){try{if(typeof i==="string"){if(bad(i))return Promise.reject(new Error("ad-blocked"));arguments[0]=fixUrl(i)}else if(i&&typeof i.href==="string"&&typeof i.pathname==="string"&&!i.headers){if(bad(i.href))return Promise.reject(new Error("ad-blocked"));var hu=fixUrl(i.href);if(hu!==i.href)arguments[0]=hu}else if(i&&typeof i.url==="string"){if(bad(i.url))return Promise.reject(new Error("ad-blocked"));var u=fixUrl(i.url);if(u!==i.url)arguments[0]=new Request(u,i)}}catch(e){}return F.apply(this,arguments)};
var X=XMLHttpRequest.prototype.open;XMLHttpRequest.prototype.open=function(m,u){try{if(bad(u)){this.__cfBlocked=1;arguments[1]="about:blank"}else{arguments[1]=fixUrl(u)}}catch(e){}return X.apply(this,arguments)};
var A=Element.prototype.appendChild;Element.prototype.appendChild=function(n){if(n&&((n.tagName==="SCRIPT"&&bad(n.src))||(n.tagName==="IFRAME"&&bad(n.src))||(n.tagName==="IMG"&&bad(n.src))))return n;return A.apply(this,arguments)};
var IB=Element.prototype.insertBefore;Element.prototype.insertBefore=function(n,ref){if(n&&((n.tagName==="SCRIPT"&&bad(n.src))||(n.tagName==="IFRAME"&&bad(n.src))))return n;return IB.apply(this,arguments)};
var sa=Element.prototype.setAttribute;Element.prototype.setAttribute=function(n,v){if((n==="src"||n==="href")&&typeof v==="string"&&bad(v)&&(this.tagName==="SCRIPT"||this.tagName==="IFRAME"||this.tagName==="A"||this.tagName==="IMG"))return;if((n==="src"||n==="href")&&typeof v==="string")v=fixUrl(v);return sa.call(this,n,v)};
try{new MutationObserver(function(muts){for(var i=0;i<muts.length;i++){var ns=muts[i].addedNodes;for(var j=0;j<ns.length;j++){var n=ns[j];if(!n||n.nodeType!==1)continue;if((n.tagName==="SCRIPT"||n.tagName==="IFRAME")&&bad(n.src||n.getAttribute&&n.getAttribute("src"))){try{n.remove()}catch(e){}}if(n.querySelectorAll){var kids=n.querySelectorAll("script[src],iframe[src]");for(var k=0;k<kids.length;k++){if(bad(kids[k].src))try{kids[k].remove()}catch(e){}}}}}}).observe(document.documentElement,{childList:!0,subtree:!0})}catch(e){}
try{
  var desc=Object.getOwnPropertyDescriptor(HTMLMediaElement.prototype,"src");
  if(desc&&desc.set){
    Object.defineProperty(HTMLMediaElement.prototype,"src",{
      configurable:!0,enumerable:!0,
      get:function(){return desc.get.call(this)},
      set:function(v){desc.set.call(this,fixUrl(v))}
    });
  }
}catch(e){}
/* Resume: ?startAt= */
(function(){
  var t=0;
  try{
    var q=new URLSearchParams(location.search||"");
    t=Number(q.get("startAt")||q.get("t")||q.get("continue")||0)||0;
  }catch(e){}
  if(!(t>0.5))return;
  var tries=0;
  var iv=setInterval(function(){
    tries++;
    var v=document.querySelector("video");
    if(!v){if(tries>160)clearInterval(iv);return}
    try{
      if(v.readyState>=1&&isFinite(v.duration)&&v.duration>t){
        v.currentTime=Math.min(t,Math.max(0,v.duration-0.5));
        clearInterval(iv);
      }else if(tries>160)clearInterval(iv);
    }catch(e){if(tries>160)clearInterval(iv)}
  },250);
})();
})();</script>`

  // Do not inject Chillflix Adcash into the player iframe — that looked like
  // "their" popunders. Keep the page clean; only strip VidFast ad hosts.
  return guard
}

function buildOverlayInject() {
  // Hide ALL VidFast chrome — Movy is the only UI. Video stays full-bleed.
  return `<style data-cf-fast-shell="1">
html.cf-framed,html.cf-framed body{background:#000!important;overflow:hidden!important;margin:0!important;padding:0!important}
/* Nuke partner chrome (VidFast control bar, menus, posters, loaders). */
html.cf-framed [class*="controls"],html.cf-framed [class*="Controls"],
html.cf-framed [class*="control-bar"],html.cf-framed [class*="ControlBar"],
html.cf-framed [class*="topbar"],html.cf-framed [class*="TopBar"],
html.cf-framed [class*="top-bar"],html.cf-framed [class*="bottom"],
html.cf-framed [class*="BottomBar"],html.cf-framed [class*="bottom-bar"],
html.cf-framed [class*="progress"],html.cf-framed [class*="Progress"],
html.cf-framed [class*="seek"],html.cf-framed [class*="Seek"],
html.cf-framed [class*="timeline"],html.cf-framed [class*="Timeline"],
html.cf-framed [class*="server"],html.cf-framed [class*="Server"],
html.cf-framed [class*="settings"],html.cf-framed [class*="Settings"],
html.cf-framed [class*="subtitle"],html.cf-framed [class*="Subtitle"],
html.cf-framed [class*="caption"],html.cf-framed [class*="Caption"],
html.cf-framed [class*="volume"],html.cf-framed [class*="Volume"],
html.cf-framed [class*="fullscreen"],html.cf-framed [class*="Fullscreen"],
html.cf-framed [class*="cast"],html.cf-framed [class*="pip"],html.cf-framed [class*="PiP"],
html.cf-framed [class*="title"],html.cf-framed [class*="Title"],
html.cf-framed [class*="poster"],html.cf-framed [class*="Poster"],
html.cf-framed [class*="loader"],html.cf-framed [class*="Loader"],
html.cf-framed [class*="spinner"],html.cf-framed [class*="Spinner"],
html.cf-framed [class*="menu"],html.cf-framed [class*="Menu"],
html.cf-framed [class*="toolbar"],html.cf-framed [class*="Toolbar"],
html.cf-framed [class*="overlay"]:not(video),
html.cf-framed button,html.cf-framed [role="button"],
html.cf-framed input,html.cf-framed select,
html.cf-framed nav,html.cf-framed header,html.cf-framed footer{
  display:none!important;visibility:hidden!important;opacity:0!important;
  pointer-events:none!important
}
html.cf-framed video{
  position:fixed!important;inset:0!important;width:100%!important;height:100%!important;
  object-fit:contain!important;z-index:2147483000!important;opacity:1!important;
  visibility:visible!important;display:block!important;pointer-events:none!important;
  background:#000!important;max-height:none!important
}
</style>
<script data-cf-fast-bridge="1">(function(){
try{if(window.top!==window.self)document.documentElement.classList.add("cf-framed")}catch(e){try{document.documentElement.classList.add("cf-framed")}catch(e2){}}
/* Unwrap /fast/_media/<host>/... → https://<host>/... so segments hit CDN on viewer IP. */
(function(){
  function unwrap(u){
    try{
      u=String(u||"");
      var m=u.match(/\\/(?:fast\\/)?_media\\/([^/]+)(\\/[^?]*)?(\\?.*)?$/i);
      if(m) return "https://"+m[1]+(m[2]||"/")+(m[3]||"");
      return u;
    }catch(e){return u}
  }
  try{
    var F=window.fetch;
    window.fetch=function(i,n){
      try{
        if(typeof i==="string") i=unwrap(i);
        else if(i&&typeof i.url==="string"){var u=unwrap(i.url);if(u!==i.url)i=new Request(u,i)}
      }catch(e){}
      return F.apply(this,arguments);
    };
  }catch(e){}
  try{
    var X=XMLHttpRequest.prototype.open;
    XMLHttpRequest.prototype.open=function(m,u){
      try{if(typeof u==="string") arguments[1]=unwrap(u)}catch(e){}
      return X.apply(this,arguments);
    };
  }catch(e){}
})();
function vid(){return document.querySelector("video")}
/* CSS-only chrome hide — never remove() React nodes (that crashed Next with
   "Application error: a client-side exception"). */
function hideEl(el){
  try{
    if(!el||el.__cfHide)return;
    el.__cfHide=1;
    el.style.setProperty("display","none","important");
    el.style.setProperty("visibility","hidden","important");
    el.style.setProperty("opacity","0","important");
    el.style.setProperty("pointer-events","none","important");
  }catch(e){}
}
function wipeChrome(){
  try{
    var v=vid();
    if(!v)return; /* wait for player — wiping during hydration crashes Next */
    var kill=/control|progress|seek|timeline|server|setting|subtitle|caption|volume|fullscreen|cast|pip|poster|loader|spinner|menu|toolbar|topbar|bottom|title|overlay|button|player-ui|vjs-|slider|thumb|scrubber|icon/i;
    var nodes=document.querySelectorAll("button,[role=button],input,select,nav,header,footer");
    for(var i=0;i<nodes.length;i++){
      var el=nodes[i];
      if(el.closest&&el.closest("video"))continue;
      hideEl(el);
    }
    var all=document.querySelectorAll("div,section,aside,span,a,label,ul,li,h1,h2,h3");
    for(var j=0;j<all.length&&j<2000;j++){
      var n=all[j];
      if(!n||n.tagName==="VIDEO")continue;
      if(v&&n.contains&&n.contains(v))continue;
      if(n.querySelector&&n.querySelector("video"))continue;
      var cls=(n.className&&String(n.className))||"";
      var id=n.id||"";
      var txt=((n.textContent||"")+"").replace(/\\s+/g," ").trim();
      var looksSkip=/^[+\\-−]?\\s*10$/.test(txt)||/skip|forward|backward|rewind|pause|play/i.test(cls+" "+id+" "+txt);
      if(kill.test(cls)||kill.test(id)||looksSkip||(txt.length>0&&txt.length<24&&/\\d/.test(txt))){
        hideEl(n);
      }
    }
  }catch(e){}
}
function unveil(){
  try{
    var v=vid();
    if(!v)return;
    wipeChrome();
    try{v.removeAttribute("crossorigin")}catch(e){}
    v.style.setProperty("opacity","1","important");
    v.style.setProperty("visibility","visible","important");
    v.style.setProperty("z-index","2147483000","important");
    v.style.setProperty("pointer-events","none","important");
    v.style.setProperty("display","block","important");
    try{if(v.paused)v.play().catch(function(){})}catch(e){}
  }catch(e){}
}
/* Defer wipe until video exists so Next can hydrate first. */
(function(){
  var n=0;
  var t=setInterval(function(){
    n++;
    if(vid()){unveil();clearInterval(t);setInterval(unveil,800)}
    else if(n>90){clearInterval(t);setInterval(unveil,800)}
  },200);
})();
try{
  new MutationObserver(function(){if(vid())wipeChrome()}).observe(document.documentElement,{childList:!0,subtree:!0});
}catch(e){}
/* Normalize VidFast PLAYER_EVENT → Chillflix cfplay timeupdate shape */
function mapEvent(raw){
  try{
    if(!raw||raw.type!=="PLAYER_EVENT"||!raw.data)return null;
    var d=raw.data;
    var paused = typeof d.paused==="boolean" ? d.paused : (typeof d.playing==="boolean" ? !d.playing : true);
    var currentTime=Number(d.currentTime!=null?d.currentTime:d.player_progress)||0;
    var duration=Number(d.duration!=null?d.duration:d.player_duration)||0;
    var ready=!!d.ready || currentTime>0.15 || (!paused && duration>1);
    return {
      type:"PLAYER_EVENT",
      data:{
        event:"timeupdate",
        currentTime:currentTime,
        duration:duration,
        paused:paused,
        ready:ready,
        sources:Array.isArray(d.sources)?d.sources:[],
        providers:Array.isArray(d.providers)?d.providers:[]
      }
    };
  }catch(e){return null}
}
var _pm=window.parent&&window.parent!==window?window.parent.postMessage.bind(window.parent):null;
if(_pm){
  window.parent.postMessage=function(data, origin, transfer){
    try{
      var mapped=mapEvent(data);
      if(mapped) return _pm(mapped, origin, transfer);
    }catch(e){}
    return _pm(data, origin, transfer);
  };
}
function serverNames(){
  var known=["alfa","bravo","charlie","delta","echo","fox","golf","hotel","india","juliet"];
  var found=[];
  try{
    var nodes=document.querySelectorAll("button,[role=button],li,div,span,a");
    for(var i=0;i<nodes.length&&found.length<12;i++){
      var t=String(nodes[i].textContent||"").trim().toLowerCase();
      if(!t||t.length>18)continue;
      if(/^(alfa|bravo|charlie|delta|echo|fox|golf|hotel|india|juliet|kilo|lima|mike|server\\s*\\d+)$/.test(t)){
        t=t.replace(/^server\\s*/,"")||t;
        if(found.indexOf(t)<0)found.push(t);
      }
    }
  }catch(e){}
  if(!found.length)found=known.slice();
  return found;
}
function listSources(){
  var active="alfa";
  try{active=String(new URLSearchParams(location.search).get("server")||"alfa").toLowerCase()}catch(e){}
  return serverNames().map(function(name,i){
    return {index:i,label:name.charAt(0).toUpperCase()+name.slice(1),provider:name,active:name===active};
  });
}
function switchServer(name){
  try{
    name=String(name||"").toLowerCase().trim();
    if(!name)return;
    var u=new URL(location.href);
    if(String(u.searchParams.get("server")||"").toLowerCase()===name)return;
    u.searchParams.set("server",name);
    location.replace(u.toString());
  }catch(e){}
}
window.__cfWantHeight=0;
try{
  var _cfq=Number(new URLSearchParams(location.search).get("cfq")||0);
  if(_cfq>0)window.__cfWantHeight=_cfq;
}catch(_e){}
window.__cfSetQualityHeight=function(h){
  try{
    h=Number(h)||0;
    window.__cfWantHeight=h;
    var v=vid();
    var client=null;
    if(v){
      client=v.hls||v._hls||v.__hls||null;
    }
    if(!client){
      try{
        for(var k in window){
          if(!Object.prototype.hasOwnProperty.call(window,k))continue;
          if(k.length>48)continue;
          var o=window[k];
          if(!o||typeof o!=="object")continue;
          if(o.levels&&(typeof o.currentLevel==="number"||"currentLevel" in o)){client=o;break}
          if(o.current&&o.current.levels&&("currentLevel" in o.current)){client=o.current;break}
        }
      }catch(e){}
    }
    if(!client||!client.levels)return!1;
    if(h<=0){
      try{client.currentLevel=-1}catch(e){}
      return!0;
    }
    var entries=[];
    try{
      if(typeof client.levels.entries==="function") entries=Array.from(client.levels.entries());
      else if(Array.isArray(client.levels)) entries=client.levels.map(function(x,i){return [i,x]});
      else entries=Object.keys(client.levels).map(function(k){return [k,client.levels[k]]});
    }catch(e){return!1}
    var best=-1,bd=1e9;
    for(var i=0;i<entries.length;i++){
      var idx=Number(entries[i][0]);
      var meta=entries[i][1]||{};
      var hh=Number(meta.height||meta.h||0);
      if(!hh&&meta[1])hh=Number(meta[1].height||0);
      if(!hh)continue;
      var d=Math.abs(hh-h);
      if(d<bd){bd=d;best=idx}
    }
    if(best<0)return!1;
    try{client.currentLevel=best}catch(e){return!1}
    return!0;
  }catch(e){return!1}
};
function postState(){
  try{
    if(window.top===window.self)return;
    var v=vid();
    var flowing=!!(v&&!v.paused&&(Number(v.currentTime)>0.2||Number(v.readyState)>=3));
    var srcs=listSources();
    parent.postMessage({
      type:"PLAYER_EVENT",
      data:{
        event:"timeupdate",
        currentTime:v?Number(v.currentTime)||0:0,
        duration:v?Number(v.duration)||0:0,
        paused:v?!!v.paused:true,
        sources:srcs,
        providers:srcs.map(function(s){return s.provider}),
        ready:flowing || !!(v&&v.readyState>=2&&Number(v.duration)>1)
      }
    },"*");
  }catch(e){}
}
window.addEventListener("message",function(ev){
  try{
    var d=ev&&ev.data; if(!d)return;
    /* cfplay from Chillflix Movy */
    if(d.type==="cfplay"){
      var v=vid();
      if(d.action==="playPause"&&v){if(v.paused)v.play().catch(function(){});else v.pause()}
      else if(d.action==="play"&&v){v.play().catch(function(){})}
      else if(d.action==="pause"&&v){v.pause()}
      else if(d.action==="seek"&&v&&typeof d.time==="number"){try{v.currentTime=d.time}catch(e){}try{v.play()}catch(e2){}}
      else if(d.action==="getState")postState();
      else if(d.action==="pickSource"){
        var srcs=listSources();
        var idx=Number(d.index);
        if(Number.isFinite(idx)&&srcs[idx])switchServer(srcs[idx].provider);
      }
      else if(d.action==="switchProvider"&&d.provider)switchServer(d.provider);
      else if(d.action==="setQuality"){try{window.__cfSetQualityHeight(Number(d.height)||0)}catch(e){}}
      return;
    }
    /* Native VidFast command envelope (mostly stubbed upstream; we honor it same-origin) */
    if(d.command){
      var v2=vid(); if(!v2)return;
      if(d.command==="play")v2.play().catch(function(){});
      else if(d.command==="pause")v2.pause();
      else if(d.command==="seek"){
        var t=Number(d.time!=null?d.time:d.seekTo!=null?d.seekTo:d.currentTime);
        if(Number.isFinite(t)){try{v2.currentTime=t}catch(e){}}
      }
      else if(d.command==="getStatus")postState();
      else if(d.command==="setQuality"||d.command==="quality"){
        try{window.__cfSetQualityHeight(Number(d.height)||0)}catch(e){}
      }
    }
  }catch(e){}
});
setInterval(postState,500);
var n=0,t=setInterval(function(){n++;postState();if(n>120)clearInterval(t)},250);
})();</script>`
}

function rewriteHtml(html) {
  let s = html
  s = s.replace(/<script\b[^>]*\bsrc=["']([^"']+)["'][^>]*>\s*<\/script>/gi, (full, src) => {
    if (ALLOW_SCRIPT_RE.test(src) || src.startsWith("/") || src.startsWith(PREFIX)) return full
    if (AD_HOST_RE.test(src)) return "<!-- cf-stripped-ad-script -->"
    if (/^https?:\/\//i.test(src) && !/vidfast\./i.test(src)) {
      return "<!-- cf-stripped-third-party-script -->"
    }
    return full
  })
  // Strip ad iframes / beacons from the initial document
  s = s.replace(/<iframe\b[^>]*\bsrc=["']([^"']+)["'][^>]*>\s*<\/iframe>/gi, (full, src) => {
    if (AD_HOST_RE.test(src) || (/^https?:\/\//i.test(src) && !/vidfast\./i.test(src) && !src.includes("/fast/"))) {
      return "<!-- cf-stripped-ad-iframe -->"
    }
    return full
  })
  s = s.replace(/<img\b[^>]*\bsrc=["']([^"']+)["'][^>]*>/gi, (full, src) => {
    if (AD_HOST_RE.test(src)) return "<!-- cf-stripped-ad-pixel -->"
    return full
  })
  // Relative assets → /fast/
  s = s.replace(/(src|href)=(["'])\/(?!cdn\/)/g, `$1=$2${PREFIX}/`)
  s = s.replace(/https:\/\/(?:www\.)?vidfast\.(?:vc|pro|io|ac)\//gi, `${PREFIX}/`)
  s = s.replace(/\s+crossorigin=(["'])anonymous\1/gi, "")
  s = s.replace(/\s+crossorigin="anonymous"/gi, "")
  s = s.replace(/\s+crossorigin='anonymous'/gi, "")
  s = s.replace(/\s+crossorigin(?=[\s>])/gi, "")
  // Title only — never rewrite VidFast/vidfast.* inside markup/scripts; that
  // mangled Next.js payloads and crashed the /fast iframe ("Application error").
  s = s.replace(/<title>[^<]*<\/title>/i, "<title>Chillflix</title>")

  const inject = buildHeadInject()
  if (s.includes("<head>")) s = s.replace("<head>", `<head>${inject}`)
  else if (s.includes("<head ")) s = s.replace(/<head\b/, (m) => `${m}>${inject}<X-cf-head`)
  else s = inject + s

  const overlay = buildOverlayInject()
  if (s.includes("</body>")) s = s.replace("</body>", `${overlay}</body>`)
  else s += overlay
  return s
}

function rewriteJs(js) {
  let s = js
  // Only strip origin when a path follows — bare "https://vidfast.vc" string
  // compares must stay intact or the player throws client-side.
  s = s.replace(/https:\/\/(?:www\.)?vidfast\.(?:vc|pro|io|ac)(?=\/)/gi, "")
  // Keep root-relative Next/API/asset fetches on the proxy (APA91 key + protection too)
  s = s.replace(/(["'`])\/(_next\/)/g, `$1${PREFIX}/$2`)
  s = s.replace(/(["'`])\/(APA91)/g, `$1${PREFIX}/$2`)
  s = s.replace(/(["'`])\/(_protection\/)/g, `$1${PREFIX}/$2`)
  s = s.replace(/(["'`])\/(_media\/)/g, `$1${PREFIX}/$2`)
  return s
}

function isKeyPath(pathname) {
  return (
    /\/APA91/i.test(pathname) ||
    /\/vm-key/i.test(pathname) ||
    /\/_protection\//i.test(pathname)
  )
}

async function ensureChromium(warmPath = "/movie/550") {
  if (!chromiumMod) throw new Error("playwright-core unavailable")
  if (browser && context && apiPage && !apiPage.isClosed()) return
  if (bootPromise) return bootPromise
  bootPromise = (async () => {
    if (!browser) {
      browser = await chromiumMod.chromium.launch({
        executablePath: CHROME,
        headless: true,
        args: [
          `--proxy-server=${SOCKS.replace("socks5h://", "socks5://")}`,
          "--no-sandbox",
          "--disable-dev-shm-usage",
          "--disable-gpu",
          "--disable-extensions",
        ],
      })
    }
    if (!context) {
      context = await browser.newContext({
        userAgent:
          "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36",
        viewport: { width: 1280, height: 720 },
      })
    }
    if (!apiPage || apiPage.isClosed()) {
      apiPage = await context.newPage()
      const warm = /^\/(movie|tv)\//.test(warmPath) ? warmPath : "/movie/550"
      await apiPage
        .goto(`${UPSTREAM}${warm}`, { waitUntil: "domcontentloaded", timeout: 60000 })
        .catch(() => {})
      await apiPage.waitForTimeout(1500).catch(() => {})
    }
  })().finally(() => {
    bootPromise = null
  })
  return bootPromise
}

async function syncClientCookiesToChromium(cookieHeaderValue) {
  if (!context || !cookieHeaderValue) return
  const cookies = []
  for (const part of String(cookieHeaderValue).split(";")) {
    const eq = part.indexOf("=")
    if (eq <= 0) continue
    const name = part.slice(0, eq).trim()
    const value = part.slice(eq + 1).trim()
    if (!name || !/^(GL_|cf_|__cf)/i.test(name)) continue
    cookies.push({
      name,
      value,
      domain: "vidfast.vc",
      path: "/",
      secure: true,
      httpOnly: false,
    })
  }
  if (cookies.length) {
    try {
      await context.addCookies(cookies)
    } catch {
      /* ignore */
    }
  }
}

/** CDN hosts (goldenkite etc.) 403 without WARP+VidFast Referer — keep under /fast/_media. */
function toFastMediaUrl(raw) {
  try {
    const u = new URL(String(raw || ""))
    if (!u.hostname) return String(raw || "")
    return `${PREFIX}/_media/${u.hostname}${u.pathname}${u.search}`
  } catch {
    return String(raw || "")
  }
}

function buildCleanPlayerHtml(m3u8Url) {
  const src = JSON.stringify(toFastMediaUrl(m3u8Url))
  return `<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8"/>
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"/>
<title>Playback</title>
<style>
html,body{margin:0;height:100%;background:#000;overflow:hidden}
video{width:100%;height:100%;object-fit:contain;background:#000}
</style>
</head>
<body>
<video id="v" playsinline webkit-playsinline autoplay></video>
<script src="/cdn/hls.min.js"></script>
<script>
(function(){
  var src=${src};
  var v=document.getElementById("v");
  function play(){
    try{
      if(window.Hls&&Hls.isSupported()){
        var h=new Hls({enableWorker:true,maxBufferLength:30});
        h.loadSource(src);h.attachMedia(v);
        h.on(Hls.Events.MANIFEST_PARSED,function(){v.play().catch(function(){})});
        window.__cfHls=h;
      }else if(v.canPlayType("application/vnd.apple.mpegurl")){
        v.src=src;v.play().catch(function(){});
      }
    }catch(e){}
  }
  play();
  window.addEventListener("message",function(ev){
    try{
      var d=ev.data||{};
      if(d&&d.type==="cfplay"&&d.action==="getState"){
        parent.postMessage({type:"cfplay",action:"state",playing:!v.paused,currentTime:v.currentTime||0,duration:v.duration||0},"*");
      }
      if(d&&(d.command==="play"||d.action==="play"))v.play().catch(function(){});
      if(d&&(d.command==="pause"||d.action==="pause"))v.pause();
      if(d&&(d.command==="seek"||d.action==="seek")&&typeof d.time==="number"){v.currentTime=d.time}
      if(d&&d.action==="setQuality"&&window.__cfHls&&typeof d.level==="number"){
        try{window.__cfHls.currentLevel=d.level}catch(e){}
      }
    }catch(e){}
  });
  setTimeout(function(){
    try{parent.postMessage({type:"cfplay",action:"ready"},"*")}catch(e){}
  },400);
})();
</script>
</body>
</html>`
}

async function chromiumUnlock(embedPath) {
  const key = String(embedPath || "")
  const hit = unlockCache.get(key)
  if (hit && hit.expires > Date.now() && hit.m3u8) return hit.m3u8

  const run = async () => {
    await ensureChromium(embedPath)
    // Fresh page per unlock so title matches and CF session is page-local.
    const page = await context.newPage()
    let m3u8 = ""
    const onResp = async (res) => {
      try {
        const u = res.url()
        if (res.status() >= 400) return
        if (!/\.m3u8(?:$|\?)/i.test(u)) return
        // Prefer master playlist over quality variants.
        if (/master\.m3u8/i.test(u)) m3u8 = u
        else if (!m3u8 && /\/vd\//i.test(u)) m3u8 = u
        else if (!m3u8) m3u8 = u
      } catch {
        /* ignore */
      }
    }
    page.on("response", onResp)
    try {
      const warmQs = embedPath.includes("?") ? "" : "?autoPlay=true"
      await page.goto(`${UPSTREAM}${embedPath}${warmQs}`, {
        waitUntil: "domcontentloaded",
        timeout: 60000,
      })
      const deadline = Date.now() + 20000
      while (!m3u8 && Date.now() < deadline) {
        await page.waitForTimeout(400).catch(() => {})
        if (!m3u8) {
          const fromVid = await page
            .evaluate(() => {
              const v = document.querySelector("video")
              const s = (v && (v.currentSrc || v.src)) || ""
              return s
            })
            .catch(() => "")
          // blob: not useful; keep waiting for network m3u8
          void fromVid
        }
      }
    } finally {
      page.off("response", onResp)
      await page.close().catch(() => {})
    }
    if (m3u8) {
      unlockCache.set(key, { m3u8, expires: Date.now() + UNLOCK_TTL_MS })
      console.log(`[fast-proxy] unlock ok ${embedPath} -> ${m3u8.slice(0, 96)}`)
    } else {
      console.warn(`[fast-proxy] unlock miss ${embedPath}`)
    }
    return m3u8
  }

  const queued = chromiumChain.then(run, run)
  chromiumChain = queued.then(
    () => undefined,
    () => undefined,
  )
  return queued
}

async function chromiumFetch(reqPath, method, headers, body, warmPath) {
  const run = async () => {
    await ensureChromium(warmPath || "/movie/550")
    await syncClientCookiesToChromium(headers.cookie || headers.Cookie || "")
    const url = UPSTREAM + reqPath
    const fetchArgs = {
      url,
      method,
      headers: {
        accept: headers.accept || "*/*",
        ...(headers["content-type"] ? { "content-type": headers["content-type"] } : {}),
      },
      bodyB64: body && body.length ? body.toString("base64") : null,
    }
    const result = await apiPage.evaluate(async ({ url, method, headers, bodyB64 }) => {
      const init = {
        method,
        credentials: "include",
        headers: headers || {},
      }
      if (bodyB64) {
        const bin = atob(bodyB64)
        const bytes = new Uint8Array(bin.length)
        for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i)
        init.body = bytes
      }
      const r = await fetch(url, init)
      const buf = new Uint8Array(await r.arrayBuffer())
      let b64 = ""
      const chunk = 0x8000
      for (let i = 0; i < buf.length; i += chunk) {
        b64 += String.fromCharCode.apply(null, buf.subarray(i, i + chunk))
      }
      return {
        status: r.status,
        contentType: r.headers.get("content-type") || "application/octet-stream",
        bodyB64: btoa(b64),
      }
    }, fetchArgs)
    if (result.status === 401 || result.status === 409 || result.status === 429) {
      console.warn(
        `[fast-proxy] chromium ${result.status} ${method} ${reqPath.split("?")[0]}`,
      )
    }
    return {
      status: result.status,
      headers: { "content-type": result.contentType },
      body: Buffer.from(result.bodyB64, "base64"),
    }
  }

  const runGuarded = () =>
    Promise.race([
      run(),
      new Promise((resolve) => {
        setTimeout(() => {
          try {
            if (apiPage && !apiPage.isClosed()) apiPage.close().catch(() => {})
          } catch {
            /* ignore */
          }
          apiPage = null
          resolve({
            status: 504,
            headers: { "content-type": "text/plain" },
            body: Buffer.from("chromium_timeout"),
          })
        }, CHROMIUM_FETCH_TIMEOUT_MS)
      }),
    ])

  const queued = chromiumChain.then(runGuarded, runGuarded)
  chromiumChain = queued.then(
    () => undefined,
    () => undefined,
  )
  return queued
}

function upstreamRequest(reqPath, method, headers, body, timeoutMs = 30_000, absoluteUrl = null) {
  const endpoint = absoluteUrl ? new URL(absoluteUrl) : new URL(reqPath, `${UPSTREAM}/`)
  const isDoc =
    !absoluteUrl &&
    (/^\/movie\//.test(endpoint.pathname) || /^\/tv\//.test(endpoint.pathname))
  const isMedia = !!absoluteUrl || /\.(?:m3u8|ts|m4s|mp4|vtt|srt)(?:$|\?)/i.test(endpoint.pathname)
  const isKey = isKeyPath(endpoint.pathname)
  // Browser sets GL_UI4 via document.cookie on the /fast origin; forward it upstream.
  const jar = mergedCookieHeader(headers.cookie || headers.Cookie || "")
  return new Promise((resolve) => {
    const req = httpsRequest(
      endpoint,
      {
        method,
        agent,
        headers: {
          "User-Agent":
            "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36",
          Accept: isDoc
            ? "text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8"
            : headers.accept || "*/*",
          "Accept-Language": "en-US,en;q=0.9",
          // Avoid gzip mismatch / CF bot heuristics on empty Accept-Encoding
          "Accept-Encoding": "identity",
          Referer: isDoc
            ? `${UPSTREAM}/`
            : isKey
              ? `${UPSTREAM}${endpoint.pathname.includes("/tv/") ? "/tv/" : "/movie/"}`
              : `${UPSTREAM}/movie/`,
          Origin: UPSTREAM,
          "sec-ch-ua":
            '"Google Chrome";v="131", "Chromium";v="131", "Not_A Brand";v="24"',
          "sec-ch-ua-mobile": "?0",
          "sec-ch-ua-platform": '"Windows"',
          "sec-fetch-dest": isDoc ? "document" : "empty",
          "sec-fetch-mode": isDoc ? "navigate" : "cors",
          "sec-fetch-site": isDoc ? "none" : "same-origin",
          ...(isDoc ? { "Upgrade-Insecure-Requests": "1" } : {}),
          ...(jar ? { Cookie: jar } : {}),
          ...(headers["content-type"] ? { "Content-Type": headers["content-type"] } : {}),
          ...(headers.range ? { Range: headers.range } : {}),
          ...(headers["if-range"] ? { "If-Range": headers["if-range"] } : {}),
          ...(headers["rsc"] ? { RSC: headers["rsc"] } : {}),
          ...(headers["next-router-state-tree"]
            ? { "Next-Router-State-Tree": headers["next-router-state-tree"] }
            : {}),
          ...(headers["next-url"] ? { "Next-Url": headers["next-url"] } : {}),
        },
        timeout: timeoutMs,
      },
      (res) => {
        rememberCookies(res.headers["set-cookie"])
        const chunks = []
        res.on("data", (c) => chunks.push(c))
        res.on("end", () => {
          const status = res.statusCode || 502
          if (status === 401 || status === 409 || status === 429) {
            console.warn(
              `[fast-proxy] upstream ${status} ${method} ${endpoint.pathname}${endpoint.search || ""} jar=${upstreamCookies.size} names=${[...upstreamCookies.keys()].join(",")}`,
            )
          }
          resolve({
            status,
            headers: res.headers,
            body: Buffer.concat(chunks),
          })
        })
      },
    )
    req.on("timeout", () => {
      req.destroy()
      resolve({
        status: 504,
        headers: { "content-type": "text/plain" },
        body: Buffer.from("upstream_timeout"),
      })
    })
    req.on("error", (err) => {
      resolve({
        status: 502,
        headers: { "content-type": "text/plain" },
        body: Buffer.from(String(err && err.message ? err.message : err)),
      })
    })
    if (body && body.length) req.write(body)
    req.end()
  })
}

const server = http.createServer(async (req, res) => {
  try {
    let rawUrl = req.url || "/"
    const qIndex = rawUrl.indexOf("?")
    const qs = qIndex >= 0 ? rawUrl.slice(qIndex) : ""
    let pathOnly = qIndex >= 0 ? rawUrl.slice(0, qIndex) : rawUrl
    pathOnly = stripIncomingPrefix(pathOnly)
    if (!pathOnly.startsWith("/")) pathOnly = "/" + pathOnly

    // /_media/<host>/<path> — stream CDN via SOCKS with VidFast Referer
    let absoluteMedia = null
    const mediaMatch = pathOnly.match(/^\/_media\/([^/]+)(\/.*)?$/)
    if (mediaMatch) {
      const host = mediaMatch[1]
      let rest = mediaMatch[2] || "/"
      // Unwrap accidental nested /fast/_media/<host>/... (client double-wrap)
      const nested = rest.match(
        new RegExp(`^(?:${PREFIX})?/_media/${host.replace(/\./g, "\\.")}(/.*)$`, "i"),
      )
      if (nested) rest = nested[1]
      absoluteMedia = `https://${host}${rest}${qs}`
      pathOnly = rest
    }
    let path = absoluteMedia ? absoluteMedia : pathOnly + qs
    if (!absoluteMedia) path = stripEmbedQuery(pathOnly + qs)

    const method = req.method || "GET"
    const chunks = []
    if (method !== "GET" && method !== "HEAD") {
      for await (const c of req) chunks.push(c)
    }
    const body = chunks.length ? Buffer.concat(chunks) : undefined

    const cacheKey = `${method}:${path}`
    const isMovieTv =
      !absoluteMedia &&
      (/^\/movie\/[^/]+\/?$/.test(pathOnly) ||
        /^\/tv\/[^/]+\/[^/]+\/[^/]+\/?$/.test(pathOnly))
    if (isMovieTv) lastWarmPath = pathOnly.replace(/\/$/, "") || pathOnly
    const wantsChromiumKey = !absoluteMedia && chromiumMod && isKeyPath(pathOnly)
    const canCache =
      method === "GET" &&
      !absoluteMedia &&
      (isMovieTv || pathOnly.startsWith("/_next/static/"))
    let up = canCache ? cacheGet(cacheKey) : null
    // Never reuse disk-cached partner HTML when Chromium unlock is available —
    // stale VidFast pages skip the clean player and bring ads/keys back.
    if (!up && canCache && isMovieTv && !chromiumMod) {
      up = diskCacheGet(cacheKey)
      if (up) cachePut(cacheKey, up, EMBED_CACHE_TTL_MS)
    }
    if (up && isMovieTv && chromiumMod && method === "GET") {
      const raw = up.body || Buffer.alloc(0)
      if (!raw.includes(Buffer.from("__cfHls")) && !raw.includes(Buffer.from("/cdn/hls.min.js"))) {
        up = null // force unlock path
      }
    }
    // Beat detection: Chromium unlocks HLS on WARP, we serve a clean player
    // (no VidFast JS → no ads, no APA91 session bind).
    if (!up && isMovieTv && method === "GET" && chromiumMod) {
      try {
        const m3u8 = await chromiumUnlock(pathOnly)
        if (m3u8) {
          const html = buildCleanPlayerHtml(m3u8)
          up = {
            status: 200,
            headers: { "content-type": "text/html; charset=utf-8" },
            body: Buffer.from(html, "utf8"),
          }
          cachePut(cacheKey, up, Math.min(EMBED_CACHE_TTL_MS, UNLOCK_TTL_MS))
        } else {
          // Unlock miss — send viewer to direct partner (their IP) so play isn't blank.
          up = {
            status: 302,
            headers: {
              location: `https://www.vidfast.pro${pathOnly}${qs || ""}`,
              "cache-control": "no-store",
            },
            body: Buffer.alloc(0),
          }
        }
      } catch (err) {
        console.warn(
          `[fast-proxy] unlock error ${pathOnly}: ${err instanceof Error ? err.message : err}`,
        )
      }
    }
    if (!up) {
      if (wantsChromiumKey) {
        // Real Chrome TLS + WARP — used by leftover VidFast client key calls.
        up = await chromiumFetch(path, method, req.headers, body, lastWarmPath)
        if (up.status >= 400) {
          try {
            if (apiPage && !apiPage.isClosed()) await apiPage.close().catch(() => {})
          } catch {
            /* ignore */
          }
          apiPage = null
          up = await chromiumFetch(path, method, req.headers, body, lastWarmPath)
        }
      } else {
        up = await upstreamRequest(
          absoluteMedia ? absoluteMedia : path,
          method,
          req.headers,
          body,
          absoluteMedia ? 45_000 : 30_000,
          absoluteMedia,
        )
      }
      if (canCache && up.status < 400) {
        cachePut(
          cacheKey,
          up,
          isMovieTv ? EMBED_CACHE_TTL_MS : 60 * 60 * 1000,
        )
      }
    }

    const ct = String(up.headers["content-type"] || "")
    const outHeaders = {
      "cache-control": "no-store",
      "access-control-allow-origin": "*",
    }
    for (const h of [
      "content-type",
      "location",
      "accept-ranges",
      "content-range",
      "content-length",
    ]) {
      if (up.headers[h]) outHeaders[h] = up.headers[h]
    }
    // Let the browser keep VidFast session cookies on chillflix (/fast) origin.
    const clientCookies = rewriteSetCookieForClient(up.headers["set-cookie"])
    if (clientCookies.length) outHeaders["set-cookie"] = clientCookies

    // Rewrite absolute Location back under /fast when upstream redirects to itself
    if (outHeaders.location) {
      try {
        const loc = String(outHeaders.location)
        if (/vidfast\.(vc|pro|io|ac)/i.test(loc)) {
          const u = new URL(loc, UPSTREAM)
          outHeaders.location = PREFIX + u.pathname + u.search + u.hash
        } else if (loc.startsWith("/") && !loc.startsWith(PREFIX)) {
          outHeaders.location = PREFIX + loc
        }
      } catch {
        /* keep */
      }
    }

    let out = up.body
    const head = out.slice(0, 64).toString("utf8")
    const isCleanPlayer =
      out.includes(Buffer.from("/cdn/hls.min.js")) ||
      out.includes(Buffer.from("__cfHls"))
    if (
      !isCleanPlayer &&
      (ct.includes("text/html") ||
        (isMovieTv && (head.includes("<!DOCTYPE") || head.includes("<html"))))
    ) {
      out = Buffer.from(rewriteHtml(out.toString("utf8")), "utf8")
      outHeaders["content-type"] = "text/html; charset=utf-8"
      delete outHeaders["content-length"]
    } else if (isCleanPlayer) {
      outHeaders["content-type"] = "text/html; charset=utf-8"
      delete outHeaders["content-length"]
    } else if (ct.includes("javascript") || pathOnly.endsWith(".js")) {
      out = Buffer.from(rewriteJs(out.toString("utf8")), "utf8")
      outHeaders["content-type"] = "application/javascript; charset=utf-8"
      delete outHeaders["content-length"]
    } else if (
      absoluteMedia &&
      (ct.includes("mpegurl") ||
        ct.includes("m3u8") ||
        pathOnly.includes(".m3u8") ||
        head.trimStart().startsWith("#EXTM3U"))
    ) {
      // Rewrite playlist URIs onto /fast/_media/<host>/...
      try {
        const host = mediaMatch ? mediaMatch[1] : ""
        let text = out.toString("utf8")
        const toMedia = (raw, basePath) => {
          const t = String(raw || "").trim()
          if (!t) return t
          if (t.includes("/_media/") || t.startsWith(PREFIX + "/")) return t
          try {
            let u
            if (t.startsWith("http://") || t.startsWith("https://")) u = new URL(t)
            else if (t.startsWith("//")) u = new URL("https:" + t)
            else u = new URL(t, `https://${host}${basePath}`)
            // Strip accidental /fast/_media/<host> prefix if present in pathname
            let p = u.pathname
            const dup = p.match(new RegExp(`^(?:${PREFIX})?/_media/[^/]+(/.*)$`))
            if (dup) p = dup[1]
            // Stay on /fast/_media — goldenkite etc. 403 without SOCKS+VidFast Referer.
            return `${PREFIX}/_media/${u.hostname}${p}${u.search}`
          } catch {
            return t
          }
        }
        const basePath = pathOnly.replace(/[^/]+$/, "") || "/"
        text = text.replace(/^(?!#)([^\r\n]+)/gm, (line) => {
          const t = line.trim()
          if (!t) return line
          return toMedia(t, basePath)
        })
        text = text.replace(/URI="([^"]+)"/g, (_, uri) => `URI="${toMedia(uri, "/")}"`)
        out = Buffer.from(text, "utf8")
        outHeaders["content-type"] = "application/vnd.apple.mpegurl"
        delete outHeaders["content-length"]
      } catch {
        /* keep body */
      }
    }

    outHeaders["content-length"] = String(out.length)
    // Allow framing from Chillflix
    res.writeHead(up.status, outHeaders)
    res.end(out)
  } catch (err) {
    const msg = err instanceof Error ? err.message : String(err)
    res.writeHead(502, {
      "content-type": "text/plain; charset=utf-8",
      "cache-control": "no-store",
    })
    res.end("fast-proxy error: " + msg)
  }
})

server.listen(PORT, BIND, () => {
  const ads = resolveAdcashConfig()
  console.log(
    `[fast-proxy] ${BIND}:${PORT} prefix=${PREFIX} socks=${SOCKS} chromium=${!!chromiumMod} adcash=${ads.enabled ? ads.lib : "off"} upstream=${UPSTREAM}`,
  )
})
