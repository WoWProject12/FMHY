#!/usr/bin/env node
/**
 * Same-origin Vidrift embed proxy (WARP SOCKS upstream) with popup/ad kill.
 * nginx: /vidrift-proxy/ -> http://127.0.0.1:3041/
 */
import http from "node:http"
import { request as httpsRequest } from "node:https"
import { URL } from "node:url"
import { SocksProxyAgent } from "socks-proxy-agent"

const PORT = Number(process.env.VIDRIFT_PROXY_PORT || 3041)
const BIND = process.env.VIDRIFT_PROXY_BIND || "127.0.0.1"
const UPSTREAM = "https://embed.vidrift.net"
const SOCKS = process.env.VIDRIFT_SOCKS || "socks5h://127.0.0.1:40000"
const PREFIX = "/vidrift-proxy"
const agent = new SocksProxyAgent(SOCKS)

const ADBLOCK = `<script data-cf-vidrift-adblock="1">(function(){
try{Object.defineProperty(window,"open",{configurable:!1,writable:!1,value:function(){return null}})}catch(e){try{window.open=function(){return null}}catch(e2){}}
try{window.showModalDialog=function(){return null}}catch(e){}
var re=/doubleclick|googlesyndication|googleadservices|exoclick|propeller|popads|adsterra|juicyads|clickadu|galaksion|hilltopads|monetag|pubfuture|tsyndicate|adnxs|imasdk\\.googleapis|trafficjunky|adnami|popunder|ad-provider|adsco\\.re|routechimp|onclicka|richads|adk2|popcash|adskeeper|mgid|outbrain|taboola|vidrift\\.in\\/ad|streamrip\\.fun\\/ad/i;
function bad(u){try{return re.test(String(u||""))}catch(e){return!1}}
var F=window.fetch;window.fetch=function(i,n){var u=typeof i==="string"?i:(i&&i.url)||"";return bad(u)?Promise.reject(new Error("ad-blocked")):F.apply(this,arguments)};
var X=XMLHttpRequest.prototype.open;XMLHttpRequest.prototype.open=function(m,u){if(bad(u)){this.__cfBlocked=1;u="about:blank"}return X.apply(this,arguments)};
var A=Element.prototype.appendChild;Element.prototype.appendChild=function(n){if(n&&(n.tagName==="SCRIPT"||n.tagName==="IFRAME"||n.tagName==="IMG")&&bad(n.src||n.href))return n;return A.apply(this,arguments)};
var sa=Element.prototype.setAttribute;Element.prototype.setAttribute=function(n,v){if((n==="src"||n==="href")&&bad(v)){return}return sa.apply(this,arguments)};
document.addEventListener("click",function(e){var a=e.target&&e.target.closest&&e.target.closest("a");if(!a)return;if(a.target==="_blank"||bad(a.href)){e.preventDefault();e.stopPropagation()}},!0);
new MutationObserver(function(muts){muts.forEach(function(m){m.addedNodes&&m.addedNodes.forEach(function(n){if(!n||!n.tagName)return;if((n.tagName==="SCRIPT"||n.tagName==="IFRAME")&&bad(n.src)){try{n.remove()}catch(e){}}})})}).observe(document.documentElement,{childList:!0,subtree:!0});
})();</script>`

function patchPlayerJs(body) {
  let s = body
  // Kill monetization popups first.
  s = s.replace(/window\.open\(/g, "(function(){return null;})(")
  // Force popup gate open (probe always fails once open is stubbed).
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
  return s
}

function rewriteHtml(html) {
  let s = html
  s = s.replace(/(src|href)=(["'])\//g, `$1=$2${PREFIX}/`)
  s = s.replace(/https:\/\/embed\.vidrift\.net\//g, `${PREFIX}/`)
  if (s.includes("</head>")) s = s.replace("</head>", `${ADBLOCK}</head>`)
  else if (s.includes("<head>")) s = s.replace("<head>", `<head>${ADBLOCK}`)
  else s = ADBLOCK + s
  return s
}

function rewriteJs(js, path) {
  let s = js
  if (/\/p-[a-f0-9]+\.js$/i.test(path) || s.includes("gateBlock") || s.includes("popupsAllowed")) {
    s = patchPlayerJs(s)
  }
  s = s.replace(/https:\/\/embed\.vidrift\.net/g, "")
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
            "Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/120.0.0.0 Mobile Safari/537.36",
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
    const up = await upstreamRequest(path, method, req.headers, body)

    const ct = String(up.headers["content-type"] || "")
    const outHeaders = {
      "cache-control": "no-store",
      "access-control-allow-origin": "*",
    }
    for (const h of ["content-type", "location", "accept-ranges", "content-range"]) {
      if (up.headers[h]) outHeaders[h] = up.headers[h]
    }

    let out = up.body
    if (ct.includes("text/html")) {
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
  console.log(`[vidrift-adblock-proxy] ${BIND}:${PORT} socks=${SOCKS} upstream=${UPSTREAM}`)
})
