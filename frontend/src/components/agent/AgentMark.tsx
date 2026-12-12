import { Sparkles } from 'lucide-react'
import { cn } from '@/lib/utils'

/**
 * Kynetropo Agent's mark: a glossy badge with Nebula colours turning behind a glowing sparkle, and a light that
 * sweeps across it now and then. Matches the Live Talk orb.
 */
export function AgentMark({ size = 32, round = false, className }: { size?: number; round?: boolean; className?: string }) {
  return (
    <span aria-hidden className={cn('am-mark', round ? 'rounded-full' : 'rounded-[10px]', className)} style={{ width: size, height: size }}>
      <span className="am-swirl" />
      <span className="am-gloss" />
      <Sparkles className="am-star" style={{ width: size * 0.5, height: size * 0.5 }} />
      <span className="am-sheen" />
    </span>
  )
}
