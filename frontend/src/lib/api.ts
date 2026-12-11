/** API client: /api is proxied to the PHP backend. Tokens live in localStorage; a 401 tries one refresh. */
const BASE = import.meta.env.VITE_API_URL ?? '/api'
const AK = 'amman_access', RK = 'amman_refresh', FK = 'amman_file'

export class ApiError extends Error {
  status: number
  extra?: unknown
  constructor(message: string, status: number, extra?: unknown) { super(message); this.status = status; this.extra = extra }
}

export const tokens = {
  get: () => localStorage.getItem(AK),
  set: (a: string, r?: string) => { localStorage.setItem(AK, a); if (r) localStorage.setItem(RK, r) },
  clear: () => { localStorage.removeItem(AK); localStorage.removeItem(RK); localStorage.removeItem(FK); window.dispatchEvent(new Event('auth-expired')) },
  /** Document-only token for links and <img> (the server accepts nothing else from a URL). */
  setFile: (f: string | undefined) => { if (f) localStorage.setItem(FK, f) },
}

let refreshing: Promise<boolean> | null = null
async function refresh(): Promise<boolean> {
  const r = localStorage.getItem(RK)
  if (!r) return false
  refreshing ??= fetch(`${BASE}/auth/refresh`, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ refresh: r }) })
    .then(async (res) => {
      if (!res.ok) return false
      const j = await res.json()
      tokens.set(j.data.access, j.data.refresh)
      return true
    })
    .catch(() => false)
    .finally(() => { setTimeout(() => { refreshing = null }, 0) })
  return refreshing
}

export async function api<T = any>(path: string, opts: { method?: string; body?: unknown; form?: FormData; retry?: boolean; keepalive?: boolean; signal?: AbortSignal } = {}): Promise<T> {
  const headers: Record<string, string> = {}
  const t = tokens.get()
  if (t) headers.Authorization = `Bearer ${t}`
  if (opts.body !== undefined) headers['Content-Type'] = 'application/json'
  const res = await fetch(`${BASE}${path}`, {
    method: opts.method ?? (opts.body !== undefined || opts.form ? 'POST' : 'GET'),
    headers,
    body: opts.form ?? (opts.body !== undefined ? JSON.stringify(opts.body) : undefined),
    keepalive: opts.keepalive,
    signal: opts.signal,
  })
  if (res.status === 401 && opts.retry !== false && path !== '/auth/login') {
    if (await refresh()) return api<T>(path, { ...opts, retry: false })
    tokens.clear()
  }
  let json: any = null
  try { json = await res.json() } catch { /* empty body */ }
  if (!res.ok || json?.success === false) throw new ApiError(json?.message ?? `Request failed (${res.status})`, res.status, json?.extra)
  if (json === null) throw new ApiError('The server sent an unreadable answer. Try again.', 502)
  return (json?.data ?? json) as T
}

export const fileUrl = (docId: number) => `${BASE}/documents/${docId}/file?access_token=${encodeURIComponent(localStorage.getItem(FK) ?? '')}`

/** Download a file from the API with the signed-in token (exports). */
export async function download(path: string, fallbackName: string): Promise<void> {
  const res = await fetch(`${BASE}${path}`, { headers: { Authorization: `Bearer ${tokens.get() ?? ''}` } })
  if (!res.ok) {
    let msg = `Download failed (${res.status})`
    try { msg = (await res.json()).message ?? msg } catch { /* not json */ }
    throw new ApiError(msg, res.status)
  }
  const name = /filename="([^"]+)"/.exec(res.headers.get('Content-Disposition') ?? '')?.[1] ?? fallbackName
  const url = URL.createObjectURL(await res.blob())
  const a = document.createElement('a')
  a.href = url; a.download = name; document.body.appendChild(a); a.click(); a.remove()
  setTimeout(() => URL.revokeObjectURL(url), 2000)
}
