/**
 * Filtre des données sensibles (protocole §6.1), le même que celui du SDK PHP et du serveur : la valeur de toute clé
 * dont le nom contient un mot sensible, sans tenir compte de la casse ni des séparateurs (`X-Api-Key`, `api.key` et
 * `apiKey` valent `api_key`), devient `[Filtered]`.
 */
export const FILTERED = '[Filtered]'

const KEYS = ['password', 'passwd', 'pwd', 'secret', 'token', 'api_key', 'apikey', 'auth', 'authorization', 'cookie', 'session', 'csrf', 'credit', 'card', 'iban', 'cvv']
/** Clés dont la valeur est une adresse : ses paramètres sont filtrés comme ceux de la page. */
const URL_KEYS = ['url', 'referer', 'referrer', 'href', 'location', 'from', 'to']
/** Ce qui ressemble à un secret dans un texte libre : numéro de carte, jeton « Bearer », clés d'API préfixées. */
const PATTERNS: [RegExp, string][] = [
  [/\b(?:\d[ -]?){13,19}\b/g, FILTERED],
  [/\b(Bearer|Basic)\s+[A-Za-z0-9._~+/=-]{8,}/gi, `$1 ${FILTERED}`],
  [/\b(?:sk|pk|rk)_(?:live|test)_[A-Za-z0-9]{8,}/g, FILTERED],
  [/\bees_[0-9A-Za-z]{43}\b/g, FILTERED],
]

const compact = (key: string): string => key.toLowerCase().replace(/[^a-z0-9]/g, '')

export class Scrubber {
  private readonly words: string[]

  constructor(extra: string[] = []) {
    this.words = [...new Set([...KEYS, ...extra].map(compact).filter((w) => w !== ''))]
  }

  isSensitive(key: string): boolean {
    const k = compact(key)
    return this.words.some((w) => k.includes(w))
  }

  /** Copie filtrée d'un objet (profondeur 5 au plus, comme le serveur). */
  object(data: unknown, depth = 0, kept: string[] = []): unknown {
    if (depth > 5) return '[…]'
    if (Array.isArray(data)) return data.slice(0, 100).map((v) => this.object(v, depth + 1))
    if (data === null || typeof data !== 'object') return typeof data === 'string' ? this.text(data) : data
    const out: Record<string, unknown> = {}
    for (const [key, value] of Object.entries(data as Record<string, unknown>)) {
      if (!kept.includes(key) && this.isSensitive(key)) out[key] = FILTERED
      else if (typeof value === 'string' && URL_KEYS.includes(key.toLowerCase())) out[key] = this.url(value)
      else out[key] = this.object(value, depth + 1)
    }
    return out
  }

  /** Adresse : identifiants retirés, paramètres sensibles de la requête et du fragment filtrés. */
  url(raw: string): string {
    let u: URL
    try {
      u = new URL(raw, typeof location === 'undefined' ? 'http://localhost/' : location.href)
    } catch {
      return this.text(raw)
    }
    if (u.username || u.password) {
      u.username = ''
      u.password = ''
    }
    for (const key of [...u.searchParams.keys()]) {
      if (this.isSensitive(key)) u.searchParams.set(key, FILTERED)
    }
    if (u.hash.includes('=')) {
      const hash = new URLSearchParams(u.hash.slice(1))
      for (const key of [...hash.keys()]) {
        if (this.isSensitive(key)) hash.set(key, FILTERED)
      }
      u.hash = hash.toString()
    }
    return u.toString()
  }

  /** Paramètres de la page, filtrés. Les autres valeurs restent telles quelles : c'est là que se voit une injection. */
  query(search: string): Record<string, string> {
    const out: Record<string, string> = {}
    new URLSearchParams(search).forEach((value, key) => {
      out[key] = this.isSensitive(key) ? FILTERED : value
    })
    return out
  }

  text(value: string): string {
    return PATTERNS.reduce((t, [re, by]) => t.replace(re, by), value)
  }
}
