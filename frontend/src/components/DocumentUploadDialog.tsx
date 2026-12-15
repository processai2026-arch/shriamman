import { useRef, useState, type ChangeEvent } from 'react'
import { Camera, Paperclip, X } from 'lucide-react'
import { useAuth } from '@/contexts/Auth'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { Choice, ErrorBox } from '@/components/page'
import { Button } from '@/components/ui/button'
import { BusyLabel } from '@/components/ui/loader'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'

export const DOCUMENT_FILES = 'image/jpeg,image/png,image/webp,application/pdf'
export const AUDIO_FILES = 'audio/*,.ogg,.opus,.m4a,.mp3,.wav,.webm'
export type ReadingMode = 'paid' | 'any' | 'off'
type Category = '' | 'general' | 'bank_page' | 'rc' | 'purchase_register' | 'store_only'
export type Attachment = { file: File; category?: Category; sendOnce?: boolean }
type QueuedAttachment = Attachment & { key: number }
export type DocumentReading = {
  id: number; original_name: string; doc_type: string; status: string; error?: string; page_no?: number
  fields?: { transcript?: string; deal?: string; rows?: unknown[] }
  children?: { id: number; doc_type: string; page_no: number }[]
}

const CATEGORIES = [
  { value: 'general', label: 'Bill, slip or other file without bank or RC pages' },
  { value: 'bank_page', label: 'Bank page, statement or file containing one' },
  { value: 'rc', label: 'Registration certificate (RC) or file containing one' },
  { value: 'purchase_register', label: 'Purchase register' },
  { value: 'store_only', label: 'Store without AI' },
]

export function isAudioFile(file: File) {
  return file.type.startsWith('audio/') || /\.(ogg|opus|m4a|mp3|wav|webm)$/i.test(file.name)
}

export function uploadDocument(attachment: Attachment, extra: Record<string, string> = {}) {
  const form = new FormData()
  form.append('file', attachment.file)
  if (attachment.category) form.append('category', attachment.category)
  if (attachment.sendOnce) form.append('send_once', '1')
  for (const [key, value] of Object.entries(extra)) form.append(key, value)
  return api<DocumentReading>('/documents', { form })
}

export function DocumentUploadDialog({ title, accept, preset, multiple, submitLabel, onClose, onSubmit, allowedCategories }: {
  title: string; accept: string; preset?: Category; multiple?: boolean; submitLabel: string
  allowedCategories?: string[]
  onClose: () => void; onSubmit: (files: Attachment[]) => Promise<void> | void
}) {
  const { isOwner } = useAuth()
  const mode = useApi<{ mode: ReadingMode }>('/documents/reading-mode')
  const [files, setFiles] = useState<QueuedAttachment[]>([])
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const nextKey = useRef(0)
  const cameraRef = useRef<HTMLInputElement>(null)
  const fileRef = useRef<HTMLInputElement>(null)
  const categories = allowedCategories ? CATEGORIES.filter((entry) => allowedCategories.includes(entry.value)) : CATEGORIES
  const allowsImages = accept.includes('image/') || accept.split(',').some((token) => {
    const trimmed = token.trim()
    return trimmed === '*' || trimmed === '*/*'
  })
  const cameraDefaultCategory: Category = preset ?? (allowedCategories?.length && !allowedCategories.includes('general') ? (allowedCategories[0] as Category) : 'general')
  const disabled = !files.length || files.some((entry) => !isAudioFile(entry.file) && !entry.category)

  const queueFiles = (event: ChangeEvent<HTMLInputElement>, defaultCategory?: Category) => {
    const picked = Array.from(event.target.files ?? [], (file): QueuedAttachment => ({
      file,
      category: defaultCategory,
      key: ++nextKey.current,
    }))
    event.target.value = ''
    if (!picked.length) return
    setError('')
    setFiles((current) => (multiple ? [...current, ...picked] : [picked[0]]))
  }

  const send = async () => {
    setBusy(true); setError('')
    try { await onSubmit(files.map(({ key: _key, ...attachment }) => attachment)); onClose() }
    catch (e) { setError((e as Error).message) }
    finally { setBusy(false) }
  }

  return <Dialog open onOpenChange={(open) => { if (!open && !busy) onClose() }}>
    <DialogContent className="max-h-[85dvh] max-w-lg overflow-y-auto">
      <DialogHeader>
        <DialogTitle>{title}</DialogTitle>
        <DialogDescription>Choose the type of each file before sending. Photos and PDFs can be up to 15 MB.
          {accept.includes('audio/') ? ' Audio can be up to 100 MB.' : ''}</DialogDescription>
      </DialogHeader>
      <div className={allowsImages ? 'grid grid-cols-1 gap-2 sm:grid-cols-2' : 'flex'}>
        {allowsImages && (
          <>
            <input
              ref={cameraRef}
              type="file"
              accept="image/*"
              capture="environment"
              aria-label="Take photo"
              className="hidden"
              disabled={busy}
              onChange={(e) => queueFiles(e, cameraDefaultCategory)}
            />
            <Button
              type="button"
              variant="outline"
              className="h-11 w-full"
              disabled={busy}
              onClick={() => cameraRef.current?.click()}
            >
              <Camera className="h-4 w-4" />
              Take photo
            </Button>
          </>
        )}
        <input
          ref={fileRef}
          type="file"
          accept={accept}
          multiple={multiple}
          aria-label="Attach document or file"
          className="hidden"
          disabled={busy}
          onChange={(e) => queueFiles(e, preset)}
        />
        <Button
          type="button"
          variant="outline"
          className="h-11 w-full"
          disabled={busy}
          onClick={() => fileRef.current?.click()}
        >
          <Paperclip className="h-4 w-4" />
          {accept.includes('audio/') ? 'Attach file' : 'Attach document'}
        </Button>
      </div>
      {mode.data?.mode === 'off' && <p className="text-sm text-muted-foreground">AI reading is off. Files stay on the server. Enter the figures by hand.</p>}
      {files.map((entry, index) => {
        const sensitive = entry.category === 'bank_page' || entry.category === 'rc'
        const bankConsent = entry.category === 'bank_page' && mode.data?.mode !== 'any' && mode.data?.mode !== 'off'
        const update = (changes: Partial<QueuedAttachment>) => setFiles((current) => current.map((file, i) => i === index ? { ...file, ...changes } : file))
        const remove = () => {
          setError('')
          setFiles((current) => current.filter((_, i) => i !== index))
        }
        return <div key={entry.key} className="space-y-2 rounded-md border p-3 text-sm">
          <div className="flex items-start justify-between gap-2">
            <div className="min-w-0 flex-1 break-words font-medium">{entry.file.name}</div>
            <Button
              type="button"
              variant="ghost"
              size="icon"
              className="-mr-1.5 -mt-1.5 h-9 w-9 shrink-0 text-muted-foreground hover:text-foreground"
              aria-label={`Remove ${entry.file.name}`}
              disabled={busy}
              onClick={remove}
            >
              <X className="h-4 w-4" />
            </Button>
          </div>
          {!isAudioFile(entry.file) && !preset && <Choice ariaLabel={`Type of ${entry.file.name}`} value={entry.category ?? ''} options={categories}
            placeholder="Choose document type" disabled={busy} onChange={(value) => update({ category: value as Category, sendOnce: false })} />}
          {sensitive && <p className="text-warning">This file contains personal details. If read with AI, the full file goes to the AI provider. Choose Store without AI to keep it on the server.</p>}
          {bankConsent && (isOwner
            ? <label className="flex items-center gap-2"><input type="checkbox" checked={!!entry.sendOnce} disabled={busy}
              onChange={(e) => update({ sendOnce: e.target.checked })} />Send this one</label>
            : <p className="text-muted-foreground">In Paid AI only mode, the owner must approve sending this bank file. You can still upload it to the server.</p>)}
        </div>
      })}
      {error && <ErrorBox>{error}</ErrorBox>}
      <DialogFooter className="gap-2 sm:gap-0">
        <Button type="button" variant="outline" onClick={onClose} disabled={busy}>Cancel</Button>
        <Button type="button" onClick={() => void send()} disabled={busy || disabled}><BusyLabel busy={busy}>{submitLabel}</BusyLabel></Button>
      </DialogFooter>
    </DialogContent>
  </Dialog>
}
