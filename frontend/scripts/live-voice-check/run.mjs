// Live Talk browser check: drives the real VoiceSession (src/components/agent/liveVoice.ts) against a fake Google
// socket, microphone, speaker and ERP API. Run from frontend/: npm run check:live
import { build } from 'esbuild'
import { fileURLToPath } from 'node:url'
import { dirname, join } from 'node:path'
import { mkdtempSync, rmSync } from 'node:fs'
import { tmpdir } from 'node:os'
const here = dirname(fileURLToPath(import.meta.url))
const out = mkdtempSync(join(tmpdir(), 'live-voice-check-'))
await build({ stdin: { contents: "export { VoiceSession } from './src/components/agent/liveVoice'\nexport { calls, setHandler } from './scripts/live-voice-check/api-stub'\n",
  resolveDir: join(here, '../..'), loader: 'ts' }, bundle: true, format: 'esm', platform: 'node', outfile: join(out, 'live.mjs'), logLevel: 'warning',
  alias: { '@/lib/api': join(here, 'api-stub.ts'), '@/components/DocumentUploadDialog': join(here, 'upload-stub.ts') }, define: { 'import.meta.env.BASE_URL': '"/"' } })
const results = []
const check = (ok, what) => { results.push([ok, what]); if (!ok) process.exitCode = 1 }
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))
globalThis.window = globalThis
window.addEventListener = window.removeEventListener = () => {}
globalThis.document = { hidden: false, addEventListener() {}, removeEventListener() {} }
const track = { stop() {}, onended: null }
let micConstraints = null
Object.defineProperty(globalThis, 'navigator', { configurable: true, value: { mediaDevices: { getUserMedia: async (c) => { micConstraints = c; return { getTracks: () => [track], getAudioTracks: () => [track] } } } } })
let nodes = {}
class Port { constructor() { this.sent = []; this.onmessage = null } postMessage(m) { this.sent.push(m) } }
globalThis.AudioWorkletNode = class { constructor(_c, name) { this.port = new Port(); nodes[name] = this } connect() {} disconnect() {} }
globalThis.AudioContext = class { constructor() { this.audioWorklet = { addModule: async () => {} }; this.destination = {} } resume() { return Promise.resolve() } close() { return Promise.resolve() } createMediaStreamSource() { return { connect() {} } } }
let sockets = []
globalThis.WebSocket = class { static OPEN = 1; constructor(url) { this.url = url; this.readyState = 1; this.sent = []; this.bufferedAmount = 0; sockets.push(this); setTimeout(() => this.onopen?.(), 0) } send(d) { this.sent.push(JSON.parse(d)) } close() { this.readyState = 3 } }

const { VoiceSession, calls, setHandler } = await import(join(out, 'live.mjs'))
const SILENCE = btoa(String.fromCharCode(...new Uint8Array(640)))
const loud = () => new Uint8Array(640).fill(7).buffer
const msg = (sock, m) => sock.onmessage({ data: JSON.stringify(m) })
const audioSent = (sock) => sock.sent.filter((m) => m.realtimeInput?.audio).map((m) => m.realtimeInput.audio.data)
const updates = (sock) => sock.sent.filter((m) => m.clientContent).map((m) => m.clientContent.turns[0].parts[0].text)
let listening = 'auto'
const handlerRef = (path, body) => {
  if (path === '/agent/live/session') return { token: 't', model: 'models/x', conversation_id: 9, ws_url: 'wss://example.test/ws', listening,
    durable: true }
  // A stand-in for the ERP's turn decider: an approval to the card the user saw is confirmed there.
  if (path === '/agent/live/turn') {
    const yes = ['seri', 'yes please', 'yes'].includes(body.text.trim().toLowerCase())
    if (yes && body.card_token === 'T1') return { decided: 'confirm', call_id: 'c1', result: handlerRef('/agent/live/confirm', { id: 'c1' }) }
    if (yes && body.card_token === 'T2') return { decided: 'confirm', call_id: 'attach-x', result: handlerRef('/agent/live/confirm', { id: 'attach-x' }) }
    return { decided: null }
  }
  if (path === '/agent/live/tool') return { result: { prepared: true }, card: { type: 'confirm', token: 'T1', title: 'Arrival' }, voice_confirmation: 'confirm arrival', sequence: 1, workflow: true, screen: null }
  if (path === '/agent/live/confirm' && body.id === 'c1') return { text: 'Arrival recorded.', card: { type: 'lorry' }, declined: false,
    attach_call: { id: 'attach-x', result: { prepared: true }, card: { type: 'confirm', token: 'T2', title: 'Attach documents to lorry' }, voice_confirmation: 'confirm lorry documents', sequence: 2, workflow: true, screen: null } }
  if (path === '/agent/live/confirm') return { text: 'Documents attached.', card: { type: 'lorry' }, declined: false, follow_up: { load_id: 5, stage: 'evidence', card: { type: 'purchase_question', text: 'Quality?' } } }
  if (path === '/agent/live/usage') return { can_continue: true }
  return {}
}
setHandler(handlerRef)
let state
const s = new VoiceSession({ state: (v) => { state = v }, done() {}, userTurn() {} })
await s.start(null, 'manual'); await sleep(5)
const ws = sockets[0]
check(ws.sent[0]?.setup?.model === 'models/x', 'opens the socket with the setup')
check(micConstraints?.audio?.autoGainControl === true && micConstraints?.audio?.echoCancellation === true && micConstraints?.audio?.noiseSuppression === true, 'microphone enables echo cancellation, noise suppression and autoGainControl')
msg(ws, { setupComplete: {} })
check(state.phase === 'live' && state.listening === 'auto', 'goes live and knows the listening mode')
const mic = (level, pcm = loud()) => nodes['voice-capture'].port.onmessage({ data: { pcm, level } })
const speaker = (playing) => nodes['voice-playback'].port.onmessage({ data: { playing } })

mic(0.01)
check(audioSent(ws).at(-1) !== SILENCE, 'mic audio is sent while the agent is quiet')
speaker(true)
const before = audioSent(ws).length
mic(0.01); mic(0.01)
check(audioSent(ws).slice(before).every((d) => d === SILENCE), 'mic is held back (silence sent) while the agent is audible')
s['erpUpdate']('first news'); s['erpUpdate']('second news')
check(updates(ws).length === 0, 'ERP news waits while the agent is audible')
for (let i = 0; i < 7; i++) mic(0.2)
check(!nodes['voice-playback'].port.sent.includes('clear'), 'a short loud sound does not cut the agent off')
mic(0.2)
const flushed = audioSent(ws).slice(before + 9)
check(nodes['voice-playback'].port.sent.includes('clear') && flushed.length >= 8 && flushed.some((d) => d !== SILENCE), 'speaking over the agent barges in: playback stops and held-back audio is sent first')
speaker(false); await sleep(450)
check(updates(ws).length === 1 && updates(ws)[0].includes('first news') && updates(ws)[0].includes('second news') && ws.sent.at(-1).clientContent?.turnComplete === true,
  'queued ERP news goes as one clientContent turn once nobody is speaking')

msg(ws, { toolCall: { functionCalls: [{ id: 'c1', name: 'draft_lorry_arrival', args: {} }] } }); await sleep(20)
check(state.confirmation === 'confirm arrival' && state.workflowCard?.token === 'T1', 'the draft card is shown for approval')
msg(ws, { serverContent: { turnComplete: true } })
msg(ws, { serverContent: { inputTranscription: { text: 'seri' } } })
await sleep(1800)
check(!calls.some((c) => c.path === '/agent/live/turn'), 'no 1.6 s timer: a pause alone does not end the turn')
msg(ws, { serverContent: { outputTranscription: { text: 'Sari' } } }); await sleep(20)
const turn1 = calls.find((c) => c.path === '/agent/live/turn')
check(turn1?.body.text === 'seri' && turn1.body.card_token === 'T1' && !calls.some((c) => c.path === '/agent/live/confirm'),
  'the agent answering ends the turn; the ERP decides "seri" against the card on screen (the browser decides nothing)')
// The model also tries to act on the "seri" the ERP already handled: its call is answered, not run.
msg(ws, { toolCall: { functionCalls: [{ id: 'dup', name: 'draft_lorry_arrival', args: {} }] } }); await sleep(30)
const dup = ws.sent.filter((m) => m.toolResponse).flatMap((m) => m.toolResponse.functionResponses).find((r) => r.id === 'dup')
check(dup?.response.status === 'handled_by_erp' && calls.filter((c) => c.path === '/agent/live/tool').length === 1,
  'a tool call on a turn the ERP already handled is not run again')
check(state.workflowCard?.token === 'T2' && state.confirmation === 'confirm lorry documents' && !state.followUp, 'the attach card from the confirm becomes the card to answer')
msg(ws, { serverContent: { turnComplete: true } })
msg(ws, { serverContent: { inputTranscription: { text: 'yes please', finished: true } } }); await sleep(20)
const turn2 = calls.filter((c) => c.path === '/agent/live/turn')[1]
check(turn2?.body.text === 'yes please' && turn2.body.card_token === 'T2', '"yes please" goes to the ERP against the attach card, not the arrival')
await sleep(20)
check(state.followUp?.card.text === 'Quality?', 'the quality question follows the attach')

// Claim guard: the agent says "saved" in a turn where nothing was saved.
msg(ws, { serverContent: { turnComplete: true } })
msg(ws, { serverContent: { inputTranscription: { text: 'Plan eppadi?', finished: true } } })
msg(ws, { serverContent: { outputTranscription: { text: 'Plan saved. ' } } })
msg(ws, { serverContent: { turnComplete: true } }); await sleep(1300)
check(state.claimWarning?.startsWith('Not saved yet') && updates(ws).some((u) => u.includes('the ERP saved nothing in this turn')),
  'a "saved" with nothing saved shows Not saved yet and makes the agent correct itself')
msg(ws, { serverContent: { inputTranscription: { text: 'sari', finished: true } } })
check(!state.claimWarning, 'the warning clears when the user speaks again')
// A failed tool goes back to the model as a failure, never as silence or success.
setHandler(((base) => (path, body) => path === '/agent/live/tool' ? Promise.reject(Object.assign(new Error('That claim is no longer open.'), { status: 404 })) : base(path, body))(handlerRef))
msg(ws, { toolCall: { functionCalls: [{ id: 'f1', name: 'draft_erp_action', args: {} }] } }); await sleep(30)
const failed = ws.sent.filter((m) => m.toolResponse).at(-1)?.toolResponse.functionResponses[0]?.response
check(failed?.status === 'failed' && failed.record_saved === false && String(failed.say).includes('Nothing was saved'), 'a failed tool is reported to the model with status failed')
setHandler(handlerRef)
await sleep(1600)
const eventPosts = calls.filter((c) => c.path === '/agent/live/events')
const logged = eventPosts.flatMap((c) => c.body.events.map((e) => e.kind))
check(['user_turn', 'agent_turn', 'claim', 'update', 'barge_in'].every((k) => logged.includes(k)), 'turns, updates, barge-in and claims are sent to the event log')
check(eventPosts.every((c) => typeof c.body.client_now === 'string'), 'event batches carry client_now for server clock alignment')

msg(ws, { sessionResumptionUpdate: { resumable: true, newHandle: 'h1' } })
s['liveSince'] = Date.now() - 61_000; s['reconnects'] = 3
ws.onclose({ code: 1006 }); await sleep(20)
check(sockets.length === 2 && calls.some((c) => c.body?.resume_handle === 'h1'), 'a call that stayed up gets its reconnect budget back and resumes')
const ws2 = sockets[1]; msg(ws2, { setupComplete: {} })
msg(ws2, { sessionResumptionUpdate: { resumable: true, newHandle: 'h2' } })
msg(ws2, { goAway: { timeLeft: '10s' } }); await sleep(20)
check(sockets.length === 3 && calls.some((c) => c.body?.resume_handle === 'h2'), 'goAway reconnects at once when the call is quiet')
const ws3 = sockets[2]; msg(ws3, { setupComplete: {} })
await sleep(1300)
check(sockets.flatMap(updates).some((u) => u.includes('Documents attached')), 'news held while the user was speaking is sent once they have been quiet a moment')
s['erpUpdate']('probe news'); await sleep(50)
check(updates(ws3).some((u) => u.includes('probe news')), 'news goes as clientContent on the resumed connection')
ws3.onclose({ code: 1007 }); await sleep(20)
const ws4 = sockets[3]; msg(ws4, { setupComplete: {} })
s['erpUpdate']('later news'); await sleep(50)
check(ws4.sent.some((m) => m.realtimeInput?.text?.includes('later news')) && !updates(ws4).length, 'if the model refuses mid-call content, news falls back to plain text')
ws4.onclose({ code: 1007 }); await sleep(20)
check(sockets.length === 4 && state.phase !== 'live', 'a fourth drop within a minute is over the reconnect budget: the call stops instead of looping')
s.stop()

listening = 'hold'; nodes = {}
let hstate
const h = new VoiceSession({ state: (v) => { hstate = v }, done() {}, userTurn() {} })
await h.start(null, 'manual'); await sleep(5)
const hw = sockets.at(-1); msg(hw, { setupComplete: {} })
mic(0.2)
check(audioSent(hw).length === 0 && hstate.listening === 'hold', 'hold to talk sends nothing until held')
h.holdStart(); mic(0.2); mic(0.2); h.holdEnd(); mic(0.2)
const kinds = hw.sent.filter((m) => m.realtimeInput).map((m) => Object.keys(m.realtimeInput)[0])
check(JSON.stringify(kinds) === JSON.stringify(['activityStart', 'audio', 'audio', 'activityEnd']), 'hold sends activityStart, audio while held, then activityEnd')
h.stop()
await sleep(30)
const endPost = calls.find((c) => c.path === '/agent/live/end')
check(endPost?.body?.from_events === true, 'ending a call asks the server to author the transcript from the event log')

// In-flight tool reply across a reconnect: card still updates and the outcome flushes as an [ERP update] on the resumed socket, never as an orphaned toolResponse.
listening = 'auto'; nodes = {}
let rstate, releaseTool
const rSocketsStart = sockets.length
setHandler((path, body) => {
  if (path === '/agent/live/tool' && body.id === 'inflight-1') {
    return new Promise((resolve) => {
      releaseTool = () => resolve({ result: { prepared: true, status: 'awaiting_confirmation' }, card: { type: 'confirm', token: 'T3', title: 'PO draft' }, voice_confirmation: 'confirm purchase order', sequence: 1, workflow: true, screen: null })
    })
  }
  return handlerRef(path, body)
})
const r = new VoiceSession({ state: (v) => { rstate = v }, done() {}, userTurn() {} })
await r.start(null, 'manual'); await sleep(10)
const rw1 = sockets[rSocketsStart]; msg(rw1, { setupComplete: {} })
msg(rw1, { sessionResumptionUpdate: { resumable: true, newHandle: 'h-inflight' } })
msg(rw1, { toolCall: { functionCalls: [{ id: 'inflight-1', name: 'draft_purchase_order', args: {} }] } })
await sleep(350) // let the 300 ms transcript wait finish so the HTTP call is in flight
rw1.onclose({ code: 1006 }); await sleep(20)
const rw2 = sockets[rSocketsStart + 1]; msg(rw2, { setupComplete: {} })
releaseTool(); await sleep(50)
const orphanedToolResp = rw2.sent.some((m) => m.toolResponse)
check(rstate.workflowCard?.token === 'T3' && !orphanedToolResp && updates(rw2).some((u) => u.includes('Completed draft_purchase_order while reconnecting')),
  'an in-flight tool reply that finishes after a reconnect updates the card and flushes as an ERP update, not an orphaned toolResponse')
r.stop(); await sleep(20)
setHandler(handlerRef)

for (const [ok, what] of results) console.log(`${ok ? 'PASS' : 'FAIL'} ${what}`)
console.log(`${results.filter(([ok]) => ok).length} of ${results.length} browser checks passed`)
rmSync(out, { recursive: true, force: true })
process.exit(process.exitCode ?? 0)
