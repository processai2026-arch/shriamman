import { useEffect, useRef, type ReactNode } from 'react'
import { cn } from '@/lib/utils'

export type OrbMood = 'idle' | 'connecting' | 'listening' | 'speaking' | 'saving'

/**
 * Eases the voice levels into the --mic and --voice custom properties every frame: rise quickly, fall slowly, so speech
 * reads as a pulse rather than a flicker between the session's updates.
 */
function useVoiceLevels(level: number, speaking: number) {
  const ref = useRef<HTMLElement>(null)
  const target = useRef({ level, speaking })
  target.current = { level, speaking }

  useEffect(() => {
    const el = ref.current
    if (!el) return
    let frame = 0
    let mic = 0
    let voice = 0
    const step = () => {
      const ease = (now: number, want: number) => now + (want - now) * (want > now ? 0.35 : 0.08)
      mic = ease(mic, target.current.level)
      voice = ease(voice, target.current.speaking)
      el.style.setProperty('--mic', mic.toFixed(3))
      el.style.setProperty('--voice', voice.toFixed(3))
      frame = requestAnimationFrame(step)
    }
    frame = requestAnimationFrame(step)
    return () => cancelAnimationFrame(frame)
  }, [])
  return ref
}

/**
 * The Live Talk orb ("Nebula"): a dark glass ball with cyan, pink and violet light swimming inside and a glossy top.
 * It swells and glows with the user's voice and the agent's voice. Pure CSS layers driven by --mic and --voice.
 */
export function VoiceOrb({ level = 0, speaking = 0, mood = 'idle', size = 180, className, onClick, label }: {
  level?: number; speaking?: number; mood?: OrbMood; size?: number; className?: string; onClick?: () => void; label?: string
}) {
  const ref = useVoiceLevels(level, speaking)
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
export function orbMood(voice: { phase: string; speaking: number; level: number } | null | undefined): OrbMood {
  if (!voice) return 'idle'
  if (voice.phase === 'connecting') return 'connecting'
  if (voice.phase === 'saving' || voice.phase === 'retry') return 'saving'
  return voice.speaking > 0.04 ? 'speaking' : 'listening'
}

export const MOOD_TEXT: Record<OrbMood, string> = {
  idle: 'Tap to talk',
  connecting: 'Connecting…',
  listening: 'Listening…',
  speaking: 'Speaking…',
  saving: 'Saving the talk…',
}
