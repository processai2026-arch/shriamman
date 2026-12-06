import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
import App from './App'
import './index.css'
import './styles/agent.css'

createRoot(document.getElementById('root')!).render(<StrictMode><App /></StrictMode>)

// Installable owner app: the service worker runs in the production build only (dev keeps hot reload clean).
// Not inside the Android app (Capacitor): its files are already on the phone.
if (import.meta.env.PROD && 'serviceWorker' in navigator && !(window as any).Capacitor) {
  window.addEventListener('load', () => { navigator.serviceWorker.register('/sw.js').catch(() => { /* app works without it */ }) })
}
