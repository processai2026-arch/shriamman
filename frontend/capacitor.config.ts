import type { CapacitorConfig } from '@capacitor/cli'

const isStaging = process.env.CAP_APP_ENV === 'staging'
const liveServerUrl = process.env.CAP_SERVER_URL?.trim() || (isStaging ? 'https://dallmill-test.kynetropo.com/agent' : '')

// Owner / Agent app for Android.
// - Staging (CAP_APP_ENV=staging): Live Web APK pointing to https://dallmill-test.kynetropo.com/agent so both
//   frontend UI and backend updates appear automatically on every staging deploy without reinstalling the APK.
// - Production (default): bundled web build inside the APK talking to VITE_API_URL (CORS_ORIGIN must allow https://localhost).
const config: CapacitorConfig = {
  appId: isStaging ? 'com.kynetropo.amman.staging' : 'com.kynetropo.amman',
  appName: isStaging ? 'Amman Agent Test' : 'Amman ERP',
  webDir: 'dist',
  server: liveServerUrl
    ? {
        url: liveServerUrl,
        cleartext: false,
        allowNavigation: [new URL(liveServerUrl).hostname],
      }
    : {
        androidScheme: 'https',
        hostname: 'localhost',
      },
  android: {
    allowMixedContent: false,
    captureInput: true,
    webContentsDebuggingEnabled: isStaging,
  },
  plugins: {
    SystemBars: {
      style: 'LIGHT',
      hidden: false,
      insetsHandling: 'native',
    },
  },
}

export default config
