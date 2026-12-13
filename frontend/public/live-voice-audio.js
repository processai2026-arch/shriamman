// The browser renders at its device rate. Gemini takes 16 kHz PCM and returns 24 kHz PCM.
class VoiceCapture extends AudioWorkletProcessor {
  inputPerSample = sampleRate / 16000
  remaining = this.inputPerSample
  sum = 0
  chunk = new ArrayBuffer(640)
  pcm = new DataView(this.chunk)
  position = 0
  energy = 0

  process(inputs) {
    const channel = inputs[0]?.[0]
    if (!channel) return true
    for (const input of channel) {
      // Average fractional input frames so downsampling works at both 44.1 and 48 kHz.
      let left = 1
      while (left > 0) {
        const weight = Math.min(left, this.remaining)
        this.sum += input * weight
        this.remaining -= weight
        left -= weight
        if (this.remaining > 1e-8) continue
        const sample = Math.max(-1, Math.min(1, this.sum / this.inputPerSample))
        this.pcm.setInt16(this.position * 2, Math.round(sample * (sample < 0 ? 32768 : 32767)), true)
        this.energy += sample * sample
        this.position++
        this.remaining = this.inputPerSample
        this.sum = 0
        if (this.position === 320) {
          this.port.postMessage({ pcm: this.chunk, level: Math.sqrt(this.energy / this.position) }, [this.chunk])
          this.chunk = new ArrayBuffer(640)
          this.pcm = new DataView(this.chunk)
          this.position = 0
          this.energy = 0
        }
      }
    }
    return true
  }
}

// Tells the page when the agent's voice starts and stops actually playing ({ playing }), so the page's "speaking"
// state, mic hold-back and ERP updates follow what the user hears, not when audio arrived over the network.
class VoicePlayback extends AudioWorkletProcessor {
  queue = []
  position = 0
  step = 24000 / sampleRate
  playing = false
  // Gentle ~3 ms fade-in/out removes speaker clicks on start and barge-in.
  fadeSamples = Math.max(1, Math.round(sampleRate * 0.003))
  fadeIn = 0
  fadeOut = 0
  lastSample = 0

  constructor() {
    super()
    this.port.onmessage = ({ data }) => {
      if (data === 'clear') {
        this.queue = []
        this.position = 0
        if (this.playing) this.fadeOut = this.fadeSamples
        this.playingNow(false)
      } else if (data.byteLength >= 2) {
        if (!this.playing) this.fadeIn = this.fadeSamples
        this.fadeOut = 0
        this.queue.push(new DataView(data, 0, data.byteLength - data.byteLength % 2))
        this.playingNow(true)
      }
    }
  }

  playingNow(playing) {
    if (playing === this.playing) return
    this.playing = playing
    this.port.postMessage({ playing })
  }

  process(_, outputs) {
    const output = outputs[0][0]
    let i = 0
    for (; i < output.length && this.queue.length; i++) {
      const current = this.queue[0]
      const index = Math.floor(this.position) * 2
      const a = current.getInt16(index, true)
      const b = index + 2 < current.byteLength ? current.getInt16(index + 2, true) : this.queue[1]?.getInt16(0, true) ?? a
      let sample = (a + (b - a) * (this.position % 1)) / 32768
      if (this.fadeIn > 0) {
        sample *= (this.fadeSamples - this.fadeIn + 1) / this.fadeSamples
        this.fadeIn--
      }
      output[i] = sample
      this.lastSample = sample
      this.position += this.step
      while (this.queue.length && this.position * 2 >= this.queue[0].byteLength) {
        this.position -= this.queue.shift().byteLength / 2
      }
      if (!this.queue.length) this.position = 0
    }
    for (; i < output.length && this.fadeOut > 0; i++) {
      output[i] = this.lastSample * (--this.fadeOut / this.fadeSamples)
      if (this.fadeOut === 0) this.lastSample = 0
    }
    if (!this.queue.length) this.playingNow(false)
    return true
  }
}

registerProcessor('voice-capture', VoiceCapture)
registerProcessor('voice-playback', VoicePlayback)
