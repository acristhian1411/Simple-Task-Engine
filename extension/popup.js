const api = globalThis.browser ?? chrome;
const apiInput = document.querySelector("#api");
const tokenInput = document.querySelector("#token");
const status = document.querySelector("#status");
const connectButton = document.querySelector("#connect");
const startButton = document.querySelector("#start");
const startHint = document.querySelector("#startHint");
const activeSection = document.querySelector("#activeCapture");
let activeCapture = null;

async function loadSaved() {
  const { apiBase = "", extensionToken = "" } = await api.storage.local.get(["apiBase", "extensionToken"]);
  apiInput.value = apiBase;
  tokenInput.value = extensionToken;
  await loadActiveCapture();
  if (apiBase && extensionToken) await verify();
  else status.textContent = "Conecta la extensión desde la sección Grabaciones de Maius.";
}

// Si ya hay una grabación en curso, el popup ofrece detenerla en vez de iniciar otra.
async function loadActiveCapture() {
  const state = await api.runtime.sendMessage({ type: "capture:state" }).catch(() => null);
  activeCapture = state?.active ? state : null;
  activeSection.hidden = !activeCapture;
  startButton.hidden = Boolean(activeCapture);
  startHint.hidden = Boolean(activeCapture);
}

async function verify() {
  const apiBase = apiInput.value.trim().replace(/\/+$/, "");
  const extensionToken = tokenInput.value.trim();
  status.classList.remove("error");
  startButton.disabled = true;

  if (!apiBase || !extensionToken) {
    status.textContent = "Ingresa la URL de la API y el token.";
    return false;
  }

  status.textContent = "Verificando conexión…";
  try {
    const response = await fetch(`${apiBase}/extension/session`, {
      headers: { Authorization: `Bearer ${extensionToken}`, Accept: "application/json" },
    });
    const body = await response.json().catch(() => null);
    if (!response.ok) {
      throw new Error(response.status === 401 ? "Token inválido o revocado. Genera uno nuevo en Grabaciones." : (body?.error || "No se pudo validar la sesión."));
    }
    await api.storage.local.set({ apiBase, extensionToken });
    status.textContent = `Conectado como ${body.data.name}`;
    startButton.disabled = false;
    return true;
  } catch (error) {
    status.textContent = error instanceof TypeError
      ? "No se pudo conectar con la API. Revisa la URL (debe terminar en /api)."
      : (error.message || "Error de conexión.");
    status.classList.add("error");
    return false;
  }
}

async function focusTab(tabId) {
  const tab = await api.tabs.update(tabId, { active: true });
  if (tab?.windowId != null) await api.windows.update(tab.windowId, { focused: true });
}

connectButton.addEventListener("click", verify);
for (const input of [apiInput, tokenInput]) {
  input.addEventListener("keydown", (event) => {
    if (event.key === "Enter") verify();
  });
}

startButton.addEventListener("click", async () => {
  if (!(await verify())) return;
  const [tab] = await api.tabs.query({ active: true, currentWindow: true });
  if (!tab?.id || !/^https?:/.test(tab.url || "")) {
    status.textContent = "Abre primero la página que quieres grabar.";
    status.classList.add("error");
    return;
  }
  await api.tabs.create({
    url: `${api.runtime.getURL("recorder.html")}?tabId=${tab.id}`,
  });
  window.close();
});

document.querySelector("#stopActive").addEventListener("click", async () => {
  const result = await api.runtime.sendMessage({ type: "capture:stop" }).catch(() => null);
  if (activeCapture?.recorderTabId != null) await focusTab(activeCapture.recorderTabId).catch(() => {});
  if (!result?.ok) {
    status.textContent = "No se pudo detener desde aquí; usa el botón del grabador.";
    status.classList.add("error");
    return;
  }
  window.close();
});

document.querySelector("#openRecorder").addEventListener("click", async () => {
  if (activeCapture?.recorderTabId != null) await focusTab(activeCapture.recorderTabId).catch(() => {});
  window.close();
});

loadSaved();
