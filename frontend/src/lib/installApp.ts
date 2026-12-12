import { useEffect, useState } from 'react'

type InstallPrompt = Event & { prompt: () => Promise<void>; userChoice: Promise<{ outcome: 'accepted' | 'dismissed' }> }

// The browser offers installation once, often before React has mounted, so the offer is kept from page load.
let offer: InstallPrompt | null = null
const listeners = new Set<() => void>()
if (typeof window !== 'undefined') {
  window.addEventListener('beforeinstallprompt', (e) => { e.preventDefault(); offer = e as InstallPrompt; listeners.forEach((l) => l()) })
  window.addEventListener('appinstalled', () => { offer = null; listeners.forEach((l) => l()) })
}

/** Whether the browser offers to install the app on this device, and the call that shows its prompt. */
export function useInstallApp() {
  const [canInstall, setCanInstall] = useState(!!offer)
  useEffect(() => {
    const l = () => setCanInstall(!!offer)
    listeners.add(l)
    return () => { listeners.delete(l) }
  }, [])
  const install = async () => {
    if (!offer) return false
    await offer.prompt()
    const { outcome } = await offer.userChoice
    offer = null
    listeners.forEach((l) => l())
    return outcome === 'accepted'
  }
  return { canInstall, install }
}
