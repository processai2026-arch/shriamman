import { useRef } from 'react'
import type { CSSProperties, MouseEvent } from 'react'
import { Factory, ReceiptText, Truck, Sparkles } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { cn } from '@/lib/utils'

/*
 * The picture beside the sign-in card, built the Diamond Fencing way (soft glows, a faint grid, a
 * scene that tilts with the mouse, floating tiles), with the mill's own subject: a stacked pile of
 * 50 kg dal bags instead of the fence panel.
 */

const TILES: { label: string; icon: LucideIcon; className: string; depth: number; delay: string }[] = [
  { label: 'Lorries', icon: Truck, className: 'left-[9%] top-[8%] lg:left-[2%]', depth: 90, delay: '0s' },
  { label: 'Milling', icon: Factory, className: 'right-[4%] top-[20%] lg:right-[0%]', depth: 130, delay: '-2s' },
  { label: 'Billing', icon: ReceiptText, className: 'left-[12%] bottom-[10%] lg:left-[8%]', depth: 150, delay: '-4s' },
  { label: 'Kynetropo Agent', icon: Sparkles, className: 'right-[6%] bottom-[2%]', depth: 70, delay: '-1s' },
]

const FLOW = ['Deal', 'Lorry', 'Weighbridge', 'Milling', 'Invoice', 'Payment']

export function LoginShowcase({ className }: { className?: string }) {
  const scene = useRef<HTMLDivElement>(null)
  const tilt = (e: MouseEvent<HTMLDivElement>) => {
    const el = scene.current
    if (!el) return
    const r = e.currentTarget.getBoundingClientRect()
    const x = (e.clientX - r.left) / r.width - 0.5
    const y = (e.clientY - r.top) / r.height - 0.5
    el.style.setProperty('--tilt-y', `${(-22 + x * 16).toFixed(2)}deg`)
    el.style.setProperty('--tilt-x', `${(8 - y * 10).toFixed(2)}deg`)
  }
  const rest = () => { scene.current?.style.removeProperty('--tilt-y'); scene.current?.style.removeProperty('--tilt-x') }

  return (
    <aside onMouseMove={tilt} onMouseLeave={rest}
      className={cn('relative flex-col justify-between overflow-hidden bg-gradient-to-br from-sky-100 via-sky-50 to-indigo-100 px-5 pb-14 pt-3 text-slate-900 sm:px-8 lg:p-10 xl:p-14', className)}>
      <style>{CSS}</style>
      <div aria-hidden className="pointer-events-none absolute inset-0">
        <div className="absolute -left-32 -top-32 h-[28rem] w-[28rem] rounded-full bg-primary/25 blur-3xl" />
        <div className="absolute -bottom-40 right-[-6rem] h-[30rem] w-[30rem] rounded-full bg-indigo-400/20 blur-3xl" />
        <div className="absolute left-1/3 top-1/2 h-64 w-64 rounded-full bg-white/70 blur-3xl" />
        <div className="am-login-grid absolute inset-0 opacity-[0.08]" />
      </div>

      <div className="relative flex items-center gap-3">
        <span className="grid h-10 w-10 place-items-center rounded-xl bg-primary text-sm font-bold text-primary-foreground shadow-lg shadow-primary/30">SA</span>
        <div className="leading-tight"><div className="font-semibold">Shri Amman Dhall Mill</div><div className="text-xs text-slate-600">Theni</div></div>
      </div>

      <div aria-hidden className="relative mx-auto my-3 h-44 w-full max-w-xl sm:h-56 lg:my-6 lg:h-auto lg:flex-1" style={{ perspective: '1400px' }}>
        <div ref={scene} className="am-login-scene absolute inset-0 m-auto h-[22rem] max-h-full w-full">
          <div className="am-login-shadow absolute inset-x-[8%] bottom-[-4%] h-10 rounded-[50%] bg-slate-900/25 blur-2xl" />
          <BagStack />
          {TILES.map((t) => (
            <div key={t.label} style={{ '--depth': `${t.depth}px`, animationDelay: t.delay } as CSSProperties}
              className={cn('am-login-tile absolute flex items-center gap-1.5 rounded-xl border border-white bg-white/90 px-2 py-1.5 shadow-xl shadow-slate-900/15 backdrop-blur-md lg:gap-2.5 lg:rounded-2xl lg:px-4 lg:py-3', t.className)}>
              <span className="grid h-6 w-6 place-items-center rounded-lg bg-primary text-primary-foreground shadow-lg shadow-primary/40 lg:h-9 lg:w-9 lg:rounded-xl">
                <t.icon className="h-3.5 w-3.5 lg:h-[18px] lg:w-[18px]" />
              </span>
              <span className="text-xs font-medium lg:text-sm">{t.label}</span>
            </div>
          ))}
        </div>
      </div>

      <footer className="relative">
        <h2 className="max-w-lg text-xl font-semibold leading-snug tracking-tight sm:text-2xl lg:text-3xl lg:leading-tight xl:text-4xl">Every lorry, every bag, every rupee — checked for you.</h2>
        <p className="mt-3 hidden max-w-md text-sm text-slate-600 lg:block">From the purchase deal to the buyer's payment: weighbridge, documents, milling, GST and Tally books on one screen, with Kynetropo Agent watching all of it.</p>
        <ol className="mt-6 hidden flex-wrap items-center gap-x-2 gap-y-2 text-xs text-slate-700 lg:flex">
          {FLOW.map((step, i) => (
            <li key={step} className="flex items-center gap-2">
              <span className="rounded-full border border-slate-900/10 bg-white/70 px-2.5 py-1">{step}</span>
              {i < FLOW.length - 1 && <span className="text-slate-400">→</span>}
            </li>
          ))}
        </ol>
      </footer>
    </aside>
  )
}

/** A pyramid of jute bags (3 · 2 · 1) with a scatter of dal. */
function BagStack() {
  const bag = (x: number, y: number, k: string) => (
    <g key={k} transform={`translate(${x} ${y})`}>
      <path d="M8 18 C4 40 4 70 10 92 Q60 104 110 92 C116 70 116 40 112 18 Q60 8 8 18Z" fill="url(#am-jute)" stroke="#8a6a3d" strokeWidth="2" />
      <path d="M14 22 Q60 14 106 22" stroke="#a5834f" strokeWidth="2" fill="none" />
      <path d="M22 10 Q30 0 40 10 M80 10 Q90 0 98 10" stroke="#8a6a3d" strokeWidth="3" fill="none" strokeLinecap="round" />
      <rect x="34" y="42" width="52" height="26" rx="4" fill="#fff" fillOpacity="0.85" />
      <text x="60" y="54" textAnchor="middle" fontSize="9" fontWeight="700" fill="#1d6fb8">URAD</text>
      <text x="60" y="64" textAnchor="middle" fontSize="8" fill="#475569">50 kg</text>
    </g>
  )
  return (
    <svg viewBox="0 0 520 320" className="am-login-pile absolute inset-0 h-full w-full" fill="none">
      <defs>
        <linearGradient id="am-jute" x1="0" y1="0" x2="1" y2="1">
          <stop offset="0" stopColor="#f1dcb0" /><stop offset="0.5" stopColor="#e2c58f" /><stop offset="1" stopColor="#c9a66b" />
        </linearGradient>
      </defs>
      {[0, 1, 2].map((i) => bag(80 + i * 125, 200, `b${i}`))}
      {[0, 1].map((i) => bag(142 + i * 125, 112, `m${i}`))}
      {bag(205, 24, 't')}
      {Array.from({ length: 26 }, (_, i) => (
        <ellipse key={i} cx={70 + ((i * 53) % 380)} cy={300 + ((i * 7) % 14)} rx="4.5" ry="3" fill={i % 3 ? '#f5f0e1' : '#2b2b2b'} stroke="#cbbf9f" strokeWidth="0.8" />
      ))}
    </svg>
  )
}

const CSS = `
.am-login-grid { background-image: linear-gradient(#0f172a 1px, transparent 1px), linear-gradient(90deg, #0f172a 1px, transparent 1px); background-size: 44px 44px; mask-image: radial-gradient(ellipse at center, #000 30%, transparent 75%); }
.am-login-scene { transform-style: preserve-3d; transform: rotateX(var(--tilt-x, 8deg)) rotateY(var(--tilt-y, -22deg)); transition: transform 0.5s cubic-bezier(.2,.7,.2,1); }
.am-login-pile { filter: drop-shadow(0 18px 26px rgb(15 23 42 / 0.22)); }
.am-login-shadow { transform: translateZ(-60px) rotateX(80deg); }
.am-login-tile { transform: translateZ(var(--depth)); animation: am-login-float 7s ease-in-out infinite; }
@keyframes am-login-float { 0%, 100% { transform: translateZ(var(--depth)) translateY(0); } 50% { transform: translateZ(var(--depth)) translateY(-12px); } }
@media (prefers-reduced-motion: reduce) { .am-login-tile { animation: none; } .am-login-scene { transition: none; } }
`
