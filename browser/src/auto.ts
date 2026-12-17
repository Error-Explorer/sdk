/**
 * Script autonome, inséré par l'extension WordPress et le SDK PHP : lit sa configuration dans
 * `window.ErrorExplorerConfig` (posée juste avant) et expose l'API dans `window.ErrorExplorer`.
 */
import * as ErrorExplorer from './index'

declare global {
  interface Window {
    ErrorExplorer?: typeof ErrorExplorer
    ErrorExplorerConfig?: ErrorExplorer.Options
  }
}

window.ErrorExplorer = ErrorExplorer
if (window.ErrorExplorerConfig) ErrorExplorer.init(window.ErrorExplorerConfig)
