# MMICallAssist — assistant d'appel

Module Dolibarr (19 et au-delà). Pendant un appel téléphonique, il affiche la conversation en direct et propose,
au fil de ce qui se dit, les actions Dolibarr utiles. **Rien n'est écrit sans un clic de l'utilisateur.**

Licence : GPL-3.0-or-later (voir COPYING).

## Ce que propose l'assistant

| Bloc | Propositions |
|---|---|
| Client | le tiers retrouvé par le numéro de l'appelant (fiche ou contacts, toutes écritures du numéro), puis par le nom entendu ; « C'est ce client », ou création du tiers avec un formulaire prérempli |
| Demande | la référence citée (devis, commande, expédition, facture, y compris la référence client) ; l'onglet qui correspond à l'intention entendue, documents en cours d'abord |
| Projet et devis | création du projet (titre entendu, résumé de l'appel en description) et d'un devis brouillon, ou reprise d'un brouillon existant |
| Produits entendus | pour chaque produit cité, les produits du catalogue qui correspondent, au prix du client, avec la quantité entendue et l'ajout au devis |

Sans téléphonie, la page sert aussi à la main : on saisit un numéro (ou on l'ouvre avec `assist.php?tel=…`).

## Fonctionnement

```
appel ─ Asterisk ─ karl-coach (transcription, conseils, « pistes » JSON) ─► standard ─ flux WebSocket par société
                                                                                    │ ticket (clé de la société)
navigateur (assist.php + js/assist.js) ◄────────────────────────────────────────────┘
        └── ajax/api.php ─ class/mmicallassist.class.php ─ objets natifs Dolibarr
```

1. La page demande un ticket à `ajax/api.php?action=ticket` ; le serveur Dolibarr l'obtient du standard
   (`POST /ext/jeton`) avec la clé de la société, qui ne quitte jamais le serveur.
2. Le navigateur ouvre le flux du standard avec ce ticket (usage unique, 60 s) et reçoit les seuls appels de la
   société : début et fin, phrases, conseils et pistes extraites par l'IA (client, intention, référence, projet,
   produits et quantités, résumé).
3. Recherches et créations passent par `ajax/api.php` (lectures en GET, écritures en POST avec jeton CSRF), qui
   appelle `MmiCallAssist` : classes natives (Societe, Propal, Project, Product…), numérotations, triggers et
   droits de Dolibarr.

## Droits

Un seul droit propre : « Utiliser l'assistant d'appel ». Chaque action exige en plus le droit natif correspondant
(lire les factures, créer un tiers, créer un devis…), et un utilisateur limité à ses clients ne voit qu'eux. Le
bouton de création de projet n'apparaît que si le module Projets est actif et autorisé.

## Réglages

| Constante | Rôle |
|---|---|
| `MMICALLASSIST_STANDARD_URL` | adresse du standard (ex. `https://standard.iprospective.fr`) |
| `MMICALLASSIST_KEY` | clé de la société, délivrée par le standard (`standard.py cle-societe <société>`) |
| `MMICALLASSIST_DOCS_LIMIT` | documents listés par type (8) |
| `MMICALLASSIST_PRODUCTS_LIMIT` | produits proposés par produit entendu (4) |
| `MMICALLASSIST_NEW_THIRDPARTY_TYPE` | type du tiers créé : 1 client, 2 prospect, 3 les deux |

Côté standard, l'origine du Dolibarr (ex. `https://erp.exemple.fr`) doit figurer dans les origines admises de la
société ; si le Dolibarr pose une CSP, y autoriser `connect-src wss://<standard>`.

## Fichiers

- `assist.php` : la page (cadre et configuration du script) ;
- `js/assist.js`, `css/assist.css` : l'interface ;
- `ajax/api.php` : point d'entrée AJAX ;
- `class/mmicallassist.class.php` : la logique (recherches, créations, contrôles de droits) ;
- `core/parameters.inc.php`, `admin/setup.php` : réglages (moteur de mmicommon).
