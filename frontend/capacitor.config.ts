import type { CapacitorConfig } from '@capacitor/cli'

// Owner app for Android. The web build is bundled inside the APK; it talks to the live API set at build time:
//   VITE_API_URL=https://<erp-domain>/api npm run android:sync
// The server's CORS_ORIGIN must include https://localhost (the app's own origin).
const config: CapacitorConfig = {
  appId: 'com.kynetropo.amman',
  appName: 'Amman ERP',
  webDir: 'dist',
  android: { allowMixedContent: false },
}

export default config
