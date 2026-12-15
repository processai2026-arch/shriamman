import { Capacitor } from '@capacitor/core'

const FULL_ERP_KEY = 'amman_mobile_erp_mode'

/** True when running inside the Capacitor APK or built in mobile-agent mode. */
export function isNativeApp(): boolean {
  try {
    if (Capacitor.isNativePlatform()) return true
  } catch {
    // Ignore if Capacitor bridge is unavailable.
  }
  return import.meta.env.VITE_APP_MODE === 'mobile-agent'
}

/** True when a mobile/APK user explicitly opted into the full ERP view. */
export function wantsFullErp(): boolean {
  try {
    const erp = new URLSearchParams(window.location.search).get('erp')
    if (erp === '1') return true
    if (erp === '0') return false
    return sessionStorage.getItem(FULL_ERP_KEY) === '1'
  } catch {
    return false
  }
}

/** Persist or clear the session flag that keeps an APK user inside the full ERP. */
export function setFullErpMode(on: boolean): void {
  try {
    if (on) sessionStorage.setItem(FULL_ERP_KEY, '1')
    else sessionStorage.removeItem(FULL_ERP_KEY)
  } catch {
    // Ignore storage errors in restricted contexts.
  }
}
