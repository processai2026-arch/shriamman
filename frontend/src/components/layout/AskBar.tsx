import { useState } from 'react'
import { ArrowUp, Sparkles } from 'lucide-react'
import { cn } from '@/lib/utils'
import { VoiceOrb } from '@/components/agent/VoiceOrb'

/**
 * Shown while Kynetropo Agent is closed (as Hostinger does): a small "ask" box floating at the
 * bottom. Typing a question opens the agent with it sent; the sparkle alone just opens the agent; the orb starts
 * Live voice without opening the panel.
 */
export function AskBar({ onOpen, onAsk, onTalk }: { onOpen: () => void; onAsk: (text: string) => void; onTalk: () => void }) {
  const [text, setText] = useState('')
  const send = () => { const t = text.trim(); if (!t) { onOpen(); return } setText(''); onAsk(t) }
  return (
    <div className="pointer-events-none fixed inset-x-0 bottom-4 z-30 flex justify-center px-4 print:hidden">
      <div className="pointer-events-auto flex w-full max-w-md items-center gap-1.5 rounded-full border bg-card/95 p-1.5 pl-2 shadow-xl shadow-slate-900/10 backdrop-blur ai-fade-in">
        <button type="button" onClick={onOpen} aria-label="Open Kynetropo Agent" title="Open Kynetropo Agent (Alt J)"
          className="grid h-8 w-8 shrink-0 place-items-center rounded-full bg-gradient-to-br from-sky to-sky-dark text-white">
          <Sparkles className="h-4 w-4" />
        </button>
        <input value={text} onChange={(e) => setText(e.target.value)} onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); send() } }}
          placeholder="Ask Kynetropo Agent…" aria-label="Ask Kynetropo Agent"
          className="min-w-0 flex-1 bg-transparent px-1 text-sm outline-none placeholder:text-muted-foreground" />
        <VoiceOrb size={32} onClick={onTalk} label="Talk to Kynetropo Agent (Alt V)" />
        <button type="button" onClick={send} aria-label="Send to Kynetropo Agent"
          className={cn('grid h-8 w-8 shrink-0 place-items-center rounded-full transition-colors', text.trim() ? 'bg-primary text-primary-foreground' : 'bg-muted text-muted-foreground')}>
          <ArrowUp className="h-4 w-4" />
        </button>
      </div>
    </div>
  )
}
