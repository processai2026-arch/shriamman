import { useEffect, useRef, useState } from 'react'
import { Navigate, useNavigate, useSearchParams } from 'react-router-dom'
import { useAuth } from '@/contexts/Auth'
import { setFullErpMode } from '@/lib/mobile'
import { AgentPanel } from '@/components/agent/AgentPanel'
import { CorrectionFlowProvider } from '@/components/agent/CorrectionFlow'
import '@/styles/agent.css'

/** Dedicated full-viewport Mobile AI Agent screen (/agent) for phone and APK testing. */
export default function MobileAgent() {
  const { me } = useAuth()
  const navigate = useNavigate()
  const [searchParams, setSearchParams] = useSearchParams()
  const [talkRequest, setTalkRequest] = useState(0)
  const triggered = useRef(false)

  useEffect(() => {
    if (triggered.current || me?.role === 'sales') return
    if (searchParams.get('talk') === '1') {
      triggered.current = true
      setTalkRequest((n) => n + 1)
      const next = new URLSearchParams(searchParams)
      next.delete('talk')
      setSearchParams(next, { replace: true })
    }
  }, [me?.role, searchParams, setSearchParams])

  if (me?.role === 'sales') return <Navigate to="/sales/orders" replace />

  return (
    <CorrectionFlowProvider>
      <AgentPanel
        open
        full
        standalone
        question={null}
        talkRequest={talkRequest}
        onClose={() => {}}
        onToggleFull={() => {}}
        onSwitchToErp={() => {
          setFullErpMode(true)
          navigate('/')
        }}
      />
    </CorrectionFlowProvider>
  )
}
