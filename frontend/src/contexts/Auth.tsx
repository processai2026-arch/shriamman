import { createContext, useCallback, useContext, useEffect, useState, type ReactNode } from 'react'
import { api, tokens } from '@/lib/api'

export type Me = { id: number; name: string; login: string; role: string; company: { name: string; gstin: string; state_name: string } }
type Ctx = { me: Me | null; ready: boolean; login: (l: string, p: string) => Promise<void>; logout: () => void; seesMoney: boolean; isOwner: boolean; isQc: boolean }
const AuthCtx = createContext<Ctx>(null as unknown as Ctx)

export function AuthProvider({ children }: { children: ReactNode }) {
  const [me, setMe] = useState<Me | null>(null)
  const [ready, setReady] = useState(false)
  const loadMe = useCallback(async () => {
    if (!tokens.get()) { setMe(null); setReady(true); return }
    try { const m = await api<Me & { file_token?: string }>('/me'); tokens.setFile(m.file_token); setMe(m) } catch { setMe(null) } finally { setReady(true) }
  }, [])
  useEffect(() => {
    void loadMe()
    const off = () => setMe(null)
    window.addEventListener('auth-expired', off)
    return () => window.removeEventListener('auth-expired', off)
  }, [loadMe])
  const login = async (l: string, p: string) => {
    const r = await api<{ access: string; refresh: string }>('/auth/login', { body: { login: l, password: p } })
    tokens.set(r.access, r.refresh)
    await loadMe()
  }
  const logout = () => { tokens.clear(); setMe(null) }
  const role = me?.role ?? ''
  const isOwner = role === 'owner' || role === 'super_admin'
  const isQc = role === 'qc'
  return <AuthCtx.Provider value={{ me, ready, login, logout, isOwner, isQc, seesMoney: isOwner || role === 'manager' || role === 'accountant' }}>{children}</AuthCtx.Provider>
}
export const useAuth = () => useContext(AuthCtx)
