/** Lecture des piles d'appels des moteurs V8 (Chrome, Edge), Gecko (Firefox) et WebKit (Safari). */
export interface Frame {
  filename?: string
  abs_path?: string
  function: string | null
  lineno?: number
  colno?: number
  in_app: boolean
}

const V8 = /^\s*at (?:(.+?) \()?((?:[a-z][\w+.-]*:\/\/|\/|<anonymous>)[^\s)]*?|[^\s()]+?):(\d+)(?::(\d+))?\)?\s*$/i
const GECKO = /^\s*(.*?)(?:\((.*?)\))?@(.+?):(\d+)(?::(\d+))?\s*$/
const EXTENSION = /^(?:chrome|moz|safari(?:-web)?)-extension:\/\//

export interface StackOptions {
  /** Origines considérées comme « votre code » en plus de celle de la page (CDN du site, par exemple). */
  inAppOrigins: string[]
}

export function parseStack(stack: string | undefined, options: StackOptions): Frame[] {
  if (!stack) return []
  const frames: Frame[] = []
  for (const line of stack.split('\n')) {
    const v8 = V8.exec(line)
    const gecko = v8 ? null : GECKO.exec(line)
    if (v8) frames.push(frame(v8[1], v8[2], v8[3], v8[4], options))
    else if (gecko && gecko[3]) frames.push(frame(gecko[1], gecko[3], gecko[4], gecko[5], options))
    if (frames.length >= 100) break
  }
  return frames
}

function frame(fn: string | undefined, url: string | undefined, line: string | undefined, col: string | undefined, options: StackOptions): Frame {
  const name = fn ? fn.replace(/^async\s+/, '').replace(/^Object\./, '').trim() : ''
  const out: Frame = { function: name === '' || name === '<anonymous>' ? null : name.slice(0, 300), in_app: inApp(url, options) }
  if (url) {
    out.abs_path = url.slice(0, 2000)
    out.filename = shortName(url).slice(0, 1000)
  }
  const l = Number(line)
  const c = Number(col)
  if (l >= 1) out.lineno = l
  if (c >= 1) out.colno = c
  return out
}

/** Le chemin seul pour un script de la page, l'adresse complète pour un script d'ailleurs. */
function shortName(url: string): string {
  try {
    const u = new URL(url)
    if (u.origin === 'null') return url // extension du navigateur, blob: ou data:
    if (typeof location !== 'undefined' && u.origin === location.origin) return u.pathname
    return u.origin + u.pathname
  } catch {
    return url
  }
}

function inApp(url: string | undefined, options: StackOptions): boolean {
  if (!url || EXTENSION.test(url) || url === '<anonymous>') return false
  try {
    const origin = new URL(url).origin
    const page = typeof location === 'undefined' ? '' : location.origin
    return origin === page || options.inAppOrigins.includes(origin)
  } catch {
    return false
  }
}
