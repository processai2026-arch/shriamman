import { useEffect, useRef, type ReactNode } from 'react'
import { cn } from '@/lib/utils'

export type OrbMood = 'idle' | 'connecting' | 'listening' | 'thinking' | 'speaking' | 'saving'

/**
 * The live voice's latest levels, shared with orbs that sit outside the agent panel (the header's Talk button).
 * The panel writes them on every voice update; following orbs read them each frame, so nothing re-renders.
 */
const live = { level: 0, speaking: 0 }
export function setLiveLevels(level: number, speaking: number) { live.level = level; live.speaking = speaking }

/**
 * Eases the voice levels into the --mic and --voice custom properties every frame: rise quickly, fall slowly, so speech
 * reads as a pulse rather than a flicker between the session's updates.
 */
function useVoiceLevels(level: number, speaking: number, follow = false) {
  const ref = useRef<HTMLElement>(null)
  const target = useRef({ level, speaking, follow })
  target.current = { level, speaking, follow }

  useEffect(() => {
    const el = ref.current
    if (!el) return
    let frame = 0
    let mic = 0
    let voice = 0
    const step = () => {
      const ease = (now: number, want: number) => now + (want - now) * (want > now ? 0.35 : 0.08)
      const { follow } = target.current
      const want = follow ? live : target.current
      mic = ease(mic, want.level)
      voice = ease(voice, want.speaking)
      el.style.setProperty('--mic', mic.toFixed(3))
      el.style.setProperty('--voice', voice.toFixed(3))
      // A following orb has no mood from React while the agent talks, so it switches to the speaking look itself.
      if (follow) el.classList.toggle('vo-speaking', want.speaking > 0.04)
      frame = requestAnimationFrame(step)
    }
    frame = requestAnimationFrame(step)
    return () => cancelAnimationFrame(frame)
  }, [])
  return ref
}

/**
 * The Live Talk orb ("Nebula"): a dark glass ball with cyan, pink and violet light swimming inside and a glossy top.
 * A light glints across it now and then; it swells and glows with the user's voice and shines hard while the agent
 * talks. Pure CSS layers driven by --mic and --voice. `follow` reads the live voice's levels instead of props.
 */
export function VoiceOrb({ level = 0, speaking = 0, mood = 'idle', size = 180, className, onClick, label, follow = false }: {
  level?: number; speaking?: number; mood?: OrbMood; size?: number; className?: string; onClick?: () => void; label?: string
  follow?: boolean
}) {
  const ref = useVoiceLevels(level, speaking, follow)
  const Tag = onClick ? 'button' : 'div'
  return (
    <Tag ref={ref as any} type={onClick ? 'button' : undefined} onClick={onClick} aria-label={label} title={label}
      className={cn('vo-orb', `vo-${mood}`, onClick && 'vo-clickable', className)}
      style={{ width: size, height: size, ['--s' as string]: `${size}px` }}>
      <span aria-hidden className="vo-halo" />
      <span aria-hidden className="vo-ball">
        <span className="vo-blob vo-blob-a" />
        <span className="vo-blob vo-blob-b" />
        <span className="vo-blob vo-blob-c" />
        <span className="vo-gloss" />
        <span className="vo-glint" />
      </span>
      {size >= 120 && <span aria-hidden className="vo-floor" />}
    </Tag>
  )
}

/** A box with rainbow light running round its edge; the glow brightens while someone is talking. */
export function VoiceRim({ level = 0, speaking = 0, className, children }: {
  level?: number; speaking?: number; className?: string; children: ReactNode
}) {
  const ref = useVoiceLevels(level, speaking)
  return <div ref={ref as any} className={cn('vo-rim', className)}>{children}</div>
}

/** What the orb is doing, from the voice session's state. */
export function orbMood(voice: { phase: string; speaking: number; level: number; thinking?: boolean } | null | undefined): OrbMood {
  if (!voice) return 'idle'
  if (voice.phase === 'connecting') return 'connecting'
  if (voice.phase === 'saving' || voice.phase === 'retry') return 'saving'
  if (voice.speaking > 0.04) return 'speaking'
  return voice.thinking ? 'thinking' : 'listening'
}

export const MOOD_TEXT: Record<OrbMood, string> = {
  idle: 'Tap to talk',
  connecting: 'Getting ready…',
  listening: 'Ready · Listening…',
  thinking: 'Thinking · Checking ERP…',
  speaking: 'Speaking…',
  saving: 'Saving the talk…',
}
