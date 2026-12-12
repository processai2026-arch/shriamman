import { useEffect } from 'react'
import { toast } from 'sonner'
import { api } from '@/lib/api'

/**
 * When the server gets a new release while this tab is open, offer a reload so the screens match it. The release ID
 * comes from the public health check, about once a minute and whenever the tab comes back into view.
 */
export function useNewVersionNotice() {
  useEffect(() => {
    let loaded: string | null | undefined
    let active = true
    const check = async () => {
      if (!active || document.hidden) return
      try {
        const { release } = await api<{ release: string | null }>('/health')
        if (loaded === undefined) { loaded = release; return }
        if (release && release !== loaded) {
          toast('A new version of the ERP is ready', {
            id: 'new-version', duration: Infinity,
            description: 'Reload to use the latest screens. Anything typed but not saved on this page will be cleared.',
            action: { label: 'Reload', onClick: () => window.location.reload() },
          })
        }
      } catch { /* Checked again on the next round. */ }
    }
    void check()
    const handle = window.setInterval(() => void check(), 60_000)
    document.addEventListener('visibilitychange', check)
    return () => {
      active = false
      window.clearInterval(handle)
      document.removeEventListener('visibilitychange', check)
    }
  }, [])
}
