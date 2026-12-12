import { useState } from 'react'
import { ArrowUp } from 'lucide-react'
import { cn } from '@/lib/utils'
import { VoiceOrb, VoiceRim } from '@/components/agent/VoiceOrb'
import { AgentMark } from '@/components/agent/AgentMark'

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
      <VoiceRim className="vo-rim-soft pointer-events-auto w-full max-w-md rounded-full shadow-xl shadow-slate-900/10 ai-fade-in">
      <div className="flex items-center gap-1.5 rounded-full bg-card p-1.5 pl-2">
        <button type="button" onClick={onOpen} aria-label="Open Kynetropo Agent" title="Open Kynetropo Agent (Alt J)"
          className="shrink-0 rounded-full transition-transform hover:scale-105">
          <AgentMark size={32} round />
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
      </VoiceRim>
    </div>
  )
}
