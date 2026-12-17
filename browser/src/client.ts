/**
 * Client du SDK navigateur (protocole v1) : construit les événements `error`, les filtre et les confie au transport.
 * Jamais d'exception vers la page : une erreur du SDK est seulement journalisée en mode debug.
 */
import { type BreadcrumbOptions, type Crumb, installBreadcrumbs } from './breadcrumbs'
import { environmentContexts, randomId, sessionId } from './context'
import { Scrubber } from './scrub'
import { parseStack } from './stack'
import { Transport, type WireEvent } from './transport'

export const VERSION = '0.1.0'
export const DEFAULT_ENDPOINT = 'https://ingest.error-explorer.eu'

export type Level = 'fatal' | 'error' | 'warning' | 'info' | 'debug'
type Pattern = string | RegExp

export interface Options {
  /** Clé publique du site (eepk_…), visible dans app. Jamais l'identifiant de clé serveur (eek_). */
  key: string
  endpoint?: string
  environment?: string
  release?: string
  /** Envoie aussi l'adresse e-mail et le nom de la personne (setUser). */
  sendPii?: boolean
  /** Messages d'erreur à ignorer (texte contenu ou expression régulière). */
  ignoreErrors?: Pattern[]
  /** Scripts dont les erreurs sont ignorées, ou seuls scripts dont les erreurs comptent. */
  denyUrls?: Pattern[]
  allowUrls?: Pattern[]
  /** Origines considérées comme « votre code » en plus de celle de la page (CDN du site). */
  inAppOrigins?: string[]
  /** Clés sensibles en plus de la liste commune. */
  sensitiveKeys?: string[]
  /** Fait de chaque console.error un événement (désactivé par défaut). */
  captureConsoleErrors?: boolean
  breadcrumbs?: Partial<BreadcrumbOptions> | false
  maxBreadcrumbs?: number
  /** Dernier mot sur un événement : le modifier, ou rendre null pour ne pas l'envoyer. */
  beforeSend?: (event: WireEvent) => WireEvent | null
  debug?: boolean
}

interface Capture {
  level: Level
  exceptions?: Record<string, unknown>[]
  message?: string
  sourceUrl?: string | undefined
  signature: string
  fingerprint?: string[]
}

const RATE_PER_MINUTE = 10
const DEDUPE_MS = 2000

export class Client {
  readonly options: Required<Pick<Options, 'endpoint' | 'environment'>> & Options
  private readonly scrubber: Scrubber
  private readonly transport: Transport | null
  private user: Record<string, string> = {}
  private tags: Record<string, string> = {}
  private extra: Record<string, unknown> = {}
  private contexts: Record<string, unknown> = {}
  private crumbs: (Crumb & { timestamp: string })[] = []
  private readonly seen = new WeakSet<object>()
  private recent: { signature: string; at: number }[] = []
  private sentAt: number[] = []

  constructor(options: Options) {
    this.options = { ...options, endpoint: (options.endpoint ?? DEFAULT_ENDPOINT).replace(/\/+$/, ''), environment: (options.environment ?? 'production').toLowerCase() }
    this.scrubber = new Scrubber(options.sensitiveKeys ?? [])
    if (!/^eepk_[0-9A-Za-z]{22}$/.test(options.key)) {
      this.log(/^eek_/.test(options.key) ? 'identifiant de clé serveur (eek_) refusé dans une page : utilisez la clé publique (eepk_)' : 'clé publique absente ou mal formée : rien ne sera envoyé')
      this.transport = null
      return
    }
    this.transport = new Transport({ endpoint: this.options.endpoint, key: options.key, sdk: { name: 'error-explorer/browser', version: VERSION }, log: (m) => this.log(m) })
  }

  get enabled(): boolean {
    return this.transport !== null
  }

  /** Écoute les erreurs non rattrapées et les promesses rejetées, et branche le fil d'Ariane. */
  install(): void {
    if (!this.enabled || typeof window === 'undefined') return
    addEventListener('error', (e: ErrorEvent) => {
      if (e.target && e.target !== window) return // ressource qui ne charge pas : pas une erreur JavaScript
      if (e.error instanceof Error) {
        this.captureException(e.error, 'onerror', false)
      } else if (e.message && !/^Script error\.?$/.test(e.message)) {
        // « Script error. » : script d'une autre origine sans CORS, le navigateur cache tout.
        this.capture({ level: 'error', exceptions: [{ type: 'Error', value: this.scrubber.text(e.message), mechanism: { type: 'onerror', handled: false }, stacktrace: { frames: e.filename ? [{ filename: e.filename, abs_path: e.filename, function: null, in_app: true, ...(e.lineno ? { lineno: e.lineno } : {}), ...(e.colno ? { colno: e.colno } : {}) }] : [] } }], sourceUrl: e.filename, signature: `Error:${e.message}:${e.filename}:${e.lineno}` })
      }
    })
    addEventListener('unhandledrejection', (e: PromiseRejectionEvent) => {
      const reason: unknown = e.reason
      if (reason instanceof Error) this.captureException(reason, 'unhandledrejection', false)
      else {
        const value = typeof reason === 'string' ? reason : safeJson(reason)
        this.capture({ level: 'error', exceptions: [{ type: 'UnhandledRejection', value: this.scrubber.text(value).slice(0, 10000), mechanism: { type: 'unhandledrejection', handled: false } }], signature: `UnhandledRejection:${value}` })
      }
    })
    if (this.options.breadcrumbs !== false) {
      const b = this.options.breadcrumbs ?? {}
      installBreadcrumbs(
        { click: b.click ?? true, navigation: b.navigation ?? true, fetch: b.fetch ?? true, xhr: b.xhr ?? true, console: b.console ?? true },
        (c) => this.addBreadcrumb(c),
        this.scrubber,
        this.options.endpoint,
        this.options.captureConsoleErrors ? (args) => this.captureMessage(args.map((a) => (a instanceof Error ? `${a.name}: ${a.message}` : String(a))).join(' '), 'error') : undefined,
      )
    }
  }

  captureException(error: unknown, mechanism = 'manual', handled = true): string | null {
    try {
      if (!(error instanceof Error)) return this.captureMessage(String(error), 'error')
      if (this.seen.has(error)) return null
      this.seen.add(error)
      const exceptions: Record<string, unknown>[] = []
      let current: unknown = error
      while (current instanceof Error && exceptions.length < 10) {
        const frames = parseStack(current.stack, { inAppOrigins: this.options.inAppOrigins ?? [] })
        exceptions.push({
          type: (current.name || current.constructor?.name || 'Error').slice(0, 300),
          value: this.scrubber.text(String(current.message)).slice(0, 10000),
          mechanism: { type: exceptions.length === 0 ? mechanism : 'chained', handled },
          ...(frames.length ? { stacktrace: { frames } } : {}),
        })
        current = (current as { cause?: unknown }).cause
      }
      const top = exceptions[0] as { type: string; value: string; stacktrace?: { frames: { abs_path?: string; lineno?: number }[] } }
      const where = top.stacktrace?.frames[0]
      return this.capture({ level: 'error', exceptions, sourceUrl: where?.abs_path, signature: `${top.type}:${top.value}:${where?.abs_path ?? ''}:${where?.lineno ?? ''}` })
    } catch (e) {
      this.log(`capture impossible : ${String(e)}`)
      return null
    }
  }

  captureMessage(message: string, level: Level = 'info'): string | null {
    const text = this.scrubber.text(String(message)).slice(0, 10000)
    return this.capture({ level, message: text, signature: `message:${level}:${text}` })
  }

  addBreadcrumb(crumb: Crumb): void {
    const max = Math.min(Math.max(this.options.maxBreadcrumbs ?? 50, 0), 100)
    const data = crumb.data ? (this.scrubber.object(crumb.data) as Record<string, unknown>) : undefined
    this.crumbs.push({ ...crumb, ...(crumb.message ? { message: crumb.message.slice(0, 1000) } : {}), ...(data ? { data } : {}), timestamp: new Date().toISOString() })
    while (this.crumbs.length > max) this.crumbs.shift()
  }

  /** Identifiant seulement, sauf sendPii qui autorise aussi email et username. */
  setUser(user: { id?: string | number; email?: string; username?: string } | null): void {
    this.user = {}
    if (!user) return
    if (user.id !== undefined && user.id !== '') this.user.id = String(user.id).slice(0, 128)
    if (this.options.sendPii && user.email) this.user.email = user.email.slice(0, 254)
    if (this.options.sendPii && user.username) this.user.username = user.username.slice(0, 128)
  }

  setTag(key: string, value: string): void {
    if (/^[A-Za-z0-9_.:-]{1,32}$/.test(key) && Object.keys(this.tags).length < 50) this.tags[key] = String(value).slice(0, 200)
  }

  setExtra(key: string, value: unknown): void {
    this.extra[key] = value
  }

  setContext(name: string, context: Record<string, unknown> | null): void {
    if (context === null) delete this.contexts[name]
    else this.contexts[name] = context
  }

  flush(): Promise<void> {
    return this.transport ? this.transport.flush() : Promise.resolve()
  }

  private capture(c: Capture): string | null {
    try {
      if (!this.transport || this.ignored(c)) return null
      const now = Date.now()
      this.recent = this.recent.filter((r) => now - r.at < DEDUPE_MS)
      if (this.recent.some((r) => r.signature === c.signature)) return null
      this.recent.push({ signature: c.signature, at: now })
      this.sentAt = this.sentAt.filter((t) => now - t < 60_000)
      if (this.sentAt.length >= RATE_PER_MINUTE) return null
      this.sentAt.push(now)

      const extra = { ...this.extra }
      const dropped = this.transport.takeDropped()
      if (dropped > 0) extra.dropped = dropped
      let event: WireEvent | null = {
        type: 'error',
        event_id: randomId(16),
        timestamp: new Date(now).toISOString(),
        environment: this.options.environment,
        ...(this.options.release ? { release: this.options.release } : {}),
        level: c.level,
        platform: 'javascript',
        ...(c.exceptions ? { exceptions: c.exceptions } : { message: c.message }),
        request: { method: 'GET', url: this.scrubber.url(location.href).slice(0, 4000), query: this.scrubber.query(location.search) },
        contexts: this.scrubber.object({ ...this.contexts, ...environmentContexts(), session: { id: sessionId(now) } }, 0, ['session']),
        ...(Object.keys(this.user).length ? { user: { ...this.user } } : {}),
        ...(Object.keys(this.tags).length ? { tags: { ...this.tags } } : {}),
        ...(Object.keys(extra).length ? { extra: this.scrubber.object(extra) } : {}),
        ...(this.crumbs.length ? { breadcrumbs: this.crumbs.slice(-100) } : {}),
        ...(c.fingerprint ? { fingerprint: c.fingerprint } : {}),
      }
      if (this.options.beforeSend) {
        event = this.options.beforeSend(event)
        if (!event) return null
      }
      this.transport.enqueue(event)
      return event.event_id
    } catch (e) {
      this.log(`capture impossible : ${String(e)}`)
      return null
    }
  }

  private ignored(c: Capture): boolean {
    const text = c.exceptions ? c.exceptions.map((e) => `${String(e.type)}: ${String(e.value)}`).join('\n') : c.message ?? ''
    const match = (p: Pattern, s: string): boolean => (typeof p === 'string' ? s.includes(p) : p.test(s))
    if ((this.options.ignoreErrors ?? []).some((p) => match(p, text))) return true
    if (c.sourceUrl) {
      if ((this.options.denyUrls ?? []).some((p) => match(p, c.sourceUrl ?? ''))) return true
      const allow = this.options.allowUrls ?? []
      if (allow.length && !allow.some((p) => match(p, c.sourceUrl ?? ''))) return true
    }
    return false
  }

  private log(message: string): void {
    if (this.options?.debug && typeof console !== 'undefined') console.warn(`[Error Explorer] ${message}`)
  }
}

function safeJson(value: unknown): string {
  try {
    return JSON.stringify(value) ?? String(value)
  } catch {
    return String(value)
  }
}
