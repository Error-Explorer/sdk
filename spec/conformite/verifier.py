#!/usr/bin/env python3
"""Vérifie la cohérence entre le schéma et les cas de conformité du protocole d'envoi v1.

- Chaque signature HMAC des cas est recalculée à partir de la clé de test.
- Niveau « schema » : le corps doit passer ou échouer le schéma exactement comme l'annonce le cas.
- Niveau « ingest » : le corps, s'il est lisible, doit passer le schéma ; le refus attendu vient
  alors d'une règle d'ingest. (signature, horloge, doublon, fenêtre…), pas du schéma.

Usage : python3 verifier.py      (code de sortie 1 au premier écart)
Dépendance : jsonschema >= 4.
"""
import hashlib
import hmac
import json
import sys
from pathlib import Path

from jsonschema import Draft202012Validator, FormatChecker

ICI = Path(__file__).resolve().parent
SCHEMA = json.loads((ICI.parent / "schema" / "envoi.schema.json").read_text(encoding="utf-8"))
CAS = json.loads((ICI / "cas.json").read_text(encoding="utf-8"))

fmt = FormatChecker()
enveloppe = Draft202012Validator(SCHEMA, format_checker=fmt)
evenement = Draft202012Validator({"$ref": "#/$defs/event", "$defs": SCHEMA["$defs"]}, format_checker=fmt)
# L'enveloppe seule, sans descendre dans les événements : un événement invalide n'invalide pas le lot.
schema_lot = dict(SCHEMA, properties=dict(SCHEMA["properties"], events={k: v for k, v in SCHEMA["properties"]["events"].items() if k != "items"}))
lot = Draft202012Validator(schema_lot, format_checker=fmt)

cle = CAS["cle_de_test"]
ecarts = []


def ecart(cas, message):
    ecarts.append(f"{cas['id']} ({cas['titre']}) : {message}")


def chemin(err):
    return "/" + "/".join(str(p) for p in err.absolute_path)


for cas in CAS["cas"]:
    req, att = cas["requete"], cas["attendu"]

    # 1. Signature
    signe = req.get("signe_avec")
    if signe:
        secret = {"secret": cle["secret"], "ancien_secret": cle["ancien_secret"]}.get(signe["secret"], signe.get("valeur"))
        ts = req["entetes"]["X-EE-Timestamp"]
        message = f"{ts}\n{req['methode']}\n{signe['chemin']}\n{req['corps']}"
        attendue = "v1=" + hmac.new(secret.encode(), message.encode(), hashlib.sha256).hexdigest()
        if req["entetes"].get("X-EE-Signature") != attendue:
            ecart(cas, "signature incohérente avec signe_avec")

    if not req["corps"]:
        continue
    try:
        corps = json.loads(req["corps"])
    except json.JSONDecodeError:
        if att["statut"] != 400:
            ecart(cas, "corps illisible mais statut attendu différent de 400")
        continue

    erreurs_lot = sorted(lot.iter_errors(corps), key=lambda e: list(e.absolute_path))
    evts = corps.get("events") if isinstance(corps.get("events"), list) else []
    rejetes = [i for i, e in enumerate(evts) if any(True for _ in evenement.iter_errors(e))]

    if cas["niveau"] == "schema":
        if att["statut"] == 400:
            if not erreurs_lot:
                ecart(cas, "l'enveloppe passe le schéma alors qu'un 400 est attendu")
            elif att.get("erreur_chemin") and not any(chemin(e).startswith(att["erreur_chemin"]) for e in erreurs_lot):
                ecart(cas, f"aucune erreur sur {att['erreur_chemin']} : {[chemin(e) for e in erreurs_lot]}")
            continue
        if erreurs_lot:
            ecart(cas, f"enveloppe refusée : {[e.message for e in erreurs_lot]}")
        if rejetes != att.get("rejected_index", []):
            details = {i: [e.message for e in evenement.iter_errors(evts[i])] for i in rejetes}
            ecart(cas, f"événements rejetés {rejetes}, attendus {att.get('rejected_index', [])} ; {details}")
        if "accepted" in att and len(evts) - len(rejetes) != att["accepted"]:
            ecart(cas, f"{len(evts) - len(rejetes)} acceptés selon le schéma, {att['accepted']} attendus")
    else:
        if erreurs_lot or rejetes:
            ecart(cas, f"niveau ingest : le corps devrait passer le schéma ({[e.message for e in erreurs_lot]}, rejetés {rejetes})")

if ecarts:
    print("\n".join(ecarts))
    sys.exit(1)
print(f"{len(CAS['cas'])} cas vérifiés, schéma et signatures cohérents.")
