import { useEffect, useRef } from 'react'
import { cn } from '@/lib/utils'

export type OrbMood = 'idle' | 'connecting' | 'listening' | 'speaking' | 'saving'

/**
 * The Live Talk orb: a lit 3D sphere with a slow swirl inside. It swells with the user's voice (teal) and ripples
 * with the agent's voice (violet). Levels are eased every frame so it moves smoothly between the session's updates.
 * Pure CSS layers driven by two custom properties, so it costs almost nothing to draw.
 */
export function VoiceOrb({ level = 0, speaking = 0, mood = 'idle', size = 180, className, onClick, label }: {
  level?: number; speaking?: number; mood?: OrbMood; size?: number; className?: string; onClick?: () => void; label?: string
}) {
  const ref = useRef<HTMLDivElement>(null)
  const target = useRef({ level, speaking })
  target.current = { level, speaking }

  useEffect(() => {
    const el = ref.current
    if (!el) return
    let frame = 0
    let mic = 0
    let voice = 0
    const step = () => {
      // Rise quickly, fall slowly: speech reads as a pulse rather than a flicker.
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

  const Tag = onClick ? 'button' : 'div'
  return (
    <Tag ref={ref as any} type={onClick ? 'button' : undefined} onClick={onClick} aria-label={label} title={label}
      className={cn('vo-orb', `vo-${mood}`, onClick && 'vo-clickable', className)} style={{ width: size, height: size }}>
      <span aria-hidden className="vo-halo" />
      <span aria-hidden className="vo-ring vo-ring-1" />
      <span aria-hidden className="vo-ring vo-ring-2" />
      <span aria-hidden className="vo-sphere">
        <span className="vo-swirl vo-swirl-a" />
        <span className="vo-swirl vo-swirl-b" />
        <span className="vo-core" />
        <span className="vo-shine" />
      </span>
    </Tag>
  )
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
