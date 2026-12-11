import { useEffect, useRef, useState } from 'react'
import { toast } from 'sonner'

export function useAudioRecorder(onFile: (file: File) => void, maxSeconds = 60 * 60) {
  const [recording, setRecording] = useState(false)
  const [starting, setStarting] = useState(false)
  const [seconds, setSeconds] = useState(0)
  const stop = useRef<(() => void) | null>(null)
  const startingRef = useRef(false)
  const mounted = useRef(false)
  const deliver = useRef(onFile)
  useEffect(() => { deliver.current = onFile }, [onFile])
  useEffect(() => {
    mounted.current = true
    return () => { mounted.current = false; stop.current?.() }
  }, [])

  async function toggle() {
    if (stop.current) { stop.current(); return }
    if (startingRef.current) return
    if (!navigator.mediaDevices?.getUserMedia || typeof MediaRecorder === 'undefined') {
      toast.error('Recording needs a browser with microphone support. You can upload an audio file instead.')
      return
    }
    startingRef.current = true
    setStarting(true)
    let stream: MediaStream | undefined
    try {
      stream = await navigator.mediaDevices.getUserMedia({ audio: true })
      if (!mounted.current) { stream.getTracks().forEach((track) => track.stop()); return }
      const mimeType = ['audio/webm;codecs=opus', 'audio/mp4', 'audio/ogg;codecs=opus'].find((type) => MediaRecorder.isTypeSupported(type))
      const recorder = new MediaRecorder(stream, { ...(mimeType ? { mimeType } : {}), audioBitsPerSecond: 64_000 })
      const chunks: Blob[] = []
      const started = Date.now()
      const finish = () => { if (recorder.state !== 'inactive') recorder.stop() }
      const tick = window.setInterval(() => setSeconds(Math.floor((Date.now() - started) / 1000)), 1000)
      const warning = maxSeconds === 60 * 60
        ? window.setTimeout(() => toast.warning('Recording has reached 55 minutes. It stops at 60 minutes.'), 55 * 60 * 1000)
        : undefined
      const limit = window.setTimeout(finish, maxSeconds * 1000)
      const clean = () => {
        for (const timer of [tick, warning, limit]) window.clearTimeout(timer)
        stream?.getTracks().forEach((track) => track.stop())
        stop.current = null
        if (mounted.current) { setRecording(false); setSeconds(0) }
      }
      recorder.ondataavailable = (event) => { if (event.data.size) chunks.push(event.data) }
      recorder.onstop = () => {
        clean()
        if (!mounted.current || !chunks.length) return
        const type = (chunks[0].type || recorder.mimeType).split(';')[0]
        const ext = type === 'audio/mp4' ? 'm4a' : type === 'audio/ogg' ? 'ogg' : 'webm'
        deliver.current(new File(chunks, `recording-${Date.now()}.${ext}`, { type }))
      }
      recorder.onerror = () => { chunks.length = 0; clean(); toast.error('Recording stopped. Try the microphone again or upload an audio file.') }
      try { recorder.start(1000) } catch (error) { clean(); throw error }
      stop.current = finish
      setRecording(true)
    } catch {
      stream?.getTracks().forEach((track) => track.stop())
      if (mounted.current) toast.error('The microphone could not start. Check browser permission or upload a recording.')
    } finally {
      startingRef.current = false
      if (mounted.current) setStarting(false)
    }
  }

  return { recording, starting, seconds, toggle }
}
