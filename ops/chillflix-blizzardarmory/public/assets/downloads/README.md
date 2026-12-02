# HiddenArmory app packages

Built artifacts land here on the server (`*.apk`, `*.zip`, `*.AppImage`).

Generate locally:

```bash
# Android
cd apps/android && ./gradlew :app:assembleRelease
# sign, then copy to this folder as HiddenArmory-Android.apk

# Desktop
cd apps/desktop && npm ci
npx electron-builder --linux AppImage --x64
# Windows: zip dist/win-unpacked → HiddenArmory-Windows.zip
# macOS: npx electron-builder --mac zip --x64
```

Expected filenames (matched by `/apps`):

- `HiddenArmory-Android.apk`
- `HiddenArmory-Windows.zip`
- `HiddenArmory-macOS.zip`
- `HiddenArmory-Linux.AppImage`
