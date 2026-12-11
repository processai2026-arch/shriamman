import { useCallback, useEffect, useRef, useState } from 'react'
import { api } from './api'

const AGENT_RECORD_CHANGED = 'amman-agent-record-changed'

export function refreshAfterAgentSave() {
  window.dispatchEvent(new Event(AGENT_RECORD_CHANGED))
}

/** GET a path; reload() re-fetches. `path` null = do nothing. */
export function useApi<T = any>(path: string | null) {
  const [data, setData] = useState<T | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [loading, setLoading] = useState(!!path)
  const seq = useRef(0)
  const load = useCallback(async () => {
    if (!path) return
    const n = ++seq.current
    setLoading(true)
    try {
      const d = await api<T>(path)
      if (n === seq.current) { setData(d); setError(null) }
    } catch (e: any) {
      if (n === seq.current) setError(e.message)
    } finally {
      if (n === seq.current) setLoading(false)
    }
  }, [path])
  useEffect(() => {
    const refresh = () => { void load() }
    refresh()
    window.addEventListener(AGENT_RECORD_CHANGED, refresh)
    return () => {
      window.removeEventListener(AGENT_RECORD_CHANGED, refresh)
      ++seq.current
    }
  }, [load])
  return { data, error, loading, reload: load, setData }
}
