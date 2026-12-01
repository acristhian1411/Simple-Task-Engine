/**
 * Helpers para el inspector de grabaciones (estilo Jam).
 *
 * La extensión guarda los registros "crudos": cada request del navegador llega
 * en varios eventos (request, request_headers, response_headers, completed/failed)
 * y además fetch/XHR se registran desde la página con sus cuerpos. Acá se unen
 * en una sola fila por request y se calcula en qué segundo del video ocurrió cada cosa.
 */

/** Convierte el timestamp de un registro (ISO o epoch en ms) a epoch en ms. */
export function entryTime(entry) {
  const value = entry?.timestamp;
  if (typeof value === "number") return value;
  if (typeof value === "string") {
    const parsed = Date.parse(value);
    return Number.isNaN(parsed) ? null : parsed;
  }
  return null;
}

/**
 * Momento (epoch ms) en que arrancó el video. Solo se usa para grabaciones
 * viejas que no traen `offset_ms` en cada registro.
 */
export function estimateStart(recording, consoleEntries = [], networkEntries = []) {
  // Grabaciones nuevas: cada registro trae offset_ms, así que el inicio sale exacto.
  const withOffset = [...consoleEntries, ...networkEntries].find(
    (entry) => typeof entry?.offset_ms === "number" && entryTime(entry) != null,
  );
  if (withOffset) return entryTime(withOffset) - withOffset.offset_ms;
  // Grabaciones viejas: la captura arranca junto con el video, así que el primer
  // registro es una buena referencia (finished_at es la hora de subida, llega tarde).
  const times = [...consoleEntries, ...networkEntries].map(entryTime).filter((time) => time != null);
  const finished = recording?.finished_at ? Date.parse(recording.finished_at) : NaN;
  const fromFinish = !Number.isNaN(finished) && recording?.duration_ms ? finished - recording.duration_ms : null;
  if (!times.length) return fromFinish;
  return fromFinish != null ? Math.min(fromFinish, Math.min(...times)) : Math.min(...times);
}

/** Devuelve una función que traduce un registro a "ms desde el inicio del video". */
export function offsetResolver(startMs, durationMs) {
  return (entry, fallbackTime = null) => {
    let offset = null;
    if (typeof entry?.offset_ms === "number") offset = entry.offset_ms;
    else {
      const time = fallbackTime ?? entryTime(entry);
      if (time != null && startMs != null) offset = time - startMs;
    }
    if (offset == null) return null;
    offset = Math.max(0, offset);
    return durationMs ? Math.min(offset, durationMs) : offset;
  };
}

export function formatOffset(ms) {
  if (ms == null || Number.isNaN(ms)) return "--:--";
  const total = Math.floor(ms / 1000);
  return `${String(Math.floor(total / 60)).padStart(2, "0")}:${String(total % 60).padStart(2, "0")}`;
}

function stringify(item) {
  if (typeof item === "string") return item;
  try {
    return JSON.stringify(item);
  } catch {
    return String(item);
  }
}

export function normalizeConsole(entries = [], resolveOffset) {
  return entries.map((entry, index) => ({
    id: index,
    level: entry.level || "log",
    text: Array.isArray(entry.message) ? entry.message.map(stringify).join(" ") : stringify(entry.message ?? ""),
    source: entry.filename
      ? `${entry.filename}${entry.line ? `:${entry.line}${entry.column ? `:${entry.column}` : ""}` : ""}`
      : entry.url || "",
    time: entryTime(entry),
    at: resolveOffset(entry),
    raw: entry,
  }));
}

// Tipos de webRequest (Chrome/Firefox) agrupados como en DevTools; el resto va a "Otros".
const typeCategories = {
  xmlhttprequest: "fetch",
  fetch: "fetch",
  xhr: "fetch",
  main_frame: "doc",
  sub_frame: "doc",
  script: "js",
  stylesheet: "css",
  image: "img",
  imageset: "img",
};

export const networkCategories = [
  { id: "all", label: "Todas" },
  { id: "fetch", label: "Fetch/XHR" },
  { id: "doc", label: "Doc" },
  { id: "js", label: "JS" },
  { id: "css", label: "CSS" },
  { id: "img", label: "Img" },
  { id: "other", label: "Otros" },
  { id: "errors", label: "Errores" },
];

function headerValue(headers, name) {
  return headers?.find((header) => header.name?.toLowerCase() === name)?.value ?? null;
}

function newRequest(id, entry) {
  return {
    id,
    url: entry.url || "",
    method: entry.method || null,
    type: entry.type || null,
    status: null,
    error: null,
    startTime: null,
    endTime: null,
    duration: null,
    requestHeaders: [],
    responseHeaders: [],
    requestBody: null,
    responseBody: null,
    sources: new Set(),
    hasPageData: false,
    offset: null,
  };
}

function applyBrowserEvent(request, entry) {
  const time = entryTime(entry);
  request.sources.add("browser");
  if (typeof entry.offset_ms === "number" && (request.offset == null || entry.event === "request")) {
    request.offset = entry.offset_ms;
  }
  request.url ||= entry.url || "";
  if (entry.method) request.method = entry.method;
  if (entry.type) request.type = entry.type;
  switch (entry.event) {
    case "request":
      request.startTime = time;
      if (entry.request_body != null) request.requestBody = entry.request_body;
      break;
    case "request_headers":
      request.requestHeaders = entry.headers || [];
      request.startTime ??= time;
      break;
    case "response_headers":
      request.responseHeaders = entry.headers || [];
      if (entry.status) request.status = entry.status;
      break;
    case "completed":
      request.endTime = time;
      if (entry.status) request.status = entry.status;
      if (entry.duration_ms != null) request.duration = entry.duration_ms;
      break;
    case "failed":
      request.endTime = time;
      request.error = entry.error || "Error de red";
      break;
    default:
      break;
  }
}

function applyPageEntry(request, entry) {
  request.sources.add(entry.source);
  if (request.offset == null && typeof entry.offset_ms === "number") {
    request.offset = Math.max(0, entry.offset_ms - (entry.duration_ms ?? 0));
  }
  request.hasPageData = true;
  request.method ||= entry.method || null;
  if (entry.status) request.status = entry.status;
  if (entry.error) request.error = entry.error;
  if (entry.request_body != null) request.requestBody = entry.request_body;
  if (entry.response_body != null) request.responseBody = entry.response_body;
  if (!request.requestHeaders.length && entry.request_headers?.length) request.requestHeaders = entry.request_headers;
  if (!request.requestHeaders.length && entry.headers?.length) request.requestHeaders = entry.headers;
  if (!request.responseHeaders.length && entry.response_headers?.length) request.responseHeaders = entry.response_headers;
  if (request.duration == null && entry.duration_ms != null) request.duration = entry.duration_ms;
}

/**
 * Agrupa los eventos de red en una fila por request.
 * @returns {Array} requests ordenadas por momento de inicio.
 */
export function buildRequests(entries = [], resolveOffset = () => null) {
  const requests = [];
  const byId = new Map();
  const legacyPending = new Map(); // eventos "request" viejos sin request_id, por URL
  const pageEntries = [];

  for (const entry of entries) {
    if (entry?.source !== "browser") {
      pageEntries.push(entry);
      continue;
    }
    let request = entry.request_id != null ? byId.get(entry.request_id) : null;
    // Una redirección reutiliza el mismo request_id con otra URL: va en su propia fila.
    if (request && entry.event === "request" && entry.url && entry.url !== request.url) {
      request = newRequest(entry.request_id, entry);
      requests.push(request);
      byId.set(entry.request_id, request);
    }
    if (!request && entry.event === "request" && entry.request_id == null) {
      request = newRequest(`legacy-${requests.length}`, entry);
      requests.push(request);
      const queue = legacyPending.get(entry.url) ?? [];
      queue.push(request);
      legacyPending.set(entry.url, queue);
    } else if (!request) {
      request = legacyPending.get(entry.url)?.shift() ?? null;
      if (!request) {
        request = newRequest(entry.request_id ?? `browser-${requests.length}`, entry);
        requests.push(request);
      }
      if (entry.request_id != null) byId.set(entry.request_id, request);
    }
    applyBrowserEvent(request, entry);
  }

  // fetch/XHR registrados desde la página: se unen con la request del navegador
  // equivalente (misma URL y método, terminada más cerca en el tiempo).
  for (const entry of pageEntries) {
    const time = entryTime(entry);
    const method = (entry.method || "GET").toUpperCase();
    let best = null;
    let bestDistance = Infinity;
    for (const request of requests) {
      if (request.hasPageData || request.url !== entry.url) continue;
      if (request.method && request.method.toUpperCase() !== method) continue;
      const reference = request.endTime ?? request.startTime;
      const distance = reference != null && time != null ? Math.abs(reference - time) : 0;
      if (distance < bestDistance && distance <= 10000) {
        best = request;
        bestDistance = distance;
      }
    }
    if (!best) {
      best = newRequest(`page-${requests.length}`, entry);
      best.type = entry.source;
      best.endTime = time;
      best.startTime = time != null && entry.duration_ms != null ? time - entry.duration_ms : time;
      requests.push(best);
    }
    applyPageEntry(best, entry);
  }

  return requests
    .map((request, index) => {
      const startTime = request.startTime ?? request.endTime;
      const duration = request.duration
        ?? (request.startTime != null && request.endTime != null ? Math.max(0, Math.round(request.endTime - request.startTime)) : null);
      const category = typeCategories[request.type] ?? (request.sources.has("fetch") || request.sources.has("xhr") ? "fetch" : "other");
      const size = Number(headerValue(request.responseHeaders, "content-length"));
      return {
        ...request,
        uid: index,
        sources: [...request.sources],
        method: (request.method || "GET").toUpperCase(),
        duration,
        startTime,
        category,
        failed: Boolean(request.error) || (request.status ?? 0) >= 400,
        tone: statusTone(request),
        size: Number.isFinite(size) && size > 0 ? size : null,
        contentType: headerValue(request.responseHeaders, "content-type"),
        name: requestName(request.url),
        at: request.offset != null ? resolveOffset({ offset_ms: request.offset }) : resolveOffset({ timestamp: startTime }, startTime),
      };
    })
    .sort((a, b) => (a.startTime ?? 0) - (b.startTime ?? 0));
}

/**
 * Tipo de respuesta según el código de estado, como en DevTools/Jam:
 * ok (2xx), redirect (3xx), client (4xx: 404, 422…), server (5xx) o error de red sin respuesta.
 */
export function statusTone(request) {
  const status = request?.status ?? 0;
  if (status >= 500) return "server";
  if (status >= 400) return "client";
  if (request?.error || !status) return request?.error ? "network" : "pending";
  if (status >= 300) return "redirect";
  return "ok";
}

export function requestName(url) {
  try {
    const parsed = new URL(url);
    const last = parsed.pathname.split("/").filter(Boolean).pop() || parsed.host;
    return `${last}${parsed.search}`;
  } catch {
    return url || "URL desconocida";
  }
}

export function formatBytes(bytes) {
  if (bytes == null) return "—";
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1048576) return `${(bytes / 1024).toFixed(1)} kB`;
  return `${(bytes / 1048576).toFixed(1)} MB`;
}

/** Cuerpo legible: JSON indentado si se puede, texto tal cual si no. */
export function prettyBody(body) {
  if (body == null || body === "") return "";
  if (typeof body !== "string") return JSON.stringify(body, null, 2);
  try {
    return JSON.stringify(JSON.parse(body), null, 2);
  } catch {
    return body;
  }
}

function shellQuote(value) {
  return `'${String(value).replace(/'/g, "'\\''")}'`;
}

/** Arma un comando cURL para reproducir la request (sin headers sensibles, ya redactados). */
export function toCurl(request) {
  const parts = [`curl ${shellQuote(request.url)}`];
  if (request.method && request.method !== "GET") parts.push(`-X ${request.method}`);
  for (const header of request.requestHeaders || []) {
    parts.push(`-H ${shellQuote(`${header.name}: ${header.value}`)}`);
  }
  if (request.requestBody != null && request.requestBody !== "") {
    const body = typeof request.requestBody === "string" ? request.requestBody : JSON.stringify(request.requestBody);
    parts.push(`--data-raw ${shellQuote(body)}`);
  }
  return parts.join(" \\\n  ");
}
