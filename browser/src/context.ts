/**
 * Contexte du visiteur, sans user agent complet : famille et version du navigateur et du système, type d'appareil. Et
 * une session anonyme (identifiant aléatoire, renouvelé après 30 minutes d'inactivité) pour compter les visiteurs
 * touchés quand personne n'est connecté. Jamais le cookie de session du site.
 */
export interface Contexts {
  browser?: { name: string; version?: string }
  os?: { name: string; version?: string }
  device?: { type: 'mobile' | 'tablet' | 'desktop' }
  session?: { id: string }
}

const SESSION_KEY = 'error-explorer.session'
const SESSION_IDLE_MS = 30 * 60 * 1000

export function environmentContexts(ua: string = typeof navigator === 'undefined' ? '' : navigator.userAgent): Contexts {
  const out: Contexts = {}
  const browser = matchFirst(ua, [
    ['Edge', /Edg(?:e|A|iOS)?\/([\d.]+)/],
    ['Opera', /OPR\/([\d.]+)/],
    ['Samsung Internet', /SamsungBrowser\/([\d.]+)/],
    ['Firefox', /(?:Firefox|FxiOS)\/([\d.]+)/],
    ['Chrome', /(?:Chrome|CriOS)\/([\d.]+)/],
    ['Safari', /Version\/([\d.]+).*Safari\//],
  ])
  if (browser) out.browser = browser
  const os = matchFirst(ua, [
    ['iOS', /(?:iPhone|iPad|iPod).*? OS ([\d_]+)/],
    ['Android', /Android ([\d.]+)/],
    ['Windows', /Windows NT ([\d.]+)/],
    ['macOS', /Mac OS X ([\d_]+)/],
    ['ChromeOS', /CrOS [\w]+ ([\d.]+)/],
    ['Linux', /Linux()/],
  ])
  if (os) out.os = { name: os.name, ...(os.version ? { version: os.version.replace(/_/g, '.') } : {}) }
  if (ua) out.device = { type: /iPad|Tablet/i.test(ua) ? 'tablet' : /Mobi|iPhone|Android/i.test(ua) ? 'mobile' : 'desktop' }
  return out
}

function matchFirst(ua: string, rules: [string, RegExp][]): { name: string; version?: string } | null {
  for (const [name, re] of rules) {
    const m = re.exec(ua)
    if (m) {
      const version = m[1]?.split('.').slice(0, 2).join('.')
      return version ? { name, version } : { name }
    }
  }
  return null
}

/** Identifiant de session anonyme ; sans stockage disponible, un identifiant pour la page seulement. */
export function sessionId(now: number = Date.now()): string {
  try {
    const saved = JSON.parse(sessionStorage.getItem(SESSION_KEY) ?? 'null') as { id?: unknown; at?: unknown } | null
    const id = saved && typeof saved.id === 'string' && typeof saved.at === 'number' && now - saved.at < SESSION_IDLE_MS ? saved.id : randomId(16)
    sessionStorage.setItem(SESSION_KEY, JSON.stringify({ id, at: now }))
    return id
  } catch {
    return pageSession
  }
}

/** Identifiant hexadécimal aléatoire (crypto.getRandomValues). */
export function randomId(bytes: number): string {
  const b = new Uint8Array(bytes)
  if (typeof crypto !== 'undefined' && crypto.getRandomValues) crypto.getRandomValues(b)
  else for (let i = 0; i < bytes; i++) b[i] = Math.floor(Math.random() * 256)
  return Array.from(b, (x) => x.toString(16).padStart(2, '0')).join('')
}

const pageSession = randomId(16)
