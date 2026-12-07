#!/usr/bin/env node
/**
 * Same-origin Vidrift embed proxy (WARP SOCKS + Chromium for /api).
 * Strips partner ads, injects Chillflix Adcash, masks brand as chillflix.pw.
 * Public path: /play/  (legacy alias: /vidrift-proxy/)
 * nginx: /play/ -> http://127.0.0.1:3041/
 */
import http from "node:http"
import { request as httpsRequest } from "node:https"
import { URL } from "node:url"
import { createRequire } from "node:module"
import { execFileSync } from "node:child_process"
import fs from "node:fs"
import path from "node:path"
import { SocksProxyAgent } from "socks-proxy-agent"

const require = createRequire(import.meta.url)
const PORT = Number(process.env.VIDRIFT_PROXY_PORT || 3041)
const BIND = process.env.VIDRIFT_PROXY_BIND || "127.0.0.1"
const UPSTREAM = "https://embed.vidrift.net"
const SOCKS = process.env.VIDRIFT_SOCKS || "socks5h://127.0.0.1:40000"
/** Browser-facing prefix — keep chillflix.pw in inspect, not "vidrift". */
const PREFIX = process.env.VIDRIFT_PUBLIC_PREFIX || "/play"
const LEGACY_PREFIXES = ["/vidrift-proxy", "/play"]
const CHROME =
  process.env.CHROMIUM_PATH ||
  process.env.PUPPETEER_EXECUTABLE_PATH ||
  "/usr/bin/chromium-browser"
const CDN_ROOT = process.env.CHILLFLIX_CDN_ROOT || "/var/www/chillflix.pw/public/cdn"
const ADCASH_MARKER =
  process.env.ADCASH_LIB_MARKER || "/var/www/chillflix.pw/storage/adcash-lib-src.txt"
const agent = new SocksProxyAgent(SOCKS)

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
/** @type {Promise<void> | null} */
let bootPromise = null
/** Serialize Chromium navigations — parallel gotos trip upstream 429. */
let chromiumChain = Promise.resolve()
/** @type {Map<string, { status: number, headers: Record<string, string>, body: Buffer, expires: number }>} */
const responseCache = new Map()
const EMBED_CACHE_TTL_MS = Number(process.env.VIDRIFT_EMBED_CACHE_MS || 10 * 60 * 1000)
const API_CACHE_TTL_MS = Number(process.env.VIDRIFT_API_CACHE_MS || 2 * 60 * 1000)
/** Survive proxy restarts + upstream 429s with a short disk fallback for embed HTML. */
const DISK_CACHE_DIR =
  process.env.VIDRIFT_DISK_CACHE || "/var/cache/chillflix-play"
const DISK_CACHE_TTL_MS = Number(
  process.env.VIDRIFT_DISK_CACHE_MS || 6 * 60 * 60 * 1000,
)
const EMBED_429_RETRIES = Math.max(
  0,
  Number(process.env.VIDRIFT_EMBED_429_RETRIES || 2),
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
/** @type {import('playwright-core').Page | null} */
let apiPage = null

/** Partner (Vidrift) ad hosts only — do NOT include bare "popunder" (breaks Adcash). */
const AD_HOST_RE =
  /overawehoggler|doubleclick|googlesyndication|googleadservices|exoclick|propellerads|popads\.net|adsterra|juicyads|clickadu|galaksion|hilltopads|monetag|pubfuture|tsyndicate|adnxs|imasdk\.googleapis|trafficjunky|adnami|adsco\.re|routechimp|onclicka|richads|adk2|popcash|adskeeper|mgid|outbrain|taboola|vidrift\.in\/ad|streamrip\.fun\/ad|ch\.[a-z0-9-]+\.(rest|top|click|site|online|xyz)/i

const ALLOW_SCRIPT_RE =
  /\/play\/|\/vidrift-proxy\/|\/cdn\/|fonts\.googleapis|fonts\.gstatic|gstatic\.com\/cv\/js\/sender|cdn-cgi\/challenge-platform|acscdn\.com|adbpage\.com/i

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

function readMysqlPassword() {
  if (process.env.MYSQL_PASSWORD) return process.env.MYSQL_PASSWORD
  try {
    const env = fs.readFileSync("/var/www/chillflix.pw/.env.local", "utf8")
    const m = env.match(/^MYSQL_PASSWORD=(.*)$/m)
    if (m) return m[1].trim().replace(/^["']|["']$/g, "")
  } catch {
    /* ignore */
  }
  return ""
}

function resolveAdcashConfig() {
  // Rotations run ~every 5–60m; keep cache short so /play picks up new /cdn/*.js.
  if (Date.now() - adcashCache.at < 15_000) return adcashCache

  let lib = process.env.ADCASH_LIB_SRC || ""
  let boot = process.env.ADCASH_BOOT_SRC || "/cdn/3mbzf6w7.js"
  let zone = process.env.ADCASH_ZONE || "12342562"
  let enabled = process.env.ADCASH_ENABLED !== "0"

  try {
    const pw = readMysqlPassword()
    if (pw) {
      const raw = execFileSync(
        "mysql",
        [
          "-uchillflix",
          `-p${pw}`,
          "chillflix",
          "-N",
          "-e",
          "SELECT setting_value FROM site_settings WHERE setting_key='embed_ads_config' LIMIT 1",
        ],
        { encoding: "utf8", timeout: 2500, stdio: ["ignore", "pipe", "ignore"] },
      ).trim()
      if (raw) {
        const cfg = JSON.parse(raw)
        if (typeof cfg.adcashEnabled === "boolean") enabled = cfg.adcashEnabled
        if (cfg.adcashZone) zone = String(cfg.adcashZone).replace(/\D/g, "") || zone
        if (cfg.adcashLibSrc) lib = String(cfg.adcashLibSrc).trim()
        if (cfg.adcashBootSrc) boot = String(cfg.adcashBootSrc).trim()
      }
    }
  } catch {
    /* fall through */
  }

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

function buildHeadInject() {
  const ads = resolveAdcashConfig()
  const titleMask = `<style data-cf-title-mask="1">
#lbName,.lb-name,#lbMeta,.lb-meta,.lb-title,.title-main,.title-eyebrow,.top-bar .title-main,.top-bar .title-eyebrow{opacity:0!important;color:transparent!important;text-shadow:none!important}
.lb-title{position:relative!important;min-width:12rem!important;min-height:2.75rem!important;background:#000!important}
.lb-title:after{content:"";position:absolute;inset:-.25rem 0 -.25rem -.25rem;background:#000;z-index:1;pointer-events:none}
#labeledBar .lb-back{position:relative;z-index:2}
/* Mask partner Discord report on fatal slate */
a.fatal-discord,.fatal-discord{display:none!important;visibility:hidden!important;pointer-events:none!important}
</style>`

  const guard = `<script data-cf-play-guard="1">(function(){
try{document.title="Chillflix"}catch(e){}
var re=${AD_HOST_RE};
function bad(u){try{u=String(u||"");if(!u||u==="about:blank")return!1;if(u.indexOf("${PREFIX}/")===0||u.indexOf("/cdn/")===0||u.indexOf("/api/")===0||u.indexOf("acscdn.com")!==-1||u.indexOf("adbpage.com")!==-1)return!1;return re.test(u)}catch(e){return!1}}
function fixApi(u){try{u=String(u||"");if(!u)return u;if(u.indexOf("${PREFIX}/")===0)return u;if(u.indexOf("/api/")===0)return "${PREFIX}"+u;var x=new URL(u,location.href);if(x.pathname.indexOf("/api/")===0)return "${PREFIX}"+x.pathname+x.search+x.hash;return u}catch(e){return u}}
/* Keep native open available for Adcash; only kill known partner ad URLs */
try{
  var _open=window.open?window.open.bind(window):null;
  window.open=function(u,t,f){
    try{if(bad(u))return null}catch(e){}
    try{return _open?_open(u,t,f):null}catch(e2){return null}
  };
}catch(e){}
try{window.showModalDialog=function(){return null}}catch(e){}
function wipeTitle(){try{['lbName','lbMeta'].forEach(function(id){var el=document.getElementById(id);if(el){el.textContent='';el.innerHTML=''}});document.querySelectorAll('.title-main,.title-eyebrow').forEach(function(el){el.textContent=''})}catch(e){}}
var _dx="discord.gg/"+String.fromCharCode(74,120,103,82,97,89,77,86,72,70);
function wipePartnerDiscord(){try{document.querySelectorAll("a.fatal-discord,.fatal-discord").forEach(function(el){el.remove()});document.querySelectorAll("a[href*='discord.gg/']").forEach(function(el){try{if(String(el.href||"").indexOf(_dx)>=0)el.remove()}catch(e){}})}catch(e){}}
wipeTitle();wipePartnerDiscord();
document.addEventListener("DOMContentLoaded",function(){wipeTitle();wipePartnerDiscord()});
setInterval(function(){wipeTitle();wipePartnerDiscord()},500);
var F=window.fetch;window.fetch=function(i,n){try{if(typeof i==="string"){if(bad(i))return Promise.reject(new Error("ad-blocked"));i=fixApi(i)}else if(i&&typeof i.url==="string"){if(bad(i.url))return Promise.reject(new Error("ad-blocked"));var u=fixApi(i.url);if(u!==i.url)i=new Request(u,i)}}catch(e){}return F.apply(this,arguments)};
var X=XMLHttpRequest.prototype.open;XMLHttpRequest.prototype.open=function(m,u){try{if(bad(u)){this.__cfBlocked=1;u="about:blank"}else{arguments[1]=fixApi(u)}}catch(e){}return X.apply(this,arguments)};
/* Only strip partner SCRIPT tags — never block IFRAME (Adcash needs them) */
var A=Element.prototype.appendChild;Element.prototype.appendChild=function(n){if(n&&n.tagName==="SCRIPT"&&bad(n.src))return n;return A.apply(this,arguments)};
var sa=Element.prototype.setAttribute;Element.prototype.setAttribute=function(n,v){if(n==="src"&&this.tagName==="SCRIPT"&&typeof v==="string"&&bad(v))return;if((n==="src"||n==="href")&&typeof v==="string")v=fixApi(v);return sa.call(this,n,v)};
document.addEventListener("click",function(e){var a=e.target&&e.target.closest&&e.target.closest("a");if(!a)return;var href=String(a.href||"");if(bad(href)||href.indexOf(_dx)>=0||/fatal-discord/i.test(a.className||"")){e.preventDefault();e.stopPropagation()}},!0);
new MutationObserver(function(muts){muts.forEach(function(m){m.addedNodes&&m.addedNodes.forEach(function(n){if(!n||!n.tagName)return;if(n.tagName==="SCRIPT"&&bad(n.src)){try{n.remove()}catch(e){}}if(n.tagName==="A"&&(/fatal-discord/i.test(n.className||"")||String(n.href||"").indexOf(_dx)>=0)){try{n.remove()}catch(e){}}wipePartnerDiscord()})})}).observe(document.documentElement,{childList:!0,subtree:!0});
/* Continue-watching resume: ?startAt= / ?t= / #t= */
(function(){
  var t=0;
  try{
    var q=new URLSearchParams(location.search||"");
    t=Number(q.get("startAt")||q.get("t")||q.get("continue")||0)||0;
    if(!(t>0.5)&&location.hash){var m=String(location.hash).match(/t=([\\d.]+)/);if(m)t=Number(m[1])||0}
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

  let adcash = ""
  if (ads.enabled && ads.lib && ads.boot) {
    adcash =
      `<script id="cf-xlib" type="text/javascript" data-cfasync="false" src="${ads.lib}"></script>` +
      `<script id="cf-xboot" type="text/javascript" data-cfasync="false" src="${ads.boot}"></script>`
  }

  return titleMask + guard + adcash
}

function stripIncomingPrefix(reqPath) {
  let p = reqPath || "/"
  for (const pref of LEGACY_PREFIXES) {
    if (p === pref) return "/"
    if (p.startsWith(pref + "/")) return p.slice(pref.length) || "/"
  }
  return p
}

function patchPlayerJs(body) {
  let s = body
  // Kill Vidrift partner open call sites only when clearly ad-gated — keep
  // global window.open intact for Chillflix Adcash (cf-xboot wraps it).
  s = s.replace(
    /function popupsAllowed\(\)\{[\s\S]*?\n  \}/,
    "function popupsAllowed(){return true;}",
  )
  s = s.replace(
    /var popupGateChecked=false,popupGateOk=true;/,
    "var popupGateChecked=true,popupGateOk=true;",
  )
  s = s.replace(
    /if\(popupGateOk\|\|!embedMeta\.gateBlock\|\|window\.top===window\.self\)\{popupGateOk=true;return true;\}/,
    "popupGateOk=true;return true;",
  )
  s = s.replace(/if\(!popupGateOk\)/g, "if(false&&!popupGateOk)")
  s = s.replace(/(['"`])\/api\//g, `$1${PREFIX}/api/`)
  // Keep Orion when warm streams are baked into the page. Headless / some
  // Android WebViews report !hevcOk and would otherwise shift Orion off the
  // cascade, skip orionStreams, then die on /api/source 403s.
  s = s.replace(
    /if\(!hevcOk\)\{providers\.shift\(\);if\(embedMeta\.provider==='orion'\)embedMeta\.provider='';\}/,
    "if(!hevcOk&&!(embedMeta.orionStreams&&embedMeta.orionStreams.length)){providers.shift();if(embedMeta.provider==='orion')embedMeta.provider='';}",
  )
  // loadStream also hard-fails Orion on !hevcOk before video.src is set — even
  // for already-resolved progressive MP4s. Allow type===mp4 through; manual
  // probes play those fine without HEVC MSE.
  s = s.replace(
    /if\(\(currentProvider==='orion'&&!hevcOk\)\|\|\(currentProvider==='bigbang'&&!bigbangOk\)\)\{setTimeout\(function\(\)\{if\(generation===loadGeneration\)failoverSource\('no-hevc'\);\},0\);return;\}/,
    "if((currentProvider==='orion'&&!hevcOk&&!(s&&s.type==='mp4'))||(currentProvider==='bigbang'&&!bigbangOk)){setTimeout(function(){if(generation===loadGeneration)failoverSource('no-hevc');},0);return;}",
  )
  // Brand mask in player bundle
  s = s.replace(/Vidrift/g, "Chillflix")
  s = s.replace(/vidrift\.net/gi, "chillflix.pw")
  s = s.replace(/embed\.vidrift\.net/gi, "chillflix.pw")
  // Never surface partner Discord invite from fatal slate JS
  s = s.replace(/https?:\/\/discord\.gg\/JxgRaYMVHF/gi, "")
  s = s.replace(/discord\.gg\/JxgRaYMVHF/gi, "")
  s = s.replace(/fatal-discord/g, "fatal-discord-cf-hidden")

  // Expose source controls to Chillflix overlay (same-scope closures).
  if (!s.includes("window.__cfPlay")) {
    s = s.replace(
      /function pickSource\(idx\)\{/,
      `window.__cfPlay=window.__cfPlay||{};
window.__cfPlay.pickSource=function(i){try{pickSource(Number(i))}catch(e){}};
window.__cfPlay.switchProvider=function(p){try{if(typeof switchProvider==="function")switchProvider(p)}catch(e){}};
window.__cfPlay.getState=function(){try{return{sources:(streams||[]).map(function(x,i){return{index:i,label:String((x&&x.label)||("Server "+(i+1))),provider:String((x&&x.provider)||currentProvider||""),active:i===currentSource}}),providers:(providers||[]).slice(),currentProvider:String(currentProvider||""),currentSource:currentSource|0,ready:!!streamReady,title:(embedMeta&& (embedMeta.title||embedMeta.name))||""}}catch(e){return{sources:[],providers:[],currentProvider:"",currentSource:0,ready:false,title:""}}};
window.__cfPlay.exit=function(){try{var b=document.getElementById("exitBtn");if(b){b.click();return}if(history.length>1)history.back();else location.href="https://www.chillflix.lol/"}catch(e){try{history.back()}catch(e2){}}};
window.__cfPlay.playPause=function(){try{var v=typeof video!=="undefined"&&video?video:document.getElementById("video");if(!v)return;if(v.paused)v.play();else v.pause()}catch(e){}};
function pickSource(idx){`,
    )
    s = s.replace(
      /function updateServerPanel\(\)\{/,
      `function updateServerPanel(){try{window.dispatchEvent(new CustomEvent("cfplay:sources",{detail:window.__cfPlay&&window.__cfPlay.getState?window.__cfPlay.getState():null}))}catch(e){}`,
    )
  }
  return s
}

function buildOverlayInject() {
  // Hide partner chrome only. Chillflix MediaPlayer/PlayerControls owns the UI.
  return `<style data-cf-shell="1">
html.cf-framed #labeledBar,html.cf-framed .top-bar,html.cf-framed #lbFoot,
html.cf-framed .bottom-bar,html.cf-framed .controls-row,html.cf-framed .controls-left,
html.cf-framed .controls-right,html.cf-framed .progress-wrap,html.cf-framed .progress-track,
html.cf-framed #serverBtn,html.cf-framed #settingsBtn,html.cf-framed #subtitlesBtn,
html.cf-framed #playBtn,html.cf-framed #rewindBtn,html.cf-framed #forwardBtn,
html.cf-framed #muteBtn,html.cf-framed #volumeTrack,html.cf-framed .volume-wrap,
html.cf-framed #progressTrack,html.cf-framed #timeLabel,html.cf-framed #centerToggle,
html.cf-framed #centerBack,html.cf-framed #centerFwd,html.cf-framed #nextEpBtn,
html.cf-framed #lbEpisodes,html.cf-framed #lbFs,html.cf-framed #castBtn,
html.cf-framed #pipBtn,html.cf-framed #lockBtn,html.cf-framed #episodesBtn,
html.cf-framed #exitBtn,html.cf-framed #fullscreenBtn,html.cf-framed #pauseCard,
html.cf-framed #nextUpCard,html.cf-framed #introSkip,html.cf-framed #downloadPanel,
html.cf-framed .title-eyebrow,html.cf-framed .title-main,html.cf-framed .title-sub,
html.cf-framed #lbQuality,html.cf-framed #lbServer,html.cf-framed #lbSubs,
html.cf-framed #lbDownload,html.cf-framed #lbNext,html.cf-framed #lbQualityMenu,
html.cf-framed #lbSubsMenu,html.cf-framed #serverPanel,html.cf-framed #settingsPanel,
html.cf-framed #subtitlesPanel,html.cf-framed #episodesPanel,html.cf-framed #flash,
html.cf-framed #captionOverlay,html.cf-framed .preroll-brand,html.cf-framed .preroll-mark,
html.cf-framed .preroll-title,html.cf-framed .preroll-meta,html.cf-framed .preroll-synopsis,
html.cf-framed .preroll-card h1,html.cf-framed .preroll-card h2,
html.cf-framed .status-text,html.cf-framed #statusText,html.cf-framed .loading-text,
html.cf-framed .preroll-card,html.cf-framed #preroll,html.cf-framed .preroll,
html.cf-framed .load-bar,html.cf-framed #loadBar,html.cf-framed .loading-bar,
html.cf-framed .spinner,html.cf-framed .loading-spinner,html.cf-framed #loading,
html.cf-framed #loader,html.cf-framed .loader,html.cf-framed .loader-inner,html.cf-framed .loader-bar,
html.cf-framed [class*="contact"],html.cf-framed [class*="Contacting"]{display:none!important}
/* Keep the picture on top — preroll/loader used to leave a black stage with audio only. */
html.cf-framed #video,html.cf-framed video{
  position:absolute!important;inset:0!important;width:100%!important;height:100%!important;
  object-fit:contain!important;z-index:2!important;opacity:1!important;visibility:visible!important;
  background:#000!important;display:block!important
}
html.cf-framed #player,html.cf-framed .player{background:#000!important}
html.cf-framed #preroll,html.cf-framed .preroll,html.cf-framed .preroll-bg,html.cf-framed .preroll-poster{
  display:none!important;opacity:0!important;visibility:hidden!important;pointer-events:none!important
}
</style>
<script data-cf-shell-bridge="1">(function(){
try{if(window.top!==window.self)document.documentElement.classList.add("cf-framed")}catch(e){try{document.documentElement.classList.add("cf-framed")}catch(e2){}}
function vid(){return document.getElementById("video")||document.querySelector("video")}
function unveilVideo(){
  try{
    var p=document.getElementById("player");
    if(p){p.classList.remove("is-prerolling","loading")}
    var pr=document.getElementById("preroll"); if(pr){pr.classList.add("hide");pr.style.display="none"}
    var ld=document.getElementById("loader"); if(ld){ld.classList.remove("show");ld.style.display="none"}
    var v=vid();
    if(v){
      try{v.removeAttribute("crossorigin")}catch(e){}
      v.style.opacity="1"; v.style.visibility="visible"; v.style.zIndex="2";
    }
  }catch(e){}
}
unveilVideo();
setInterval(unveilVideo, 1000);
function hidePartnerStatus(){
  try{
    var nodes=document.querySelectorAll("body *");
    for(var i=0;i<nodes.length&&i<400;i++){
      var el=nodes[i];
      if(!el||el.childElementCount>2)continue;
      var t=(el.textContent||"").trim();
      if(!t||t.length>48)continue;
      if(/^(Contacting|Loading|Connecting)\\b/i.test(t)){
        el.style.setProperty("display","none","important");
        if(el.parentElement)el.parentElement.style.setProperty("display","none","important");
      }
    }
  }catch(e){}
}
hidePartnerStatus();
setInterval(hidePartnerStatus,400);
function postState(){
  try{
    if(window.top===window.self)return;
    var v=vid(), a=window.__cfPlay, st=a&&a.getState?a.getState():null;
    // If video is flowing, force ready so parent chrome unlocks even when streamReady lags.
    var flowing=!!(v&&!v.paused&&(Number(v.currentTime)>0.2||Number(v.readyState)>=3));
    parent.postMessage({
      type:"PLAYER_EVENT",
      data:{
        event:"timeupdate",
        currentTime:v?Number(v.currentTime)||0:0,
        duration:v?Number(v.duration)||0:0,
        paused:v?!!v.paused:true,
        sources:st&&st.sources||[],
        providers:st&&st.providers||[],
        currentProvider:st&&st.currentProvider||"",
        ready:!!(st&&st.ready)||flowing
      }
    },"*");
  }catch(e){}
}
window.addEventListener("message",function(ev){
  try{
    var d=ev&&ev.data; if(!d||d.type!=="cfplay")return;
    var a=window.__cfPlay||{};
    if(d.action==="playPause"&&a.playPause)a.playPause();
    else if(d.action==="play"){var v=vid();if(v)v.play()}
    else if(d.action==="pause"){var v2=vid();if(v2)v2.pause()}
    else if(d.action==="seek"&&typeof d.time==="number"){var v3=vid();if(v3){try{v3.currentTime=d.time}catch(e){}try{v3.play()}catch(e2){}}}
    else if(d.action==="pickSource"&&a.pickSource)a.pickSource(d.index);
    else if(d.action==="switchProvider"&&a.switchProvider)a.switchProvider(d.provider);
    else if(d.action==="getState")postState();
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
    if (/^https?:\/\//i.test(src)) return "<!-- cf-stripped-third-party-script -->"
    return full
  })
  // Relative player assets → public prefix (do NOT rewrite /cdn/)
  s = s.replace(/(src|href)=(["'])\/(?!cdn\/)/g, `$1=$2${PREFIX}/`)
  s = s.replace(/https:\/\/embed\.vidrift\.net\//g, `${PREFIX}/`)
  // Baked embedMeta streams use root-relative "/api/orion/…". On our host that
  // resolves to chillflix /api (404/301) instead of the /play proxy — video.src
  // stays empty and Movy shows 00:00 forever with a dead Play button.
  s = s.replace(/(["'])\/api\//g, `$1${PREFIX}/api/`)
  s = s.replace(
    /https?:\/\/[^"'\\\s]*\/api\/(orion|selfhost|bigbang|evion|vexon)\//gi,
    `${PREFIX}/api/$1/`,
  )
  // crossorigin + CDN 302 without ACAO → audio-only / black frame on mobile Chrome.
  s = s.replace(/\s+crossorigin=(["'])anonymous\1/gi, "")
  s = s.replace(/\s+crossorigin="anonymous"/gi, "")
  s = s.replace(/\s+crossorigin='anonymous'/gi, "")
  s = s.replace(/\s+crossorigin(?=[\s>])/gi, "")
  // Orion "Original" often returns a long CF-proxied body (hangs mobile: audio /
  // black frame). Prefer dubs that 302 straight to the CDN.
  s = s.replace(
    /("orionStreams"\s*:\s*)(\[[^\]]*\])/g,
    (full, key, arr) => {
      try {
        const list = JSON.parse(arr)
        if (!Array.isArray(list) || list.length < 2) return full
        const score = (x) => {
          const n = String((x && x.name) || "").toLowerCase()
          if (/original|english/.test(n)) return 5
          if (/french/.test(n)) return 0
          if (/spanish|portuguese|hindi|german|japanese/.test(n)) return 1
          return 2
        }
        list.sort((a, b) => score(a) - score(b))
        return key + JSON.stringify(list)
      } catch {
        return full
      }
    },
  )
  s = s.replace(/<title>[^<]*<\/title>/i, "<title>Chillflix</title>")
  s = s.replace(/Vidrift/g, "Chillflix")
  s = s.replace(/vidrift\.net/gi, "chillflix.pw")
  // Inspect / console: hide partner globals & postMessage types
  s = s.replace(/__vidrift/g, "__cfplay")
  s = s.replace(/vidrift:/g, "chillflix:")
  s = s.replace(/vidriftCastAvailable/g, "cfplayCastAvailable")
  // Strip partner Discord report CTA from fatal slate (HTML + visible text)
  s = s.replace(/<a\b[^>]*class=["'][^"']*fatal-discord[^"']*["'][^>]*>[\s\S]*?<\/a>/gi, "")
  s = s.replace(/https?:\/\/discord\.gg\/JxgRaYMVHF/gi, "#")
  s = s.replace(/discord\.gg\/JxgRaYMVHF/gi, "")
  s = s.replace(/Report it\s*(?:·|&middot;|&#183;)\s*/gi, "")

  const inject = buildHeadInject()
  if (s.includes("<head>")) s = s.replace("<head>", `<head>${inject}`)
  else if (s.includes("<head ")) s = s.replace(/<head\b/, (m) => `${m}>${inject}<X-cf-head`)
  else s = inject + s

  const overlay = buildOverlayInject()
  if (s.includes("</body>")) s = s.replace("</body>", `${overlay}</body>`)
  else s += overlay
  return s
}

function rewriteJs(js, reqPath) {
  let s = js
  if (/\/p-[a-f0-9]+\.js$/i.test(reqPath) || s.includes("gateBlock") || s.includes("popupsAllowed")) {
    s = patchPlayerJs(s)
  }
  s = s.replace(/https:\/\/embed\.vidrift\.net/g, "")
  s = s.replace(/(['"`])\/api\//g, `$1${PREFIX}/api/`)
  return s
}

function upstreamRequest(reqPath, method, headers, body, timeoutMs = 25_000) {
  const endpoint = new URL(reqPath, `${UPSTREAM}/`)
  return new Promise((resolve) => {
    const req = httpsRequest(
      endpoint,
      {
        method,
        agent,
        headers: {
          "User-Agent":
            headers["user-agent"] ||
            "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36",
          Accept: headers.accept || "*/*",
          "Accept-Language": headers["accept-language"] || "en-US,en;q=0.9",
          Referer: `${UPSTREAM}/`,
          Origin: UPSTREAM,
          ...(headers["content-type"] ? { "Content-Type": headers["content-type"] } : {}),
          // Timeline scrub → browser Range requests on /play/api/orion/…
          ...(headers.range ? { Range: headers.range } : {}),
          ...(headers["if-range"] ? { "If-Range": headers["if-range"] } : {}),
        },
        timeout: timeoutMs,
      },
      (res) => {
        const chunks = []
        res.on("data", (c) => chunks.push(c))
        res.on("end", () => {
          resolve({
            status: res.statusCode || 502,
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

async function ensureChromium() {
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
      await apiPage
        .goto(`${UPSTREAM}/embed/movie/550`, { waitUntil: "domcontentloaded", timeout: 60000 })
        .catch(() => {})
    }
  })().finally(() => {
    bootPromise = null
  })
  return bootPromise
}

const CHROMIUM_FETCH_TIMEOUT_MS = Number(
  process.env.VIDRIFT_CHROMIUM_FETCH_MS || 25_000,
)

async function chromiumFetch(reqPath, method, headers, body) {
  const run = async () => {
    await ensureChromium()
    const url = UPSTREAM + reqPath
    const pathOnly = reqPath.split("?")[0] || reqPath
    // Prefer in-page fetch (reuses CF cookies). Only goto when fetch is blocked —
    // repeated gotos are what trip "Too many requests".
    if ((method === "GET" || method === "HEAD") && pathOnly.includes("/embed/")) {
      const fetched = await apiPage.evaluate(async (target) => {
        try {
          const r = await fetch(target, { credentials: "include", redirect: "follow" })
          const html = await r.text()
          return { status: r.status, html }
        } catch (e) {
          return { status: 0, html: "", err: String(e && e.message ? e.message : e) }
        }
      }, url)
      const looksHtml =
        fetched &&
        typeof fetched.html === "string" &&
        (fetched.html.includes("<!DOCTYPE") || fetched.html.includes("<html"))
      if (fetched.status > 0 && fetched.status < 400 && looksHtml) {
        return {
          status: fetched.status,
          headers: { "content-type": "text/html; charset=utf-8" },
          body: Buffer.from(fetched.html, "utf8"),
        }
      }
      if (fetched.status === 429 || fetched.status === 403 || fetched.status === 0) {
        // Soft backoff before a rare goto.
        await apiPage.waitForTimeout(800).catch(() => {})
        const resp = await apiPage.goto(url, { waitUntil: "domcontentloaded", timeout: 60000 })
        const status = resp ? resp.status() : 502
        const html = await apiPage.content()
        return {
          status,
          headers: { "content-type": "text/html; charset=utf-8" },
          body: Buffer.from(html, "utf8"),
        }
      }
      return {
        status: fetched.status || 502,
        headers: { "content-type": "text/html; charset=utf-8" },
        body: Buffer.from(fetched.html || "upstream_error", "utf8"),
      }
    }
    const fetchArgs = {
      url,
      method,
      headers: {
        accept: headers.accept || "*/*",
        ...(headers["content-type"] ? { "content-type": headers["content-type"] } : {}),
        "x-embed-parent": headers["x-embed-parent"] || "",
      },
      bodyB64: body && body.length ? body.toString("base64") : null,
    }
    const pageFetch = async () =>
      apiPage.evaluate(async ({ url, method, headers, bodyB64 }) => {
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

    // Source API 403s when the Chromium jar is cold / on the wrong embed.
    // Warm the matching title, then retry once before returning the failure.
    let result = await pageFetch()
    if (
      (result.status === 403 || result.status === 429 || result.status === 0) &&
      /\/api\/source\//i.test(pathOnly)
    ) {
      const m = pathOnly.match(/\/api\/source\/(movie|tv)\/(\d+)/i)
      const warm =
        m && m[1] === "tv"
          ? `${UPSTREAM}/embed/tv/${m[2]}/1/1`
          : m
            ? `${UPSTREAM}/embed/movie/${m[2]}`
            : `${UPSTREAM}/embed/movie/550`
      try {
        await apiPage.goto(warm, { waitUntil: "domcontentloaded", timeout: 60000 })
        await apiPage.waitForTimeout(500).catch(() => {})
        result = await pageFetch()
      } catch {
        /* keep first result */
      }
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
          // Drop the stuck page so the next request can boot a fresh one.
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

const server = http.createServer(async (req, res) => {
  try {
    let rawUrl = req.url || "/"
    const qIndex = rawUrl.indexOf("?")
    const qs = qIndex >= 0 ? rawUrl.slice(qIndex) : ""
    let pathOnly = qIndex >= 0 ? rawUrl.slice(0, qIndex) : rawUrl
    pathOnly = stripIncomingPrefix(pathOnly)
    if (!pathOnly.startsWith("/")) pathOnly = "/" + pathOnly
    const path = pathOnly + qs

    const method = req.method || "GET"
    const chunks = []
    if (method !== "GET" && method !== "HEAD") {
      for await (const c of req) chunks.push(c)
    }
    const body = chunks.length ? Buffer.concat(chunks) : undefined

    const cacheKey = `${method}:${path}`
    const canCache =
      method === "GET" && (pathOnly.includes("/embed/") || pathOnly.startsWith("/api/"))
    let up = canCache ? cacheGet(cacheKey) : null
    if (
      !up &&
      canCache &&
      (pathOnly.includes("/embed/") ||
        /\/api\/(?:orion|selfhost|bigbang|evion|vexon)\//i.test(pathOnly))
    ) {
      up = diskCacheGet(cacheKey)
      if (up) {
        cachePut(
          cacheKey,
          up,
          pathOnly.includes("/embed/") ? EMBED_CACHE_TTL_MS : API_CACHE_TTL_MS,
        )
      }
    }
    if (!up) {
      // Orion/media: resolve CDN redirect via Chromium (cookie jar) with
      // redirect:manual — never buffer the MP4 body. SOCKS alone often 403s.
      const isMediaApi =
        /\/api\/(?:orion|selfhost|bigbang|evion|vexon)\//i.test(pathOnly) ||
        /\.(?:mp4|m3u8|ts|m4s|vtt|srt)(?:$|\?)/i.test(pathOnly)
      if (isMediaApi && chromiumMod) {
        // Resolve CDN Location via Chromium cookie jar + Range (never buffer MP4).
        const resolveMedia = async () => {
          await ensureChromium()
          if (!context) return null
          try {
            const resp = await context.request.fetch(UPSTREAM + path, {
              method: "GET",
              maxRedirects: 0,
              timeout: 8_000,
              headers: {
                Accept: "*/*",
                Referer: `${UPSTREAM}/`,
                Origin: UPSTREAM,
                Range: "bytes=0-0",
              },
            })
            const location =
              resp.headers()["location"] || resp.headers()["Location"] || ""
            const status = resp.status()
            if (location && status >= 300 && status < 400) {
              return {
                status,
                headers: {
                  location,
                  "content-type": "text/plain",
                  "cache-control": "no-store",
                  "access-control-allow-origin": "*",
                },
                body: Buffer.alloc(0),
              }
            }
            return null
          } catch {
            return null
          }
        }
        try {
          const queued = chromiumChain.then(resolveMedia, resolveMedia)
          chromiumChain = queued.then(
            () => undefined,
            () => undefined,
          )
          up = await queued
        } catch {
          up = null
        }
      }
      const preferChromium =
        !!chromiumMod &&
        !isMediaApi &&
        (pathOnly.startsWith("/api/") ||
          pathOnly.includes("/embed/") ||
          /\/p-[a-f0-9]+\.js$/i.test(pathOnly))
      if (!up && preferChromium) {
        try {
          up = await chromiumFetch(path, method, req.headers, body)
          // Soft-retry embed 429s before falling back — upstream cools off fast.
          if (
            up.status === 429 &&
            pathOnly.includes("/embed/") &&
            EMBED_429_RETRIES > 0
          ) {
            for (let i = 0; i < EMBED_429_RETRIES; i++) {
              await new Promise((r) => setTimeout(r, 900 + i * 700))
              try {
                const again = await chromiumFetch(path, method, req.headers, body)
                if (again.status < 400) {
                  up = again
                  break
                }
                if (again.status !== 429) {
                  up = again
                  break
                }
              } catch {
                break
              }
            }
          }
          // CF often 403s SOCKS curl; Chromium should win. If Chromium also
          // fails soft, fall through once.
          if (up.status >= 400 && (pathOnly.includes("/embed/") || pathOnly.startsWith("/api/"))) {
            const fallback = await upstreamRequest(path, method, req.headers, body)
            if (fallback.status < up.status) up = fallback
          }
        } catch {
          up = await upstreamRequest(path, method, req.headers, body)
        }
      } else if (!up) {
        if (isMediaApi) {
          // Ranged probe already failed — don't hang 25s streaming an MP4 via SOCKS.
          up = {
            status: 502,
            headers: { "content-type": "text/plain; charset=utf-8" },
            body: Buffer.from("orion_redirect_unavailable"),
          }
        } else {
          up = await upstreamRequest(path, method, req.headers, body)
          if (up.status === 403 && chromiumMod && pathOnly.includes("/embed/")) {
            try {
              up = await chromiumFetch(path, method, req.headers, body)
            } catch {
              /* keep socks 403 */
            }
          }
        }
      }
      // On 429, prefer any still-fresh cached success for this path.
      if (up.status === 429 && canCache) {
        const staleKey = cacheKey
        for (const [k, v] of responseCache.entries()) {
          if (k === staleKey || k.startsWith(`${method}:${pathOnly}`)) {
            if (v.status < 400) {
              up = {
                status: v.status,
                headers: { ...v.headers },
                body: Buffer.from(v.body),
              }
              break
            }
          }
        }
        if (up.status === 429) {
          const disk = diskCacheGet(cacheKey)
          if (disk) up = disk
        }
      }
      if (canCache && up.status < 400) {
        cachePut(
          cacheKey,
          up,
          pathOnly.includes("/embed/") ? EMBED_CACHE_TTL_MS : API_CACHE_TTL_MS,
        )
        if (/\/api\/(?:orion|selfhost|bigbang|evion|vexon)\//i.test(pathOnly)) {
          diskCachePut(cacheKey, up, DISK_CACHE_TTL_MS)
        }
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

    let out = up.body
    if (
      ct.includes("text/html") ||
      (pathOnly.includes("/embed/") && out.slice(0, 32).toString("utf8").includes("<!DOCTYPE"))
    ) {
      out = Buffer.from(rewriteHtml(out.toString("utf8")), "utf8")
      outHeaders["content-type"] = "text/html; charset=utf-8"
    } else if (
      ct.includes("javascript") ||
      pathOnly.endsWith(".js") ||
      /\/p-[a-f0-9]+\.js$/i.test(pathOnly)
    ) {
      out = Buffer.from(rewriteJs(out.toString("utf8"), pathOnly), "utf8")
      outHeaders["content-type"] = "application/javascript; charset=utf-8"
    } else if (
      pathOnly.startsWith("/api/source") &&
      (ct.includes("json") || out.slice(0, 1).toString("utf8") === "{")
    ) {
      // Keep stream URLs on the /play proxy. Absolute saltmeadow/sslip hosts
      // 403 from real browsers; /play/api/orion/… 302s to the working CDN.
      let text = out.toString("utf8")
      text = text.replace(/(["'])\/api\//g, `$1${PREFIX}/api/`)
      text = text.replace(
        /https:\/\/embed\.vidrift\.net\/api\//gi,
        `${PREFIX}/api/`,
      )
      text = text.replace(
        /https?:\/\/[^"'\\\s]*\/api\/(orion|selfhost|bigbang|evion|vexon)\//gi,
        `${PREFIX}/api/$1/`,
      )
      // Prefer non-Original Orion dubs (CDN 302) over hanging "Original" bodies.
      try {
        const parsed = JSON.parse(text)
        if (parsed && Array.isArray(parsed.streams) && parsed.streams.length > 1) {
          const score = (x) => {
            const n = String((x && (x.name || x.label)) || "").toLowerCase()
            if (/original|english/.test(n)) return 2
            if (/french|spanish|portuguese|hindi|german|japanese/.test(n)) return 0
            return 1
          }
          parsed.streams.sort((a, b) => score(a) - score(b))
          text = JSON.stringify(parsed)
        }
      } catch {
        /* keep text */
      }
      out = Buffer.from(text, "utf8")
      outHeaders["content-type"] = "application/json; charset=utf-8"
    }

    outHeaders["content-length"] = String(out.length)
    res.writeHead(up.status, outHeaders)
    res.end(out)
  } catch (err) {
    const msg = err instanceof Error ? err.message : String(err)
    res.writeHead(502, { "content-type": "text/plain; charset=utf-8", "cache-control": "no-store" })
    res.end("play-proxy error: " + msg)
  }
})

server.listen(PORT, BIND, () => {
  const ads = resolveAdcashConfig()
  console.log(
    `[play-proxy] ${BIND}:${PORT} prefix=${PREFIX} socks=${SOCKS} chromium=${!!chromiumMod} adcash=${ads.enabled ? ads.lib : "off"} upstream=${UPSTREAM}`,
  )
})
