# Format des bulletins et identité de l'école

Chaque école choisit le **modèle** de ses bulletins et règle des **options** ; son identité (nom, pays, adresse, téléphone, email, slogan, logo) alimente l'en-tête des bulletins (et des prochains documents : fiches, reçus).

## Modèles
| Code | Contenu |
|---|---|
| `compact` (défaut, = le bulletin actuel) | matières, coefficients, moyennes, rangs, appréciations ; en-tête sobre |
| `classique` | en-tête institutionnel (pays, logo, coordonnées, slogan), moyennes **faible et forte de la classe** par matière, bilan de l'élève et de la classe, **distinctions et sanctions** (cases à cocher à la main), récapitulatif des trimestres au dernier trimestre, appréciation automatique par tranches de moyenne |
| `detaille` | `classique` + le **détail des évaluations** de chaque matière : moyenne des interrogations, devoirs (jusqu'à 4), composition, moyenne × coefficient |

Un modèle est un jeu d'options de départ. **Seules les options que l'école modifie sont enregistrées** (surcharges).

## Options
| Option | Rôle |
|---|---|
| `detailEvaluations` | colonnes interrogations, devoirs, composition, moy.×coef |
| `rangMatiere` | rang dans chaque matière |
| `moyennesClasseMatiere` | moyennes faible et forte de la classe, par matière |
| `bilanClasse` | encadré moyenne la plus forte / la plus faible / moyenne de la classe |
| `distinctions` | tableau « Distinctions et sanctions » (félicitations, encouragements, tableau d'honneur, avertissement, blâme) |
| `recapTrimestres` | moyennes de chaque trimestre et moyenne annuelle, sur le bulletin du dernier trimestre |
| `appreciationAutomatique` | mention déduite de la moyenne quand l'enseignant n'a rien écrit |
| `entetePays` / `enteteLogo` / `enteteCoordonnees` | lignes de l'en-tête institutionnel |
| `orientation` | `portrait` ou `paysage` (A4) |
| `signatures` | 1 à 4 libellés (« Le directeur des études »...) |
| `tranches` | `[{"min": 0, "libelle": "Insuffisant"}, {"min": 10, ...}]` : la première à 0, minimums croissants jusqu'à 20 |

Tranches par défaut : Insuffisant (0), Passable (10), Assez bien (12), Bien (14), Très bien (16), Excellent (18).

## API
- `GET /api/ecole/parametres` (personnel) : identité, modèle choisi, options effectives, surcharges, catalogue des modèles.
- `PATCH /api/ecole/parametres` (directeur) : `{"identite": {...}, "bulletin": {"modele": "classique", "options": {...}}}`, tout est facultatif. `options` **remplace** les surcharges précédentes (`{}` = réglages d'origine). Changer de `modele` sans `options` repart des réglages du nouveau modèle. Rien n'est enregistré si une valeur est invalide (`422` + `erreurs`).
- `POST /api/ecole/logo` (directeur, multipart `logo`) : PNG ou JPEG, 500 Ko et 2 000 × 2 000 pixels au plus ; `DELETE /api/ecole/logo` ; `GET /api/ecole/logo` (personnel).
- `POST /api/ecole/bulletin/apercu` (directeur) : **PDF d'un bulletin fictif** (page de trimestre + bulletin annuel), sans rien enregistrer. Corps facultatif `{"modele": "detaille", "options": {...}}` pour essayer un réglage avant de l'enregistrer.
- Impression : `?modele=compact|classique|detaille` sur `/api/inscriptions/{id}/bulletin.pdf` et `/api/classes/{id}/bulletins.pdf` imprime avec les réglages d'origine de ce modèle ; sans lui, c'est le format de l'école. L'espace famille utilise toujours le format de l'école.

## Limites
- Les **distinctions et sanctions** sont imprimées en cases à cocher à la main : elles ne sont pas encore enregistrées par élève.
- Le détail des évaluations regroupe par type (interrogation, devoir, composition) ; au-delà de 4 devoirs dans une matière, seuls les 4 premiers sont affichés.
- Le logo est stocké dans `DOCUMENTS_DIR` (voir `docs/bulletins-archives.md` pour la sauvegarde) ; s'il est perdu, les documents s'impriment sans logo.
