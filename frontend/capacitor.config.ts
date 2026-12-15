import type { CapacitorConfig } from '@capacitor/cli'

const isStaging = process.env.CAP_APP_ENV === 'staging'

// Owner / Agent app for Android. The web build is bundled inside the APK; it talks to the live API set at build time:
//   VITE_API_URL=https://<erp-domain>/api npm run android:sync
// The server's CORS_ORIGIN must include https://localhost (the app's own origin).
const config: CapacitorConfig = {
  appId: isStaging ? 'com.kynetropo.amman.staging' : 'com.kynetropo.amman',
  appName: isStaging ? 'Amman Agent Test' : 'Amman ERP',
  webDir: 'dist',
  server: {
    androidScheme: 'https',
    hostname: 'localhost',
  },
  android: {
    allowMixedContent: false,
    captureInput: true,
    webContentsDebuggingEnabled: isStaging,
  },
}

export default config
