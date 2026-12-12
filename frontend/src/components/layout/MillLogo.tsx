import { cn } from '@/lib/utils'

/** Shri Amman Dhall Mill's mark, "Three grains": three split pulses in gold and green inside a blue frame. */
export function MillLogo({ size = 36, className }: { size?: number; className?: string }) {
  return (
    <svg viewBox="0 0 64 64" width={size} height={size} aria-hidden className={cn('shrink-0', className)}>
      <rect x="1.5" y="1.5" width="61" height="61" rx="14" fill="#fff" stroke="#1d4ed8" strokeWidth="3" />
      <g stroke="#fff" strokeOpacity=".7" strokeWidth="1.4">
        <ellipse cx="24" cy="26" rx="7" ry="10.5" transform="rotate(-30 24 26)" fill="#f59e0b" />
        <line x1="19" y1="17" x2="29" y2="35" />
        <ellipse cx="40" cy="26" rx="7" ry="10.5" transform="rotate(30 40 26)" fill="#fbbf24" />
        <line x1="45" y1="17" x2="35" y2="35" />
        <ellipse cx="32" cy="44" rx="7" ry="10.5" transform="rotate(90 32 44)" fill="#16a34a" />
        <line x1="21.5" y1="44" x2="42.5" y2="44" />
      </g>
    </svg>
  )
}
