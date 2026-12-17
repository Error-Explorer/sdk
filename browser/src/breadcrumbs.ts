/**
 * Fil d'Ariane automatique : clics, navigation, requêtes `fetch` et XHR, console. Jamais une valeur saisie ; les
 * adresses passent par le filtre (paramètres sensibles masqués). Les envois du SDK lui-même sont ignorés.
 */
import type { Scrubber } from './scrub'

export interface Crumb {
  type: 'navigation' | 'click' | 'http' | 'console' | 'default' | 'log'
  category?: string
  message?: string
  level?: 'fatal' | 'error' | 'warning' | 'info' | 'debug'
  data?: Record<string, unknown>
}

export interface BreadcrumbOptions {
  click: boolean
  navigation: boolean
  fetch: boolean
  xhr: boolean
  console: boolean
}

type Add = (crumb: Crumb) => void
type ConsoleLevel = 'debug' | 'info' | 'log' | 'warn' | 'error'

export function installBreadcrumbs(options: BreadcrumbOptions, add: Add, scrubber: Scrubber, endpoint: string, onConsoleError?: (args: unknown[]) => void): void {
  if (typeof window === 'undefined') return
  const ours = (url: string): boolean => url.startsWith(endpoint)

  if (options.click) {
    document.addEventListener('click', (e) => {
      const target = e.target instanceof Element ? e.target : null
      if (!target) return
      const el = target.closest('a, button, [role="button"], input[type="submit"], input[type="button"]') ?? target
      const data: Record<string, unknown> = {}
      const label = el.matches('a, button, [role="button"]') ? (el.textContent ?? '').replace(/\s+/g, ' ').trim().slice(0, 50) : ''
      if (label) data.label = label
      const href = el.getAttribute('href')
      if (href) data.href = scrubber.url(href)
      add({ type: 'click', category: 'ui.click', message: selector(el), data })
    }, true)
  }

  if (options.navigation) {
    let last = location.href
    const moved = (): void => {
      const to = location.href
      if (to !== last) add({ type: 'navigation', category: 'navigation', data: { from: scrubber.url(last), to: scrubber.url(to) } })
      last = to
    }
    for (const name of ['pushState', 'replaceState'] as const) {
      const original = history[name]
      history[name] = function (this: History, ...args: Parameters<History['pushState']>) {
        const result = original.apply(this, args)
        moved()
        return result
      }
    }
    addEventListener('popstate', moved)
    addEventListener('hashchange', moved)
  }

  if (options.fetch && typeof window.fetch === 'function') {
    const original = window.fetch
    window.fetch = function (input: RequestInfo | URL, init?: RequestInit) {
      const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url
      const method = (init?.method ?? (input instanceof Request ? input.method : 'GET')).toUpperCase()
      const started = Date.now()
      const promise = original.call(this, input, init)
      if (!ours(url)) {
        promise.then(
          (r) => add({ type: 'http', category: 'fetch', level: r.status >= 400 ? 'warning' : 'info', data: { method, url: scrubber.url(url), status: r.status, ms: Date.now() - started } }),
          () => add({ type: 'http', category: 'fetch', level: 'error', data: { method, url: scrubber.url(url), status: 0, ms: Date.now() - started } }),
        )
      }
      return promise
    }
  }

  if (options.xhr && typeof XMLHttpRequest !== 'undefined') {
    const open = XMLHttpRequest.prototype.open
    const send = XMLHttpRequest.prototype.send
    const meta = new WeakMap<XMLHttpRequest, { method: string; url: string; started: number }>()
    XMLHttpRequest.prototype.open = function (this: XMLHttpRequest, method: string, url: string | URL, ...rest: unknown[]) {
      meta.set(this, { method: method.toUpperCase(), url: String(url), started: 0 })
      return (open as (...a: unknown[]) => void).call(this, method, url, ...rest)
    } as typeof XMLHttpRequest.prototype.open
    XMLHttpRequest.prototype.send = function (this: XMLHttpRequest, body?: Document | XMLHttpRequestBodyInit | null) {
      const m = meta.get(this)
      if (m && !ours(m.url)) {
        m.started = Date.now()
        this.addEventListener('loadend', () => {
          add({ type: 'http', category: 'xhr', level: this.status >= 400 || this.status === 0 ? 'warning' : 'info', data: { method: m.method, url: scrubber.url(m.url), status: this.status, ms: Date.now() - m.started } })
        })
      }
      return send.call(this, body)
    }
  }

  if (options.console || onConsoleError) {
    const levels: Record<ConsoleLevel, Crumb['level']> = { debug: 'debug', info: 'info', log: 'info', warn: 'warning', error: 'error' }
    for (const name of Object.keys(levels) as ConsoleLevel[]) {
      const original = console[name]
      if (typeof original !== 'function') continue
      console[name] = function (...args: unknown[]) {
        if (options.console) {
          const level = levels[name]
          add({ type: 'console', category: 'console', message: scrubber.text(args.map(show).join(' ')).slice(0, 200), ...(level ? { level } : {}) })
        }
        if (name === 'error' && onConsoleError) onConsoleError(args)
        return original.apply(console, args)
      }
    }
  }
}

/** « button#payer.btn.primary » : de quoi retrouver l'élément, sans son contenu. */
function selector(el: Element): string {
  let out = el.tagName.toLowerCase()
  if (el.id) out += `#${el.id}`
  const classes = typeof el.className === 'string' ? el.className.trim().split(/\s+/).filter(Boolean).slice(0, 3) : []
  if (classes.length) out += `.${classes.join('.')}`
  const name = el.getAttribute('name')
  if (name) out += `[name="${name}"]`
  return out.slice(0, 200)
}

function show(value: unknown): string {
  if (typeof value === 'string') return value
  if (value instanceof Error) return `${value.name}: ${value.message}`
  try {
    return JSON.stringify(value) ?? String(value)
  } catch {
    return String(value)
  }
}
