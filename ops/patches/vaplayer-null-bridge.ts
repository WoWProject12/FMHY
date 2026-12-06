/**
 * Origin-null srcdoc bridge for VAPlayer CDN HLS.
 * When chillflix Origin is missing from CDN ACAO, a sandboxed iframe
 * (Origin: null) can still read bodies if the CDN allows ACAO null / *.
 */

export type VaBridgeFetchResult = {
  ok: boolean
  status: number
  data?: ArrayBuffer
  text?: string
  error?: string
}

type Pending = {
  resolve: (value: VaBridgeFetchResult) => void
  responseType: "text" | "arraybuffer"
  timer: number
}

let bridgeFrame: HTMLIFrameElement | null = null
let bridgeReady = false
let reqSeq = 0
const pending = new Map<string, Pending>()

function ensureBridge(): HTMLIFrameElement | null {
  if (typeof document === "undefined") return null
  if (bridgeFrame && bridgeFrame.isConnected) return bridgeFrame

  const iframe = document.createElement("iframe")
  iframe.setAttribute("sandbox", "allow-scripts")
  iframe.setAttribute("aria-hidden", "true")
  iframe.style.cssText =
    "position:fixed;left:-99999px;top:0;width:1px;height:1px;opacity:0;pointer-events:none;border:0"
  iframe.srcdoc = `<!doctype html><script>
(function () {
  function b64ToBuf(b64) {
    var bin = atob(b64);
    var len = bin.length;
    var bytes = new Uint8Array(len);
    for (var i = 0; i < len; i++) bytes[i] = bin.charCodeAt(i);
    return bytes.buffer;
  }
  window.addEventListener("message", async function (ev) {
    var msg = ev.data;
    if (!msg || msg.source !== "va-null-bridge-host") return;
    var requestId = msg.requestId;
    var url = msg.url;
    var responseType = msg.responseType || "arraybuffer";
    try {
      var res = await fetch(url, { credentials: "omit", cache: "no-store" });
      if (responseType === "text") {
        var text = await res.text();
        parent.postMessage({
          source: "va-null-bridge",
          requestId: requestId,
          ok: res.ok,
          status: res.status,
          text: text
        }, "*");
      } else {
        var buf = await res.arrayBuffer();
        var bytes = new Uint8Array(buf);
        var chunk = 0x8000;
        var binary = "";
        for (var i = 0; i < bytes.length; i += chunk) {
          binary += String.fromCharCode.apply(null, bytes.subarray(i, i + chunk));
        }
        parent.postMessage({
          source: "va-null-bridge",
          requestId: requestId,
          ok: res.ok,
          status: res.status,
          b64: btoa(binary)
        }, "*");
      }
    } catch (e) {
      parent.postMessage({
        source: "va-null-bridge",
        requestId: requestId,
        ok: false,
        status: 0,
        error: String(e && e.message || e)
      }, "*");
    }
  });
  parent.postMessage({ source: "va-null-bridge", ready: true }, "*");
})();
<\/script>`

  const onMessage = (event: MessageEvent) => {
    const data = event.data as {
      source?: string
      ready?: boolean
      requestId?: string
      ok?: boolean
      status?: number
      text?: string
      b64?: string
      error?: string
    }
    if (!data || data.source !== "va-null-bridge") return
    if (data.ready) {
      bridgeReady = true
      return
    }
    if (!data.requestId) return
    const entry = pending.get(data.requestId)
    if (!entry) return
    pending.delete(data.requestId)
    window.clearTimeout(entry.timer)
    if (!data.ok) {
      entry.resolve({
        ok: false,
        status: Number(data.status) || 0,
        error: String(data.error || "bridge fetch failed"),
      })
      return
    }
    if (entry.responseType === "text") {
      entry.resolve({
        ok: true,
        status: Number(data.status) || 200,
        text: String(data.text || ""),
      })
      return
    }
    try {
      const bin = atob(String(data.b64 || ""))
      const bytes = new Uint8Array(bin.length)
      for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i)
      entry.resolve({
        ok: true,
        status: Number(data.status) || 200,
        data: bytes.buffer,
      })
    } catch (error) {
      entry.resolve({
        ok: false,
        status: 0,
        error: error instanceof Error ? error.message : String(error),
      })
    }
  }
  window.addEventListener("message", onMessage)
  document.documentElement.appendChild(iframe)
  bridgeFrame = iframe
  bridgeReady = false
  return iframe
}

export function fetchVaCdnViaNullBridge(
  url: string,
  responseType: "text" | "arraybuffer" = "arraybuffer",
  timeoutMs = 20_000
): Promise<VaBridgeFetchResult> {
  if (typeof window === "undefined" || typeof document === "undefined") {
    return Promise.resolve({ ok: false, status: 0, error: "no document" })
  }
  const iframe = ensureBridge()
  if (!iframe?.contentWindow) {
    return Promise.resolve({ ok: false, status: 0, error: "bridge missing" })
  }

  const requestId = `va-${Date.now()}-${++reqSeq}`
  return new Promise((resolve) => {
    const timer = window.setTimeout(() => {
      pending.delete(requestId)
      resolve({ ok: false, status: 0, error: "bridge timeout" })
    }, timeoutMs)
    pending.set(requestId, { resolve, responseType, timer })

    const send = () => {
      iframe.contentWindow?.postMessage(
        {
          source: "va-null-bridge-host",
          requestId,
          url,
          responseType,
        },
        "*"
      )
    }
    if (bridgeReady) send()
    else window.setTimeout(send, 50)
  })
}
