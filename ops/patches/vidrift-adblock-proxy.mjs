#!/usr/bin/env node
/**
 * Same-origin Vidrift embed proxy (WARP SOCKS + Chromium for /api).
 * Strips partner ad/popunder scripts and stubs window.open.
 * nginx: /vidrift-proxy/ -> http://127.0.0.1:3041/
 */
import http from "node:http"
import { request as httpsRequest } from "node:https"
import { URL } from "node:url"
import { createRequire } from "node:module"
import { SocksProxyAgent } from "socks-proxy-agent"

const require = createRequire(import.meta.url)
const PORT = Number(process.env.VIDRIFT_PROXY_PORT || 3041)
const BIND = process.env.VIDRIFT_PROXY_BIND || "127.0.0.1"
const UPSTREAM = "https://embed.vidrift.net"
const SOCKS = process.env.VIDRIFT_SOCKS || "socks5h://127.0.0.1:40000"
const PREFIX = "/vidrift-proxy"
const CHROME =
  process.env.CHROMIUM_PATH ||
  process.env.PUPPETEER_EXECUTABLE_PATH ||
  "/usr/bin/chromium-browser"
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

const AD_HOST_RE =
  /overawehoggler|doubleclick|googlesyndication|googleadservices|exoclick|propeller|popads|adsterra|juicyads|clickadu|galaksion|hilltopads|monetag|pubfuture|tsyndicate|adnxs|imasdk\.googleapis|trafficjunky|adnami|popunder|ad-provider|adsco\.re|routechimp|onclicka|richads|adk2|popcash|adskeeper|mgid|outbrain|taboola|vidrift\.in\/ad|streamrip\.fun\/ad|ch\.[a-z0-9-]+\.(rest|top|click|site|online|xyz)/i

const ALLOW_SCRIPT_RE =
  /\/vidrift-proxy\/|fonts\.googleapis|fonts\.gstatic|gstatic\.com\/cv\/js\/sender|cdn-cgi\/challenge-platform/i

const TITLE_MASK_CSS = `<style data-cf-vidrift-title-mask="1">
#lbName,.lb-name,#lbMeta,.lb-meta,.lb-title,.title-main,.title-eyebrow,.top-bar .title-main,.top-bar .title-eyebrow{opacity:0!important;color:transparent!important;text-shadow:none!important}
.lb-title{position:relative!important;min-width:12rem!important;min-height:2.75rem!important;background:#000!important}
.lb-title:after{content:"";position:absolute;inset:-.25rem 0 -.25rem -.25rem;background:#000;z-index:1;pointer-events:none}
#labeledBar .lb-back{position:relative;z-index:2}
</style>`

const ADBLOCK = `${TITLE_MASK_CSS}<script data-cf-vidrift-adblock="1">(function(){
try{Object.defineProperty(window,"open",{configurable:!1,writable:!1,value:function(){return null}})}catch(e){try{window.open=function(){return null}}catch(e2){}}
try{window.showModalDialog=function(){return null}}catch(e){}
/* Keep clearing partner title/year that paints under Back */
function wipeTitle(){try{['lbName','lbMeta'].forEach(function(id){var el=document.getElementById(id);if(el){el.textContent='';el.innerHTML=''}});document.querySelectorAll('.title-main,.title-eyebrow').forEach(function(el){el.textContent=''})}catch(e){}}
wipeTitle();document.addEventListener('DOMContentLoaded',wipeTitle);setInterval(wipeTitle,500);
var re=${AD_HOST_RE};
function bad(u){try{u=String(u||"");if(!u)return!1;if(u.indexOf("/vidrift-proxy/")===0||u.indexOf("/api/")===0)return!1;return re.test(u)}catch(e){return!1}}
function fixApi(u){try{u=String(u||"");if(!u)return u;if(u.indexOf("/vidrift-proxy/")===0)return u;if(u.indexOf("/api/")===0)return "/vidrift-proxy"+u;var x=new URL(u,location.href);if(x.pathname.indexOf("/api/")===0)return "/vidrift-proxy"+x.pathname+x.search+x.hash;return u}catch(e){return u}}
var F=window.fetch;window.fetch=function(i,n){try{if(typeof i==="string"){if(bad(i))return Promise.reject(new Error("ad-blocked"));i=fixApi(i)}else if(i&&typeof i.url==="string"){if(bad(i.url))return Promise.reject(new Error("ad-blocked"));var u=fixApi(i.url);if(u!==i.url)i=new Request(u,i)}}catch(e){}return F.apply(this,arguments)};
var X=XMLHttpRequest.prototype.open;XMLHttpRequest.prototype.open=function(m,u){try{if(bad(u)){this.__cfBlocked=1;u="about:blank"}else{arguments[1]=fixApi(u)}}catch(e){}return X.apply(this,arguments)};
var A=Element.prototype.appendChild;Element.prototype.appendChild=function(n){if(n&&(n.tagName==="SCRIPT"||n.tagName==="IFRAME"||n.tagName==="IMG")&&bad(n.src||n.href))return n;return A.apply(this,arguments)};
var sa=Element.prototype.setAttribute;Element.prototype.setAttribute=function(n,v){if((n==="src"||n==="href")&&typeof v==="string"){if(bad(v))return;v=fixApi(v)}return sa.call(this,n,v)};
document.addEventListener("click",function(e){var a=e.target&&e.target.closest&&e.target.closest("a");if(!a)return;if(a.target==="_blank"||bad(a.href)){e.preventDefault();e.stopPropagation()}},!0);
new MutationObserver(function(muts){muts.forEach(function(m){m.addedNodes&&m.addedNodes.forEach(function(n){if(!n||!n.tagName)return;if((n.tagName==="SCRIPT"||n.tagName==="IFRAME")&&bad(n.src)){try{n.remove()}catch(e){}}})})}).observe(document.documentElement,{childList:!0,subtree:!0});
})();</script>`

function patchPlayerJs(body) {
  let s = body
  s = s.replace(/window\.open\(/g, "(function(){return null;})(")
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
  // Keep API calls on the proxy prefix.
  s = s.replace(/(['"`])\/api\//g, `$1${PREFIX}/api/`)
  return s
}

function rewriteHtml(html) {
  let s = html
  // Drop partner ad/popunder scripts entirely (allowlist only).
  s = s.replace(/<script\b[^>]*\bsrc=["']([^"']+)["'][^>]*>\s*<\/script>/gi, (full, src) => {
    if (ALLOW_SCRIPT_RE.test(src) || src.startsWith("/") || src.startsWith(PREFIX)) return full
    if (AD_HOST_RE.test(src)) return "<!-- cf-stripped-ad-script -->"
    // Unknown third-party script tags are treated as ads/popunders.
    if (/^https?:\/\//i.test(src)) return "<!-- cf-stripped-third-party-script -->"
    return full
  })
  // Relative assets → proxy
  s = s.replace(/(src|href)=(["'])\//g, `$1=$2${PREFIX}/`)
  s = s.replace(/https:\/\/embed\.vidrift\.net\//g, `${PREFIX}/`)
  // Adblock first in <head>
  if (s.includes("<head>")) s = s.replace("<head>", `<head>${ADBLOCK}`)
  else if (s.includes("<head ")) s = s.replace(/<head\b/, (m) => `${m}>${ADBLOCK}<X-cf-head`)
  else s = ADBLOCK + s
  return s
}

function rewriteJs(js, path) {
  let s = js
  if (/\/p-[a-f0-9]+\.js$/i.test(path) || s.includes("gateBlock") || s.includes("popupsAllowed")) {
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
    let path = req.url || "/"
    if (path.startsWith(PREFIX)) path = path.slice(PREFIX.length) || "/"
    if (!path.startsWith("/")) path = "/" + path

    const method = req.method || "GET"
    const chunks = []
    if (method !== "GET" && method !== "HEAD") {
      for await (const c of req) chunks.push(c)
    }
    const body = chunks.length ? Buffer.concat(chunks) : undefined

    let up
    if (path.startsWith("/api/") && chromiumMod) {
      try {
        up = await chromiumFetch(path, method, req.headers, body)
      } catch (err) {
        // Fall back to socks; may 403 on CF.
        up = await upstreamRequest(path, method, req.headers, body)
      }
    } else {
      up = await upstreamRequest(path, method, req.headers, body)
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
    if (ct.includes("text/html") || (path.includes("/embed/") && out.slice(0, 32).toString("utf8").includes("<!DOCTYPE"))) {
      out = Buffer.from(rewriteHtml(out.toString("utf8")), "utf8")
      outHeaders["content-type"] = "text/html; charset=utf-8"
    } else if (ct.includes("javascript") || path.endsWith(".js") || /\/p-[a-f0-9]+\.js(?:\?|$)/i.test(path)) {
      out = Buffer.from(rewriteJs(out.toString("utf8"), path), "utf8")
      outHeaders["content-type"] = "application/javascript; charset=utf-8"
    }

    outHeaders["content-length"] = String(out.length)
    res.writeHead(up.status, outHeaders)
    res.end(out)
  } catch (err) {
    const msg = err instanceof Error ? err.message : String(err)
    res.writeHead(502, { "content-type": "text/plain; charset=utf-8", "cache-control": "no-store" })
    res.end("vidrift-proxy error: " + msg)
  }
})

server.listen(PORT, BIND, () => {
  console.log(
    `[vidrift-adblock-proxy] ${BIND}:${PORT} socks=${SOCKS} chromium=${!!chromiumMod} upstream=${UPSTREAM}`,
  )
})
