const api = globalThis.browser ?? chrome;
const params = new URLSearchParams(location.search);
const targetTabId = Number(params.get("tabId"));
const $ = (selector) => document.querySelector(selector);
const heading = $("#heading");
const targetLabel = $("#target");
const titleInput = $("#title");
const bugSelect = $("#bug");
const bugPanel = $("#newBug");
const newBugToggle = $("#newBugToggle");
const startButton = $("#start");
const stopButton = $("#stop");
const saveButton = $("#save");
const discardButton = $("#discard");
const openLink = $("#openLink");
const copyLinkButton = $("#copyLink");
const progress = $("#progress");
const preview = $("#preview");
const status = $("#status");
const includeMic = $("#includeMic");

let apiBase = "";
let extensionToken = "";
let appUrl = "";
let recorderPort = null;
let mediaRecorder = null;
let stream = null;
let microphoneStream = null;
let chunks = [];
let recordedBlob = null;
let previewUrl = "";
let captureLogs = { console: [], network: [] };
let recordedDurationMs = 0;
let uploading = false;
let captureStarted = false;
let heartbeat = null;
// Tramos en los que el video realmente estuvo grabando (sin pausas). Sirven para
// calcular la duración real y en qué segundo del video ocurrió cada log.
let segments = [];

function isRecording() {
  return mediaRecorder?.state === "recording" || mediaRecorder?.state === "paused";
}

function hasUnsavedRecording() {
  return isRecording() || Boolean(recordedBlob);
}

function handleControl(message) {
  if (message.type !== "recording:control") return;
  if (message.action === "stop") stopRecording();
  if (message.action === "pause" && mediaRecorder?.state === "recording") {
    mediaRecorder.pause();
    setStatus("Grabación pausada.");
  }
  if (message.action === "resume" && mediaRecorder?.state === "paused") {
    mediaRecorder.resume();
    setStatus("Grabando. Detén la grabación cuando hayas reproducido el problema.");
  }
  if (message.action === "mic" && stream?.getAudioTracks().length) {
    stream.getAudioTracks().forEach((track) => { track.enabled = Boolean(message.micEnabled); });
  }
}

// Canal con el service worker para recibir los controles de la barra flotante.
// Si el navegador reinicia el worker, el canal se corta: se vuelve a conectar.
function connectPort() {
  recorderPort = api.runtime.connect({ name: "recording-controls" });
  recorderPort.onMessage.addListener(handleControl);
  recorderPort.onDisconnect.addListener(() => {
    recorderPort = null;
    if (isRecording()) window.setTimeout(connectPort, 300);
  });
}
connectPort();

function startWorkerHeartbeat() {
  heartbeat = window.setInterval(() => {
    try { recorderPort?.postMessage({ type: "heartbeat" }); } catch {}
  }, 20000);
}

function stopWorkerHeartbeat() {
  if (heartbeat) window.clearInterval(heartbeat);
  heartbeat = null;
}

function setStatus(message, failed = false) {
  status.textContent = message;
  status.classList.toggle("error", failed);
}

function show(element, visible) {
  element.hidden = !visible;
}

function beginSegment() {
  segments.push({ start: Date.now(), end: null });
}

function endSegment() {
  const last = segments.at(-1);
  if (last && last.end == null) last.end = Date.now();
}

function recordedMs() {
  return segments.reduce((total, segment) => total + ((segment.end ?? Date.now()) - segment.start), 0);
}

function entryTime(entry) {
  if (typeof entry?.timestamp === "number") return entry.timestamp;
  const parsed = Date.parse(entry?.timestamp);
  return Number.isNaN(parsed) ? null : parsed;
}

// Momento del video (ms) en que ocurrió un registro, descontando las pausas.
function videoOffset(time) {
  if (time == null) return null;
  let total = 0;
  for (const segment of segments) {
    if (time <= segment.start) break;
    total += Math.min(time, segment.end ?? Date.now()) - segment.start;
  }
  return Math.max(0, Math.round(total));
}

function withOffsets(entries = []) {
  return entries.map((entry) => ({ ...entry, offset_ms: videoOffset(entryTime(entry)) }));
}

function parseResponse(statusCode, body) {
  let data;
  try {
    data = body ? JSON.parse(body) : {};
  } catch {
    if (statusCode === 413) {
      throw new Error("El servidor rechazó el video por tamaño (HTTP 413). Reconstruye/reinicia PHP y Nginx con los límites de carga de extension/README.md.");
    }
    throw new Error(`La API respondió HTTP ${statusCode} sin JSON. Revisa la URL y los logs del backend.`);
  }
  if (statusCode < 200 || statusCode >= 300) {
    const firstValidationError = data?.errors && Object.values(data.errors).flat()[0];
    throw new Error(data?.error || data?.message || firstValidationError || "Error de comunicación con Maius.");
  }
  return data;
}

async function request(path, options = {}) {
  const response = await fetch(`${apiBase}${path}`, {
    ...options,
    headers: {
      Accept: "application/json",
      Authorization: `Bearer ${extensionToken}`,
      ...options.headers,
    },
  });
  return parseResponse(response.status, await response.text());
}

// Igual que request(), pero con XHR para poder mostrar el progreso de subida.
function uploadForm(path, form, onProgress) {
  return new Promise((resolve, reject) => {
    const xhr = new XMLHttpRequest();
    xhr.open("POST", `${apiBase}${path}`);
    xhr.setRequestHeader("Accept", "application/json");
    xhr.setRequestHeader("Authorization", `Bearer ${extensionToken}`);
    xhr.upload.addEventListener("progress", (event) => {
      if (event.lengthComputable) onProgress(event.loaded / event.total);
    });
    xhr.addEventListener("load", () => {
      try { resolve(parseResponse(xhr.status, xhr.responseText)); } catch (error) { reject(error); }
    });
    xhr.addEventListener("error", () => reject(new Error("No se pudo conectar con la API. Revisa tu conexión.")));
    xhr.send(form);
  });
}

async function init() {
  const saved = await api.storage.local.get(["apiBase", "extensionToken"]);
  apiBase = (saved.apiBase || "").replace(/\/+$/, "");
  extensionToken = saved.extensionToken || "";
  if (!apiBase || !extensionToken || !Number.isInteger(targetTabId)) {
    setStatus("Configura la extensión y vuelve a iniciar desde la pestaña que quieres grabar.", true);
    startButton.disabled = true;
    return;
  }

  try {
    const [session, bugResponse, target] = await Promise.all([
      request("/extension/session"),
      request("/extension/bugs"),
      api.tabs.get(targetTabId),
    ]);
    appUrl = (session.data.app_url || "").replace(/\/+$/, "");
    targetLabel.textContent = `Grabando: ${target.title || target.url}`;
    titleInput.value = target.title ? `Problema en ${target.title}`.slice(0, 150) : "";
    for (const bug of bugResponse.data || []) {
      bugSelect.add(new Option(`#${bug.id} · ${bug.title}`, bug.id));
    }
    setStatus(`Sesión de ${session.data.name} activa. Capturaremos pantalla, consola y tráfico de esta pestaña.`);
  } catch (error) {
    setStatus(error.message, true);
    startButton.disabled = true;
  }
}

async function focusTab(tabId) {
  try {
    const tab = await api.tabs.update(tabId, { active: true });
    if (tab?.windowId != null) await api.windows.update(tab.windowId, { focused: true });
  } catch {}
}

async function focusSelf() {
  try {
    const tab = await api.tabs.getCurrent();
    if (tab?.id != null) await focusTab(tab.id);
  } catch {}
}

async function startRecording() {
  startButton.disabled = true;
  resetResult();
  try {
    // Por defecto se ofrece compartir una pestaña y se oculta esta misma (Chrome).
    stream = await navigator.mediaDevices.getDisplayMedia({
      video: { displaySurface: "browser", frameRate: 30 },
      audio: false,
      selfBrowserSurface: "exclude",
      surfaceSwitching: "include",
    });
    let micWarning = "";
    if (includeMic.checked) {
      try {
        microphoneStream = await navigator.mediaDevices.getUserMedia({ audio: true });
        microphoneStream.getAudioTracks().forEach((track) => stream.addTrack(track));
      } catch {
        micWarning = " No se pudo usar el micrófono: se graba sin audio.";
      }
    }
    const capture = await api.runtime.sendMessage({
      type: "capture:start",
      tabId: targetTabId,
      micAvailable: Boolean(stream.getAudioTracks().length),
    });
    if (!capture?.ok) throw new Error(capture?.error || "No se pudo activar la captura de consola y red.");
    captureStarted = true;
    startWorkerHeartbeat();
    const mimeType = ["video/webm;codecs=vp9", "video/webm;codecs=vp8", "video/webm"]
      .find((type) => MediaRecorder.isTypeSupported(type));
    mediaRecorder = new MediaRecorder(stream, mimeType ? { mimeType } : undefined);
    chunks = [];
    segments = [];
    mediaRecorder.addEventListener("dataavailable", (event) => {
      if (event.data.size) chunks.push(event.data);
    });
    mediaRecorder.addEventListener("pause", endSegment);
    mediaRecorder.addEventListener("resume", beginSegment);
    mediaRecorder.addEventListener("stop", finalizeRecording, { once: true });
    mediaRecorder.start(1000);
    beginSegment();
    show(startButton, false);
    show(stopButton, true);
    stopButton.disabled = false;
    includeMic.disabled = true;
    heading.textContent = "Grabando…";
    setStatus(`Grabando. Reproduce el problema y detén la grabación desde la barra flotante de la página.${micWarning}`);
    stream.getVideoTracks()[0].addEventListener("ended", () => {
      if (isRecording()) mediaRecorder.stop();
    }, { once: true });
    // Volver a la página que se está grabando para reproducir el bug.
    focusTab(targetTabId);
  } catch (error) {
    if (captureStarted) {
      await api.runtime.sendMessage({ type: "capture:finish", tabId: targetTabId }).catch(() => {});
      captureStarted = false;
    }
    stopWorkerHeartbeat();
    stream?.getTracks().forEach((track) => track.stop());
    microphoneStream?.getTracks().forEach((track) => track.stop());
    stream = null;
    microphoneStream = null;
    startButton.disabled = false;
    const cancelled = error?.name === "NotAllowedError";
    setStatus(cancelled ? "Se canceló la selección de pantalla." : (error.message || "No se pudo iniciar la captura."), !cancelled);
  }
}

async function finalizeRecording() {
  endSegment();
  await new Promise((resolve) => window.setTimeout(resolve, 200));
  const response = await api.runtime.sendMessage({ type: "capture:finish", tabId: targetTabId }).catch(() => null);
  captureStarted = false;
  stopWorkerHeartbeat();
  captureLogs = {
    console: withOffsets(response?.console || []),
    network: withOffsets(response?.network || []),
  };
  recordedDurationMs = recordedMs();
  recordedBlob = new Blob(chunks, { type: mediaRecorder?.mimeType || "video/webm" });
  stream?.getTracks().forEach((track) => track.stop());
  microphoneStream?.getTracks().forEach((track) => track.stop());
  stream = null;
  microphoneStream = null;
  mediaRecorder = null;
  includeMic.disabled = false;

  if (previewUrl) URL.revokeObjectURL(previewUrl);
  previewUrl = URL.createObjectURL(recordedBlob);
  preview.src = previewUrl;
  show(preview, true);
  show(stopButton, false);
  show(saveButton, true);
  show(discardButton, true);
  saveButton.disabled = false;
  heading.textContent = "Revisar grabación";
  const errors = captureLogs.console.filter((entry) => entry.level === "error").length;
  const failed = captureLogs.network.filter((entry) => entry.event === "failed" || entry.status >= 400).length;
  setStatus(`Grabación lista: ${captureLogs.console.length} mensajes de consola (${errors} errores) y ${captureLogs.network.length} eventos de red (${failed} con error). Revisa el título y el bug, y guárdala.`);
  focusSelf();
  titleInput.focus();
}

async function uploadRecording() {
  if (!recordedBlob || uploading) return;
  uploading = true;
  saveButton.disabled = true;
  discardButton.disabled = true;
  try {
    let bugId = bugSelect.value;
    if (!bugPanel.hidden) {
      const title = $("#bugTitle").value.trim();
      const description = $("#bugDescription").value.trim();
      if (!title || !description) throw new Error("Completa el título y la descripción del bug.");
      const created = await request("/extension/bugs", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ title, description, severity: $("#severity").value }),
      });
      bugId = created.data.id;
      bugSelect.add(new Option(`#${bugId} · ${title}`, bugId, true, true));
      toggleNewBug(false);
    }

    const form = new FormData();
    form.append("video", recordedBlob, `recording.${recordedBlob.type.includes("mp4") ? "mp4" : "webm"}`);
    if (titleInput.value.trim()) form.append("title", titleInput.value.trim());
    form.append("duration_ms", String(Math.round(recordedDurationMs)));
    if (bugId) form.append("bug_id", bugId);
    form.append("console_logs", JSON.stringify(captureLogs.console || []));
    form.append("network_logs", JSON.stringify(captureLogs.network || []));

    show(progress, true);
    progress.value = 0;
    setStatus("Subiendo grabación… 0%");
    const result = await uploadForm("/extension/recordings", form, (ratio) => {
      progress.value = Math.round(ratio * 100);
      setStatus(ratio < 1 ? `Subiendo grabación… ${progress.value}%` : "Procesando en el servidor…");
    });

    recordedBlob = null;
    chunks = [];
    show(saveButton, false);
    show(discardButton, false);
    show(progress, false);
    heading.textContent = "Grabación guardada";
    const id = result?.data?.id;
    if (appUrl && id) {
      openLink.href = `${appUrl}/recordings?id=${id}`;
      show(openLink, true);
      show(copyLinkButton, true);
    }
    startButton.textContent = "Grabar otra vez";
    startButton.disabled = false;
    show(startButton, true);
    setStatus("Guardado en Maius. Puedes abrirla, copiar el enlace o cerrar esta pestaña.");
  } catch (error) {
    show(progress, false);
    setStatus(`${error.message} La grabación se conserva en esta pestaña: corrige y vuelve a guardar.`, true);
    saveButton.textContent = "Reintentar guardado";
    saveButton.disabled = false;
  } finally {
    uploading = false;
    discardButton.disabled = false;
  }
}

function resetResult() {
  show(openLink, false);
  show(copyLinkButton, false);
  show(preview, false);
  preview.removeAttribute("src");
  if (previewUrl) URL.revokeObjectURL(previewUrl);
  previewUrl = "";
  saveButton.textContent = "Guardar en Maius";
}

function discardRecording() {
  if (!recordedBlob) return;
  if (!confirm("¿Descartar esta grabación? Se perderán el video y los registros.")) return;
  recordedBlob = null;
  chunks = [];
  captureLogs = { console: [], network: [] };
  resetResult();
  show(saveButton, false);
  show(discardButton, false);
  heading.textContent = "Grabar reporte";
  startButton.textContent = "Elegir pantalla y empezar";
  startButton.disabled = false;
  show(startButton, true);
  setStatus("Grabación descartada. Puedes grabar de nuevo.");
}

function toggleNewBug(visible) {
  bugPanel.hidden = !visible;
  newBugToggle.textContent = visible ? "Usar un bug existente" : "Crear bug nuevo";
  bugSelect.disabled = visible;
  if (visible) $("#bugTitle").focus();
}

function stopRecording() {
  stopButton.disabled = true;
  if (isRecording()) mediaRecorder.stop();
}

newBugToggle.addEventListener("click", () => toggleNewBug(bugPanel.hidden));
startButton.addEventListener("click", startRecording);
stopButton.addEventListener("click", stopRecording);
saveButton.addEventListener("click", uploadRecording);
discardButton.addEventListener("click", discardRecording);
copyLinkButton.addEventListener("click", async () => {
  try {
    await navigator.clipboard.writeText(openLink.href);
    copyLinkButton.textContent = "¡Enlace copiado!";
    window.setTimeout(() => { copyLinkButton.textContent = "Copiar enlace"; }, 1800);
  } catch {
    setStatus("No se pudo copiar el enlace.", true);
  }
});
window.addEventListener("beforeunload", (event) => {
  if (!hasUnsavedRecording()) return;
  event.preventDefault();
  event.returnValue = "";
});

init();
