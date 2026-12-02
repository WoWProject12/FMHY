const { app, BrowserWindow, shell, Menu } = require("electron");
const path = require("path");

const START_URL =
  process.env.HA_START_URL || "https://www.chillflix.lol/blizzardarmory/";

function createWindow() {
  const win = new BrowserWindow({
    width: 1280,
    height: 860,
    minWidth: 390,
    minHeight: 640,
    backgroundColor: "#050403",
    title: "HiddenArmory",
    autoHideMenuBar: true,
    webPreferences: {
      preload: path.join(__dirname, "preload.js"),
      contextIsolation: true,
      nodeIntegration: false,
      sandbox: true,
    },
    icon: path.join(__dirname, "icon.png"),
  });

  win.loadURL(START_URL, {
    userAgent:
      win.webContents.getUserAgent().replace(/Electron\/\S+\s*/, "") +
      " HiddenArmoryDesktop/1.0",
  });

  win.webContents.setWindowOpenHandler(({ url }) => {
    shell.openExternal(url);
    return { action: "deny" };
  });
}

app.whenReady().then(() => {
  Menu.setApplicationMenu(null);
  createWindow();
  app.on("activate", () => {
    if (BrowserWindow.getAllWindows().length === 0) createWindow();
  });
});

app.on("window-all-closed", () => {
  if (process.platform !== "darwin") app.quit();
});
