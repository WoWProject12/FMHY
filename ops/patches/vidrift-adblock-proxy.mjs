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
  return `<style data-cf-shell="1">
html.cf-shell-on #labeledBar,html.cf-shell-on .top-bar,html.cf-shell-on #lbFoot,
html.cf-shell-on .bottom-bar,html.cf-shell-on .controls-row,html.cf-shell-on .controls-left,
html.cf-shell-on .controls-right,html.cf-shell-on .progress-wrap,html.cf-shell-on .progress-track,
html.cf-shell-on #serverBtn,html.cf-shell-on #settingsBtn,html.cf-shell-on #subtitlesBtn,
html.cf-shell-on #playBtn,html.cf-shell-on #rewindBtn,html.cf-shell-on #forwardBtn,
html.cf-shell-on #muteBtn,html.cf-shell-on #volumeTrack,html.cf-shell-on .volume-wrap,
html.cf-shell-on #progressTrack,html.cf-shell-on #timeLabel,html.cf-shell-on #centerToggle,
html.cf-shell-on #centerBack,html.cf-shell-on #centerFwd,html.cf-shell-on #nextEpBtn,
html.cf-shell-on #lbEpisodes,html.cf-shell-on #lbFs,html.cf-shell-on #castBtn,
html.cf-shell-on #pipBtn,html.cf-shell-on #lockBtn,html.cf-shell-on #episodesBtn,
html.cf-shell-on #exitBtn,html.cf-shell-on #fullscreenBtn,html.cf-shell-on #pauseCard,
html.cf-shell-on #nextUpCard,html.cf-shell-on #introSkip,html.cf-shell-on #downloadPanel,
html.cf-shell-on .title-eyebrow,html.cf-shell-on .title-main,html.cf-shell-on .title-sub,
html.cf-shell-on #lbQuality,html.cf-shell-on #lbServer,html.cf-shell-on #lbSubs,
html.cf-shell-on #lbDownload,html.cf-shell-on #lbNext,html.cf-shell-on #lbQualityMenu,
html.cf-shell-on #lbSubsMenu,html.cf-shell-on #serverPanel,html.cf-shell-on #settingsPanel,
html.cf-shell-on #subtitlesPanel,html.cf-shell-on #episodesPanel,html.cf-shell-on #flash,
html.cf-shell-on #captionOverlay,html.cf-shell-on .preroll-brand,html.cf-shell-on .preroll-mark,
html.cf-shell-on .preroll-title,html.cf-shell-on .preroll-meta,html.cf-shell-on .preroll-synopsis,
html.cf-shell-on .preroll-card h1,html.cf-shell-on .preroll-card h2,
html.cf-shell-on .status-text,html.cf-shell-on #statusText,html.cf-shell-on .loading-text{display:none!important}
#cf-shell{position:fixed;inset:0;z-index:2147483000;pointer-events:none;color:#f6f1e8;font-family:ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif}
#cf-shell *{box-sizing:border-box}
#cf-shell .cf-pe{pointer-events:auto}
#cf-shell.cf-idle #cf-top,#cf-shell.cf-idle #cf-bottom,#cf-shell.cf-idle #cf-center{opacity:0;pointer-events:none}
#cf-top,#cf-bottom,#cf-center{opacity:1;transition:opacity .3s}
#cf-top{position:absolute;left:0;right:0;top:0;display:flex;align-items:center;gap:8px;padding:12px 14px;background:linear-gradient(180deg,rgba(16,12,9,.92),rgba(16,12,9,.2) 80%,transparent)}
#cf-back,#cf-src-btn,#cf-fs,#cf-rw,#cf-ff,#cf-pp{appearance:none;border:0;background:transparent;color:#f6f1e8;cursor:pointer;border-radius:10px;display:inline-flex;align-items:center;justify-content:center}
#cf-back:hover,#cf-src-btn:hover,#cf-fs:hover,#cf-rw:hover,#cf-ff:hover,#cf-pp:hover{background:rgba(230,201,138,.12);color:#e6c98a}
#cf-back{width:42px;height:42px}
#cf-brand{font-size:12px;letter-spacing:.14em;text-transform:uppercase;color:#e6c98a;font-weight:700;margin-right:auto}
#cf-src-btn{min-height:40px;padding:0 12px;gap:8px;font-size:13px;font-weight:650;border:1px solid rgba(230,201,138,.45);color:#e6c98a}
#cf-center{position:absolute;left:50%;top:50%;transform:translate(-50%,-50%);display:flex;align-items:center;gap:10px}
#cf-rw,#cf-ff,#cf-pp{width:44px;height:44px}
#cf-pp{width:48px;height:48px;color:#f6f1e8}
#cf-bottom{position:absolute;left:0;right:0;bottom:0;padding:8px 14px 16px;background:linear-gradient(0deg,rgba(16,12,9,.95),rgba(16,12,9,.25) 75%,transparent);display:grid;grid-template-columns:auto 1fr auto;align-items:center;gap:10px}
#cf-time{font-size:12px;font-weight:500;opacity:.9;font-variant-numeric:tabular-nums;min-width:92px}
#cf-seek{width:100%;accent-color:#e6c98a;height:18px}
#cf-drawer{display:none;position:absolute;right:12px;top:58px;width:min(340px,calc(100vw - 24px));max-height:min(68vh,520px);overflow:auto;border-radius:12px;border:1px solid rgba(255,255,255,.1);background:rgba(16,12,9,.97);padding:12px;box-shadow:0 18px 50px rgba(0,0,0,.55)}
#cf-drawer.open{display:block}
#cf-drawer h3{margin:0 0 8px;font-size:11px;letter-spacing:.1em;text-transform:uppercase;color:rgba(246,241,232,.55);font-weight:700}
#cf-drawer .cf-row{display:flex;flex-direction:column;gap:6px;margin-bottom:12px}
#cf-drawer button{appearance:none;border:1px solid rgba(255,255,255,.1);background:rgba(255,255,255,.04);color:#f6f1e8;border-radius:10px;min-height:40px;padding:8px 12px;text-align:left;cursor:pointer;font-size:13px}
#cf-drawer button.active{border-color:rgba(230,201,138,.75);background:rgba(230,201,138,.14);color:#e6c98a}
#cf-drawer button:disabled{opacity:.45;cursor:default}
@media(min-width:768px){#cf-center{display:none}}
</style>
<div id="cf-shell" class="cf-pe">
  <div id="cf-top" class="cf-pe">
    <button type="button" id="cf-back" class="cf-pe" aria-label="Back"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M15 18l-6-6 6-6"/></svg></button>
    <div id="cf-brand">Chillflix</div>
    <button type="button" id="cf-src-btn" class="cf-pe" aria-label="Sources"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="M7 9h10M7 13h6"/></svg><span>Sources</span></button>
  </div>
  <div id="cf-drawer" class="cf-pe" aria-label="Sources">
    <h3>Provider</h3><div class="cf-row" id="cf-providers"></div>
    <h3>Server</h3><div class="cf-row" id="cf-servers"></div>
  </div>
  <div id="cf-center" class="cf-pe">
    <button type="button" id="cf-rw" class="cf-pe" aria-label="Back 10s"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 4v6h6"/><path d="M3.51 15a9 9 0 1 0 2.13-9.36L1 10"/></svg></button>
    <button type="button" id="cf-pp" class="cf-pe" aria-label="Play/Pause"><svg id="cf-pp-icon" width="24" height="24" viewBox="0 0 24 24" fill="currentColor"><path d="M8 5v14l11-7z"/></svg></button>
    <button type="button" id="cf-ff" class="cf-pe" aria-label="Forward 10s"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M23 4v6h-6"/><path d="M20.49 15a9 9 0 1 1-2.13-9.36L23 10"/></svg></button>
  </div>
  <div id="cf-bottom" class="cf-pe">
    <div id="cf-time">0:00 / 0:00</div>
    <input id="cf-seek" class="cf-pe" type="range" min="0" max="0" step="0.1" value="0"/>
    <button type="button" id="cf-fs" class="cf-pe" aria-label="Fullscreen"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M8 3H5a2 2 0 0 0-2 2v3m18 0V5a2 2 0 0 0-2-2h-3m0 18h3a2 2 0 0 0 2-2v-3M3 16v3a2 2 0 0 0 2 2h3"/></svg></button>
  </div>
</div>
<script data-cf-shell-ui="1">(function(){
try{document.documentElement.classList.add("cf-shell-on")}catch(e){}
var shell=document.getElementById("cf-shell"),drawer=document.getElementById("cf-drawer");
var providersEl=document.getElementById("cf-providers"),serversEl=document.getElementById("cf-servers");
var seek=document.getElementById("cf-seek"),timeEl=document.getElementById("cf-time"),ppIcon=document.getElementById("cf-pp-icon");
var idleTimer=null,seeking=false;
var PLAY='<path d="M8 5v14l11-7z"/>', PAUSE='<path d="M6 5h4v14H6zm8 0h4v14h-4z"/>';
function fmt(s){s=Math.max(0,Math.floor(s||0));var m=Math.floor(s/60),h=Math.floor(m/60);m=m%60;s=s%60;return (h?h+":":"")+String(m).padStart(h?2:1,"0")+":"+String(s).padStart(2,"0")}
function video(){return document.getElementById("video")||document.querySelector("video")}
function api(){return window.__cfPlay||null}
function wake(){try{shell.classList.remove("cf-idle")}catch(e){}clearTimeout(idleTimer);idleTimer=setTimeout(function(){try{if(!drawer.classList.contains("open"))shell.classList.add("cf-idle")}catch(e){}},3200)}
function render(state){
  if(!state)return;
  providersEl.innerHTML="";serversEl.innerHTML="";
  (state.providers||[]).forEach(function(p){
    var b=document.createElement("button");b.type="button";b.textContent=p;b.className=p===state.currentProvider?"active":"";
    b.addEventListener("click",function(){var a=api();if(a&&a.switchProvider)a.switchProvider(p);wake()});
    providersEl.appendChild(b);
  });
  (state.sources||[]).forEach(function(s){
    var b=document.createElement("button");b.type="button";
    b.textContent=(s.label||("Server "+(s.index+1)))+(s.provider?" · "+s.provider:"");
    if(s.active)b.className="active";
    b.addEventListener("click",function(){var a=api();if(a&&a.pickSource)a.pickSource(s.index);drawer.classList.remove("open");wake()});
    serversEl.appendChild(b);
  });
  if(!(state.sources||[]).length){var e=document.createElement("button");e.type="button";e.disabled=true;e.textContent="Loading servers…";serversEl.appendChild(e)}
}
function refresh(){var a=api();if(a&&a.getState)render(a.getState())}
function skip(d){var v=video();if(!v)return;try{v.currentTime=Math.max(0,(v.currentTime||0)+d)}catch(e){}wake()}
document.getElementById("cf-back").addEventListener("click",function(){var a=api();if(a&&a.exit)a.exit();else history.back()});
document.getElementById("cf-src-btn").addEventListener("click",function(){refresh();drawer.classList.toggle("open");wake()});
document.getElementById("cf-rw").addEventListener("click",function(){skip(-10)});
document.getElementById("cf-ff").addEventListener("click",function(){skip(10)});
document.getElementById("cf-pp").addEventListener("click",function(){var a=api();if(a&&a.playPause)a.playPause();else{var v=video();if(v){if(v.paused)v.play();else v.pause()}}wake()});
document.getElementById("cf-fs").addEventListener("click",function(){try{if(!document.fullscreenElement)(shell.parentElement||document.documentElement).requestFullscreen();else document.exitFullscreen()}catch(e){}wake()});
seek.addEventListener("input",function(){seeking=true;wake()});
seek.addEventListener("change",function(){var v=video();if(v){try{v.currentTime=Number(seek.value)||0}catch(e){}}seeking=false;wake()});
window.addEventListener("cfplay:sources",function(ev){render(ev.detail||(api()&&api().getState&&api().getState()))});
document.addEventListener("click",function(){wake()},true);
document.addEventListener("touchstart",function(){wake()},{passive:true,capture:true});
document.addEventListener("mousemove",function(){wake()});
setInterval(function(){
  refresh();
  var v=video();if(!v)return;
  if(!seeking){seek.max=String(v.duration||0);seek.value=String(v.currentTime||0)}
  timeEl.textContent=fmt(v.currentTime)+" / "+fmt(v.duration);
  ppIcon.innerHTML=v.paused?PLAY:PAUSE;
},500);
wake();
var n=0,t=setInterval(function(){n++;refresh();if((api()&&api().getState)||n>80)clearInterval(t)},250);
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
  s = s.replace(/<title>[^<]*<\/title>/i, "<title>Chillflix</title>")
  s = s.replace(/Vidrift/g, "Chillflix")
  s = s.replace(/vidrift\.net/gi, "chillflix.pw")
  // Inspect / source: hide partner globals & postMessage types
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

function upstreamRequest(reqPath, method, headers, body) {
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
        },
        timeout: 25_000,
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

async function chromiumFetch(reqPath, method, headers, body) {
  await ensureChromium()
  const url = UPSTREAM + reqPath
  const pathOnly = reqPath.split("?")[0] || reqPath
  // Full document navigations beat CF better than page.fetch for /embed HTML.
  if ((method === "GET" || method === "HEAD") && pathOnly.includes("/embed/")) {
    const resp = await apiPage.goto(url, { waitUntil: "domcontentloaded", timeout: 60000 })
    const status = resp ? resp.status() : 502
    const html = await apiPage.content()
    return {
      status,
      headers: { "content-type": "text/html; charset=utf-8" },
      body: Buffer.from(html, "utf8"),
    }
  }
  const result = await apiPage.evaluate(
    async ({ url, method, headers, bodyB64 }) => {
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
    },
    {
      url,
      method,
      headers: {
        accept: headers.accept || "*/*",
        ...(headers["content-type"] ? { "content-type": headers["content-type"] } : {}),
        "x-embed-parent": headers["x-embed-parent"] || "",
      },
      bodyB64: body && body.length ? body.toString("base64") : null,
    },
  )
  return {
    status: result.status,
    headers: { "content-type": result.contentType },
    body: Buffer.from(result.bodyB64, "base64"),
  }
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

    let up
    const preferChromium =
      !!chromiumMod &&
      (pathOnly.startsWith("/api/") ||
        pathOnly.includes("/embed/") ||
        /\/p-[a-f0-9]+\.js$/i.test(pathOnly))
    if (preferChromium) {
      try {
        up = await chromiumFetch(path, method, req.headers, body)
        // CF often 403s SOCKS curl; Chromium should win. If Chromium also
        // fails soft, fall through once.
        if (up.status >= 400 && (pathOnly.includes("/embed/") || pathOnly.startsWith("/api/"))) {
          const fallback = await upstreamRequest(path, method, req.headers, body)
          if (fallback.status < up.status) up = fallback
        }
      } catch {
        up = await upstreamRequest(path, method, req.headers, body)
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

    const ct = String(up.headers["content-type"] || "")
    const outHeaders = {
      "cache-control": "no-store",
      "access-control-allow-origin": "*",
    }
    for (const h of ["content-type", "location", "accept-ranges", "content-range"]) {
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
