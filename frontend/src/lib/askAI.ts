/** Opens Kynetropo Agent and, when provided, sends a question. */
export function askAI(text?: string) {
  window.dispatchEvent(new CustomEvent('amman-ai', { detail: { text } }))
}
