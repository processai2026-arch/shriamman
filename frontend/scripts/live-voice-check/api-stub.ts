export class ApiError extends Error { constructor(message: string, public status: number) { super(message) } }
type Handler = (path: string, body: any) => any
export const calls: { path: string; body: any }[] = []
export let handler: Handler = () => ({})
export function setHandler(h: Handler) { handler = h }
export async function api<T>(path: string, options?: { body?: any }): Promise<T> {
  calls.push({ path, body: options?.body })
  return handler(path, options?.body) as T
}
