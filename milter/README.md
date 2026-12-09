# Démo Milter avec AgentJ

Dans un mail marqué `X-AgentJ-Demo: rewrite-word`, la démo remplace la
première occurrence du mot `orange` par `mandarine` dans chaque partie HTML
affichable. Elle montre le décodage MIME, la réécriture du HTML et la signature
DKIM après modification.

## Lancer la démo

Depuis la racine d’AgentJ, avec Docker Compose v2 et BuildKit :

```sh
docker compose -p agentj-milter-poc -f compose.milter-local.yml up --build -d --wait
```

Le projet Compose utilise sa propre base, ses propres volumes et une clé DKIM de démonstration.
Aucun fichier `.env` n’est requis.

| Service | Accès local | Variable de port |
|---|---|---|
| SMTP entrant | `127.0.0.1:11025` | `MILTER_DEMO_SMTP_PORT` |
| AgentJ | [127.0.0.1:18090](http://127.0.0.1:18090) (`admin` / `agentj-demo`) | `MILTER_DEMO_APP_PORT` |
| Mailpit | [127.0.0.1:18025](http://127.0.0.1:18025) | `MILTER_DEMO_MAILPIT_PORT` |

## Envoyer un mail

L’exemple envoie un HTML encodé en base64, une version texte et une pièce jointe :

```sh
python3 - <<'PY'
from email.message import EmailMessage
from os import environ
from smtplib import SMTP

message = EmailMessage()
message["From"] = "sender@example.test"
message["To"] = "first@in.agentj.test, second@in.agentj.test"
message["Subject"] = "Démo Milter : réécriture MIME"
message["X-AgentJ-Demo"] = "rewrite-word"
message.set_content("Version texte conservée.")
message.add_alternative("<p>Démo : orange.</p>", subtype="html", cte="base64")
message.add_attachment(b"Piece jointe de demonstration.\n",
                       maintype="application", subtype="octet-stream", filename="demo.txt")

with SMTP("127.0.0.1", int(environ.get("MILTER_DEMO_SMTP_PORT", "11025"))) as smtp:
    smtp.send_message(message)
PY
```

Dans Mailpit, les deux copies affichent **Démo : mandarine.** La version texte
et la pièce jointe restent intactes. La source contient une signature DKIM
`d=agentj.test; s=demo`. Pour voir le cas inchangé, remplacer `orange` par `pomme`
dans l’exemple : en mode `on-policy-change`, Go n’ajoute alors pas de signature.

## Arrêter la démo

```sh
docker compose -p agentj-milter-poc -f compose.milter-local.yml down
```

Cette commande conserve les volumes.

## Comprendre le trajet du mail

1. **Avant Amavis**, Postfix appelle Go pour vérifier SPF, DKIM, DMARC et ARC.
   Amavis filtre le mail avec ClamAV et SpamAssassin, qui réutilise les résultats de Go.
2. **Après Amavis**, Postfix reçoit le mail sur le port de réinjection (`10025`),
   puis envoie une copie par destinataire à son relais SMTP local (`127.0.0.1:10026`).
   Ce relais appelle le second listener Go (`127.0.0.1:9999`), qui importe les
   résultats d’authentification issus de ce trajet.
3. **Go → PHP** : l’IPC v2 transmet les métadonnées sur un socket Unix.
   Pour les messages marqués, [`DemoPolicy.php`](../app/milter-demo/DemoPolicy.php)
   demande le `.eml` partagé en lecture seule. Le SDK parcourt le MIME,
   décode le HTML affichable et donne ses octets à la policy. Dans l’exemple,
   `orange` débute à l’octet 11 du HTML décodé. Cette position reste interne à PHP.
4. **PHP → Go** : le SDK réencode le HTML et renvoie la plage MIME à remplacer et
   ses nouveaux octets. Go applique le patch, prépare le MIME pour une livraison
   en 7 bits si nécessaire, signe si le contenu a changé et rend le résultat à Postfix.

Le plafond d’entrée est de 24 000 000 octets, pour laisser de la place aux en-têtes
sous la limite de 25 Mio du SDK. La démo vise le mail entrant ordinaire.

## Références techniques

- [Moteur Go : configuration et vérifications](milter-kit-go/README.md)
- [SDK PHP : API et worker supervisé](milter-kit-php/README.md)
- [Contrat IPC v2](milter-kit-go/docs/ipc-v2.md)
