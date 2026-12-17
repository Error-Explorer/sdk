/**
 * SDK navigateur d'Error Explorer : erreurs JavaScript des pages (non rattrapées, promesses rejetées, captures
 * manuelles), avec fil d'Ariane et contexte du visiteur, sans dépendance.
 *
 *     import * as ErrorExplorer from '@error-explorer/browser'
 *     ErrorExplorer.init({ key: 'eepk_…', release: 'boutique@2.3.1' })
 */
import type { Crumb } from './breadcrumbs'
import { Client, type Level, type Options, VERSION } from './client'

export type { Options, Level }
export { VERSION }

let client: Client | null = null

/** Installe le SDK. Un second appel garde le premier client. */
export function init(options: Options): Client {
  if (client) return client
  client = new Client(options)
  client.install()
  return client
}

export function getClient(): Client | null {
  return client
}

export const captureException = (error: unknown): string | null => client?.captureException(error) ?? null
export const captureMessage = (message: string, level: Level = 'info'): string | null => client?.captureMessage(message, level) ?? null
export const addBreadcrumb = (crumb: Crumb): void => client?.addBreadcrumb(crumb)
export const setUser = (user: { id?: string | number; email?: string; username?: string } | null): void => client?.setUser(user)
export const setTag = (key: string, value: string): void => client?.setTag(key, value)
export const setExtra = (key: string, value: unknown): void => client?.setExtra(key, value)
export const setContext = (name: string, context: Record<string, unknown> | null): void => client?.setContext(name, context)
export const flush = (): Promise<void> => client?.flush() ?? Promise.resolve()

/** Pour les tests : oublie le client installé. */
export function _reset(): void {
  client = null
}
