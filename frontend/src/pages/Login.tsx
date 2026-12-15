import { useState } from 'react'
import { useLocation, useNavigate } from 'react-router-dom'
import { Lock, User, Eye, EyeOff } from 'lucide-react'
import { useAuth } from '@/contexts/Auth'
import { isNativeApp } from '@/lib/mobile'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Loader } from '@/components/ui/loader'
import { LoginShowcase } from '@/components/auth/LoginShowcase'
import { MillLogo } from '@/components/layout/MillLogo'

export default function Login() {
  const { login } = useAuth()
  const nav = useNavigate()
  const location = useLocation()
  const native = isNativeApp()
  const agentPath = location.pathname === '/agent'
  const [l, setL] = useState('')
  const [p, setP] = useState('')
  const [show, setShow] = useState(false)
  const [err, setErr] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const submit = async (e: React.FormEvent) => {
    e.preventDefault(); setBusy(true); setErr(null)
    try { await login(l, p); nav(native || agentPath ? '/agent' : '/') } catch (x: any) { setErr(x.message) } finally { setBusy(false) }
  }
  return (
    // Desktop: picture on the left, sign-in on the right. Phones keep the single centred card.
    <div className="min-h-[100dvh] lg:grid lg:grid-cols-[minmax(0,1.15fr)_minmax(0,1fr)]">
      <LoginShowcase className="hidden lg:flex" />
      <div className="flex min-h-[100dvh] items-center justify-center overflow-auto bg-gradient-to-br from-primary/10 via-background to-primary/5 p-4 pt-[env(safe-area-inset-top)] pb-[env(safe-area-inset-bottom)] lg:bg-none lg:bg-background lg:p-10">
        <div className="w-full max-w-md py-4">
          <Card className="shadow-2xl lg:border-0 lg:bg-transparent lg:shadow-none">
            <CardHeader className="space-y-4 pb-2 text-center">
              <MillLogo size={56} className="mx-auto block" />
              <div>
                <CardTitle className="text-xl font-semibold text-foreground">Sign in to Shri Amman Dhall Mill ERP</CardTitle>
                <CardDescription className="mt-1 text-muted-foreground">
                  {native ? 'Kynetropo Agent · Mobile Test' : 'Welcome back — Kynetropo Agent has your day ready.'}
                </CardDescription>
              </div>
            </CardHeader>
            <CardContent className="pt-4">
              <form onSubmit={submit} className="space-y-4" noValidate>
                <div className="space-y-2">
                  <Label htmlFor="login">Login</Label>
                  <div className="relative">
                    <User className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" aria-hidden />
                    <Input id="login" className="h-11 pl-9 text-base" placeholder="Your login" autoComplete="username" value={l} onChange={(e) => setL(e.target.value)} autoFocus />
                  </div>
                </div>
                <div className="space-y-2">
                  <Label htmlFor="pw">Password</Label>
                  <div className="relative">
                    <Lock className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" aria-hidden />
                    <Input id="pw" type={show ? 'text' : 'password'} className="h-11 pl-9 pr-11 text-base" placeholder="Password" autoComplete="current-password" value={p} onChange={(e) => setP(e.target.value)} />
                    <button type="button" onClick={() => setShow((v) => !v)} aria-label={show ? 'Hide password' : 'Show password'} className="absolute right-2 top-1/2 -translate-y-1/2 p-1.5 text-muted-foreground hover:text-foreground">
                      {show ? <EyeOff className="h-4 w-4" /> : <Eye className="h-4 w-4" />}
                    </button>
                  </div>
                </div>
                <Button type="submit" className="h-11 w-full text-base" disabled={busy || !l || !p}>{busy ? <><Loader /> Signing in…</> : 'Sign in'}</Button>
                {err && <p role="alert" className="text-center text-sm text-destructive">{err}</p>}
              </form>
            </CardContent>
          </Card>
          <p className="mt-4 text-center text-xs text-muted-foreground">Shri Amman Dhall Mill &copy; {new Date().getFullYear()} · Powered by Kynetropo</p>
        </div>
      </div>
    </div>
  )
}
