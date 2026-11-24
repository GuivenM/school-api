# Frais de scolarité et paiements

Montants en **francs CFA entiers** (pas de centimes). La devise affichée est `FCFA` ; elle se change avec le paramètre d'école `devise`.

## Qui fait quoi
| Rôle | Droits |
|---|---|
| directeur | fixe le barème (`/api/frais`), accorde des remises (`/api/remises`), **annule** un paiement |
| comptable | encaisse (`POST /api/paiements`), lit paiements, remises, situations, impayés, édite les reçus |
| secrétariat | lit le barème (pour renseigner les familles) ; ne voit ni n'encaisse les paiements |
| tuteur / élève | voit la situation et les reçus **valides** de ses enfants (voir plus bas) |

## Barème : `Frais`
Une ligne = un libellé, un montant, une année, un niveau (vide = tous les niveaux) et une échéance facultative.
`POST /api/frais` `{"annee": "/api/annees_scolaires/1", "niveau": "/api/niveaux/1", "libelle": "Scolarité", "montant": 150000, "echeance": "2026-10-31"}`.
Filtres : `?annee=` et `?niveau=`. Modifiable tant que l'année n'est pas clôturée ; une ligne déjà utilisée (paiement ou remise) ne peut pas être supprimée (`409`).

## Remises : `Remise`
Réduction d'un élève sur une ligne (bourse, fratrie...) : `{"inscription": "...", "frais": "...", "motif": "Bourse", "montant": 20000}`. Une seule par élève et par ligne (la modifier avec `PATCH`) ; elle ne peut pas dépasser le montant de la ligne.

## Paiements
`POST /api/paiements` `{"inscription": 12, "frais": 3, "montant": 50000, "mode": "especes", "datePaiement": "2026-10-05", "reference": "...", "verseur": "Mme Koffi"}` (identifiants ou IRI ; date, référence et verseur facultatifs).
- Modes : `especes`, `mobile_money`, `virement`, `cheque`.
- Le paiement s'impute sur **une ligne** qui concerne l'élève (même année, même niveau) et **ne peut pas dépasser son reste** (`422` avec le reste possible).
- Il reçoit un **numéro de reçu** `REC-AAAA-NNNNNN` (année de début de l'année scolaire), attribué de façon atomique.
- La date ne peut pas être dans le futur ; elle vaut aujourd'hui par défaut.
- **Jamais modifié ni supprimé** : `POST /api/paiements/{id}/annuler` `{"motif": "Erreur de saisie"}` (directeur, motif obligatoire, une seule fois). Le reçu reste dans les comptes, marqué ANNULÉ ; la somme redevient due.
- Lecture : `GET /api/paiements` (filtres `inscription`, `frais`, `statut`, `mode`, `numero`) et `GET /api/paiements/{id}`.
- Reçu : `GET /api/paiements/{id}/recu.pdf` (A5).

## Situation et impayés
- `GET /api/inscriptions/{id}/situation-financiere` : par ligne `montant`, `remise`, `du`, `paye`, `reste`, `enRetard` (échéance dépassée), les totaux et tous les paiements. `reste` négatif = trop-perçu (par exemple remise accordée après paiement).
- `GET /api/annees_scolaires/{id}/impayes?classe=<id>` : élèves avec un reste positif, du plus élevé au plus faible, avec totaux (`du`, `paye`, `reste`) et effectifs.

## Espace famille
- `GET /api/me/inscriptions/{id}/frais` : même situation, avec les paiements valides seulement.
- `GET /api/me/paiements/{id}/recu.pdf` : reçu d'un paiement valide d'un enfant du compte ; sinon `404`.
