import type { Card } from './Cards'

/** Lower case, single spaces, no closing punctuation: how spoken replies and glossary words are compared. */
export const normalWords = (text: string) => text.trim().replace(/[.!?,]+$/, '').trim().toLowerCase().replace(/\s+/g, ' ')

/**
 * A whole spoken reply that answers the question card on screen: a skip word on a question that may be skipped, or
 * "don't know" on a question that offers unknown. Live Talk sends it like tapping the card, so it never depends on the
 * model remembering to call the tool. Anything longer goes to the model. The word lists come from the glossary.
 */
export function spokenCardAnswer(text: string, card: Card | null | undefined, lists: { skip: string[]; unknown: string[] }): string | null {
  if (card?.type !== 'purchase_question') return null
  const words = normalWords(text)
  const label = String(card.reply_label ?? card.field ?? '')
  if (!label || !words) return null
  if (card.skip && lists.skip.includes(words)) return `${label}: skip`
  const unknown = (card.choices as string[] | undefined)?.find((c) => /^(unknown|date undecided|undecided)$/i.test(c))
  if (unknown && lists.unknown.includes(words)) return `${label}: ${unknown}`
  return null
}
