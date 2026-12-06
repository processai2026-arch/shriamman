import { useState } from 'react'
import { toast } from 'sonner'
import { api, tokens } from '@/lib/api'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { BusyLabel } from '@/components/ui/loader'
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'

/** Change your own password. Other devices signed in to this account are signed out. */
export function ChangePassword({ onClose }: { onClose: () => void }) {
  const [f, setF] = useState({ current: '', next: '', again: '' })
  const [busy, setBusy] = useState(false)
  const mismatch = f.again !== '' && f.next !== f.again
  const save = async () => {
    setBusy(true)
    try {
      const r = await api<{ access: string; refresh: string }>('/auth/password', { body: { current: f.current, new: f.next } })
      tokens.set(r.access, r.refresh)
      toast.success('Password changed. Other devices have been signed out.')
      onClose()
    } catch (e: any) { toast.error(e.message) } finally { setBusy(false) }
  }
  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="max-w-sm">
        <DialogHeader><DialogTitle>Change password</DialogTitle></DialogHeader>
        <div className="space-y-3">
          <div className="space-y-1.5"><Label htmlFor="pw-cur">Current password</Label><Input id="pw-cur" type="password" autoComplete="current-password" value={f.current} onChange={(e) => setF({ ...f, current: e.target.value })} /></div>
          <div className="space-y-1.5"><Label htmlFor="pw-new">New password</Label><Input id="pw-new" type="password" autoComplete="new-password" value={f.next} onChange={(e) => setF({ ...f, next: e.target.value })} />
            <p className="text-[11px] text-muted-foreground">At least 10 characters.</p></div>
          <div className="space-y-1.5"><Label htmlFor="pw-again">New password again</Label><Input id="pw-again" type="password" autoComplete="new-password" value={f.again} onChange={(e) => setF({ ...f, again: e.target.value })} />
            {mismatch && <p className="text-[11px] text-red-700">The two new passwords do not match.</p>}</div>
        </div>
        <DialogFooter><Button variant="outline" onClick={onClose}>Cancel</Button>
          <Button onClick={save} disabled={busy || !f.current || f.next.length < 10 || f.next !== f.again}><BusyLabel busy={busy}>Change password</BusyLabel></Button></DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
