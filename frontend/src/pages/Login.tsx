import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { Sparkles } from 'lucide-react'
import { useAuth } from '@/contexts/Auth'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { BusyLabel } from '@/components/ui/loader'

export default function Login() {
  const { login } = useAuth()
  const nav = useNavigate()
  const [l, setL] = useState('')
  const [p, setP] = useState('')
  const [err, setErr] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const submit = async (e: React.FormEvent) => {
    e.preventDefault(); setBusy(true); setErr(null)
    try { await login(l, p); nav('/') } catch (x: any) { setErr(x.message) } finally { setBusy(false) }
  }
  return (
    <div className="grid min-h-svh place-items-center bg-gradient-to-br from-surface-tint via-background to-secondary p-4">
      <form onSubmit={submit} className="w-full max-w-sm space-y-5 rounded-2xl border bg-card p-7 shadow-lg">
        <div className="flex items-center gap-3">
          <span className="grid h-11 w-11 place-items-center rounded-xl bg-primary text-lg font-bold text-white">A</span>
          <div><div className="font-semibold">Shri Amman Dhall Mill</div><div className="text-xs text-muted-foreground">ERP with Kynetropo Agent</div></div>
        </div>
        <div className="space-y-1.5"><Label htmlFor="login">Login</Label><Input id="login" autoComplete="username" value={l} onChange={(e) => setL(e.target.value)} autoFocus /></div>
        <div className="space-y-1.5"><Label htmlFor="pw">Password</Label><Input id="pw" type="password" autoComplete="current-password" value={p} onChange={(e) => setP(e.target.value)} /></div>
        {err && <p className="rounded-md bg-destructive/10 px-3 py-2 text-sm text-destructive">{err}</p>}
        <Button type="submit" className="w-full" disabled={busy || !l || !p}><BusyLabel busy={busy}>Sign in</BusyLabel></Button>
        <p className="flex items-center justify-center gap-1 text-[11px] text-muted-foreground"><Sparkles className="h-3 w-3" />Your personal secretary is waiting inside.</p>
      </form>
    </div>
  )
}
