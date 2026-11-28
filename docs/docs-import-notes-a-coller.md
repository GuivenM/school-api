<!-- À coller dans docs/import.md, avant la section « Barème des frais » -->

## Notes d'une évaluation : `POST /api/evaluations/{id}/notes/import`
Mêmes droits que la saisie : le secrétariat, ou l'enseignant de la matière de l'évaluation. Multipart : `fichier` (CSV ou .xlsx) et `confirmer` (`1` pour écrire ; sinon aperçu).
1. `GET /api/evaluations/{id}/notes/modele.csv` : la liste des élèves en cours de la classe (`matricule;nom;prenoms;note`), à remplir.
2. Colonnes : `note` obligatoire, plus `matricule` **ou** `nom` + `prenoms` (le matricule est préféré ; deux élèves de même nom exigent le matricule).
3. Cellule `note` : un nombre (virgule ou point), `ABS` (absent), `DISP` (dispensé), `NE` (non évalué) ; **vide = ignorée** (élève pas encore noté).
4. Tout ou rien, avec les mêmes contrôles que la saisie en lot (valeur dans le barème, trimestre ouvert...). Une note existante pour le même élève est **remplacée**.
Réponses : aperçu `200`, import `201`, erreur en confirmation `422`. Rapport : `valides`, `erreurs` (par ligne), `resume` (`creees`, `remplacees`, `absents`, `dispenses`, `nonEvalues`, `sansNote`), `apercu`.

