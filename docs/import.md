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

## Barème des frais : `POST /api/imports/frais` (directeur)
Multipart : `fichier`, `annee` (identifiant, obligatoire), `confirmer`. `GET /api/imports/frais/modele.csv` donne un fichier à remplir.
- Colonnes : `libelle`, `montant` (obligatoires), `niveau` (libellé ou code d'un niveau ; vide ou « tous » = tous les niveaux), `echeance` (facultative).
- Montants en **FCFA entiers** : `150000`, `150 000`, `150.000` ou `150 000 FCFA` sont acceptés ; pas de centimes.
- Une ligne qui existe déjà (même année, même niveau, même libellé) est **mise à jour** si le montant ou l'échéance changent, sinon laissée telle quelle : on peut donc réimporter un barème corrigé sans doublon. Si la ligne a déjà des paiements, un avertissement le signale.
- Tout ou rien ; année clôturée refusée. Réponses : aperçu `200`, import `201`, erreur en confirmation `422`. Rapport : `resume` (`creees`, `misesAJour`, `inchangees`), `erreurs`, `apercu`, `avertissements`.

## Bulletins PDF
Les PDF ne sont pas lus : ils sont **archivés** comme documents, voir `docs/bulletins-archives.md`.

## À venir
Tuteurs et liens (CSV/Excel).