# Protocole d'envoi

| Fichier | Rôle |
|---|---|
| [`protocole.md`](protocole.md) | La spécification : points d'entrée, clés et signature, enveloppe, événements `error` et `security`, liste de blocage, données sensibles, réponses, renvois, limites, évolution. |
| [`schema/envoi.schema.json`](schema/envoi.schema.json) | Schéma JSON (draft 2020-12) du corps de `POST /v1/events`. |
| [`conformite/cas.json`](conformite/cas.json) | 36 cas de conformité : requête complète et réponse attendue. Niveau `schema` pour les SDK, niveau `ingest` pour le serveur. |
| [`conformite/verifier.py`](conformite/verifier.py) | Vérifie la cohérence des cas, du schéma et des signatures : `python3 spec/conformite/verifier.py` (dépendance : `jsonschema`). |

Les clés présentes dans les cas sont fictives et réservées aux tests.
