// Deux sorties : module ES (paquet npm) et script autonome minifié (inséré par l'extension WordPress et le SDK PHP).
import { build } from 'esbuild'
import { copyFileSync, mkdirSync } from 'node:fs'

const common = { entryPoints: ['src/index.ts'], bundle: true, target: 'es2018', legalComments: 'none' }
await build({ ...common, format: 'esm', outfile: 'dist/error-explorer.mjs' })
await build({ ...common, entryPoints: ['src/auto.ts'], format: 'iife', minify: true, outfile: 'dist/error-explorer.min.js' })

// Embarqué dans le SDK PHP (ErrorExplorer::browserScript) : versionné avec lui, vérifié à jour par la CI.
mkdirSync('../php/resources', { recursive: true })
copyFileSync('dist/error-explorer.min.js', '../php/resources/error-explorer.min.js')
