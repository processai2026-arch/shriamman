// Live Talk browser check: drives the real VoiceSession (src/components/agent/liveVoice.ts) against a fake Google
// socket, microphone, speaker and ERP API. Run from frontend/: npm run check:live
import { build } from 'esbuild'
import { fileURLToPath } from 'node:url'
import { dirname, join } from 'node:path'
import { mkdtempSync, rmSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { webcrypto } from 'node:crypto'
globalThis.crypto ??= webcrypto
const here = dirname(fileURLToPath(import.meta.url))
const out = mkdtempSync(join(tmpdir(), 'live-voice-check-'))
await build({ stdin: { contents: "export { VoiceSession, claims } from './src/components/agent/liveVoice'\nexport { calls, setHandler } from './scripts/live-voice-check/api-stub'\n",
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

const { VoiceSession, claims, calls, setHandler } = await import(join(out, 'live.mjs'))
const SILENCE = btoa(String.fromCharCode(...new Uint8Array(640)))
const loud = () => new Uint8Array(640).fill(7).buffer
const msg = (sock, m) => sock.onmessage({ data: JSON.stringify(m) })
const audioSent = (sock) => sock.sent.filter((m) => m.realtimeInput?.audio).map((m) => m.realtimeInput.audio.data)
const updates = (sock) => sock.sent.filter((m) => m.clientContent).map((m) => m.clientContent.turns[0].parts[0].text)
let listening = 'auto'
const handlerRef = (path, body) => {
  if (path === '/agent/live/session') return { token: 't', model: 'models/x', conversation_id: 9, ws_url: 'wss://example.test/ws', listening,
    durable: true, expires_at: new Date(Date.now() + 900_000).toISOString() }
  if (path === '/agent/live/events') return { saved: body.events.length, acknowledged: body.events.length }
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
for (let i = 0; i < 2; i++) mic(0.2)
check(!nodes['voice-playback'].port.sent.includes('clear'), 'a very short transient sound (40 ms) does not cut the agent off')
for (let i = 0; i < 2; i++) mic(0.2)
const flushed = audioSent(ws).slice(before + 5)
check(nodes['voice-playback'].port.sent.includes('clear') && flushed.length >= 4 && flushed.some((d) => d !== SILENCE), 'short Tamil speech ("illa", 80 ms) over the agent barges in and flushes held-back audio')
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

// H1: A spoken correction while an approval confirm card is open must NOT be discarded while /turn is in flight.
let h1State, releaseH1Turn
const h1Start = sockets.length
const h1ToolCalls = []
setHandler((path, body) => {
  if (path === '/agent/live/tool' && body.id === 'h1-init') {
    return { result: { prepared: true, weight_kg: 500 }, card: { type: 'confirm', token: 'TH1-OLD', title: 'Arrival 500kg' },
      voice_confirmation: 'confirm arrival', sequence: 1, workflow: true, screen: null }
  }
  if (path === '/agent/live/turn') {
    return new Promise((resolve) => { releaseH1Turn = () => resolve({ decided: null }) })
  }
  if (path === '/agent/live/tool' && body.id === 'h1-corr') {
    h1ToolCalls.push(body)
    return { result: { prepared: true, weight_kg: 520 }, card: { type: 'confirm', token: 'TH1-NEW', title: 'Arrival 520kg' },
      voice_confirmation: 'confirm arrival 520', sequence: 2, workflow: true, screen: null }
  }
  return handlerRef(path, body)
})
const s1 = new VoiceSession({ state: (v) => { h1State = v }, done() {}, userTurn() {} })
await s1.start(null, 'manual'); await sleep(5)
const sw1 = sockets[h1Start]; msg(sw1, { setupComplete: {} })
msg(sw1, { toolCall: { functionCalls: [{ id: 'h1-init', name: 'draft_lorry_arrival', args: {} }] } }); await sleep(20)
msg(sw1, { serverContent: { turnComplete: true } })
msg(sw1, { serverContent: { inputTranscription: { text: 'Weight 520 kg maathu', finished: true } } })
await sleep(10)
msg(sw1, { toolCall: { functionCalls: [{ id: 'h1-corr', name: 'draft_lorry_arrival', args: { weight: 520 } }] } })
await sleep(20)
releaseH1Turn?.(); await sleep(40)
const h1Resp = sw1.sent.filter((m) => m.toolResponse).flatMap((m) => m.toolResponse.functionResponses).find((r) => r.id === 'h1-corr')
check(h1ToolCalls.length === 1 && h1Resp?.response?.weight_kg === 520 && h1State.workflowCard?.token === 'TH1-NEW',
  'H1: a spoken correction while a confirm card is open reaches its tool instead of being suppressed as handled_by_erp')
s1.stop(); await sleep(20)
setHandler(handlerRef)

// H4: Failed /events upload is kept in eventLog and retried before /end; permanent failure falls back to client transcript.
let h4Attempts = 0
let h4EndBodies = []
const h4Start = sockets.length
let h4Done = false
const s4a = new VoiceSession({ state() {}, done() { h4Done = true }, userTurn() {} })
setHandler((path, body) => {
  if (path === '/agent/live/events' && body.session_id === s4a['id']) {
    h4Attempts++
    if (h4Attempts <= 2) return Promise.reject(Object.assign(new Error('Temp events outage'), { status: 503 }))
    return { saved: body.events.length, acknowledged: body.events.length }
  }
  if (path === '/agent/live/end' && body.session_id === s4a['id']) {
    h4EndBodies.push({ body, eventsOkAtEnd: h4Attempts >= 3 })
    return { ok: true }
  }
  return handlerRef(path, body)
})
await s4a.start(null, 'manual'); await sleep(5)
const sw4a = sockets[h4Start]; msg(sw4a, { setupComplete: {} })
msg(sw4a, { serverContent: { inputTranscription: { text: 'First line saved', finished: true } } }); await sleep(20)
// Trigger event timer + stop: first two /agent/live/events requests reject (initial + post() retry), then finish() drains cleanly before /end.
s4a.stop()
for (let i = 0; i < 60 && !h4Done; i++) await sleep(50)
check(h4EndBodies.length === 1 && h4EndBodies[0].eventsOkAtEnd && h4EndBodies[0].body.from_events === true
  && h4EndBodies[0].body.expected_turns === 1 && h4EndBodies[0].body.event_seq >= 1,
  'H4a: failed /agent/live/events batch is retained, retried before /end, and /end receives complete expected_turns + event_seq')

// Persistent /events outage -> from_events must be false and client transcript preserved
h4EndBodies = []
const h4bStart = sockets.length
let h4bDone = false
const s4b = new VoiceSession({ state() {}, done() { h4bDone = true }, userTurn() {} })
setHandler((path, body) => {
  if (path === '/agent/live/events' && body.session_id === s4b['id']) return Promise.reject(Object.assign(new Error('Persistent events outage'), { status: 503 }))
  if (path === '/agent/live/end' && body.session_id === s4b['id']) { h4EndBodies.push(body); return { ok: true } }
  return handlerRef(path, body)
})
await s4b.start(null, 'manual'); await sleep(5)
const sw4b = sockets[h4bStart]; msg(sw4b, { setupComplete: {} })
msg(sw4b, { serverContent: { inputTranscription: { text: 'Never drop this speech', finished: true } } }); await sleep(20)
s4b.stop()
for (let i = 0; i < 40 && !h4bDone; i++) await sleep(50)
check(h4EndBodies.length === 1 && h4EndBodies[0].from_events === false
  && h4EndBodies[0].transcript.some((e) => e.role === 'user' && e.text.includes('Never drop this speech')),
  'H4b: when /agent/live/events fails persistently, /end uses from_events=false and preserves client transcript')
setHandler(handlerRef)

// H5: toolCall arriving right before reconnect while still awaiting /turn never sends stale toolResponse onto new socket,
// replaying the same call ID returns stored result without re-running /tool, and flushUpdates does not drop on closed socket.
let releaseH5Turn, releaseH5Tool
let h5ToolHits = 0
const h5Start = sockets.length
setHandler((path, body) => {
  if (path === '/agent/live/turn') return new Promise((resolve) => { releaseH5Turn = () => resolve({ decided: null }) })
  if (path === '/agent/live/tool' && body.id === 'race-h5') {
    h5ToolHits++
    return new Promise((resolve) => {
      releaseH5Tool = () => resolve({ result: { prepared: true, ok: true }, card: { type: 'confirm', token: 'T-H5', title: 'Race H5' },
        voice_confirmation: 'confirm h5', sequence: 1, workflow: true, screen: null })
    })
  }
  return handlerRef(path, body)
})
const s5 = new VoiceSession({ state() {}, done() {}, userTurn() {} })
await s5.start(null, 'manual'); await sleep(5)
const w5a = sockets[h5Start]; msg(w5a, { setupComplete: {} })
msg(w5a, { sessionResumptionUpdate: { resumable: true, newHandle: 'h5-handle' } })
msg(w5a, { serverContent: { inputTranscription: { text: 'Update supplier weight', finished: true } } })
msg(w5a, { toolCall: { functionCalls: [{ id: 'race-h5', name: 'draft_purchase_order', args: {} }] } })
await sleep(15)
w5a.onclose({ code: 1006 }); await sleep(20)
const w5b = sockets[h5Start + 1]; msg(w5b, { setupComplete: {} })
releaseH5Turn?.(); await sleep(340) // wait for 300ms transcript window so /tool is in flight
releaseH5Tool?.(); await sleep(1250) // allow flushUpdates 1200ms post-user-words quiet window to clear
const orphanedH5 = w5b.sent.some((m) => m.toolResponse)
// Replay same toolCall ID on new socket -> must return stored response cleanly without re-calling /tool
msg(w5b, { toolCall: { functionCalls: [{ id: 'race-h5', name: 'draft_purchase_order', args: {} }] } }); await sleep(30)
const replayResp = w5b.sent.filter((m) => m.toolResponse).flatMap((m) => m.toolResponse.functionResponses).find((r) => r.id === 'race-h5')
w5b.readyState = 3
s5['erpUpdate']('queued while closed'); await sleep(30)
w5b.readyState = 1; await sleep(450)
check(!orphanedH5 && updates(w5b).some((u) => u.includes('Completed draft_purchase_order while reconnecting'))
  && h5ToolHits === 1 && replayResp?.response?.ok === true
  && updates(w5b).some((u) => u.includes('queued while closed')),
  'H5: toolCall across /turn + reconnect avoids orphan toolResponse, deduplicates replayed ID, and does not drop ERP updates on closed socket')
s5.stop(); await sleep(20)
setHandler(handlerRef)

// H6 (Hold-to-talk): goAway deferred while holding, unexpected close clears hold without orphan activityEnd, and hold downgrade stops cleanly.
listening = 'hold'
let h6State, h6DoneError
const h6Calls = []
const h6Start = sockets.length
let h6ResumeListening = 'hold'
setHandler((path, body) => {
  if (path === '/agent/live/session') {
    h6Calls.push(body)
    return { token: 't', model: 'models/x', conversation_id: 9, ws_url: 'wss://example.test/ws',
      listening: body.resume_handle ? h6ResumeListening : 'hold', durable: true, expires_at: new Date(Date.now() + 900_000).toISOString() }
  }
  return handlerRef(path, body)
})
const s6 = new VoiceSession({ state: (v) => { h6State = v }, done(_id, err) { h6DoneError = err }, userTurn() {} })
await s6.start(null, 'manual'); await sleep(5)
const w6a = sockets[h6Start]; msg(w6a, { setupComplete: {} })
msg(w6a, { sessionResumptionUpdate: { resumable: true, newHandle: 'h6-handle' } })
s6.holdStart()
msg(w6a, { goAway: { timeLeft: '10s' } }); await sleep(30)
const deferredDuringHold = sockets.length === h6Start + 1
s6.holdEnd(); await sleep(30)
// Socket must stay open right after holdEnd so trailing transcription arrives before reconnecting.
const keptOpenForTranscript = sockets.length === h6Start + 1
msg(w6a, { serverContent: { inputTranscription: { text: 'held utterance', finished: true }, turnComplete: true } }); await sleep(50)
const resumedAfterRelease = sockets.length === h6Start + 2
const w6b = sockets[h6Start + 1]; msg(w6b, { setupComplete: {} })
s6.holdStart()
w6b.onclose({ code: 1006 }); await sleep(20)
const w6c = sockets[h6Start + 2]; msg(w6c, { setupComplete: {} })
s6.holdEnd(); await sleep(20)
const orphanEnd = w6c.sent.some((m) => m.realtimeInput?.activityEnd)
// Now verify hold downgrade on resume stops cleanly instead of silent open mic
msg(w6c, { sessionResumptionUpdate: { resumable: true, newHandle: 'h6-downgrade' } })
h6ResumeListening = 'auto'
w6c.onclose({ code: 1006 }); await sleep(30)
check(deferredDuringHold && keptOpenForTranscript && resumedAfterRelease && !orphanEnd && h6State.phase !== 'live' && String(h6DoneError).includes('Hold-to-talk'),
  'H6: goAway defers during hold and trailing transcript, disconnect during hold emits no orphan activityEnd, and hold downgrade stops cleanly')
s6.stop(); await sleep(20)

// H7: Durable session proactively renews before expires_at without failing on short TTL.
listening = 'auto'
let h7Sessions = 0
const h7Start = sockets.length
setHandler((path, body) => {
  if (path === '/agent/live/session') {
    h7Sessions++
    return {
      token: 't', model: 'models/x', conversation_id: 9, ws_url: 'wss://example.test/ws',
      listening: 'auto', durable: true,
      expires_at: new Date(Date.now() + (h7Sessions === 1 ? 220 : 900_000)).toISOString(),
    }
  }
  return handlerRef(path, body)
})
const s7 = new VoiceSession({ state() {}, done() {}, userTurn() {} })
await s7.start(null, 'manual'); await sleep(5)
const w7a = sockets[h7Start]; msg(w7a, { setupComplete: {} })
msg(w7a, { sessionResumptionUpdate: { resumable: true, newHandle: 'h7-handle' } })
await sleep(320)
check(h7Sessions === 2 && sockets.length === h7Start + 2, 'H7: durable Live session proactively renews before server expires_at')
s7.stop(); await sleep(20)
setHandler(handlerRef)

// H27: Private values (phone, postal address, GSTIN, PAN, email) never leak into [ERP update] messages sent to Google,
// even when the server advances workflowCard to a non-private next field (e.g. opening_balance).
const h27Start = sockets.length
let h27ToolSeq = 0
setHandler((path, body) => {
  if (path === '/agent/live/tool' && body.name === 'purchase_answer') {
    h27ToolSeq++
    const nextField = h27ToolSeq === 1 ? 'address' : 'opening_balance'
    return {
      result: { status: 'question', record_saved: false, erp_state: { question: { field: nextField, text: nextField + '?' } } },
      card: { type: 'purchase_question', field: nextField, text: nextField + '?', step_id: 'step-' + nextField },
      voice_confirmation: null, sequence: h27ToolSeq, workflow: true, screen: null,
    }
  }
  if (path === '/agent/live/turn') {
    return {
      decided: 'answer', call_id: 'h27-turn', answer: 'Postal address: 12 Secret Masi Street',
      reply: {
        result: { status: 'question', record_saved: false, erp_state: { question: { field: 'opening_balance', text: 'Opening?' } } },
        card: { type: 'purchase_question', field: 'opening_balance', text: 'Opening?', step_id: 'step-open' },
        voice_confirmation: null, sequence: 3, workflow: true, screen: null,
      },
    }
  }
  return handlerRef(path, body)
})
const s27 = new VoiceSession({ state() {}, done() {}, userTurn() {} })
await s27.start(null, 'manual'); await sleep(5)
const w27 = sockets[h27Start]; msg(w27, { setupComplete: {} })
s27.answer('Phone: 9876543210'); await sleep(40)
s27.answer('Postal address: 42 Private Avenue'); await sleep(40)
msg(w27, { serverContent: { turnComplete: true } })
msg(w27, { serverContent: { inputTranscription: { text: '12 Secret Masi Street', finished: true } } }); await sleep(1300)
const u27 = updates(w27).join('\n')
check(updates(w27).length >= 3 && !u27.includes('9876543210') && !u27.includes('42 Private Avenue') && !u27.includes('Secret Masi Street'),
  'H27: screen & spoken private answers send no raw phone or address values into [ERP update] frames even when next card is opening_balance')
s27.stop(); await sleep(20)
setHandler(handlerRef)

// H6: holdEnd() during goAwayPending does NOT synchronously close the socket before trailing transcription arrives.
const h6HoldStart = sockets.length
setHandler((path, body) => {
  if (path === '/agent/live/session') {
    return { ...handlerRef(path, body), listening: 'hold', durable: true }
  }
  return handlerRef(path, body)
})
const s6Hold = new VoiceSession({ state() {}, done() {}, userTurn() {} })
await s6Hold.start(null, 'manual'); await sleep(5)
const w6Hold = sockets[h6HoldStart]; msg(w6Hold, { setupComplete: {} })
msg(w6Hold, { sessionResumptionUpdate: { resumable: true, newHandle: 'h6-handle' } })
s6Hold.holdStart()
msg(w6Hold, { goAway: { timeLeft: '10s' } })
s6Hold.holdEnd()
check(sockets.length === h6HoldStart + 1 && w6Hold.readyState === 1,
  'H6: holdEnd() keeps socket open for trailing transcription instead of synchronously reconnecting')
s6Hold.stop(); await sleep(20)
setHandler(handlerRef)

// H1 & H7: working state reflects in-flight tools, and HTTP 410 from /turn stops the session immediately.
const h7bStart = sockets.length
let sawWorkingTrue = false
let stoppedOn410 = false
setHandler((path, body) => {
  if (path === '/agent/live/turn') {
    const err = new Error('Live voice has ended.')
    err.status = 410
    throw err
  }
  if (path === '/agent/live/tool') {
    return new Promise((resolve) => setTimeout(() => resolve({
      result: { status: 'answered', ok: true }, card: null, voice_confirmation: null, sequence: 1, workflow: false, screen: null,
    }), 30))
  }
  return handlerRef(path, body)
})
const s7b = new VoiceSession({
  state(st) { if (st.working) sawWorkingTrue = true },
  done(_cid, err) { if (err && err.includes('ended')) stoppedOn410 = true },
  userTurn() {},
})
await s7b.start(null, 'manual'); await sleep(5)
const w7b = sockets[h7bStart]; msg(w7b, { setupComplete: {} })
msg(w7b, { toolCall: { functionCalls: [{ id: 'w1', name: 'draft_purchase_plan', args: { load_id: 1, disposition: 'storage' } }] } })
await sleep(60)
check(sawWorkingTrue, 'H1: VoiceState.working becomes true while a tool call is in flight')
msg(w7b, { serverContent: { inputTranscription: { text: 'yes', finished: true }, turnComplete: true } })
await sleep(100)
check(stoppedOn410, 'H7: HTTP 410 from /turn stops the Live session cleanly instead of leaving mic open')
setHandler(handlerRef)

// M3: Clause-level claim guard in liveVoice.ts catches post-negation save claims (with or without comma) while ignoring negative/conditional lines.
const m3Lists = {
  saved: ['saved', 'confirmed', 'save panniten', 'பதிவு செய்தேன்', 'பதிவு பண்ணிட்டேன்'],
  changed: ['updated', 'done'],
  not: ['not', 'not confirmed', 'illa', 'இல்லை', 'once', 'if you', 'will', '?'],
}
check(claims('Shortage illa, payment save panniten.', m3Lists).saved.length === 1
  && claims('Shortage illa payment save panniten', m3Lists).saved.length === 1
  && claims('இல்லை, பதிவு செய்தேன்.', m3Lists).saved.length === 1
  && claims('பதிவு பண்ணிட்டேன்.', m3Lists).saved.length === 1
  && claims('PO not confirmed.', m3Lists).saved.length === 0
  && claims('Once you confirm, it will be saved.', m3Lists).saved.length === 0,
  'M3: clause-level claim guard handles Tamil/Tanglish corrections (punctuated & unpunctuated), negation and conditionals accurately')

// Mid-draft document upload (refresh_arrival_draft: true) auto-invokes draft_lorry_arrival with args: {}, updates workflowCard, and sends single arrival-refreshed [ERP update] without Evidence status spam.
let midState
const midStart = sockets.length
const midToolCalls = []
setHandler((path, body) => {
  if (path === '/agent/live/documents') {
    return {
      documents: [{ id: 1, parent_id: null, type: 'lorry_receipt', status: 'read', load_id: null, match_status: 'unmatched' }],
      arrival_load_id: null,
      refresh_arrival_draft: true,
    }
  }
  if (path === '/agent/live/tool') {
    midToolCalls.push(body)
    return {
      result: { status: 'awaiting_confirmation', prepared: true },
      card: { type: 'confirm', token: 'T-MID-DOC', title: 'Lorry TN30BS3659 arrival' },
      voice_confirmation: 'confirm arrival',
      sequence: 1,
      workflow: true,
      screen: null,
    }
  }
  return handlerRef(path, body)
})
const sMid = new VoiceSession({ state: (v) => { midState = v }, done() {}, userTurn() {} })
await sMid.start(null, 'manual'); await sleep(5)
const wMid = sockets[midStart]; msg(wMid, { setupComplete: {} })
sMid.attachEvidence([{ file: { name: 'lr.pdf' }, category: 'general' }])
await sleep(80)
const midUpdates = updates(wMid)
check(midToolCalls.length === 1
  && midToolCalls[0].name === 'draft_lorry_arrival'
  && JSON.stringify(midToolCalls[0].args) === '{}'
  && midState.workflowCard?.token === 'T-MID-DOC'
  && midUpdates.length === 1
  && midUpdates[0].includes('Lorry arrival details were read from the uploaded document')
  && !midUpdates.some((u) => u.includes('Evidence status:')),
  'Mid-draft document upload refreshes draft_lorry_arrival with args:{}, updates workflowCard, and emits one arrival-refreshed update without Evidence status spam')
sMid.stop(); await sleep(20)
setHandler(handlerRef)

// Claim guard with updated glossary entries (Tamil/Tanglish record & register saves, while error reporting is ignored)
const liveClaimLists = {
  saved: ['saved', 'confirmed', 'save panniten', 'record pannen', 'register aayiduchu', 'பதிவு செய்தேன்', 'பதிவு செய்துவிட்டேன்', 'பதிவு பண்ணிட்டேன்'],
  changed: ['updated', 'done', 'aagiduchu'],
  not: ['not', 'not confirmed', 'illa', 'இல்லை', 'once', 'if you', 'will', 'error', '?'],
}
check(claims('பதிவு செய்துவிட்டேன்', liveClaimLists).saved.length === 1
  && claims('Developer-ku petition record pannen.', liveClaimLists).saved.length === 1
  && claims('Ref 3791 lorry register aayiduchu.', liveClaimLists).saved.length === 1
  && claims('Adhu error aagiduchu.', liveClaimLists).saved.length === 0
  && claims('Adhu error aagiduchu.', liveClaimLists).changed.length === 0,
  'Claim guard flags Tamil/Tanglish பதிவு செய்துவிட்டேன், record pannen & register aayiduchu as saved while ignoring Adhu error aagiduchu.')

// Parallel startup & strict Ready gate: WebSocket opens immediately while getUserMedia is pending,
// and VoiceSession stays in phase=connecting (hiding briefing_card and holding mic) until BOTH setupComplete AND audioReady finish.
const origGetUserMedia = navigator.mediaDevices.getUserMedia
let releaseReadyMic
navigator.mediaDevices.getUserMedia = (c) => {
  micConstraints = c
  return new Promise((resolve) => {
    releaseReadyMic = () => resolve({ getTracks: () => [track], getAudioTracks: () => [track] })
  })
}
let readyState
const readySocketsStart = sockets.length
setHandler((path, body) => {
  if (path === '/agent/live/session') {
    return {
      ...handlerRef(path, body),
      briefing_card: { type: 'table', briefing: true, title: "What's pending", columns: ['Item', ''], rows: [['Ref 3791', 'Due today']] },
    }
  }
  return handlerRef(path, body)
})
nodes = {}
const sReady = new VoiceSession({ state: (v) => { readyState = v }, done() {}, userTurn() {} })
const startPromise = sReady.start(null, 'manual')
await sleep(15)
const wsOpenedWhileMicPending = sockets.length === readySocketsStart + 1
const wReady = sockets[readySocketsStart]
msg(wReady, { setupComplete: {} })
await sleep(10)
const gatedBeforeMicReady = readyState.phase === 'connecting' && readyState.cards.length === 0
releaseReadyMic()
await startPromise
await sleep(10)
const liveOnceBothReady = readyState.phase === 'live' && readyState.cards.length === 1 && readyState.cards[0].card.briefing === true
check(wsOpenedWhileMicPending && gatedBeforeMicReady && liveOnceBothReady,
  'Parallel startup opens WebSocket while mic loads and gates phase=live + briefing_card until BOTH setupComplete and audioReady complete')
sReady.stop(); await sleep(20)
navigator.mediaDevices.getUserMedia = origGetUserMedia

// Reverse ordering: mic audio chunks arriving after getUserMedia resolves but BEFORE setupComplete are never sent to Google,
// and briefing_card appears only after setupComplete flips phase to live.
let revState
const revSocketsStart = sockets.length
nodes = {}
const sRev = new VoiceSession({ state: (v) => { revState = v }, done() {}, userTurn() {} })
await sRev.start(null, 'manual'); await sleep(10)
const wRev = sockets[revSocketsStart]
const gatedBeforeSetup = revState.phase === 'connecting' && revState.cards.length === 0
mic(0.2); mic(0.2)
const sentWhileConnecting = audioSent(wRev).length
msg(wRev, { setupComplete: {} })
await sleep(10)
mic(0.2)
const sentAfterLive = audioSent(wRev).length
check(gatedBeforeSetup && sentWhileConnecting === 0 && revState.phase === 'live' && revState.cards[0]?.card?.briefing === true && sentAfterLive === 1,
  'Strict Ready gate drops mic audio and hides briefing_card before setupComplete, then goes live immediately once setupComplete arrives')
sRev.stop(); await sleep(20)
setHandler(handlerRef)

// Initial briefing card identity & mobile Live Talk photo evidence upload
let camState, camDoneErr
const camSocketsStart = sockets.length
setHandler((path, body) => {
  if (path === '/agent/live/session') {
    return {
      ...handlerRef(path, body),
      briefing_card: { type: 'table', briefing: true, title: "What's pending", columns: ['Item', ''], rows: [['Ref 3791', 'Due today']] },
    }
  }
  if (path === '/agent/live/documents') {
    return {
      documents: [{ id: 1, parent_id: null, type: 'general', status: 'read', load_id: null, match_status: 'unmatched' }],
      arrival_load_id: null,
    }
  }
  return handlerRef(path, body)
})
nodes = {}
const sCam = new VoiceSession({ state: (v) => { camState = v }, done(_cid, err) { camDoneErr = err }, userTurn() {} })
await sCam.start(null, 'manual'); await sleep(10)
const wCam = sockets[camSocketsStart]; msg(wCam, { setupComplete: {} }); await sleep(10)
const seededBriefing = camState.phase === 'live' && camState.cards.length === 1
  && camState.cards[0]?.id === 'initial-briefing' && camState.cards[0]?.card?.briefing === true
let attachThrew = false
try {
  sCam.attachEvidence([{ file: { name: 'lorry-photo.jpg' }, category: 'general' }])
} catch {
  attachThrew = true
}
await sleep(80)
const camDocCall = calls.some((c) => c.path === '/agent/live/documents' && c.body?.session_id === sCam['id'] && Array.isArray(c.body?.document_ids) && c.body.document_ids[0] === 1)
const camUpdates = updates(wCam)
check(seededBriefing
  && !attachThrew && !camDoneErr && !camState.error && !camState.workflowError
  && camDocCall
  && camState.evidence?.uploading === false && camState.evidence?.retry === false
  && camState.evidence?.message?.includes('1 attached to Talk')
  && camUpdates.some((u) => u.includes('Evidence status:') && u.includes('"id":1')),
  'Initial briefing_card seeds id="initial-briefing" with briefing=true and Live Talk attachEvidence uploads lorry photo without error')
sCam.stop(); await sleep(20)
setHandler(handlerRef)

// Adaptive noise gate: steady phone AGC room hiss is gated to pure SILENCE so Google's VAD triggers in ~1s instead of stalling 6-15s,
// while real speech flushes 160ms pre-roll + speech and closes back to SILENCE after 320ms hangover.
nodes = {}
const gateSocketsStart = sockets.length
const sGate = new VoiceSession({ state() {}, done() {}, userTurn() {} })
await sGate.start(null, 'manual'); await sleep(10)
const wGate = sockets[gateSocketsStart]; msg(wGate, { setupComplete: {} }); await sleep(10)
for (let i = 0; i < 12; i++) mic(0.005)
const idleHissAllSilence = audioSent(wGate).length === 12 && audioSent(wGate).every((d) => d === SILENCE)
const beforeSpeech = audioSent(wGate).length
mic(0.08); mic(0.09)
const afterSpeech = audioSent(wGate).slice(beforeSpeech)
const flushedPreRollAndSpeech = afterSpeech.length === 10 && afterSpeech.every((d) => d !== SILENCE)
for (let i = 0; i < 20; i++) mic(0.005)
const trailing = audioSent(wGate).slice(-4)
const closedBackToSilence = trailing.every((d) => d === SILENCE)
check(idleHissAllSilence && flushedPreRollAndSpeech && closedBackToSilence,
  'Adaptive noise gate sends SILENCE during phone AGC hiss, flushes 160ms pre-roll on speech, and returns to SILENCE after 320ms hangover')
sGate.stop(); await sleep(20)

// Adaptive noise gate in a noisier fan room (level=0.015): settles noise floor and gates steady fan hum to SILENCE while still passing speech.
nodes = {}
const fanSocketsStart = sockets.length
const sFan = new VoiceSession({ state() {}, done() {}, userTurn() {} })
await sFan.start(null, 'manual'); await sleep(10)
const wFan = sockets[fanSocketsStart]; msg(wFan, { setupComplete: {} }); await sleep(10)
for (let i = 0; i < 180; i++) mic(0.015)
const fanSettled = audioSent(wFan).slice(-5).every((d) => d === SILENCE)
const beforeFanSpeech = audioSent(wFan).length
mic(0.09)
const fanSpeechPassed = audioSent(wFan).slice(beforeFanSpeech).some((d) => d !== SILENCE)
check(fanSettled && fanSpeechPassed,
  'Adaptive noise gate adapts to steady fan noise (0.015 RMS) and gates it to SILENCE while still passing real speech')
sFan.stop(); await sleep(20)

// Option 3: Dual-Model Talker + Thinker (non_blocking_tools, state.thinking, WHEN_IDLE/SILENT scheduling, resume, and resume_purchase follow-up)
nodes = {}
let talkerState
let sawThinkingTrue = false
let releaseAskErp
const talkerStart = sockets.length
setHandler((path, body) => {
  if (path === '/agent/live/session') {
    return {
      ...handlerRef(path, body),
      design: 'talker',
      non_blocking_tools: true,
    }
  }
  if (path === '/agent/live/tool' && body.name === 'ask_erp') {
    if (body.id === 'ask-1') {
      return new Promise((resolve) => {
        releaseAskErp = () => resolve({
          result: { status: 'answered', say: 'Urad dal stock is 120 bags.', record_saved: false, safe_propose_only: true },
          card: null, voice_confirmation: null, sequence: 1, workflow: false, screen: null,
        })
      })
    }
    if (body.id === 'ask-resumed') {
      return {
        result: { status: 'answered', say: 'Resumed ok.', record_saved: false, safe_propose_only: true },
        card: null, voice_confirmation: null, sequence: 3, workflow: false, screen: null,
      }
    }
    return {
      result: { status: 'awaiting_confirmation', prepared: true },
      card: { type: 'confirm', token: 'T-TALK-1', title: 'Confirm purchase' },
      voice_confirmation: 'confirm purchase',
      sequence: 2,
      workflow: true,
      screen: null,
    }
  }
  if (path === '/agent/live/turn' && body.card_token === 'T-TALK-1') {
    return {
      decided: 'confirm',
      call_id: 'ask-card',
      result: {
        text: 'Vendor saved.',
        card: { type: 'vendor' },
        declined: false,
        resume_purchase: true,
      },
    }
  }
  return handlerRef(path, body)
})
const sTalker = new VoiceSession({
  state: (v) => { talkerState = v; if (v.thinking) sawThinkingTrue = true },
  done() {},
  userTurn() {},
})
await sTalker.start(null, 'manual'); await sleep(10)
const wTalker = sockets[talkerStart]; msg(wTalker, { setupComplete: {} }); await sleep(10)
check(talkerState.design === 'talker' && !talkerState.thinking, 'Option 3: start() with design=talker sets state.design="talker"')

msg(wTalker, { toolCall: { functionCalls: [{ id: 'ask-1', name: 'ask_erp', args: { request: 'stock evlo?' } }] } })
await sleep(20)
const thinkingWhileInFlight = sawThinkingTrue && talkerState.thinking === true
releaseAskErp(); await sleep(30)
const ask1Resp = wTalker.sent.filter((m) => m.toolResponse).flatMap((m) => m.toolResponse.functionResponses).find((r) => r.id === 'ask-1')
check(thinkingWhileInFlight && talkerState.thinking === false && ask1Resp?.scheduling === 'WHEN_IDLE',
  'Option 3: state.thinking flips true while ask_erp is in flight, back to false when done, and sends scheduling=WHEN_IDLE')

msg(wTalker, { toolCall: { functionCalls: [{ id: 'ask-card', name: 'ask_erp', args: { request: 'draft PO' } }] } })
await sleep(30)
msg(wTalker, { serverContent: { turnComplete: true } })
msg(wTalker, { serverContent: { inputTranscription: { text: 'yes', finished: true } } })
msg(wTalker, { toolCall: { functionCalls: [{ id: 'ask-dup', name: 'ask_erp', args: { request: 'yes' } }] } })
await sleep(40)
const askDupResp = wTalker.sent.filter((m) => m.toolResponse).flatMap((m) => m.toolResponse.functionResponses).find((r) => r.id === 'ask-dup')
check(askDupResp?.response?.status === 'handled_by_erp' && askDupResp?.scheduling === 'SILENT',
  'Option 3: handled_by_erp ask_erp response in non-blocking talker mode sends scheduling=SILENT')

await sleep(1300)
const talkerUpdates = updates(wTalker)
check(talkerUpdates.some((u) => u.includes('Continue the pending purchase by calling ask_erp with "continue the pending purchase order".'))
  && !talkerUpdates.some((u) => u.includes('draft_purchase_order')),
  'Option 3: showApproval with resume_purchase=true in talker mode tells Talker to call ask_erp (not draft_purchase_order)')

// Reconnect via resume() preserves design='talker' and non_blocking_tools=true
msg(wTalker, { sessionResumptionUpdate: { resumable: true, newHandle: 'h-talker' } })
wTalker.onclose({ code: 1006 }); await sleep(20)
const wTalker2 = sockets[talkerStart + 1]; msg(wTalker2, { setupComplete: {} }); await sleep(10)
msg(wTalker2, { toolCall: { functionCalls: [{ id: 'ask-resumed', name: 'ask_erp', args: { request: 'check again' } }] } })
await sleep(30)
const askResumedResp = wTalker2.sent.filter((m) => m.toolResponse).flatMap((m) => m.toolResponse.functionResponses).find((r) => r.id === 'ask-resumed')
check(talkerState.design === 'talker' && askResumedResp?.scheduling === 'WHEN_IDLE' && !('scheduling' in dup),
  'Option 3: resume() preserves talker design and non_blocking_tools while direct mode omits scheduling')
sTalker.stop(); await sleep(20)
setHandler(handlerRef)

// Speakerphone echo resistance + false barge-in audio recovery + post-toolResponse unmute
const echoStart = sockets.length
nodes = {}
const sEcho = new VoiceSession({ state() {}, done() {}, userTurn() {} })
await sEcho.start(null, 'manual'); await sleep(10)
const wEcho = sockets[echoStart]; msg(wEcho, { setupComplete: {} }); await sleep(10)
const pcmB64 = btoa(String.fromCharCode(0, 16, 0, 16, 0, 16, 0, 16))
// Simulate agent speaking; moderate speakerphone echo (0.035 RMS) must NOT trigger barge_in
msg(wEcho, { serverContent: { modelTurn: { parts: [{ inlineData: { mimeType: 'audio/pcm;rate=24000', data: pcmB64 } }] } } })
speaker(true)
for (let i = 0; i < 6; i++) mic(0.035)
const ignoredEcho = !nodes['voice-playback'].port.sent.includes('clear')
// Stronger burst (0.2) triggers local barge-in, but if Google NEVER interrupts or transcribes speech within 700ms, audio playback recovers
for (let i = 0; i < 4; i++) mic(0.2)
const mutedImmediately = nodes['voice-playback'].port.sent.includes('clear')
const playsBeforeRecover = nodes['voice-playback'].port.sent.filter((x) => x instanceof ArrayBuffer).length
msg(wEcho, { serverContent: { modelTurn: { parts: [{ inlineData: { mimeType: 'audio/pcm;rate=24000', data: pcmB64 } }] } } })
const droppedWhileBarged = nodes['voice-playback'].port.sent.filter((x) => x instanceof ArrayBuffer).length === playsBeforeRecover
await sleep(760)
msg(wEcho, { serverContent: { modelTurn: { parts: [{ inlineData: { mimeType: 'audio/pcm;rate=24000', data: pcmB64 } }] } } })
const playedAfterRecover = nodes['voice-playback'].port.sent.filter((x) => x instanceof ArrayBuffer).length === playsBeforeRecover + 1
check(ignoredEcho && mutedImmediately && droppedWhileBarged && playedAfterRecover,
  'Speakerphone echo (0.035) does not barge in, and unconfirmed local barge-in recovers playback after 700 ms instead of muting the whole turn')

// Even if local barge-in fired just before a toolCall/toolResponse, sending toolResponse clears bargedIn so the spoken reply always plays
for (let i = 0; i < 4; i++) mic(0.2)
msg(wEcho, { toolCall: { functionCalls: [{ id: 'unmute-after-tool', name: 'draft_lorry_arrival', args: {} }] } })
await sleep(40)
const playsBeforeToolReply = nodes['voice-playback'].port.sent.filter((x) => x instanceof ArrayBuffer).length
msg(wEcho, { serverContent: { modelTurn: { parts: [{ inlineData: { mimeType: 'audio/pcm;rate=24000', data: pcmB64 } }] } } })
const playedAfterToolReply = nodes['voice-playback'].port.sent.filter((x) => x instanceof ArrayBuffer).length === playsBeforeToolReply + 1
check(playedAfterToolReply,
  'toolCall / toolResponse clears bargedIn so the agent reply after a tool call is never muted')
sEcho.stop(); await sleep(20)

// Smart Router ("hybrid") mode: direct tools stay instant (thinking stays false), only ask_erp flips thinking=true
let hybridState = {}
let sawHybridThinkingOnDirect = false
let sawHybridThinkingOnAskErp = false
let releaseHybridAsk = () => {}
setHandler(async (path, body) => {
  if (path === '/agent/live/session') return {
    ...handlerRef(path, body),
    design: 'hybrid', non_blocking_tools: false,
  }
  if (path === '/agent/live/tool' && body.name === 'draft_purchase_order') {
    return { result: { status: 'question', say: 'Endha supplier-ku indha purchase order podanum?' }, card: { type: 'purchase_question', field: 'party', text: 'Which supplier ledger is this purchase for?', choices: [] }, voice_confirmation: null, sequence: 1, workflow: true }
  }
  if (path === '/agent/live/tool' && body.name === 'ask_erp') {
    await new Promise((r) => { releaseHybridAsk = r })
    return { result: { status: 'answered', say: 'Max Impex rate ₹90 per kg.' }, card: null, voice_confirmation: null, sequence: 2, workflow: false }
  }
  return handlerRef(path, body)
})
const hybridStart = sockets.length
const sHybrid = new VoiceSession({
  state: (v) => {
    hybridState = v
    if (v.thinking && !sawHybridThinkingOnAskErp) {
      if (v.workflowCard) sawHybridThinkingOnAskErp = true
      else sawHybridThinkingOnDirect = true
    }
  },
  done() {},
  userTurn() {},
})
await sHybrid.start(null, 'manual'); await sleep(10)
const wHybrid = sockets[hybridStart]; msg(wHybrid, { setupComplete: {} }); await sleep(10)
msg(wHybrid, { serverContent: { inputTranscription: { text: 'pudhu purchase order podu', finished: true } } })
msg(wHybrid, { toolCall: { functionCalls: [{ id: 'hyb-po', name: 'draft_purchase_order', args: {} }] } })
await sleep(40)
const directOk = hybridState.design === 'hybrid' && !sawHybridThinkingOnDirect && !hybridState.thinking && !!hybridState.workflowCard
msg(wHybrid, { toolCall: { functionCalls: [{ id: 'hyb-ask', name: 'ask_erp', args: { request: 'Compare Max Impex rates' } }] } })
await sleep(20)
const askThinking = hybridState.thinking === true && sawHybridThinkingOnAskErp
releaseHybridAsk(); await sleep(30)
check(directOk && askThinking && hybridState.thinking === false,
  'Smart Router (hybrid): direct tools run without Thinking badge while escalated ask_erp flips state.thinking true then false')
sHybrid.stop(); await sleep(20)
setHandler(handlerRef)

// Blocking mode dedup (1): decided='answer' ("Theriyala.") returns localized handled_by_erp payload in toolResponse and cancels duplicate [ERP update]
let dedupAnsToolHits = 0
const dedupAnsStart = sockets.length
setHandler(async (path, body) => {
  if (path === '/agent/live/session') return { ...handlerRef(path, body), design: 'hybrid', non_blocking_tools: false }
  if (path === '/agent/live/tool') {
    dedupAnsToolHits++
    return {
      result: { status: 'question', say: 'Lorry eppo varum?' },
      card: { type: 'purchase_question', field: 'ETA', text: 'When will the lorry arrive?', step_id: 'step-eta' },
      voice_confirmation: null, sequence: 1, workflow: true, screen: null,
    }
  }
  if (path === '/agent/live/turn') {
    return {
      decided: 'answer',
      call_id: 'dedup-turn-ans',
      answer: 'ETA: Unknown',
      reply: {
        result: {
          status: 'question',
          say: 'Payment terms enna? Cash-ah illa credit-ah?',
          reply_language: 'tanglish',
          question: 'Payment terms enna? Cash-ah illa credit-ah?',
          erp_state: { stage: 'purchase', question: { field: 'payment_terms', text: 'Payment terms enna? Cash-ah illa credit-ah?' } },
          check_values: { eta: 'Unknown' },
        },
        card: { type: 'purchase_question', field: 'Payment terms', text: 'Payment terms?', step_id: 'step-pay' },
        voice_confirmation: null, sequence: 2, workflow: true, screen: null,
      },
    }
  }
  return handlerRef(path, body)
})
const sDedupAns = new VoiceSession({ state() {}, done() {}, userTurn() {} })
await sDedupAns.start(null, 'manual'); await sleep(10)
const wDedupAns = sockets[dedupAnsStart]; msg(wDedupAns, { setupComplete: {} }); await sleep(10)
msg(wDedupAns, { toolCall: { functionCalls: [{ id: 'dedup-q1', name: 'draft_purchase_order', args: {} }] } }); await sleep(30)
msg(wDedupAns, { serverContent: { turnComplete: true } })
msg(wDedupAns, { serverContent: { inputTranscription: { text: 'Theriyala.', finished: true } } })
await sleep(20) // Let /turn resolve and queue its [ERP update] + updateTimer before the duplicate toolCall arrives
msg(wDedupAns, { toolCall: { functionCalls: [{ id: 'dedup-ans-call', name: 'ask_erp', args: { request: 'ETA unknown' } }] } })
await sleep(1700)
const dedupAnsResp = wDedupAns.sent.filter((m) => m.toolResponse).flatMap((m) => m.toolResponse.functionResponses).find((r) => r.id === 'dedup-ans-call')
check(dedupAnsResp?.response?.status === 'handled_by_erp'
  && dedupAnsResp?.response?.say === 'Payment terms enna? Cash-ah illa credit-ah?'
  && dedupAnsResp?.response?.reply_language === 'tanglish'
  && dedupAnsResp?.response?.question === 'Payment terms enna? Cash-ah illa credit-ah?'
  && dedupAnsResp?.response?.erp_status === 'question'
  && dedupAnsResp?.response?.erp_state?.question?.field === 'payment_terms'
  && dedupAnsResp?.response?.check_values?.eta === 'Unknown'
  && String(dedupAnsResp?.response?.note).includes('Already applied by the ERP')
  && !('scheduling' in dedupAnsResp)
  && dedupAnsToolHits === 1
  && updates(wDedupAns).length === 0,
  'Blocking handled_by_erp on decided=answer returns localized say payload in toolResponse and cancels duplicate [ERP update]')
sDedupAns.stop(); await sleep(20)
setHandler(handlerRef)

// Blocking mode dedup (2): decided='confirm' ("Confirm.") returns record_saved+text in toolResponse, cancels duplicate confirmation [ERP update], and preserves attach_call [ERP update]
let dedupConfState = {}
let dedupConfToolHits = 0
let releaseInflightTapConfirm = () => {}
const dedupConfStart = sockets.length
setHandler(async (path, body) => {
  if (path === '/agent/live/session') return { ...handlerRef(path, body), design: 'hybrid', non_blocking_tools: false }
  if (path === '/agent/live/tool') {
    dedupConfToolHits++
    return {
      result: { status: 'awaiting_confirmation', prepared: true },
      card: { type: 'confirm', token: 'T-DEDUP-CONF', title: 'Confirm purchase' },
      voice_confirmation: 'confirm', sequence: 1, workflow: true, screen: null,
    }
  }
  if (path === '/agent/live/turn') {
    await sleep(25)
    return {
      decided: 'confirm',
      call_id: 'dedup-c1',
      result: {
        text: 'Saved Ref 3794. Purchase checklist ready-ah irukku.',
        card: { type: 'purchase' },
        declined: false,
        erp_state: { stage: 'checklist', ref_no: 3794 },
        attach_call: {
          id: 'dedup-attach-1',
          result: { prepared: true, documents_waiting: 2 },
          card: { type: 'confirm', token: 'T-DEDUP-ATTACH', title: 'Attach documents to lorry' },
          voice_confirmation: 'confirm lorry documents',
          sequence: 2,
          workflow: true,
          screen: null,
        },
      },
    }
  }
  if (path === '/agent/live/confirm') {
    await new Promise((r) => { releaseInflightTapConfirm = r })
    return { text: 'Documents attached.', card: { type: 'lorry' }, declined: false }
  }
  return handlerRef(path, body)
})
const sDedupConf = new VoiceSession({ state: (v) => { dedupConfState = v }, done() {}, userTurn() {} })
await sDedupConf.start(null, 'manual'); await sleep(10)
const wDedupConf = sockets[dedupConfStart]; msg(wDedupConf, { setupComplete: {} }); await sleep(10)
msg(wDedupConf, { toolCall: { functionCalls: [{ id: 'dedup-c1', name: 'draft_purchase_order', args: {} }] } }); await sleep(30)
msg(wDedupConf, { serverContent: { turnComplete: true } })
msg(wDedupConf, { serverContent: { inputTranscription: { text: 'Confirm.', finished: true } } })
msg(wDedupConf, { toolCall: { functionCalls: [{ id: 'dedup-conf-call', name: 'ask_erp', args: { request: 'confirm' } }] } })
await sleep(1700)
const dedupConfResp = wDedupConf.sent.filter((m) => m.toolResponse).flatMap((m) => m.toolResponse.functionResponses).find((r) => r.id === 'dedup-conf-call')
const dedupConfUpdates = updates(wDedupConf)
const workflowTokenBeforeTap = dedupConfState.workflowCard?.token
const tapConfirmPromise = sDedupConf.executeCard('T-DEDUP-ATTACH', false)
await sleep(10)
msg(wDedupConf, { toolCall: { functionCalls: [{ id: 'dedup-tap-inflight', name: 'ask_erp', args: { request: 'attach?' } }] } })
await sleep(30)
const dedupInflightResp = wDedupConf.sent.filter((m) => m.toolResponse).flatMap((m) => m.toolResponse.functionResponses).find((r) => r.id === 'dedup-tap-inflight')
releaseInflightTapConfirm()
await tapConfirmPromise
check(dedupConfResp?.response?.status === 'handled_by_erp'
  && dedupConfResp?.response?.confirmation_status === 'saved'
  && dedupConfResp?.response?.record_saved === true
  && dedupConfResp?.response?.text === 'Saved Ref 3794. Purchase checklist ready-ah irukku.'
  && dedupConfResp?.response?.say === 'Saved Ref 3794. Purchase checklist ready-ah irukku.'
  && dedupConfResp?.response?.erp_state?.ref_no === 3794
  && String(dedupConfResp?.response?.note).includes('Already applied by the ERP')
  && !('scheduling' in dedupConfResp)
  && dedupConfToolHits === 1
  && !dedupConfUpdates.some((u) => u.includes('Confirmation result') || u.includes('Saved Ref 3794'))
  && dedupConfUpdates.some((u) => u.includes('An attach card for the documents uploaded earlier is on screen'))
  && workflowTokenBeforeTap === 'T-DEDUP-ATTACH'
  && dedupInflightResp?.response?.status === 'confirmation_in_progress'
  && String(dedupInflightResp?.response?.note).includes('Wait silently for the [ERP update].'),
  'Blocking handled_by_erp on decided=confirm delivers saved result in toolResponse, cancels duplicate confirm [ERP update], keeps attach_call update, and reminds in-flight tap confirm to wait silently')
sDedupConf.stop(); await sleep(20)
setHandler(handlerRef)

// Conv 129: "Use this purchase order for the revision?" picks an order. Nothing is saved, so nothing may be called saved,
// and the change that follows is a card of its own that a spoken Yes can confirm.
const pickStart = sockets.length
let pickState = {}
let pickTurns = 0
const pickCard = { type: 'confirm', token: 'T-PICK', title: 'Use this purchase order for the revision?' }
setHandler(async (path, body) => {
  if (path === '/agent/live/tool') return { result: { status: 'awaiting_confirmation' }, card: pickCard, voice_confirmation: 'confirm revision order', sequence: 1, workflow: true }
  if (path === '/agent/live/turn') {
    pickTurns++
    return pickTurns === 1
      ? { decided: 'confirm', call_id: 'pick-1', result: { text: 'Ref 3796 · Chennai - Mach Impex selected.', say: 'Details-ai screen-la paarunga.', status: 'selected',
          order_selected: true, declined: false, card: null, next_call: { id: 'next-pick', name: 'draft_purchase_revision',
            result: { prepared: true, record_saved: false }, card: { type: 'confirm', token: 'T-CHANGE', title: 'Save change to Ref 3796?' },
            voice_confirmation: 'confirm purchase change', sequence: 2, workflow: true } } }
      : { decided: null }
  }
  return handlerRef(path, body)
})
const sPick = new VoiceSession({ state: (v) => { pickState = v }, done() {}, userTurn() {} })
await sPick.start(null, 'manual'); await sleep(10)
const wPick = sockets[pickStart]; msg(wPick, { setupComplete: {} }); await sleep(10)
msg(wPick, { toolCall: { functionCalls: [{ id: 'pick-1', name: 'draft_purchase_revision', args: { vendor: 'Mac Impact' } }] } }); await sleep(30)
msg(wPick, { serverContent: { turnComplete: true } })
msg(wPick, { serverContent: { inputTranscription: { text: 'Yes.', finished: true } } })
msg(wPick, { toolCall: { functionCalls: [{ id: 'pick-model', name: 'draft_purchase_revision', args: {} }] } })
await sleep(1700)
const pickResp = wPick.sent.filter((m) => m.toolResponse).flatMap((m) => m.toolResponse.functionResponses).find((r) => r.id === 'pick-model')
check(pickResp?.response?.confirmation_status === 'order_selected'
  && pickResp?.response?.record_saved === false
  && pickResp?.response?.say === 'Details-ai screen-la paarunga.'
  && pickState.workflowCard?.token === 'T-CHANGE'
  && pickState.confirmation === 'confirm purchase change'
  && updates(wPick).some((u) => u.includes('The change is now on a confirmation card on screen'))
  && !updates(wPick).some((u) => u.includes('milling') || u.includes('Confirmation result (saved)')),
  'Picking a purchase order by voice reports order_selected (never saved) and makes the change card the one to confirm')
sPick.stop(); await sleep(20)
setHandler(handlerRef)

// Call 127: after "Confirm" the voice announced a result of its own while the ERP was still saving. Its reply to an open
// card waits for the ERP's decision: dropped when the ERP handled the turn, spoken when it did not.
const pcm24 = Buffer.from(new Uint8Array(480).fill(3)).toString('base64')
const speak = (text) => ({ serverContent: { outputTranscription: { text }, modelTurn: { parts: [{ inlineData: { mimeType: 'audio/pcm;rate=24000', data: pcm24 } }] } } })
const playedOn = (node) => node.port.sent.filter((m) => m instanceof ArrayBuffer).length
const replyStart = sockets.length
let replyState = {}
let decideAs = 'confirm'
setHandler(async (path, body) => {
  if (path === '/agent/live/tool') return { result: { status: 'awaiting_confirmation' }, card: { type: 'confirm', token: 'T-GATE', title: 'Save purchase order?' }, voice_confirmation: 'confirm purchase order', sequence: 1, workflow: true }
  if (path === '/agent/live/turn') {
    await sleep(120)
    return decideAs === 'confirm' ? { decided: 'confirm', call_id: 'g1', result: { text: 'Saved Ref 3796.', status: 'saved', declined: false, card: null } } : { decided: null }
  }
  return handlerRef(path, body)
})
const sReply = new VoiceSession({ state: (v) => { replyState = v }, done() {}, userTurn() {} })
await sReply.start(null, 'manual'); await sleep(10)
const wReply = sockets[replyStart], voiceOut = nodes['voice-playback']; msg(wReply, { setupComplete: {} }); await sleep(10)
msg(wReply, { toolCall: { functionCalls: [{ id: 'g1', name: 'draft_purchase_order', args: {} }] } }); await sleep(330)
msg(wReply, { serverContent: { turnComplete: true } })
decideAs = 'model'
msg(wReply, { serverContent: { inputTranscription: { text: 'Rate evlo?', finished: true } } })
msg(wReply, speak('Rate 90 rubai.')); await sleep(20)
check(playedOn(voiceOut) === 0 && !replyState.assistant, 'with a card open, the voice waits while the ERP decides the turn')
await sleep(160)
check(playedOn(voiceOut) === 1 && replyState.assistant === 'Rate 90 rubai.', 'a turn that was not an answer to the card is then spoken as usual')
msg(wReply, { serverContent: { turnComplete: true } })
decideAs = 'confirm'
msg(wReply, { serverContent: { inputTranscription: { text: 'Confirm.', finished: true } } })
msg(wReply, speak('Confirmation result (pending). Purchase order finalise aagadhu.')); await sleep(180)
msg(wReply, speak(' Details ensure pannikonga.')); await sleep(20)
check(playedOn(voiceOut) === 1 && !String(replyState.assistant).includes('pending') && replyState.receipt?.text === 'Saved Ref 3796.',
  'after "Confirm" the voice does not announce a result of its own while the ERP saves')
await sleep(1500)
check(updates(wReply).some((u) => u.includes('Confirmation result (saved)')), 'the real result is sent to the voice without waiting for its dropped reply to end')
msg(wReply, { serverContent: { interrupted: true } })
msg(wReply, speak('Ref 3796 save aachu.')); await sleep(20)
check(playedOn(voiceOut) === 2 && replyState.assistant === 'Ref 3796 save aachu.' && !replyState.claimWarning, 'and that result is what the user hears')
sReply.stop(); await sleep(20)
setHandler(handlerRef)

for (const [ok, what] of results) console.log(`${ok ? 'PASS' : 'FAIL'} ${what}`)
console.log(`${results.filter(([ok]) => ok).length} of ${results.length} browser checks passed`)
rmSync(out, { recursive: true, force: true })
process.exit(process.exitCode ?? 0)
