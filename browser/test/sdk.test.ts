import Ajv2020 from 'ajv/dist/2020'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { Client } from '../src/client'
import { Scrubber } from '../src/scrub'
import { parseStack } from '../src/stack'
import { environmentContexts } from '../src/context'

const KEY = 'eepk_' + 'A'.repeat(22)
const schema = JSON.parse(readFileSync(resolve(__dirname, '../../spec/schema/envoi.schema.json'), 'utf8'))
const validate = new Ajv2020({ strict: false, allErrors: true }).compile(schema)

type Sent = { url: string; init: RequestInit; body: { events: Record<string, any>[] } }

function fakeFetch(statuses: number[] = []): { sent: Sent[]; fn: ReturnType<typeof vi.fn> } {
  const sent: Sent[] = []
  const fn = vi.fn(async (url: string, init: RequestInit) => {
    sent.push({ url, init, body: JSON.parse(String(init.body)) })
    const status = statuses.shift() ?? 202
    return new Response(null, { status, headers: status === 429 ? { 'Retry-After': '30' } : {} })
  })
  return { sent, fn }
}

describe('filtre', () => {
  const s = new Scrubber()
  it('masque les clés sensibles sans tenir compte des séparateurs', () => {
    expect(s.object({ 'X-Api-Key': 'k', apiKey: 'k', motDePasse: 'x', password_confirm: 'p', panier: { csrf_token: 't', articles: 3 } })).toEqual({
      'X-Api-Key': '[Filtered]', apiKey: '[Filtered]', motDePasse: 'x', password_confirm: '[Filtered]', panier: { csrf_token: '[Filtered]', articles: 3 },
    })
  })
  it('filtre les paramètres sensibles des adresses, jamais les autres', () => {
    expect(s.url('https://u:p@site.fr/a?token=1&q=%27%20OR%201%3D1#access_token=2&x=1')).toBe("https://site.fr/a?token=%5BFiltered%5D&q=%27+OR+1%3D1#access_token=%5BFiltered%5D&x=1")
    expect(s.query('?id=1%27%20OR%201%3D1&session=abc')).toEqual({ id: "1' OR 1=1", session: '[Filtered]' })
  })
  it('masque ce qui ressemble à un secret dans un texte', () => {
    expect(s.text('carte 4111 1111 1111 1111, Bearer eyJhbGciOiJIUzI1NiJ9.x, sk_live_abcdefgh12')).toBe('carte [Filtered], Bearer [Filtered], [Filtered]')
  })
})

describe('piles d’appels', () => {
  const opts = { inAppOrigins: ['https://cdn.boulangerie-martin.fr'] }
  it('lit V8, en commençant par l’endroit où l’erreur a été levée', () => {
    const frames = parseStack(`TypeError: x is undefined
    at ajouter (https://boutique.boulangerie-martin.fr/js/panier.js:12:7)
    at async HTMLButtonElement.<anonymous> (https://cdn.boulangerie-martin.fr/app.js:3:1)
    at https://cdn.jsdelivr.net/npm/lib@1/x.js:1:99
    at chrome-extension://abc/content.js:5:5`, opts)
    expect(frames.map((f) => [f.function, f.filename, f.lineno, f.colno, f.in_app])).toEqual([
      ['ajouter', '/js/panier.js', 12, 7, true],
      ['HTMLButtonElement.<anonymous>', 'https://cdn.boulangerie-martin.fr/app.js', 3, 1, true],
      [null, 'https://cdn.jsdelivr.net/npm/lib@1/x.js', 1, 99, false],
      [null, 'chrome-extension://abc/content.js', 5, 5, false],
    ])
  })
  it('lit Gecko et WebKit', () => {
    const frames = parseStack(`ajouter@https://boutique.boulangerie-martin.fr/js/panier.js:12:7
@https://boutique.boulangerie-martin.fr/js/panier.js:40:3
global code@https://boutique.boulangerie-martin.fr/:5:10`, opts)
    expect(frames.map((f) => [f.function, f.lineno])).toEqual([['ajouter', 12], [null, 40], ['global code', 5]])
  })
})

describe('contexte', () => {
  it('donne la famille du navigateur et du système, jamais le user agent', () => {
    expect(environmentContexts('Mozilla/5.0 (iPhone; CPU iPhone OS 17_2 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.2 Mobile/15E148 Safari/604.1')).toEqual({
      browser: { name: 'Safari', version: '17.2' }, os: { name: 'iOS', version: '17.2' }, device: { type: 'mobile' },
    })
    expect(environmentContexts('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0').browser).toEqual({ name: 'Edge', version: '131.0' })
  })
})

describe('client', () => {
  let net: ReturnType<typeof fakeFetch>
  beforeEach(() => {
    vi.useFakeTimers()
    net = fakeFetch()
    vi.stubGlobal('fetch', net.fn)
  })
  afterEach(() => {
    vi.useRealTimers()
    vi.unstubAllGlobals()
  })

  it('produit un envoi conforme au schéma du protocole', async () => {
    const c = new Client({ key: KEY, endpoint: 'https://ingest.example/', release: 'boutique@2.3.1' })
    c.setUser({ id: 42, email: 'julie@example.fr' })
    c.setTag('page', 'panier')
    c.addBreadcrumb({ type: 'click', category: 'ui.click', message: 'button#payer', data: { href: '/paiement?token=x' } })
    const cause = new Error('Connexion refusée')
    const error = new TypeError('Cannot read properties of undefined (reading prix)', { cause })
    expect(c.captureException(error)).toMatch(/^[0-9a-f]{32}$/)
    await c.flush()

    expect(net.sent).toHaveLength(1)
    const { url, init, body } = net.sent[0]!
    expect(url).toBe('https://ingest.example/v1/events')
    expect((init.headers as Record<string, string>)['X-EE-Key']).toBe(KEY)
    expect(validate(body), JSON.stringify(validate.errors)).toBe(true)
    const event = body.events[0]!
    expect(event.exceptions.map((e: { type: string }) => e.type)).toEqual(['TypeError', 'Error'])
    expect(event.user).toEqual({ id: '42' })
    expect(event.request.url).toBe('https://boutique.boulangerie-martin.fr/panier?promo=NOEL&token=%5BFiltered%5D')
    expect(event.request.query).toEqual({ promo: 'NOEL', token: '[Filtered]' })
    expect(event.contexts.session.id).toMatch(/^[0-9a-f]{32}$/)
    expect(event.breadcrumbs[0].data.href).toContain('token=%5BFiltered%5D')
    expect(JSON.stringify(body)).not.toContain('julie')
  })

  it('refuse un identifiant de clé serveur dans une page', () => {
    const c = new Client({ key: 'eek_' + 'A'.repeat(22) })
    expect(c.enabled).toBe(false)
    expect(c.captureMessage('rien')).toBeNull()
  })

  it('ne remonte pas deux fois la même erreur, et pas plus de 10 par minute', async () => {
    const c = new Client({ key: KEY })
    const e = new Error('boucle')
    c.captureException(e)
    c.captureException(e)
    for (let i = 0; i < 20; i++) c.captureMessage(`message ${i}`)
    await c.flush()
    expect(net.sent.flatMap((s) => s.body.events)).toHaveLength(10)
  })

  it('applique ignoreErrors et beforeSend à toutes les captures', async () => {
    const c = new Client({ key: KEY, ignoreErrors: ['ResizeObserver loop'], beforeSend: (ev) => (ev.level === 'debug' ? null : ev) })
    c.captureException(new Error('ResizeObserver loop limit exceeded'))
    c.captureMessage('trace', 'debug')
    c.captureMessage('garde')
    await c.flush()
    expect(net.sent.flatMap((s) => s.body.events).map((e) => e.message)).toEqual(['garde'])
  })

  it('se tait après un 401 et attend Retry-After après un 429', async () => {
    net = fakeFetch([429, 202])
    vi.stubGlobal('fetch', net.fn)
    const c = new Client({ key: KEY })
    c.captureMessage('un')
    await c.flush()
    expect(net.sent).toHaveLength(1)
    await vi.advanceTimersByTimeAsync(29_000)
    expect(net.sent).toHaveLength(1)
    await vi.advanceTimersByTimeAsync(2_000)
    expect(net.sent).toHaveLength(2)

    net = fakeFetch([401])
    vi.stubGlobal('fetch', net.fn)
    const d = new Client({ key: KEY })
    d.captureMessage('deux')
    await d.flush()
    d.captureMessage('trois')
    await d.flush()
    expect(net.sent).toHaveLength(1)
  })

  it('renvoie après une panne avec le même event_id', async () => {
    net = fakeFetch([503, 202])
    vi.stubGlobal('fetch', net.fn)
    const c = new Client({ key: KEY })
    c.captureMessage('panne')
    await c.flush()
    await vi.advanceTimersByTimeAsync(1_100)
    expect(net.sent).toHaveLength(2)
    expect(net.sent[1]!.body.events[0]!.event_id).toBe(net.sent[0]!.body.events[0]!.event_id)
  })

  it('confie la file à sendBeacon quand la page se ferme, clé dans l’adresse et corps en text/plain', () => {
    const beacon = vi.fn(() => true)
    vi.stubGlobal('navigator', { ...navigator, sendBeacon: beacon })
    const c = new Client({ key: KEY, endpoint: 'https://ingest.example' })
    c.captureMessage('au revoir')
    dispatchEvent(new Event('pagehide'))
    expect(beacon).toHaveBeenCalledOnce()
    const [url, blob] = beacon.mock.calls[0] as unknown as [string, Blob]
    expect(url).toBe(`https://ingest.example/v1/events?key=${KEY}`)
    expect(blob.type).toBe('text/plain')
  })
})
