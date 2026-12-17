import { defineConfig } from 'vitest/config'

export default defineConfig({
  test: { environment: 'jsdom', environmentOptions: { jsdom: { url: 'https://boutique.boulangerie-martin.fr/panier?promo=NOEL&token=abc' } } },
})
