import { useCallback, useEffect, useRef, useState } from 'react'
import { api } from './api'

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
  useEffect(() => { void load() }, [load])
  return { data, error, loading, reload: load, setData }
}
