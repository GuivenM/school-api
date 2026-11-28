# Fiches de classe : retrait des bulletins et vérification

Deux documents pour le travail de fin de trimestre, en PDF (en-tête avec l'identité et le logo de l'école, voir `docs/bulletins-formats.md`). Mêmes droits que la lecture des notes : secrétariat et directeur pour toutes les classes, enseignant pour les siennes (`403` sinon), pas le comptable.

`?periode=<id>` choisit le trimestre ; **sans `periode`, la fiche est annuelle** (une colonne par trimestre, moyenne annuelle et rang). Une fiche dont les résultats ne sont pas clôturés porte le bandeau « FICHE PROVISOIRE ».

| Route | Contenu |
|---|---|
| `GET /api/classes/{id}/fiche-retrait.pdf` | **Liste d'émargement** pour la remise des bulletins aux parents (A4 portrait) : n°, nom, matricule, total des points, coefficients, moyenne, rang, date de retrait et signature du parent ou tuteur (colonnes à remplir à la main). `?ordre=alphabetique` (défaut) ou `rang`. |
| `GET /api/classes/{id}/fiche-verification.pdf` | **Matrice des moyennes** (A4 paysage) : élèves × matières (avec coefficients), total, moyenne, rang, puis moyenne, plus forte et plus faible de la classe par matière. À contrôler par les enseignants **avant** la clôture. |
| `GET /api/classes/{id}/fiche-verification.csv` | La même matrice, pour Excel (séparateur `;`, UTF-8, décimales à la virgule). |
| `GET /api/classes/{id}/fiche-verification.xlsx` | Classeur Excel : onglet « Synthèse » et, pour un trimestre, **un onglet par matière** avec chaque évaluation (ABS, DISP, NE pour les statuts). Demande `composer require phpoffice/phpspreadsheet` (sinon `501` avec ce message : utilisez le CSV). |

Erreurs : `400` période inconnue ou d'une autre année que la classe ; `422` ordre invalide ; `403` classe non autorisée.

Règles de lecture : une case vide signifie « pas de note » ; le rang ne compte que les élèves qui ont une moyenne ; les noms commençant par `=`, `+`, `-` ou `@` sont protégés dans le CSV et l'Excel (jamais interprétés comme formules).
