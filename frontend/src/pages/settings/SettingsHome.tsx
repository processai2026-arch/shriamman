import { Link } from 'react-router-dom'
import { ArrowLeftRight, Bot, ChevronRight, Mail, MessageCircle, ScrollText, SlidersHorizontal, AlarmClock } from 'lucide-react'
import { useApi } from '@/lib/useApi'
import { useAuth } from '@/contexts/Auth'
import { Page, PageHeader } from '@/components/page'
import { cn } from '@/lib/utils'

/* One place for everything the owner sets up once: each card says if it is ready or still needs doing. */

type Status = { ok: boolean; text: string } | null

function Card({ to, icon: Icon, title, sub, status }: { to: string; icon: any; title: string; sub: string; status?: Status }) {
  return (
    <Link to={to} className="group flex items-start gap-4 rounded-xl border bg-card p-5 shadow-sm transition-colors hover:border-primary/40 hover:bg-muted/30">
      <span className="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary"><Icon className="h-5 w-5" /></span>
      <span className="min-w-0 flex-1">
        <span className="flex items-center justify-between gap-2">
          <span className="font-semibold">{title}</span>
          <ChevronRight className="h-4 w-4 text-muted-foreground transition-transform group-hover:translate-x-0.5" />
        </span>
        <span className="mt-1 block text-sm text-muted-foreground">{sub}</span>
        {status && (
          <span className={cn('mt-3 inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-medium', status.ok ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-700')}>
            <span className={cn('h-1.5 w-1.5 rounded-full', status.ok ? 'bg-emerald-500' : 'bg-amber-500')} />{status.text}
          </span>
        )}
      </span>
    </Link>
  )
}

function OwnerCards() {
  const ai = useApi<any>('/ai/models')
  const email = useApi<any>('/settings/email')
  const connected = (ai.data?.providers ?? []).filter((p: any) => p.kind !== 'scripted' && (Number(p.keys) > 0 || p.server_key)).map((p: any) => p.label)
  return <>
    <Card to="/settings/ai" icon={Bot} title="AI assistant" sub="Connect an AI key, test it, and pick free or best quality. The AI wallet is here too."
      status={ai.data ? (connected.length ? { ok: true, text: `Connected: ${connected.join(', ')}` } : { ok: false, text: 'Not set up: using test replies' }) : null} />
    <Card to="/settings/email" icon={Mail} title="Email" sub="The mailbox that sends invoices and Debit Notes, and who gets alerts by email."
      status={email.data ? (email.data.configured ? { ok: true, text: `Sending from ${email.data.from_addr}` } : { ok: false, text: 'Not set up' }) : null} />
    <Card to="/settings/whatsapp" icon={MessageCircle} title="WhatsApp" sub="Choose which mill alerts to send to staff on WhatsApp." />
  </>
}

export default function SettingsHome() {
  const { isOwner, seesMoney } = useAuth()
  return (
    <Page className="max-w-5xl">
      <PageHeader title="Settings" sub="Set these up once. Everything else in the app runs from them." />
      <div className="grid gap-4 md:grid-cols-2">
        {isOwner && <OwnerCards />}
        {seesMoney && <Card to="/settings/rules" icon={SlidersHorizontal} title="Checks & limits" sub="How much shortage or rate difference a lorry may have before the agent asks you, TDS, and report times." />}
        {isOwner && <Card to="/settings/automations" icon={AlarmClock} title="Automations" sub="See when checks, payment follow-ups and business reviews run." />}
        {seesMoney && <Card to="/settings/import-export" icon={ArrowLeftRight} title="Import / Export" sub="Bring masters and vouchers in from Tally, or send them back out." />}
        {isOwner && <Card to="/settings/audit" icon={ScrollText} title="Audit log" sub="Who changed what and when, including every change made by the agent." />}
      </div>
    </Page>
  )
}
