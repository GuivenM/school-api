# Bulletins PDF archivés

Pour conserver les **anciens bulletins** (années antérieures à l'application, autre système) : le fichier PDF est rattaché à un élève, une année et une période, et retrouvé par la famille dans son espace. Ce sont des **documents** : l'application n'en extrait aucune donnée (les notes et moyennes se reprennent par l'import CSV/Excel, voir `docs/import.md`).

## Dépôt (secrétariat et directeur) : `POST /api/bulletins-archives` (multipart)
- **Lot** : `fichiers[]` (20 PDF de 10 Mo au plus). Chaque fichier est **nommé** `matricule_année_période.pdf`, par exemple `2026-0001_2024-2025_T1.pdf`. Périodes : `T1` `T2` `T3` (trimestres), `S1` `S2` (semestres), `annuel`.
- **Un seul fichier** : `fichier` + `eleve` (identifiant ou matricule) + `annee` (`2024-2025`) + `periode` + `classe` (facultatif, texte libre).
- `confirmer=1` pour archiver ; sinon **aperçu** (rien n'est écrit). Tout ou rien : un seul fichier en erreur et rien n'est archivé (`422`). Aperçu `200`, archivage `201`.
- Contrôles : vrai PDF (signature `%PDF-`) et extension `.pdf`, 10 Mo, matricule connu, année au format `AAAA-AAAA+1`, période reconnue, pas de doublon (même élève, année, période) : il faut **supprimer l'ancien** pour le remplacer.
- Les limites PHP du serveur (`upload_max_filesize`, `post_max_size`, `max_file_uploads`) doivent permettre vos lots : le fichier refusé par PHP est signalé « non reçu correctement ».

## Consultation et suppression
| Route | Droit |
|---|---|
| `GET /api/eleves/{id}/bulletins-archives` | secrétariat, directeur : liste (année, période, classe, nom, taille) |
| `GET /api/bulletins-archives/{id}/fichier` | secrétariat, directeur : le PDF |
| `DELETE /api/bulletins-archives/{id}` | directeur : supprime la ligne et le fichier |
| `GET /api/me/eleves/{id}/bulletins-archives` | tuteur / élève : les siens |
| `GET /api/me/bulletins-archives/{id}/fichier` | tuteur / élève : le PDF d'un de ses enfants (sinon `404`) |

## Stockage et sauvegarde
- Fichiers dans `DOCUMENTS_DIR` (défaut `var/documents`), un sous-dossier par école, sous un nom aléatoire. Un élève qui a des bulletins archivés ne peut pas être supprimé (`409`) : supprimez d'abord les bulletins.
- **Important : ces fichiers ne sont PAS dans les sauvegardes de bases de données.** Incluez `DOCUMENTS_DIR` dans les sauvegardes du serveur ; un stockage S3 pour les documents n'est pas encore prévu.
- Les dépôts et suppressions sont inscrits au journal d'audit (`BulletinArchive`).
- Seule la signature du fichier est contrôlée : ajoutez un antivirus côté serveur si les PDF viennent de sources peu fiables.
