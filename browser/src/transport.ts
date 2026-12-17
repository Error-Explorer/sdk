/**
 * Envoi des lots (protocole §3.3 et §8) : `fetch` avec la clé publique en en-tête, regroupé sur une seconde ; à la
 * fermeture de la page, `navigator.sendBeacon` avec la clé dans l'adresse et un corps `text/plain`. File en mémoire de
 * 100 événements ou 1 Mo ; au-delà, les plus anciens sont abandonnés et comptés (`extra.dropped` du suivant).
 * Réponses : 401 coupe l'envoi pour la page, 429 suspend selon `Retry-After`, 400/403/413/415 abandonnent le lot,
 * une erreur réseau ou 5xx est renvoyée après 1, 2, 4, 8 puis 16 s.
 */
export type WireEvent = Record<string, unknown> & { event_id: string }

const MAX_EVENTS = 100
const MAX_BYTES = 1024 * 1024
const BEACON_MAX = 60 * 1024
const DELAYS = [1, 2, 4, 8, 16]

export interface TransportOptions {
  endpoint: string
  key: string
  sdk: { name: string; version: string }
  log: (message: string) => void
}

export class Transport {
  private queue: { event: WireEvent; bytes: number; tries: number }[] = []
  private dropped = 0
  private disabled = false
  private suspendedUntil = 0
  private timer: ReturnType<typeof setTimeout> | null = null
  private sending: Promise<void> | null = null

  constructor(private readonly options: TransportOptions) {
    if (typeof addEventListener === 'function') {
      // pagehide plutôt que unload : il se déclenche aussi sur mobile et ne casse pas le cache de navigation.
      addEventListener('pagehide', () => this.beacon())
      addEventListener('visibilitychange', () => {
        if (typeof document !== 'undefined' && document.visibilityState === 'hidden') this.beacon()
      })
    }
  }

  /** Nombre d'événements perdus depuis le dernier envoi, à joindre au prochain (puis remis à zéro). */
  takeDropped(): number {
    const n = this.dropped
    this.dropped = 0
    return n
  }

  enqueue(event: WireEvent): void {
    if (this.disabled) return
    const bytes = JSON.stringify(event).length
    this.queue.push({ event, bytes, tries: 0 })
    while (this.queue.length > MAX_EVENTS || this.size() > MAX_BYTES) {
      this.queue.shift()
      this.dropped++
    }
    this.schedule(1000)
  }

  /** Envoie ce qui attend ; la promesse se résout quand la file est vide ou que l'envoi est suspendu. */
  async flush(): Promise<void> {
    if (this.timer) clearTimeout(this.timer)
    this.timer = null
    while (this.queue.length > 0 && !this.disabled && Date.now() >= this.suspendedUntil) {
      const before = this.queue.length
      await (this.sending ??= this.send().finally(() => (this.sending = null)))
      if (this.queue.length >= before) break
    }
  }

  private schedule(ms: number): void {
    if (this.timer || this.disabled) return
    this.timer = setTimeout(() => {
      this.timer = null
      void this.flush()
    }, Math.max(ms, this.suspendedUntil - Date.now()))
  }

  private size(): number {
    return this.queue.reduce((n, q) => n + q.bytes, 0)
  }

  private body(items: { event: WireEvent }[]): string {
    return JSON.stringify({ v: 1, sent_at: new Date().toISOString(), sdk: this.options.sdk, events: items.map((q) => q.event) })
  }

  private async send(): Promise<void> {
    const batch = this.queue.slice(0, MAX_EVENTS)
    const body = this.body(batch)
    let status = 0
    let retryAfter = 0
    try {
      const response = await fetch(`${this.options.endpoint}/v1/events`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-EE-Key': this.options.key },
        body,
        keepalive: body.length < BEACON_MAX,
        credentials: 'omit',
      })
      status = response.status
      retryAfter = Number(response.headers.get('Retry-After')) || 60
    } catch {
      status = 0
    }
    if (status >= 200 && status < 300) {
      this.remove(batch)
    } else if (status === 401) {
      this.options.log('clé publique refusée (401) : plus aucun envoi depuis cette page')
      this.disabled = true
      this.queue = []
    } else if (status === 429) {
      this.suspendedUntil = Date.now() + retryAfter * 1000
      this.schedule(retryAfter * 1000)
    } else if (status === 0 || status >= 500) {
      const next = Math.min(...batch.map((q) => ++q.tries))
      const delay = DELAYS[next - 1]
      if (delay === undefined) {
        this.remove(batch)
        this.dropped += batch.length
      } else {
        this.suspendedUntil = Date.now() + delay * 1000
        this.schedule(delay * 1000)
      }
    } else {
      // 400, 403 (origine non autorisée), 413, 415 : un nouvel essai donnerait la même réponse.
      this.options.log(`lot refusé (${status}) : abandonné`)
      this.remove(batch)
    }
  }

  private remove(batch: unknown[]): void {
    this.queue = this.queue.filter((q) => !batch.includes(q))
  }

  /** Dernière chance à la fermeture de la page : sendBeacon ne peut poser aucun en-tête (§3.3). */
  private beacon(): void {
    if (this.disabled || this.queue.length === 0 || typeof navigator === 'undefined' || !navigator.sendBeacon) return
    const batch: typeof this.queue = []
    for (const q of this.queue) {
      if (this.body([...batch, q]).length > BEACON_MAX) break
      batch.push(q)
    }
    if (batch.length === 0) return
    const url = `${this.options.endpoint}/v1/events?key=${encodeURIComponent(this.options.key)}`
    if (navigator.sendBeacon(url, new Blob([this.body(batch)], { type: 'text/plain' }))) this.remove(batch)
  }
}
