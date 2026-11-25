# Import de données (CSV et Excel)

Réservé au secrétariat et au directeur. Chaque import fonctionne en **deux temps** : un **aperçu** (rien n'est écrit) puis la **confirmation**, qui est « tout ou rien » : une seule ligne invalide et rien n'est enregistré. Les créations apparaissent dans le journal d'audit (`POST /api/imports/eleves`).

## Formats
- **CSV** : séparateur `;`, `,` ou tabulation (détecté), UTF-8 avec ou sans BOM, ou Windows-1252 (Excel français).
- **Excel (.xlsx)** : première feuille, en-têtes en ligne 1 ; les cellules de date sont lues comme de vraies dates. Demande `composer require phpoffice/phpspreadsheet` sur le serveur (sinon `501` avec ce message : exportez en CSV en attendant).
- 5 Mo et 2 000 lignes au maximum par import. Les lignes vides sont ignorées ; les numéros de ligne des erreurs sont ceux du fichier (l'en-tête est la ligne 1).

## Élèves : `POST /api/imports/eleves` (multipart/form-data)
| Champ | |
|---|---|
| `fichier` | le fichier CSV ou .xlsx |
| `annee` | identifiant de l'année : **inscrit** aussi les élèves ; sans lui, seuls les élèves sont créés |
| `classe` | classe par défaut (sinon la colonne `classe` du fichier, par libellé) |
| `type` | type d'inscription par défaut : `nouvelle` (défaut), `reinscription`, `redoublement`, `transfert_entrant` |
| `confirmer` | `1` pour écrire ; sinon aperçu |

**Colonnes** (accents, majuscules et variantes courantes tolérés : « Prénom(s) », « Date de naissance », « Genre »...) :
`nom`, `prenoms`, `sexe`, `date_naissance` (obligatoires), `lieu_naissance`, `adresse`, `matricule`, `classe` (obligatoire avec `annee`, sauf classe par défaut), `type`, `provenance`. Les autres colonnes sont ignorées (listées dans `colonnesIgnorees`). `GET /api/imports/eleves/modele.csv` donne un fichier à remplir.

- `sexe` : M/F, masculin/féminin, garçon/fille. Dates : `JJ/MM/AAAA`, `JJ-MM-AAAA`, `JJ.MM.AAAA` ou `AAAA-MM-JJ`.
- **Matricule** : celui du fichier est conservé (reprise d'un ancien système) ; sinon il est généré à l'inscription, comme à la main.
- **Élève déjà connu** (mêmes nom, prénoms et date de naissance) : pas de doublon. Avec une année, il est simplement **inscrit** (réinscription) ; s'il l'est déjà ou si aucune année n'est donnée, la ligne est en erreur.
- Doublons dans le fichier, classe inexistante, sexe ou date illisibles, champs trop longs : erreur de la ligne concernée.

**Réponses** : aperçu `200` ; import réussi `201` ; ligne invalide en confirmation `422`. Le rapport contient `valides`, `erreurs` (`[{"ligne": 4, "messages": [...]}]`), `resume` (`nouveauxEleves`, `elevesExistants`, `inscriptions`), `apercu` (20 premières lignes avec l'action prévue : `creer`, `inscrire_existant` ou `erreur`) et `avertissements` (effectif maximum dépassé : information, jamais un blocage).

## À venir
Notes d'une évaluation, tuteurs et liens, barème des frais (CSV/Excel) ; bulletins PDF (archivage de fichiers).
