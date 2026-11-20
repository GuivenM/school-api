# Espace famille (comptes tuteur et élève)

Routes sous `/api/me`, réservées aux rôles `tuteur` et `eleve` (le personnel reçoit `403`). Le compte doit être lié à son tuteur ou à son élève (`POST /api/utilisateurs`).

| Route | Contenu |
|---|---|
| `GET /api/me/eleves` | enfants du tuteur (liens `eleve_tuteurs`) ou l'élève lui-même, avec leurs inscriptions (id, année, classe, statut) |
| `GET /api/me/inscriptions/{id}/bulletin` | bulletin publié (JSON) |
| `GET /api/me/inscriptions/{id}/bulletin.pdf?periode=<id>` | PDF d'un trimestre fermé ; sans `periode` : bulletin annuel, une fois l'année clôturée |
| `GET /api/me/inscriptions/{id}/notes?periode=<id>` | notes des trimestres fermés (`periode` facultatif) |

## Règles de visibilité
- **Seuls les résultats publiés sont visibles** : un trimestre est publié quand il est **fermé**. Un trimestre ouvert n'apparaît ni dans le bulletin, ni dans les notes, ni en PDF (`404`).
- La **moyenne annuelle, le rang annuel, l'effectif annuel et la décision** n'apparaissent qu'une fois l'**année clôturée** (`publie.annee = true`).
- Une inscription qui n'est pas celle d'un enfant du compte répond **`404`** (jamais `403`) : son existence n'est pas révélée.
- Un tuteur voit tous ses enfants liés, quel que soit le lien (principal ou non).
